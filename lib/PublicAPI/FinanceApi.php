<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\PublicAPI;

use DomainException;
use OCA\LibreFinance\Domain\Banking\PayeeDestinations;
use OCA\LibreFinance\Domain\Currency\CurrencyMetadata;
use OCA\LibreFinance\Domain\Invoicing\TaxCalculator;
use OCA\LibreFinance\Import\Source\DiscoveryInventory;
use OCA\LibreFinance\Import\Source\DiscoveryPage;
use OCA\LibreFinance\Import\Source\DiscoverySource;
use OCA\LibreFinance\Import\Source\SourceSystem;
use OCA\LibreFinance\Service\ModuleService;
use OCA\LibreFinance\Service\JournalClaimService;
use OCA\LibreFinance\Service\CatalogService;
use OCA\LibreFinance\Service\CategoryService;
use OCA\LibreFinance\Service\CompanyService;
use OCA\LibreFinance\Service\CustomFieldService;
use OCA\LibreFinance\Service\LedgerService;
use OCA\LibreFinance\Service\DimensionService;
use OCA\LibreFinance\Service\FiscalPeriodService;
use OCA\LibreFinance\Service\AccountReferenceGuard;
use OCA\LibreFinance\Service\FileStoreService;
use OCA\LibreFinance\Service\HistoricalCashPostingService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Finance API v1 for Nextcloud extension apps.
 * Any request here is authorized against the actual space and installed module.
 */
class FinanceApi {
    public function __construct(private ModuleService $modules, private IDBConnection $db,
        private JournalClaimService $claims, private CatalogService $catalog,
        private CategoryService $categories, private CompanyService $companies,
        private LedgerService $ledger, private AccountReferenceGuard $accountGuard,
        private FiscalPeriodService $periods,
        private DimensionService $dimensions,
        private ImportSourceRegistry $importSources,
        private FileStoreService $files,
        private CustomFieldService $customFields) {}

    public function requireModule(int $spaceId, string $moduleId, string $role = 'viewer'): void {
        $this->modules->requireEnabled($spaceId, $moduleId, $role);
    }

    /** Check an explicit financial operation as well as module availability and policy. */
    public function requireModuleCapability(int $spaceId, string $moduleId, string $capability): void {
        $this->modules->requireEnabledForCapability($spaceId, $moduleId, $capability);
    }

    /**
     * A durable core-owned reference to a posted journal, inside the caller's transaction.
     * With $accountId it covers only the posting of that account, so the module can hold one
     * claim per account of the journal instead of one for all of it.
     */
    public function claimJournal(int $spaceId, string $moduleId, int $journalId,
        string $reference, ?int $accountId = null): void {
        $this->requireModuleCapability($spaceId, $moduleId, 'ledger.post');
        $this->claims->claim($spaceId, $journalId, $moduleId, $reference, $accountId);
    }

    /**
     * Release only this module's claim with this reference, inside the caller's
     * transaction. Requires the module's ledger.post capability.
     *
     * @return array{id:int,module_id:string,reference:string}
     */
    public function releaseJournalClaim(int $spaceId, string $moduleId, int $journalId,
        string $reference): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'ledger.post');
        if (!$this->db->inTransaction()) {
            throw new \LogicException('journal_claim_release_requires_transaction');
        }
        return $this->claims->release($spaceId, $journalId, $moduleId, $reference);
    }

    /**
     * Take the lock of the fiscal period covering a posted journal's date.
     * Callers that reserve accounts and then claim a journal call this FIRST,
     * inside their open transaction, so they follow the one lock order shared
     * with posting: period row, then accounts, then journal and claim rows.
     * It decides nothing; claimJournal() still denies a new claim into a closed
     * period. An unknown journal is rejected here with journal_not_found, so no
     * caller can reserve accounts without the period lock already held.
     */
    public function lockJournalPeriod(int $spaceId, string $moduleId, int $journalId): void {
        $this->requireModuleCapability($spaceId, $moduleId, 'ledger.post');
        if (!$this->db->inTransaction()) {
            throw new \LogicException('fiscal_period_lock_requires_transaction');
        }
        $q = $this->db->getQueryBuilder();
        $q->select('effective_on')->from('lf_journals')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)));
        $effectiveOn = $q->executeQuery()->fetchOne();
        if ($effectiveOn === false) {
            // Fail before any account lock so the period lock is always first.
            throw new DomainException('journal_not_found');
        }
        $this->periods->lockPeriodClosed($spaceId, (string)$effectiveOn);
    }

    /** Authorized, Nextcloud-native import targets for migration adapters. */
    /** Check a legal-identity collision in ONE authorized finance space. */
    public function importCompanyTaxIdInUse(int $spaceId, string $moduleId,
        string $country, string $taxId): bool {
        $this->requireModuleCapability($spaceId, $moduleId, 'imports.read');
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_companies')
            ->where($q->expr()->eq('space_id',
                $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('country',
                $q->createNamedParameter($country)))
            ->andWhere($q->expr()->eq('tax_id',
                $q->createNamedParameter($taxId)));
        return $q->executeQuery()->fetchOne() !== false;
    }

    /** Create a legal entity from an explicitly approved, normalized migration batch. */
    public function importCompany(int $spaceId, string $moduleId, string $legalName,
        string $country, ?string $taxId, ?string $tradeName,
        ?string $municipalRegistration, ?string $stateRegistration): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'imports.apply');
        return $this->companies->create($spaceId, $legalName, $country,
            $taxId, $tradeName, $municipalRegistration, $stateRegistration);
    }

    /**
     * Import a cash/bank asset account into the authoritative ledger chart,
     * but NEVER book the source opening/current snapshot as a journal entry.
     * Historical postings and opening cutover must be reconciled separately.
     */
    public function importLiquidAccount(int $spaceId, string $moduleId,
        string $code, string $name, string $currency, bool $active): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'imports.apply');
        if ($currency !== $this->currency($spaceId, $moduleId)) {
            throw new DomainException('import_currency_mismatch');
        }
        try {
            return $this->ledger->createAccount($spaceId, $code, $name, 'asset', true, $active);
        } catch (DomainException $e) {
            // An account code claimed after the import inspection is a concurrent change of the
            // approved batch (409 import_conflict); direct account creation keeps its own error.
            if ($e->getMessage() === 'account_code_conflict') {
                throw new DomainException('import_conflict', previous: $e);
            }
            throw $e;
        }
    }

    /** Existing account codes include disabled accounts: never claim availability. */
    public function importLiquidAccountCodes(int $spaceId, string $moduleId,
        array $codes): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'imports.read');
        $codes = array_values(array_unique($codes));
        if ($codes === []) { return []; }
        if (count($codes) > 100) { throw new DomainException('invalid_import_batch'); }
        $q = $this->db->getQueryBuilder();
        $q->select('code', 'id')->from('lf_accounts')
            ->where($q->expr()->eq('space_id',
                $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('code',
                $q->createNamedParameter($codes, IQueryBuilder::PARAM_STR_ARRAY)));
        $found = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $account) {
            $found[(string)$account['code']] = (int)$account['id'];
        }
        return $found;
    }

    public function importContact(int $spaceId, string $moduleId, string $name,
        string $kind, ?string $email, ?string $taxId, array $profile = [], bool $active = true): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'imports.apply');
        // The source's true inactive state is imported as is; never reactivated.
        return $this->catalog->createContact($spaceId, $name, $kind, $email, $taxId, [], $profile, $active);
    }

    /**
     * Read-only preflight of the native contact create rule: true when an active
     * required contact custom field exists, which an import cannot supply.
     */
    public function importContactRequiresCustomField(int $spaceId, string $moduleId): bool {
        $this->requireModuleCapability($spaceId, $moduleId, 'imports.read');
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_custom_fields')
            ->where($q->expr()->eq('space_id',
                $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('entity_kind', $q->createNamedParameter('contact')))
            ->andWhere($q->expr()->eq('required',
                $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
            ->andWhere($q->expr()->eq('active',
                $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
            ->setMaxResults(1);
        return $q->executeQuery()->fetchOne() !== false;
    }

    /**
     * Read-only preflight of the native bill create rule: true when an active
     * required bill custom field exists, which an import cannot supply.
     */
    public function importBillRequiresCustomField(int $spaceId, string $moduleId,
        string $kind = 'bill'): bool {
        $this->requireModuleCapability($spaceId, $moduleId, 'imports.read');
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_custom_fields')
            ->where($q->expr()->eq('space_id',
                $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('entity_kind',
                $q->createNamedParameter($kind === 'invoice' ? 'invoice' : 'bill')))
            ->andWhere($q->expr()->eq('required',
                $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
            ->andWhere($q->expr()->eq('active',
                $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
            ->setMaxResults(1);
        return $q->executeQuery()->fetchOne() !== false;
    }

    /**
     * Read-only preflight of the native item create rule: true when an active
     * required item custom field exists, which an import cannot supply.
     */
    public function importItemRequiresCustomField(int $spaceId, string $moduleId): bool {
        $this->requireModuleCapability($spaceId, $moduleId, 'imports.read');
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_custom_fields')
            ->where($q->expr()->eq('space_id',
                $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('entity_kind', $q->createNamedParameter('item')))
            ->andWhere($q->expr()->eq('required',
                $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
            ->andWhere($q->expr()->eq('active',
                $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
            ->setMaxResults(1);
        return $q->executeQuery()->fetchOne() !== false;
    }

    /**
     * Read-only preflight of the native company create rules. Returns the
     * blocking reason (company_workspace_occupied or
     * required_company_custom_field) or null when a create can proceed.
     */
    public function importCompanyCreateBlock(int $spaceId, string $moduleId): ?string {
        $this->requireModuleCapability($spaceId, $moduleId, 'imports.read');
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_environment_spaces')
            ->where($q->expr()->eq('space_id',
                $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        if ($q->executeQuery()->fetchOne() !== false) {
            $q = $this->db->getQueryBuilder();
            $q->select('id')->from('lf_companies')
                ->where($q->expr()->eq('space_id',
                    $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->setMaxResults(1);
            if ($q->executeQuery()->fetchOne() !== false) {
                return 'company_workspace_occupied';
            }
        }
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_custom_fields')
            ->where($q->expr()->eq('space_id',
                $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('entity_kind', $q->createNamedParameter('company')))
            ->andWhere($q->expr()->eq('required',
                $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
            ->andWhere($q->expr()->eq('active',
                $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
            ->setMaxResults(1);
        return $q->executeQuery()->fetchOne() !== false ? 'required_company_custom_field' : null;
    }

    public function importCategory(int $spaceId, string $moduleId, string $code,
        string $name, string $kind, ?int $parentId, ?int $accountId, bool $active = true,
        ?string $color = null): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'imports.apply');
        try {
            // Imported history keeps the source's archived state (inactive, possibly under an archived parent).
            return $this->categories->create($spaceId, $code, $name, $kind, $parentId, $accountId,
                $color ?? '#64748B', $active, true);
        } catch (DomainException $e) {
            // The import preview only accepts active, same-class leaf targets. A rejection here means
            // the target changed (for example became a group) after inspection: a concurrent change
            // of the approved batch (409), not a request error. Direct category requests keep
            // category_account_incompatible.
            if ($accountId !== null && $e->getMessage() === 'category_account_incompatible') {
                throw new DomainException('import_conflict', previous: $e);
            }
            throw $e;
        }
    }

    /**
     * Existing item SKUs (disabled included) in ONE authorized finance space.
     *
     * @param list<string> $skus
     * @return array<string,int> normalized SKU => item ID
     */
    public function importItemSkus(int $spaceId, string $moduleId, array $skus): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'imports.read');
        $skus = array_values(array_unique($skus));
        if ($skus === []) {
            return [];
        }
        if (count($skus) > 100) {
            throw new DomainException('invalid_import_batch');
        }
        $q = $this->db->getQueryBuilder();
        $q->select('sku', 'id')->from('lf_items')
            ->where($q->expr()->eq('space_id',
                $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('sku',
                $q->createNamedParameter($skus, IQueryBuilder::PARAM_STR_ARRAY)));
        $found = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $item) {
            $found[(string)$item['sku']] = (int)$item['id'];
        }
        return $found;
    }

    /**
     * Create one catalog item through the canonical catalog rules. Prices stay
     * exact integer minor units in the space currency; a disabled source item is
     * disabled by the canonical update in the same caller transaction.
     *
     * @param array<string,mixed> $pricing
     * @return array<string,mixed>
     */
    public function importItem(int $spaceId, string $moduleId, string $sku, string $name,
        string $kind, int $unitPriceMinor, ?string $description, bool $active,
        array $pricing): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'imports.apply');
        try {
            $item = $this->catalog->createItem($spaceId, $sku, $name, $kind,
                $unitPriceMinor, $description, [], $pricing);
            if (!$active) {
                $item = $this->catalog->updateItem($spaceId, (int)$item['id'], $sku, $name,
                    $kind, $unitPriceMinor, $description, false, [], $pricing);
            }
            return $item;
        } catch (DomainException $e) {
            // A SKU claimed after inspection changed the approved batch (409).
            if ($e->getMessage() === 'sku_conflict') {
                throw new DomainException('import_conflict', previous: $e);
            }
            throw $e;
        }
    }

    /**
     * Read-only preflight of the canonical tax-rule create rules: returns the
     * blocking reason or null. A code period overlapping an existing revision, or
     * an unavailable tax-management capability, is reported, never worked around.
     */
    public function importTaxRuleBlock(int $spaceId, string $moduleId, string $code,
        string $validFrom, ?string $validThrough): ?string {
        $this->requireModuleCapability($spaceId, $moduleId, 'imports.read');
        try {
            $this->modules->requireEnabledForCapability($spaceId,
                \OCA\LibreFinance\Domain\Invoicing\TaxService::MODULE, 'invoices.tax.manage');
        } catch (\Throwable) {
            return 'tax_capability_unavailable';
        }
        $q = $this->db->getQueryBuilder();
        $q->select('valid_from', 'valid_through')->from('lfi_tax_rules')
            ->where($q->expr()->eq('space_id',
                $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('code', $q->createNamedParameter($code)));
        $newEnd = $validThrough ?? '9999-12-31';
        foreach ($q->executeQuery()->fetchAllAssociative() as $previous) {
            $previousEnd = $previous['valid_through'] ?? '9999-12-31';
            if ($validFrom <= $previousEnd && $previous['valid_from'] <= $newEnd) {
                return 'tax_period_overlap';
            }
        }
        return null;
    }

    /**
     * Create one dated tax-rule revision through the canonical tax service.
     * Existing rules and document snapshots are never changed.
     *
     * @return array<string,mixed>
     */
    public function importTaxRule(int $spaceId, string $moduleId, string $code,
        string $label, string $country, string $kind, int $rateBps, bool $inclusive,
        string $validFrom, ?string $validThrough, ?string $region, string $sourceRef): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'imports.apply');
        try {
            return \OCP\Server::get(\OCA\LibreFinance\Domain\Invoicing\TaxService::class)
                ->create($spaceId, $code, $label, $country, $kind, $rateBps, $inclusive,
                    $validFrom, $validThrough, $region, $sourceRef);
        } catch (DomainException $e) {
            if (in_array($e->getMessage(), ['tax_period_overlap', 'tax_concurrent_change'], true)) {
                throw new DomainException('import_conflict', previous: $e);
            }
            throw $e;
        }
    }

    /** Import-mapped custom-field entity kinds: kind => [table, invoice kind or null]. */
    private const IMPORT_CUSTOM_ENTITIES = [
        'contact' => ['lf_contacts', null], 'item' => ['lf_items', null],
        'bill' => ['lfi_invoices', 'bill'], 'invoice' => ['lfi_invoices', 'invoice'],
        'journal' => ['lf_journals', null],
    ];

    private function customFields(): \OCA\LibreFinance\Service\CustomFieldService {
        return \OCP\Server::get(\OCA\LibreFinance\Service\CustomFieldService::class);
    }

    /**
     * Existing definitions (including inactive ones) of one entity kind, for a
     * conflict-safe import comparison. Needs imports.read AND custom_fields.manage.
     *
     * @return list<array<string,mixed>>
     */
    public function importCustomFieldDefinitions(int $spaceId, string $moduleId,
        string $entityKind): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'imports.read');
        return $this->customFields()->definitionsForImport($spaceId, $entityKind);
    }

    /**
     * Stored custom values of mapped entities, keyed [entityId][fieldId].
     *
     * @param list<int> $entityIds
     * @return array<int,array<string,mixed>>
     */
    public function importCustomFieldValues(int $spaceId, string $moduleId, string $entityKind,
        array $entityIds): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'imports.read');
        return $this->customFields()->valuesForImport($spaceId, $entityKind, $entityIds);
    }

    /**
     * Which of the mapped entity IDs still exist in this workspace (an entity the
     * mapping points at may have been deleted). With no IDs: whether any entity of
     * the kind exists, as ID 0 => true.
     *
     * @param list<int> $ids
     * @return array<int,bool>
     */
    public function importCustomFieldEntities(int $spaceId, string $moduleId, string $entityKind,
        array $ids = []): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'imports.read');
        if (!isset(self::IMPORT_CUSTOM_ENTITIES[$entityKind])) {
            return [];
        }
        [$table, $invoiceKind] = self::IMPORT_CUSTOM_ENTITIES[$entityKind];
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from($table)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        if ($invoiceKind !== null) {
            $q->andWhere($q->expr()->eq('kind', $q->createNamedParameter($invoiceKind)));
        }
        if ($ids !== []) {
            $q->andWhere($q->expr()->in('id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
        } else {
            $q->setMaxResults(1);
        }
        $found = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $found[$ids === [] ? 0 : (int)$row['id']] = true;
        }
        return $found;
    }

    /**
     * Creates one definition through the native Field Studio rules (key, type, options,
     * required and the per-entity limit). A key or limit race is an import conflict.
     *
     * @param list<string> $options
     * @return array<string,mixed>
     */
    public function importCustomField(int $spaceId, string $moduleId, string $key,
        string $label, string $type, bool $required, array $options, string $entityKind): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'imports.apply');
        try {
            return $this->customFields()->create($spaceId, $key, $label, $type, $required,
                $options, $entityKind, rejectIfEntitiesExist: true);
        } catch (DomainException $e) {
            if (in_array($e->getMessage(), ['custom_field_key_conflict', 'custom_field_limit',
                'custom_field_entities_exist'], true)) {
                throw new DomainException('import_conflict', previous: $e);
            }
            throw $e;
        }
    }

    /**
     * Writes one typed value, never over a different existing value, and returns the
     * value row ID. The entity must exist in this workspace.
     */
    public function importCustomValue(int $spaceId, string $moduleId, string $entityKind,
        int $entityId, int $fieldId, mixed $value): int {
        $this->requireModuleCapability($spaceId, $moduleId, 'imports.apply');
        if (($this->importCustomFieldEntities($spaceId, $moduleId, $entityKind, [$entityId])[$entityId] ?? false) !== true) {
            throw new DomainException('import_conflict');
        }
        try {
            return $this->customFields()->importValue($spaceId, $entityKind, $entityId, $fieldId, $value);
        } catch (DomainException $e) {
            if ($e->getMessage() === 'custom_field_value_conflict') {
                throw new DomainException('import_conflict', previous: $e);
            }
            throw $e;
        }
    }

    /**
     * Read-only preflight of a historical purchase bill: the blocking reason or
     * null. Reports an unavailable invoicing capability, an invalid or already
     * used bill number and an origin identity that already points elsewhere.
     */
    public function importBillBlock(int $spaceId, string $moduleId, string $number,
        string $sourceNamespace, string $sourceCompany, string $sourceRecordId,
        string $kind = 'bill'): ?string {
        $this->requireModuleCapability($spaceId, $moduleId, 'imports.read');
        $kind = $kind === 'invoice' ? 'invoice' : 'bill';
        try {
            $this->modules->requireEnabledForCapability($spaceId,
                'librefinance_invoicing', 'invoice.manage');
        } catch (\Throwable) {
            return 'bill_capability_unavailable';
        }
        $number = strtoupper(trim($number, ' '));
        if (!preg_match('~^[A-Z0-9_./: -]{2,80}$~D', $number)) {
            return 'bill_number_invalid';
        }
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lfi_invoices')
            ->where($q->expr()->eq('space_id',
                $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('kind', $q->createNamedParameter($kind)))
            ->andWhere($q->expr()->eq('number', $q->createNamedParameter($number)));
        if ($q->executeQuery()->fetchOne() !== false) {
            return 'bill_number_in_use';
        }
        try {
            \OCP\Server::get(\OCA\LibreFinance\Domain\Invoicing\OriginIdentityService::class)
                ->lookup($spaceId, $sourceNamespace, $sourceCompany, $kind, $sourceRecordId);
            return 'origin_identity_conflict';
        } catch (DomainException $e) {
            return $e->getMessage() === 'origin_identity_not_found' ? null : 'bill_origin_invalid';
        }
    }

    /**
     * Read-only exact totals of historical bill lines through the native tax
     * calculator. A rejection by the core is returned as its stable reason.
     *
     * @param list<array<string,mixed>> $lines
     * @return array{totals:?array<string,int>,reason:?string}
     */
    public function importBillTotals(int $spaceId, string $moduleId, string $issueOn,
        array $lines, string $country, ?string $region = null): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'imports.read');
        try {
            return ['totals' => \OCP\Server::get(\OCA\LibreFinance\Domain\Invoicing\InvoiceService::class)
                ->previewTotals($spaceId, $issueOn, $lines, $country, $region, true), 'reason' => null];
        } catch (DomainException $e) {
            return ['totals' => null, 'reason' => 'bill_calculation_rejected'];
        }
    }

    /**
     * Apply one historical purchase bill through the native invoicing and
     * obligation services, with its origin identity and original-status
     * evidence, in the caller's transaction. Creates no payment, allocation,
     * journal or fiscal document.
     *
     * @param list<array<string,mixed>> $lines
     * @param array{subtotalMinor:?int,taxMinor:?int,totalMinor:int} $expected
     * @return array<string,mixed>
     */
    public function importBill(int $spaceId, string $moduleId, string $number, int $contactId,
        string $issueOn, string $dueOn, array $lines, string $country, ?string $region,
        string $sourceNamespace, string $sourceCompany, string $sourceRecordId,
        string $sourceStatus, ?string $sourceReference, array $expected, int $paidMinor,
        array $sourceEvidence = [], ?int $categoryId = null): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'imports.apply');
        try {
            return \OCP\Server::get(\OCA\LibreFinance\Domain\Invoicing\InvoiceService::class)
                ->importHistoricalBill($spaceId, $number, $contactId, $issueOn, $dueOn,
                    $lines, $country, $region, $sourceNamespace, $sourceCompany,
                    $sourceRecordId, $sourceStatus, $sourceReference, $expected, $paidMinor,
                    $sourceEvidence, $categoryId);
        } catch (DomainException $e) {
            // A mapped category that changed since the plan (now a parent, other kind or gone)
            // is a conflict of the approved batch, like a changed number or origin.
            if (in_array($e->getMessage(), ['invoice_number_conflict',
                'origin_identity_conflict', 'invoice_concurrent_change', 'category_not_leaf',
                'category_kind_mismatch', 'category_not_found'], true)) {
                throw new DomainException('import_conflict', previous: $e);
            }
            throw $e;
        }
    }

    /**
     * Apply one historical sales invoice through the native invoicing and
     * obligation services, with its origin identity and original-status
     * evidence, in the caller's transaction. Creates no payment, allocation,
     * journal, fiscal document or outbound collection.
     *
     * @param list<array<string,mixed>> $lines
     * @param array{subtotalMinor:?int,taxMinor:?int,totalMinor:int} $expected
     * @return array<string,mixed>
     */
    public function importSalesInvoice(int $spaceId, string $moduleId, string $number, int $contactId,
        string $issueOn, string $dueOn, array $lines, string $country, ?string $region,
        string $sourceNamespace, string $sourceCompany, string $sourceRecordId,
        string $sourceStatus, ?string $sourceReference, array $expected, int $paidMinor,
        array $sourceEvidence = [], ?int $categoryId = null): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'imports.apply');
        try {
            return \OCP\Server::get(\OCA\LibreFinance\Domain\Invoicing\InvoiceService::class)
                ->importHistoricalInvoice($spaceId, $number, $contactId, $issueOn, $dueOn,
                    $lines, $country, $region, $sourceNamespace, $sourceCompany,
                    $sourceRecordId, $sourceStatus, $sourceReference, $expected, $paidMinor,
                    $sourceEvidence, $categoryId);
        } catch (DomainException $e) {
            // A mapped category that changed since the plan (now a parent, other kind or gone)
            // is a conflict of the approved batch, like a changed number or origin.
            if (in_array($e->getMessage(), ['invoice_number_conflict',
                'origin_identity_conflict', 'invoice_concurrent_change', 'category_not_leaf',
                'category_kind_mismatch', 'category_not_found'], true)) {
                throw new DomainException('import_conflict', previous: $e);
            }
            throw $e;
        }
    }

    /**
     * Plan-bound, bounded and resumable catalog import for extension apps.
     * The caller's module must hold imports.apply; the importer re-checks the
     * capability and revalidates the exact plan inside each batch transaction.
     *
     * @return array<string,mixed>
     */
    public function importCatalogBatch(int $spaceId, string $moduleId, string $exportJson,
        string $previewHash, string $planHash, bool $confirmed, int $destinationCompanyId = 0,
        string $cutoff = '', int $limit = 0, int $offset = 0): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'imports.apply');
        if ($planHash === '') {
            // The public operation never offers the unbound whole-batch path.
            throw new DomainException('invalid_import_plan_binding');
        }
        return \OCP\Server::get(\OCA\LibreFinance\Service\ImportService::class)->apply(
            $spaceId, $exportJson, $previewHash, $confirmed, $planHash,
            $destinationCompanyId, $cutoff, $limit, $offset);
    }

    /**
     * Read-only verified source/destination identity and relation report.
     *
     * @return array<string,mixed>
     */
    public function importCatalogReport(int $spaceId, string $moduleId,
        string $sourceCompanyId, string $sourceSystem = 'generic', int $afterId = 0): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'imports.read');
        return \OCP\Server::get(\OCA\LibreFinance\Service\ImportService::class)
            ->importReport($spaceId, $sourceCompanyId, $sourceSystem, $afterId);
    }

    public function accountIdByCode(int $spaceId, string $moduleId, string $code): int {
        $this->requireModuleCapability($spaceId, $moduleId, 'imports.read');
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'active')->from('lf_accounts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('code', $q->createNamedParameter(strtoupper($code))));
        $account = $q->executeQuery()->fetchAssociative();
        if ($account === false || !(bool)$account['active']) {
            throw new DomainException('account_not_found');
        }
        return (int)$account['id'];
    }

    /**
     * Fetch verified account codes for an authorized import in one scoped read.
     * @param list<string> $codes
     * @return array<string,array{id:int,class:string}>
     */
    public function importAccountCodes(int $spaceId, string $moduleId, array $codes): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'imports.read');
        $codes = array_values(array_unique($codes));
        if ($codes === []) {
            return [];
        }
        if (count($codes) > 100) {
            throw new DomainException('invalid_import_batch');
        }
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'code', 'class', 'active', 'kind')->from('lf_accounts')
            ->where($q->expr()->eq('space_id',
                $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('code',
                $q->createNamedParameter($codes, IQueryBuilder::PARAM_STR_ARRAY)));
        $result = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $account) {
            if ((bool)$account['active'] && $account['kind'] === 'leaf') {
                $result[$account['code']] = [
                    'id' => (int)$account['id'],
                    'class' => (string)$account['class'],
                ];
            }
        }
        return $result;
    }

    /**
     * Prevent preview from claiming a category code is available when already
     * owned by an unrelated imported/manual category in this finance space.
     * @param list<string> $codes
     * @return array<string,int>
     */
    public function importCategoryCodes(int $spaceId, string $moduleId, array $codes): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'imports.read');
        $codes = array_values(array_unique($codes));
        if ($codes === []) {
            return [];
        }
        if (count($codes) > 100) {
            throw new DomainException('invalid_import_batch');
        }
        $q = $this->db->getQueryBuilder();
        $q->select('code', 'id')->from('lf_categories')
            ->where($q->expr()->eq('space_id',
                $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('code',
                $q->createNamedParameter($codes, IQueryBuilder::PARAM_STR_ARRAY)));
        $codesFound = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $category) {
            $codesFound[$category['code']] = (int)$category['id'];
        }
        return $codesFound;
    }

    /**
     * Advisory, read-only accounting period state for a calendar day. The
     * authoritative check stays inside the core posting transaction, which
     * rejects a new posting into a closed period with fiscal_period_closed
     * (HTTP 409 on the REST routes); replaying an exact prior request is not
     * rejected. A date outside every definition is open.
     *
     * @return array{date:string,status:string,postingAllowed:bool,periodId:?int,cutoff:?string}
     */
    public function periodState(int $spaceId, string $moduleId, string $date): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'ledger.post');
        try {
            $period = $this->periods->resolve($spaceId, $date)['period'];
        } catch (DomainException $e) {
            if ($e->getMessage() !== 'invalid_fiscal_date') {
                throw $e;
            }
            // A well-formed calendar day outside the supported fiscal years is
            // covered by no definition and stays open, as the ledger accepts it.
            $day = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) === 1
                ? \DateTimeImmutable::createFromFormat('!Y-m-d', $date, new \DateTimeZone('UTC'))
                : false;
            if ($day === false || $day->format('Y-m-d') !== $date) {
                throw $e;
            }
            $period = null;
        }
        $closed = $period !== null && $period['status'] === FiscalPeriodService::STATUS_CLOSED;
        return [
            'date' => $date,
            'status' => $closed ? FiscalPeriodService::STATUS_CLOSED : FiscalPeriodService::STATUS_OPEN,
            'postingAllowed' => !$closed,
            'periodId' => $period === null ? null : (int)$period['id'],
            'cutoff' => $period['cutoff'] ?? null,
        ];
    }

    public function currency(int $spaceId, string $moduleId): string {
        $this->requireModuleCapability($spaceId, $moduleId, 'workspace.read');
        $q = $this->db->getQueryBuilder();
        $q->select('currency')->from('lf_spaces')
            ->where($q->expr()->eq('id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $value = $q->executeQuery()->fetchOne();
        if ($value === false) {
            throw new DomainException('space_not_found');
        }
        return (string)$value;
    }

    /**
     * Functional currency and registered scale for destination ledger controls.
     * Unknown precision is null, never assumed; no rate or conversion is implied.
     *
     * @return array{currency:string,currencyPrecision:?int}
     */
    public function ledgerControlScope(int $spaceId, string $moduleId): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'reports.read');
        $currency = $this->currency($spaceId, $moduleId);
        return ['currency' => $currency,
            'currencyPrecision' => CurrencyMetadata::readMetadata($currency)['currencyPrecision']];
    }

    /**
     * Save a file the module generated (kind `nfse`: the NFS-e XML or printable PDF) where the workspace's file
     * layout for that kind says, as the signed-in person, and link it as evidence of the module's own record:
     * the subject type is always the module id, so a module never attaches files to core records. Values fill
     * the kind's placeholders (`date` YYYY-MM-DD is required). Throws file_root_not_configured when no root
     * folder is set for the kind; the caller decides whether that blocks its own operation.
     *
     * @param array<string,?string> $values
     * @return array{path:string,evidence:array<string,mixed>}
     */
    public function storeModuleFile(int $spaceId, string $moduleId, string $kind, string $subjectId,
        array $values, string $extension, string $content): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'evidence.link');
        return $this->files->storeGenerated($spaceId, $kind, $moduleId, $subjectId, $values, $extension, $content);
    }

    /**
     * Validate the issuer against an active legal company inside the authorized
     * space. A CNPJ typed in a client form is never sufficient authority.
     */
    public function requireCompanyCnpj(int $spaceId, string $moduleId,
        int $companyId, string $issuerCnpj): void {
        $this->requireModuleCapability($spaceId, $moduleId, 'companies.resolve');
        if ($companyId < 1 || !preg_match('/^[0-9]{14}$/D', $issuerCnpj)) {
            throw new DomainException('invalid_company_issuer');
        }
        $q = $this->db->getQueryBuilder();
        $q->select('tax_id', 'active', 'country')->from('lf_companies')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        if (!$row || !(bool)$row['active']) {
            throw new DomainException('company_not_found');
        }
        if ($row['country'] !== 'BR' || $row['tax_id'] !== $issuerCnpj) {
            throw new DomainException('issuer_company_mismatch');
        }
    }

    /**
     * @param string|null $documentKind 'invoice' (sales) refuses the purchase-only
     *        neutral `payee` contact kind; 'bill' and null accept it.
     */
    public function requireActiveContact(int $spaceId, string $moduleId, int $contactId,
        ?string $documentKind = null): void {
        $this->requireModuleCapability($spaceId, $moduleId, 'contacts.read');
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'active', 'kind')->from('lf_contacts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)));
        $contact = $q->executeQuery()->fetchAssociative();
        if ($contact === false || !(bool)$contact['active']) {
            throw new DomainException('contact_not_found');
        }
        if ($documentKind === 'invoice' && ($contact['kind'] ?? null) === 'payee') {
            throw new DomainException('contact_not_customer');
        }
    }

    /**
     * Verified HISTORICAL reference to a contact of this space, active or
     * archived. Only the historical import path may use it: an archived
     * contact is never reactivated and never becomes selectable for a new live
     * document (those keep requireActiveContact()). A missing contact, or one
     * of another space, is rejected exactly like the live check.
     */
    public function requireHistoricalContact(int $spaceId, string $moduleId, int $contactId, ?string $documentKind = null): void {
        $this->requireModuleCapability($spaceId, $moduleId, 'contacts.read');
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'kind')->from('lf_contacts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)));
        $contact = $q->executeQuery()->fetchAssociative();
        if ($contact === false) {
            throw new DomainException('contact_not_found');
        }
        if ($documentKind === 'invoice' && ($contact['kind'] ?? null) === 'payee') {
            throw new DomainException('contact_not_customer');
        }
    }

    /**
     * Category of this space that may classify a document of the given kind:
     * income categories classify sales invoices ('invoice'), expense
     * categories classify bills ('bill'). A live classification needs an
     * active category; the historical import path ($historical) also accepts
     * an inactive one, which is never reactivated. A missing category, one of
     * another space or of the other kind is rejected.
     */
    public function requireDocumentCategory(int $spaceId, string $moduleId, int $categoryId,
        string $documentKind, bool $historical = false): void {
        $this->requireModuleCapability($spaceId, $moduleId, 'categories.read');
        $expected = match ($documentKind) {
            'invoice' => 'income', 'bill' => 'expense',
            default => throw new DomainException('invalid_invoice_kind'),
        };
        if ($this->db->inTransaction()) {
            // The caller is about to store the reference: lock the row (same-value write) so a
            // concurrent category delete waits for this transaction and then sees the reference.
            $lock = $this->db->getQueryBuilder();
            $lock->update('lf_categories')
                ->set('space_id', $lock->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT))
                ->where($lock->expr()->eq('space_id', $lock->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($lock->expr()->eq('id', $lock->createNamedParameter($categoryId, IQueryBuilder::PARAM_INT)));
            // Matched rows (Nextcloud enables MYSQL_ATTR_FOUND_ROWS): 0 means it was deleted meanwhile.
            if ($lock->executeStatement() !== 1) {
                throw new DomainException('category_not_found');
            }
        }
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'kind', 'active')->from('lf_categories')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($categoryId, IQueryBuilder::PARAM_INT)));
        // Inside a transaction read the latest committed rows (locking reads): on MySQL/MariaDB
        // REPEATABLE READ a plain SELECT could reuse a snapshot taken before the lock above.
        $locking = $this->db->inTransaction()
            && $this->db->getDatabaseProvider() !== IDBConnection::PLATFORM_SQLITE;
        if ($locking) {
            $q->forUpdate();
        }
        $category = $q->executeQuery()->fetchAssociative();
        if ($category === false || (!$historical && !(bool)$category['active'])) {
            throw new DomainException('category_not_found');
        }
        if ($category['kind'] !== $expected) {
            throw new DomainException('category_kind_mismatch');
        }
        // Only leaf categories classify documents natively (a parent only groups its children). A historical
        // import keeps the source's category, a parent included, as it was.
        if ($historical) {
            return;
        }
        $children = $this->db->getQueryBuilder();
        $children->select('id')->from('lf_categories')
            ->where($children->expr()->eq('space_id', $children->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($children->expr()->eq('parent_id', $children->createNamedParameter($categoryId, IQueryBuilder::PARAM_INT)))
            ->setMaxResults(1);
        if ($locking) {
            $children->forUpdate();
        }
        if ($children->executeQuery()->fetchOne() !== false) {
            throw new DomainException('category_not_leaf');
        }
    }

    /**
     * Versioned identity projection of one contact for an immutable document
     * snapshot. Reads the contact as it is now, archived or not, inside the
     * caller's issue transaction; requires contacts.read.
     *
     * @return array<string,mixed>
     */
    public function contactIdentitySnapshot(int $spaceId, string $moduleId, int $contactId): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'contacts.read');
        if (!$this->db->inTransaction()) {
            throw new \LogicException('contact_snapshot_requires_transaction');
        }
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lf_contacts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false) {
            throw new DomainException('contact_not_found');
        }
        return \OCA\LibreFinance\Service\ContactProfile::snapshot($row);
    }

    /**
     * Resolve a bounded set of active bank-account IDs for cross-app imports
     * in ONE authorized, space-filtered query. Never returns account numbers.
     *
     * @param list<int> $ids
     * @return array<int,string> account ID => currency
     */
    public function requireBankImportAccounts(int $spaceId, string $moduleId, array $ids,
        bool $includeInactive = false): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'bank.manage');
        $ids = array_values(array_unique($ids));
        if ($ids === [] || count($ids) > 100) {
            throw new DomainException('invalid_import_batch');
        }
        foreach ($ids as $id) {
            if (!is_int($id) || $id <= 0) {
                throw new DomainException('bank_account_not_found');
            }
        }
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'currency', 'active', 'is_bank')->from('lf_accounts')
            ->where($q->expr()->eq('space_id',
                $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('id',
                $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
        $accounts = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            // An inactive account is accepted only for historical source evidence.
            if ((!$includeInactive && !(bool)$row['active']) || !(bool)$row['is_bank']) {
                throw new DomainException('bank_account_not_found');
            }
            $accounts[(int)$row['id']] = (string)$row['currency'];
        }
        if (count($accounts) !== count($ids)) {
            throw new DomainException('bank_account_not_found');
        }
        return $accounts;
    }

    public function requireBankAccount(int $spaceId, string $moduleId, int $accountId): string {
        $this->requireModuleCapability($spaceId, $moduleId, 'bank.use');
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'currency', 'active', 'is_bank')->from('lf_accounts')
            ->where($q->expr()->eq('id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $account = $q->executeQuery()->fetchAssociative();
        if (!$account || !(bool)$account['active'] || !(bool)$account['is_bank']) {
            throw new DomainException('bank_account_not_found');
        }
        return (string)$account['currency'];
    }

    /**
     * Reserve active bank accounts against concurrent deletion. Call only
     * inside the caller's open transaction, before creating ANY reference.
     * All IDs are ordered to prevent cross-module deadlocks.
     *
     * @param list<int> $accountIds
     * @return array<int,string> account ID => currency
     */
    public function reserveBankAccountsForWrite(int $spaceId, string $moduleId,
        array $accountIds, bool $includeInactive = false): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'bank.use');
        if (!$this->db->inTransaction()) {
            throw new \LogicException('bank_reference_guard_requires_transaction');
        }
        if ($accountIds === [] || count($accountIds) > 100) {
            throw new DomainException('invalid_import_batch');
        }
        $ids = array_values(array_unique($accountIds));
        sort($ids, SORT_NUMERIC);
        $result = [];
        foreach ($ids as $id) {
            if (!is_int($id) || $id <= 0) {
                throw new DomainException('bank_account_not_found');
            }
            // Inactive accounts are locked without reactivation (historical evidence only).
            $result[$id] = $this->accountGuard->reserve($spaceId, $id, true, $includeInactive);
        }
        return $result;
    }

    /**
     * $includeInactive (imported history only): the bank account may be inactive, archived at the source,
     * when the journal is the imported cash journal of its own historical statement row.
     */
    public function journalContainsBankPosting(int $spaceId, string $moduleId,
        int $accountId, int $journalId, int $amountMinor, bool $includeInactive = false): void {
        if ($includeInactive) {
            $this->requireModuleCapability($spaceId, $moduleId, 'bank.use');
            $a = $this->db->getQueryBuilder();
            $a->select('id')->from('lf_accounts')
                ->where($a->expr()->eq('id', $a->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)))
                ->andWhere($a->expr()->eq('space_id', $a->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($a->expr()->eq('is_bank', $a->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)));
            if ($a->executeQuery()->fetchOne() === false) {
                throw new DomainException('bank_account_not_found');
            }
        } else {
            $this->requireBankAccount($spaceId, $moduleId, $accountId);
        }
        $q = $this->db->getQueryBuilder();
        $q->select('p.id')->from('lf_postings', 'p')
            ->innerJoin('p', 'lf_journals', 'j', 'j.id = p.journal_id')
            ->where($q->expr()->eq('p.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('j.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('p.account_id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('p.journal_id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('p.amount_minor', $q->createNamedParameter($amountMinor, IQueryBuilder::PARAM_INT)));
        if ($q->executeQuery()->fetchOne() === false) {
            throw new DomainException('journal_posting_not_found');
        }
    }

    /** Journal key prefixes the core reserves for its own journals; a module key never starts with one. */
    private const RESERVED_JOURNAL_KEY_PREFIXES = [self::NATIVE_OPENING_KEY_PREFIX,
        HistoricalCashPostingService::OPENING, HistoricalCashPostingService::TRANSFER,
        HistoricalCashPostingService::TRANSACTION,
        \OCA\LibreFinance\Domain\Accounting\ModuleJournalRequest::JOURNAL_KEY_PREFIX];

    /** Case-insensitive: the exclusions of cashEvents use LIKE, which is case-insensitive on MySQL. */
    private static function requireUnreservedJournalKey(string $externalKey): void {
        foreach (self::RESERVED_JOURNAL_KEY_PREFIXES as $prefix) {
            if (strncasecmp($externalKey, $prefix, strlen($prefix)) === 0) {
                throw new DomainException('reserved_journal_key');
            }
        }
    }

    private function journalKeyExists(int $spaceId, string $externalKey): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_journals')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('external_key', $q->createNamedParameter($externalKey)));
        return $q->executeQuery()->fetchOne() !== false;
    }

    /**
     * Post the two-leg journal of a confirmed, source-only neutral payment through the normal
     * ledger posting boundary (ledger.post authorization, period lock, replay by key). The
     * bank leg is debited for an inflow and credited for an outflow; the counteraccount is the
     * explicit, verified code of the bundle and is never inferred. Returns the journal ID; an
     * exact retry under the same key returns the original journal.
     *
     * The key must not start with a prefix the core reserves for its own journals ('opening:', 'hcop:',
     * 'hctr:', 'hctx:', 'mj:', compared case-insensitively): such a journal would be hidden from cashEvents or
     * mistaken for imported history, so it is refused with reserved_journal_key.
     *
     * @return array{journalId:int,replayed:bool}
     */
    public function postImportedPaymentJournal(int $spaceId, string $moduleId, string $date, string $memo,
        string $externalKey, int $bankAccountId, string $counteraccountCode, int $amountMinor, bool $inflow): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'imports.apply');
        self::requireUnreservedJournalKey($externalKey);
        if ($this->journalKeyExists($spaceId, $externalKey)) {
            // An exact retry replays the original journal: the capability is still required and
            // the account must be a bank account of this space, but it may have been deactivated
            // since. A NEW journal always needs an active bank account.
            $this->requireModuleCapability($spaceId, $moduleId, 'bank.use');
            $q = $this->db->getQueryBuilder();
            $q->select('id')->from('lf_accounts')
                ->where($q->expr()->eq('id', $q->createNamedParameter($bankAccountId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('is_bank', $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)));
            if ($q->executeQuery()->fetchOne() === false) {
                throw new DomainException('bank_account_not_found');
            }
        } else {
            $this->requireBankAccount($spaceId, $moduleId, $bankAccountId);
        }
        try {
            $counterId = $this->accountIdByCode($spaceId, $moduleId, $counteraccountCode);
        } catch (DomainException $e) {
            // The active-account rule applies only when a NEW journal would be posted: an
            // exact retry of an already posted payment (same key) must still replay, even
            // when the zero-balance counteraccount was deactivated afterwards.
            if ($e->getMessage() !== 'account_not_found' || !$this->journalKeyExists($spaceId, $externalKey)) {
                throw $e;
            }
            $q = $this->db->getQueryBuilder();
            $q->select('id')->from('lf_accounts')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('code', $q->createNamedParameter(strtoupper($counteraccountCode))));
            $row = $q->executeQuery()->fetchOne();
            if ($row === false) {
                throw $e;
            }
            $counterId = (int)$row;
        }
        if ($counterId === $bankAccountId || $amountMinor <= 0) {
            throw new DomainException('invalid_allocation');
        }
        // Groups never receive postings. Rejecting one here, before the ledger opens its own
        // (nested) transaction, keeps the caller's outer transaction free of a nested rollback
        // that could otherwise mark it rollback-only. A same-key replay is never denied.
        if (!$this->journalKeyExists($spaceId, $externalKey)) {
            $q = $this->db->getQueryBuilder();
            $q->select('kind')->from('lf_accounts')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('id', $q->createNamedParameter($counterId, IQueryBuilder::PARAM_INT)));
            $kind = $q->executeQuery()->fetchOne();
            if ($kind !== false && (string)$kind !== \OCA\LibreFinance\Domain\Accounting\AccountHierarchy::KIND_LEAF) {
                throw new DomainException('account_not_postable');
            }
        }
        $signed = $inflow ? $amountMinor : -$amountMinor;
        $result = $this->ledger->postJournal($spaceId, $date, $memo, $externalKey, [
            ['accountId' => $bankAccountId, 'functionalMinor' => $signed, 'kind' => 'conversion'],
            ['accountId' => $counterId, 'functionalMinor' => -$signed, 'kind' => 'conversion'],
        ]);
        return ['journalId' => (int)$result['id'], 'replayed' => (bool)$result['replayed']];
    }

    /**
     * Dimension allocations of one posting (keyset page). Contract for migration, reports and
     * budgets: signed integer minor units, immutable value snapshot, reversal link. Grants no
     * balance or access by dimension membership; the caller needs ledger.read in the space.
     */
    public function postingAllocations(int $spaceId, string $moduleId, int $postingId, int $afterId = 0): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'ledger.read');
        return $this->dimensions->allocationsForPosting($spaceId, $postingId, $afterId);
    }

    /** Dimension allocations of every posting of one journal (keyset page). */
    public function journalAllocations(int $spaceId, string $moduleId, int $journalId, int $afterId = 0): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'ledger.read');
        return $this->dimensions->allocationsForJournal($spaceId, $journalId, $afterId);
    }

    /** Drill-down of the allocations of one dimension value (keyset page). */
    public function valueAllocations(int $spaceId, string $moduleId, int $definitionId, int $valueId,
        int $afterId = 0): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'ledger.read');
        return $this->dimensions->allocationsForValue($spaceId, $definitionId, $valueId, $afterId);
    }

    /**
     * Authorize read-only migration control totals: both the report and the
     * obligation read capabilities of this very workspace are required, so a
     * caller without either one never learns any total.
     */
    public function requireMigrationControlRead(int $spaceId): void {
        $this->requireModuleCapability($spaceId, 'librefinance_reports', 'reports.read');
        $this->requireModuleCapability($spaceId, 'librefinance_obligations', 'obligations.read');
    }

    /**
     * Independent, ledger-backed expected bank closing balance at an inclusive
     * effective date: the signed (debit-positive) sum of the postings of every
     * bank-flagged account in posted journals only. It is read from the ledger,
     * never from statement rows or imported balances. Mixed currencies, a value
     * that is not an exact integer or an unknown scale make it unavailable
     * (null), never zero. Nothing is converted, inferred or written.
     *
     * @return array{currency:string,precision:?int,minor:?string,reason:?string,postings:int}
     */
    public function bankClosingBalance(int $spaceId, string $effectiveOn): array {
        $this->requireMigrationControlRead($spaceId);
        if (preg_match('/\A(?!0000)[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $effectiveOn) !== 1) {
            throw new DomainException('invalid_date');
        }
        self::date($effectiveOn);
        $scope = $this->ledgerControlScope($spaceId, 'librefinance_reports');
        $currency = $scope['currency'];
        $q = $this->db->getQueryBuilder();
        // SQLite raises on an intermediate int64 overflow of SUM even when the final total is
        // representable, so it is aggregated exactly as two split sums (quotient and remainder by
        // 2^32, each far from overflow) and recombined in PHP. Other databases sum directly.
        $split = $this->db->getDatabaseProvider() === IDBConnection::PLATFORM_SQLITE;
        if ($split) {
            $q->selectAlias($q->createFunction('SUM(p.amount_minor / 4294967296)'), 'hi_minor')
                ->selectAlias($q->createFunction('SUM(p.amount_minor % 4294967296)'), 'lo_minor');
        } else {
            $q->selectAlias($q->createFunction('SUM(p.amount_minor)'), 'total_minor');
        }
        $q->selectAlias($q->createFunction('COUNT(p.id)'), 'row_count')
            ->selectAlias($q->createFunction('MIN(p.currency)'), 'min_currency')
            ->selectAlias($q->createFunction('MAX(p.currency)'), 'max_currency')
            ->from('lf_postings', 'p')
            ->innerJoin('p', 'lf_journals', 'j', 'j.id = p.journal_id AND j.space_id = p.space_id')
            ->innerJoin('p', 'lf_accounts', 'a', 'a.id = p.account_id AND a.space_id = p.space_id')
            ->where($q->expr()->eq('p.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('a.is_bank', $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
            ->andWhere($q->expr()->eq('j.status', $q->createNamedParameter('posted')))
            ->andWhere($q->expr()->lte('j.effective_on', $q->createNamedParameter($effectiveOn)));
        // Any database failure propagates: it is never reported as an overflow.
        $row = $q->executeQuery()->fetchAssociative();
        $overflow = false;
        if ($split && $row !== false && (int)$row['row_count'] > 0) {
            $row['total_minor'] = self::combineSplitTotal((int)$row['hi_minor'], (int)$row['lo_minor']);
            $overflow = $row['total_minor'] === null;
        }
        $result = ['currency' => $currency, 'precision' => $scope['currencyPrecision'],
            'minor' => null, 'reason' => null,
            'postings' => $row === false ? 0 : (int)$row['row_count']];
        if ($result['postings'] === 0) {
            // No posted bank postings at the cutoff: no ledger evidence, so no control (never a guessed zero).
            return $result;
        }
        if ($scope['currencyPrecision'] === null) {
            $result['reason'] = 'unknown_currency_precision';
            return $result;
        }
        if ($row === false || (int)$row['row_count'] === 0) {
            $result['minor'] = '0';
            return $result;
        }
        if ($row['min_currency'] !== $currency || $row['max_currency'] !== $currency) {
            $result['reason'] = 'ledger_currency_mismatch';
            return $result;
        }
        if ($overflow) {
            $result['reason'] = 'total_overflow';
            return $result;
        }
        $total = is_int($row['total_minor']) ? (string)$row['total_minor'] : $row['total_minor'];
        if (!is_string($total) || preg_match('/^(?:0|-?[1-9][0-9]{0,37})$/D', $total) !== 1) {
            $result['reason'] = 'unavailable';
            return $result;
        }
        $result['minor'] = $total;
        return $result;
    }

    /**
     * Recombine the split SQLite aggregate (sum of quotients and sum of remainders by 2^32) into
     * the exact signed 64-bit total, or null when that total is not representable.
     */
    public static function combineSplitTotal(int $hi, int $lo): ?string {
        $base = 4294967296;
        $carry = intdiv($lo, $base);
        $rest = $lo - $carry * $base;
        if ($rest < 0) {
            $rest += $base;
            $carry--;
        }
        $high = $hi + $carry;
        if (!is_int($high) || $high < -2147483648 || $high > 2147483647) {
            return null;
        }
        return (string)($high * $base + $rest);
    }

    /** Returns net revenue and expenses for a period. Amounts use integer minor units. */
    public function profitLoss(int $spaceId, string $moduleId, string $from, string $through): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'reports.read');
        self::date($from);
        self::date($through);
        if ($through < $from) {
            throw new DomainException('invalid_period');
        }
        $q = $this->db->getQueryBuilder();
        $q->select('a.class')
            ->selectAlias($q->createFunction('SUM(p.amount_minor)'), 'total_minor')
            ->from('lf_postings', 'p')
            ->innerJoin('p', 'lf_journals', 'j', 'j.id = p.journal_id')
            ->innerJoin('p', 'lf_accounts', 'a', 'a.id = p.account_id')
            ->where($q->expr()->eq('p.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('j.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('a.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->gte('j.effective_on', $q->createNamedParameter($from)))
            ->andWhere($q->expr()->lte('j.effective_on', $q->createNamedParameter($through)))
            ->andWhere($q->expr()->in('a.class', $q->createNamedParameter(['revenue', 'expense'], IQueryBuilder::PARAM_STR_ARRAY)))
            ->groupBy('a.class');
        $totals = ['revenue' => 0, 'expense' => 0];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $totals[(string)$row['class']] = (int)$row['total_minor'];
        }
        $currency = $this->currency($spaceId, $moduleId);
        $meta = CurrencyMetadata::readMetadata($currency);
        return ['from' => $from, 'through' => $through,
            'currency' => $currency,
            'currencyPrecision' => $meta['currencyPrecision'],
            'currencyMetadataVersion' => $meta['currencyMetadataVersion'],
            'revenueMinor' => -$totals['revenue'],
            'expenseMinor' => $totals['expense'],
            'resultMinor' => -$totals['revenue'] - $totals['expense'],
        ];
    }

    /**
     * Realized cash-flow by month, across all bank/cash accounts of ONE space.
     * Bank-to-bank transfers contribute net zero rather than inflating income
     * and expenses. This is not a forecast and not an IAS 7 cash-flow statement.
     * Both queries are bounded aggregate scans, never per-journal PHP queries.
     */
    public function cashFlow(int $spaceId, string $moduleId,
        string $from, string $through, int $bankAccountId = 0): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'reports.read');
        self::date($from);
        self::date($through);
        if ($through < $from) {
            throw new DomainException('invalid_period');
        }
        if ($bankAccountId < 0) {
            throw new DomainException('invalid_account_id');
        }
        if ($bankAccountId > 0) {
            $account = $this->db->getQueryBuilder();
            $account->select('id')->from('lf_accounts')
                ->where($account->expr()->eq('space_id', $account->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($account->expr()->eq('id', $account->createNamedParameter($bankAccountId, IQueryBuilder::PARAM_INT)))
                ->andWhere($account->expr()->eq('is_bank', $account->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)));
            if ($account->executeQuery()->fetchOne() === false) {
                throw new DomainException('bank_account_not_found');
            }
        }
        $q = $this->db->getQueryBuilder();
        $q->selectAlias($q->createFunction('SUM(p.amount_minor)'), 'opening_minor')
            ->from('lf_postings', 'p')
            ->innerJoin('p', 'lf_accounts', 'a', 'a.id = p.account_id')
            ->innerJoin('p', 'lf_journals', 'j', 'j.id = p.journal_id')
            ->where($q->expr()->eq('p.space_id',
                $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('a.space_id',
                $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('j.space_id',
                $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('a.is_bank',
                $q->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->lt('j.effective_on',
                $q->createNamedParameter($from)));
        if ($bankAccountId > 0) {
            $q->andWhere($q->expr()->eq('p.account_id', $q->createNamedParameter($bankAccountId, IQueryBuilder::PARAM_INT)));
        }
        $opening = (int)($q->executeQuery()->fetchOne() ?: 0);

        $q = $this->db->getQueryBuilder();
        $monthExpr = 'SUBSTR(j.effective_on, 1, 7)';
        $q->selectAlias($q->createFunction($monthExpr), 'month')
            ->selectAlias($q->createFunction('SUM(p.amount_minor)'), 'net_minor')
            ->from('lf_postings', 'p')
            ->innerJoin('p', 'lf_accounts', 'a', 'a.id = p.account_id')
            ->innerJoin('p', 'lf_journals', 'j', 'j.id = p.journal_id')
            ->where($q->expr()->eq('p.space_id',
                $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('a.space_id',
                $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('j.space_id',
                $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('a.is_bank',
                $q->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->gte('j.effective_on', $q->createNamedParameter($from)))
            ->andWhere($q->expr()->lte('j.effective_on', $q->createNamedParameter($through)))
            ->groupBy('month')
            ->orderBy('month', 'ASC');
        if ($bankAccountId > 0) {
            $q->andWhere($q->expr()->eq('p.account_id', $q->createNamedParameter($bankAccountId, IQueryBuilder::PARAM_INT)));
        }
        $total = 0;
        $months = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $net = (int)$row['net_minor'];
            if (($net > 0 && $total > PHP_INT_MAX - $net)
                || ($net < 0 && $total < PHP_INT_MIN - $net)) {
                throw new DomainException('money_overflow');
            }
            $total += $net;
            $months[] = ['month' => (string)$row['month'], 'netMinor' => $net];
        }
        if (($total > 0 && $opening > PHP_INT_MAX - $total)
            || ($total < 0 && $opening < PHP_INT_MIN - $total)) {
            throw new DomainException('money_overflow');
        }
        $currency = $this->currency($spaceId, $moduleId);
        $meta = CurrencyMetadata::readMetadata($currency);
        return [
            'from' => $from, 'through' => $through,
            'currency' => $currency,
            'currencyPrecision' => $meta['currencyPrecision'],
            'currencyMetadataVersion' => $meta['currencyMetadataVersion'],
            'bankAccountId' => $bankAccountId,
            'openingMinor' => $opening,
            'months' => $months,
            'netMinor' => $total,
            'closingMinor' => $opening + $total,
            'basis' => 'realized_bank_postings',
            'isForecast' => false,
        ];
    }

    /** Paginated chart of account balances as of a date. Empty accounts are included. */
    public function trialBalance(int $spaceId, string $moduleId, string $through,
        int $afterId = 0, ?string $accountClass = null): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'reports.read');
        self::date($through);
        if ($accountClass !== null && !in_array($accountClass,
            ['asset', 'liability', 'equity', 'revenue', 'expense'], true)) {
            throw new DomainException('invalid_account_class');
        }
        if ($afterId < 0) {
            throw new DomainException('invalid_cursor');
        }
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'code', 'name', 'class', 'currency')
            ->from('lf_accounts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->gt('id', $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC')
            ->setMaxResults(51);
        if ($accountClass !== null) {
            $q->andWhere($q->expr()->eq('class', $q->createNamedParameter($accountClass)));
        }
        $rows = $q->executeQuery()->fetchAllAssociative();
        $more = count($rows) > 50;
        $rows = array_slice($rows, 0, 50);
        if ($rows === []) {
            return ['through' => $through, 'accounts' => [], 'nextAfterId' => null];
        }
        $ids = array_map(static fn(array $v): int => (int)$v['id'], $rows);
        $qb = $this->db->getQueryBuilder();
        $qb->select('p.account_id')
            ->selectAlias($qb->createFunction('SUM(p.amount_minor)'), 'balance_minor')
            ->from('lf_postings', 'p')
            ->innerJoin('p', 'lf_journals', 'j', 'j.id = p.journal_id')
            ->where($qb->expr()->eq('p.space_id', $qb->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->eq('j.space_id', $qb->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($qb->expr()->lte('j.effective_on', $qb->createNamedParameter($through)))
            ->andWhere($qb->expr()->in('p.account_id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
            ->groupBy('p.account_id');
        $balances = [];
        foreach ($qb->executeQuery()->fetchAllAssociative() as $v) {
            $balances[(int)$v['account_id']] = (int)$v['balance_minor'];
        }
        // balanceMinor sums the posted FUNCTIONAL amounts, so it is always in
        // the book currency, whatever the account's own unit is. The account's
        // currency/precision describe the account; the balance* fields describe
        // the amount. Neither is converted or assumed to be cents; null means
        // unknown scale and is distinct from a zero balance.
        $bookCurrency = $this->currency($spaceId, $moduleId);
        $bookMeta = CurrencyMetadata::readMetadata($bookCurrency);
        foreach ($rows as &$account) {
            $account['id'] = (int)$account['id'];
            $account['balanceMinor'] = $balances[$account['id']] ?? 0;
            $meta = CurrencyMetadata::readMetadata((string)$account['currency']);
            $account['currencyPrecision'] = $meta['currencyPrecision'];
            $account['currencyMetadataVersion'] = $meta['currencyMetadataVersion'];
            $account['balanceCurrency'] = $bookCurrency;
            $account['balanceCurrencyPrecision'] = $bookMeta['currencyPrecision'];
        }
        unset($account);
        return ['through' => $through, 'accounts' => $rows,
            'nextAfterId' => $more ? (int)end($rows)['id'] : null];
    }

    public const IMPORT_PREVIEW_MAX_PAGE_SIZE = 100;
    public const IMPORT_PREVIEW_MAX_PAGES = 20;
    public const IMPORT_PREVIEW_TIMEOUT_SECONDS = 10;
    public const IMPORT_PREVIEW_MAX_BUNDLE_BYTES = 8388608;

    /**
     * Read-only list of registered migration source providers with the status
     * and reason of each. Authorized by imports.read; it never grants writes.
     */
    public function importSources(int $spaceId, string $moduleId): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'imports.read');
        return [
            'contractVersion' => 1,
            'supportedContractVersions' => ImportSourceRegistry::SUPPORTED_CONTRACT_VERSIONS,
            'providers' => array_map(static fn(array $p): array => $p['entry'],
                $this->importSources->providers($this->visibleModules($spaceId))),
        ];
    }

    /**
     * Bounded, read-only discovery preview of an operator-supplied exported
     * bundle through an AVAILABLE provider. No network, credential or posting;
     * destination permissions stay the core imports.read gate.
     */
    public function previewImportSource(int $spaceId, string $moduleId, string $sourceId,
        string $format, string $bundleJson, int $pageSize, int $maxPages): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'imports.read');
        if (!SourceSystem::valid($sourceId)) {
            throw new DomainException('invalid_import_source');
        }
        if ($pageSize < 1 || $pageSize > self::IMPORT_PREVIEW_MAX_PAGE_SIZE
            || $maxPages < 1 || $maxPages > self::IMPORT_PREVIEW_MAX_PAGES) {
            throw new DomainException('invalid_import_limits');
        }
        if ($bundleJson === '' || strlen($bundleJson) > self::IMPORT_PREVIEW_MAX_BUNDLE_BYTES) {
            throw new DomainException('invalid_import_bundle');
        }
        $found = null;
        foreach ($this->importSources->providers($this->visibleModules($spaceId)) as $provider) {
            if ($provider['entry']['id'] !== $sourceId) {
                continue;
            }
            if ($provider['entry']['selectable'] === true && $provider['source'] !== null) {
                $found = $provider;
                break;
            }
            $found ??= $provider;
        }
        if ($found === null) {
            throw new DomainException('import_source_not_found');
        }
        if ($found['source'] === null || $found['entry']['selectable'] !== true) {
            throw new DomainException('import_source_unavailable');
        }
        if (!in_array($format, array_column($found['entry']['formats'], 'id'), true)) {
            throw new DomainException('unsupported_import_format');
        }
        try {
            $source = $found['source']->createSource($format, $bundleJson);
        } catch (\Throwable) {
            throw new DomainException('invalid_import_bundle');
        }
        $maxRecords = min(20000, $pageSize * $maxPages);
        try {
            $inventory = (new DiscoveryInventory($pageSize, $maxPages, $maxRecords))
                ->collect(self::deadline($source, microtime(true) + self::IMPORT_PREVIEW_TIMEOUT_SECONDS));
        } catch (\Throwable) {
            throw new DomainException('invalid_import_bundle');
        }
        if ($inventory['sourceSystem'] !== $sourceId) {
            throw new DomainException('invalid_import_source');
        }
        $workspaces = [];
        foreach ($inventory['inventory'] as $workspace) {
            $resources = [];
            foreach ($workspace['resources'] as $name => $r) {
                $resources[(string)$name] = [
                    'status' => (string)$r['status'],
                    'count' => $r['count'],
                    'observed' => (int)$r['observed'],
                    'reportedTotal' => $r['reportedTotal'],
                    'unresolvedReferences' => (int)($r['unresolvedReferences'] ?? 0),
                    'unverifiedReferences' => (int)($r['unverifiedReferences'] ?? 0),
                ];
            }
            $workspaces[] = ['workspaceId' => (string)$workspace['workspaceId'], 'resources' => $resources];
        }
        return [
            'format' => $inventory['format'],
            'providerId' => $sourceId,
            'sourceSystem' => $inventory['sourceSystem'],
            'sourceVersion' => $inventory['sourceVersion'],
            'cutoff' => $inventory['cutoff'],
            'scope' => $inventory['scope'],
            'sourceAttested' => $inventory['sourceAttested'],
            'complete' => $inventory['complete'],
            'readOnly' => true,
            'limits' => ['pageSize' => $pageSize, 'maxPages' => $maxPages,
                'maxRecords' => $maxRecords, 'timeoutSeconds' => self::IMPORT_PREVIEW_TIMEOUT_SECONDS],
            'workspacesStatus' => (string)$inventory['workspaces']['status'],
            'workspacesObserved' => (int)$inventory['workspaces']['observed'],
            'capabilities' => $inventory['capabilities'],
            'inventory' => $workspaces,
        ];
    }

    /**
     * Read-only lookup of durable source-to-destination mappings (lfm_records)
     * for one record kind, bounded to the caller's space. Authorized by
     * imports.read; it never writes.
     *
     * @param list<string> $sourceIds
     * @return array<string,array{targetId:int,payloadHash:string}>
     */
    public function historicalMappings(int $spaceId, string $moduleId, string $system,
        string $companyId, string $kind, array $sourceIds): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'imports.read');
        if ($kind === 'transaction' || $kind === 'transfer') {
            // Banking destination ids and fingerprints need the same banking access as coverage.
            try {
                $this->requireModuleCapability($spaceId, 'librefinance_banking', 'bank.manage');
            } catch (DomainException) {
                return [];
            }
        }
        $found = [];
        foreach (array_chunk(array_values(array_unique($sourceIds)), 500) as $part) {
            $q = $this->db->getQueryBuilder();
            $q->select('source_record_id', 'target_id', 'payload_hash')
                ->from('lfm_records')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('source_system', $q->createNamedParameter($system)))
                ->andWhere($q->expr()->eq('source_company_id', $q->createNamedParameter($companyId)))
                ->andWhere($q->expr()->eq('record_kind', $q->createNamedParameter($kind)))
                ->andWhere($q->expr()->in('source_record_id',
                    $q->createNamedParameter($part, IQueryBuilder::PARAM_STR_ARRAY)));
            foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                $found[(string)$row['source_record_id']] = ['targetId' => (int)$row['target_id'],
                    'payloadHash' => (string)$row['payload_hash']];
            }
        }
        return $found;
    }

    /**
     * Read-only status of staged banking rows. Null means the banking
     * collection is not accessible to the caller (unknown, never empty).
     *
     * @param 'transaction'|'transfer' $kind
     * @param list<int> $targetIds
     * @return array<int,string>|null
     */
    public function historicalStagedStatuses(int $spaceId, string $kind, array $targetIds): ?array {
        try {
            $this->requireModuleCapability($spaceId, 'librefinance_banking', 'bank.manage');
        } catch (DomainException) {
            return null;
        }
        $table = $kind === 'transfer' ? 'lfb_transfers' : 'lfb_transactions';
        $found = [];
        try {
            foreach (array_chunk(array_values(array_unique($targetIds)), 500) as $part) {
                $q = $this->db->getQueryBuilder();
                $q->select('id', 'status')->from($table)
                    ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                    ->andWhere($q->expr()->in('id',
                        $q->createNamedParameter($part, IQueryBuilder::PARAM_INT_ARRAY)));
                foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                    $found[(int)$row['id']] = (string)$row['status'];
                }
            }
        } catch (\Throwable) {
            return null;
        }
        return $found;
    }

    public const CASH_EVENTS_MAX_LIMIT = 200;
    /** At most this many skipped event keys are listed per cashEvents page; the count is never capped. */
    public const CASH_EVENTS_SKIPPED_KEYS_MAX = 50;
    public const DOCUMENTS_MAX_IDS = 500;
    private const DOCUMENTS_PAGE = 50;
    /** Document statuses a module may read; the audited 'removed' draft tombstone is never returned. */
    private const DOCUMENT_STATUSES = ['draft', 'issued', 'partially_paid', 'paid', 'cancelled', 'attention', 'archived'];
    /** Merge order of the cash-event sources; the cursor walks them in this order, each by ascending id. */
    private const CASH_SOURCES = ['allocation', 'historical_payment', 'journal'];
    /** Key prefix of the journal posted by LedgerService::confirmOpeningBalances (native opening balances). */
    private const NATIVE_OPENING_KEY_PREFIX = 'opening:';

    /**
     * Read-only realized receipts and payments of ONE space whose booking date is in [from, through],
     * each economic event reported exactly once, in integer minor units of the book currency.
     *
     * Sources, in cursor order: native document allocations (source 'allocation', dated by the allocated
     * journal), imported source payments of documents (lfi_hist_payments, 'historical_payment', dated by
     * the source booking date, reported even when no journal was posted for them) and every other posted
     * journal with a non-zero net on bank/cash accounts ('journal'). A journal that is an allocation, or the
     * cash-basis 'hctx:' journal of an imported document payment, is never reported again as 'journal'.
     * When the cash-basis journal of an imported payment is also allocated to a native document, the money
     * is reported once, as the allocation, and the imported payment is not reported.
     * Historical transfer ('hctr:') and opening ('hcop:') journals, native opening-balance journals
     * ('opening:', posted by LedgerService::confirmOpeningBalances), reversals of any of those and
     * bank-to-bank journals (zero bank net) are excluded, also when a document allocation claims them.
     * A reversed journal is flagged (reversed) and its reversal is a separate journal event
     * (reversalOfJournalId); the module decides how to net them.
     *
     * attributedContactId is the customer the event's money belongs to: the document's attributed
     * customer when the event has a document and it names one, else the movement's (journal), else null.
     *
     * Every event is in the book currency. An imported source payment recorded in another currency (legitimate:
     * e.g. a USD bank account in a BRL book) is never converted nor mixed in: it is skipped, and the page
     * reports skippedForeignCurrency (how many such rows this page walked past; summed over the whole walk,
     * each row is counted exactly once) and skippedForeignCurrencyKeys (their 'hist:<id>' event keys in walk
     * order, at most CASH_EVENTS_SKIPPED_KEYS_MAX per page), so a module can warn or refuse to compute.
     * Skipped rows advance the cursor like any other row.
     *
     * Authorized by ledger.read and invoice.read for the calling module. The cursor is opaque and bound to
     * the requested window; nextCursor null means the walk is complete.
     *
     * Paging is NOT a snapshot: each page reads the current state. A posting, allocation, reversal or
     * import committed while a window is being walked may be missed or change an event already returned
     * (e.g. its reversed flag); a module that needs a consistent total re-walks the window from the start
     * when a write may have happened mid-walk.
     *
     * Known overlap: an imported document payment whose cash-basis journal was never posted is reported as
     * 'historical_payment' with journalId null; if the same cash was also imported as a separate bank
     * movement (its own posted journal, not linked to the document), that journal is a 'journal' event too
     * and the same money is counted twice. The core cannot tell them apart; the module must reconcile them.
     *
     * @return array{from:string,through:string,currency:string,currencyPrecision:?int,
     *     currencyMetadataVersion:int,events:list<array{eventKey:string,source:string,bookedOn:string,
     *     direction:string,amountMinor:int,currency:string,documentId:?int,journalId:?int,
     *     bankAccountId:?int,categoryId:?int,attributedContactId:?int,reversed:bool,reversalOfJournalId:?int}>,
     *     skippedForeignCurrency:int,skippedForeignCurrencyKeys:list<string>,nextCursor:?string}
     */
    public function cashEvents(int $spaceId, string $moduleId, string $from, string $through,
        ?string $cursor = null, int $limit = self::CASH_EVENTS_MAX_LIMIT): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'ledger.read');
        $this->requireModuleCapability($spaceId, $moduleId, 'invoice.read');
        self::date($from);
        self::date($through);
        if ($through < $from) {
            throw new DomainException('invalid_period');
        }
        if ($limit < 1 || $limit > self::CASH_EVENTS_MAX_LIMIT) {
            throw new DomainException('invalid_limit');
        }
        [$source, $afterId] = $cursor === null ? [0, 0] : self::decodeCashCursor($cursor, $from, $through);
        $currency = $this->currency($spaceId, $moduleId);
        $meta = CurrencyMetadata::readMetadata($currency);
        // Collect one event more than the page so nextCursor is null exactly when the walk is complete.
        $events = [];
        /** @var list<int> $skipped ids of the imported payments in another currency walked past, in walk order */
        $skipped = [];
        for (; $source < count(self::CASH_SOURCES) && count($events) <= $limit; $source++, $afterId = 0) {
            $want = $limit + 1 - count($events);
            $found = match ($source) {
                0 => $this->allocationEvents($spaceId, $from, $through, $afterId, $want, $currency),
                1 => $this->historicalPaymentEvents($spaceId, $from, $through, $afterId, $want, $currency, $skipped),
                default => $this->journalEvents($spaceId, $from, $through, $afterId, $want, $currency),
            };
            foreach ($found as $event) {
                $events[] = [$source, $event];
            }
        }
        $next = null;
        if (count($events) > $limit) {
            $events = array_slice($events, 0, $limit);
            [$lastSource, $last] = end($events);
            $next = self::encodeCashCursor($lastSource, (int)$last['_position'], $from, $through);
            // The next page resumes after the last returned event: a skipped row beyond it is walked
            // past again there, so it is counted on that page only. Skipped rows all belong to the
            // historical_payment source; those before the cursor are the ones this page consumed.
            $skipped = match (true) {
                $lastSource < 1 => [],
                $lastSource === 1 => array_values(array_filter($skipped,
                    static fn(int $id): bool => $id < (int)$last['_position'])),
                default => $skipped,
            };
        }
        $out = [];
        foreach ($events as [, $event]) {
            unset($event['_position']);
            $out[] = $event;
        }
        $this->flagReversals($spaceId, $out);
        return ['from' => $from, 'through' => $through, 'currency' => $currency,
            'currencyPrecision' => $meta['currencyPrecision'],
            'currencyMetadataVersion' => $meta['currencyMetadataVersion'],
            'events' => $out, 'skippedForeignCurrency' => count($skipped),
            'skippedForeignCurrencyKeys' => array_map(static fn(int $id): string => 'hist:' . $id,
                array_slice($skipped, 0, self::CASH_EVENTS_SKIPPED_KEYS_MAX)),
            'nextCursor' => $next];
    }

    /**
     * Native document allocations of the window. An allocation whose journal is not a realized receipt or
     * payment (a historical transfer or opening, a native opening balance, a reversal of one of those, or a
     * bank-to-bank journal) is not an event: the same exclusions as journal events apply, and the scan goes
     * on in bounded batches so excluded rows never end the source early.
     *
     * @return list<array<string,mixed>>
     */
    private function allocationEvents(int $spaceId, string $from, string $through, int $afterId, int $max,
        string $currency): array {
        $out = [];
        $batch = max($max, 50);
        while (count($out) < $max) {
            $q = $this->db->getQueryBuilder();
            $q->select('al.id', 'al.invoice_id', 'al.bank_account_id', 'al.journal_id', 'al.amount_minor',
                'j.effective_on', 'j.category_id', 'j.reversed_journal_id', 'i.kind')
                ->selectAlias('i.attributed_contact_id', 'document_attributed_id')
                ->selectAlias('j.attributed_contact_id', 'journal_attributed_id')
                ->from('lfi_allocations', 'al')
                ->innerJoin('al', 'lf_journals', 'j', 'j.id = al.journal_id AND j.space_id = al.space_id')
                ->innerJoin('al', 'lfi_invoices', 'i', 'i.id = al.invoice_id AND i.space_id = al.space_id')
                ->where($q->expr()->eq('al.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('j.status', $q->createNamedParameter('posted')))
                ->andWhere($q->expr()->gte('j.effective_on', $q->createNamedParameter($from)))
                ->andWhere($q->expr()->lte('j.effective_on', $q->createNamedParameter($through)))
                ->andWhere($q->expr()->gt('al.id', $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
                ->orderBy('al.id', 'ASC')
                ->setMaxResults($batch);
            $this->excludeNonCashJournals($q, 'j');
            $rows = $q->executeQuery()->fetchAllAssociative();
            if ($rows === []) {
                break;
            }
            $afterId = (int)end($rows)['id'];
            $bank = $this->bankNets($spaceId, array_values(array_unique(array_map(
                static fn(array $r): int => (int)$r['journal_id'], $rows))));
            foreach ($rows as $row) {
                // A bank-to-bank journal moves no money in or out, even when a document claims it.
                if (($bank[(int)$row['journal_id']]['net'] ?? 0) === 0) {
                    continue;
                }
                $id = (int)$row['id'];
                $out[] = ['_position' => $id, 'eventKey' => 'alloc:' . $id, 'source' => 'allocation',
                    'bookedOn' => (string)$row['effective_on'],
                    // Same sign rule as the allocation itself: a sale receives, a purchase pays.
                    'direction' => $row['kind'] === 'invoice' ? 'in' : 'out',
                    'amountMinor' => (int)$row['amount_minor'], 'currency' => $currency,
                    'documentId' => (int)$row['invoice_id'], 'journalId' => (int)$row['journal_id'],
                    'bankAccountId' => (int)$row['bank_account_id'],
                    'categoryId' => $row['category_id'] === null ? null : (int)$row['category_id'],
                    // The document's attributed customer, else the movement's.
                    'attributedContactId' => self::nullableId($row['document_attributed_id'] ?? null)
                        ?? self::nullableId($row['journal_attributed_id'] ?? null),
                    'reversed' => false,
                    'reversalOfJournalId' => $row['reversed_journal_id'] === null ? null : (int)$row['reversed_journal_id']];
                if (count($out) >= $max) {
                    break;
                }
            }
            if (count($rows) < $batch) {
                break;
            }
        }
        return $out;
    }

    /**
     * Excludes, on the journal aliased $alias, the core journals that are never a realized receipt or
     * payment: historical transfers ('hctr:') and openings ('hcop:'), native opening balances ('opening:')
     * and a reversal of any of those (its original, through reversed_journal_id, carries the key). A
     * reversal cannot itself be reversed, so one level is the whole chain.
     */
    private function excludeNonCashJournals(IQueryBuilder $q, string $alias): void {
        $original = $alias . '_orig';
        $q->leftJoin($alias, 'lf_journals', $original, $original . '.id = ' . $alias . '.reversed_journal_id AND '
            . $original . '.space_id = ' . $alias . '.space_id');
        $keep = [];
        foreach ([$alias, $original] as $journal) {
            $conditions = [];
            foreach ([HistoricalCashPostingService::TRANSFER, HistoricalCashPostingService::OPENING,
                self::NATIVE_OPENING_KEY_PREFIX] as $prefix) {
                $conditions[] = $q->expr()->notLike($journal . '.external_key',
                    $q->createNamedParameter($this->db->escapeLikeParameter($prefix) . '%'));
            }
            $keep[$journal] = $q->expr()->andX(...$conditions);
        }
        $q->andWhere($keep[$alias])
            ->andWhere($q->expr()->orX($q->expr()->isNull($original . '.id'), $keep[$original]));
    }

    /**
     * Imported document payments of the window, in the book currency only. A row in another currency is
     * not an event: its id is appended to $skipped and the scan goes on in bounded batches until $max
     * events are found or the window is exhausted, so a run of skipped rows never stalls the cursor.
     *
     * @param list<int> $skipped
     * @return list<array<string,mixed>>
     */
    private function historicalPaymentEvents(int $spaceId, string $from, string $through, int $afterId,
        int $max, string $currency, array &$skipped): array {
        $out = [];
        $batch = max($max, 50);
        while (count($out) < $max) {
            $q = $this->db->getQueryBuilder();
            $q->select('h.id', 'h.invoice_id', 'h.source_tx_id', 'h.booking_date', 'h.direction', 'h.amount_minor',
                'h.currency', 'h.account_id', 'h.source_system', 'h.source_company_id')
                ->selectAlias('i.attributed_contact_id', 'document_attributed_id')
                ->from('lfi_hist_payments', 'h')
                // The document must be of the same space: a stray row never attaches to another space's document.
                ->innerJoin('h', 'lfi_invoices', 'i', 'i.id = h.invoice_id AND i.space_id = h.space_id')
                ->where($q->expr()->eq('h.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->gte('h.booking_date', $q->createNamedParameter($from)))
                ->andWhere($q->expr()->lte('h.booking_date', $q->createNamedParameter($through)))
                ->andWhere($q->expr()->gt('h.id', $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
                ->orderBy('h.id', 'ASC')
                ->setMaxResults($batch);
            $rows = $q->executeQuery()->fetchAllAssociative();
            if ($rows === []) {
                break;
            }
            $afterId = (int)end($rows)['id'];
            $keys = [];
            foreach ($rows as $row) {
                if (self::isBookCurrency((string)$row['currency'], $currency)) {
                    $keys[(int)$row['id']] = HistoricalCashPostingService::key(HistoricalCashPostingService::TRANSACTION,
                        (string)$row['source_system'], (string)$row['source_company_id'], (string)$row['source_tx_id']);
                }
            }
            $journals = $keys === [] ? [] : $this->journalsByKey($spaceId, array_values($keys));
            $allocated = $this->allocatedJournals($spaceId, array_values(array_map(
                static fn(array $j): int => (int)$j['id'], $journals)));
            foreach ($rows as $row) {
                $id = (int)$row['id'];
                if (!isset($keys[$id])) {
                    $skipped[] = $id;
                    continue;
                }
                $journal = $journals[$keys[$id]] ?? null;
                // The cash-basis journal of this payment was also allocated to a native document: the
                // allocation already reports that money, so the imported payment is not reported again.
                if ($journal !== null && isset($allocated[(int)$journal['id']])) {
                    continue;
                }
                $out[] = ['_position' => $id, 'eventKey' => 'hist:' . $id, 'source' => 'historical_payment',
                    'bookedOn' => (string)$row['booking_date'],
                    'direction' => $row['direction'] === 'in' ? 'in' : 'out',
                    'amountMinor' => (int)$row['amount_minor'], 'currency' => $currency,
                    'documentId' => (int)$row['invoice_id'],
                    'journalId' => $journal === null ? null : (int)$journal['id'],
                    'bankAccountId' => (int)$row['account_id'],
                    'categoryId' => $journal === null || $journal['category_id'] === null ? null : (int)$journal['category_id'],
                    'attributedContactId' => self::nullableId($row['document_attributed_id'] ?? null)
                        ?? self::nullableId($journal['attributed_contact_id'] ?? null),
                    'reversed' => false,
                    'reversalOfJournalId' => null];
                if (count($out) >= $max) {
                    break;
                }
            }
            if (count($rows) < $batch) {
                break;
            }
        }
        return $out;
    }

    /**
     * Every cash event is in the book currency. An imported source payment recorded in another currency
     * (exact, case-sensitive comparison) is skipped instead of being reported, so a module never sums mixed
     * currencies.
     */
    private static function isBookCurrency(string $rowCurrency, string $bookCurrency): bool {
        return $rowCurrency === $bookCurrency;
    }

    /**
     * Posted journals of this space by external key.
     *
     * @param list<string> $keys
     * @return array<string,array{id:int|string,category_id:int|string|null,attributed_contact_id:int|string|null}>
     */
    private function journalsByKey(int $spaceId, array $keys): array {
        $found = [];
        foreach (array_chunk(array_values(array_unique($keys)), 500) as $part) {
            $q = $this->db->getQueryBuilder();
            $q->select('id', 'external_key', 'category_id', 'attributed_contact_id')->from('lf_journals')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('status', $q->createNamedParameter('posted')))
                ->andWhere($q->expr()->in('external_key', $q->createNamedParameter($part, IQueryBuilder::PARAM_STR_ARRAY)));
            foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                $found[(string)$row['external_key']] = $row;
            }
        }
        return $found;
    }

    /**
     * The journals among these that a native document allocation of this space claims.
     *
     * @param list<int> $journalIds
     * @return array<int,true>
     */
    private function allocatedJournals(int $spaceId, array $journalIds): array {
        $found = [];
        foreach (array_chunk(array_values(array_unique($journalIds)), 500) as $part) {
            $q = $this->db->getQueryBuilder();
            $q->select('journal_id')->from('lfi_allocations')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('journal_id', $q->createNamedParameter($part, IQueryBuilder::PARAM_INT_ARRAY)));
            foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                $found[(int)$row['journal_id']] = true;
            }
        }
        return $found;
    }

    /** @return list<array<string,mixed>> */
    private function journalEvents(int $spaceId, string $from, string $through, int $afterId, int $max,
        string $currency): array {
        $out = [];
        // Some scanned journals are not events (document payment journals, bank-to-bank moves): scan in
        // bounded batches until the page is full or the window is exhausted.
        $batch = max($max, 50);
        while (count($out) < $max) {
            $q = $this->db->getQueryBuilder();
            $q->select('j.id', 'j.effective_on', 'j.external_key', 'j.category_id', 'j.reversed_journal_id',
                'j.attributed_contact_id')
                ->from('lf_journals', 'j')
                ->where($q->expr()->eq('j.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('j.status', $q->createNamedParameter('posted')))
                ->andWhere($q->expr()->gte('j.effective_on', $q->createNamedParameter($from)))
                ->andWhere($q->expr()->lte('j.effective_on', $q->createNamedParameter($through)))
                ->andWhere($q->expr()->gt('j.id', $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
                ->andWhere('NOT EXISTS (SELECT 1 FROM *PREFIX*lfi_allocations al WHERE al.space_id = j.space_id'
                    . ' AND al.journal_id = j.id)')
                ->orderBy('j.id', 'ASC')
                ->setMaxResults($batch);
            // Historical transfers/openings, native openings and their reversals are not cash events.
            $this->excludeNonCashJournals($q, 'j');
            $rows = $q->executeQuery()->fetchAllAssociative();
            if ($rows === []) {
                break;
            }
            $afterId = (int)end($rows)['id'];
            $bank = $this->bankNets($spaceId, array_map(static fn(array $r): int => (int)$r['id'], $rows));
            $documentPayments = $this->documentPaymentKeys($spaceId, $rows);
            foreach ($rows as $row) {
                $id = (int)$row['id'];
                $net = $bank[$id]['net'] ?? 0;
                if ($net === 0 || isset($documentPayments[(string)$row['external_key']])) {
                    continue;
                }
                $accounts = $bank[$id]['accounts'];
                $out[] = ['_position' => $id, 'eventKey' => 'journal:' . $id, 'source' => 'journal',
                    'bookedOn' => (string)$row['effective_on'],
                    'direction' => $net > 0 ? 'in' : 'out',
                    // Bounded by the ledger's posting limit, so the magnitude always fits.
                    'amountMinor' => abs($net), 'currency' => $currency,
                    'documentId' => null, 'journalId' => $id,
                    'bankAccountId' => count($accounts) === 1 ? $accounts[0] : null,
                    'categoryId' => $row['category_id'] === null ? null : (int)$row['category_id'],
                    'attributedContactId' => self::nullableId($row['attributed_contact_id'] ?? null),
                    'reversed' => false,
                    'reversalOfJournalId' => $row['reversed_journal_id'] === null ? null : (int)$row['reversed_journal_id']];
                if (count($out) >= $max) {
                    break;
                }
            }
            if (count($rows) < $batch) {
                break;
            }
        }
        return $out;
    }

    /**
     * Net of the bank/cash postings of each journal and the bank accounts it moves.
     *
     * @param list<int> $journalIds
     * @return array<int,array{net:int,accounts:list<int>}>
     */
    private function bankNets(int $spaceId, array $journalIds): array {
        $q = $this->db->getQueryBuilder();
        $q->select('p.journal_id', 'p.account_id')
            ->selectAlias($q->createFunction('SUM(p.amount_minor)'), 'net_minor')
            ->from('lf_postings', 'p')
            ->innerJoin('p', 'lf_accounts', 'a', 'a.id = p.account_id')
            ->where($q->expr()->eq('p.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('a.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('a.is_bank', $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
            ->andWhere($q->expr()->in('p.journal_id', $q->createNamedParameter($journalIds, IQueryBuilder::PARAM_INT_ARRAY)))
            ->groupBy('p.journal_id', 'p.account_id');
        $out = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $id = (int)$row['journal_id'];
            $net = (int)$row['net_minor'];
            $out[$id] ??= ['net' => 0, 'accounts' => []];
            $out[$id]['net'] += $net;
            if ($net !== 0) {
                $out[$id]['accounts'][] = (int)$row['account_id'];
            }
        }
        return $out;
    }

    /**
     * The 'hctx:' keys among these journals that are the cash-basis journal of an imported document
     * payment of this space. Such a journal is posted on the payment's own booking date with a key derived
     * from the payment's verified source namespace, so it is matched by recomputing that key.
     *
     * @param list<array<string,mixed>> $journals
     * @return array<string,true>
     */
    private function documentPaymentKeys(int $spaceId, array $journals): array {
        $dates = [];
        foreach ($journals as $journal) {
            if (str_starts_with((string)$journal['external_key'], HistoricalCashPostingService::TRANSACTION)) {
                $dates[(string)$journal['effective_on']] = true;
            }
        }
        $keys = [];
        foreach (array_chunk(array_keys($dates), 500) as $part) {
            $q = $this->db->getQueryBuilder();
            $q->select('source_tx_id', 'source_system', 'source_company_id')->from('lfi_hist_payments')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('booking_date', $q->createNamedParameter($part, IQueryBuilder::PARAM_STR_ARRAY)));
            foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                $keys[HistoricalCashPostingService::key(HistoricalCashPostingService::TRANSACTION,
                    (string)$row['source_system'], (string)$row['source_company_id'],
                    (string)$row['source_tx_id'])] = true;
            }
        }
        return $keys;
    }

    /** @param list<array<string,mixed>> $events */
    private function flagReversals(int $spaceId, array &$events): void {
        $ids = array_values(array_unique(array_filter(array_map(
            static fn(array $e): ?int => $e['journalId'], $events), static fn(?int $id): bool => $id !== null)));
        if ($ids === []) {
            return;
        }
        $reversed = [];
        foreach (array_chunk($ids, 500) as $part) {
            $q = $this->db->getQueryBuilder();
            $q->select('reversed_journal_id')->from('lf_journals')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('status', $q->createNamedParameter('posted')))
                ->andWhere($q->expr()->in('reversed_journal_id', $q->createNamedParameter($part, IQueryBuilder::PARAM_INT_ARRAY)));
            foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                $reversed[(int)$row['reversed_journal_id']] = true;
            }
        }
        foreach ($events as &$event) {
            $event['reversed'] = $event['journalId'] !== null && isset($reversed[$event['journalId']]);
        }
        unset($event);
    }

    /**
     * Per-component tax evidence of ONE stored line without a single tax rule (the v1 multi-component
     * contract, or historical recorded withholdings), read from its immutable snapshot through
     * TaxCalculator::reconcileLine: nothing is recalculated. A single-rule line keeps taxRuleId and has
     * no components; a line whose snapshot does not reconcile with its stored amounts also has none, so
     * a reader that needs them fails closed on its non-zero taxMinor/withheldMinor. Recorded historical
     * components carry taxRuleId null, their source label as code, the source tax id as sourceTaxId and
     * recorded = true (they are evidence, never a core rule).
     *
     * @param array<string,mixed> $line
     * @return array{discountMinor:int,taxComponents:list<array{taxRuleId:?int,code:?string,sourceTaxId:?string,kind:string,
     *     rateBps:int,inclusive:bool,taxMinor:int,withheldMinor:int,baseMinor:int,recorded:bool}>}
     */
    private static function lineTaxComponents(array $line): array {
        if ($line['tax_rule_id'] !== null || $line['tax_snapshot'] === null) {
            return ['discountMinor' => 0, 'taxComponents' => []];
        }
        $snapshot = json_decode((string)$line['tax_snapshot'], true);
        $reconciled = TaxCalculator::reconcileLine($line);
        if (!is_array($snapshot) || $reconciled === null) {
            return ['discountMinor' => 0, 'taxComponents' => []];
        }
        $recorded = ($snapshot['contractVersion'] ?? null) === TaxCalculator::HISTORICAL_WITHHOLDING_VERSION;
        $sources = $recorded ? array_values(array_map(static fn(array $w): string => (string)$w['tax_id'],
            $snapshot['recordedWithholdings'])) : [];
        $components = [];
        foreach ($reconciled['components'] as $i => $c) {
            $withholding = $c['kind'] === 'withholding';
            $components[] = ['taxRuleId' => $recorded ? null : $c['ruleId'], 'code' => $c['code'],
                'sourceTaxId' => $sources[$i] ?? null,
                'kind' => $c['kind'], 'rateBps' => $c['rateBps'], 'inclusive' => $c['inclusive'],
                'taxMinor' => $withholding ? 0 : $c['amountMinor'],
                'withheldMinor' => $withholding ? $c['amountMinor'] : 0,
                'baseMinor' => $c['taxableBaseMinor'], 'recorded' => $recorded];
        }
        return ['discountMinor' => $reconciled['discountMinor'], 'taxComponents' => $components];
    }

    private static function nullableId(mixed $value): ?int {
        return $value === null ? null : (int)$value;
    }

    private static function encodeCashCursor(int $source, int $afterId, string $from, string $through): string {
        $json = json_encode(['v' => 1, 's' => $source, 'id' => $afterId,
            'w' => substr(hash('sha256', $from . '|' . $through), 0, 16)], JSON_THROW_ON_ERROR);
        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    /** @return array{0:int,1:int} source index and the last id returned of that source */
    private static function decodeCashCursor(string $cursor, string $from, string $through): array {
        if ($cursor === '' || strlen($cursor) > 200 || preg_match('/^[A-Za-z0-9_-]+$/D', $cursor) !== 1) {
            throw new DomainException('invalid_cursor');
        }
        $json = base64_decode(strtr($cursor, '-_', '+/'), true);
        $data = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($data) || ($data['v'] ?? null) !== 1 || !is_int($data['s'] ?? null)
            || !is_int($data['id'] ?? null) || $data['s'] < 0 || $data['s'] >= count(self::CASH_SOURCES)
            || $data['id'] < 0
            || !hash_equals(substr(hash('sha256', $from . '|' . $through), 0, 16), (string)($data['w'] ?? ''))) {
            // A cursor of another window would silently skip or repeat events.
            throw new DomainException('invalid_cursor');
        }
        return [$data['s'], $data['id']];
    }

    /**
     * Read-only sales invoices and bills of ONE space with their lines and paid state, by ids (at most
     * DOCUMENTS_MAX_IDS, unknown or foreign ids are silently absent, no paging) or by due-date window
     * (afterId keyset, DOCUMENTS_PAGE per page). Money is in integer minor units of the book currency.
     *
     * paidMinor is the native allocated amount. An imported document keeps its source paid amount as
     * evidence only (evidencePaidMinor; an imported fully paid document is 'paid' with paidMinor 0) and
     * its dated source payments sum to historicalPaymentsMinor. createdByModule ({moduleId, reference}) marks a
     * bill created through createModuleBills(), null otherwise. 'archived' means deleted in the source
     * system (archived = true): it is history, not a commercial document.
     *
     * Each line carries its id (the stored line id, which keys invoice_line/bill_line module field
     * values; a draft edit gives new ids) and lineNo. Each line carries taxRuleId (single-rule lines) or, for a multi-component (v1 taxRuleIds) or
     * historical recorded-withholding line, taxRuleId null with taxComponents ({taxRuleId, code, sourceTaxId,
     * kind, rateBps, inclusive, taxMinor, withheldMinor, baseMinor, recorded}) and the line discountMinor,
     * read from the stored snapshot (see lineTaxComponents()).
     *
     * attributedContactId names the customer whose cost (bill) or revenue (sales invoice) the document is
     * when it is not its own contact, null for none. A line's attributedContactId is its own exception;
     * null there means the line inherits the document's.
     *
     * Authorized by invoice.read, and obligations.read unless only sales invoices are requested.
     *
     * @param list<int> $ids
     * @param list<string>|null $statuses
     * @return array{currency:string,currencyPrecision:?int,currencyMetadataVersion:int,
     *     documents:list<array<string,mixed>>,nextAfterId:?int}
     */
    public function documents(int $spaceId, string $moduleId, array $ids = [], ?string $kind = null,
        ?string $dueFrom = null, ?string $dueThrough = null, ?array $statuses = null, int $afterId = 0): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'invoice.read');
        if ($kind !== null && !in_array($kind, ['invoice', 'bill'], true)) {
            throw new DomainException('invalid_invoice_kind');
        }
        if ($kind !== 'invoice') {
            $this->requireModuleCapability($spaceId, $moduleId, 'obligations.read');
        }
        if ($dueFrom !== null) {
            self::date($dueFrom);
        }
        if ($dueThrough !== null) {
            self::date($dueThrough);
        }
        if ($dueFrom !== null && $dueThrough !== null && $dueThrough < $dueFrom) {
            throw new DomainException('invalid_period');
        }
        if ($statuses !== null && ($statuses === [] || array_diff($statuses, self::DOCUMENT_STATUSES) !== []
            || !array_is_list($statuses))) {
            throw new DomainException('invalid_invoice_status');
        }
        if ($afterId < 0) {
            throw new DomainException('invalid_cursor');
        }
        foreach ($ids as $id) {
            if (!is_int($id) || $id <= 0) {
                throw new DomainException('invalid_document_id');
            }
        }
        $ids = array_values(array_unique($ids));
        if (count($ids) > self::DOCUMENTS_MAX_IDS) {
            throw new DomainException('too_many_ids');
        }
        $currency = $this->currency($spaceId, $moduleId);
        $meta = CurrencyMetadata::readMetadata($currency);
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'kind', 'number', 'status', 'contact_id', 'category_id', 'currency', 'issue_on', 'due_on',
            'subtotal_minor', 'tax_minor', 'withheld_minor', 'total_minor', 'paid_minor', 'attributed_contact_id')
            ->from('lfi_invoices')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('status', $q->createNamedParameter($statuses ?? self::DOCUMENT_STATUSES,
                IQueryBuilder::PARAM_STR_ARRAY)))
            ->orderBy('id', 'ASC');
        if ($kind !== null) {
            $q->andWhere($q->expr()->eq('kind', $q->createNamedParameter($kind)));
        }
        if ($dueFrom !== null) {
            $q->andWhere($q->expr()->gte('due_on', $q->createNamedParameter($dueFrom)));
        }
        if ($dueThrough !== null) {
            $q->andWhere($q->expr()->lte('due_on', $q->createNamedParameter($dueThrough)));
        }
        $byIds = $ids !== [];
        if ($byIds) {
            $q->andWhere($q->expr()->in('id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
        } else {
            $q->andWhere($q->expr()->gt('id', $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
                ->setMaxResults(self::DOCUMENTS_PAGE + 1);
        }
        $rows = $q->executeQuery()->fetchAllAssociative();
        $more = !$byIds && count($rows) > self::DOCUMENTS_PAGE;
        if ($more) {
            $rows = array_slice($rows, 0, self::DOCUMENTS_PAGE);
        }
        $docIds = array_map(static fn(array $r): int => (int)$r['id'], $rows);
        $lines = $origins = $history = $markers = $moduleNotes = [];
        if ($docIds !== []) {
            $l = $this->db->getQueryBuilder();
            $l->select('id', 'invoice_id', 'line_no', 'description', 'quantity', 'unit_price_minor', 'tax_rule_id',
                'tax_snapshot', 'base_minor', 'tax_minor', 'withheld_minor', 'total_minor', 'attributed_contact_id')
                ->from('lfi_invoice_lines')
                ->where($l->expr()->eq('space_id', $l->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($l->expr()->in('invoice_id', $l->createNamedParameter($docIds, IQueryBuilder::PARAM_INT_ARRAY)))
                ->orderBy('invoice_id', 'ASC')->addOrderBy('line_no', 'ASC');
            foreach ($l->executeQuery()->fetchAllAssociative() as $line) {
                $lines[(int)$line['invoice_id']][] = ['id' => (int)$line['id'], 'lineNo' => (int)$line['line_no'],
                    'description' => (string)$line['description'], 'quantity' => (int)$line['quantity'],
                    'unitPriceMinor' => (int)$line['unit_price_minor'],
                    'baseMinor' => (int)$line['base_minor'], 'taxMinor' => (int)$line['tax_minor'],
                    'withheldMinor' => (int)$line['withheld_minor'], 'totalMinor' => (int)$line['total_minor'],
                    'taxRuleId' => $line['tax_rule_id'] === null ? null : (int)$line['tax_rule_id'],
                    'attributedContactId' => self::nullableId($line['attributed_contact_id'])]
                    + self::lineTaxComponents($line);
            }
            $o = $this->db->getQueryBuilder();
            $o->select('invoice_id', 'source_status', 'source_paid_minor', 'source_notes')->from('lfi_bill_origins')
                ->where($o->expr()->eq('space_id', $o->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($o->expr()->in('invoice_id', $o->createNamedParameter($docIds, IQueryBuilder::PARAM_INT_ARRAY)));
            foreach ($o->executeQuery()->fetchAllAssociative() as $origin) {
                $origins[(int)$origin['invoice_id']] = $origin;
            }
            $h = $this->db->getQueryBuilder();
            $h->select('invoice_id', 'direction')
                ->selectAlias($h->createFunction('SUM(amount_minor)'), 'total_minor')
                ->from('lfi_hist_payments')
                ->where($h->expr()->eq('space_id', $h->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($h->expr()->in('invoice_id', $h->createNamedParameter($docIds, IQueryBuilder::PARAM_INT_ARRAY)))
                ->groupBy('invoice_id', 'direction');
            foreach ($h->executeQuery()->fetchAllAssociative() as $sum) {
                $history[(int)$sum['invoice_id']][(string)$sum['direction']] = (int)$sum['total_minor'];
            }
            $m = $this->db->getQueryBuilder();
            $m->select('invoice_id', 'module_id', 'reference', 'notes')->from('lfi_module_docs')
                ->where($m->expr()->eq('space_id', $m->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($m->expr()->in('invoice_id', $m->createNamedParameter($docIds, IQueryBuilder::PARAM_INT_ARRAY)));
            foreach ($m->executeQuery()->fetchAllAssociative() as $marker) {
                $markers[(int)$marker['invoice_id']] = ['moduleId' => (string)$marker['module_id'],
                    'reference' => $marker['reference'] === null ? null : (string)$marker['reference']];
                $moduleNotes[(int)$marker['invoice_id']] = $marker['notes'] === null ? null : (string)$marker['notes'];
            }
        }
        $documents = [];
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $origin = $origins[$id] ?? null;
            // Only payments in the document's own direction are its evidence (a sale receives, a bill pays).
            $direction = $row['kind'] === 'invoice' ? 'in' : 'out';
            $documents[] = ['id' => $id, 'kind' => (string)$row['kind'], 'number' => (string)$row['number'],
                'status' => (string)$row['status'], 'archived' => $row['status'] === 'archived',
                'historical' => $origin !== null,
                'sourceStatus' => $origin === null ? null : (string)$origin['source_status'],
                'contactId' => $row['contact_id'] === null ? null : (int)$row['contact_id'],
                'categoryId' => $row['category_id'] === null ? null : (int)$row['category_id'],
                'attributedContactId' => self::nullableId($row['attributed_contact_id']),
                'currency' => (string)$row['currency'],
                'issueOn' => (string)$row['issue_on'], 'dueOn' => (string)$row['due_on'],
                'subtotalMinor' => (int)$row['subtotal_minor'], 'taxMinor' => (int)$row['tax_minor'],
                'withheldMinor' => (int)$row['withheld_minor'], 'totalMinor' => (int)$row['total_minor'],
                'paidMinor' => (int)$row['paid_minor'],
                'evidencePaidMinor' => $origin === null ? 0 : (int)$origin['source_paid_minor'],
                'historicalPaymentsMinor' => $history[$id][$direction] ?? 0,
                'createdByModule' => $markers[$id] ?? null,
                // Free-text notes: the imported source document's, else those of the module that created it.
                'notes' => $origin !== null && $origin['source_notes'] !== null
                    ? (string)$origin['source_notes'] : ($moduleNotes[$id] ?? null),
                'lines' => $lines[$id] ?? []];
        }
        return ['currency' => $currency, 'currencyPrecision' => $meta['currencyPrecision'],
            'currencyMetadataVersion' => $meta['currencyMetadataVersion'],
            'documents' => $documents,
            'nextAfterId' => $more ? (int)end($rows)['id'] : null];
    }

    /**
     * Read-only category tree of ONE space, parents and inactive (imported or archived) categories
     * included, by afterId keyset (100 per page). Authorized by categories.read.
     *
     * @return array{categories:list<array{id:int,code:string,name:string,kind:string,parentId:?int,
     *     active:bool}>,nextAfterId:?int}
     */
    public function categoryTree(int $spaceId, string $moduleId, int $afterId = 0): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'categories.read');
        if ($afterId < 0) {
            throw new DomainException('invalid_cursor');
        }
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'code', 'name', 'kind', 'parent_id', 'active')->from('lf_categories')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->gt('id', $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC')
            ->setMaxResults(101);
        $rows = $q->executeQuery()->fetchAllAssociative();
        $more = count($rows) > 100;
        $rows = array_slice($rows, 0, 100);
        $categories = array_map(static fn(array $r): array => ['id' => (int)$r['id'], 'code' => (string)$r['code'],
            'name' => (string)$r['name'], 'kind' => (string)$r['kind'],
            'parentId' => $r['parent_id'] === null ? null : (int)$r['parent_id'], 'active' => (bool)$r['active']], $rows);
        return ['categories' => $categories, 'nextAfterId' => $more ? (int)end($rows)['id'] : null];
    }

    /** Tax rules returned per taxRules() page. */
    public const TAX_RULES_PAGE = 200;

    /**
     * Read-only tax rules of ONE space, every dated revision included (past, current and future), by
     * afterId keyset (TAX_RULES_PAGE per page, id ascending). rateBps is basis points (2000 = 20%);
     * validFrom/validThrough are Y-m-d, validThrough null when open-ended. Authorized by invoice.read.
     *
     * @return array{rules:list<array{id:int,code:string,label:string,kind:string,rateBps:int,
     *     inclusive:bool,validFrom:string,validThrough:?string}>,nextAfterId:?int}
     */
    public function taxRules(int $spaceId, string $moduleId, int $afterId = 0): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'invoice.read');
        if ($afterId < 0) {
            throw new DomainException('invalid_cursor');
        }
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'code', 'label', 'kind', 'rate_bps', 'inclusive', 'valid_from', 'valid_through')
            ->from('lfi_tax_rules')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->gt('id', $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC')
            ->setMaxResults(self::TAX_RULES_PAGE + 1);
        $rows = $q->executeQuery()->fetchAllAssociative();
        $more = count($rows) > self::TAX_RULES_PAGE;
        $rows = array_slice($rows, 0, self::TAX_RULES_PAGE);
        $rules = array_map(static fn(array $r): array => ['id' => (int)$r['id'], 'code' => (string)$r['code'],
            'label' => (string)$r['label'], 'kind' => (string)$r['kind'], 'rateBps' => (int)$r['rate_bps'],
            'inclusive' => (bool)$r['inclusive'], 'validFrom' => (string)$r['valid_from'],
            'validThrough' => $r['valid_through'] === null ? null : (string)$r['valid_through']], $rows);
        return ['rules' => $rules, 'nextAfterId' => $more ? (int)end($rows)['id'] : null];
    }

    /**
     * Read-only fiscal documents of ONE registered source (for example the NFS-e app's authorized notes)
     * whose competence is in [from, to] (at most 366 days), by key keyset (FiscalDocumentService::PAGE_SIZE
     * per page, keys ascending; pass nextAfterKey as afterKey). The same validation as the REST listing
     * applies: a misbehaving source fails closed (`fiscal_source_invalid`, `fiscal_source_unavailable`).
     * Authorized by reports.read on the calling module.
     *
     * @return array{source:string,from:string,to:string,documents:list<array<string,mixed>>,nextAfterKey:?string}
     */
    public function fiscalDocuments(int $spaceId, string $moduleId, string $sourceId, string $from, string $to,
        string $afterKey = ''): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'reports.read');
        \OCA\LibreFinance\Service\FiscalDocumentService::assertRange($from, $to);
        return \OCP\Server::get(\OCA\LibreFinance\Service\FiscalDocumentService::class)
            ->documents($spaceId, $sourceId, $from, $to, $afterKey);
    }

    /**
     * Read-only contacts of ONE space by id (at most DOCUMENTS_MAX_IDS); unknown or foreign ids are
     * silently absent. Contacts are a list ordered by id, like the other module readers. Authorized by
     * contacts.read.
     *
     * @param list<int> $ids
     * @return array{contacts:list<array{id:int,name:string,kind:string,taxId:?string,active:bool}>}
     */
    public function contactsByIds(int $spaceId, string $moduleId, array $ids): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'contacts.read');
        foreach ($ids as $id) {
            if (!is_int($id) || $id <= 0) {
                throw new DomainException('invalid_contact_id');
            }
        }
        $ids = array_values(array_unique($ids));
        if (count($ids) > self::DOCUMENTS_MAX_IDS) {
            throw new DomainException('too_many_ids');
        }
        $contacts = [];
        if ($ids === []) {
            return ['contacts' => $contacts];
        }
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'name', 'kind', 'tax_id', 'active')->from('lf_contacts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
            ->orderBy('id', 'ASC');
        foreach ($q->executeQuery()->fetchAllAssociative() as $r) {
            $contacts[] = ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'kind' => (string)$r['kind'],
                'taxId' => $r['tax_id'] === null || $r['tax_id'] === '' ? null : (string)$r['tax_id'],
                'active' => (bool)$r['active']];
        }
        return ['contacts' => $contacts];
    }

    /**
     * Read-only payment destination status of contacts of ONE space by id (at most DOCUMENTS_MAX_IDS), for a
     * module that pays them (e.g. which cooperative members still lack a Pix key or account). Unknown or
     * foreign ids are silently absent. `preferred` is the active destination payments would use, null when
     * the contact has none. Values are masked; `destination` (the full PaymentDestination::toArray()) is
     * only given to a caller with payees.read. Authorized by contacts.read.
     *
     * @param list<int> $ids
     * @return array{contacts:list<array{contactId:int,activeCount:int,preferred:?array{id:int,method:string,masked:string,verified:bool,destination:?array<string,?string>}}>}
     */
    public function payeeDestinationStatus(int $spaceId, string $moduleId, array $ids): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'contacts.read');
        foreach ($ids as $id) {
            if (!is_int($id) || $id <= 0) {
                throw new DomainException('invalid_contact_id');
            }
        }
        $ids = array_values(array_unique($ids));
        if (count($ids) > self::DOCUMENTS_MAX_IDS) {
            throw new DomainException('too_many_ids');
        }
        if ($ids === []) {
            return ['contacts' => []];
        }
        try {
            $this->requireModuleCapability($spaceId, $moduleId, 'payees.read');
            $full = true;
        } catch (DomainException) {
            $full = false;
        }
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lf_contacts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
            ->orderBy('id', 'ASC');
        $out = [];
        foreach ($q->executeQuery()->fetchFirstColumn() as $id) {
            $out[(int)$id] = ['contactId' => (int)$id, 'activeCount' => 0, 'preferred' => null];
        }
        if ($out === []) {
            return ['contacts' => []];
        }
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lf_payee_destinations')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('contact_id', $q->createNamedParameter(array_keys($out), IQueryBuilder::PARAM_INT_ARRAY)))
            ->andWhere($q->expr()->isNull('archived_at'))
            ->orderBy('id', 'ASC');
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $contactId = (int)$row['contact_id'];
            $out[$contactId]['activeCount']++;
            // A destination a member sent through the portal pays nothing until the finance team confirms it.
            if ((bool)$row['is_preferred'] && PayeeDestinations::isUsable($row)) {
                $destination = PayeeDestinations::fromRow($row);
                $out[$contactId]['preferred'] = ['id' => (int)$row['id'], 'method' => $destination->method,
                    'masked' => $destination->masked(), 'verified' => $row['verified_at'] !== null,
                    'destination' => $full ? $destination->toArray() : null];
            }
        }
        return ['contacts' => array_values($out)];
    }

    /** Entity kinds whose custom field values a module may read, with the extra read capabilities each needs. */
    private const MODULE_CUSTOM_FIELD_ENTITIES = [
        'invoice' => ['invoice.read'],
        'bill' => ['invoice.read', 'obligations.read'],
        'journal' => ['ledger.read'],
    ];
    /**
     * Entity kinds of module fields, with the capabilities to read and to write their values. The write
     * capability is the one that changes the record (a value never changes amounts or postings).
     */
    private const MODULE_FIELD_ENTITIES = [
        'invoice' => [['invoice.read'], 'invoice.manage'],
        'bill' => [['invoice.read', 'obligations.read'], 'invoice.manage'],
        'invoice_line' => [['invoice.read'], 'invoice.manage'],
        'bill_line' => [['invoice.read', 'obligations.read'], 'invoice.manage'],
        'journal' => [['ledger.read'], 'ledger.post'],
        'contact' => [['contacts.read'], 'contacts.manage'],
        'item' => [['items.read'], 'items.manage'],
        'company' => [['companies.read'], 'companies.manage'],
    ];
    /** At most this many field keys per customFieldValues() call (a kind holds at most 30 definitions). */
    public const CUSTOM_FIELD_KEYS_MAX = 30;
    /** At most this many tax ids per contactsByTaxIds() call. */
    public const TAX_IDS_MAX = 500;

    /**
     * Read-only custom field values of sales invoices, bills or journals of ONE space, by entity ids (at most
     * DOCUMENTS_MAX_IDS) and field keys (at most CUSTOM_FIELD_KEYS_MAX), keyed {entityId: {fieldKey: value}}.
     * Only active, API-visible workspace definitions are read (module fields go through
     * moduleFieldValues()), so the answer is the same whatever the caller's role;
     * unknown keys, unknown or foreign ids and cleared (null) values are silently absent. Values keep their
     * stored type (text, number, boolean, the select option label). No paging, no snapshot.
     *
     * Authorized by custom_fields.read plus the read capability of the entity: invoice.read (invoice),
     * invoice.read and obligations.read (bill), ledger.read (journal).
     *
     * @param list<int> $entityIds
     * @param list<string> $fieldKeys
     * @return array<int,array<string,mixed>>
     */
    public function customFieldValues(int $spaceId, string $moduleId, string $entityKind, array $entityIds,
        array $fieldKeys): array {
        if (!isset(self::MODULE_CUSTOM_FIELD_ENTITIES[$entityKind])) {
            throw new DomainException('invalid_entity_kind');
        }
        $this->requireModuleCapability($spaceId, $moduleId, 'custom_fields.read');
        foreach (self::MODULE_CUSTOM_FIELD_ENTITIES[$entityKind] as $capability) {
            $this->requireModuleCapability($spaceId, $moduleId, $capability);
        }
        foreach ($entityIds as $id) {
            if (!is_int($id) || $id <= 0) {
                throw new DomainException('invalid_entity_id');
            }
        }
        $entityIds = array_values(array_unique($entityIds));
        if (count($entityIds) > self::DOCUMENTS_MAX_IDS) {
            throw new DomainException('too_many_ids');
        }
        foreach ($fieldKeys as $key) {
            if (!is_string($key) || !preg_match('/^[a-z][a-z0-9_]{1,39}$/D', $key)) {
                throw new DomainException('invalid_custom_field_key');
            }
        }
        $fieldKeys = array_values(array_unique($fieldKeys));
        if (count($fieldKeys) > self::CUSTOM_FIELD_KEYS_MAX) {
            throw new DomainException('too_many_keys');
        }
        if ($entityIds === [] || $fieldKeys === []) {
            return [];
        }
        $f = $this->db->getQueryBuilder();
        $f->select('id', 'field_key')->from('lf_custom_fields')
            ->where($f->expr()->eq('space_id', $f->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($f->expr()->eq('entity_kind', $f->createNamedParameter($entityKind)))
            ->andWhere($f->expr()->in('field_key', $f->createNamedParameter($fieldKeys, IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($f->expr()->eq('active', $f->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
            ->andWhere($f->expr()->eq('api_visible', $f->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
            // Workspace fields only: a module reads module fields with moduleFieldValues().
            ->andWhere($f->expr()->isNull('owner_app'));
        $keys = [];
        foreach ($f->executeQuery()->fetchAllAssociative() as $row) {
            $keys[(int)$row['id']] = (string)$row['field_key'];
        }
        if ($keys === []) {
            return [];
        }
        $v = $this->db->getQueryBuilder();
        $v->select('entity_id', 'field_id', 'value_json')->from('lf_custom_values')
            ->where($v->expr()->eq('space_id', $v->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($v->expr()->eq('entity_kind', $v->createNamedParameter($entityKind)))
            ->andWhere($v->expr()->in('entity_id', $v->createNamedParameter($entityIds, IQueryBuilder::PARAM_INT_ARRAY)))
            ->andWhere($v->expr()->in('field_id', $v->createNamedParameter(array_keys($keys), IQueryBuilder::PARAM_INT_ARRAY)))
            ->orderBy('entity_id', 'ASC')->addOrderBy('field_id', 'ASC');
        $values = [];
        foreach ($v->executeQuery()->fetchAllAssociative() as $row) {
            $value = json_decode((string)$row['value_json'], true);
            if ($value !== null) {
                $values[(int)$row['entity_id']][$keys[(int)$row['field_id']]] = $value;
            }
        }
        return $values;
    }

    /**
     * Values of one field the module registered (RegisterModuleFieldsEvent), of records of ONE space by
     * id (at most DOCUMENTS_MAX_IDS), keyed by entity id; records without a value are absent. Entity
     * kinds: invoice, bill, invoice_line and bill_line (invoice line ids), journal, contact, item,
     * company. Values keep their type (a contact field gives a contact id). Authorized by
     * custom_fields.read plus the record's read capability; the field must be declared by the
     * module's app or for the module (ModuleFieldDescriptor::$moduleId).
     *
     * @param list<int> $entityIds
     * @return array<int,mixed>
     */
    public function moduleFieldValues(int $spaceId, string $moduleId, string $key, string $entityKind,
        array $entityIds): array {
        [$read] = self::MODULE_FIELD_ENTITIES[$entityKind] ?? throw new DomainException('invalid_entity_kind');
        $this->requireModuleCapability($spaceId, $moduleId, 'custom_fields.read');
        foreach ($read as $capability) {
            $this->requireModuleCapability($spaceId, $moduleId, $capability);
        }
        $entityIds = self::moduleFieldIds($entityIds);
        return $this->customFields->moduleValues($spaceId, $moduleId, $key, $entityKind, $entityIds);
    }

    /**
     * Writes values of one field the module registered, for records of ONE space (at most
     * DOCUMENTS_MAX_IDS), keyed by entity id; null clears. Meant for the module's own data, such as
     * moving values it kept elsewhere. Validated like a user's value (a contact of the space, the
     * scope of a journal field), in one transaction, and returns how many records were written.
     * Authorized by custom_fields.submit plus the capability that changes the record. The field is
     * found as in moduleFieldValues().
     *
     * @param array<int,mixed> $values
     */
    public function setModuleFieldValues(int $spaceId, string $moduleId, string $key, string $entityKind,
        array $values): int {
        [, $write] = self::MODULE_FIELD_ENTITIES[$entityKind] ?? throw new DomainException('invalid_entity_kind');
        $this->requireModuleCapability($spaceId, $moduleId, 'custom_fields.submit');
        $this->requireModuleCapability($spaceId, $moduleId, $write);
        self::moduleFieldIds(array_keys($values));
        return $this->customFields->writeModuleValues($spaceId, $moduleId, $key, $entityKind, $values);
    }

    /** @param list<mixed> $ids @return list<int> */
    private static function moduleFieldIds(array $ids): array {
        foreach ($ids as $id) {
            if (!is_int($id) || $id <= 0) {
                throw new DomainException('invalid_entity_id');
            }
        }
        $ids = array_values(array_unique($ids));
        if (count($ids) > self::DOCUMENTS_MAX_IDS) {
            throw new DomainException('too_many_ids');
        }
        return $ids;
    }

    /**
     * Read-only contacts of ONE space whose tax id, with '.', '/' and '-' removed and upper-cased, equals
     * one of the given normalized tax ids (1..40 digits or upper-case letters each, e.g. a CPF, a numeric
     * or alphanumeric CNPJ; at most TAX_IDS_MAX), ordered by id. Several contacts may share a tax id: all
     * are returned and the module decides. Inactive contacts are included (old entries name old
     * customers). Authorized by contacts.read.
     *
     * @param list<string> $taxIds normalized: [0-9A-Z] only
     * @return array{contacts:list<array{id:int,name:string,kind:string,taxId:string,normalizedTaxId:string,active:bool}>}
     */
    public function contactsByTaxIds(int $spaceId, string $moduleId, array $taxIds): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'contacts.read');
        foreach ($taxIds as $taxId) {
            if (!is_string($taxId) || !preg_match('/^[0-9A-Z]{1,40}$/D', $taxId)) {
                throw new DomainException('invalid_tax_id');
            }
        }
        $taxIds = array_values(array_unique($taxIds));
        if (count($taxIds) > self::TAX_IDS_MAX) {
            throw new DomainException('too_many_ids');
        }
        $contacts = [];
        if ($taxIds === []) {
            return ['contacts' => $contacts];
        }
        $q = $this->db->getQueryBuilder();
        // Stored tax ids are display strings ([A-Za-z0-9./-]); compare them normalized, portably.
        $normalized = $q->createFunction("UPPER(REPLACE(REPLACE(REPLACE(tax_id, '.', ''), '/', ''), '-', ''))");
        $q->select('id', 'name', 'kind', 'tax_id', 'active')->from('lf_contacts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->isNotNull('tax_id'))
            ->andWhere($q->expr()->in($normalized, $q->createNamedParameter($taxIds, IQueryBuilder::PARAM_STR_ARRAY)))
            ->orderBy('id', 'ASC');
        foreach ($q->executeQuery()->fetchAllAssociative() as $r) {
            $taxId = (string)$r['tax_id'];
            $contacts[] = ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'kind' => (string)$r['kind'],
                'taxId' => $taxId, 'normalizedTaxId' => strtoupper(str_replace(['.', '/', '-'], '', $taxId)),
                'active' => (bool)$r['active']];
        }
        return ['contacts' => $contacts];
    }

    /**
     * Create a DRAFT payment batch (lote de pagamento, source `module:<moduleId>`) that pays open payables
     * of this workspace from a bank connection. Nothing is sent: a person with payments.prepare submits it
     * and the approval rule of the workspace (or of the connection) decides who approves it; only then
     * does the scheduled job send it. Authorized by payments.prepare on the calling module; the acting
     * user is the batch's preparer. See docs/PAYMENT-BATCHES.md.
     *
     * Each item: obligationId or invoiceId (an open payable: a bill, or a standalone payable obligation;
     * an obligation born from a bill is paid through the bill), destination (PaymentDestination fields:
     * `method` pix_key with `keyType` and `key`, or pix_account / ted / internal with bank data),
     * counterAccountId (the expense or liability account the settlement debits), optional amountCents
     * (default: the open amount), description (shown to the payee), payeeTaxId (checked against the Pix
     * key owner when the bank offers a lookup) and destinationRef (the module's own destination id).
     * A payable already in another live batch is `payable_in_other_batch`.
     *
     * @param list<array<string,mixed>> $items 1 to 1000 items
     * @return array<string,mixed> the batch as GET /payment-batches/{id} shows it
     */
    public function createPaymentBatchFromPayables(int $spaceId, string $moduleId, int $connectionId,
        string $description, int $scheduledAt, array $items, bool $bankScheduling = false): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'payments.prepare');
        foreach ($items as $item) {
            if (!is_array($item) || (($item['obligationId'] ?? null) === null && ($item['invoiceId'] ?? null) === null)) {
                throw new DomainException('payable_invalid');
            }
        }
        return \OCP\Server::get(\OCA\LibreFinance\Domain\Banking\PaymentBatchService::class)
            ->createForModule($spaceId, $moduleId, $connectionId, $description, $scheduledAt, $bankScheduling, $items);
    }

    /**
     * Create payable documents (bills) for an extension module, idempotently and all or nothing: one call
     * is one transaction, keyed by the module's own id and $idempotencyKey (`[A-Za-z0-9_.:-]{12,64}`).
     * Each bill becomes a normal open (issued, unpaid) native bill with its payable obligation, visible in
     * the core like any other bill and marked with the module (documents() `createdByModule`). An exact
     * retry returns the same documents with `replayed: true`; another payload under the same key is
     * `idempotency_conflict`. Authorized by invoice.issue (manager) on the calling module, and the native
     * invoicing rules of `librefinance_invoicing` apply. See docs/MODULES.md.
     *
     * Each bill: contactId (an active contact), number (native rule, unique per space; a module prefix
     * such as `PDC_` is allowed), issueOn and dueOn (`YYYY-MM-DD`, issueOn not in a closed fiscal period),
     * categoryId (an active leaf expense category), country (ISO 3166-1 alpha-2), optional currency (the
     * book currency only), lines (1..100: description, amountMinor non-zero integer minor units, a
     * negative amount being an adjustment without tax; optional withholdings, each
     * {code, label, amountMinor, rateBps?} recorded as computed by the module and subtracted from the
     * payable), optional reference (traceability, e.g. a run id) and notes.
     *
     * @param list<array<string,mixed>> $bills
     * @return array{replayed:bool,currency:string,bills:list<array<string,mixed>>}
     */
    public function createModuleBills(int $spaceId, string $moduleId, string $idempotencyKey, array $bills): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'invoice.issue');
        \OCA\LibreFinance\Domain\Invoicing\ModuleBillRequest::assertKey($idempotencyKey);
        $currency = $this->currency($spaceId, $moduleId);
        $result = \OCP\Server::get(\OCA\LibreFinance\Domain\Invoicing\InvoiceService::class)
            ->createModuleBills($spaceId, $moduleId, $idempotencyKey, $bills);
        return ['replayed' => $result['replayed'], 'currency' => $currency, 'bills' => $result['bills']];
    }

    /**
     * Commercially cancel, all or nothing, every bill this module created under $idempotencyKey (for a
     * superseded run). Each must still be issued and unpaid with no allocation, journal claim or
     * settlement (`invoice_not_cancellable`, `invoice_has_dependents` otherwise, and nothing changes).
     * Already cancelled bills of the key are kept, so a retry is a no-op; a key this module never used is
     * `module_bills_not_found`. Never touches documents of another module or key, or native documents.
     * Not a fiscal cancellation. Authorized by invoice.issue on the calling module and the native
     * invoice.manage of librefinance_invoicing.
     *
     * @return array{bills:list<array<string,mixed>>}
     */
    public function voidModuleBills(int $spaceId, string $moduleId, string $idempotencyKey, string $reason): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'invoice.issue');
        \OCA\LibreFinance\Domain\Invoicing\ModuleBillRequest::assertKey($idempotencyKey);
        return \OCP\Server::get(\OCA\LibreFinance\Domain\Invoicing\InvoiceService::class)
            ->voidModuleBills($spaceId, $moduleId, $idempotencyKey, $reason);
    }

    /**
     * Post balanced, non-cash journals for an extension module, idempotently and all or nothing (one
     * transaction), through the normal ledger boundary: the covering fiscal periods must be open
     * (`fiscal_period_closed`), every line uses an active leaf account of this space in the book currency
     * that is not a bank account (`bank_account_not_allowed`: bank balances never change). The key
     * (`[A-Za-z0-9_.:-]{12,64}`) is namespaced by the module id; each journal's ledger key is derived from
     * it (`mj:` prefix, reserved by the core). An exact retry returns the same journals with
     * `replayed: true`; another payload under the key is `idempotency_conflict`. A line with
     * `memberContactId` on an equity-class account (the member's capital leg) is attributed to that contact
     * as `retained_pending` (lf_member_equity); on any other leg it is validated but not attributed, so the
     * member's attributions sum to the retention. retained_pending is never
     * counted as capital or reserve by the member equity report, and imported capital positions are not
     * touched. Authorized by ledger.post and ledger.reverse (manager or owner) on the calling module. See
     * docs/MODULES.md.
     *
     * Each journal: date (`YYYY-MM-DD`), description (1..255), optional reference (≤ 80) and lines
     * (2..50), each {accountId, debitMinor | creditMinor (exactly one, positive integer minor units),
     * memberContactId?}; debits equal credits.
     *
     * @param list<array<string,mixed>> $journals
     * @return array{replayed:bool,currency:string,journals:list<array<string,mixed>>}
     */
    public function postModuleJournals(int $spaceId, string $moduleId, string $idempotencyKey, array $journals): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'ledger.post');
        $this->requireModuleCapability($spaceId, $moduleId, 'ledger.reverse');
        \OCA\LibreFinance\Domain\Accounting\ModuleJournalRequest::assertKey($idempotencyKey);
        $currency = $this->currency($spaceId, $moduleId);
        return \OCP\Server::get(\OCA\LibreFinance\Service\ModuleJournalService::class)
            ->post($spaceId, $moduleId, $idempotencyKey, $journals, $currency);
    }

    /**
     * Reverse, through the native reversal dated today, every journal this module posted under
     * $idempotencyKey (for example a superseded or withdrawn closing). Convergent: journals already reversed
     * are kept, so a retry completes an interrupted void and a repeated void changes nothing; a key this
     * module never used is `module_journals_not_found`. Member attributions are carried to the reversal
     * postings. Authorized by ledger.post and ledger.reverse on the calling module.
     *
     * @return array{journals:list<array<string,mixed>>}
     */
    public function voidModuleJournals(int $spaceId, string $moduleId, string $idempotencyKey, string $reason): array {
        $this->requireModuleCapability($spaceId, $moduleId, 'ledger.post');
        $this->requireModuleCapability($spaceId, $moduleId, 'ledger.reverse');
        \OCA\LibreFinance\Domain\Accounting\ModuleJournalRequest::assertKey($idempotencyKey);
        $currency = $this->currency($spaceId, $moduleId);
        return \OCP\Server::get(\OCA\LibreFinance\Service\ModuleJournalService::class)
            ->void($spaceId, $moduleId, $idempotencyKey, $reason, $currency);
    }

    /** @return list<array{id:string,enabled:bool}> Modules visible to the caller's role. */
    private function visibleModules(int $spaceId): array {
        $out = [];
        foreach ($this->modules->listForSpace($spaceId)['modules'] as $module) {
            $out[] = ['id' => (string)$module['id'], 'enabled' => $module['enabled'] === true];
        }
        return $out;
    }

    /** Enforces the wall-clock limit: after it, every page reports `timeout`. */
    private static function deadline(DiscoverySource $inner, float $deadline): DiscoverySource {
        return new class($inner, $deadline) implements DiscoverySource {
            public function __construct(private DiscoverySource $inner, private float $deadline) {}

            public function describe(): array {
                return $this->inner->describe();
            }

            public function workspaces(string $snapshotId, ?string $cursor, int $limit): DiscoveryPage {
                return microtime(true) > $this->deadline
                    ? new DiscoveryPage('timeout', $snapshotId)
                    : $this->inner->workspaces($snapshotId, $cursor, $limit);
            }

            public function records(string $snapshotId, string $workspaceId, string $resource,
                ?string $cursor, int $limit): DiscoveryPage {
                return microtime(true) > $this->deadline
                    ? new DiscoveryPage('timeout', $snapshotId)
                    : $this->inner->records($snapshotId, $workspaceId, $resource, $cursor, $limit);
            }
        };
    }

    private static function date(string $value): void {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new DomainException('invalid_date');
        }
    }
}
