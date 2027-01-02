<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Stock;

use DomainException;
use OCA\LibreFinance\Service\AccessService;
use OCA\LibreFinance\Service\BusinessClock;
use OCA\LibreFinance\Service\ModuleService;
use OCA\LibreFinance\Service\WriteService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Counts what is on the shelf. Each entry is compared with the balance of the very moment it is typed, so stock that
 * moves before the approval does not distort the difference: the approval adds the difference, never sets a balance.
 * Nothing changes in stock before it, and a product nobody counted stays as it is.
 */
final class StockCountService {
    private const PAGE = 50;

    public function __construct(private IDBConnection $db, private StockService $stock, private ModuleService $modules,
        private AccessService $access, private WriteService $write, private BusinessClock $clock) {}

    /** @return array<string,mixed> */
    public function list(int $spaceId, int $beforeId = 0): array {
        $this->require($spaceId, 'stock.read');
        $q = $this->from('lfs_counts', $spaceId);
        $q->orderBy('id', 'DESC')->setMaxResults(self::PAGE + 1);
        if ($beforeId > 0) {
            $q->andWhere($q->expr()->lt('id', $q->createNamedParameter($beforeId, IQueryBuilder::PARAM_INT)));
        }
        $rows = array_map(self::shape(...), $q->executeQuery()->fetchAllAssociative());
        $more = count($rows) > self::PAGE;
        $rows = array_slice($rows, 0, self::PAGE);
        return ['counts' => $rows, 'nextBeforeId' => $more ? $rows[self::PAGE - 1]['id'] : null];
    }

    /** @return array<string,mixed> */
    public function create(int $spaceId, string $name, bool $whole, bool $blind, bool $twice): array {
        $this->require($spaceId, 'stock.record');
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 120) {
            throw new DomainException('invalid_name');
        }
        $this->write->insert('lfs_counts', ['space_id' => $spaceId, 'name' => $name, 'whole' => $whole, 'blind' => $blind,
            'twice' => $twice, 'status' => 'open', 'round' => 1, 'created_by' => $this->access->uid(), 'created_at' => $this->clock->timestamp()]);
        $id = (int)$this->db->lastInsertId('*PREFIX*lfs_counts');
        $this->audit($spaceId, 'stock.count_started', $id);
        return $this->read($spaceId, $id);
    }

    /** @return array<string,mixed> the count, what was counted and what is still missing */
    public function show(int $spaceId, int $countId): array {
        $this->require($spaceId, 'stock.read');
        return $this->read($spaceId, $countId);
    }

    /**
     * Type (or correct, or with null take back) what was counted of a product in the current round.
     *
     * @return array<string,mixed>
     */
    public function enter(int $spaceId, int $countId, int $itemId, ?string $quantity): array {
        $this->require($spaceId, 'stock.record');
        $this->db->beginTransaction();
        try {
            // Locks come before any read, so the balance read next is the one of this moment.
            $this->lock($spaceId, $countId);
            $this->stock->lockProducts($spaceId, [$itemId]);
            $count = $this->count($spaceId, $countId);
            $this->requireStatus($count, 'open');
            $now = $this->stock->snapshot($spaceId, $itemId);
            $round = (int)$count['round'];
            $line = $this->lines($spaceId, $countId)[$itemId] ?? null;
            if ($round === 2 && ($line === null || $line[1]['counted'] === $line[1]['expected'])) {
                throw new DomainException('stock_second_count_only');
            }
            $key = ['count_id' => $countId, 'item_id' => $itemId, 'round' => $round, 'space_id' => $spaceId];
            if ($quantity === null) {
                $q = $this->db->getQueryBuilder();
                $q->delete('lfs_count_lines');
                foreach ($key as $column => $value) {
                    $q->andWhere($q->expr()->eq($column, $q->createNamedParameter($value, IQueryBuilder::PARAM_INT)));
                }
                $q->executeStatement();
            } else {
                $values = ['counted' => Quantity::parse($quantity, $now['decimals']), 'expected' => $now['balance'],
                    'last_movement_id' => $now['lastMovementId'], 'counted_by' => $this->access->uid(), 'counted_at' => $this->clock->timestamp()];
                if (isset($line[$round])) {
                    $this->write->update('lfs_count_lines', $values, $key);
                } else {
                    $this->write->insert('lfs_count_lines', $key + $values);
                }
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->read($spaceId, $countId);
    }

    /**
     * End the round. With a second count asked for, the products that differ are counted again first.
     *
     * @return array<string,mixed>
     */
    public function finish(int $spaceId, int $countId): array {
        $this->require($spaceId, 'stock.record');
        return $this->change($spaceId, $countId, function (array $count) use ($spaceId, $countId): array {
            $this->requireStatus($count, 'open');
            $lines = $this->lines($spaceId, $countId);
            if ($lines === []) {
                throw new DomainException('stock_count_empty');
            }
            $different = array_filter($lines, static fn(array $line): bool => $line[1]['counted'] !== $line[1]['expected']);
            if ((int)$count['round'] === 1 && (bool)$count['twice'] && $different !== []) {
                return ['round' => 2];
            }
            if ((int)$count['round'] === 2 && array_filter($different, static fn(array $line): bool => !isset($line[2])) !== []) {
                throw new DomainException('stock_second_count_missing');
            }
            return ['status' => 'review'];
        });
    }

    /** @return array<string,mixed> back to counting, from the review */
    public function reopen(int $spaceId, int $countId): array {
        $this->require($spaceId, 'stock.manage');
        return $this->change($spaceId, $countId, function (array $count): array {
            $this->requireStatus($count, 'review');
            return ['status' => 'open'];
        });
    }

    /** @return array<string,mixed> nothing in stock changes */
    public function cancel(int $spaceId, int $countId): array {
        $this->require($spaceId, 'stock.manage');
        return $this->change($spaceId, $countId, function (array $count): array {
            $this->requireStatus($count, 'open', 'review');
            return ['status' => 'cancelled', 'closed_by' => $this->access->uid(), 'closed_at' => $this->clock->timestamp()];
        });
    }

    /**
     * Turn the differences into adjustments, all of them or none. $acceptMissing says that the products nobody
     * counted in a whole count were noticed: they keep their balance.
     *
     * @return array<string,mixed>
     */
    public function approve(int $spaceId, int $countId, string $reason, bool $acceptMissing): array {
        $this->require($spaceId, 'stock.manage');
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 300) {
            throw new DomainException('invalid_stock_reason');
        }
        $this->count($spaceId, $countId);
        $seen = $this->lines($spaceId, $countId);
        return $this->change($spaceId, $countId, function (array $count) use ($spaceId, $countId, $reason, $acceptMissing, $seen): array {
            $this->requireStatus($count, 'review');
            $lines = $this->lines($spaceId, $countId);
            if ($lines !== $seen) {
                throw new DomainException('concurrent_change'); // reopened and counted again meanwhile
            }
            if ((bool)$count['whole'] && !$acceptMissing && $this->missing($spaceId, array_keys($lines))['total'] > 0) {
                throw new DomainException('stock_count_incomplete');
            }
            foreach ($lines as $itemId => $rounds) {
                $line = $rounds[2] ?? $rounds[1];
                $difference = $line['counted'] - $line['expected'];
                if ($difference !== 0) {
                    $id = $this->stock->adjustFromCount($spaceId, $itemId, $difference,
                        mb_substr($count['name'] . ': ' . $reason, 0, 500), 'count:' . $countId . ':' . $itemId);
                    $this->write->update('lfs_count_lines', ['movement_id' => $id], ['id' => $line['id'], 'space_id' => $spaceId]);
                }
            }
            return ['status' => 'approved', 'reason' => $reason, 'closed_by' => $this->access->uid(), 'closed_at' => $this->clock->timestamp()];
        }, array_keys($seen));
    }

    /**
     * @param callable(array<string,mixed>):array<string,mixed> $decide new values of the count, under its lock
     * @param list<int> $itemIds products to lock too
     * @return array<string,mixed>
     */
    private function change(int $spaceId, int $countId, callable $decide, array $itemIds = []): array {
        $this->db->beginTransaction();
        try {
            $this->lock($spaceId, $countId);
            $this->stock->lockProducts($spaceId, $itemIds);
            $values = $decide($this->count($spaceId, $countId));
            $this->write->update('lfs_counts', $values, ['id' => $countId, 'space_id' => $spaceId]);
            $this->audit($spaceId, 'stock.count_' . ($values['status'] ?? 'second_round'), $countId);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->read($spaceId, $countId);
    }

    /** @return array<string,mixed> */
    private function read(int $spaceId, int $countId): array {
        $count = $this->count($spaceId, $countId);
        $lines = $this->lines($spaceId, $countId);
        $open = $count['status'] === 'open';
        // A blind count shows no balance to anyone until the counting ends.
        $hidden = $open && (bool)$count['blind'];
        $names = $this->names($spaceId, array_keys($lines));
        $moved = $open ? [] : $this->movedSince($spaceId, $lines);
        $out = [];
        foreach ($lines as $itemId => $rounds) {
            $line = $rounds[2] ?? $rounds[1];
            $out[] = ['itemId' => $itemId, ...$names[$itemId], 'counted' => Quantity::format($line['counted']),
                'firstCount' => isset($rounds[2]) ? Quantity::format($rounds[1]['counted']) : null,
                'expected' => $hidden ? null : Quantity::format($line['expected']),
                'difference' => $hidden ? null : Quantity::format($line['counted'] - $line['expected']),
                'countAgain' => $open && (int)$count['round'] === 2 && !isset($rounds[2]) && $rounds[1]['counted'] !== $rounds[1]['expected'],
                'movedSince' => $moved[$itemId] ?? 0, 'countedBy' => $line['counted_by'], 'countedAt' => $line['counted_at'],
                'movementId' => $line['movement_id']];
        }
        usort($out, static fn(array $a, array $b): int => $b['countAgain'] <=> $a['countAgain'] ?: strcasecmp($a['name'], $b['name']));
        $missing = in_array($count['status'], ['open', 'review'], true) ? $this->missing($spaceId, array_keys($lines)) : ['total' => 0, 'products' => []];
        return ['count' => self::shape($count), 'lines' => $out, 'missingTotal' => $missing['total'], 'missing' => $missing['products']];
    }

    /** @return array<string,mixed> */
    private static function shape(array $row): array {
        return ['id' => (int)$row['id'], 'name' => (string)$row['name'], 'whole' => (bool)$row['whole'], 'blind' => (bool)$row['blind'],
            'twice' => (bool)$row['twice'], 'status' => (string)$row['status'], 'round' => (int)$row['round'],
            'reason' => $row['reason'] === null ? null : (string)$row['reason'], 'createdBy' => (string)$row['created_by'],
            'createdAt' => (int)$row['created_at'], 'closedBy' => $row['closed_by'] === null ? null : (string)$row['closed_by'],
            'closedAt' => $row['closed_at'] === null ? null : (int)$row['closed_at']];
    }

    /** @return array<int,array<int,array<string,mixed>>> item => round => line */
    private function lines(int $spaceId, int $countId): array {
        $q = $this->from('lfs_count_lines', $spaceId);
        $q->andWhere($q->expr()->eq('count_id', $q->createNamedParameter($countId, IQueryBuilder::PARAM_INT)))
            ->orderBy('item_id', 'ASC')->addOrderBy('round', 'ASC');
        $lines = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $lines[(int)$row['item_id']][(int)$row['round']] = ['id' => (int)$row['id'], 'counted' => (int)$row['counted'],
                'expected' => (int)$row['expected'], 'last_movement_id' => (int)$row['last_movement_id'], 'counted_by' => (string)$row['counted_by'],
                'counted_at' => (int)$row['counted_at'], 'movement_id' => $row['movement_id'] === null ? null : (int)$row['movement_id']];
        }
        return $lines;
    }

    /**
     * Tracked, active products without an entry. They are never taken for zero.
     *
     * @param list<int> $counted
     * @return array{total:int,products:list<array<string,mixed>>}
     */
    private function missing(int $spaceId, array $counted): array {
        $q = $this->db->getQueryBuilder();
        $q->select('i.id', 'i.sku', 'i.name', 'i.barcode', 'i.unit_label', 'i.unit_code', 'p.decimals')->from('lfs_products', 'p')
            ->innerJoin('p', 'lf_items', 'i', $q->expr()->andX($q->expr()->eq('i.id', 'p.item_id'), $q->expr()->eq('i.space_id', 'p.space_id')))
            ->where($q->expr()->eq('p.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('p.tracked', $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
            ->orderBy('i.name', 'ASC')->addOrderBy('i.id', 'ASC');
        $counted = array_flip($counted);
        $rows = array_values(array_filter($q->executeQuery()->fetchAllAssociative(), static fn(array $row): bool => !isset($counted[(int)$row['id']])));
        return ['total' => count($rows), 'products' => array_map(static fn(array $row): array =>
            ['itemId' => (int)$row['id'], ...self::name($row)], array_slice($rows, 0, self::PAGE))];
    }

    /** @return array<int,array<string,mixed>> */
    private function names(int $spaceId, array $itemIds): array {
        $names = [];
        foreach (array_chunk($itemIds, 500) as $chunk) {
            $q = $this->db->getQueryBuilder();
            $q->select('i.id', 'i.sku', 'i.name', 'i.barcode', 'i.unit_label', 'i.unit_code', 'p.decimals')->from('lf_items', 'i')
                ->innerJoin('i', 'lfs_products', 'p', $q->expr()->andX($q->expr()->eq('p.item_id', 'i.id'), $q->expr()->eq('p.space_id', 'i.space_id')))
                ->where($q->expr()->eq('i.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('i.id', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
            foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                $names[(int)$row['id']] = self::name($row);
            }
        }
        return $names;
    }

    /** @return array<string,mixed> */
    private static function name(array $row): array {
        $unit = $row['unit_label'] ?? $row['unit_code'];
        return ['sku' => (string)$row['sku'], 'name' => (string)$row['name'], 'barcode' => $row['barcode'] === null ? null : (string)$row['barcode'],
            'unit' => $unit === null ? null : (string)$unit, 'decimals' => (int)$row['decimals']];
    }

    /**
     * How many movements each product had after it was counted, for the person who approves.
     *
     * @return array<int,int>
     */
    private function movedSince(int $spaceId, array $lines): array {
        $moved = [];
        foreach (array_chunk(array_keys($lines), 500) as $chunk) {
            $q = $this->db->getQueryBuilder();
            $q->select('id', 'item_id')->from('lfs_movements')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('item_id', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
                ->andWhere($q->expr()->gt('id', $q->createNamedParameter(
                    min(array_map(static fn(int $id): int => ($lines[$id][2] ?? $lines[$id][1])['last_movement_id'], $chunk)), IQueryBuilder::PARAM_INT)));
            foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                $line = $lines[(int)$row['item_id']][2] ?? $lines[(int)$row['item_id']][1];
                if ((int)$row['id'] > $line['last_movement_id'] && (int)$row['id'] !== $line['movement_id']) {
                    $moved[(int)$row['item_id']] = ($moved[(int)$row['item_id']] ?? 0) + 1;
                }
            }
        }
        return $moved;
    }

    /** @return array<string,mixed> */
    private function count(int $spaceId, int $countId): array {
        $q = $this->from('lfs_counts', $spaceId);
        $q->andWhere($q->expr()->eq('id', $q->createNamedParameter($countId, IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchAssociative() ?: throw new DomainException('stock_count_not_found');
    }

    private function from(string $table, int $spaceId): IQueryBuilder {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from($table)->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        return $q;
    }

    private function lock(int $spaceId, int $countId): void {
        $q = $this->db->getQueryBuilder();
        $q->update('lfs_counts')->set('space_id', 'space_id')
            ->where($q->expr()->eq('id', $q->createNamedParameter($countId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $q->executeStatement();
    }

    private function requireStatus(array $count, string ...$allowed): void {
        if (!in_array($count['status'], $allowed, true)) {
            throw new DomainException('stock_count_closed');
        }
    }

    private function require(int $spaceId, string $capability): void {
        $this->modules->requireEnabledForCapability($spaceId, StockService::MODULE, $capability);
    }

    private function audit(int $spaceId, string $action, int $id): void {
        $this->write->insert('lf_audit', ['space_id' => $spaceId, 'actor_uid' => $this->access->uid(), 'action' => $action,
            'entity' => 'stock_count', 'entity_id' => $id, 'occurred_at' => $this->clock->timestamp()]);
    }
}
