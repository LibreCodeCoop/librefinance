<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Stock;

use DateTimeImmutable;
use DomainException;
use OCA\LibreFinance\Service\AccessService;
use OCA\LibreFinance\Service\BusinessClock;
use OCA\LibreFinance\Service\ModuleService;
use OCA\LibreFinance\Service\WriteService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * How many units of each product a workspace has, and why. Movements are only ever added: a mistake is corrected
 * by a linked movement of the opposite quantity. The balance is the sum of the movements and is stored nowhere.
 * Only StockValueService, when a manager turns the stock value on, posts to the ledger. Decisions: docs/STOCK.md.
 */
final class StockService {
    public const MODULE = 'librefinance_stock';
    private const PAGE = 50;
    /** Why, by kind of movement. "other" needs a note. */
    private const REASONS = [
        'opening' => ['opening'],
        'in' => ['purchase', 'customer_return', 'production', 'other'],
        'out' => ['sale', 'supplier_return', 'use', 'other'],
        'adjustment' => ['count', 'loss', 'found', 'other'],
    ];

    public function __construct(private IDBConnection $db, private ModuleService $modules, private AccessService $access,
        private WriteService $write, private BusinessClock $clock, private StockValueService $values) {}

    /** @return array<string,mixed> */
    public function list(int $spaceId, int $afterId = 0, string $search = '', bool $belowMinimum = false): array {
        $this->require($spaceId, 'stock.read');
        $search = trim($search);
        if (mb_strlen($search) > 120) {
            throw new DomainException('invalid_search');
        }
        $q = $this->balances($spaceId);
        $q->andWhere($q->expr()->eq('p.tracked', $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
            ->andWhere($q->expr()->gt('i.id', $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
            ->orderBy('i.id', 'ASC')->setMaxResults(self::PAGE + 1);
        if ($search !== '') {
            $q->andWhere($q->expr()->orX(
                $q->expr()->iLike('i.name', $q->createNamedParameter('%' . $this->db->escapeLikeParameter($search) . '%')),
                $q->expr()->eq('i.sku', $q->createNamedParameter(strtoupper($search))),
                $q->expr()->eq('i.barcode', $q->createNamedParameter($search))));
        }
        if ($belowMinimum) {
            $q->andWhere($q->expr()->isNotNull('p.minimum'))->having('COALESCE(SUM(m.quantity), 0) < p.minimum');
        }
        $rows = $q->executeQuery()->fetchAllAssociative();
        $more = count($rows) > self::PAGE;
        $rows = array_map(self::product(...), array_slice($rows, 0, self::PAGE));
        return ['allowNegative' => $this->allowNegative($spaceId), 'valued' => $this->values->enabled($spaceId), 'products' => $rows,
            'nextAfterId' => $more ? $rows[self::PAGE - 1]['itemId'] : null];
    }

    /** @return array<string,mixed> */
    public function settings(int $spaceId, bool $allowNegative): array {
        $this->require($spaceId, 'stock.manage');
        $values = ['allow_negative' => $allowNegative, 'updated_by' => $this->access->uid(), 'updated_at' => $this->clock->timestamp()];
        $this->db->beginTransaction();
        try {
            $this->db->insertIgnoreConflict('lfs_settings', ['space_id' => $spaceId, ...$values, 'allow_negative' => (int)$allowNegative]);
            $this->values->lock($spaceId);
            if ($allowNegative && $this->values->enabled($spaceId)) {
                throw new DomainException('stock_value_needs_no_negative'); // units that are not there have no cost
            }
            $this->write->update('lfs_settings', $values, ['space_id' => $spaceId]);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return ['allowNegative' => $allowNegative];
    }

    /**
     * Track a product, change how it is counted, or stop tracking it. The history always stays.
     *
     * @return array<string,mixed>
     */
    public function track(int $spaceId, int $itemId, bool $tracked, int $decimals, ?string $minimum): array {
        $this->require($spaceId, 'stock.manage');
        if ($decimals < 0 || $decimals > Quantity::MAX_DECIMALS) {
            throw new DomainException('invalid_stock_decimals');
        }
        $minimum = $minimum === null || trim($minimum) === '' ? null : Quantity::parse(trim($minimum), $decimals);
        $this->db->beginTransaction();
        try {
            // The item row is the lock a change of kind in the catalog takes too: a service never tracks stock.
            $this->lock('lf_items', $spaceId, $itemId);
            $item = $this->one('lf_items', $spaceId, $itemId, 'id') ?? throw new DomainException('item_not_found');
            if ($item['kind'] !== 'product') {
                throw new DomainException('stock_product_only');
            }
            $this->db->insertIgnoreConflict('lfs_products', ['space_id' => $spaceId, 'item_id' => $itemId, 'tracked' => (int)$tracked,
                'decimals' => $decimals, 'minimum' => $minimum, 'created_by' => $this->access->uid(), 'created_at' => $this->clock->timestamp()]);
            $this->lock('lfs_products', $spaceId, $itemId, 'item_id');
            foreach ($this->quantities($spaceId, $itemId) as $quantity) {
                if (!Quantity::fits($quantity, $decimals)) {
                    throw new DomainException('stock_decimals_in_use');
                }
            }
            $this->write->update('lfs_products', ['tracked' => $tracked, 'decimals' => $decimals, 'minimum' => $minimum],
                ['space_id' => $spaceId, 'item_id' => $itemId]);
            $product = $this->productOf($spaceId, $itemId);
            $this->audit($spaceId, $tracked ? 'stock.product_tracked' : 'stock.product_untracked', 'item', $itemId);
            $this->db->commit();
            return $product;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** @return array<string,mixed> the product and its movements, newest first */
    public function movements(int $spaceId, int $itemId, int $beforeId = 0): array {
        $this->require($spaceId, 'stock.read');
        $product = $this->productOf($spaceId, $itemId);
        $q = $this->db->getQueryBuilder();
        $q->select('m.*')->selectAlias('c.id', 'corrected_by')->from('lfs_movements', 'm')
            ->leftJoin('m', 'lfs_movements', 'c', $q->expr()->andX($q->expr()->eq('c.space_id', 'm.space_id'), $q->expr()->eq('c.corrects_id', 'm.id')))
            ->where($q->expr()->eq('m.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('m.item_id', $q->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)))
            ->orderBy('m.id', 'DESC')->setMaxResults(self::PAGE + 1);
        if ($beforeId > 0) {
            $q->andWhere($q->expr()->lt('m.id', $q->createNamedParameter($beforeId, IQueryBuilder::PARAM_INT)));
        }
        $rows = $q->executeQuery()->fetchAllAssociative();
        $more = count($rows) > self::PAGE;
        $rows = array_map(self::movement(...), array_slice($rows, 0, self::PAGE));
        return ['product' => $product, 'movements' => $rows, 'nextBeforeId' => $more ? $rows[self::PAGE - 1]['id'] : null];
    }

    /**
     * Stock in, stock out, an adjustment (signed) or the opening quantity. The same request key never records twice.
     *
     * @return array<string,mixed>
     */
    public function record(int $spaceId, int $itemId, string $kind, string $quantity, string $date, string $reason,
        ?string $note, string $requestKey, ?int $costMinor = null, ?int $saleMinor = null): array {
        $reasons = self::REASONS[$kind] ?? null;
        $this->require($spaceId, in_array($kind, ['in', 'out'], true) ? 'stock.record' : 'stock.manage');
        if ($reasons === null) {
            throw new DomainException('invalid_stock_kind');
        }
        $note = $this->note($note);
        if (!in_array($reason, $reasons, true) || ($reason === 'other' && $note === null)) {
            throw new DomainException('invalid_stock_reason');
        }
        $this->checkDate($spaceId, $date);
        $this->checkKey($requestKey);
        $intent = [$itemId, $kind, $quantity, $date, $reason, $note, ...($costMinor === null && $saleMinor === null ? [] : [$costMinor, $saleMinor])];
        $hash = hash('sha256', json_encode($intent, JSON_THROW_ON_ERROR));
        return $this->append($spaceId, $itemId, $requestKey, $hash,
            function (array $product) use ($spaceId, $itemId, $kind, $quantity, $date, $reason, $note): array {
                $amount = Quantity::parse($quantity, (int)$product['decimals'], $kind === 'adjustment');
                if ($amount === 0 && $kind !== 'opening') {
                    throw new DomainException('invalid_stock_quantity');
                }
                if ($kind === 'opening' && $this->hasMovements($spaceId, $itemId)) {
                    throw new DomainException('stock_already_open');
                }
                return ['kind' => $kind, 'quantity' => $kind === 'out' ? -$amount : $amount, 'moved_on' => $date,
                    'reason' => $reason, 'note' => $note, 'corrects_id' => null];
            }, $costMinor, $saleMinor);
    }

    /**
     * Undo a movement with a new one of the opposite quantity, linked to it. The first one stays as it was.
     *
     * @return array<string,mixed>
     */
    public function correct(int $spaceId, int $movementId, string $date, string $note, string $requestKey): array {
        $this->require($spaceId, 'stock.record');
        $movement = $this->one('lfs_movements', $spaceId, $movementId, 'id') ?? throw new DomainException('stock_movement_not_found');
        if (!in_array($movement['kind'], ['in', 'out'], true)) {
            $this->require($spaceId, 'stock.manage');
        }
        if ($movement['corrects_id'] !== null) {
            throw new DomainException('stock_movement_is_correction');
        }
        $note = $this->note($note) ?? throw new DomainException('invalid_stock_reason');
        $this->checkDate($spaceId, $date);
        if ($date < (string)$movement['moved_on']) {
            throw new DomainException('invalid_stock_date');
        }
        $this->checkKey($requestKey);
        $hash = hash('sha256', json_encode(['correct', $movementId, $date, $note], JSON_THROW_ON_ERROR));
        return $this->append($spaceId, (int)$movement['item_id'], $requestKey, $hash,
            function () use ($spaceId, $movement, $movementId, $date, $note): array {
                if ($this->one('lfs_movements', $spaceId, $movementId, 'corrects_id') !== null) {
                    throw new DomainException('stock_movement_corrected');
                }
                return ['kind' => 'correction', 'quantity' => -(int)$movement['quantity'], 'moved_on' => $date,
                    'reason' => 'correction', 'note' => $note, 'corrects_id' => $movementId];
            });
    }

    /**
     * Adds one movement under the lock of its product, so the balance it is checked against is the real one.
     *
     * @param callable(array<string,mixed>):array<string,mixed> $build
     * @return array<string,mixed>
     */
    private function append(int $spaceId, int $itemId, string $requestKey, string $hash, callable $build,
        ?int $costMinor = null, ?int $saleMinor = null): array {
        $this->db->beginTransaction();
        try {
            // A write comes first: it queues the other movements of this product on every database.
            $this->lock('lfs_products', $spaceId, $itemId, 'item_id');
            $product = $this->one('lfs_products', $spaceId, $itemId, 'item_id') ?? throw new DomainException('stock_not_tracked');
            $done = $this->one('lfs_movements', $spaceId, $requestKey, 'request_key');
            if ($done !== null) {
                if (!hash_equals((string)$done['payload_hash'], $hash)) {
                    throw new DomainException('idempotency_conflict');
                }
                $this->db->rollBack();
                return $this->answer($spaceId, $itemId, $done, true);
            }
            if (!(bool)$product['tracked']) {
                throw new DomainException('stock_not_tracked');
            }
            $id = $this->insertMovement($spaceId, $itemId, $build($product), $requestKey, $hash, $costMinor, $saleMinor);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
        return $this->answer($spaceId, $itemId, $this->one('lfs_movements', $spaceId, $id, 'id'), false);
    }

    /** Adds one movement; the caller holds the lock of the product. */
    private function insertMovement(int $spaceId, int $itemId, array $values, string $requestKey, string $hash,
        ?int $costMinor = null, ?int $saleMinor = null): int {
        $before = $this->balance($spaceId, $itemId);
        $balance = $before + $values['quantity'];
        if ($balance < 0 && $values['quantity'] < 0 && !$this->allowNegative($spaceId)) {
            throw new DomainException('stock_would_be_negative');
        }
        $this->write->insert('lfs_movements', ['space_id' => $spaceId, 'item_id' => $itemId, ...$values,
            'request_key' => $requestKey, 'payload_hash' => $hash, 'created_by' => $this->access->uid(),
            'created_at' => $this->clock->timestamp()]);
        $id = (int)$this->db->lastInsertId('*PREFIX*lfs_movements');
        $this->values->record($spaceId, $itemId, $id, $values, $before, $costMinor, $saleMinor);
        $this->audit($spaceId, 'stock.' . $values['kind'], 'stock_movement', $id);
        return $id;
    }

    /**
     * For a count: queue the other movements of these products until the caller's transaction ends.
     *
     * @internal
     * @param list<int> $itemIds
     */
    public function lockProducts(int $spaceId, array $itemIds): void {
        sort($itemIds); // always the same order, so two counts never wait for each other
        foreach ($itemIds as $itemId) {
            $this->lock('lfs_products', $spaceId, $itemId, 'item_id');
        }
    }

    /**
     * What a count compares with: the balance of a locked product at this moment and its last movement.
     *
     * @internal
     * @return array{decimals:int,balance:int,lastMovementId:int}
     */
    public function snapshot(int $spaceId, int $itemId): array {
        $product = $this->one('lfs_products', $spaceId, $itemId, 'item_id');
        if ($product === null || !(bool)$product['tracked']) {
            throw new DomainException('stock_not_tracked');
        }
        $q = $this->db->getQueryBuilder();
        $q->select($q->createFunction('MAX(id)'))->from('lfs_movements')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('item_id', $q->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)));
        return ['decimals' => (int)$product['decimals'], 'balance' => $this->balance($spaceId, $itemId),
            'lastMovementId' => (int)$q->executeQuery()->fetchOne()];
    }

    /**
     * The adjustment of an approved count, for a locked product.
     *
     * @internal
     */
    public function adjustFromCount(int $spaceId, int $itemId, int $difference, string $note, string $requestKey): int {
        $this->snapshot($spaceId, $itemId); // still tracked
        return $this->insertMovement($spaceId, $itemId, ['kind' => 'adjustment', 'quantity' => $difference,
            'moved_on' => $this->clock->today($spaceId), 'reason' => 'count', 'note' => $note, 'corrects_id' => null],
            $requestKey, hash('sha256', $requestKey));
    }

    /** @return array<string,mixed> */
    private function answer(int $spaceId, int $itemId, array $movement, bool $replayed): array {
        return ['movement' => self::movement($movement + ['corrected_by' => null]), 'product' => $this->productOf($spaceId, $itemId),
            'replayed' => $replayed];
    }

    private function balances(int $spaceId): IQueryBuilder {
        $q = $this->db->getQueryBuilder();
        $q->select('i.id', 'i.sku', 'i.name', 'i.barcode', 'i.unit_label', 'i.unit_code', 'i.active', 'p.tracked', 'p.decimals', 'p.minimum')
            ->selectAlias($q->createFunction('COALESCE(SUM(m.quantity), 0)'), 'balance')
            ->from('lfs_products', 'p')
            ->innerJoin('p', 'lf_items', 'i', $q->expr()->andX($q->expr()->eq('i.id', 'p.item_id'), $q->expr()->eq('i.space_id', 'p.space_id')))
            ->leftJoin('p', 'lfs_movements', 'm', $q->expr()->andX($q->expr()->eq('m.item_id', 'p.item_id'), $q->expr()->eq('m.space_id', 'p.space_id')))
            ->where($q->expr()->eq('p.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->groupBy('i.id', 'i.sku', 'i.name', 'i.barcode', 'i.unit_label', 'i.unit_code', 'i.active', 'p.tracked', 'p.decimals', 'p.minimum');
        return $q;
    }

    /** @return array<string,mixed> */
    private function productOf(int $spaceId, int $itemId): array {
        $q = $this->balances($spaceId);
        $q->andWhere($q->expr()->eq('i.id', $q->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        return $row === false ? throw new DomainException('stock_product_not_found') : self::product($row);
    }

    /** @return array<string,mixed> */
    private static function product(array $row): array {
        $balance = (int)$row['balance'];
        $minimum = $row['minimum'] === null ? null : (int)$row['minimum'];
        return ['itemId' => (int)$row['id'], 'sku' => (string)$row['sku'], 'name' => (string)$row['name'],
            'barcode' => $row['barcode'] === null ? null : (string)$row['barcode'],
            'unit' => ($row['unit_label'] ?? $row['unit_code']) === null ? null : (string)($row['unit_label'] ?? $row['unit_code']),
            'active' => (bool)$row['active'], 'tracked' => (bool)$row['tracked'], 'decimals' => (int)$row['decimals'],
            'minimum' => $minimum === null ? null : Quantity::format($minimum), 'balance' => Quantity::format($balance),
            'belowMinimum' => $minimum !== null && $balance < $minimum];
    }

    /** @return array<string,mixed> */
    private static function movement(array $row): array {
        return ['id' => (int)$row['id'], 'itemId' => (int)$row['item_id'], 'kind' => (string)$row['kind'],
            'quantity' => Quantity::format((int)$row['quantity']), 'date' => (string)$row['moved_on'], 'reason' => (string)$row['reason'],
            'note' => $row['note'] === null ? null : (string)$row['note'],
            'correctsId' => $row['corrects_id'] === null ? null : (int)$row['corrects_id'],
            'correctedById' => $row['corrected_by'] === null ? null : (int)$row['corrected_by'],
            'createdBy' => (string)$row['created_by'], 'createdAt' => (int)$row['created_at']];
    }

    private function balance(int $spaceId, int $itemId): int {
        $q = $this->db->getQueryBuilder();
        $q->select($q->createFunction('SUM(quantity)'))->from('lfs_movements')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('item_id', $q->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)));
        return (int)$q->executeQuery()->fetchOne();
    }

    /** @return list<int> the different quantities ever moved */
    private function quantities(int $spaceId, int $itemId): array {
        $q = $this->db->getQueryBuilder();
        $q->selectDistinct('quantity')->from('lfs_movements')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('item_id', $q->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)));
        return array_map('intval', array_column($q->executeQuery()->fetchAllAssociative(), 'quantity'));
    }

    /** Movements that still count: an opening quantity that was corrected can be recorded again. */
    private function hasMovements(int $spaceId, int $itemId): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('m.id')->from('lfs_movements', 'm')
            ->leftJoin('m', 'lfs_movements', 'c', $q->expr()->andX($q->expr()->eq('c.space_id', 'm.space_id'), $q->expr()->eq('c.corrects_id', 'm.id')))
            ->where($q->expr()->eq('m.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('m.item_id', $q->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->isNull('m.corrects_id'))->andWhere($q->expr()->isNull('c.id'))->setMaxResults(1);
        return $q->executeQuery()->fetchOne() !== false;
    }

    private function allowNegative(int $spaceId): bool {
        return (bool)($this->one('lfs_settings', $spaceId, $spaceId, 'space_id')['allow_negative'] ?? false);
    }

    /** @return ?array<string,mixed> */
    private function one(string $table, int $spaceId, int|string $value, string $column): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from($table)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq($column, $q->createNamedParameter($value, is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR)));
        return $q->executeQuery()->fetchAssociative() ?: null;
    }

    private function lock(string $table, int $spaceId, int $id, string $column = 'id'): void {
        $q = $this->db->getQueryBuilder();
        $q->update($table)->set('space_id', 'space_id')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq($column, $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
        $q->executeStatement();
    }

    private function note(?string $note): ?string {
        $note = trim($note ?? '');
        if (mb_strlen($note) > 500) {
            throw new DomainException('invalid_stock_note');
        }
        return $note === '' ? null : $note;
    }

    private function checkDate(int $spaceId, string $date): void {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($parsed === false || $parsed->format('Y-m-d') !== $date || $date > $this->clock->today($spaceId)) {
            throw new DomainException('invalid_stock_date');
        }
    }

    private function checkKey(string $key): void {
        if (!preg_match('/^[A-Za-z0-9:_-]{8,80}$/D', $key)) {
            throw new DomainException('invalid_request_key');
        }
    }

    private function require(int $spaceId, string $capability): void {
        $this->modules->requireEnabledForCapability($spaceId, self::MODULE, $capability);
    }

    private function audit(int $spaceId, string $action, string $entity, int $id): void {
        $this->write->insert('lf_audit', ['space_id' => $spaceId, 'actor_uid' => $this->access->uid(), 'action' => $action,
            'entity' => $entity, 'entity_id' => $id, 'occurred_at' => $this->clock->timestamp()]);
    }
}
