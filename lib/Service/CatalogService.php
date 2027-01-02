<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCA\LibreFinance\Domain\Invoicing\CatalogItemPricing;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserManager;

final class CatalogService {
    /**
     * Contact list filters and their accepted values; 'all' (the default)
     * leaves the list unfiltered on that criterion.
     */
    public const CONTACT_FILTERS = [
        'kind' => ['all', 'customer', 'vendor', 'both', 'payee'],
        'status' => ['all', 'active', 'archived'],
        'account' => ['all', 'linked', 'unlinked'],
        'address' => ['all', 'complete', 'incomplete'],
        'document' => ['all', 'cpf', 'cnpj', 'none'],
    ];
    /** Contact list orders: text sorts without regard to case, a kind by its code, archived first or last. */
    private const CONTACT_ORDERS = [
        'name' => 'LOWER(name)',
        'kind' => 'kind',
        'email' => "LOWER(COALESCE(email, ''))",
        'tax_id' => "COALESCE(tax_id, '')",
        'city' => "LOWER(COALESCE(billing_city, ''))",
        'active' => 'CASE WHEN active THEN 1 ELSE 0 END',
    ];

    public function __construct(
        private IDBConnection $db,
        private WriteService $writer,
        private AccessService $access,
        private CustomFieldService $customFields,
        private IUserManager $users,
        private ContactUsageService $usage,
    ) {}

    /**
     * @param array<string,string> $filters See CONTACT_FILTERS
     * @param string $exclude 'kind' inverts the kind filter
     * @return array<string,mixed>
     */
    public function contacts(int $spaceId, int $afterId = 0, string $search = '', array $filters = [],
        string $exclude = '', string $order = 'id', string $afterKey = ''): array {
        $this->access->requireFinancialCapability($spaceId, 'contacts.read');
        foreach ($filters as $name => $value) {
            if (!in_array($value, self::CONTACT_FILTERS[$name] ?? [], true)) {
                throw new DomainException('invalid_contact_filter');
            }
        }
        $excludeKind = ListExclusions::parse($exclude, ['kind'], 'invalid_contact_filter') !== [];
        $sortKey = null;
        $desc = false;
        if ($order !== 'id') {
            if (!preg_match('/^([a-z_]+)_(asc|desc)$/D', $order, $match) || !isset(self::CONTACT_ORDERS[$match[1]])) {
                throw new DomainException('invalid_contact_filter');
            }
            [$sortKey, $desc] = [$match[1], $match[2] === 'desc'];
            if ($afterId > 0 && (mb_strlen($afterKey) > 255
                || ($sortKey === 'active' && !in_array($afterKey, ['0', '1'], true)))) {
                throw new DomainException('invalid_cursor');
            }
        }
        $key = $sortKey === null ? '' : self::CONTACT_ORDERS[$sortKey];
        $qb = $this->db->getQueryBuilder();
        $qb->select('id', 'name', 'kind', 'email', 'tax_id', 'active', 'logo_version', 'user_id', 'created_at')
            ->addSelect(...ContactProfile::columns())
            ->from('lf_contacts')
            ->where($qb->expr()->eq('space_id', $qb->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->setMaxResults(51);
        if ($sortKey === null) {
            $qb->andWhere($qb->expr()->gt('id', $qb->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
                ->orderBy('id', 'ASC');
        } else {
            // The cursor is the key as the database computes it (LOWER differs between engines).
            $qb->selectAlias($qb->createFunction($key), 'sort_key');
            KeysetOrder::order($qb, $key, 'id', $desc);
            if ($afterId > 0) {
                KeysetOrder::after($qb, $key, 'id', $desc, $sortKey === 'active' ? (int)$afterKey : $afterKey, $afterId);
            }
        }
        if (mb_strlen($search) > 120) throw new DomainException('invalid_search');
        $needle = trim($search);
        if ($needle !== '') {
            $qb->andWhere($qb->expr()->iLike('name',
                $qb->createNamedParameter('%' . $this->db->escapeLikeParameter($needle) . '%')));
        }
        $this->filterContacts($qb, $filters, $excludeKind);
        $rows = $qb->executeQuery()->fetchAllAssociative();
        $more = count($rows) > 50;
        $rows = array_slice($rows, 0, 50);
        foreach ($rows as &$row) {
            $row['id'] = (int)$row['id'];
            $row['active'] = (bool)$row['active'];
            $row['logo_version'] = $row['logo_version'] === null ? null : (int)$row['logo_version'];
            $row['profile'] = ContactProfile::fromRow($row);
            foreach (ContactProfile::columns() as $column) {
                unset($row[$column]);
            }
        }
        unset($row);
        $values = $this->customFields->valuesForEntities($spaceId, 'contact', array_column($rows, 'id'));
        $used = $this->usage->lastUsed($spaceId, array_map('intval', array_column($rows, 'created_at', 'id')));
        foreach ($rows as &$row) {
            $row['last_used_on'] = $used[$row['id']]['on'];
            $row['has_planned'] = $used[$row['id']]['planned'];
            $row['custom_fields'] = $values[$row['id']] ?? [];
        }
        unset($row);
        $last = $rows === [] ? null : end($rows);
        $nextKey = $more && $sortKey !== null ? (string)$last['sort_key'] : null;
        foreach ($rows as &$row) {
            unset($row['sort_key']);
        }
        unset($row);
        return ['contacts' => $rows, 'nextAfterId' => $more ? (int)$last['id'] : null, 'nextAfterKey' => $nextKey];
    }

    /** @return array<string,mixed> */
    public function createContact(int $spaceId, string $name, string $kind, ?string $email, ?string $taxId,
        array $customFields = [], array $profile = [], bool $active = true, ?string $userId = null): array {
        $this->access->requireFinancialCapability($spaceId, 'contacts.manage');
        $name = $this->requiredName($name);
        if (!in_array($kind, ['customer', 'vendor', 'both', 'payee'], true)) {
            throw new DomainException('invalid_contact_kind');
        }
        $email = $this->normalizeEmail($email);
        $taxId = $this->normalizeTaxId($taxId);
        $profileColumns = ContactProfile::patch($profile);
        $account = $this->contactAccount($userId);
        $uid = $this->access->uid();
        $id = $this->inRootTransaction(function () use ($spaceId, $customFields, $name, $kind,
            $email, $taxId, $profileColumns, $uid, $active, $account): int {
            // First statement is the workspace lock (inside validateValues), serialized
            // with required-definition creation.
            $custom = $this->customFields->validateValues($spaceId, $customFields, true, 0, 'contact', true);
            $this->writer->insert('lf_contacts', [
                'space_id' => $spaceId, 'name' => $name, 'kind' => $kind,
                'email' => $email, 'tax_id' => $taxId, 'active' => $active ? 1 : 0,
                'user_id' => $account,
                ...$profileColumns,
                'created_by' => $uid, 'created_at' => time(),
            ]);
            $id = (int)$this->db->lastInsertId('*PREFIX*lf_contacts');
            $this->customFields->saveValues($spaceId, $id, $custom, 'contact');
            $this->movePortalAccess($spaceId, $id, null, $account);
            $this->audit($spaceId, 'contact.created', 'contact', $id);
            return $id;
        });
        return ['id' => $id, 'name' => $name, 'kind' => $kind,
            'email' => $email, 'tax_id' => $taxId, 'active' => $active, 'logo_version' => null,
            'user_id' => $account,
            'profile' => ContactProfile::fromRow($profileColumns),
            'custom_fields' => $this->customFields->valuesForEntities($spaceId, 'contact', [$id])[$id] ?? []];
    }

    /** @return array<string,mixed> */
    public function updateContact(int $spaceId, int $contactId, string $name, string $kind, ?string $email, ?string $taxId,
        ?bool $active, array $customFields = [], array $profile = [], ?string $userId = null): array {
        $this->access->requireFinancialCapability($spaceId, 'contacts.manage');
        $name = $this->requiredName($name);
        if (!in_array($kind, ['customer', 'vendor', 'both', 'payee'], true)) {
            throw new DomainException('invalid_contact_kind');
        }
        $email = $this->normalizeEmail($email);
        $taxId = $this->normalizeTaxId($taxId);
        $profileColumns = ContactProfile::patch($profile);
        $account = $this->contactAccount($userId);
        $this->db->beginTransaction();
        try {
            // Locked: two account changes at once must not leave the portal access of the first one behind.
            $existing = $this->find($spaceId, 'lf_contacts', $contactId, $userId !== null);
            if ($existing === null) {
                throw new DomainException('contact_not_found');
            }
            $custom = $this->customFields->validateValues($spaceId, $customFields, false, $contactId, 'contact');
            $this->writer->update('lf_contacts', [
                'name' => $name, 'kind' => $kind, 'email' => $email,
                'tax_id' => $taxId,
                // Omission means no lifecycle change, even if another
                // manager archived/restored the contact after it was loaded.
                ...($active === null ? [] : ['active' => $active ? 1 : 0]),
                ...($userId === null ? [] : ['user_id' => $account]),
                ...$profileColumns,
            ], ['id' => $contactId, 'space_id' => $spaceId]);
            $this->customFields->saveValues($spaceId, $contactId, $custom, 'contact');
            if ($userId !== null) {
                $this->movePortalAccess($spaceId, $contactId, $existing['user_id'] ?? null, $account);
            }
            $this->audit($spaceId, 'contact.updated', 'contact', $contactId);
            $saved = $this->contact($spaceId, $contactId);
            $this->db->commit();
            return $saved;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * One contact as the contact API returns it; the caller has checked access.
     *
     * @return array<string,mixed>
     */
    public function contact(int $spaceId, int $contactId): array {
        $saved = $this->find($spaceId, 'lf_contacts', $contactId) ?? throw new DomainException('contact_not_found');
        return ['id' => $contactId, 'name' => (string)$saved['name'], 'kind' => (string)$saved['kind'],
            'email' => $saved['email'] === null ? null : (string)$saved['email'],
            'tax_id' => $saved['tax_id'] === null ? null : (string)$saved['tax_id'], 'active' => (bool)$saved['active'],
            'logo_version' => ($saved['logo_version'] ?? null) === null ? null : (int)$saved['logo_version'],
            'user_id' => ($saved['user_id'] ?? null) === null ? null : (string)$saved['user_id'],
            'profile' => ContactProfile::fromRow($saved),
            'custom_fields' => $this->customFields->valuesForEntities($spaceId, 'contact', [$contactId])[$contactId] ?? []];
    }

    /** Nextcloud account named by a request; empty means none. */
    private function contactAccount(?string $userId): ?string {
        $userId = trim((string)$userId);
        if ($userId === '') {
            return null;
        }
        // The account's own spelling: user ids are matched case-insensitively.
        return $this->users->get($userId)?->getUID() ?? throw new DomainException('user_not_found');
    }

    /**
     * The contact's own account sees the contact's documents in the portal, and stops seeing them when it is
     * no longer the contact's. An unchanged account changes nothing, so an access revoked in the portal
     * settings stays revoked.
     */
    private function movePortalAccess(int $spaceId, int $contactId, ?string $from, ?string $to): void {
        if ($from === $to) {
            return;
        }
        if ($from !== null) {
            $qb = $this->db->getQueryBuilder();
            $qb->delete('lf_portal_grants')
                ->where($qb->expr()->eq('space_id', $qb->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($qb->expr()->eq('contact_id', $qb->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)))
                ->andWhere($qb->expr()->eq('uid', $qb->createNamedParameter($from)));
            $qb->executeStatement();
        }
        // Workspaces of a SaaS environment have no portal.
        if ($to !== null && !$this->access->isSaasWorkspace($spaceId)) {
            $this->db->insertIgnoreConflict('lf_portal_grants', ['space_id' => $spaceId, 'uid' => $to,
                'contact_id' => $contactId, 'created_by' => $this->access->uid(), 'created_at' => time()]);
        }
    }

    /** A deleted account leaves its contacts, so a re-created one with the same id is not taken for them. */
    public function forgetUser(string $uid): void {
        $qb = $this->db->getQueryBuilder();
        $qb->update('lf_contacts')->set('user_id', $qb->createNamedParameter(null))
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)));
        $qb->executeStatement();
    }

    /** @return array<string,mixed> */
    public function items(int $spaceId, int $afterId = 0, string $search = ''): array {
        $this->access->requireFinancialCapability($spaceId, 'items.read');
        $qb = $this->db->getQueryBuilder();
        $qb->select('id', 'sku', 'name', 'kind', 'description', 'unit_price_minor', 'currency', 'active',
            'unit_code', 'unit_label', 'sale_price_minor', 'purchase_price_minor', 'barcode')
            ->from('lf_items')
            ->where($qb->expr()->eq('space_id', $qb->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->gt('id', $qb->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC')
            ->setMaxResults(51);
        if (mb_strlen($search) > 120) throw new DomainException('invalid_search');
        $needle = trim($search);
        if ($needle !== '') {
            // A scanned barcode finds its item; anything else is part of a name.
            $qb->andWhere($qb->expr()->orX(
                $qb->expr()->iLike('name', $qb->createNamedParameter('%' . $this->db->escapeLikeParameter($needle) . '%')),
                $qb->expr()->eq('barcode', $qb->createNamedParameter($needle))));
        }
        $rows = $qb->executeQuery()->fetchAllAssociative();
        $more = count($rows) > 50;
        $rows = array_slice($rows, 0, 50);
        foreach ($rows as &$row) {
            $row['id'] = (int)$row['id'];
            $row['active'] = (bool)$row['active'];
            $row['unit_price_minor'] = (int)$row['unit_price_minor'];
            $row = [...$row, ...$this->pricingFromRow($row),
                'pricing_mapping' => CatalogItemPricing::MAPPING_VERSION];
        }
        unset($row);
        $values = $this->customFields->valuesForEntities($spaceId, 'item', array_column($rows, 'id'));
        foreach ($rows as &$row) { $row['custom_fields'] = $values[$row['id']] ?? []; }
        unset($row);
        return ['items' => $rows, 'nextAfterId' => $more ? (int)end($rows)['id'] : null];
    }

    /** @return array<string,mixed> */
    public function createItem(
        int $spaceId, string $sku, string $name, string $kind,
        int $unitPriceMinor, ?string $description, array $customFields = [],
        array $pricing = [],
    ): array {
        $this->access->requireFinancialCapability($spaceId, 'items.manage');
        $sku = $this->sku($sku);
        $name = $this->requiredName($name);
        $kind = $this->itemKind($kind);
        $this->unitPrice($unitPriceMinor);
        $description = $this->description($description);
        $this->pricingKeys($pricing);
        $extra = $this->normalizedPricing($kind, $unitPriceMinor, $pricing);
        $currency = $this->currency($spaceId);
        try {
            $id = $this->inRootTransaction(function () use ($spaceId, $customFields, $sku, $name, $kind,
                $description, $unitPriceMinor, $currency, $extra): int {
                // First statement is the workspace lock (inside validateValues), serialized
                // with required-definition creation.
                $custom = $this->customFields->validateValues($spaceId, $customFields, true, 0, 'item', true);
                $this->writer->insert('lf_items', [
                    'space_id' => $spaceId, 'sku' => $sku, 'name' => $name, 'kind' => $kind,
                    'description' => $description, 'unit_price_minor' => $unitPriceMinor,
                    'currency' => $currency, 'active' => 1, ...$extra,
                    'created_by' => $this->access->uid(), 'created_at' => time(),
                ]);
                $id = (int)$this->db->lastInsertId('*PREFIX*lf_items');
                $this->customFields->saveValues($spaceId, $id, $custom, 'item');
                $this->audit($spaceId, 'item.created', 'item', $id);
                return $id;
            });
        } catch (\Throwable $e) {
            if ($e instanceof \OCP\DB\Exception && $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw new DomainException($this->conflict($spaceId, 0, $extra['barcode']), previous: $e);
            }
            throw $e;
        }
        return ['id' => $id, 'sku' => $sku, 'name' => $name, 'kind' => $kind,
            'description' => $description, 'unit_price_minor' => $unitPriceMinor,
            'currency' => $currency, 'active' => true, ...$extra,
            'pricing_mapping' => CatalogItemPricing::MAPPING_VERSION,
            'custom_fields' => $this->customFields->valuesForEntities($spaceId, 'item', [$id])[$id] ?? []];
    }

    /**
     * Runs $body in its own root transaction and commits it. A recognized lock failure
     * (including one raised by COMMIT) rolls the attempt back and is retried a bounded
     * number of times; exhaustion is a stable retryable 409 concurrent_change. A caller
     * already inside a transaction is never retried (the outer unit cannot be replayed),
     * and a failure that is not a recognized lock condition is never retried.
     * $body must not do work after its last write; the commit is the last step here.
     *
     * @template T
     * @param callable():T $body
     * @return T
     */
    private function inRootTransaction(callable $body): mixed {
        $root = !$this->db->inTransaction();
        for ($attempt = 1;; $attempt++) {
            $this->db->beginTransaction();
            try {
                $result = $body();
                $this->db->commit();
                return $result;
            } catch (\Throwable $e) {
                try {
                    $this->db->rollBack();
                } catch (\Throwable) {
                    // A failed COMMIT can leave the driver transaction active even when
                    // DBAL has reset its nesting level (SQLite DELETE journal mode).
                    // Never retry on that connection or close a caller's outer transaction.
                    if ($root) {
                        try {
                            $this->db->close();
                        } catch (\Throwable) {
                            // Cleanup is uncertain: do not attempt another write.
                            throw $e;
                        }
                    }
                }
                if (!$root || !AccountReferenceGuard::isRetryableLockFailure($e)) {
                    throw $e;
                }
                if ($attempt >= 3) {
                    throw new DomainException('concurrent_change', previous: $e);
                }
                usleep(25000 * $attempt);
            }
        }
    }

    /** @return array<string,mixed> */
    public function updateItem(
        int $spaceId, int $itemId, string $sku, string $name, string $kind,
        int $unitPriceMinor, ?string $description, bool $active,
        array $customFields = [], array $pricing = [],
    ): array {
        $this->access->requireFinancialCapability($spaceId, 'items.manage');
        $sku = $this->sku($sku);
        $name = $this->requiredName($name);
        $kind = $this->itemKind($kind);
        $this->unitPrice($unitPriceMinor);
        $description = $this->description($description);
        $this->pricingKeys($pricing);
        $this->db->beginTransaction();
        try {
            $existing = $this->find($spaceId, 'lf_items', $itemId, true);
            if ($existing === null) {
                throw new DomainException('item_not_found');
            }
            if ($kind !== 'product' && $this->tracksStock($spaceId, $itemId)) {
                throw new DomainException('item_tracks_stock');
            }
            // Omitted keys keep stored values; explicit null clears; 0 is kept as free.
            $extra = $this->normalizedPricing($kind, $unitPriceMinor,
                [...$this->pricingFromRow($existing), ...$pricing]);
            $custom = $this->customFields->validateValues($spaceId, $customFields, false, $itemId, 'item');
            $this->writer->update('lf_items', [
                'sku' => $sku, 'name' => $name, 'kind' => $kind,
                'description' => $description, 'unit_price_minor' => $unitPriceMinor,
                'active' => $active ? 1 : 0, ...$extra,
            ], ['id' => $itemId, 'space_id' => $spaceId]);
            $this->customFields->saveValues($spaceId, $itemId, $custom, 'item');
            $this->audit($spaceId, 'item.updated', 'item', $itemId);
            $this->db->commit();
            return ['id' => $itemId, 'sku' => $sku, 'name' => $name, 'kind' => $kind,
                'description' => $description, 'unit_price_minor' => $unitPriceMinor,
                'currency' => (string)$existing['currency'], 'active' => $active, ...$extra,
                'pricing_mapping' => CatalogItemPricing::MAPPING_VERSION,
                'custom_fields' => $this->customFields->valuesForEntities($spaceId, 'item', [$itemId])[$itemId] ?? []];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            if ($e instanceof \OCP\DB\Exception && $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw new DomainException($this->conflict($spaceId, $itemId, $extra['barcode'] ?? null), previous: $e);
            }
            throw $e;
        }
    }

    private function requiredName(string $name): string {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 160) {
            throw new DomainException('invalid_name');
        }
        return $name;
    }

    private function sku(string $value): string {
        $value = strtoupper(trim($value));
        if (!preg_match('/^[A-Z0-9._-]{1,48}$/', $value)) {
            throw new DomainException('invalid_sku');
        }
        return $value;
    }

    private function itemKind(string $kind): string {
        if (!in_array($kind, ['product', 'service'], true)) {
            throw new DomainException('invalid_item_kind');
        }
        return $kind;
    }

    private function unitPrice(int $price): void {
        if ($price < 0 || $price > 9000000000000) {
            throw new DomainException('invalid_unit_price');
        }
    }

    private const PRICING_KEYS = ['unit_code', 'unit_label', 'sale_price_minor', 'purchase_price_minor'];
    /** Optional keys of the same request: the prices and the barcode. */
    private const OPTIONAL_KEYS = [...self::PRICING_KEYS, 'barcode'];

    /** @param array<string,mixed> $pricing */
    private function pricingKeys(array $pricing): void {
        foreach (array_keys($pricing) as $key) {
            if (!in_array($key, self::OPTIONAL_KEYS, true)) {
                throw new DomainException('invalid_item_pricing');
            }
        }
    }

    /**
     * @param array<string,mixed> $pricing
     * @return array<string,mixed> the optional storage columns, validated
     */
    private function normalizedPricing(string $kind, int $unitPriceMinor, array $pricing): array {
        $n = CatalogItemPricing::normalize([
            'kind' => $kind, 'unit_price_minor' => $unitPriceMinor,
            ...array_intersect_key($pricing, array_flip(self::PRICING_KEYS)),
        ]);
        return array_intersect_key($n, array_flip(self::PRICING_KEYS)) + ['barcode' => self::barcode($pricing['barcode'] ?? null)];
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed> NULL stays NULL (missing); never inferred from the legacy price
     */
    private function pricingFromRow(array $row): array {
        $out = [];
        foreach (self::OPTIONAL_KEYS as $key) {
            $v = $row[$key] ?? null;
            $out[$key] = $v === null ? null : (str_ends_with($key, '_minor') ? (int)$v : (string)$v);
        }
        return $out;
    }

    /** As printed on the label: text, so leading zeros count. */
    private static function barcode(mixed $value): ?string {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }
        if (!is_string($value) || !preg_match('/^[\x21-\x7E]{1,64}$/D', trim($value))) {
            throw new DomainException('invalid_barcode');
        }
        return trim($value);
    }

    /** Which of the two unique values of an item is taken. */
    private function conflict(int $spaceId, int $itemId, ?string $barcode): string {
        // Inside a caller's own transaction the database may refuse further reads after the violation.
        if ($barcode === null || $this->db->inTransaction()) {
            return 'sku_conflict';
        }
        $qb = $this->db->getQueryBuilder();
        $qb->select('id')->from('lf_items')
            ->where($qb->expr()->eq('space_id', $qb->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('barcode', $qb->createNamedParameter($barcode)))
            ->andWhere($qb->expr()->neq('id', $qb->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)));
        return $qb->executeQuery()->fetchOne() === false ? 'sku_conflict' : 'barcode_conflict';
    }

    /** Services have no stock, so a product that tracks it stays a product. */
    private function tracksStock(int $spaceId, int $itemId): bool {
        $qb = $this->db->getQueryBuilder();
        $qb->select('id')->from('lfs_products')
            ->where($qb->expr()->eq('space_id', $qb->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('item_id', $qb->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('tracked', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)));
        return $qb->executeQuery()->fetchOne() !== false;
    }

    private function description(?string $text): ?string {
        $text = trim($text ?? '');
        if (mb_strlen($text) > 4000) {
            throw new DomainException('invalid_description');
        }
        return $text !== '' ? $text : null;
    }

    private function normalizeEmail(?string $email): ?string {
        $email = trim($email ?? '');
        if ($email === '') {
            return null;
        }
        if (strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new DomainException('invalid_email');
        }
        return $email;
    }

    /** @param array<string,string> $filters Already validated against CONTACT_FILTERS */
    private function filterContacts(IQueryBuilder $qb, array $filters, bool $excludeKind): void {
        $x = $qb->expr();
        $filled = fn(string $column) => $x->andX($x->isNotNull($column),
            $x->neq($column, $qb->createNamedParameter('')));
        $blank = fn(string $column) => $x->orX($x->isNull($column),
            $x->eq($column, $qb->createNamedParameter('')));
        // A customer filter also shows contacts that are customer and supplier.
        $kinds = ['customer' => ['customer', 'both'], 'vendor' => ['vendor', 'both'],
            'both' => ['both'], 'payee' => ['payee']][$filters['kind'] ?? 'all'] ?? null;
        if ($kinds !== null) {
            $kinds = $qb->createNamedParameter($kinds, IQueryBuilder::PARAM_STR_ARRAY);
            $qb->andWhere($excludeKind ? $x->notIn('kind', $kinds) : $x->in('kind', $kinds));
        }
        $status = $filters['status'] ?? 'all';
        if ($status !== 'all') {
            $qb->andWhere($x->eq('active',
                $qb->createNamedParameter($status === 'active' ? 1 : 0, IQueryBuilder::PARAM_INT)));
        }
        $account = $filters['account'] ?? 'all';
        if ($account !== 'all') {
            $qb->andWhere($account === 'linked' ? $filled('user_id') : $blank('user_id'));
        }
        // Complete means what a fiscal document needs: street, city, state and postal code.
        $address = $filters['address'] ?? 'all';
        $parts = ['billing_line1', 'billing_city', 'billing_region', 'billing_postal_code'];
        if ($address === 'complete') {
            $qb->andWhere($x->andX(...array_map($filled, $parts)));
        } elseif ($address === 'incomplete') {
            $qb->andWhere($x->orX(...array_map($blank, $parts)));
        }
        // CPF and CNPJ by shape, plain digits or the usual punctuation. The
        // identifier is display-only, so the verification digits are not checked.
        $document = $filters['document'] ?? 'all';
        if ($document === 'none') {
            $qb->andWhere($blank('tax_id'));
        } elseif ($document !== 'all') {
            [$plain, $masked] = $document === 'cpf' ? [11, '___.___.___-__'] : [14, '__.___.___/____-__'];
            $unpunctuated = $x->andX(
                $x->like('tax_id', $qb->createNamedParameter(str_repeat('_', $plain))),
                ...array_map(fn(string $mark) => $x->notLike('tax_id',
                    $qb->createNamedParameter('%' . $mark . '%')), ['.', '-', '/']));
            $qb->andWhere($x->orX($unpunctuated, $x->like('tax_id', $qb->createNamedParameter($masked))));
        }
    }

    private function normalizeTaxId(?string $taxId): ?string {
        $taxId = trim($taxId ?? '');
        if ($taxId === '') {
            return null;
        }
        // Display-only identifier, never assume a CPF/CNPJ is fiscally valid.
        if (strlen($taxId) > 40 || !preg_match('/^[A-Za-z0-9.\/-]+$/', $taxId)) {
            throw new DomainException('invalid_tax_id');
        }
        return $taxId;
    }

    /** @return array<string,mixed>|null */
    private function find(int $spaceId, string $table, int $id, bool $lock = false): ?array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($table)
            ->where($qb->expr()->eq('space_id', $qb->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
        // SQLite takes its write lock on write; FOR UPDATE is unsupported there.
        if ($lock && $this->db->getDatabaseProvider() !== IDBConnection::PLATFORM_SQLITE) {
            $qb->forUpdate();
        }
        return $qb->executeQuery()->fetchAssociative() ?: null;
    }

    private function currency(int $spaceId): string {
        $qb = $this->db->getQueryBuilder();
        $qb->select('currency')->from('lf_spaces')
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $currency = $qb->executeQuery()->fetchOne();
        if ($currency === false) {
            throw new DomainException('space_not_found');
        }
        return (string)$currency;
    }

    private function audit(int $spaceId, string $action, string $entity, int $id): void {
        $this->writer->insert('lf_audit', [
            'space_id' => $spaceId, 'actor_uid' => $this->access->uid(),
            'action' => $action, 'entity' => $entity, 'entity_id' => $id,
            'occurred_at' => time(),
        ]);
    }
}
