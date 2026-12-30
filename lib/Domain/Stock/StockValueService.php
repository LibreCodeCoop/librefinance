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
use OCA\LibreFinance\Service\JournalClaimService;
use OCA\LibreFinance\Service\LedgerService;
use OCA\LibreFinance\Service\ModuleService;
use OCA\LibreFinance\Service\WriteService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * What the stock is worth, by the moving weighted average, and the cost of what was sold. Off until a manager chooses
 * the accounts. Each movement of a product then posts one balanced journal in the transaction that records it, so the
 * stock value and the ledger change together or not at all. Nothing posted is changed: corrections and late movements
 * post new journals at the value of the moment they are recorded. Method and examples: docs/STOCK.md.
 */
final class StockValueService {
    private const ACCOUNTS = ['inventoryAccountId' => 'inventory_id', 'purchasesAccountId' => 'purchases_id',
        'costAccountId' => 'cost_id', 'adjustmentsAccountId' => 'adjustments_id', 'openingAccountId' => 'opening_id'];
    private const CLASSES = ['inventoryAccountId' => ['asset'], 'purchasesAccountId' => ['expense', 'liability'],
        'costAccountId' => ['expense'], 'adjustmentsAccountId' => ['expense'], 'openingAccountId' => ['equity']];
    private const MAX_MINOR = 9000000000000;

    public function __construct(private IDBConnection $db, private ModuleService $modules, private AccessService $access,
        private LedgerService $ledger, private JournalClaimService $claims, private WriteService $write, private BusinessClock $clock) {}

    /** @return array<string,?int> the accounts; all null while the value is off */
    public function settings(int $spaceId): array {
        $this->require($spaceId, 'stock.read');
        $row = $this->row($spaceId);
        return array_map(static fn(string $column): ?int => $row === null ? null : (int)$row[$column], self::ACCOUNTS);
    }

    /**
     * Turn the stock value on, or change its accounts while nothing was posted with them.
     *
     * @param array<string,int> $accounts by the names of ACCOUNTS
     * @return array<string,?int>
     */
    public function saveSettings(int $spaceId, array $accounts): array {
        $this->require($spaceId, 'stock.manage');
        $this->access->requireFinancialCapability($spaceId, 'accounts.manage');
        $values = [];
        foreach (self::ACCOUNTS as $field => $column) {
            if (!$this->usable($spaceId, $accounts[$field] ?? 0, self::CLASSES[$field])) {
                throw new DomainException('stock_value_account');
            }
            $values[$column] = $accounts[$field];
        }
        if (count(array_unique($values)) !== count($values)) {
            throw new DomainException('stock_value_account');
        }
        $values += ['updated_by' => $this->access->uid(), 'updated_at' => $this->clock->timestamp()];
        $this->db->beginTransaction();
        try {
            $this->db->insertIgnoreConflict('lfs_settings', ['space_id' => $spaceId, 'allow_negative' => false,
                'updated_by' => $this->access->uid(), 'updated_at' => $this->clock->timestamp()]);
            $this->lock($spaceId);
            if ($this->allowsNegative($spaceId) || $this->hasNegative($spaceId)) {
                throw new DomainException('stock_value_needs_no_negative');
            }
            if ($this->row($spaceId) === null) {
                $this->write->insert('lfs_value_settings', ['space_id' => $spaceId, ...$values]);
            } elseif ($this->hasValues($spaceId)) {
                throw new DomainException('stock_value_in_use');
            } else {
                $this->write->update('lfs_value_settings', $values, ['space_id' => $spaceId]);
            }
            $this->audit($spaceId, 'stock.value_settings', 'space', $spaceId);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->settings($spaceId);
    }

    /** @internal the stock value is on; a caller that then allows negative balances holds lock() */
    public function enabled(int $spaceId): bool {
        return $this->row($spaceId) !== null;
    }

    /** Queues movements and changes of settings of one workspace. A product is always locked before it. @internal */
    public function lock(int $spaceId): void {
        $q = $this->db->getQueryBuilder();
        $q->update('lfs_settings')->set('space_id', 'space_id')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))->executeStatement();
    }

    /**
     * Value one movement and post it. Runs in the transaction that inserted it, which holds the lock of the product.
     *
     * @internal called by StockService only
     * @param array<string,mixed> $movement kind, quantity, moved_on, reason and corrects_id
     * @param int $before units on hand before the movement
     * @param ?int $costMinor total cost of what came in, with freight and other costs
     */
    public function record(int $spaceId, int $itemId, int $movementId, array $movement, int $before, ?int $costMinor, ?int $saleMinor): void {
        $this->lock($spaceId);
        $accounts = $this->row($spaceId);
        if ($accounts === null) {
            if ($costMinor !== null || $saleMinor !== null) {
                throw new DomainException('stock_value_off');
            }
            return;
        }
        if ($before !== 0 && !$this->isValued($spaceId, $itemId)) {
            throw new DomainException('stock_value_missing');
        }
        foreach ([$costMinor, $saleMinor] as $amount) {
            if ($amount !== null && ($amount < 0 || $amount > self::MAX_MINOR)) {
                throw new DomainException('invalid_amount');
            }
        }
        $quantity = (int)$movement['quantity'];
        $reason = (string)$movement['reason'];
        $original = $movement['corrects_id'] === null ? null : $this->valueOf($spaceId, (int)$movement['corrects_id']);
        $counterpart = match (true) {
            $original !== null => (string)$original['counterpart'],
            in_array($reason, ['sale', 'customer_return'], true) => 'cost',
            $reason === 'supplier_return' || $movement['kind'] === 'in' => 'purchases',
            $reason === 'opening' => 'opening',
            default => 'adjustments',
        };
        // The cost is typed for what comes from outside, and only for that.
        $typed = in_array($movement['kind'], ['in', 'opening'], true) && $reason !== 'customer_return' && $quantity > 0;
        if (($costMinor !== null) !== $typed) {
            throw new DomainException($typed ? 'stock_cost_required' : 'stock_cost_not_accepted');
        }
        if ($saleMinor !== null && !in_array($reason, ['sale', 'customer_return'], true)) {
            throw new DomainException('stock_cost_not_accepted');
        }
        $value = match (true) {
            $typed => (int)$costMinor,
            // What comes back from a correction comes back at the value it left with.
            $quantity > 0 && $original !== null => -(int)$original['value_minor'],
            $quantity > 0 => $this->averageCost($spaceId, $itemId, $quantity, $before),
            $quantity < 0 => -MovingAverage::share($this->value($spaceId, $itemId), -$quantity, $before),
            default => 0,
        };
        if ($this->value($spaceId, $itemId) + $value > self::MAX_MINOR) {
            throw new DomainException('invalid_amount');
        }
        // Undoing an entry gives its own cost back to its counterpart; the average may have changed since, and the
        // difference is a gain or loss of the stock on hand.
        $given = $original === null ? $value : -(int)$original['value_minor'];
        $sale = match (true) {
            $original !== null => $original['sale_minor'] === null ? null : -(int)$original['sale_minor'],
            $saleMinor === null => null,
            default => $reason === 'sale' ? $saleMinor : -$saleMinor,
        };
        $this->insert($spaceId, $itemId, $movementId, (string)$movement['moved_on'], $value, $counterpart, $given, $sale, null, $accounts);
    }

    /**
     * Say what the units on hand are worth: the first value of a product that already had stock, or a correction of its
     * value. The first one is posted against the opening account, the others against the adjustments account.
     *
     * @return array<string,mixed> quantity and value of the product
     */
    public function setValue(int $spaceId, int $itemId, int $valueMinor, int $currentMinor, string $date, string $note): array {
        $this->require($spaceId, 'stock.manage');
        $note = trim($note);
        if ($note === '' || mb_strlen($note) > 500) {
            throw new DomainException('invalid_stock_reason');
        }
        if ($valueMinor < 0 || $valueMinor > self::MAX_MINOR) {
            throw new DomainException('invalid_amount');
        }
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($parsed === false || $parsed->format('Y-m-d') !== $date || $date > $this->clock->today($spaceId)) {
            throw new DomainException('invalid_stock_date');
        }
        $this->db->beginTransaction();
        try {
            $q = $this->db->getQueryBuilder();
            $q->update('lfs_products')->set('space_id', 'space_id')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('item_id', $q->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)));
            if ($q->executeStatement() === 0) {
                throw new DomainException('stock_product_not_found');
            }
            $this->lock($spaceId);
            $accounts = $this->row($spaceId) ?? throw new DomainException('stock_value_off');
            $quantity = $this->sum('lfs_movements', 'quantity', $spaceId, $itemId);
            if ($quantity <= 0) {
                throw new DomainException('stock_value_without_units');
            }
            $current = $this->value($spaceId, $itemId);
            if ($current !== $currentMinor) {
                throw new DomainException('concurrent_change');
            }
            $first = !$this->isValued($spaceId, $itemId);
            if ($first || $valueMinor !== $current) {
                $difference = $valueMinor - $current;
                $this->insert($spaceId, $itemId, null, $date, $difference, $first ? 'opening' : 'adjustments', $difference, null, $note, $accounts);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return ['itemId' => $itemId, 'quantity' => Quantity::format($quantity), 'valueMinor' => $valueMinor];
    }

    /**
     * The value of each product and of the whole stock beside the ledger balance of its account, and the margin of
     * what was sold between two days.
     *
     * @return array<string,mixed>
     */
    public function report(int $spaceId, string $from, string $to): array {
        $this->require($spaceId, 'stock.read');
        $this->access->requireFinancialCapability($spaceId, 'reports.read');
        foreach ([$from, $to] as $date) {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
                throw new DomainException('invalid_date');
            }
        }
        if ($from > $to) {
            throw new DomainException('invalid_date');
        }
        $accounts = $this->row($spaceId) ?? throw new DomainException('stock_value_off');
        $values = $this->totals($spaceId);
        $products = [];
        $total = $missing = 0;
        $q = $this->db->getQueryBuilder();
        $q->select('i.id', 'i.sku', 'i.name', 'i.unit_label', 'i.unit_code')->selectAlias($q->createFunction('COALESCE(SUM(m.quantity), 0)'), 'quantity')
            ->from('lfs_products', 'p')
            ->innerJoin('p', 'lf_items', 'i', $q->expr()->andX($q->expr()->eq('i.id', 'p.item_id'), $q->expr()->eq('i.space_id', 'p.space_id')))
            ->leftJoin('p', 'lfs_movements', 'm', $q->expr()->andX($q->expr()->eq('m.item_id', 'p.item_id'), $q->expr()->eq('m.space_id', 'p.space_id')))
            ->where($q->expr()->eq('p.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->groupBy('i.id', 'i.sku', 'i.name', 'i.unit_label', 'i.unit_code')->orderBy('i.name', 'ASC')->addOrderBy('i.id', 'ASC');
        $names = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $id = (int)$row['id'];
            $unit = $row['unit_label'] ?? $row['unit_code'];
            $names[$id] = ['itemId' => $id, 'sku' => (string)$row['sku'], 'name' => (string)$row['name'], 'unit' => $unit === null ? null : (string)$unit];
            $quantity = (int)$row['quantity'];
            $valued = isset($values[$id]);
            $total += $values[$id] ?? 0;
            if ($quantity !== 0) {
                $missing += $valued ? 0 : 1;
                $products[] = $names[$id] + ['quantity' => Quantity::format($quantity), 'valueMinor' => $values[$id] ?? null];
            }
        }
        $margins = [];
        foreach ($this->sold($spaceId, $from, $to) as $row) {
            $sale = (int)$row['sale'];
            $cost = -(int)$row['cost'];
            // A sale recorded without its amount would look like a loss: the margin is then unknown.
            $margins[] = $names[(int)$row['item_id']] + ['quantity' => Quantity::format(-(int)$row['quantity']), 'costMinor' => $cost,
                'saleMinor' => $sale, 'unpriced' => (int)$row['unpriced'], 'marginMinor' => (int)$row['unpriced'] === 0 ? $sale - $cost : null];
        }
        $ledger = $this->ledgerBalance($spaceId, (int)$accounts['inventory_id']);
        return ['from' => $from, 'to' => $to, 'products' => $products, 'withoutValue' => $missing, 'totalMinor' => $total,
            'ledgerMinor' => $ledger, 'differenceMinor' => $ledger - $total, 'margins' => $margins];
    }

    /**
     * @param int $value what the stock gains, signed
     * @param int $given what the counterpart gives, signed the same way; the rest goes to the adjustments account
     */
    private function insert(int $spaceId, int $itemId, ?int $movementId, string $date, int $value, string $counterpart, int $given,
        ?int $sale, ?string $note, array $accounts): void {
        $this->write->insert('lfs_values', ['space_id' => $spaceId, 'item_id' => $itemId, 'movement_id' => $movementId, 'valued_on' => $date,
            'value_minor' => $value, 'cost_minor' => $counterpart === 'cost' ? $given : 0, 'sale_minor' => $sale, 'counterpart' => $counterpart,
            'note' => $note, 'created_by' => $this->access->uid(), 'created_at' => $this->clock->timestamp()]);
        $id = (int)$this->db->lastInsertId('*PREFIX*lfs_values');
        $legs = [];
        foreach ([[$accounts['inventory_id'], $value], [$accounts[$counterpart . '_id'], -$given], [$accounts['adjustments_id'], $given - $value]] as [$account, $amount]) {
            $legs[(int)$account] = ($legs[(int)$account] ?? 0) + $amount;
        }
        $legs = array_filter($legs);
        if ($legs !== []) {
            $journal = $this->ledger->postJournal($spaceId, $date, $this->memo($spaceId, $itemId), 'stock-value:' . $id,
                array_map(static fn(int $account, int $amount): array => ['accountId' => $account, 'functionalMinor' => $amount, 'kind' => 'conversion'],
                    array_keys($legs), array_values($legs)));
            if (($journal['replayed'] ?? false) === true) {
                throw new DomainException('idempotency_conflict');
            }
            // Undone only by correcting the stock, never by reversing the journal alone.
            $this->claims->claim($spaceId, (int)$journal['id'], StockService::MODULE, 'stock:' . $id);
            $this->write->update('lfs_values', ['journal_id' => (int)$journal['id']], ['id' => $id, 'space_id' => $spaceId]);
        }
        if ($movementId === null) {
            $this->audit($spaceId, 'stock.value_set', 'item', $itemId);
        }
    }

    /** Units that come back without a typed cost take the average, or the last known one when nothing is on hand. */
    private function averageCost(int $spaceId, int $itemId, int $quantity, int $before): int {
        if ($before > 0) {
            return MovingAverage::share($this->value($spaceId, $itemId), $quantity, $before);
        }
        $q = $this->db->getQueryBuilder();
        $q->select('v.value_minor', 'm.quantity')->from('lfs_values', 'v')->innerJoin('v', 'lfs_movements', 'm', $q->expr()->eq('m.id', 'v.movement_id'))
            ->where($q->expr()->eq('v.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('v.item_id', $q->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->neq('m.quantity', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
            ->orderBy('v.id', 'DESC')->setMaxResults(1);
        $last = $q->executeQuery()->fetchAssociative();
        if ($last === false) {
            throw new DomainException('stock_cost_unknown');
        }
        return MovingAverage::share(abs((int)$last['value_minor']), $quantity, abs((int)$last['quantity']));
    }

    private function memo(int $spaceId, int $itemId): string {
        $q = $this->db->getQueryBuilder();
        $q->select('sku', 'name')->from('lf_items')->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)));
        $item = $q->executeQuery()->fetchAssociative();
        return mb_substr($item['sku'] . ' ' . $item['name'], 0, 255);
    }

    private function value(int $spaceId, int $itemId): int {
        return $this->sum('lfs_values', 'value_minor', $spaceId, $itemId);
    }

    private function sum(string $table, string $column, int $spaceId, int $itemId): int {
        $q = $this->db->getQueryBuilder();
        $q->select($q->createFunction('SUM(' . $column . ')'))->from($table)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('item_id', $q->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)));
        return (int)$q->executeQuery()->fetchOne();
    }

    /** @return array<int,int> item => value, only for products that have one */
    private function totals(int $spaceId): array {
        $q = $this->db->getQueryBuilder();
        $q->select('item_id')->selectAlias($q->createFunction('SUM(value_minor)'), 'value')->from('lfs_values')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))->groupBy('item_id');
        return array_map('intval', array_column($q->executeQuery()->fetchAllAssociative(), 'value', 'item_id'));
    }

    /** @return list<array<string,mixed>> sales less returns, with their corrections, by product */
    private function sold(int $spaceId, string $from, string $to): array {
        $q = $this->db->getQueryBuilder();
        $q->select('v.item_id')->selectAlias($q->createFunction('SUM(m.quantity)'), 'quantity')
            ->selectAlias($q->createFunction('SUM(v.cost_minor)'), 'cost')->selectAlias($q->createFunction('COALESCE(SUM(v.sale_minor), 0)'), 'sale')
            ->selectAlias($q->createFunction('SUM(CASE WHEN v.sale_minor IS NULL THEN 1 ELSE 0 END)'), 'unpriced')
            ->from('lfs_values', 'v')->innerJoin('v', 'lfs_movements', 'm', $q->expr()->eq('m.id', 'v.movement_id'))
            ->where($q->expr()->eq('v.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('v.counterpart', $q->createNamedParameter('cost')))
            ->andWhere($q->expr()->gte('v.valued_on', $q->createNamedParameter($from)))
            ->andWhere($q->expr()->lte('v.valued_on', $q->createNamedParameter($to)))
            ->groupBy('v.item_id')->orderBy('v.item_id', 'ASC');
        return $q->executeQuery()->fetchAllAssociative();
    }

    private function ledgerBalance(int $spaceId, int $accountId): int {
        $q = $this->db->getQueryBuilder();
        $q->select($q->createFunction('SUM(p.amount_minor)'))->from('lf_postings', 'p')
            ->innerJoin('p', 'lf_journals', 'j', 'j.id = p.journal_id AND j.space_id = p.space_id')
            ->where($q->expr()->eq('p.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('p.account_id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('j.status', $q->createNamedParameter('posted')));
        return (int)$q->executeQuery()->fetchOne();
    }

    private function isValued(int $spaceId, int $itemId): bool {
        return $this->exists('lfs_values', $spaceId, ['item_id' => $itemId]);
    }

    private function hasValues(int $spaceId): bool {
        return $this->exists('lfs_values', $spaceId);
    }

    private function allowsNegative(int $spaceId): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('allow_negative')->from('lfs_settings')->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        return (bool)$q->executeQuery()->fetchOne();
    }

    private function hasNegative(int $spaceId): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('item_id')->from('lfs_movements')->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->groupBy('item_id')->having('SUM(quantity) < 0')->setMaxResults(1);
        return $q->executeQuery()->fetchOne() !== false;
    }

    /** @param array<string,int> $where */
    private function exists(string $table, int $spaceId, array $where = []): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from($table)->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))->setMaxResults(1);
        foreach ($where as $column => $value) {
            $q->andWhere($q->expr()->eq($column, $q->createNamedParameter($value, IQueryBuilder::PARAM_INT)));
        }
        return $q->executeQuery()->fetchOne() !== false;
    }

    /** @return ?array<string,mixed> */
    private function valueOf(int $spaceId, int $movementId): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfs_values')->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('movement_id', $q->createNamedParameter($movementId, IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchAssociative() ?: null;
    }

    /** @return ?array<string,mixed> */
    private function row(int $spaceId): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfs_value_settings')->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchAssociative() ?: null;
    }

    /** @param list<string> $classes */
    private function usable(int $spaceId, int $accountId, array $classes): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('a.class', 'a.active', 'a.kind', 'a.is_bank', 'a.currency')->selectAlias('s.currency', 'book_currency')
            ->from('lf_accounts', 'a')->innerJoin('a', 'lf_spaces', 's', 's.id = a.space_id')
            ->where($q->expr()->eq('a.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('a.id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)));
        $a = $q->executeQuery()->fetchAssociative();
        return $a !== false && (bool)$a['active'] && $a['kind'] === 'leaf' && !(bool)$a['is_bank']
            && $a['currency'] === $a['book_currency'] && in_array($a['class'], $classes, true);
    }

    private function require(int $spaceId, string $capability): void {
        $this->modules->requireEnabledForCapability($spaceId, StockService::MODULE, $capability);
    }

    private function audit(int $spaceId, string $action, string $entity, int $id): void {
        $this->write->insert('lf_audit', ['space_id' => $spaceId, 'actor_uid' => $this->access->uid(), 'action' => $action,
            'entity' => $entity, 'entity_id' => $id, 'occurred_at' => $this->clock->timestamp()]);
    }
}
