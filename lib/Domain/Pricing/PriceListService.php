<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Pricing;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinance\Service\AccessService;
use OCA\LibreFinance\Service\BusinessClock;
use OCA\LibreFinance\Service\WriteService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Price lists of a workspace and how much each role may give away. A list only suggests the price of a new line: documents
 * keep the amounts they were saved with, so changing a list never changes them.
 */
final class PriceListService {
    private const MODULE = 'librefinance_invoicing';
    private const MAX_LISTS = 200;
    private const MAX_RULES = 500;
    private const MAX_CUSTOMERS = 500;
    private const MAX_PRICE = 100_000_000_000_000;
    /** Roles that may have a limit; the owner sets the limits and has none. */
    private const LIMITED = ['operator', 'manager'];

    public function __construct(
        private FinanceApi $finance,
        private AccessService $access,
        private IDBConnection $db,
        private WriteService $writer,
        private BusinessClock $clock,
    ) {}

    /** @return array<string,mixed> */
    public function lists(int $spaceId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.read');
        $lists = [];
        $q = $this->query('lfi_price_lists', 'l', $spaceId);
        $q->select('l.*')->orderBy('l.id', 'ASC');
        foreach ($q->executeQuery()->fetchAllAssociative() as $r) {
            $lists[(int)$r['id']] = ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'scope' => (string)$r['scope'], 'active' => $r['status'] === 'on',
                'currency' => (string)$r['currency'], 'validFrom' => $r['valid_from'], 'validThrough' => $r['valid_through'], 'revision' => (int)$r['revision'],
                'rules' => [], 'customers' => []];
        }
        $q = $this->query('lfi_price_rules', 'r', $spaceId);
        $q->select('r.*', 'i.name')->innerJoin('r', 'lf_items', 'i', $q->expr()->andX($q->expr()->eq('i.id', 'r.item_id'), $q->expr()->eq('i.space_id', 'r.space_id')))
            ->orderBy('r.item_id', 'ASC')->addOrderBy('r.min_quantity', 'ASC');
        foreach ($q->executeQuery()->fetchAllAssociative() as $r) {
            $lists[(int)$r['list_id']]['rules'][] = ['itemId' => (int)$r['item_id'], 'itemName' => (string)$r['name'], 'minQuantity' => (int)$r['min_quantity'],
                'mode' => (string)$r['mode'], 'value' => (int)$r['value']];
        }
        $q = $this->query('lfi_price_customers', 'p', $spaceId);
        $q->select('p.list_id', 'c.id', 'c.name')
            ->innerJoin('p', 'lf_contacts', 'c', $q->expr()->andX($q->expr()->eq('c.id', 'p.contact_id'), $q->expr()->eq('c.space_id', 'p.space_id')))
            ->groupBy('p.list_id', 'c.id', 'c.name')->orderBy('c.name', 'ASC');
        foreach ($q->executeQuery()->fetchAllAssociative() as $r) {
            $lists[(int)$r['list_id']]['customers'][] = ['id' => (int)$r['id'], 'name' => (string)$r['name']];
        }
        return ['lists' => array_values($lists), 'limits' => $this->limits($spaceId)];
    }

    /** Create a list, or replace all of an existing one. @param array<string,mixed> $input @return array<string,mixed> */
    public function save(int $spaceId, ?int $listId, int $expectedRevision, array $input): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'items.manage');
        [$head, $rules, $customers] = $this->validated($spaceId, $input);
        $this->db->beginTransaction();
        try {
            if ($listId === null) {
                $q = $this->query('lfi_price_lists', 'l', $spaceId);
                if ((int)$q->select($q->func()->count('*'))->executeQuery()->fetchOne() >= self::MAX_LISTS) {
                    throw new DomainException('price_list_limit');
                }
                $this->writer->insert('lfi_price_lists', ['space_id' => $spaceId, 'revision' => 1, 'created_by' => $this->access->uid(),
                    'created_at' => $this->clock->timestamp()] + $head);
                $listId = (int)$this->db->lastInsertId('*PREFIX*lfi_price_lists');
            } else {
                $this->replace($spaceId, $listId, $expectedRevision, $head);
            }
            foreach ($rules as $rule) {
                $this->writer->insert('lfi_price_rules', ['space_id' => $spaceId, 'list_id' => $listId] + $rule);
            }
            foreach ($customers as $contact) {
                $this->writer->insert('lfi_price_customers', ['space_id' => $spaceId, 'list_id' => $listId, 'contact_id' => $contact]);
            }
            $this->audit($spaceId, 'price_list.saved', 'price_list', $listId);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->lists($spaceId);
    }

    /** The price of an item for a customer, and which rule set it. @return array<string,mixed> */
    public function price(int $spaceId, int $itemId, int $contactId, int $quantity, string $on): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.read');
        if ($quantity < 1 || $quantity > 1000000) {
            throw new DomainException('invalid_price_quantity');
        }
        $on = self::date($on);
        $q = $this->query('lf_items', 'i', $spaceId);
        $q->select('i.*')->andWhere($q->expr()->eq('i.id', $q->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)));
        $item = $q->executeQuery()->fetchAssociative() ?: throw new DomainException('item_not_found');
        $chosen = $this->priceOf($spaceId, $item, $contactId, $quantity, $on);
        $rule = $chosen['rule'];
        if ($rule !== null) {
            $q = $this->query('lfi_price_lists', 'l', $spaceId);
            $q->select('l.name')->andWhere($q->expr()->eq('l.id', $q->createNamedParameter($rule['listId'], IQueryBuilder::PARAM_INT)));
            $rule['listName'] = (string)$q->executeQuery()->fetchOne();
        }
        return ['itemId' => (int)$item['id'], 'name' => (string)$item['name'], 'currency' => (string)$item['currency'], 'catalogPriceMinor' => self::catalogPrice($item),
            'unitPriceMinor' => $chosen['unitPriceMinor'], 'rule' => $rule];
    }

    /** @param array<mixed> $limits list of {role, maxBps}; null removes the limit @return array<string,mixed> */
    public function saveLimits(int $spaceId, array $limits): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.read');
        // Someone who has a limit must not be able to raise it.
        $this->access->requireRole($spaceId, 'owner');
        $values = [];
        foreach ($limits as $limit) {
            $role = is_array($limit) ? ($limit['role'] ?? null) : null;
            $max = is_array($limit) ? ($limit['maxBps'] ?? null) : null;
            if (!in_array($role, self::LIMITED, true) || isset($values[$role]) || ($max !== null && (!is_int($max) || $max < 0 || $max > PriceRules::BPS))) {
                throw new DomainException('invalid_discount_limit');
            }
            $values[$role] = $max ?? -1;
        }
        $this->db->beginTransaction();
        try {
            $q = $this->db->getQueryBuilder();
            $q->delete('lfi_discount_limits')->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))->executeStatement();
            foreach (array_filter($values, static fn(int $max): bool => $max >= 0) as $role => $max) {
                $this->writer->insert('lfi_discount_limits', ['space_id' => $spaceId, 'role' => $role, 'max_bps' => $max, 'updated_by' => $this->access->uid(),
                    'updated_at' => $this->clock->timestamp()]);
            }
            $this->audit($spaceId, 'discount_limits.saved', 'space', $spaceId);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->lists($spaceId);
    }

    /**
     * Refuse a sale that gives away more than the role of the user may. A line named like a registered item is compared with
     * the price the rules set for it; any other line only with its own price. Called by InvoiceService after it checked access.
     *
     * @param list<array<string,mixed>> $lines validated invoice lines
     */
    public function assertDiscounts(int $spaceId, int $contactId, string $on, array $lines): void {
        $limits = array_column($this->limits($spaceId), 'maxBps', 'role');
        $max = $limits === [] ? null : ($limits[$this->access->requireRole($spaceId, 'viewer')] ?? null);
        if ($max === null) {
            return;
        }
        $items = [];
        foreach (array_chunk(array_values(array_unique(array_map(static fn(array $l): string => trim((string)$l['description']), $lines))), 500) as $names) {
            $q = $this->query('lf_items', 'i', $spaceId);
            $q->select('i.*')->andWhere($q->expr()->in('i.name', $q->createNamedParameter($names, IQueryBuilder::PARAM_STR_ARRAY)));
            foreach ($q->executeQuery()->fetchAllAssociative() as $item) {
                $items[(string)$item['name']][] = $item;
            }
        }
        foreach ($lines as $line) {
            $quantity = (int)$line['quantity'];
            $unit = (int)$line['unitPriceMinor'];
            $references = array_map(fn(array $item): int => $this->priceOf($spaceId, $item, $contactId, $quantity, $on)['unitPriceMinor'],
                $items[trim((string)$line['description'])] ?? []);
            // Two items may share a name; the cheaper one is the reference.
            if (PriceRules::exceeds($references === [] ? $unit : min($references), $quantity, $unit, (int)($line['discountMinor'] ?? 0), $max)) {
                throw new DomainException('discount_limit_exceeded');
            }
        }
    }

    /** @param array<string,mixed> $item @return array{rule:?array<string,mixed>,unitPriceMinor:int} */
    private function priceOf(int $spaceId, array $item, int $contactId, int $quantity, string $on): array {
        $q = $this->query('lfi_price_rules', 'r', $spaceId);
        $day = $q->createNamedParameter($on);
        $q->select('r.list_id', 'r.min_quantity', 'r.mode', 'r.value', 'l.scope')
            ->innerJoin('r', 'lfi_price_lists', 'l', $q->expr()->andX($q->expr()->eq('l.id', 'r.list_id'), $q->expr()->eq('l.space_id', 'r.space_id')))
            ->leftJoin('l', 'lfi_price_customers', 'c', $q->expr()->andX($q->expr()->eq('c.list_id', 'l.id'), $q->expr()->eq('c.space_id', 'l.space_id'),
                $q->expr()->eq('c.contact_id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT))))
            ->andWhere($q->expr()->eq('r.item_id', $q->createNamedParameter((int)$item['id'], IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('l.status', $q->createNamedParameter('on')))
            ->andWhere($q->expr()->eq('l.currency', $q->createNamedParameter((string)$item['currency'])))
            ->andWhere($q->expr()->orX($q->expr()->isNull('l.valid_from'), $q->expr()->lte('l.valid_from', $day)))
            ->andWhere($q->expr()->orX($q->expr()->isNull('l.valid_through'), $q->expr()->gte('l.valid_through', $day)))
            ->andWhere($q->expr()->orX($q->expr()->eq('l.scope', $q->createNamedParameter('everyone')), $q->expr()->isNotNull('c.id')));
        $rules = array_map(static fn(array $r): array => ['listId' => (int)$r['list_id'], 'scope' => (string)$r['scope'], 'minQuantity' => (int)$r['min_quantity'],
            'mode' => (string)$r['mode'], 'value' => (int)$r['value']], $q->executeQuery()->fetchAllAssociative());
        return PriceRules::choose(self::catalogPrice($item), $quantity, $rules);
    }

    /** @param array<string,mixed> $item */
    private static function catalogPrice(array $item): int {
        return (int)($item['sale_price_minor'] ?? $item['unit_price_minor']);
    }

    /** @return list<array{role:string,maxBps:int}> */
    private function limits(int $spaceId): array {
        $q = $this->query('lfi_discount_limits', 'd', $spaceId);
        $q->select('d.role', 'd.max_bps')->orderBy('d.role', 'ASC');
        return array_map(static fn(array $r): array => ['role' => (string)$r['role'], 'maxBps' => (int)$r['max_bps']], $q->executeQuery()->fetchAllAssociative());
    }

    /** @param array<string,mixed> $head */
    private function replace(int $spaceId, int $listId, int $revision, array $head): void {
        $q = $this->query('lfi_price_lists', 'l', $spaceId);
        $q->select('l.id')->andWhere($q->expr()->eq('l.id', $q->createNamedParameter($listId, IQueryBuilder::PARAM_INT)));
        if ($q->executeQuery()->fetchOne() === false) {
            throw new DomainException('price_list_not_found');
        }
        $q = $this->db->getQueryBuilder();
        $q->update('lfi_price_lists')->set('revision', $q->createNamedParameter($revision + 1, IQueryBuilder::PARAM_INT));
        foreach ($head as $name => $value) {
            $q->set($name, $q->createNamedParameter($value, $value === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR));
        }
        $q->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($listId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('revision', $q->createNamedParameter($revision, IQueryBuilder::PARAM_INT)));
        if ($q->executeStatement() !== 1) {
            throw new DomainException('concurrent_change');
        }
        foreach (['lfi_price_rules', 'lfi_price_customers'] as $table) {
            $q = $this->db->getQueryBuilder();
            $q->delete($table)->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('list_id', $q->createNamedParameter($listId, IQueryBuilder::PARAM_INT)))->executeStatement();
        }
    }

    /** @param array<string,mixed> $input @return array{array<string,mixed>,list<array<string,mixed>>,list<int>} */
    private function validated(int $spaceId, array $input): array {
        $name = is_string($input['name'] ?? null) ? trim($input['name']) : '';
        $scope = $input['scope'] ?? null;
        $from = $input['validFrom'] ?? null;
        $through = $input['validThrough'] ?? null;
        $rules = $input['rules'] ?? null;
        $customers = $input['customerIds'] ?? [];
        if ($name === '' || mb_strlen($name) > 120 || preg_match('/[\x00-\x1F\x7F]/', $name) === 1 || !in_array($scope, ['everyone', 'customers'], true)
            || !is_bool($input['active'] ?? null) || ($from !== null && !is_string($from)) || ($through !== null && !is_string($through))
            || !is_array($rules) || !is_array($customers)) {
            throw new DomainException('invalid_price_list');
        }
        $from = $from === null ? null : self::date($from);
        $through = $through === null ? null : self::date($through);
        if ($from !== null && $through !== null && $through < $from) {
            throw new DomainException('invalid_price_period');
        }
        if ($rules === [] || count($rules) > self::MAX_RULES) {
            throw new DomainException('invalid_price_rule');
        }
        $clean = [];
        foreach ($rules as $rule) {
            $item = is_array($rule) ? ($rule['itemId'] ?? null) : null;
            $min = is_array($rule) ? ($rule['minQuantity'] ?? null) : null;
            $mode = is_array($rule) ? ($rule['mode'] ?? null) : null;
            $value = is_array($rule) ? ($rule['value'] ?? null) : null;
            if (!is_int($item) || !is_int($min) || $min < 1 || $min > 1000000 || !in_array($mode, PriceRules::MODES, true) || !is_int($value) || $value < 0
                || $value > ($mode === 'percent' ? PriceRules::BPS : self::MAX_PRICE) || isset($clean[$item . ':' . $min])) {
                throw new DomainException('invalid_price_rule');
            }
            $clean[$item . ':' . $min] = ['item_id' => $item, 'min_quantity' => $min, 'mode' => $mode, 'value' => $value];
        }
        $this->requireOwned($spaceId, 'lf_items', array_column($clean, 'item_id'), 'item_not_found');
        $customers = $scope === 'everyone' ? [] : array_values(array_unique($customers));
        if ($scope === 'customers' && ($customers === [] || count($customers) > self::MAX_CUSTOMERS || array_filter($customers, 'is_int') !== $customers)) {
            throw new DomainException('invalid_price_customers');
        }
        $this->requireOwned($spaceId, 'lf_contacts', $customers, 'contact_not_found');
        return [['name' => $name, 'scope' => $scope, 'status' => $input['active'] ? 'on' : 'off', 'currency' => $this->finance->currency($spaceId, self::MODULE),
            'valid_from' => $from, 'valid_through' => $through], array_values($clean), $customers];
    }

    /** @param array<int> $ids */
    private function requireOwned(int $spaceId, string $table, array $ids, string $code): void {
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return;
        }
        $q = $this->query($table, 't', $spaceId);
        $q->select($q->func()->count('*'))->andWhere($q->expr()->in('t.id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
        if ((int)$q->executeQuery()->fetchOne() !== count($ids)) {
            throw new DomainException($code);
        }
    }

    private function query(string $table, string $alias, int $spaceId): IQueryBuilder {
        $q = $this->db->getQueryBuilder();
        $q->from($table, $alias)->where($q->expr()->eq($alias . '.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        return $q;
    }

    private static function date(string $value): string {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new DomainException('invalid_date');
        }
        return $value;
    }

    private function audit(int $spaceId, string $action, string $entity, int $id): void {
        $this->writer->insert('lf_audit', ['space_id' => $spaceId, 'actor_uid' => $this->access->uid(), 'action' => $action,
            'entity' => $entity, 'entity_id' => $id, 'occurred_at' => $this->clock->timestamp()]);
    }
}
