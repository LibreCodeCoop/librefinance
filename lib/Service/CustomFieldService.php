<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Finance Field Studio v2, inspired by LibreCode's AGPL-licensed Field Studio.
 * A bounded, typed metadata extension; never a dynamic SQL or code executor.
 * All field definitions and values are scoped to the authenticated finance space.
 */
final class CustomFieldService {
    private const ENTITIES = ['company', 'contact', 'item', 'journal', 'invoice', 'bill'];
    /** Items of a document (values keyed by the invoice line id): only module apps define fields there. */
    private const LINE_ENTITIES = ['invoice_line', 'bill_line'];
    private const TYPES = ['text', 'textarea', 'email', 'url', 'integer', 'number',
        'date', 'boolean', 'select'];
    /**
     * Capabilities to write module field values beside a record (setModuleValues): a value never
     * changes amounts or postings, like the category of a posted movement.
     */
    private const VALUE_WRITE_CAPABILITIES = [
        'journal' => 'ledger.post', 'invoice' => 'invoice.manage', 'bill' => 'invoice.manage',
        'invoice_line' => 'invoice.manage', 'bill_line' => 'invoice.manage',
        'contact' => 'contacts.manage', 'item' => 'items.manage', 'company' => 'companies.manage',
    ];
    /** Record table of each entity kind, with the document kind of an invoice row or its line. */
    private const RECORD_TABLES = [
        'journal' => ['lf_journals', null], 'contact' => ['lf_contacts', null], 'item' => ['lf_items', null],
        'company' => ['lf_companies', null], 'invoice' => ['lfi_invoices', 'invoice'], 'bill' => ['lfi_invoices', 'bill'],
        'invoice_line' => ['lfi_invoice_lines', 'invoice'], 'bill_line' => ['lfi_invoice_lines', 'bill'],
    ];
    /** Filter values that match any value and no value (cleared or never set). */
    public const FILTER_ANY = '__any__';
    public const FILTER_NONE = '__none__';
    public const FILTERS_MAX = 5;

    /** @var array<int,true> workspaces whose module fields were synced in this request */
    private array $synced = [];

    public function __construct(private IDBConnection $db,
        private AccessService $access, private WriteService $write,
        private ModuleFieldRegistry $moduleFields, private LoggerInterface $logger) {}

    public function list(int $spaceId, string $entityKind = 'company'): array {
        self::entity($entityKind);
        $role = $this->access->requireFinancialCapability($spaceId, 'custom_fields.read');
        $fields = $this->definitions($spaceId, $entityKind);
        if (AccessService::rank($role) < AccessService::rank('manager')) {
            $fields = array_values(array_filter($fields, static fn(array $f): bool => $f['apiVisible'] && $f['active']));
        }
        return ['fields' => $this->withDefaultSources($spaceId, $fields), 'entityKind' => $entityKind,
            'supportedEntities' => self::ENTITIES, 'supportedTypes' => self::TYPES];
    }

    /**
     * Resolves the defaultFrom of module fields to the id of the contact field it names (same app
     * and key), so a form can prefill the value from the chosen contact.
     *
     * @param list<array<string,mixed>> $fields
     * @return list<array<string,mixed>>
     */
    private function withDefaultSources(int $spaceId, array $fields): array {
        $needs = array_filter($fields, static fn(array $f): bool => $f['defaultFrom'] !== null);
        if ($needs === []) {
            return $fields;
        }
        $contactFields = $this->definitions($spaceId, 'contact');
        foreach ($fields as &$field) {
            if ($field['defaultFrom'] === null) {
                continue;
            }
            $source = self::moduleFieldIn($contactFields, (string)$field['ownerApp'], (string)$field['defaultFrom']['key']);
            $field['defaultFrom']['fieldId'] = $source !== null && $source['active'] ? $source['id'] : null;
        }
        unset($field);
        return $fields;
    }

    /** @param list<array<string,mixed>> $fields */
    private static function moduleFieldIn(array $fields, string $appId, string $key): ?array {
        foreach ($fields as $field) {
            if ($field['ownerApp'] === $appId && $field['key'] === $key) {
                return $field;
            }
        }
        return null;
    }

    /**
     * Brings the module-owned definitions of the workspace in step with the fields that enabled apps
     * register (see ModuleFieldSync), at most once per request. Concurrent requests serialize on the
     * workspace row. Inside the caller's transaction it runs only when $inTransaction says so (a
     * module reading its own field through FinanceApi): the writes then join that transaction.
     */
    private function syncModuleFields(int $spaceId, bool $inTransaction = false): void {
        if (isset($this->synced[$spaceId]) || (!$inTransaction && $this->db->inTransaction())) {
            return;
        }
        $this->synced[$spaceId] = true;
        $descriptors = $this->moduleFields->fields();
        if ($descriptors === [] && !$this->hasModuleFields($spaceId)) {
            return;
        }
        $complete = $this->moduleFields->complete();
        $failed = $this->moduleFields->failedApps();
        $plan = ModuleFieldSync::plan($descriptors, $this->storedRows($spaceId), $complete, $failed);
        if ($plan['insert'] === [] && $plan['update'] === []) {
            $this->logSkipped($spaceId, $plan['skipped']);
            return;
        }
        $this->db->beginTransaction();
        try {
            $this->lockWorkspace($spaceId);
            // Decide again on a current read under the lock: a concurrent request may have synced.
            $plan = ModuleFieldSync::plan($descriptors, $this->storedRows($spaceId, true), $complete, $failed);
            $now = time();
            foreach ($plan['insert'] as $row) {
                $this->write->insert('lf_custom_fields', ['space_id' => $spaceId] + $row + [
                    'required' => false, 'visible' => true, 'api_visible' => true, 'column_span' => 12,
                    'created_at' => $now, 'updated_at' => $now]);
            }
            foreach ($plan['update'] as $change) {
                $this->write->update('lf_custom_fields', $change['values'] + ['updated_at' => $now],
                    ['space_id' => $spaceId, 'id' => $change['id']]);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        $this->logSkipped($spaceId, $plan['skipped']);
    }

    /** @param list<array{kind:string,key:string,app:string,reason:string}> $skipped */
    private function logSkipped(int $spaceId, array $skipped): void {
        foreach ($skipped as $field) {
            $this->logger->warning('Module field not added to the workspace: ' . $field['reason'],
                ['spaceId' => $spaceId, 'entityKind' => $field['kind'], 'key' => $field['key'], 'app' => $field['app']]);
        }
    }

    private function hasModuleFields(int $spaceId): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_custom_fields')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->isNotNull('owner_app'))->setMaxResults(1);
        return $q->executeQuery()->fetchOne() !== false;
    }

    /** @return list<array<string,mixed>> every definition row of the workspace, all kinds */
    private function storedRows(int $spaceId, bool $lock = false): array {
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'entity_kind', 'field_key', 'owner_app', 'field_type', 'label', 'help_text',
            'section_label', 'applies_to', 'default_from', 'options_json', 'sort_order', 'active',
            'module_id')
            ->from('lf_custom_fields')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC');
        if ($lock && $this->db->getDatabaseProvider() !== IDBConnection::PLATFORM_SQLITE) {
            $q->forUpdate();
        }
        return $q->executeQuery()->fetchAllAssociative();
    }

    /** @return list<array<string,mixed>> */
    private function definitions(int $spaceId, string $entityKind, bool $lock = false): array {
        return array_map(static fn(array $r): array => self::definitionOf($r),
            $this->definitionRows($spaceId, $entityKind, $lock));
    }

    /** @return list<array<string,mixed>> the stored rows behind definitions() */
    private function definitionRows(int $spaceId, string $entityKind, bool $lock = false): array {
        $this->syncModuleFields($spaceId);
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lf_custom_fields')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('entity_kind', $q->createNamedParameter($entityKind)))
            ->orderBy('sort_order', 'ASC')->addOrderBy('id', 'ASC')->setMaxResults(31);
        // A locking read is a current read (MySQL REPEATABLE READ would otherwise count a
        // stale snapshot). SQLite has no FOR UPDATE; its write lock was taken by lockWorkspace().
        if ($lock && $this->db->getDatabaseProvider() !== IDBConnection::PLATFORM_SQLITE) {
            $q->forUpdate();
        }
        $rows = $q->executeQuery()->fetchAllAssociative();
        if (count($rows) > 30) { throw new DomainException('custom_field_limit'); }
        // A module field exists only while its app is enabled for the user; its values are kept.
        return array_values(array_filter($rows, fn(array $r): bool => ($r['owner_app'] ?? null) === null
            || $this->moduleFields->ownerEnabled((string)$r['owner_app'])));
    }

    /** @return array<string,mixed> the API shape of one definition row */
    private static function definitionOf(array $r): array {
        $owner = ($r['owner_app'] ?? null) !== null ? (string)$r['owner_app'] : null;
        $default = ($r['default_from'] ?? null) !== null ? json_decode((string)$r['default_from'], true) : null;
        return [
            'id' => (int)$r['id'], 'entityKind' => (string)$r['entity_kind'],
            'key' => (string)$r['field_key'], 'label' => (string)$r['label'],
            'type' => (string)$r['field_type'], 'required' => (bool)$r['required'],
            'active' => (bool)$r['active'], 'visible' => (bool)$r['visible'],
            'apiVisible' => (bool)$r['api_visible'],
            'help' => $r['help_text'] !== null ? (string)$r['help_text'] : null,
            'sortOrder' => (int)$r['sort_order'], 'columnSpan' => (int)$r['column_span'],
            'options' => json_decode($r['options_json'] ?? '[]', true) ?: [],
            // Module fields: owned by an app, which the user cannot rename, change or deactivate.
            'ownerApp' => $owner,
            'sectionLabel' => $owner !== null ? (string)($r['section_label'] ?? $owner) : null,
            'appliesTo' => ($r['applies_to'] ?? null) !== null ? (string)$r['applies_to'] : 'any',
            'defaultFrom' => is_array($default) && isset($default['entity'], $default['key'])
                ? ['entity' => (string)$default['entity'], 'key' => (string)$default['key']] : null,
        ];
    }

    public function create(int $spaceId, string $key, string $label, string $type,
        bool $required = false, array $options = [], string $entityKind = 'company',
        bool $visible = true, ?string $help = null, int $sortOrder = 0,
        int $columnSpan = 12, ?bool $apiVisible = null,
        bool $rejectIfEntitiesExist = false): array {
        $this->access->requireFinancialCapability($spaceId, 'custom_fields.manage');
        // Preserve the pre-v3 contract: hidden fields were also withheld from
        // non-manager API readers. API-only disclosure requires explicit opt-in.
        $apiVisible ??= $visible;
        self::entity($entityKind);
        // Document items carry only the fields of module apps (RegisterModuleFieldsEvent).
        if (in_array($entityKind, self::LINE_ENTITIES, true)) {
            throw new DomainException('invalid_custom_field_entity');
        }
        $key = strtolower(trim($key));
        $label = trim($label);
        self::metadata($key, $label, $type, $required, $visible, $help, $sortOrder, $columnSpan);
        if ($required && !$apiVisible) { throw new DomainException('invalid_custom_field'); }
        $options = self::validOptions($type, $options);
        $now = time();
        $this->db->beginTransaction();
        try {
            // Serialize every definition creation (native and import) of the workspace BEFORE
            // the 30-definition count: the same-value UPDATE on the workspace row is the first
            // statement, so a concurrent creator either committed first (and the locking count
            // below, a current read, sees it) or waits for this transaction. On PostgreSQL
            // REPEATABLE READ a creator committed after an outer snapshot fails closed (40001).
            $this->lockWorkspace($spaceId);
            $this->access->requireFinancialCapability($spaceId, 'custom_fields.manage');
            if (count($this->definitions($spaceId, $entityKind, true)) >= 30) {
                throw new DomainException('custom_field_limit');
            }
            // Import population guard, decided under the same workspace lock that native entity
            // creation takes (validateValues with $serialize) and with a current read: an entity
            // either committed before this point (seen here) or must wait and then validate
            // against this committed required definition.
            if ($required && $rejectIfEntitiesExist && $this->entitiesExist($spaceId, $entityKind)) {
                throw new DomainException('custom_field_entities_exist');
            }
            $this->write->insert('lf_custom_fields', [
                'space_id' => $spaceId, 'entity_kind' => $entityKind,
                'field_key' => $key, 'label' => $label, 'field_type' => $type,
                'required' => $required, 'visible' => $visible,
                'api_visible' => $apiVisible, 'active' => true,
                'help_text' => $help !== null && trim($help) !== '' ? trim($help) : null,
                'sort_order' => $sortOrder, 'column_span' => $columnSpan,
                'options_json' => json_encode($options, JSON_THROW_ON_ERROR),
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $id = (int)$this->db->lastInsertId('*PREFIX*lf_custom_fields');
            $this->audit($spaceId, $id, 'custom_field.created');
            $this->db->commit();
            return ['id' => $id, 'entityKind' => $entityKind, 'key' => $key,
                'label' => $label, 'type' => $type, 'required' => $required,
                'visible' => $visible, 'apiVisible' => $apiVisible,
                'active' => true, 'help' => $help,
                'sortOrder' => $sortOrder, 'columnSpan' => $columnSpan,
                'options' => $options, 'ownerApp' => null, 'sectionLabel' => null,
                'appliesTo' => 'any', 'defaultFrom' => null];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            if ($e instanceof \OCP\DB\Exception &&
                $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw new DomainException('custom_field_key_conflict', previous: $e);
            }
            throw $e;
        }
    }

    public function update(int $spaceId, int $fieldId, string $label,
        bool $required = false, bool $active = true, string $entityKind = 'company',
        ?bool $visible = null, ?string $help = null, ?int $sortOrder = null,
        ?int $columnSpan = null, ?bool $apiVisible = null): array {
        $this->access->requireFinancialCapability($spaceId, 'custom_fields.manage');
        self::entity($entityKind);
        $old = $this->byId($spaceId, $entityKind, $fieldId);
        if ($old === null) { throw new DomainException('custom_field_not_found'); }
        // The app that owns a module field decides its definition.
        if ($old['ownerApp'] !== null) { throw new DomainException('module_field_locked'); }
        $visible ??= $old['visible'];
        $apiVisible ??= $old['apiVisible'];
        $help ??= $old['help'];
        $sortOrder ??= $old['sortOrder'];
        $columnSpan ??= $old['columnSpan'];
        $label = trim($label);
        self::metadata($old['key'], $label, $old['type'], $required, $visible,
            $help, $sortOrder, $columnSpan);
        if ($required && !$apiVisible) { throw new DomainException('invalid_custom_field'); }
        $this->db->beginTransaction();
        try {
            $this->write->update('lf_custom_fields', [
                'label' => $label, 'required' => $required, 'active' => $active,
                'visible' => $visible, 'api_visible' => $apiVisible,
                'help_text' => $help !== '' ? $help : null,
                'sort_order' => $sortOrder, 'column_span' => $columnSpan,
                'updated_at' => time(),
            ], ['space_id' => $spaceId, 'entity_kind' => $entityKind, 'id' => $fieldId]);
            $this->audit($spaceId, $fieldId, 'custom_field.updated');
            $this->db->commit();
            return [...$old, 'label' => $label, 'required' => $required,
                'active' => $active, 'visible' => $visible,
                'apiVisible' => $apiVisible, 'help' => $help,
                'sortOrder' => $sortOrder, 'columnSpan' => $columnSpan];
        } catch (\Throwable $e) { $this->db->rollBack(); throw $e; }
    }

    /** @param array<string,mixed> $submitted
     * @return array<int,string>
     */
    public function validateValues(int $spaceId, array $submitted, bool $isNew,
        int $entityId = 0, string $entityKind = 'company', bool $serialize = false): array {
        self::entity($entityKind);
        // $serialize: the caller already passed its own capability check before opening the
        // transaction. Take the workspace write lock as the FIRST statement of the transaction,
        // before the capability read, so SQLite never promotes a read snapshot to a writer
        // ("database is locked"). The lock is a same-value no-op rolled back on any denial.
        if ($serialize) { $this->lockWorkspace($spaceId); }
        $role = $this->access->requireFinancialCapability($spaceId, 'custom_fields.submit');
        if (count($submitted) > 30) { throw new DomainException('custom_field_limit'); }
        // $serialize: the caller is inside the entity-write transaction. Take the same workspace
        // lock as create() BEFORE reading definitions, and read them as a current read, so a
        // definition committed before this entity commits is always seen, and one that commits
        // later waits for this entity (and is then rejected by the population guard).
        $fields = $this->definitions($spaceId, $entityKind, $serialize);
        $mapped = [];
        foreach ($fields as $field) { $mapped[$field['id']] = $field; }
        $result = [];
        foreach ($submitted as $key => $value) {
            if (!ctype_digit((string)$key) || !isset($mapped[(int)$key]) ||
                !$mapped[(int)$key]['active']) {
                throw new DomainException('custom_field_not_found');
            }
            $id = (int)$key;
            if (!$mapped[$id]['apiVisible']
                && AccessService::rank($role) < AccessService::rank('manager')) {
                throw new DomainException('permission_denied');
            }
            $result[$id] = json_encode(self::validateOne($mapped[$id], $value), JSON_THROW_ON_ERROR);
        }
        $this->requireContactValues($spaceId, $mapped,
            array_map(null, array_keys($result), array_values($result)));
        $existing = $isNew ? [] : ($this->valuesForEntities($spaceId, $entityKind, [$entityId], true)[$entityId] ?? []);
        foreach ($fields as $field) {
            if (!$field['active'] || !$field['required']) { continue; }
            $id = $field['id'];
            if (array_key_exists($id, $result)) {
                if (json_decode($result[$id], true) === null) { throw new DomainException('required_custom_field'); }
            } elseif (!array_key_exists((string)$id, $existing) || $existing[(string)$id] === null) {
                throw new DomainException('required_custom_field');
            }
        }
        return $result;
    }

    /** Called inside the entity's existing database transaction. */
    public function saveValues(int $spaceId, int $entityId, array $validated,
        string $entityKind = 'company'): void {
        self::entity($entityKind);
        // A new movement takes a field of one direction only when it moves money that way (its
        // postings are already written in the caller's transaction).
        if ($entityKind === 'journal' && $validated !== []) {
            $fields = [];
            foreach ($this->definitions($spaceId, 'journal') as $field) {
                $fields[$field['id']] = $field;
            }
            $this->requireApplicable($spaceId, $fields, [$entityId => $validated]);
        }
        foreach ($validated as $fieldId => $json) {
            $q = $this->db->getQueryBuilder();
            $q->select('id')->from('lf_custom_values')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('entity_kind', $q->createNamedParameter($entityKind)))
                ->andWhere($q->expr()->eq('entity_id', $q->createNamedParameter($entityId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('field_id', $q->createNamedParameter((int)$fieldId, IQueryBuilder::PARAM_INT)));
            $exists = $q->executeQuery()->fetchOne() !== false;
            $ident = ['space_id' => $spaceId, 'entity_kind' => $entityKind,
                'entity_id' => $entityId, 'field_id' => (int)$fieldId];
            if ($exists) {
                $this->write->update('lf_custom_values', ['value_json' => $json, 'updated_at' => time()], $ident);
            } else {
                $this->write->insert('lf_custom_values', $ident + ['value_json' => $json, 'updated_at' => time()]);
            }
            $this->audit($spaceId, $entityId, 'custom_field.value_saved');
        }
    }

    /** @param list<int> $entityIds
     * @return array<int,array<string,mixed>>
     */
    public function valuesForEntities(int $spaceId, string $entityKind,
        array $entityIds, bool $all = false): array {
        self::entity($entityKind);
        $role = $this->access->requireFinancialCapability($spaceId, 'custom_fields.read');
        if ($entityIds === []) { return []; }
        $fields = $this->definitions($spaceId, $entityKind);
        $allowed = [];
        foreach ($fields as $field) {
            if ($all || (AccessService::rank($role) >= AccessService::rank('manager')
                || ($field['apiVisible'] && $field['active']))) {
                $allowed[$field['id']] = true;
            }
        }
        if ($allowed === []) { return []; }
        $q = $this->db->getQueryBuilder();
        $q->select('entity_id', 'field_id', 'value_json')->from('lf_custom_values')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('entity_kind', $q->createNamedParameter($entityKind)))
            ->andWhere($q->expr()->in('entity_id', $q->createNamedParameter($entityIds, IQueryBuilder::PARAM_INT_ARRAY)))
            ->andWhere($q->expr()->in('field_id', $q->createNamedParameter(array_keys($allowed), IQueryBuilder::PARAM_INT_ARRAY)));
        $result = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $result[(int)$row['entity_id']][(string)$row['field_id']] = json_decode($row['value_json'], true);
        }
        return $result;
    }

    public function valuesForCompanies(int $spaceId, array $companyIds): array {
        return $this->valuesForEntities($spaceId, 'company', $companyIds);
    }

    /** @return list<string> Native entity kinds; the import only maps the ones with a durable source mapping. */
    public static function supportedEntities(): array {
        return self::ENTITIES;
    }

    /** @return list<string> Native field types; no import adds a type. */
    public static function supportedTypes(): array {
        return self::TYPES;
    }

    /**
     * Pure preflight of a definition through the native rules (no write): the stable
     * reason or null. Reused by the import plan so it can never accept more than create().
     *
     * @param list<mixed> $options
     */
    public static function definitionReason(string $key, string $label, string $type,
        bool $required, array $options): ?string {
        try {
            self::metadata($key, $label, $type, $required, true, null, 0, 12);
            if (self::validOptions($type, $options) !== $options) {
                return 'invalid_custom_field';
            }
        } catch (DomainException) {
            return 'invalid_custom_field';
        }
        return null;
    }

    /**
     * True only when the native validator accepts the value AND returns it unchanged: an
     * import never trims, rounds or otherwise coerces a typed value.
     *
     * @param list<mixed> $options
     */
    public static function acceptsExactly(string $type, array $options, mixed $value): bool {
        if ($value === null || $value === '') {
            return false;
        }
        try {
            return self::validateOne(['type' => $type, 'options' => $options], $value) === $value;
        } catch (DomainException) {
            return false;
        }
    }

    /**
     * Definitions of one entity kind (including inactive) for an import comparison.
     * Needs the same custom_fields.manage capability as creating a definition.
     *
     * @return list<array<string,mixed>>
     */
    public function definitionsForImport(int $spaceId, string $entityKind): array {
        self::entity($entityKind);
        $this->access->requireFinancialCapability($spaceId, 'custom_fields.manage');
        return $this->definitions($spaceId, $entityKind);
    }

    /**
     * Every stored value of the entities, keyed [entityId][fieldId]. An explicit null
     * (a cleared value) is returned as null so the caller can treat it as absent.
     *
     * @param list<int> $entityIds
     * @return array<int,array<string,mixed>>
     */
    public function valuesForImport(int $spaceId, string $entityKind, array $entityIds): array {
        self::entity($entityKind);
        $this->access->requireFinancialCapability($spaceId, 'custom_fields.manage');
        return $this->valuesForEntities($spaceId, $entityKind, $entityIds, true);
    }

    /**
     * Writes one imported value without any required-field coupling and never over an
     * existing different value. An identical value is a no-op. Returns the value row ID.
     */
    public function importValue(int $spaceId, string $entityKind, int $entityId,
        int $fieldId, mixed $value): int {
        self::entity($entityKind);
        $this->access->requireFinancialCapability($spaceId, 'custom_fields.manage');
        $definition = $this->byId($spaceId, $entityKind, $fieldId);
        if ($definition === null || !$definition['active']) {
            throw new DomainException('custom_field_not_found');
        }
        if (!self::acceptsExactly($definition['type'], $definition['options'], $value)) {
            throw new DomainException('invalid_custom_field_value');
        }
        $json = json_encode($value, JSON_THROW_ON_ERROR);
        $this->db->beginTransaction();
        try {
            // SQLite: become the writer first (no FOR UPDATE there; no deferred upgrade).
            if ($this->db->getDatabaseProvider() === IDBConnection::PLATFORM_SQLITE) {
                $this->lockWorkspace($spaceId);
            }
            // Locking read = current read of the value row (MySQL REPEATABLE READ would
            // otherwise decide on the outer snapshot). PostgreSQL REPEATABLE READ fails closed
            // (40001) on a row changed after the snapshot.
            $q = $this->db->getQueryBuilder();
            $q->select('id', 'value_json')->from('lf_custom_values')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('entity_kind', $q->createNamedParameter($entityKind)))
                ->andWhere($q->expr()->eq('entity_id', $q->createNamedParameter($entityId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('field_id', $q->createNamedParameter($fieldId, IQueryBuilder::PARAM_INT)));
            if ($this->db->getDatabaseProvider() !== IDBConnection::PLATFORM_SQLITE) {
                $q->forUpdate();
            }
            $row = $q->executeQuery()->fetchAssociative();
            if ($row === false) {
                $this->write->insert('lf_custom_values', [
                    'space_id' => $spaceId, 'entity_kind' => $entityKind,
                    'entity_id' => $entityId, 'field_id' => $fieldId,
                    'value_json' => $json, 'updated_at' => time()]);
                $id = (int)$this->db->lastInsertId('*PREFIX*lf_custom_values');
                if ($id < 1) {
                    throw new DomainException('custom_field_not_found');
                }
                $this->audit($spaceId, $entityId, 'custom_field.value_saved');
            } else {
                $id = (int)$row['id'];
                $currentJson = (string)($row['value_json'] ?? 'null');
                try {
                    $current = json_decode($currentJson, true, 512, JSON_THROW_ON_ERROR);
                } catch (\JsonException $e) {
                    throw new DomainException('custom_field_value_conflict', previous: $e);
                }
                if ($current === $value) {
                    // An exact typed value is an adoption, never a write or a second audit.
                } elseif ($current !== null) {
                    throw new DomainException('custom_field_value_conflict');
                } else {
                    // A cleared value is adopted by compare-and-write on the exact stored text.
                    $u = $this->db->getQueryBuilder();
                    $u->update('lf_custom_values')
                        ->set('value_json', $u->createNamedParameter($json))
                        ->set('updated_at', $u->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
                        ->where($u->expr()->eq('id', $u->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
                        ->andWhere($u->expr()->eq('space_id', $u->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                        ->andWhere($u->expr()->eq('value_json', $u->createNamedParameter($currentJson)));
                    if ($u->executeStatement() !== 1) {
                        throw new DomainException('custom_field_value_conflict');
                    }
                    $this->audit($spaceId, $entityId, 'custom_field.value_saved');
                }
            }
            $this->db->commit();
            return $id;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            if ($e instanceof \OCP\DB\Exception &&
                $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                // A value row committed concurrently: fail closed, never overwrite or guess.
                throw new DomainException('custom_field_value_conflict', previous: $e);
            }
            throw $e;
        }
    }

    /** Entity tables per kind: kind => [table, invoice kind or null]. Company has no import mapping. */
    private const POPULATION_TABLES = [
        'contact' => ['lf_contacts', null], 'item' => ['lf_items', null],
        'bill' => ['lfi_invoices', 'bill'], 'invoice' => ['lfi_invoices', 'invoice'],
        'journal' => ['lf_journals', null],
    ];

    /** Locking current read: whether any entity of the kind exists (caller holds lockWorkspace). */
    private function entitiesExist(int $spaceId, string $entityKind): bool {
        if (!isset(self::POPULATION_TABLES[$entityKind])) {
            return false;
        }
        [$table, $invoiceKind] = self::POPULATION_TABLES[$entityKind];
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from($table)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1);
        if ($invoiceKind !== null) {
            $q->andWhere($q->expr()->eq('kind', $q->createNamedParameter($invoiceKind)));
        }
        if ($this->db->getDatabaseProvider() !== IDBConnection::PLATFORM_SQLITE) {
            $q->forUpdate();
        }
        return $q->executeQuery()->fetchOne() !== false;
    }

    /** Same-value UPDATE of the workspace row: an exclusive row lock without a schema change. */
    private function lockWorkspace(int $spaceId): void {
        $u = $this->db->getQueryBuilder();
        $u->update('lf_spaces')->set('id', 'id')
            ->where($u->expr()->eq('id', $u->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $u->executeStatement();
    }

    private function byId(int $spaceId, string $entityKind, int $fieldId): ?array {
        foreach ($this->definitions($spaceId, $entityKind) as $field) {
            if ($field['id'] === $fieldId) return $field;
        }
        return null;
    }

    private static function entity(string $entityKind): void {
        if (!in_array($entityKind, self::ENTITIES, true) && !in_array($entityKind, self::LINE_ENTITIES, true)) {
            throw new DomainException('invalid_custom_field_entity');
        }
    }

    private static function metadata(string $key, string $label, string $type,
        bool $required, bool $visible, ?string $help, int $sortOrder, int $columnSpan): void {
        if (!preg_match('/^[a-z][a-z0-9_]{1,39}$/D', $key)
            || $label === '' || mb_strlen($label) > 100
            || !in_array($type, self::TYPES, true)
            || ($required && !$visible)
            || ($help !== null && mb_strlen(trim($help)) > 255)
            || $sortOrder < 0 || $sortOrder > 9999
            || !in_array($columnSpan, [6, 12], true)) {
            throw new DomainException('invalid_custom_field');
        }
    }

    private static function validOptions(string $type, array $options): array {
        if ($type !== 'select') {
            if ($options !== []) { throw new DomainException('invalid_custom_field'); }
            return [];
        }
        if ($options === [] || count($options) > 15) { throw new DomainException('invalid_custom_field'); }
        $clean = [];
        foreach ($options as $option) {
            if (!is_string($option) || trim($option) === '' || mb_strlen(trim($option)) > 80) {
                throw new DomainException('invalid_custom_field');
            }
            $clean[] = trim($option);
        }
        if (count(array_unique($clean)) !== count($clean)) {
            throw new DomainException('invalid_custom_field');
        }
        return $clean;
    }

    private static function validateOne(array $definition, mixed $value): mixed {
        if ($value === null || $value === '') { return null; }
        switch ($definition['type']) {
            case 'text':
                if (is_string($value) && mb_strlen(trim($value)) <= 500) return trim($value);
                break;
            case 'textarea':
                if (is_string($value) && mb_strlen(trim($value)) <= 2000) return trim($value);
                break;
            case 'email':
                if (is_string($value) && mb_strlen($value) <= 190 && filter_var($value, FILTER_VALIDATE_EMAIL)) return $value;
                break;
            case 'url':
                if (is_string($value) && strlen($value) <= 400 && preg_match('~^https?://~i', $value)
                    && filter_var($value, FILTER_VALIDATE_URL)) return $value;
                break;
            case 'integer':
                if (is_string($value) && preg_match('/^-?(?:0|[1-9][0-9]{0,11})$/D', $value)) return $value;
                break;
            case 'number':
                if (is_string($value) && preg_match('/^-?(?:0|[1-9][0-9]{0,11})(?:\\.[0-9]{1,4})?$/D', $value)) return $value;
                break;
            case 'date':
                if (is_string($value) && preg_match('/^(\\d{4})-(\\d{2})-(\\d{2})$/D', $value, $m)
                    && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) return $value;
                break;
            case 'boolean':
                if (is_bool($value)) return $value;
                break;
            case 'select':
                if (is_string($value) && in_array($value, $definition['options'], true)) return $value;
                break;
            case 'contact':
                // A contact id; its existence in the workspace is checked by requireContactValues().
                if (is_int($value) && $value > 0) return $value;
                if (is_string($value) && preg_match('/^[1-9][0-9]{0,17}$/D', $value)) return (int)$value;
                break;
        }
        throw new DomainException('invalid_custom_field_value');
    }

    /**
     * Contact values must name a contact of the same workspace (active or archived: old records
     * name old contacts).
     *
     * @param array<int,array<string,mixed>> $fields definitions by id
     * @param list<array{int,string}> $pairs field id and JSON value
     */
    private function requireContactValues(int $spaceId, array $fields, array $pairs): void {
        $ids = [];
        foreach ($pairs as [$fieldId, $json]) {
            if (($fields[$fieldId]['type'] ?? '') === 'contact' && $json !== 'null') {
                $ids[(int)json_decode($json)] = true;
            }
        }
        if ($ids === []) {
            return;
        }
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_contacts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('id', $q->createNamedParameter(array_keys($ids), IQueryBuilder::PARAM_INT_ARRAY)));
        if (count($q->executeQuery()->fetchFirstColumn()) !== count($ids)) {
            throw new DomainException('invalid_custom_field_value');
        }
    }

    /**
     * Sets module field values beside an existing record (a posted movement, an issued document,
     * one of its items, a contact...): never its amounts or postings. Workspace fields are filled
     * in through the record's own form. Values keyed by field id; null clears.
     *
     * @param array<array-key,mixed> $values
     * @return array{entityKind:string,entityId:int,customFields:array<string,mixed>}
     */
    public function setModuleValues(int $spaceId, string $entityKind, int $entityId, array $values): array {
        self::entity($entityKind);
        $this->access->requireFinancialCapability($spaceId, 'custom_fields.submit');
        $this->access->requireFinancialCapability($spaceId, self::VALUE_WRITE_CAPABILITIES[$entityKind]);
        if ($entityId <= 0 || $values === [] || count($values) > 30) {
            throw new DomainException('invalid_custom_field_value');
        }
        $fields = [];
        foreach ($this->definitions($spaceId, $entityKind) as $field) {
            $fields[$field['id']] = $field;
        }
        $validated = [];
        foreach ($values as $key => $value) {
            $field = ctype_digit((string)$key) ? ($fields[(int)$key] ?? null) : null;
            if ($field === null || $field['ownerApp'] === null || !$field['active']) {
                throw new DomainException('custom_field_not_found');
            }
            $validated[$field['id']] = json_encode(self::validateOne($field, $value), JSON_THROW_ON_ERROR);
        }
        $this->writeValues($spaceId, $entityKind, $fields, [$entityId => $validated]);
        return ['entityKind' => $entityKind, 'entityId' => $entityId,
            'customFields' => $this->valuesForEntities($spaceId, $entityKind, [$entityId])[$entityId] ?? []];
    }

    /**
     * Validated write of values of several records in one transaction: each record exists in the
     * workspace, contacts exist, and a journal takes a field only where it applies.
     *
     * @param array<int,array<string,mixed>> $fields definitions by id
     * @param array<int,array<int,string>> $values JSON values by field id, by entity id
     */
    private function writeValues(int $spaceId, string $entityKind, array $fields, array $values): void {
        $this->db->beginTransaction();
        try {
            $this->requireRecords($spaceId, $entityKind, array_keys($values));
            $all = [];
            foreach ($values as $byField) {
                foreach ($byField as $fieldId => $json) {
                    $all[] = [$fieldId, $json];
                }
            }
            $this->requireContactValues($spaceId, $fields, $all);
            if ($entityKind === 'journal') {
                $this->requireApplicable($spaceId, $fields, $values);
            }
            foreach ($values as $entityId => $byField) {
                $this->saveValues($spaceId, $entityId, $byField, $entityKind);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * The records of one kind must exist in the workspace. A removed draft (a tombstone) and its
     * items are not found; archived history and its items take no new values (invoice_archived),
     * as the native document attribution refused them.
     *
     * @param list<int> $ids
     */
    private function requireRecords(int $spaceId, string $entityKind, array $ids): void {
        [$table, $documentKind] = self::RECORD_TABLES[$entityKind];
        $q = $this->db->getQueryBuilder();
        $q->select('r.id')->from($table, 'r')
            ->where($q->expr()->eq('r.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('r.id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
        if ($table === 'lfi_invoices') {
            $q->addSelect('r.status')->andWhere($q->expr()->eq('r.kind', $q->createNamedParameter($documentKind)));
        } elseif ($table === 'lfi_invoice_lines') {
            $q->addSelect('d.status')
                ->innerJoin('r', 'lfi_invoices', 'd', 'd.id = r.invoice_id AND d.space_id = r.space_id')
                ->andWhere($q->expr()->eq('d.kind', $q->createNamedParameter($documentKind)));
        }
        $rows = $q->executeQuery()->fetchAllAssociative();
        $statuses = array_map(static fn(array $r): ?string => isset($r['status']) ? (string)$r['status'] : null, $rows);
        if (count($rows) !== count(array_unique($ids)) || in_array('removed', $statuses, true)) {
            throw new DomainException('custom_field_entity_not_found');
        }
        if (in_array('archived', $statuses, true)) {
            throw new DomainException('invoice_archived');
        }
    }

    /**
     * A journal field scoped to outflows (or inflows) takes values only on such movements, as the
     * activity feed classifies them: the bank-side sum of the journal is negative (positive), and a
     * transfer between own accounts (two bank legs netting to zero) is neither.
     *
     * @param array<int,array<string,mixed>> $fields
     * @param array<int,array<int,string>> $values
     */
    private function requireApplicable(int $spaceId, array $fields, array $values): void {
        $scoped = [];
        foreach ($values as $journalId => $byField) {
            foreach ($byField as $fieldId => $json) {
                $scope = $fields[$fieldId]['appliesTo'] ?? 'any';
                if ($scope !== 'any' && $json !== 'null') {
                    $scoped[$journalId][] = $scope;
                }
            }
        }
        if ($scoped === []) {
            return;
        }
        $q = $this->db->getQueryBuilder();
        $q->select('p.journal_id')->selectAlias($q->createFunction('SUM(p.amount_minor)'), 'cash_minor')
            ->from('lf_postings', 'p')
            ->innerJoin('p', 'lf_accounts', 'a', 'a.id = p.account_id AND a.space_id = p.space_id')
            ->where($q->expr()->eq('p.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('p.journal_id', $q->createNamedParameter(array_keys($scoped), IQueryBuilder::PARAM_INT_ARRAY)))
            ->andWhere($q->expr()->eq('a.is_bank', $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
            ->groupBy('p.journal_id');
        $direction = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $direction[(int)$row['journal_id']] = self::direction((int)$row['cash_minor']);
        }
        foreach ($scoped as $journalId => $scopes) {
            foreach ($scopes as $scope) {
                if (!self::applies($scope, $direction[$journalId] ?? null)) {
                    throw new DomainException('custom_field_not_applicable');
                }
            }
        }
    }

    /** The direction of a movement from its bank-side sum: out, in or null (nets to zero). */
    public static function direction(int $bankSideSum): ?string {
        return $bankSideSum < 0 ? 'out' : ($bankSideSum > 0 ? 'in' : null);
    }

    /** Whether a journal field of that scope applies to a movement of that direction. */
    public static function applies(string $scope, ?string $direction): bool {
        return match ($scope) {
            'outflow' => $direction === 'out',
            'inflow' => $direction === 'in',
            default => true,
        };
    }

    /** The active module field $key on that kind that the module may handle, or an error. */
    private function moduleField(int $spaceId, string $moduleId, string $key, string $entityKind): array {
        self::entity($entityKind);
        // A module may call FinanceApi inside its own transaction: sync there too, so a field it
        // registered is found even on the first request that touches the workspace.
        $this->syncModuleFields($spaceId, true);
        // One row per kind and key (unique index), so a module finds at most one field.
        foreach ($this->definitionRows($spaceId, $entityKind) as $row) {
            if ((string)$row['field_key'] === $key && (bool)$row['active']
                && self::servesModule($row['owner_app'] ?? null, $row['module_id'] ?? null, $moduleId)) {
                return self::definitionOf($row);
            }
        }
        throw new DomainException('custom_field_not_found');
    }

    /**
     * Whether a module may read and write the values of a field through FinanceApi: the field is
     * owned by an app and the module is that app or the module the app declared (moduleId).
     */
    public static function servesModule(?string $ownerApp, ?string $storedModuleId, string $moduleId): bool {
        return $ownerApp !== null && ($ownerApp === $moduleId || ($storedModuleId ?? $ownerApp) === $moduleId);
    }

    /**
     * Values of one module field that the module may handle (servesModule), keyed by entity id;
     * records without a value are absent. The caller (FinanceApi) authorized the module and the records.
     *
     * @param list<int> $entityIds
     * @return array<int,mixed>
     */
    public function moduleValues(int $spaceId, string $moduleId, string $key, string $entityKind, array $entityIds): array {
        $field = $this->moduleField($spaceId, $moduleId, $key, $entityKind);
        if ($entityIds === []) {
            return [];
        }
        $q = $this->db->getQueryBuilder();
        $q->select('entity_id', 'value_json')->from('lf_custom_values')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('entity_kind', $q->createNamedParameter($entityKind)))
            ->andWhere($q->expr()->eq('field_id', $q->createNamedParameter($field['id'], IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('entity_id', $q->createNamedParameter($entityIds, IQueryBuilder::PARAM_INT_ARRAY)))
            ->orderBy('entity_id', 'ASC');
        $values = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $value = json_decode((string)$row['value_json'], true);
            if ($value !== null) {
                $values[(int)$row['entity_id']] = $value;
            }
        }
        return $values;
    }

    /**
     * Writes values of one module field that the module may handle (null clears), validated like a
     * user's. The caller (FinanceApi) authorized the module and its write capability.
     *
     * @param array<int,mixed> $values by entity id
     * @return int the number of records written
     */
    public function writeModuleValues(int $spaceId, string $moduleId, string $key, string $entityKind, array $values): int {
        $field = $this->moduleField($spaceId, $moduleId, $key, $entityKind);
        $validated = [];
        foreach ($values as $entityId => $value) {
            if (!is_int($entityId) || $entityId <= 0) {
                throw new DomainException('invalid_entity_id');
            }
            $validated[$entityId] = [$field['id'] => json_encode(self::validateOne($field, $value), JSON_THROW_ON_ERROR)];
        }
        if ($validated === []) {
            return 0;
        }
        $this->writeValues($spaceId, $entityKind, [$field['id'] => $field], $validated);
        return count($validated);
    }

    /**
     * A new document takes the values its module fields name in defaultFrom from the document's
     * contact, unless the request gives the field (null included).
     *
     * @param array<array-key,mixed> $submitted values by field id
     * @return array<array-key,mixed>
     */
    public function withContactDefaults(int $spaceId, string $entityKind, int $contactId, array $submitted): array {
        self::entity($entityKind);
        $fields = array_filter($this->definitions($spaceId, $entityKind),
            static fn(array $f): bool => $f['active'] && $f['defaultFrom'] !== null);
        if ($fields === [] || $contactId <= 0) {
            return $submitted;
        }
        $contactFields = $this->definitions($spaceId, 'contact');
        $contactValues = null;
        foreach ($fields as $field) {
            if (array_key_exists((string)$field['id'], $submitted) || array_key_exists($field['id'], $submitted)) {
                continue;
            }
            $source = self::moduleFieldIn($contactFields, (string)$field['ownerApp'], $field['defaultFrom']['key']);
            if ($source === null || !$source['active'] || $source['type'] !== $field['type']) {
                continue;
            }
            $contactValues ??= $this->valuesForEntities($spaceId, 'contact', [$contactId], true)[$contactId] ?? [];
            $value = $contactValues[(string)$source['id']] ?? null;
            // A default naming an archived contact is not carried to a new document.
            if ($value !== null && ($field['type'] !== 'contact' || $this->activeContact($spaceId, (int)$value))) {
                $submitted[(string)$field['id']] = $value;
            }
        }
        return $submitted;
    }

    private function activeContact(int $spaceId, int $contactId): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_contacts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('active', $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)));
        return $q->executeQuery()->fetchOne() !== false;
    }

    /**
     * Validated values of the items of a document: the customFields map of each line, by line index.
     *
     * @param list<array<string,mixed>> $lines
     * @return array<int,array<int,string>>
     */
    public function validateLineValues(int $spaceId, string $documentKind, array $lines): array {
        $result = [];
        $carried = null;
        foreach ($lines as $index => $line) {
            $submitted = is_array($line) ? ($line['customFields'] ?? []) : [];
            if (!is_array($submitted)) {
                throw new DomainException('invalid_custom_field_value');
            }
            if ($submitted !== []) {
                // A value of an inactive field, or of a module whose app is disabled, may come back
                // from a form that read it: it is not taken from the request (the stored one is
                // carried, see carryLineValues()).
                $carried ??= $this->carriedFieldIds($spaceId, $documentKind . '_line');
                $submitted = array_diff_key($submitted, $carried);
            }
            if ($submitted !== []) {
                $result[$index] = $this->validateValues($spaceId, $submitted, true, 0, $documentKind . '_line');
            }
        }
        return $result;
    }

    /**
     * Every stored value (JSON) of document items, by line id, whatever the reader's role: used
     * to carry them over when the items of a draft are rewritten.
     *
     * @param list<int> $lineIds
     * @return array<int,array<int,string>>
     */
    public function storedLineValues(int $spaceId, string $documentKind, array $lineIds): array {
        if ($lineIds === []) {
            return [];
        }
        $q = $this->db->getQueryBuilder();
        $q->select('entity_id', 'field_id', 'value_json')->from('lf_custom_values')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('entity_kind', $q->createNamedParameter($documentKind . '_line')))
            ->andWhere($q->expr()->in('entity_id', $q->createNamedParameter($lineIds, IQueryBuilder::PARAM_INT_ARRAY)));
        $values = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $values[(int)$row['entity_id']][(int)$row['field_id']] = (string)$row['value_json'];
        }
        return $values;
    }

    /**
     * The contacts that validated item values name still exist in the workspace: called again inside
     * the transaction that writes the items (validateLineValues() ran before it).
     *
     * @param array<int,array<int,string>> $lineValues JSON by field id, by line index
     */
    public function requireLineContacts(int $spaceId, string $documentKind, array $lineValues): void {
        $pairs = [];
        foreach ($lineValues as $byField) {
            foreach ($byField as $fieldId => $json) {
                $pairs[] = [(int)$fieldId, $json];
            }
        }
        if ($pairs === []) {
            return;
        }
        $fields = [];
        foreach ($this->definitions($spaceId, $documentKind . '_line') as $field) {
            $fields[$field['id']] = $field;
        }
        $this->requireContactValues($spaceId, $fields, $pairs);
    }

    /** @return array<string,true> ids (as strings) of inactive fields and of fields of disabled apps */
    private function carriedFieldIds(int $spaceId, string $entityKind): array {
        $this->syncModuleFields($spaceId);
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'active', 'owner_app')->from('lf_custom_fields')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('entity_kind', $q->createNamedParameter($entityKind)));
        $ids = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $owner = $row['owner_app'] ?? null;
            if (!(bool)$row['active'] || ($owner !== null && !$this->moduleFields->ownerEnabled((string)$owner))) {
                $ids[(string)$row['id']] = true;
            }
        }
        return $ids;
    }

    /**
     * The values each rewritten item of a draft keeps, by line index. The lines of a draft are
     * replaced on every edit (new line ids), so values follow the stored line each item names by
     * `id`; a request whose lines name no id at all (an older client) keeps them by position.
     * A new item starts empty, and so does a second item naming an id already taken. What the
     * request gives for an item replaces the carried value
     * (null clears it); values of removed items are dropped.
     *
     * @param list<int> $oldLineIds stored line ids in line order
     * @param list<array<string,mixed>> $lines the request's lines
     * @param array<int,array<int,string>> $stored values (JSON) by old line id
     * @param array<int,array<int,string>> $submitted validated values (JSON) by line index
     * @return array<int,array<int,string>> values (JSON, never null) by line index
     */
    public static function carryLineValues(array $oldLineIds, array $lines, array $stored, array $submitted): array {
        $byId = false;
        foreach ($lines as $line) {
            if (is_array($line) && isset($line['id'])) {
                $byId = true;
                break;
            }
        }
        $result = [];
        $used = [];
        foreach (array_values($lines) as $index => $line) {
            $id = is_array($line) && isset($line['id']) && is_int($line['id']) ? $line['id'] : null;
            // Each stored line gives its values once: a second item naming the same id starts empty.
            $source = $byId ? ($id !== null && in_array($id, $oldLineIds, true) && !isset($used[$id]) ? $id : null)
                : ($oldLineIds[$index] ?? null);
            if ($byId && $source !== null) {
                $used[$source] = true;
            }
            $values = array_replace($source !== null ? ($stored[$source] ?? []) : [], $submitted[$index] ?? []);
            $values = array_filter($values, static fn(string $json): bool => $json !== 'null');
            if ($values !== []) {
                $result[$index] = $values;
            }
        }
        return $result;
    }

    /**
     * Replaces the item values of a document inside the caller's transaction: the values of the
     * old lines are deleted and the new lines get theirs.
     *
     * @param list<int> $oldLineIds
     * @param array<int,array<int,string>> $values JSON by field id, by new line id
     */
    public function replaceLineValues(int $spaceId, string $documentKind, array $oldLineIds, array $values): void {
        $kind = $documentKind . '_line';
        if ($oldLineIds !== []) {
            $d = $this->db->getQueryBuilder();
            $d->delete('lf_custom_values')
                ->where($d->expr()->eq('space_id', $d->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($d->expr()->eq('entity_kind', $d->createNamedParameter($kind)))
                ->andWhere($d->expr()->in('entity_id', $d->createNamedParameter($oldLineIds, IQueryBuilder::PARAM_INT_ARRAY)))
                ->executeStatement();
        }
        foreach ($values as $lineId => $byField) {
            foreach ($byField as $fieldId => $json) {
                $this->write->insert('lf_custom_values', ['space_id' => $spaceId, 'entity_kind' => $kind,
                    'entity_id' => $lineId, 'field_id' => $fieldId, 'value_json' => $json, 'updated_at' => time()]);
            }
        }
    }

    /**
     * Parses list filters by custom field: each token is "<fieldId>:<value>", where the value is
     * FILTER_ANY (some value), FILTER_NONE (no value) or a value of the field's type (a boolean as
     * true or false, a contact by id). The field must be an active field the reader sees, of one of
     * the given entity kinds. At most FILTERS_MAX tokens.
     *
     * @param list<mixed> $tokens
     * @param list<string> $entityKinds
     * @return list<array{fieldId:int,entityKind:string,mode:string,json:?string}>
     */
    public function listFilters(int $spaceId, array $tokens, array $entityKinds, string $error): array {
        if ($tokens === []) {
            return [];
        }
        if (count($tokens) > self::FILTERS_MAX) {
            throw new DomainException($error);
        }
        $role = $this->access->requireFinancialCapability($spaceId, 'custom_fields.read');
        $fields = [];
        foreach ($entityKinds as $kind) {
            foreach ($this->definitions($spaceId, $kind) as $field) {
                if ($field['active'] && ($field['apiVisible'] || AccessService::rank($role) >= AccessService::rank('manager'))) {
                    $fields[$field['id']] = $field;
                }
            }
        }
        $filters = [];
        foreach ($tokens as $token) {
            [$id, $value] = self::filterToken($token, $error);
            $field = $fields[$id] ?? throw new DomainException($error);
            if ($value === self::FILTER_ANY || $value === self::FILTER_NONE) {
                $filters[] = ['fieldId' => $id, 'entityKind' => $field['entityKind'],
                    'mode' => $value === self::FILTER_ANY ? 'any' : 'none', 'json' => null];
                continue;
            }
            try {
                $typed = self::validateOne($field, $field['type'] === 'boolean'
                    ? match ($value) { 'true' => true, 'false' => false, default => $value } : $value);
            } catch (DomainException) {
                throw new DomainException($error);
            }
            if ($typed === null) {
                throw new DomainException($error);
            }
            $filters[] = ['fieldId' => $id, 'entityKind' => $field['entityKind'], 'mode' => 'value',
                'json' => json_encode($typed, JSON_THROW_ON_ERROR)];
        }
        return $filters;
    }

    /** @return array{int,string} the field id and the value of one "<fieldId>:<value>" token */
    public static function filterToken(mixed $token, string $error): array {
        if (!is_string($token) || !preg_match('/^([1-9][0-9]{0,9}):(.{1,200})$/sD', $token, $m)) {
            throw new DomainException($error);
        }
        return [(int)$m[1], $m[2]];
    }

    /**
     * The condition of one parsed filter on the record id column of a list query: the record has
     * the value (or some value), or has none. Records of another kind than the field's never have it.
     *
     * @param array{fieldId:int,entityKind:string,mode:string,json:?string} $filter
     */
    public function filterCondition(IQueryBuilder $q, int $spaceId, string $idColumn, array $filter): string {
        $sub = $this->db->getQueryBuilder();
        $sub->select('cfv.entity_id')->from('lf_custom_values', 'cfv')
            ->where($sub->expr()->eq('cfv.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($sub->expr()->eq('cfv.entity_kind', $q->createNamedParameter($filter['entityKind'])))
            ->andWhere($sub->expr()->eq('cfv.field_id', $q->createNamedParameter($filter['fieldId'], IQueryBuilder::PARAM_INT)))
            ->andWhere($filter['mode'] === 'value'
                ? $sub->expr()->eq('cfv.value_json', $q->createNamedParameter((string)$filter['json']))
                : $sub->expr()->neq('cfv.value_json', $q->createNamedParameter('null')));
        $in = $q->createFunction($sub->getSQL());
        return (string)($filter['mode'] === 'none' ? $q->expr()->notIn($idColumn, $in) : $q->expr()->in($idColumn, $in));
    }

    private function audit(int $spaceId, int $entityId, string $action): void {
        $this->write->insert('lf_audit', ['space_id' => $spaceId,
            'actor_uid' => $this->access->uid(), 'action' => $action,
            'entity' => 'custom_field', 'entity_id' => $entityId,
            'occurred_at' => time()]);
    }
}
