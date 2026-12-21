<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use OCA\LibreFinance\Import\Interchange\NeutralRecordLayout;
use OCA\LibreFinance\Domain\Currency\CurrencyMetadata;
use OCA\LibreFinance\Import\Interchange\BundleValidator;
use OCA\LibreFinance\Import\Source\SourceSystem;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserSession;
use OCP\Security\ICrypto;

/**
 * Bounded, local, normalized-export importer. No web scraping, credentials,
 * HTTP proxying, or external endpoints. Stored mapping contains hashes and
 * identifiers only; the import body is never retained by this extension.
 */
final class ImportService {
    private const MODULE = 'librefinance_import';
    private const FORMAT = 'librefinance.normalized.v1';
    private const MAX_BYTES = 131072;
    private const MAX_RECORDS = 100;
    private const DEFAULT_BATCH = 25;
    private const MAX_BATCH = 100;
    private const UNSUPPORTED_SOURCE_FIELDS = [
        'item' => ['inventoryQuantity', 'defaultTaxRuleIds', 'categoryLinks',
            'customFields', 'attachments'],
        'taxRule' => ['compoundOrder', 'fiscalRegime', 'accountMappings',
            'statutoryCalculationCertification'],
        // Never carried by the bill apply path; also listed per record when the
        // export names them in unmappedFields. Payments are never executed.
        'bill' => ['attachments', 'customFields', 'recurrence', 'history',
            'paymentTransactions', 'fiscalDocument', 'fractionalQuantity'],
        // Same contract for sales: no payment, settlement, fiscal re-issuance or collection.
        'salesInvoice' => ['attachments', 'customFields', 'recurrence', 'history',
            'paymentTransactions', 'fiscalDocument', 'fractionalQuantity',
            'collectionActions'],
    ];
    private const UNRESOLVED_RESOURCES = ['journal_entries', 'documents', 'settlements',
        'workforce', 'fiscal_artifacts'];
    /**
     * Native custom-field entity kind => durable mapping kind of the entity. A company field
     * has no source mapping here, so it is never imported. A journal field targets the
     * historical journal of an imported source cash transaction, found by its deterministic
     * journal key (HistoricalCashPostingService::key), never by inference.
     */
    private const CUSTOM_ENTITIES = ['contact' => 'contact', 'item' => 'item',
        'bill' => 'bill', 'invoice' => 'salesInvoice', 'journal' => 'journal'];
    private const MAX_CUSTOM_DEFINITIONS = 30;

    public function __construct(
        private FinanceApi $finance,
        private IDBConnection $db,
        private IUserSession $session,
        private ICrypto $crypto,
    ) {}

    /**
     * Scoped ledger of source identities actually registered by this importer.
     * This is not a claim of complete source migration or fiscal parity.
     *
     * @return array<string,mixed>
     */
    public function coverage(int $spaceId, string $sourceCompanyId,
        string $sourceSystem = 'generic', ?array $kinds = null): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'imports.read');
        if (!SourceSystem::valid($sourceSystem)
            || !self::identifier($sourceCompanyId, 64)) {
            throw new DomainException('invalid_import_source');
        }
        $totals = [];
        foreach (['company' => 'lf_companies', 'contact' => 'lf_contacts',
            'category' => 'lf_categories', 'account' => 'lf_accounts',
            'item' => 'lf_items', 'taxRule' => 'lfi_tax_rules',
            'bill' => 'lfi_invoices', 'salesInvoice' => 'lfi_invoices'] as $kind => $table) {
            if ($kinds !== null && !in_array($kind, $kinds, true)) {
                // Callers needing only some kinds skip the other aggregates.
                continue;
            }
            $q = $this->db->getQueryBuilder();
            // One statement (one consistent read) yields every figure; for
            // accounts the snapshot count shares the same mapping rows.
            $q->selectAlias($q->createFunction('COUNT(DISTINCT m.id)'), 'mapped')
                ->selectAlias($q->createFunction('COUNT(DISTINCT t.id)'), 'present')
                ->from('lfm_records', 'm')
                ->leftJoin('m', $table, 't',
                    't.id = m.target_id AND t.space_id = m.space_id');
            if ($kind === 'account') {
                $q->selectAlias($q->createFunction('COUNT(DISTINCT s.target_account_id)'), 'snapshots')
                    ->leftJoin('m', 'lfm_liquid_origins', 's',
                        's.target_account_id = m.target_id AND s.space_id = m.space_id');
            }
            $q->where($q->expr()->eq('m.space_id',
                    $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('m.source_system',
                    $q->createNamedParameter($sourceSystem)))
                ->andWhere($q->expr()->eq('m.source_company_id',
                    $q->createNamedParameter($sourceCompanyId)))
                ->andWhere($q->expr()->eq('m.record_kind', $q->createNamedParameter($kind)));
            $count = $q->executeQuery()->fetchAssociative();
            $mapped = (int)($count['mapped'] ?? 0);
            $present = (int)($count['present'] ?? 0);
            $totals[$kind] = [
                'mapped' => $mapped,
                'targetPresent' => $present,
                'missingTarget' => $mapped - $present,
            ];
            if ($kind === 'account') {
                $snapshots = min($mapped, (int)($count['snapshots'] ?? 0));
                $totals[$kind]['snapshotsPresent'] = $snapshots;
                $totals[$kind]['missingSnapshots'] = max(0, $mapped - $snapshots);
                $totals[$kind]['balanceReconciled'] = false;
            }
        }
        return [
            'sourceSystem' => $sourceSystem,
            'sourceCompanyId' => $sourceCompanyId,
            'kinds' => $totals,
            // Source fields this importer does not carry: reported, never dropped silently.
            'unsupportedSourceFields' => self::UNSUPPORTED_SOURCE_FIELDS,
            'sourceInventoryVerified' => false,
            'completeSourceMigration' => false,
            'note' => 'Mapping counts only; reconcile against a separately verified, complete source inventory.',
        ];
    }

    /**
     * Cash-basis opening balances of the imported bank accounts of one source company: one journal per
     * account with a non-zero source opening balance, bank account against the explicitly chosen equity
     * account, dated on the account's first imported journal (else its snapshot date). The source records
     * the opening balance without a date of its own. Posted inside one transaction through the ledger
     * boundary (ledger.post, fiscal period lock); an exact repeat only replays. An account archived at the
     * source receives its opening without being reactivated.
     *
     * @return array{posted:int,replayed:int,zero:int,unresolved:list<array{accountId:int,reason:string}>}
     */
    public function postOpeningBalances(int $spaceId, string $sourceCompanyId, string $sourceSystem,
        int $equityAccountId, bool $confirmed): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'imports.apply');
        if (!$confirmed) {
            throw new DomainException('import_confirmation_required');
        }
        if (!SourceSystem::valid($sourceSystem) || !self::identifier($sourceCompanyId, 64) || $equityAccountId < 1) {
            throw new DomainException('invalid_import_source');
        }
        $cash = \OCP\Server::get(HistoricalCashPostingService::class);
        $out = ['posted' => 0, 'replayed' => 0, 'zero' => 0, 'unresolved' => []];
        $this->db->beginTransaction();
        try {
            $after = 0;
            do {
                $q = $this->db->getQueryBuilder();
                $q->select('m.id', 'm.source_record_id', 'm.target_id', 's.opening_balance_minor', 's.balance_as_of')
                    ->from('lfm_records', 'm')
                    ->innerJoin('m', 'lfm_liquid_origins', 's',
                        's.target_account_id = m.target_id AND s.space_id = m.space_id')
                    ->where($q->expr()->eq('m.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                    ->andWhere($q->expr()->eq('m.source_system', $q->createNamedParameter($sourceSystem)))
                    ->andWhere($q->expr()->eq('m.source_company_id', $q->createNamedParameter($sourceCompanyId)))
                    ->andWhere($q->expr()->eq('m.record_kind', $q->createNamedParameter('account')))
                    ->andWhere($q->expr()->gt('m.id', $q->createNamedParameter($after, IQueryBuilder::PARAM_INT)))
                    ->orderBy('m.id', 'ASC')->setMaxResults(50);
                $rows = $q->executeQuery()->fetchAllAssociative();
                foreach ($rows as $row) {
                    $after = (int)$row['id'];
                    $accountId = (int)$row['target_id'];
                    $opening = (int)$row['opening_balance_minor'];
                    if ($opening === 0) {
                        ++$out['zero'];
                        continue;
                    }
                    $first = $this->db->getQueryBuilder();
                    $first->selectAlias($first->func()->min('j.effective_on'), 'first_on')
                        ->from('lf_postings', 'p')
                        ->innerJoin('p', 'lf_journals', 'j', 'j.id = p.journal_id AND j.space_id = p.space_id')
                        ->where($first->expr()->eq('p.space_id', $first->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                        ->andWhere($first->expr()->eq('p.account_id', $first->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)));
                    $date = $first->executeQuery()->fetchOne();
                    $date = is_string($date) && $date !== '' ? $date : (string)$row['balance_as_of'];
                    $r = $cash->postOpening($spaceId, HistoricalCashPostingService::key(
                        HistoricalCashPostingService::OPENING, $sourceSystem, $sourceCompanyId,
                        (string)$row['source_record_id']), $date, 'Opening balance', $accountId, $equityAccountId,
                        $opening);
                    if ($r['reason'] !== null) {
                        $out['unresolved'][] = ['accountId' => $accountId, 'reason' => $r['reason']];
                        continue;
                    }
                    $out[$r['replayed'] ? 'replayed' : 'posted']++;
                }
            } while (count($rows) === 50);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $out;
    }

    /**
     * Source balance snapshots, never posted or approved for cutover.
     * Keyset pagination and ONE aggregated posting query per page.
     * Bank account numbers remain encrypted and are not returned by API.
     *
     * @return array<string,mixed>
     */
    public function accountSnapshots(int $spaceId, string $sourceCompanyId,
        string $sourceSystem = 'generic', int $afterId = 0): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'imports.read');
        if (!SourceSystem::valid($sourceSystem)
            || !self::identifier($sourceCompanyId, 64)
            || $afterId < 0) {
            throw new DomainException('invalid_import_source');
        }
        $q = $this->db->getQueryBuilder();
        $q->select('m.id', 'm.source_record_id', 'm.target_id',
                'a.code', 'a.name', 'a.active', 'a.currency',
                's.kind', 's.bank_name', 's.number_last4',
                's.currency AS source_currency', 's.opening_balance_minor', 's.current_balance_minor',
                's.balance_as_of')
            ->from('lfm_records', 'm')
            ->leftJoin('m', 'lf_accounts', 'a',
                'a.id = m.target_id AND a.space_id = m.space_id')
            ->leftJoin('m', 'lfm_liquid_origins', 's',
                's.target_account_id = m.target_id AND s.space_id = m.space_id')
            ->where($q->expr()->eq('m.space_id',
                $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('m.source_system',
                $q->createNamedParameter($sourceSystem)))
            ->andWhere($q->expr()->eq('m.source_company_id',
                $q->createNamedParameter($sourceCompanyId)))
            ->andWhere($q->expr()->eq('m.record_kind',
                $q->createNamedParameter('account')))
            ->andWhere($q->expr()->gt('m.id',
                $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
            ->orderBy('m.id', 'ASC')->setMaxResults(51);
        $found = $q->executeQuery()->fetchAllAssociative();
        $more = count($found) > 50;
        $found = array_slice($found, 0, 50);
        $ids = array_map(static fn(array $r): int => (int)$r['target_id'], $found);
        $ledger = [];
        if ($ids !== []) {
            $p = $this->db->getQueryBuilder();
            $p->select('account_id')
                ->selectAlias($p->createFunction('SUM(amount_minor)'), 'balance_minor')
                ->from('lf_postings')
                ->where($p->expr()->eq('space_id',
                    $p->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($p->expr()->in('account_id',
                    $p->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
                ->groupBy('account_id');
            foreach ($p->executeQuery()->fetchAllAssociative() as $posting) {
                $ledger[(int)$posting['account_id']] = (int)$posting['balance_minor'];
            }
        }
        $sc = $this->db->getQueryBuilder();
        $sc->select('currency')->from('lf_spaces')
            ->where($sc->expr()->eq('id',
                $sc->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $spaceCurrencyValue = $sc->executeQuery()->fetchOne();
        $spaceCurrency = $spaceCurrencyValue === false || $spaceCurrencyValue === null
            ? null : (string)$spaceCurrencyValue;
        $result = [];
        foreach ($found as $row) {
            $id = (int)$row['target_id'];
            $intact = $row['code'] !== null && $row['balance_as_of'] !== null;
            $current = $intact ? (int)$row['current_balance_minor'] : null;
            $balance = $intact ? ($ledger[$id] ?? 0) : null;
            // Authoritative scale comes from the stored currency, never a
            // fixed cent assumption. An unrecognized or inconsistent currency
            // has no known scale (null), which is distinct from zero.
            // Without target account and snapshot evidence there is no scale
            // evidence either, so every scale field is null, never zero.
            $meta = (!$intact || $row['currency'] === null) ? null
                : CurrencyMetadata::readMetadata((string)$row['currency']);
            $sourceCurrency = $row['source_currency'] ?? null;
            $consistent = $intact && $sourceCurrency === $row['currency']
                && $meta !== null && $meta['currencyPrecision'] !== null;
            $result[] = [
                'sourceId' => $row['source_record_id'],
                'targetAccountId' => $id,
                'code' => $row['code'],
                'name' => $row['name'],
                'currency' => $row['currency'],
                'currencyPrecision' => $meta['currencyPrecision'] ?? null,
                'currencyMetadataVersion' => $meta['currencyMetadataVersion'] ?? null,
                'sourceCurrency' => $sourceCurrency,
                'currencyScaleVerified' => $consistent,
                'active' => $row['active'] === null ? null : (bool)$row['active'],
                'kind' => $row['kind'],
                'bankName' => $row['bank_name'],
                'numberMasked' => $row['number_last4'] === null ? null
                    : '****' . $row['number_last4'],
                'openingBalanceMinor' => $intact ? (int)$row['opening_balance_minor'] : null,
                'sourceCurrentBalanceMinor' => $current,
                'balanceAsOf' => $row['balance_as_of'],
                'ledgerBalanceMinor' => $balance,
                // The ledger balance is in the space functional currency. A
                // difference exists only when the snapshot is in the same
                // verified, registered currency as the space; unlike units,
                // unregistered currency and missing evidence stay null.
                'unreconciledDifferenceMinor' => ($consistent && $spaceCurrency !== null
                    && $row['currency'] === $spaceCurrency)
                    ? $current - $balance : null,
                'integrity' => $intact ? 'present' : 'missing_target_or_snapshot',
                'balanceReconciled' => false,
            ];
        }
        return [
            'sourceSystem' => $sourceSystem, 'sourceCompanyId' => $sourceCompanyId,
            'accounts' => $result,
            'nextAfterId' => $more ? (int)end($found)['id'] : null,
            'sourceInventoryVerified' => false,
            'balanceReconciled' => false,
            'note' => 'Diagnostic source snapshots only. Scale comes from the stored currency; '
                . 'null means unknown, not zero. Currency conversion, mixed-currency totals and '
                . 'non-BRL workspace activation are not qualified by this report.',
        ];
    }

    /**
     * Read-only, bounded page of the structurally verified records of a neutral
     * bundle, qualified against the core-owned NeutralRecordLayout. It is the
     * contract the later bridge must consume; it writes nothing, maps nothing and
     * never authorizes an apply. Not exposed by a REST route.
     *
     * @return array<string,mixed>
     */
    public function inspectInterchangeRecords(int $spaceId, string $bundleJson,
        int $limit = 50, int $offset = 0): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'imports.read');
        return $this->interchangeRecords($bundleJson, $limit, $offset);
    }

    /**
     * @return array<string,mixed>
     * @throws DomainException
     */
    private function interchangeRecords(string $bundleJson, int $limit, int $offset): array {
        if ($limit < 1 || $limit > 100 || $offset < 0) {
            throw new DomainException('invalid_import_limits');
        }
        if ($bundleJson === '' || strlen($bundleJson) > FinanceApi::IMPORT_PREVIEW_MAX_BUNDLE_BYTES) {
            throw new DomainException('invalid_import_bundle');
        }
        try {
            $input = json_decode($bundleJson, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new DomainException('invalid_import_bundle');
        }
        if (!is_array($input) || array_is_list($input)
            || array_diff(array_keys($input), ['manifest', 'chunks', 'artifacts']) !== []
            || !is_string($input['manifest'] ?? null)
            || !is_array($input['chunks'] ?? []) || !is_array($input['artifacts'] ?? [])) {
            throw new DomainException('invalid_import_bundle');
        }
        return (new BundleValidator())->inspect($input['manifest'], $input['chunks'] ?? [],
            HistoricalRelationshipPreviewService::decodeArtifacts($input['artifacts'] ?? []),
            null, null, ['limit' => $limit, 'offset' => $offset]);
    }

    /** @return array<string,mixed> */
    public function preview(int $spaceId, string $exportJson): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'imports.read');
        $batch = $this->parse($exportJson);
        $existing = $this->existing($spaceId, $batch);
        return $this->inspect($spaceId, $batch, $existing);
    }

    /**
     * Non-mutating destination mapping plan for the catalog kinds this
     * importer supports. The selected workspace is authorized by the imports.read
     * capability; identities are matched ONLY through durable source mappings
     * (system, source company, kind, source id), never by label, code or a
     * coincident numeric id. Nothing is written.
     *
     * @return array<string,mixed>
     */
    public function mappingPlan(int $spaceId, string $exportJson, string $cutoff = '',
        int $destinationCompanyId = 0, string $sourceHash = '',
        string $mappingRevision = '', string $binding = ''): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'imports.read');
        $this->validatePlanOptions($cutoff, $destinationCompanyId, $sourceHash, $mappingRevision);
        self::validateBinding($binding);
        $batch = $this->parse($exportJson);
        if ($sourceHash !== '' && !hash_equals($batch['digest'], $sourceHash)) {
            throw new DomainException('import_preview_changed');
        }
        return $this->buildPlan($spaceId, $batch, $cutoff, $destinationCompanyId,
            $mappingRevision, [], $binding)['plan'];
    }

    /**
     * Dedicated entry of the staged (verified source instance) application: the
     * public mappingPlan signature is unchanged. $stage carries the verified
     * instance id and the captured tax-rule dependencies of the page.
     *
     * @param array{instanceId:string,taxDependencies:list<array<string,mixed>>} $stage
     * @return array<string,mixed>
     */
    public function stagedMappingPlan(int $spaceId, string $exportJson, string $cutoff,
        string $binding, array $stage): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'imports.read');
        $this->validatePlanOptions($cutoff, 0, '', '');
        self::validateBinding($binding);
        self::validateStage($binding, $stage);
        $batch = $this->parse($exportJson);
        return $this->buildPlan($spaceId, $batch, $cutoff, 0, '', [], $binding, $stage)['plan'];
    }

    /** @param array<string,mixed> $stage */
    private static function validateStage(string $binding, array $stage): void {
        if ($binding === '' || !is_string($stage['instanceId'] ?? null) || $stage['instanceId'] === ''
            || strlen($stage['instanceId']) > 128 || !is_array($stage['taxDependencies'] ?? null)) {
            throw new DomainException('invalid_import_plan_binding');
        }
    }

    /**
     * Optional evidence binding of a neutral-bundle batch (manifest hash, source
     * workspace, mapping hash, destination). It only enters the plan hash, so a
     * changed source, mapping or workspace invalidates the confirmation.
     */
    private static function validateBinding(string $binding): void {
        if ($binding !== '' && preg_match('/^[0-9a-f]{64}$/D', $binding) !== 1) {
            throw new DomainException('invalid_import_plan_binding');
        }
    }

    private function validatePlanOptions(string $cutoff, int $destinationCompanyId,
        string $sourceHash, string $mappingRevision): void {
        if ($cutoff !== '') {
            $day = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $cutoff) === 1
                ? \DateTimeImmutable::createFromFormat('!Y-m-d', $cutoff) : false;
            if ($day === false || $day->format('Y-m-d') !== $cutoff) {
                throw new DomainException('invalid_import_cutoff');
            }
        }
        if ($destinationCompanyId < 0
            || ($sourceHash !== '' && !preg_match('/^[0-9a-f]{64}$/D', $sourceHash))
            || ($mappingRevision !== '' && !preg_match('/^[0-9a-f]{64}$/D', $mappingRevision))) {
            throw new DomainException('invalid_import_plan_binding');
        }
    }

    /**
     * Plan computation without capability checks (callers authorize). The
     * resolved ledger account IDs are returned for apply so a code is never
     * resolved a second time. $assumeCreated ("kind\0sourceId" => target ID)
     * rewinds records this plan itself wrote to their pre-write state, to
     * verify that later drift is explained by the plan's own writes only.
     *
     * @param array<string,mixed> $batch
     * @param array<string,int> $assumeCreated
     * @return array{plan:array<string,mixed>,accounts:array<string,array{id:int,class:string}>}
     */
    private function buildPlan(int $spaceId, array $batch, string $cutoff,
        int $destinationCompanyId, string $mappingRevision, array $assumeCreated = [],
        string $binding = '', array $stage = []): array {
        $taxDependencies = $stage['taxDependencies'] ?? [];
        if ($destinationCompanyId > 0) {
            $c = $this->db->getQueryBuilder();
            $c->select('id')->from('lf_companies')
                ->where($c->expr()->eq('id',
                    $c->createNamedParameter($destinationCompanyId, IQueryBuilder::PARAM_INT)))
                ->andWhere($c->expr()->eq('space_id',
                    $c->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
            if ($c->executeQuery()->fetchOne() === false) {
                throw new DomainException('destination_company_not_found');
            }
        }
        $existing = $this->existing($spaceId, $batch, $stage['instanceId'] ?? null);
        $taxMismatch = $this->taxRevisionMismatches($taxDependencies, $existing);
        $inspection = $this->inspect($spaceId, $batch, $existing, $destinationCompanyId);
        $present = $this->presentTargets($spaceId, $existing);

        $reasonsBy = [];
        foreach ($inspection['issues'] as $issue) {
            $reasonsBy[$issue['kind'] . "\0" . $issue['sourceId']][] = $issue['reason'];
        }
        $rows = [];
        if (($batch['company'] ?? null) !== null) {
            $rows[] = ['company', $batch['company']];
        }
        foreach (['account' => 'accounts', 'contact' => 'contacts',
            'category' => 'categories', 'item' => 'items',
            'taxRule' => 'taxRules', 'bill' => 'bills',
            'salesInvoice' => 'salesInvoices', 'customField' => 'customFieldDefinitions',
            'customValue' => 'customFieldValues'] as $kind => $field) {
            foreach (($batch[$field] ?? []) as $row) {
                $rows[] = [$kind, $row];
            }
        }
        $missingRelation = ['parent_not_imported', 'account_not_found_or_incompatible',
            'parent_target_missing', 'bill_supplier_not_imported',
            'bill_tax_rule_not_imported', 'invoice_customer_not_imported',
            'invoice_tax_rule_not_imported', 'bill_category_not_imported',
            'invoice_category_not_imported', 'custom_field_entity_not_imported',
            'custom_field_definition_not_imported'];
        // Unknown validity, classification or precision needs an explicit
        // operator mapping (a completed export row); it is never inferred.
        // The same holds for a bill whose status or payment evidence is
        // missing, unknown, inconsistent or already paid: it is reviewed,
        // never settled by inference.
        $unavailable = ['currency_mismatch', 'unsupported_currency',
            'currency_scale_mismatch', 'tax_validity_unknown',
            'tax_classification_unknown', 'tax_precision_unknown',
            'tax_capability_unavailable', 'bill_status_unknown',
            'bill_payment_evidence_missing',
            'bill_payment_inconsistent', 'bill_quantity_unsupported',
            'bill_capability_unavailable', 'invoice_status_unknown',
            'invoice_payment_evidence_missing',
            'invoice_payment_inconsistent', 'invoice_quantity_unsupported',
            'invoice_capability_unavailable', 'custom_field_type_unsupported'];
        $records = [];
        $counts = ['mapped' => 0, 'create_candidate' => 0, 'conflict' => 0,
            'missing_relation' => 0, 'unavailable' => 0];
        $revisionBasis = [];
        foreach ($rows as [$kind, $row]) {
            $sourceId = $row['sourceId'];
            $prior = $existing[$kind][$sourceId] ?? null;
            $reasons = $reasonsBy[$kind . "\0" . $sourceId] ?? [];
            $targetId = $prior === null ? null : (int)$prior['target_id'];
            if ($prior !== null && !isset($present[$kind][$targetId])) {
                $reasons[] = 'mapped_target_missing';
            }
            if ($kind === 'company' && $targetId !== null && $destinationCompanyId > 0
                && $targetId !== $destinationCompanyId) {
                $reasons[] = 'foreign_destination_reference';
            }
            if ($kind === 'account' && $cutoff !== '' && $row['balanceAsOf'] > $cutoff) {
                $reasons[] = 'source_after_cutoff';
            }
            if ($kind === 'category' && ($row['parentSourceId'] ?? null) !== null) {
                $parentPrior = $existing['category'][$row['parentSourceId']] ?? null;
                if ($parentPrior !== null
                    && !isset($present['category'][(int)$parentPrior['target_id']])) {
                    $reasons[] = 'parent_target_missing';
                }
            }
            if ($prior === null && $taxMismatch !== [] && ($kind === 'bill' || $kind === 'salesInvoice')) {
                foreach ($row['lines'] as $docLine) {
                    if (array_intersect($docLine['taxRuleSourceIds'], $taxMismatch) !== []) {
                        $reasons[] = 'tax_rule_revision_mismatch';
                        break;
                    }
                }
            }
            $reasons = array_values(array_unique($reasons));
            sort($reasons);
            $state = match (true) {
                array_intersect($reasons, $missingRelation) !== [] => 'missing_relation',
                array_intersect($reasons, $unavailable) !== [] => 'unavailable',
                $reasons !== [] => 'conflict',
                $prior !== null => 'mapped',
                default => 'create_candidate',
            };
            ++$counts[$state];
            // A source company with no mapping and an explicitly selected
            // destination is never created by apply: show the skip up front.
            $selectedSkip = $kind === 'company' && $destinationCompanyId > 0
                && $prior === null && $state === 'create_candidate';
            $records[] = [
                'kind' => $kind, 'sourceId' => $sourceId, 'state' => $state,
                'contentHash' => self::rowHash($row),
                'destinationId' => $state === 'mapped' ? $targetId
                    : ($selectedSkip ? $destinationCompanyId : null),
                'disposition' => $selectedSkip ? 'skip_destination_company_selected' : null,
                'reasons' => $reasons,
                'preserveOnly' => $kind === 'account' ? ['balance_snapshot'] : [],
            ];
            if ($kind === 'bill' || $kind === 'salesInvoice') {
                // Source fields the export could not map stay visible per record.
                $records[array_key_last($records)]['unmappedFields'] = $row['unmappedFields'];
            }
            // The resolved ledger account is part of the confirmed revision: a
            // deleted-and-recreated account with the same code needs a new plan.
            $resolvedAccount = $kind === 'category' && $row['accountCode'] !== null
                ? ($inspection['_account_map'][$row['accountCode']]['id'] ?? null) : null;
            if (isset($assumeCreated[$kind . "\0" . $sourceId]) && $prior !== null
                && $targetId === $assumeCreated[$kind . "\0" . $sourceId]) {
                $revisionBasis[] = [$kind, $sourceId, null, null, 'create_candidate',
                    [], $resolvedAccount];
                continue;
            }
            $revisionBasis[] = [$kind, $sourceId, $targetId,
                $prior['payload_hash'] ?? null, $state, $reasons, $resolvedAccount];
        }
        sort($revisionBasis);
        $revision = hash('sha256', json_encode([$spaceId,
            $destinationCompanyId > 0 ? $destinationCompanyId : null, $revisionBasis],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        if ($mappingRevision !== '' && !hash_equals($revision, $mappingRevision)) {
            throw new DomainException('import_mapping_stale');
        }
        $companyId = $destinationCompanyId > 0 ? $destinationCompanyId : null;
        $plan = [
            'format' => 'librefinance.mapping-plan.v1',
            'source' => $batch['source'],
            'destination' => ['spaceId' => $spaceId, 'companyId' => $companyId],
            'cutoff' => $cutoff === '' ? null : $cutoff,
            'sourceHash' => $batch['digest'],
            'mappingRevision' => $revision,
            'planHash' => hash('sha256', json_encode($binding === '' ? [
                'librefinance.mapping-plan.v1', $spaceId, $companyId,
                $cutoff, $batch['digest'], $revision] : [
                'librefinance.mapping-plan.v1', $spaceId, $companyId,
                $cutoff, $batch['digest'], $revision, $binding], JSON_THROW_ON_ERROR)),
            'total' => count($records),
            'counts' => $counts,
            'records' => $records,
            'unavailableResources' => array_map(static fn(string $r): array => [
                'resource' => $r, 'state' => 'unavailable',
                'reason' => 'resource_not_supported_by_planner',
            ], ['journal_entries', 'documents', 'settlements', 'workforce',
                'fiscal_artifacts']),
            'ready' => $counts['conflict'] + $counts['missing_relation']
                + $counts['unavailable'] === 0,
            'writes' => false,
            'applyHandoff' => 'This plan applies nothing. Confirm the import step with '
                . 'the same previewHash (equal to sourceHash) and this exact planHash, '
                . 'destinationCompanyId and cutoff; the plan is recomputed and revalidated '
                . 'before any write, in bounded resumable batches.',
        ];
        return ['plan' => $plan, 'accounts' => $inspection['_account_map']];
    }

    /**
     * @param array<string,array<string,array<string,mixed>>> $existing
     * @return array<string,array<int,bool>>
     */
    private function presentTargets(int $spaceId, array $existing): array {
        $out = [];
        foreach (['company' => 'lf_companies', 'contact' => 'lf_contacts',
            'category' => 'lf_categories', 'account' => 'lf_accounts',
            'item' => 'lf_items', 'taxRule' => 'lfi_tax_rules',
            'bill' => 'lfi_invoices', 'salesInvoice' => 'lfi_invoices',
            'customField' => 'lf_custom_fields', 'customValue' => 'lf_custom_values'] as $kind => $table) {
            $out[$kind] = [];
            $ids = array_values(array_unique(array_map(static fn(array $r): int =>
                (int)$r['target_id'], $existing[$kind] ?? [])));
            if ($ids === []) {
                continue;
            }
            $q = $this->db->getQueryBuilder();
            $q->select('id')->from($table)
                ->where($q->expr()->eq('space_id',
                    $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('id',
                    $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
            foreach ($q->executeQuery()->fetchAllAssociative() as $r) {
                $out[$kind][(int)$r['id']] = true;
            }
        }
        return $out;
    }

    /** @return array<string,mixed> */
    public function apply(int $spaceId, string $exportJson, string $previewHash, bool $confirmed,
        string $planHash = '', int $destinationCompanyId = 0, string $cutoff = '',
        int $limit = 0, int $offset = 0, string $binding = ''): array {
        return $this->applyInternal($spaceId, $exportJson, $previewHash, $confirmed, $planHash,
            $destinationCompanyId, $cutoff, $limit, $offset, $binding, []);
    }

    /**
     * Dedicated entry of the staged application (verified source instance and
     * captured tax dependencies); the public apply signature is unchanged.
     *
     * @param array{instanceId:string,taxDependencies:list<array<string,mixed>>} $stage
     * @return array<string,mixed>
     */
    public function stagedApply(int $spaceId, string $exportJson, string $previewHash,
        string $planHash, string $cutoff, int $limit, string $binding, array $stage,
        ?\Closure $beforeCommit = null): array {
        self::validateStage($binding, $stage);
        return $this->applyInternal($spaceId, $exportJson, $previewHash, true, $planHash, 0,
            $cutoff, $limit, 0, $binding, $stage, $beforeCommit);
    }

    /**
     * Resolve the exact destination document and accounts of a verified staged
     * source-payment history group. Read-only. Document and accounts are found
     * only through lfm_records of the same source system, company and verified
     * instance (kind bill/salesInvoice/account); a missing, legacy (NULL
     * instance) or foreign mapping fails closed. Account currency and native
     * currency precision must equal each row; nothing is guessed. With
     * $documentRequired false only the accounts are resolved (pre-flight before
     * the document exists).
     *
     * @param array{system:string,companyId:string,instanceId:string} $source
     * @param list<array<string,mixed>> $rows rows carrying accountSourceId
     * @return array{invoiceId:int,rows:list<array<string,mixed>>}
     */
    public function stagedHistoryTargets(int $spaceId, array $source, string $docKind,
        string $docSourceId, array $rows, bool $documentRequired): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'imports.apply');
        if (!in_array($docKind, ['bill', 'salesInvoice'], true) || $rows === []
            || !self::identifier($docSourceId, 128)) {
            throw new DomainException('historical_payment_invalid');
        }
        $batch = ['source' => ['system' => $source['system'], 'companyId' => $source['companyId']]];
        $lookup = function (string $kind, array $ids) use ($spaceId, $source, $batch): array {
            $q = $this->db->getQueryBuilder();
            $q->select('source_record_id', 'target_id', 'source_instance_id')->from('lfm_records')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('source_system', $q->createNamedParameter($source['system'])))
                ->andWhere($q->expr()->eq('source_company_id', $q->createNamedParameter($source['companyId'])))
                ->andWhere($q->expr()->eq('record_kind', $q->createNamedParameter($kind)))
                ->andWhere($q->expr()->in('source_record_id',
                    $q->createNamedParameter($ids, IQueryBuilder::PARAM_STR_ARRAY)));
            $found = [];
            foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                $found[$row['source_record_id']] = $row;
            }
            $this->assertOriginsProven($spaceId, $batch, [$found], $source['instanceId']);
            return $found;
        };
        $accountIds = array_values(array_unique(array_column($rows, 'accountSourceId')));
        $accounts = $lookup('account', $accountIds);
        if (count($accounts) !== count($accountIds)) {
            throw new DomainException('historical_payment_account_unmapped');
        }
        $categorySourceIds = array_values(array_unique(array_filter(array_column($rows, 'categorySourceId'),
            static fn($v): bool => is_string($v))));
        // A payment's cash-basis category is optional: an unmapped or unproven one only leaves its journal
        // unposted (the lookup and its origin proof are read-only, so a refusal here writes nothing).
        $categories = [];
        if ($categorySourceIds !== []) {
            try {
                $categories = $lookup('category', $categorySourceIds);
            } catch (DomainException $e) {
                if (!in_array($e->getMessage(), ['source_binding_required', 'source_binding_conflict',
                    'source_origin_unproven'], true)) {
                    throw $e;
                }
            }
        }
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'currency')->from('lf_accounts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('id', $q->createNamedParameter(
                array_values(array_map(static fn(array $a): int => (int)$a['target_id'], $accounts)),
                IQueryBuilder::PARAM_INT_ARRAY)));
        $currencies = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $currencies[(int)$row['id']] = (string)$row['currency'];
        }
        $out = [];
        foreach ($rows as $row) {
            $accountId = (int)$accounts[$row['accountSourceId']]['target_id'];
            $precision = \OCA\LibreFinance\Domain\Currency\CurrencyMetadata::readMetadata(
                (string)$row['currency'])['currencyPrecision'];
            if (($currencies[$accountId] ?? null) !== $row['currency'] || $precision === null
                || $precision !== $row['scale']) {
                throw new DomainException('historical_payment_currency_mismatch');
            }
            $category = $row['categorySourceId'] ?? null;
            unset($row['accountSourceId'], $row['categorySourceId']);
            $row['categoryId'] = is_string($category) && isset($categories[$category])
                ? (int)$categories[$category]['target_id'] : null;
            $row['categoryUnmapped'] = is_string($category) && !isset($categories[$category]);
            $out[] = $row + ['accountId' => $accountId];
        }
        $invoiceId = 0;
        if ($documentRequired) {
            $document = $lookup($docKind, [$docSourceId])[$docSourceId] ?? null;
            if ($document === null) {
                throw new DomainException('historical_payment_document_unmapped');
            }
            $invoiceId = (int)$document['target_id'];
            $q = $this->db->getQueryBuilder();
            $q->select('kind')->from('lfi_invoices')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)));
            if ($q->executeQuery()->fetchOne() !== ($docKind === 'bill' ? 'bill' : 'invoice')) {
                throw new DomainException('historical_payment_document_unmapped');
            }
        }
        return ['invoiceId' => $invoiceId, 'rows' => $out];
    }

    /** @return array<string,mixed> */
    private function applyInternal(int $spaceId, string $exportJson, string $previewHash,
        bool $confirmed, string $planHash, int $destinationCompanyId, string $cutoff,
        int $limit, int $offset, string $binding, array $stage, ?\Closure $beforeCommit = null): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'imports.apply');
        if (!$confirmed) {
            throw new DomainException('import_confirmation_required');
        }
        self::validateBinding($binding);
        if ($planHash === '' && ($destinationCompanyId !== 0 || $cutoff !== ''
            || $limit !== 0 || $offset !== 0 || $binding !== '')) {
            // Plan options are meaningless (and dangerous to ignore) without the plan.
            throw new DomainException('invalid_import_plan_binding');
        }
        $batch = $this->parse($exportJson);
        if (!preg_match('/^[0-9a-f]{64}$/', $previewHash)
            || !hash_equals($batch['digest'], $previewHash)) {
            throw new DomainException('import_preview_changed');
        }
        if ($planHash !== '') {
            return $this->applyPlanned($spaceId, $exportJson, $batch, $planHash,
                $destinationCompanyId, $cutoff, $limit === 0 ? self::DEFAULT_BATCH : $limit,
                $offset, $binding, $stage, $beforeCommit);
        }
        if (($batch['bills'] ?? []) !== [] || ($batch['salesInvoices'] ?? []) !== []
            || ($batch['customFieldDefinitions'] ?? []) !== []
            || ($batch['customFieldValues'] ?? []) !== []) {
            // Commercial evidence is applied only in confirmed, bounded,
            // plan-bound batches, never as one unbound whole-batch write.
            throw new DomainException('invalid_import_plan_binding');
        }

        $this->db->beginTransaction();
        try {
            $existing = $this->existing($spaceId, $batch);
            $inspection = $this->inspect($spaceId, $batch, $existing);
            if ($inspection['issues'] !== []) {
                throw new DomainException('import_conflict');
            }

            $created = 0;
            $skipped = 0;
            if (($batch['company'] ?? null) !== null) {
                $row = $batch['company'];
                if (isset($existing['company'][$row['sourceId']])) {
                    ++$skipped;
                } else {
                    $target = $this->finance->importCompany($spaceId, self::MODULE,
                        $row['legalName'], $row['country'], $row['taxId'],
                        $row['tradeName'], $row['municipalRegistration'],
                        $row['stateRegistration']);
                    $this->record($spaceId, $batch, 'company', $row, (int)$target['id']);
                    ++$created;
                }
            }
            // A source bank balance is retained as a snapshot only. It is NOT
            // a posting and cannot become a second opening balance when the
            // transaction history is imported in a later migration stage.
            foreach (($batch['accounts'] ?? []) as $row) {
                $prior = $existing['account'][$row['sourceId']] ?? null;
                if ($prior !== null) {
                    ++$skipped;
                    continue;
                }
                $target = $this->finance->importLiquidAccount($spaceId, self::MODULE,
                    $row['code'], $row['name'], $row['currency'], $row['enabled']);
                $id = (int)$target['id'];
                $digits = $row['number'] === null ? ''
                    : (string)preg_replace('/[^0-9]/', '', $row['number']);
                $this->insert('lfm_liquid_origins', [
                    'space_id' => $spaceId,
                    'target_account_id' => $id,
                    'kind' => $row['kind'],
                    'bank_name' => $row['bankName'],
                    'account_number_cipher' => $row['number'] === null
                        ? null : $this->crypto->encrypt($row['number']),
                    'number_last4' => $digits === '' ? null : substr($digits, -4),
                    'currency' => $row['currency'],
                    'opening_balance_minor' => $row['openingBalanceMinor'],
                    'current_balance_minor' => $row['currentBalanceMinor'],
                    'balance_as_of' => $row['balanceAsOf'],
                    'created_at' => time(),
                ]);
                $this->record($spaceId, $batch, 'account', $row, $id);
                ++$created;
            }
            $mapCategories = [];
            foreach ($existing['category'] as $sourceId => $prior) {
                $mapCategories[$sourceId] = (int)$prior['target_id'];
            }

            // Import contacts first, each target and mapping within ONE
            // database transaction. Nested Nextcloud transactions are safe
            // with the supported DBAL backends, tested by rollback cases.
            foreach ($batch['contacts'] as $row) {
                $prior = $existing['contact'][$row['sourceId']] ?? null;
                if ($prior !== null) {
                    ++$skipped;
                    continue;
                }
                $target = $this->finance->importContact($spaceId, self::MODULE,
                    $row['name'], $row['kind'], $row['email'], $row['taxId'],
                    $row['profile'] ?? [], ($row['active'] ?? true) !== false);
                $this->record($spaceId, $batch, 'contact', $row, (int)$target['id']);
                ++$created;
            }

            // Parents may precede children, follow them, or belong to an
            // earlier batch of the SAME source company and financial space.
            $pending = [];
            foreach ($batch['categories'] as $row) {
                if (isset($existing['category'][$row['sourceId']])) {
                    ++$skipped;
                } else {
                    $pending[$row['sourceId']] = $row;
                }
            }
            $accounts = $inspection['_account_map'];
            while ($pending !== []) {
                $advanced = false;
                foreach ($pending as $sourceId => $row) {
                    $parentSourceId = $row['parentSourceId'];
                    if ($parentSourceId !== null && !isset($mapCategories[$parentSourceId])) {
                        continue;
                    }
                    $parentId = $parentSourceId !== null ? $mapCategories[$parentSourceId] : null;
                    $accountId = $row['accountCode'] !== null
                        ? $accounts[$row['accountCode']]['id'] : null;
                    $target = $this->finance->importCategory($spaceId, self::MODULE,
                        $row['code'], $row['name'], $row['kind'], $parentId, $accountId,
                        ($row['active'] ?? true) !== false, $row['color'] ?? null);
                    $mapCategories[$sourceId] = (int)$target['id'];
                    $this->record($spaceId, $batch, 'category', $row, (int)$target['id']);
                    unset($pending[$sourceId]);
                    ++$created;
                    $advanced = true;
                }
                if (!$advanced) {
                    throw new DomainException('import_unresolved_parent');
                }
            }

            foreach (['item' => 'items', 'taxRule' => 'taxRules'] as $kind => $field) {
                foreach (($batch[$field] ?? []) as $row) {
                    if (isset($existing[$kind][$row['sourceId']])) {
                        ++$skipped;
                        continue;
                    }
                    // Destination write and origin mapping share this transaction.
                    $id = $kind === 'item' ? $this->createItemRow($spaceId, $row)
                        : $this->createTaxRuleRow($spaceId, $row);
                    $this->record($spaceId, $batch, $kind, $row, $id);
                    ++$created;
                }
            }

            $this->insert('lfm_audit', [
                'space_id' => $spaceId,
                'source_system' => $batch['source']['system'],
                'source_company_id' => $batch['source']['companyId'],
                'batch_hash' => $batch['digest'],
                'created_count' => $created,
                'skipped_count' => $skipped,
                'actor_uid' => $this->actor(),
                'occurred_at' => time(),
            ]);
            $this->db->commit();
            return [
                'created' => $created, 'skipped' => $skipped,
                'total' => count($batch['contacts']) + count($batch['categories'])
                    + count($batch['accounts'] ?? []) + count($batch['items'] ?? [])
                    + count($batch['taxRules'] ?? [])
                    + (($batch['company'] ?? null) === null ? 0 : 1),
                'sourceSystem' => $batch['source']['system'],
                'previewHash' => $batch['digest'],
                'complete' => true,
            ];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            if ($e instanceof \OCP\DB\Exception) {
                $reason = $e->getReason();
                if (in_array($reason, [
                    \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION,
                    \OCP\DB\Exception::REASON_DEADLOCK,
                    \OCP\DB\Exception::REASON_LOCK_WAIT_TIMEOUT,
                ], true)) {
                    throw new DomainException('import_conflict', previous: $e);
                }
                if ($this->db->getDatabaseProvider() === IDBConnection::PLATFORM_SQLITE
                    && $reason === \OCP\DB\Exception::REASON_DRIVER
                    && (str_contains(strtolower($e->getMessage()), 'database is locked')
                        || str_contains(strtolower($e->getMessage()), 'database is busy'))) {
                    throw new DomainException('import_concurrent_change', previous: $e);
                }
            }
            throw $e;
        }
    }

    /**
     * Plan-bound, bounded and resumable apply. The plan is recomputed inside the
     * batch transaction; a batch writes only through the existing domain import
     * operations plus the durable source mapping, and never creates journals,
     * postings or implicit accounts. Identity is the unique source mapping, so a
     * retry, an interrupted run or a concurrent replay cannot duplicate a record
     * and nothing is ever deleted.
     *
     * Guarantee: each batch is validated against the confirmed plan at its start
     * and every record it writes is re-checked against that plan; unique source
     * identity prevents duplicates. A mapping committed by another import
     * outside this batch's write set after validation is NOT isolated through
     * commit; it is detected as import_mapping_stale on the next request and
     * never rolled back or deleted.
     *
     * @param array<string,mixed> $batch
     * @return array<string,mixed>
     */
    private function applyPlanned(int $spaceId, string $exportJson, array $batch,
        string $planHash, int $destinationCompanyId, string $cutoff, int $limit,
        int $offset, string $binding = '', array $stage = [], ?\Closure $beforeCommit = null): array {
        $instanceId = $stage['instanceId'] ?? null;
        if (preg_match('/^[0-9a-f]{64}$/D', $planHash) !== 1 || $destinationCompanyId < 0
            || $limit < 1 || $limit > self::MAX_BATCH || $offset < 0) {
            throw new DomainException('invalid_import_plan_binding');
        }
        $this->validatePlanOptions($cutoff, $destinationCompanyId, '', '');
        $this->db->beginTransaction();
        try {
            $built = $this->buildPlan($spaceId, $batch, $cutoff, $destinationCompanyId, '',
                [], $binding, $stage);
            $plan = $built['plan'];
            // Validated ledger account IDs; codes are never resolved again.
            $accounts = $built['accounts'];
            $evidence = self::evidenceKey($planHash, $batch['digest'],
                $destinationCompanyId, $cutoff);
            if (!hash_equals($plan['planHash'], $planHash)) {
                // After a committed batch the destination states legitimately
                // move from create_candidate to mapped. Rewind ONLY the records
                // this exact plan wrote (per-record audit evidence); any other
                // drift leaves the hash different and the plan stale.
                $writes = $this->planWrites($spaceId, $batch, $planHash);
                if ($writes === [] || !hash_equals($this->buildPlan($spaceId, $batch,
                    $cutoff, $destinationCompanyId, '', $writes, $binding, $stage)['plan']['planHash'],
                    $planHash)) {
                    throw new DomainException('import_mapping_stale');
                }
            }
            if ($plan['ready'] !== true) {
                throw new DomainException('import_conflict');
            }
            $planRecords = [];
            foreach ($plan['records'] as $planRecord) {
                $planRecords[$planRecord['kind'] . "\0" . $planRecord['sourceId']] = $planRecord;
            }
            $order = $this->applyOrder($batch);
            $total = count($order);
            $existing = $this->existing($spaceId, $batch, $instanceId);
            // The offset may not skip records: everything before it must already
            // be covered (mapped, or the explicitly selected destination company).
            $covered = 0;
            foreach ($order as [$coveredKind, $coveredRow]) {
                if (!isset($existing[$coveredKind][$coveredRow['sourceId']])
                    && !($coveredKind === 'company' && $destinationCompanyId > 0)) {
                    break;
                }
                ++$covered;
            }
            if ($offset > $covered) {
                throw new DomainException('invalid_import_plan_binding');
            }
            // Records before the offset are trusted only after the same
            // plan-state, destination and payload checks as the slice.
            foreach (array_slice($order, 0, $offset) as [$prefixKind, $prefixRow]) {
                if (self::planMismatch($planRecords, $existing, $prefixKind, $prefixRow)) {
                    throw new DomainException('import_conflict');
                }
            }
            $categoryIds = [];
            foreach ($existing['category'] as $sourceId => $prior) {
                $categoryIds[$sourceId] = (int)$prior['target_id'];
            }
            $items = [];
            $created = 0;
            $replayed = 0;
            $skipped = 0;
            foreach (array_slice($order, $offset, $limit) as [$kind, $row]) {
                $sourceId = $row['sourceId'];
                $prior = $existing[$kind][$sourceId] ?? null;
                if (self::planMismatch($planRecords, $existing, $kind, $row)) {
                    // A mapping changed between plan validation and this write.
                    throw new DomainException('import_conflict');
                }
                if ($prior !== null) {
                    ++$replayed;
                    $item = ['kind' => $kind, 'sourceId' => $sourceId,
                        'destinationId' => (int)$prior['target_id'],
                        'result' => 'replayed', 'reason' => 'source_mapping_exists'];
                    if (in_array($kind, ['bill', 'salesInvoice'], true) && isset($row['notes'])
                        && $this->fillMissingNotes($spaceId, (int)$prior['target_id'], (string)$row['notes'])) {
                        $item['notesFilled'] = true;
                    }
                    if ($kind === 'contact' && isset($row['profile']['billingAddress'])
                        && $this->fillMissingBillingAddress($spaceId, (int)$prior['target_id'],
                            $row['profile']['billingAddress'])) {
                        $item['addressFilled'] = true;
                    }
                    $items[] = $item;
                    continue;
                }
                if ($kind === 'company' && $destinationCompanyId > 0) {
                    // The destination company was chosen explicitly: no second
                    // company is created and no mapping is invented.
                    ++$skipped;
                    $items[] = ['kind' => $kind, 'sourceId' => $sourceId,
                        'destinationId' => null, 'result' => 'skipped',
                        'reason' => 'destination_company_selected'];
                    continue;
                }
                if ($kind === 'company') {
                    $target = $this->finance->importCompany($spaceId, self::MODULE,
                        $row['legalName'], $row['country'], $row['taxId'],
                        $row['tradeName'], $row['municipalRegistration'],
                        $row['stateRegistration']);
                    $id = (int)$target['id'];
                } elseif ($kind === 'account') {
                    $id = $this->createAccountRow($spaceId, $row);
                } elseif ($kind === 'contact') {
                    $target = $this->finance->importContact($spaceId, self::MODULE,
                        $row['name'], $row['kind'], $row['email'], $row['taxId'],
                        $row['profile'] ?? [], ($row['active'] ?? true) !== false);
                    $id = (int)$target['id'];
                } elseif ($kind === 'item') {
                    $id = $this->createItemRow($spaceId, $row);
                } elseif ($kind === 'taxRule') {
                    $id = $this->createTaxRuleRow($spaceId, $row);
                } elseif ($kind === 'bill') {
                    $id = $this->createBillRow($spaceId, $batch, $row, $existing);
                } elseif ($kind === 'salesInvoice') {
                    $id = $this->createSalesInvoiceRow($spaceId, $batch, $row, $existing);
                } elseif ($kind === 'customField') {
                    $id = $this->createCustomFieldRow($spaceId, $row);
                } elseif ($kind === 'customValue') {
                    $id = $this->createCustomValueRow($spaceId, $row, $existing);
                } else {
                    $parentSourceId = $row['parentSourceId'];
                    $parentId = null;
                    if ($parentSourceId !== null) {
                        $parentId = $categoryIds[$parentSourceId] ?? null;
                        if ($parentId === null) {
                            throw new DomainException('import_unresolved_parent');
                        }
                    }
                    $accountId = $row['accountCode'] !== null
                        ? $accounts[$row['accountCode']]['id'] : null;
                    $target = $this->finance->importCategory($spaceId, self::MODULE,
                        $row['code'], $row['name'], $row['kind'], $parentId, $accountId,
                        ($row['active'] ?? true) !== false, $row['color'] ?? null);
                    $id = (int)$target['id'];
                    $categoryIds[$sourceId] = $id;
                }
                $this->record($spaceId, $batch, $kind, $row, $id, $instanceId);
                // Per-record evidence: exactly which mappings this plan wrote.
                $this->insert('lfm_audit', [
                    'space_id' => $spaceId,
                    'source_system' => $batch['source']['system'],
                    'source_company_id' => $batch['source']['companyId'],
                    'batch_hash' => self::recordEvidenceKey($planHash, $kind, $sourceId, $id),
                    // Non-counting marker: the batch summary accounts for it once.
                    'created_count' => 0,
                    'skipped_count' => 0,
                    'actor_uid' => $this->actor(),
                    'occurred_at' => time(),
                ]);
                ++$created;
                $items[] = ['kind' => $kind, 'sourceId' => $sourceId,
                    'destinationId' => $id, 'result' => 'created', 'reason' => null];
            }
            $next = $offset + count($items);
            $complete = $next >= $total;
            // The plan hash is the durable, per-batch replay evidence.
            $this->insert('lfm_audit', [
                'space_id' => $spaceId,
                'source_system' => $batch['source']['system'],
                'source_company_id' => $batch['source']['companyId'],
                'batch_hash' => $evidence,
                'created_count' => $created,
                'skipped_count' => $replayed + $skipped,
                'actor_uid' => $this->actor(),
                'occurred_at' => time(),
            ]);
            // Dependent writes of the same staged page (source payment history) run inside
            // this transaction, so a refusal or failure leaves neither the documents nor
            // their history committed.
            $dependent = $beforeCommit !== null ? $beforeCommit() : [];
            $this->db->commit();
            $result = $dependent + [
                'created' => $created, 'skipped' => $skipped, 'replayed' => $replayed,
                'total' => $total, 'sourceSystem' => $batch['source']['system'],
                'previewHash' => $batch['digest'], 'complete' => $complete,
                'planHash' => $planHash, 'offset' => $offset, 'items' => $items,
            ];
            if (!$complete) {
                // Omitted once complete: there is no further offset to resume.
                $result['nextOffset'] = $next;
            }
            return $result;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $this->translate($e);
        }
    }

    /**
     * True when the live mapping of a record no longer matches the validated plan.
     *
     * @param array<string,array<string,mixed>> $planRecords
     * @param array<string,array<string,array<string,mixed>>> $existing
     * @param array<string,mixed> $row
     */
    private static function planMismatch(array $planRecords, array $existing,
        string $kind, array $row): bool {
        $sourceId = $row['sourceId'];
        $prior = $existing[$kind][$sourceId] ?? null;
        $planRecord = $planRecords[$kind . "\0" . $sourceId] ?? null;
        if ($planRecord === null) {
            return true;
        }
        if ($prior === null) {
            return $planRecord['state'] !== 'create_candidate';
        }
        return $planRecord['state'] !== 'mapped'
            || $planRecord['destinationId'] !== (int)$prior['target_id']
            || !self::sameRow($prior['payload_hash'], $row);
    }

    /** Parents always precede children; the order is a pure function of the source. */
    private function applyOrder(array $batch): array {
        $order = [];
        if (($batch['company'] ?? null) !== null) {
            $order[] = ['company', $batch['company']];
        }
        foreach (($batch['accounts'] ?? []) as $row) {
            $order[] = ['account', $row];
        }
        foreach ($batch['contacts'] as $row) {
            $order[] = ['contact', $row];
        }
        $pending = [];
        foreach ($batch['categories'] as $row) {
            $pending[$row['sourceId']] = $row;
        }
        while ($pending !== []) {
            $advanced = false;
            foreach ($pending as $sourceId => $row) {
                $parent = $row['parentSourceId'];
                if ($parent !== null && isset($pending[$parent])) {
                    continue;
                }
                $order[] = ['category', $row];
                unset($pending[$sourceId]);
                $advanced = true;
            }
            if (!$advanced) {
                throw new DomainException('import_unresolved_parent');
            }
        }
        foreach (($batch['items'] ?? []) as $row) {
            $order[] = ['item', $row];
        }
        foreach (($batch['taxRules'] ?? []) as $row) {
            $order[] = ['taxRule', $row];
        }
        foreach (($batch['bills'] ?? []) as $row) {
            $order[] = ['bill', $row];
        }
        foreach (($batch['salesInvoices'] ?? []) as $row) {
            $order[] = ['salesInvoice', $row];
        }
        // Definitions precede values; both follow the entities they reference.
        foreach (($batch['customFieldDefinitions'] ?? []) as $row) {
            $order[] = ['customField', $row];
        }
        foreach (($batch['customFieldValues'] ?? []) as $row) {
            $order[] = ['customValue', $row];
        }
        return $order;
    }

    /**
     * Historical purchase bill through the native invoicing and obligation
     * services. Supplier and tax rules resolve ONLY through durable source
     * mappings; the bill, its payable, origin identity and status evidence are
     * written in the batch transaction. No payment, journal or fiscal document.
     *
     * @param array<string,mixed> $batch
     * @param array<string,mixed> $row
     * @param array<string,array<string,array<string,mixed>>> $existing
     */
    private function createBillRow(int $spaceId, array $batch, array $row, array $existing): int {
        $supplier = $existing['contact'][$row['supplierSourceId']] ?? null;
        $lines = self::nativeBillLines($row, $existing);
        $category = isset($row['categorySourceId'])
            ? ($existing['category'][$row['categorySourceId']] ?? null) : null;
        if ($supplier === null || $lines === null
            || (isset($row['categorySourceId']) && $category === null)) {
            throw new DomainException('import_conflict');
        }
        $target = $this->finance->importBill($spaceId, self::MODULE, $row['number'],
            (int)$supplier['target_id'], $row['issueOn'], $row['dueOn'], $lines,
            $row['country'], $row['region'], $batch['source']['system'],
            $batch['source']['companyId'], $row['sourceId'], $row['status'],
            $row['reference'], ['subtotalMinor' => $row['subtotalMinor'],
                'taxMinor' => $row['taxMinor'], 'totalMinor' => $row['totalMinor'],
                'withheldMinor' => $row['withheldMinor'] ?? null],
            (int)$row['paidMinor'], self::sourceEvidence($row),
            $category === null ? null : (int)$category['target_id']);
        return (int)$target['id'];
    }

    /**
     * The notes of a document imported before its source sent them: written once, only while the stored
     * notes are empty (never overwritten), on the document of this workspace that the mapping points at.
     */
    private function fillMissingNotes(int $spaceId, int $documentId, string $notes): bool {
        $q = $this->db->getQueryBuilder();
        return $q->update('lfi_bill_origins')
            ->set('source_notes', $q->createNamedParameter($notes))
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('invoice_id', $q->createNamedParameter($documentId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->isNull('source_notes'))
            ->executeStatement() === 1;
    }

    /**
     * Original document evidence of a bill or invoice row; absent fields are null.
     *
     * @param array<string,mixed> $row
     * @return array{number:?string,notes:?string,orderReference:?string,deletedAt:?string}
     */
    private static function sourceEvidence(array $row): array {
        return ['number' => $row['sourceNumber'] ?? null, 'notes' => $row['notes'] ?? null,
            'orderReference' => $row['orderReference'] ?? null, 'deletedAt' => $row['sourceDeletedAt'] ?? null];
    }

    /**
     * Historical sales invoice through the native invoicing and obligation
     * services. The customer and tax rules resolve ONLY through durable source
     * mappings. The receivable carries only the evidenced outstanding amount;
     * no payment, allocation, journal, fiscal document or outbound collection.
     *
     * @param array<string,mixed> $batch
     * @param array<string,mixed> $row
     * @param array<string,array<string,array<string,mixed>>> $existing
     */
    private function createSalesInvoiceRow(int $spaceId, array $batch, array $row,
        array $existing): int {
        $customer = $existing['contact'][$row['customerSourceId']] ?? null;
        $lines = self::nativeBillLines($row, $existing);
        $category = isset($row['categorySourceId'])
            ? ($existing['category'][$row['categorySourceId']] ?? null) : null;
        if ($customer === null || $lines === null
            || (isset($row['categorySourceId']) && $category === null)) {
            throw new DomainException('import_conflict');
        }
        $target = $this->finance->importSalesInvoice($spaceId, self::MODULE, $row['number'],
            (int)$customer['target_id'], $row['issueOn'], $row['dueOn'], $lines,
            $row['country'], $row['region'], $batch['source']['system'],
            $batch['source']['companyId'], $row['sourceId'], $row['status'],
            $row['reference'], ['subtotalMinor' => $row['subtotalMinor'],
                'taxMinor' => $row['taxMinor'], 'totalMinor' => $row['totalMinor'],
                'withheldMinor' => $row['withheldMinor'] ?? null],
            (int)$row['paidMinor'], self::sourceEvidence($row),
            $category === null ? null : (int)$category['target_id']);
        return (int)$target['id'];
    }

    /**
     * Native line contract from mapped tax rules, or null when a relation or an
     * integer quantity is missing (the preview reports it; nothing is guessed).
     *
     * @param array<string,mixed> $row
     * @param array<string,array<string,array<string,mixed>>> $existing
     * @return list<array<string,mixed>>|null
     */
    private static function nativeBillLines(array $row, array $existing): ?array {
        $lines = [];
        foreach ($row['lines'] as $line) {
            if (!is_int($line['quantity'])) {
                return null;
            }
            $taxIds = [];
            foreach ($line['taxRuleSourceIds'] as $taxSourceId) {
                $tax = $existing['taxRule'][$taxSourceId] ?? null;
                if ($tax === null) {
                    return null;
                }
                $taxIds[] = (int)$tax['target_id'];
            }
            $lines[] = ['description' => $line['description'],
                'quantity' => $line['quantity'],
                'unitPriceMinor' => $line['unitPriceMinor'],
                'discountMinor' => $line['discountMinor'], 'taxRuleIds' => $taxIds]
                + (isset($line['recordedWithholdings']) ? ['recordedWithholdings' => $line['recordedWithholdings']] : []);
        }
        return $lines;
    }

    /**
     * Evidence rules shared by historical purchases and sales. A fully paid
     * document requires exact positive total evidence, not a new settlement.
     * Unknown, missing or contradictory evidence remains in review.
     *
     * @param array<string,mixed> $row
     * @return list<string>
     */
    private static function billStatusReasons(array $row): array {
        $paid = $row['paidMinor'];
        $total = $row['totalMinor'];
        return match ($row['status']) {
            'open' => $paid === null ? ['bill_payment_evidence_missing']
                : ($paid === 0 ? [] : ['bill_payment_inconsistent']),
            'partial' => $paid === null ? ['bill_payment_evidence_missing']
                : ($paid > 0 && $paid < $total ? [] : ['bill_payment_inconsistent']),
            'paid' => $paid === null ? ['bill_payment_evidence_missing']
                : ($total > 0 && $paid === $total ? [] : ['bill_payment_inconsistent']),
            // Kept as a native draft, or issued and cancelled natively: never with payment evidence.
            'draft', 'cancelled' => $paid === null ? ['bill_payment_evidence_missing']
                : ($total > 0 && $paid === 0 ? [] : ['bill_payment_inconsistent']),
            default => ['bill_status_unknown'],
        };
    }

    /**
     * Definition through the native Field Studio rules. An existing definition with the
     * same entity kind and key is adopted ONLY when its type, options and required flag
     * are identical; any difference is a conflict and nothing is overwritten.
     *
     * @param array<string,mixed> $row
     */
    private function createCustomFieldRow(int $spaceId, array $row): int {
        foreach ($this->finance->importCustomFieldDefinitions($spaceId, self::MODULE,
            $row['entityKind']) as $definition) {
            if ($definition['key'] !== $row['key']) {
                continue;
            }
            if (!self::sameDefinition($definition, $row)) {
                throw new DomainException('import_conflict');
            }
            return (int)$definition['id'];
        }
        if ($row['required']
            && $this->finance->importCustomFieldEntities($spaceId, self::MODULE, $row['entityKind']) !== []) {
            // Re-checked at write time: a required field would invalidate existing entities.
            throw new DomainException('import_conflict');
        }
        $target = $this->finance->importCustomField($spaceId, self::MODULE, $row['key'],
            $row['label'], $row['type'], $row['required'], $row['options'], $row['entityKind']);
        return (int)$target['id'];
    }

    /**
     * Typed value of a mapped entity and a mapped definition. An existing different
     * value is a conflict (never overwritten); an identical one is adopted.
     *
     * @param array<string,mixed> $row
     * @param array<string,array<string,array<string,mixed>>> $existing
     */
    private function createCustomValueRow(int $spaceId, array $row, array $existing): int {
        $entity = $existing[self::CUSTOM_ENTITIES[$row['entityKind']]][$row['entitySourceId']] ?? null;
        $definition = $existing['customField'][$row['definitionSourceId']] ?? null;
        if ($entity === null || $definition === null) {
            throw new DomainException('import_conflict');
        }
        return $this->finance->importCustomValue($spaceId, self::MODULE, $row['entityKind'],
            (int)$entity['target_id'], (int)$definition['target_id'], $row['value']);
    }

    /**
     * @param array<string,mixed> $definition Destination definition
     * @param array<string,mixed> $row Incoming definition
     */
    private static function sameDefinition(array $definition, array $row): bool {
        return $definition['active'] === true && $definition['type'] === $row['type']
            && $definition['required'] === $row['required']
            && $definition['options'] === $row['options'];
    }

    /** Item through the canonical catalog rules; exact minor-unit prices, no inference. */
    private function createItemRow(int $spaceId, array $row): int {
        $target = $this->finance->importItem($spaceId, self::MODULE, $row['sku'],
            $row['name'], $row['kind'], $row['unitPriceMinor'], $row['description'],
            $row['enabled'], [
                'unit_code' => $row['unitCode'], 'unit_label' => $row['unitLabel'],
                'sale_price_minor' => $row['salePriceMinor'],
                'purchase_price_minor' => $row['purchasePriceMinor'],
            ]);
        return (int)$target['id'];
    }

    /** Dated tax-rule revision through the canonical tax service; snapshots untouched. */
    private function createTaxRuleRow(int $spaceId, array $row): int {
        $target = $this->finance->importTaxRule($spaceId, self::MODULE, $row['code'],
            $row['label'], $row['country'], $row['kind'], $row['rateBps'],
            $row['inclusive'], $row['validFrom'], $row['validThrough'], $row['region'],
            $row['sourceRef']);
        return (int)$target['id'];
    }

    /** Replay evidence is bound to the plan, the exact source and its destination options. */
    private static function evidenceKey(string $planHash, string $sourceHash,
        int $destinationCompanyId, string $cutoff): string {
        return hash('sha256', json_encode(['librefinance.import-batch.v1', $planHash,
            $sourceHash, $destinationCompanyId, $cutoff], JSON_THROW_ON_ERROR));
    }

    private static function recordEvidenceKey(string $planHash, string $kind,
        string $sourceId, int $targetId): string {
        return hash('sha256', json_encode(['librefinance.import-record.v1', $planHash,
            $kind, $sourceId, $targetId], JSON_THROW_ON_ERROR));
    }

    /**
     * Mappings that audit evidence proves this exact plan wrote and that still
     * point at the same live target.
     *
     * @param array<string,mixed> $batch
     * @return array<string,int> "kind\0sourceId" => target ID
     */
    private function planWrites(int $spaceId, array $batch, string $planHash): array {
        $existing = $this->existing($spaceId, $batch);
        $candidates = [];
        foreach ($existing as $kind => $rows) {
            foreach ($rows as $sourceId => $prior) {
                $candidates[self::recordEvidenceKey($planHash, $kind, (string)$sourceId,
                    (int)$prior['target_id'])] = [$kind . "\0" . $sourceId, (int)$prior['target_id']];
            }
        }
        if ($candidates === []) {
            return [];
        }
        $q = $this->db->getQueryBuilder();
        $q->select('batch_hash')->from('lfm_audit')
            ->where($q->expr()->eq('space_id',
                $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('source_system',
                $q->createNamedParameter($batch['source']['system'])))
            ->andWhere($q->expr()->eq('source_company_id',
                $q->createNamedParameter($batch['source']['companyId'])))
            ->andWhere($q->expr()->in('batch_hash', $q->createNamedParameter(
                array_keys($candidates), IQueryBuilder::PARAM_STR_ARRAY)));
        $writes = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            [$key, $target] = $candidates[(string)$row['batch_hash']];
            $writes[$key] = $target;
        }
        return $writes;
    }

    /** Liquid account plus its source snapshot; never a posting or opening journal. */
    private function createAccountRow(int $spaceId, array $row): int {
        $target = $this->finance->importLiquidAccount($spaceId, self::MODULE,
            $row['code'], $row['name'], $row['currency'], $row['enabled']);
        $id = (int)$target['id'];
        $digits = $row['number'] === null ? ''
            : (string)preg_replace('/[^0-9]/', '', $row['number']);
        $this->insert('lfm_liquid_origins', [
            'space_id' => $spaceId,
            'target_account_id' => $id,
            'kind' => $row['kind'],
            'bank_name' => $row['bankName'],
            'account_number_cipher' => $row['number'] === null
                ? null : $this->crypto->encrypt($row['number']),
            'number_last4' => $digits === '' ? null : substr($digits, -4),
            'currency' => $row['currency'],
            'opening_balance_minor' => $row['openingBalanceMinor'],
            'current_balance_minor' => $row['currentBalanceMinor'],
            'balance_as_of' => $row['balanceAsOf'],
            'created_at' => time(),
        ]);
        return $id;
    }

    private function translate(\Throwable $e): \Throwable {
        if ($e instanceof \OCP\DB\Exception) {
            $reason = $e->getReason();
            if (in_array($reason, [
                \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION,
                \OCP\DB\Exception::REASON_DEADLOCK,
                \OCP\DB\Exception::REASON_LOCK_WAIT_TIMEOUT,
            ], true)) {
                return new DomainException('import_conflict', previous: $e);
            }
            if ($this->db->getDatabaseProvider() === IDBConnection::PLATFORM_SQLITE
                && $reason === \OCP\DB\Exception::REASON_DRIVER
                && (str_contains(strtolower($e->getMessage()), 'database is locked')
                    || str_contains(strtolower($e->getMessage()), 'database is busy'))) {
                return new DomainException('import_concurrent_change', previous: $e);
            }
        }
        return $e;
    }

    /**
     * Read-only identity and relationship report for one source scope. Every
     * relation is verified against the live destination rows, not the mapping
     * alone. Unsupported resources stay visibly unresolved.
     *
     * @return array<string,mixed>
     */
    public function importReport(int $spaceId, string $sourceCompanyId,
        string $sourceSystem = 'generic', int $afterId = 0): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'imports.read');
        if (!SourceSystem::valid($sourceSystem) || !self::identifier($sourceCompanyId, 64)
            || $afterId < 0) {
            throw new DomainException('invalid_import_source');
        }
        $coverage = $this->coverage($spaceId, $sourceCompanyId, $sourceSystem);
        $pageSize = 100;
        $q = $this->db->getQueryBuilder();
        $q->select('id', 'record_kind', 'source_record_id', 'target_id')->from('lfm_records')
            ->where($q->expr()->eq('space_id',
                $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('source_system', $q->createNamedParameter($sourceSystem)))
            ->andWhere($q->expr()->eq('source_company_id',
                $q->createNamedParameter($sourceCompanyId)))
            ->andWhere($q->expr()->in('record_kind', $q->createNamedParameter(
                ['company', 'account', 'contact', 'category', 'item', 'taxRule', 'bill',
                    'salesInvoice'],
                IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($q->expr()->gt('id',
                $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'ASC')->setMaxResults($pageSize + 1);
        $found = $q->executeQuery()->fetchAllAssociative();
        $more = count($found) > $pageSize;
        $found = array_slice($found, 0, $pageSize);

        $ids = ['company' => [], 'account' => [], 'contact' => [], 'category' => [],
            'item' => [], 'taxRule' => [], 'bill' => [], 'salesInvoice' => []];
        foreach ($found as $r) {
            $ids[$r['record_kind']][] = (int)$r['target_id'];
        }
        $live = [];
        foreach ([['company', 'lf_companies', ['id', 'active']],
            ['contact', 'lf_contacts', ['id', 'active']],
            ['account', 'lf_accounts', ['id', 'active']],
            ['category', 'lf_categories', ['id', 'active', 'parent_id', 'account_id']],
            ['item', 'lf_items', ['id', 'active']],
            ['taxRule', 'lfi_tax_rules', ['id', 'valid_from']],
            ['bill', 'lfi_invoices', ['id']],
            ['salesInvoice', 'lfi_invoices', ['id']],
        ] as [$kind, $table, $columns]) {
            $live[$kind] = $this->liveRows($spaceId, $table, $columns, $ids[$kind]);
        }
        $parentIds = [];
        $ledgerIds = [];
        foreach ($live['category'] as $row) {
            if ($row['parent_id'] !== null) {
                $parentIds[] = (int)$row['parent_id'];
            }
            if ($row['account_id'] !== null) {
                $ledgerIds[] = (int)$row['account_id'];
            }
        }
        $parents = $this->liveRows($spaceId, 'lf_categories', ['id'], $parentIds);
        $ledger = $this->liveRows($spaceId, 'lf_accounts', ['id'], $ledgerIds);
        $sourceOf = ['category' => $this->sourceIdsByTarget($spaceId, $sourceSystem,
            $sourceCompanyId, 'category', $parentIds),
            'account' => $this->sourceIdsByTarget($spaceId, $sourceSystem,
                $sourceCompanyId, 'account', $ledgerIds)];
        $snapshots = [];
        if ($ids['account'] !== []) {
            $s = $this->db->getQueryBuilder();
            $s->select('target_account_id')->from('lfm_liquid_origins')
                ->where($s->expr()->eq('space_id',
                    $s->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($s->expr()->in('target_account_id',
                    $s->createNamedParameter($ids['account'], IQueryBuilder::PARAM_INT_ARRAY)));
            foreach ($s->executeQuery()->fetchAllAssociative() as $row) {
                $snapshots[(int)$row['target_account_id']] = true;
            }
        }
        $relation = static function (?int $target, array $present, array $sources): array {
            if ($target === null) {
                return ['destinationId' => null, 'sourceId' => null, 'status' => 'none'];
            }
            return ['destinationId' => $target, 'sourceId' => $sources[$target] ?? null,
                'status' => !isset($present[$target]) ? 'missing_target'
                    : (isset($sources[$target]) ? 'verified' : 'not_source_mapped')];
        };
        $items = [];
        foreach ($found as $r) {
            $kind = (string)$r['record_kind'];
            $target = (int)$r['target_id'];
            $row = $live[$kind][$target] ?? null;
            $item = [
                'kind' => $kind, 'sourceId' => (string)$r['source_record_id'],
                'destinationId' => $target, 'targetPresent' => $row !== null,
                'active' => $row === null || !array_key_exists('active', $row) ? null
                    : (bool)$row['active'],
                'parent' => null, 'ledgerAccount' => null, 'snapshotPresent' => null,
            ];
            if ($kind === 'category' && $row !== null) {
                $item['parent'] = $relation($row['parent_id'] === null ? null
                    : (int)$row['parent_id'], $parents, $sourceOf['category']);
                $item['ledgerAccount'] = $relation($row['account_id'] === null ? null
                    : (int)$row['account_id'], $ledger, $sourceOf['account']);
            }
            if ($kind === 'account') {
                $item['snapshotPresent'] = isset($snapshots[$target]);
            }
            $items[] = $item;
        }
        return [
            'format' => 'librefinance.import-report.v1',
            'source' => ['system' => $sourceSystem, 'companyId' => $sourceCompanyId],
            'kinds' => $coverage['kinds'],
            'items' => $items,
            'nextAfterId' => $more ? (int)end($found)['id'] : null,
            'unresolvedResources' => array_map(static fn(string $r): array => [
                'resource' => $r, 'state' => 'unresolved',
                'reason' => 'resource_not_supported_by_importer',
            ], self::UNRESOLVED_RESOURCES),
            'sourceInventoryVerified' => false,
            'journalsCreated' => false,
            'readOnly' => true,
        ];
    }

    /**
     * @param list<string> $columns
     * @param list<int> $ids
     * @return array<int,array<string,mixed>>
     */
    private function liveRows(int $spaceId, string $table, array $columns, array $ids): array {
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return [];
        }
        $q = $this->db->getQueryBuilder();
        $q->select(...$columns)->from($table)
            ->where($q->expr()->eq('space_id',
                $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('id',
                $q->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
        $out = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $out[(int)$row['id']] = $row;
        }
        return $out;
    }

    /**
     * @param list<int> $targets
     * @return array<int,string>
     */
    private function sourceIdsByTarget(int $spaceId, string $system, string $companyId,
        string $kind, array $targets): array {
        $targets = array_values(array_unique($targets));
        if ($targets === []) {
            return [];
        }
        $q = $this->db->getQueryBuilder();
        $q->select('target_id', 'source_record_id')->from('lfm_records')
            ->where($q->expr()->eq('space_id',
                $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('source_system', $q->createNamedParameter($system)))
            ->andWhere($q->expr()->eq('source_company_id', $q->createNamedParameter($companyId)))
            ->andWhere($q->expr()->eq('record_kind', $q->createNamedParameter($kind)))
            ->andWhere($q->expr()->in('target_id',
                $q->createNamedParameter($targets, IQueryBuilder::PARAM_INT_ARRAY)));
        $out = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $out[(int)$row['target_id']] = (string)$row['source_record_id'];
        }
        return $out;
    }

    /**
     * Strict canonical representation. The source's system/company ID MUST
     * be independently selected and verified by the importing administrator.
     * @return array<string,mixed>
     */
    private function parse(string $json): array {
        if ($json === '' || strlen($json) > self::MAX_BYTES) {
            throw new DomainException('invalid_import_size');
        }
        try {
            $data = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new DomainException('invalid_import_json');
        }
        if (!is_array($data) || array_is_list($data)
            || ($data['format'] ?? null) !== self::FORMAT
            || !self::onlyKeys($data, ['format', 'source', 'company', 'contacts', 'categories', 'accounts',
                'items', 'taxRules', 'bills', 'salesInvoices',
                'customFieldDefinitions', 'customFieldValues'])
            || !is_array($data['source'] ?? null)
            || !self::onlyKeys($data['source'], ['system', 'companyId'])) {
            throw new DomainException('invalid_import_format');
        }
        $source = $data['source'];
        if (!SourceSystem::valid($source['system'] ?? null)
            || !self::identifier($source['companyId'] ?? null, 64)) {
            throw new DomainException('invalid_import_source');
        }
        $company = null;
        if (array_key_exists('company', $data)) {
            $row = $data['company'];
            if (!is_array($row) || array_is_list($row)
                || !self::onlyKeys($row, ['sourceId', 'legalName', 'country', 'taxId',
                    'tradeName', 'municipalRegistration', 'stateRegistration'])
                || !self::identifier($row['sourceId'] ?? null, 64)
                || $row['sourceId'] !== $source['companyId']
                || !is_string($row['legalName'] ?? null)
                || trim($row['legalName']) === '' || mb_strlen(trim($row['legalName'])) > 180
                || !is_string($row['country'] ?? null)
                || !CompanyService::validCountry(strtoupper(trim($row['country'])))
                || (isset($row['taxId']) && !is_string($row['taxId']))) {
                throw new DomainException('invalid_import_company');
            }
            $country = strtoupper(trim($row['country']));
            $taxId = trim($row['taxId'] ?? '');
            if ($country === 'BR') {
                $taxId = strtoupper(preg_replace('/[^0-9a-zA-Z]/', '', $taxId));
                if ($taxId !== '' && !preg_match('/^[0-9A-Z]{14}$/D', $taxId)) {
                    throw new DomainException('invalid_import_company');
                }
            } elseif ($taxId !== '' && (mb_strlen($taxId) > 40
                || preg_match('/^[\p{L}\p{N} .\/-]+$/uD', $taxId) !== 1)) {
                throw new DomainException('invalid_import_company');
            }
            $company = ['sourceId' => $row['sourceId'],
                'legalName' => trim($row['legalName']), 'country' => $country,
                'taxId' => $taxId === '' ? null : $taxId];
            foreach (['tradeName' => 180, 'municipalRegistration' => 40,
                'stateRegistration' => 40] as $field => $limit) {
                if (isset($row[$field]) && (!is_string($row[$field])
                    || mb_strlen(trim($row[$field])) > $limit)) {
                    throw new DomainException('invalid_import_company');
                }
                $value = trim($row[$field] ?? '');
                $company[$field] = $value === '' ? null : $value;
            }
        }
        $contacts = $data['contacts'] ?? [];
        $categories = $data['categories'] ?? [];
        $liquidAccounts = $data['accounts'] ?? [];
        $catalogItems = $data['items'] ?? [];
        $taxRules = $data['taxRules'] ?? [];
        $bills = $data['bills'] ?? [];
        $salesInvoices = $data['salesInvoices'] ?? [];
        $customDefinitions = $data['customFieldDefinitions'] ?? [];
        $customValues = $data['customFieldValues'] ?? [];
        if (!is_array($salesInvoices) || !array_is_list($salesInvoices)
            || !is_array($customDefinitions) || !array_is_list($customDefinitions)
            || !is_array($customValues) || !array_is_list($customValues)) {
            throw new DomainException('invalid_import_batch');
        }
        // Sales invoices and custom-field rows count toward the same bounded batch size as bills.
        $salesCount = count($salesInvoices) + count($customDefinitions) + count($customValues);
        if (!is_array($contacts) || !array_is_list($contacts)
            || !is_array($categories) || !array_is_list($categories)
            || !is_array($liquidAccounts) || !array_is_list($liquidAccounts)
            || !is_array($catalogItems) || !array_is_list($catalogItems)
            || !is_array($taxRules) || !array_is_list($taxRules)
            || !is_array($bills) || !array_is_list($bills)
            || count($contacts) + count($categories) + count($liquidAccounts)
                + count($catalogItems) + count($taxRules) + count($bills) + $salesCount
                + ($company === null ? 0 : 1) < 1
            || count($contacts) + count($categories) + count($liquidAccounts)
                + count($catalogItems) + count($taxRules) + count($bills) + $salesCount
                + ($company === null ? 0 : 1) > self::MAX_RECORDS) {
            throw new DomainException('invalid_import_batch');
        }
        $normalizedItems = $this->normalizeItems($catalogItems);
        $normalizedTaxRules = $this->normalizeTaxRules($taxRules);
        $normalizedBills = $this->normalizeBills($bills);
        $normalizedSales = $this->normalizeSalesInvoices($salesInvoices);
        $normalizedCustomDefinitions = $this->normalizeCustomDefinitions($customDefinitions);
        $normalizedCustomValues = $this->normalizeCustomValues($customValues);

        $normalizedContacts = [];
        $normalizedCategories = [];
        $normalizedAccounts = [];
        $seen = [];
        $bankCodes = [];
        foreach ($liquidAccounts as $row) {
            if (!is_array($row) || array_is_list($row)
                || !self::onlyKeys($row, ['sourceId', 'code', 'name', 'kind',
                    'currency', 'openingBalanceMinor', 'currentBalanceMinor',
                    'balanceAsOf', 'bankName', 'number', 'enabled'])
                || !self::identifier($row['sourceId'] ?? null, 80)
                || !is_string($row['code'] ?? null)
                || !is_string($row['name'] ?? null)
                || !in_array($row['kind'] ?? null, ['bank', 'cash'], true)
                || !is_string($row['currency'] ?? null)
                || !is_bool($row['enabled'] ?? null)
                || !is_int($row['openingBalanceMinor'] ?? null)
                || !is_int($row['currentBalanceMinor'] ?? null)
                || !is_string($row['balanceAsOf'] ?? null)) {
                throw new DomainException('invalid_import_account');
            }
            $code = strtoupper(trim($row['code']));
            $name = trim($row['name']);
            $currency = strtoupper(trim($row['currency']));
            $asOf = $row['balanceAsOf'];
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $asOf);
            if (!preg_match('/^[A-Z0-9_-]{1,32}$/D', $code)
                || $name === '' || mb_strlen($name) > 150
                || !preg_match('/^[A-Z]{3}$/D', $currency)
                || abs($row['openingBalanceMinor']) > 9000000000000
                || abs($row['currentBalanceMinor']) > 9000000000000
                || $date === false || $date->format('Y-m-d') !== $asOf) {
                throw new DomainException('invalid_import_account');
            }
            $bankName = self::nullableText($row['bankName'] ?? null, 150);
            $number = self::nullableText($row['number'] ?? null, 80);
            if ($number !== null && !preg_match('/^[A-Za-z0-9 ._\/-]{1,80}$/D', $number)) {
                throw new DomainException('invalid_import_account');
            }
            if (isset($seen['account'][$row['sourceId']]) || isset($bankCodes[$code])) {
                throw new DomainException('duplicate_import_account');
            }
            $seen['account'][$row['sourceId']] = true;
            $bankCodes[$code] = true;
            $normalizedAccounts[] = [
                'sourceId' => $row['sourceId'], 'code' => $code,
                'name' => $name, 'kind' => $row['kind'], 'currency' => $currency,
                'openingBalanceMinor' => $row['openingBalanceMinor'],
                'currentBalanceMinor' => $row['currentBalanceMinor'],
                'balanceAsOf' => $asOf, 'bankName' => $bankName,
                'number' => $number, 'enabled' => $row['enabled'],
            ];
        }
        $codes = [];
        foreach ($contacts as $row) {
            if (!is_array($row) || array_is_list($row)
                || !self::onlyKeys($row, ['sourceId', 'name', 'kind', 'email', 'taxId', 'active',
                    ...ContactProfile::keys()])
                // Only an explicit false (archived) is meaningful; true is the default.
                || (array_key_exists('active', $row) && !is_bool($row['active']))
                || !self::identifier($row['sourceId'] ?? null, 80)
                || !is_string($row['name'] ?? null)
                || trim($row['name']) === '' || mb_strlen(trim($row['name'])) > 150
                || !in_array($row['kind'] ?? null, ['customer', 'vendor', 'both', 'payee'], true)) {
                throw new DomainException('invalid_import_contact');
            }
            $id = $row['sourceId'];
            if (isset($seen['contact'][$id])) {
                throw new DomainException('duplicate_import_source_id');
            }
            $seen['contact'][$id] = true;
            $email = self::nullableText($row['email'] ?? null, 190);
            $taxId = self::nullableText($row['taxId'] ?? null, 40);
            if (($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false)
                || ($taxId !== null && !preg_match('~^[A-Za-z0-9./-]+$~', $taxId))) {
                throw new DomainException('invalid_import_contact');
            }
            try {
                $profile = ContactProfile::normalize(
                    array_intersect_key($row, array_flip(ContactProfile::keys())));
            } catch (DomainException) {
                throw new DomainException('invalid_import_contact');
            }
            $normalizedContacts[] = [
                'sourceId' => $id, 'name' => trim($row['name']),
                'kind' => $row['kind'], 'email' => $email, 'taxId' => $taxId,
                // Present only with data, so legacy batches keep their replay hash.
                ...($profile === [] ? [] : ['profile' => $profile]),
                // Present only when archived, so legacy batches keep their replay hash.
                ...(($row['active'] ?? true) === false ? ['active' => false] : []),
            ];
        }
        foreach ($categories as $row) {
            if (!is_array($row) || array_is_list($row)
                || !self::onlyKeys($row, ['sourceId', 'code', 'name', 'kind',
                    'parentSourceId', 'accountCode', 'active', 'color'])
                || (array_key_exists('active', $row) && $row['active'] !== false)
                || (array_key_exists('color', $row)
                    && (!is_string($row['color']) || !preg_match('/^#[0-9A-Fa-f]{6}$/D', $row['color'])))
                || !self::identifier($row['sourceId'] ?? null, 80)
                || !is_string($row['code'] ?? null)
                || !is_string($row['name'] ?? null)
                || !in_array($row['kind'] ?? null, ['income', 'expense'], true)) {
                throw new DomainException('invalid_import_category');
            }
            $sourceId = $row['sourceId'];
            $code = strtoupper(trim($row['code']));
            $name = trim($row['name']);
            if (!preg_match('/^[A-Z0-9_-]{2,40}$/', $code)
                || $name === '' || mb_strlen($name) > 150) {
                throw new DomainException('invalid_import_category');
            }
            $parent = self::nullableIdentifier($row['parentSourceId'] ?? null, 80);
            $accountCode = $row['accountCode'] ?? null;
            if ($accountCode !== null) {
                if (!is_string($accountCode)) {
                    throw new DomainException('invalid_import_category');
                }
                $accountCode = strtoupper(trim($accountCode));
                if (!preg_match('/^[A-Z0-9._-]{1,32}$/', $accountCode)) {
                    throw new DomainException('invalid_import_category');
                }
            }
            if ($parent === $sourceId || isset($seen['category'][$sourceId])
                || isset($codes[$code])) {
                throw new DomainException('duplicate_import_category');
            }
            $seen['category'][$sourceId] = true;
            $codes[$code] = $sourceId;
            $normalizedCategories[] = [
                'sourceId' => $sourceId, 'code' => $code, 'name' => $name,
                'kind' => $row['kind'], 'parentSourceId' => $parent,
                'accountCode' => $accountCode,
                // Present only when carried, so batches without colors keep their replay hash.
                ...(array_key_exists('color', $row) ? ['color' => strtoupper($row['color'])] : []),
                // Present only when archived at the source, so other batches keep their replay hash.
                ...(($row['active'] ?? true) === false ? ['active' => false] : []),
            ];
        }
        $batch = [
            'source' => ['system' => $source['system'], 'companyId' => $source['companyId']],
            'contacts' => $normalizedContacts, 'categories' => $normalizedCategories,
        ];
        // Keep existing 0.1.0 batch digests unchanged for legacy payloads.
        if ($company !== null) {
            $batch['company'] = $company;
        }
        if (array_key_exists('accounts', $data)) {
            $batch['accounts'] = $normalizedAccounts;
        }
        // Absent keys keep every earlier batch digest unchanged.
        if (array_key_exists('items', $data)) {
            $batch['items'] = $normalizedItems;
        }
        if (array_key_exists('taxRules', $data)) {
            $batch['taxRules'] = $normalizedTaxRules;
        }
        if (array_key_exists('bills', $data)) {
            $batch['bills'] = $normalizedBills;
        }
        if (array_key_exists('salesInvoices', $data)) {
            $batch['salesInvoices'] = $normalizedSales;
        }
        // Absent keys keep every earlier batch digest unchanged.
        if (array_key_exists('customFieldDefinitions', $data)) {
            $batch['customFieldDefinitions'] = $normalizedCustomDefinitions;
        }
        if (array_key_exists('customFieldValues', $data)) {
            $batch['customFieldValues'] = $normalizedCustomValues;
        }
        $batch['digest'] = hash('sha256', json_encode($batch,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        return $batch;
    }

    /**
     * Strict custom-field definitions. Only a supported native type and entity kind is
     * accepted and every row must satisfy the native Field Studio rules exactly; nothing
     * is trimmed, coerced or defaulted.
     *
     * @param list<mixed> $rows
     * @return list<array<string,mixed>>
     */
    private function normalizeCustomDefinitions(array $rows): array {
        $out = [];
        $ids = [];
        $identities = [];
        foreach ($rows as $row) {
            if (!is_array($row) || array_is_list($row)
                || !self::onlyKeys($row, ['sourceId', 'key', 'label', 'type', 'entityKind',
                    'required', 'options'])
                || !self::identifier($row['sourceId'] ?? null, 80)
                || !is_string($row['key'] ?? null) || !is_string($row['label'] ?? null)
                || !is_string($row['type'] ?? null)
                || !is_string($row['entityKind'] ?? null)
                || !isset(self::CUSTOM_ENTITIES[$row['entityKind']])
                || !is_bool($row['required'] ?? null)
                || !is_array($row['options'] ?? null) || !array_is_list($row['options'])
                || $row['key'] !== strtolower(trim($row['key']))
                || $row['label'] !== trim($row['label'])
                || CustomFieldService::definitionReason($row['key'], $row['label'],
                    $row['type'], $row['required'], $row['options']) !== null) {
                throw new DomainException('invalid_import_custom_field');
            }
            $identity = $row['entityKind'] . "\0" . $row['key'];
            if (isset($ids[$row['sourceId']]) || isset($identities[$identity])) {
                throw new DomainException('duplicate_import_custom_field');
            }
            $ids[$row['sourceId']] = true;
            $identities[$identity] = true;
            $out[] = ['sourceId' => $row['sourceId'], 'key' => $row['key'],
                'label' => $row['label'], 'type' => $row['type'],
                'entityKind' => $row['entityKind'], 'required' => $row['required'],
                'options' => $row['options']];
        }
        return $out;
    }

    /**
     * Strict typed custom values. The value is kept exactly (a decimal stays a string, a
     * boolean is a boolean); the plan validates it against the destination definition.
     *
     * @param list<mixed> $rows
     * @return list<array<string,mixed>>
     */
    private function normalizeCustomValues(array $rows): array {
        $out = [];
        $ids = [];
        $identities = [];
        foreach ($rows as $row) {
            if (!is_array($row) || array_is_list($row)
                || !self::onlyKeys($row, ['sourceId', 'entityKind', 'entitySourceId',
                    'definitionSourceId', 'type', 'value'])
                || !self::identifier($row['sourceId'] ?? null, 80)
                || !is_string($row['entityKind'] ?? null)
                || !isset(self::CUSTOM_ENTITIES[$row['entityKind']])
                || !self::identifier($row['entitySourceId'] ?? null, 80)
                || !self::identifier($row['definitionSourceId'] ?? null, 80)
                || !is_string($row['type'] ?? null)
                || !in_array($row['type'], CustomFieldService::supportedTypes(), true)
                || !($row['type'] === 'boolean' ? is_bool($row['value'] ?? null)
                    : (is_string($row['value'] ?? null) && $row['value'] !== ''
                        && mb_strlen($row['value']) <= 2000))) {
                throw new DomainException('invalid_import_custom_value');
            }
            $identity = $row['entityKind'] . "\0" . $row['entitySourceId'] . "\0"
                . $row['definitionSourceId'];
            if (isset($ids[$row['sourceId']]) || isset($identities[$identity])) {
                throw new DomainException('duplicate_import_custom_value');
            }
            $ids[$row['sourceId']] = true;
            $identities[$identity] = true;
            $out[] = ['sourceId' => $row['sourceId'], 'entityKind' => $row['entityKind'],
                'entitySourceId' => $row['entitySourceId'],
                'definitionSourceId' => $row['definitionSourceId'],
                'type' => $row['type'], 'value' => $row['value']];
        }
        return $out;
    }

    /**
     * Strict historical sales-invoice rows: the same evidence contract as a
     * purchase bill, with the customer in place of the supplier. The strict
     * row validation is shared; only the party key and the error code differ.
     *
     * @param list<mixed> $rows
     * @return list<array<string,mixed>>
     */
    private function normalizeSalesInvoices(array $rows): array {
        $mapped = [];
        foreach ($rows as $row) {
            if (is_array($row) && !array_is_list($row)
                && array_key_exists('customerSourceId', $row)
                && !array_key_exists('supplierSourceId', $row)) {
                $row['supplierSourceId'] = $row['customerSourceId'];
                unset($row['customerSourceId']);
            } elseif (is_array($row) && array_key_exists('supplierSourceId', $row)) {
                // A purchase-shaped row is never accepted as a sale.
                throw new DomainException('invalid_import_sales_invoice');
            }
            $mapped[] = $row;
        }
        try {
            $normalized = $this->normalizeBills($mapped);
        } catch (DomainException $e) {
            throw new DomainException(
                $e->getMessage() === 'invalid_import_bill' ? 'invalid_import_sales_invoice'
                    : ($e->getMessage() === 'duplicate_import_bill'
                        ? 'duplicate_import_sales_invoice' : $e->getMessage()),
                previous: $e);
        }
        foreach ($normalized as $index => $row) {
            $row['customerSourceId'] = $row['supplierSourceId'];
            unset($row['supplierSourceId']);
            $normalized[$index] = $row;
        }
        return $normalized;
    }

    /**
     * Strict historical purchase-bill rows. Amounts are exact integer minor
     * units of the stated currency scale; the source status and payment
     * evidence are kept verbatim (never inferred) and judged by inspection.
     * Source fields the exporter could not map are listed in unmappedFields and
     * stay visible in the plan.
     *
     * @param list<mixed> $rows
     * @return list<array<string,mixed>>
     */
    private function normalizeBills(array $rows): array {
        $out = [];
        $seen = [];
        $numbers = [];
        $day = static function (mixed $value): bool {
            $date = is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) === 1
                ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
            return $date !== false && $date->format('Y-m-d') === $value;
        };
        $amount = static fn(mixed $v): bool => is_int($v) && $v >= 0 && $v <= 9000000000000;
        foreach ($rows as $row) {
            if (!is_array($row) || array_is_list($row)
                || !self::onlyKeys($row, ['sourceId', 'number', 'supplierSourceId', 'issueOn',
                    'dueOn', 'reference', 'currency', 'currencyScale', 'status', 'totalMinor',
                    'subtotalMinor', 'taxMinor', 'paidMinor', 'withheldMinor', 'country', 'region',
                    'unmappedFields', 'lines', 'sourceNumber', 'notes', 'orderReference',
                    'categorySourceId', 'sourceDeletedAt'])
                || !self::identifier($row['sourceId'] ?? null, 80)
                || !self::identifier($row['supplierSourceId'] ?? null, 80)
                || (array_key_exists('categorySourceId', $row)
                    && !self::identifier($row['categorySourceId'], 80))
                || !is_string($row['number'] ?? null)
                || !is_string($row['currency'] ?? null)
                || !is_int($row['currencyScale'] ?? null)
                || $row['currencyScale'] < 0 || $row['currencyScale'] > 8
                || !is_string($row['status'] ?? null)
                || !is_string($row['country'] ?? null)
                || !$day($row['issueOn'] ?? null) || !$day($row['dueOn'] ?? null)
                || !$amount($row['totalMinor'] ?? null)
                || !is_array($row['lines'] ?? null) || !array_is_list($row['lines'])
                || $row['lines'] === [] || count($row['lines']) > NeutralRecordLayout::MAX_BILL_LINES) {
                throw new DomainException('invalid_import_bill');
            }
            $number = strtoupper(trim($row['number'], ' '));
            $currency = strtoupper(trim($row['currency']));
            $status = strtolower(trim($row['status']));
            $country = strtoupper(trim($row['country']));
            if (!preg_match('~^[A-Z0-9_./: -]{2,80}$~D', $number)
                || !preg_match('/^[A-Z]{3}$/D', $currency)
                || !preg_match('/^[a-z0-9_ -]{1,32}$/D', $status)
                || !preg_match('/^[A-Z]{2}$/D', $country)) {
                throw new DomainException('invalid_import_bill');
            }
            foreach (['subtotalMinor', 'taxMinor', 'paidMinor', 'withheldMinor'] as $field) {
                if (($row[$field] ?? null) !== null && !$amount($row[$field])) {
                    throw new DomainException('invalid_import_bill');
                }
            }
            $region = $row['region'] ?? null;
            if ($region !== null) {
                $region = is_string($region) ? strtoupper(trim($region)) : '';
                if (!preg_match('/^[A-Z0-9-]{1,32}$/D', $region)) {
                    throw new DomainException('invalid_import_bill');
                }
            }
            $reference = $row['reference'] ?? null;
            if ($reference !== null) {
                if (!is_string($reference) || mb_strlen(trim($reference)) > 80) {
                    throw new DomainException('invalid_import_bill');
                }
                $reference = trim($reference) === '' ? null : trim($reference);
            }
            // Original document evidence: exact canonical text, never trimmed or case-folded.
            $evidence = [];
            foreach (['sourceNumber' => 80, 'notes' => 10000, 'orderReference' => 80] as $field => $limit) {
                $value = $row[$field] ?? null;
                // Notes may span lines (tab and line feed); no other control character anywhere.
                $control = $field === 'notes' ? '/[\x00-\x08\x0B-\x1F\x7F]/' : '/[\x00-\x1F\x7F]/';
                if ($value !== null && (!is_string($value) || $value === ''
                    || mb_strlen($value) > $limit
                    || preg_match($control, $value) === 1
                    || preg_match('//u', $value) !== 1)) {
                    throw new DomainException('invalid_import_bill');
                }
                $evidence[$field] = $value;
            }
            // Deleted in the source system: imported as archived read-only history (exact UTC instant).
            $deletedAt = $row['sourceDeletedAt'] ?? null;
            if ($deletedAt !== null) {
                $parsed = is_string($deletedAt) ? \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z',
                    $deletedAt, new \DateTimeZone('UTC')) : false;
                if ($parsed === false || $parsed->format('Y-m-d\TH:i:s\Z') !== $deletedAt) {
                    throw new DomainException('invalid_import_bill');
                }
                $evidence['sourceDeletedAt'] = $deletedAt;
            }
            $unmapped = $row['unmappedFields'] ?? [];
            if (!is_array($unmapped) || !array_is_list($unmapped) || count($unmapped) > 50) {
                throw new DomainException('invalid_import_bill');
            }
            foreach ($unmapped as $name) {
                if (!is_string($name) || preg_match('/^[A-Za-z0-9_.:\[\]-]{1,64}$/D', $name) !== 1) {
                    throw new DomainException('invalid_import_bill');
                }
            }
            $unmapped = array_values(array_unique($unmapped));
            sort($unmapped);
            $lines = [];
            $recordedIds = [];
            foreach ($row['lines'] as $line) {
                if (!is_array($line) || array_is_list($line)
                    || !self::onlyKeys($line, ['sourceId', 'description', 'quantity',
                        'unitPriceMinor', 'discountMinor', 'taxRuleSourceIds', 'recordedWithholdings'])
                    || !is_string($line['description'] ?? null)
                    || trim($line['description']) === '' || mb_strlen(trim($line['description'])) > 255
                    || !$amount($line['unitPriceMinor'] ?? null)
                    || !$amount($line['discountMinor'] ?? 0)) {
                    throw new DomainException('invalid_import_bill');
                }
                $quantity = $line['quantity'] ?? null;
                // A non-integer quantity is kept verbatim as text and reported
                // as unsupported by inspection; it is never rounded.
                if (is_int($quantity) && $quantity !== 0 && $quantity >= -100000 && $quantity <= 1000000000) {
                    $quantity = (int)$quantity;
                } elseif (!is_string($quantity)
                    || preg_match('/^-?\d{1,12}(?:\.\d{1,8})?$/D', $quantity) !== 1) {
                    throw new DomainException('invalid_import_bill');
                }
                $taxRefs = $line['taxRuleSourceIds'] ?? [];
                if (!is_array($taxRefs) || !array_is_list($taxRefs) || count($taxRefs) > 10) {
                    throw new DomainException('invalid_import_bill');
                }
                foreach ($taxRefs as $ref) {
                    if (!self::identifier($ref, 80)) {
                        throw new DomainException('invalid_import_bill');
                    }
                }
                // A negative historical adjustment needs explicit evidence of zero
                // discount and no tax; an omitted or null field is absence, not zero.
                if (((is_int($quantity) && $quantity < 0)
                        || (is_string($quantity) && str_starts_with($quantity, '-')))
                    && (($line['discountMinor'] ?? null) !== 0 || ($line['taxRuleSourceIds'] ?? null) !== []
                        || array_key_exists('recordedWithholdings', $line))) {
                    throw new DomainException('invalid_import_bill');
                }
                if (($line['sourceId'] ?? null) !== null
                    && !self::identifier($line['sourceId'], 80)) {
                    throw new DomainException('invalid_import_bill');
                }
                if (array_key_exists('recordedWithholdings', $line)) {
                    try {
                        if (!is_array($line['recordedWithholdings']) || $taxRefs !== [] || !is_int($quantity)
                            || !isset($row['withheldMinor'], $row['subtotalMinor'], $row['taxMinor'])) {
                            throw new DomainException('invalid_historical_withholding');
                        }
                        \OCA\LibreFinance\Domain\Invoicing\TaxCalculator::calculateRecordedWithholding(
                            $quantity, $line['unitPriceMinor'], $line['discountMinor'] ?? 0, $line['recordedWithholdings']);
                        foreach ($line['recordedWithholdings'] as $component) {
                            if (isset($recordedIds[$component['source_id']])) throw new DomainException('invalid_historical_withholding');
                            $recordedIds[$component['source_id']] = true;
                        }
                    } catch (DomainException) {
                        throw new DomainException('invalid_import_bill');
                    }
                }
                $lines[] = ['sourceId' => $line['sourceId'] ?? null,
                    'description' => trim($line['description']),
                    'quantity' => $quantity, 'unitPriceMinor' => $line['unitPriceMinor'],
                    'discountMinor' => $line['discountMinor'] ?? 0,
                    'taxRuleSourceIds' => array_values(array_unique($taxRefs))]
                    + (isset($line['recordedWithholdings']) ? ['recordedWithholdings' => $line['recordedWithholdings']] : []);
            }
            if (isset($seen[$row['sourceId']]) || isset($numbers[$number])) {
                throw new DomainException('duplicate_import_bill');
            }
            $seen[$row['sourceId']] = true;
            $numbers[$number] = true;
            $out[] = [
                'sourceId' => $row['sourceId'], 'number' => $number,
                'supplierSourceId' => $row['supplierSourceId'],
                'issueOn' => $row['issueOn'], 'dueOn' => $row['dueOn'],
                'reference' => $reference, 'currency' => $currency,
                'currencyScale' => $row['currencyScale'], 'status' => $status,
                'totalMinor' => $row['totalMinor'],
                'subtotalMinor' => $row['subtotalMinor'] ?? null,
                'taxMinor' => $row['taxMinor'] ?? null,
                'paidMinor' => $row['paidMinor'] ?? null,
                'country' => $country, 'region' => $region,
                'unmappedFields' => $unmapped, 'lines' => $lines,
            ] + (isset($row['withheldMinor']) ? ['withheldMinor' => $row['withheldMinor']] : [])
                // Optional classification; absent keeps the row (and its payload hash) unchanged.
                + (isset($row['categorySourceId']) ? ['categorySourceId' => $row['categorySourceId']] : [])
                + array_filter($evidence, static fn(mixed $v): bool => $v !== null);
        }
        return $out;
    }

    /**
     * Strict catalog item rows. Prices are exact integer minor units; the
     * source currency and its decimal scale are carried so that inspection can
     * verify them against the destination, never assume them.
     *
     * @param list<mixed> $rows
     * @return list<array<string,mixed>>
     */
    private function normalizeItems(array $rows): array {
        $out = [];
        $seen = [];
        $skus = [];
        foreach ($rows as $row) {
            if (!is_array($row) || array_is_list($row)
                || !self::onlyKeys($row, ['sourceId', 'sku', 'name', 'kind', 'description',
                    'currency', 'currencyScale', 'unitPriceMinor', 'unitCode', 'unitLabel',
                    'salePriceMinor', 'purchasePriceMinor', 'enabled'])
                || !self::identifier($row['sourceId'] ?? null, 80)
                || !is_string($row['sku'] ?? null)
                || !is_string($row['name'] ?? null)
                || !in_array($row['kind'] ?? null, ['product', 'service'], true)
                || !is_string($row['currency'] ?? null)
                || !is_int($row['currencyScale'] ?? null)
                || !is_int($row['unitPriceMinor'] ?? null)
                || !is_bool($row['enabled'] ?? null)) {
                throw new DomainException('invalid_import_item');
            }
            $sku = strtoupper(trim($row['sku']));
            $name = trim($row['name']);
            $currency = strtoupper(trim($row['currency']));
            if (!preg_match('/^[A-Z0-9._-]{1,48}$/D', $sku)
                || $name === '' || mb_strlen($name) > 160
                || !preg_match('/^[A-Z]{3}$/D', $currency)
                || $row['currencyScale'] < 0 || $row['currencyScale'] > 8) {
                throw new DomainException('invalid_import_item');
            }
            $prices = ['unitPriceMinor' => $row['unitPriceMinor']];
            foreach (['salePriceMinor', 'purchasePriceMinor'] as $field) {
                $prices[$field] = $row[$field] ?? null;
            }
            foreach ($prices as $price) {
                if ($price !== null && (!is_int($price) || $price < 0 || $price > 9000000000000)) {
                    throw new DomainException('invalid_import_item');
                }
            }
            $description = $row['description'] ?? null;
            if ($description !== null) {
                if (!is_string($description) || mb_strlen(trim($description)) > 4000) {
                    throw new DomainException('invalid_import_item');
                }
                $description = trim($description) === '' ? null : trim($description);
            }
            $unitCode = $row['unitCode'] ?? null;
            if ($unitCode !== null) {
                if (!is_string($unitCode)) {
                    throw new DomainException('invalid_import_item');
                }
                $unitCode = strtoupper(trim($unitCode));
                if ($unitCode === '') {
                    $unitCode = null;
                } elseif (!preg_match('/^[A-Z0-9._-]{1,16}$/D', $unitCode)) {
                    throw new DomainException('invalid_import_item');
                }
            }
            $unitLabel = $row['unitLabel'] ?? null;
            if ($unitLabel !== null) {
                if (!is_string($unitLabel)) {
                    throw new DomainException('invalid_import_item');
                }
                $unitLabel = trim($unitLabel);
                if ($unitLabel === '') {
                    $unitLabel = null;
                } elseif (mb_strlen($unitLabel) > 40
                    || preg_match('/[\x00-\x1F\x7F]/', $unitLabel) === 1) {
                    throw new DomainException('invalid_import_item');
                }
            }
            if (isset($seen[$row['sourceId']]) || isset($skus[$sku])) {
                throw new DomainException('duplicate_import_item');
            }
            $seen[$row['sourceId']] = true;
            $skus[$sku] = true;
            $out[] = [
                'sourceId' => $row['sourceId'], 'sku' => $sku, 'name' => $name,
                'kind' => $row['kind'], 'description' => $description,
                'currency' => $currency, 'currencyScale' => $row['currencyScale'],
                'unitPriceMinor' => $prices['unitPriceMinor'],
                'unitCode' => $unitCode, 'unitLabel' => $unitLabel,
                'salePriceMinor' => $prices['salePriceMinor'],
                'purchasePriceMinor' => $prices['purchasePriceMinor'],
                'enabled' => $row['enabled'],
            ];
        }
        return $out;
    }

    /**
     * Strict tax-rule rows. A null kind, inclusion flag, validity start, evidence
     * reference or rate means the source does not state it: the row is kept
     * verbatim and reported unavailable until the operator supplies that value
     * in the export. Nothing is inferred and no fiscal regime is invented.
     *
     * @param list<mixed> $rows
     * @return list<array<string,mixed>>
     */
    private function normalizeTaxRules(array $rows): array {
        $out = [];
        $seen = [];
        foreach ($rows as $row) {
            if (!is_array($row) || array_is_list($row)
                || !self::onlyKeys($row, ['sourceId', 'code', 'label', 'country', 'region',
                    'kind', 'rateBps', 'sourceRatePercent', 'inclusive', 'validFrom',
                    'validThrough', 'sourceRef'])
                || !self::identifier($row['sourceId'] ?? null, 80)
                || !is_string($row['code'] ?? null)
                || !is_string($row['label'] ?? null)
                || !is_string($row['country'] ?? null)) {
                throw new DomainException('invalid_import_tax_rule');
            }
            $code = strtoupper(trim($row['code']));
            $label = trim($row['label']);
            $country = strtoupper(trim($row['country']));
            $region = $row['region'] ?? null;
            if ($region !== null) {
                if (!is_string($region)) {
                    throw new DomainException('invalid_import_tax_rule');
                }
                $region = strtoupper(trim($region));
                $region = $region === '' ? null : $region;
            }
            if (!preg_match('/^[A-Z0-9_.-]{2,40}$/D', $code)
                || $label === '' || mb_strlen($label) > 150
                || !preg_match('/^[A-Z]{2}$/D', $country)
                || ($region !== null && !preg_match('/^[A-Z0-9-]{1,32}$/D', $region))) {
                throw new DomainException('invalid_import_tax_rule');
            }
            $kind = $row['kind'] ?? null;
            if ($kind !== null && !in_array($kind, ['vat', 'sales', 'withholding', 'other'], true)) {
                throw new DomainException('invalid_import_tax_rule');
            }
            $inclusive = $row['inclusive'] ?? null;
            if ($inclusive !== null && !is_bool($inclusive)) {
                throw new DomainException('invalid_import_tax_rule');
            }
            $rateBps = $row['rateBps'] ?? null;
            if ($rateBps !== null && (!is_int($rateBps) || $rateBps < 0 || $rateBps > 100000)) {
                throw new DomainException('invalid_import_tax_rule');
            }
            $percent = $row['sourceRatePercent'] ?? null;
            if ($percent !== null) {
                if (!is_string($percent)) {
                    throw new DomainException('invalid_import_tax_rule');
                }
                $percent = trim($percent);
                $derived = self::percentToBps($percent);
                if ($derived === false) {
                    throw new DomainException('invalid_import_tax_rule');
                }
                // The exact decimal text is evidence; it may never contradict the rate.
                if ($rateBps !== null && $derived !== null && $derived !== $rateBps) {
                    throw new DomainException('invalid_import_tax_rule');
                }
                // Finer than basis points: precision is unknown, never rounded.
                $rateBps = $derived === null ? null : ($rateBps ?? $derived);
            }
            $dates = [];
            foreach (['validFrom', 'validThrough'] as $field) {
                $value = $row[$field] ?? null;
                if ($value !== null) {
                    $day = is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) === 1
                        ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
                    if ($day === false || $day->format('Y-m-d') !== $value) {
                        throw new DomainException('invalid_import_tax_rule');
                    }
                }
                $dates[$field] = $value;
            }
            if ($dates['validFrom'] !== null && $dates['validThrough'] !== null
                && $dates['validThrough'] < $dates['validFrom']) {
                throw new DomainException('invalid_import_tax_rule');
            }
            $sourceRef = $row['sourceRef'] ?? null;
            if ($sourceRef !== null) {
                if (!is_string($sourceRef) || mb_strlen(trim($sourceRef)) > 255) {
                    throw new DomainException('invalid_import_tax_rule');
                }
                $sourceRef = trim($sourceRef) === '' ? null : trim($sourceRef);
            }
            if (isset($seen[$row['sourceId']])) {
                throw new DomainException('duplicate_import_tax_rule');
            }
            $seen[$row['sourceId']] = true;
            $out[] = [
                'sourceId' => $row['sourceId'], 'code' => $code, 'label' => $label,
                'country' => $country, 'region' => $region, 'kind' => $kind,
                'rateBps' => $rateBps, 'sourceRatePercent' => $percent,
                'inclusive' => $inclusive, 'validFrom' => $dates['validFrom'],
                'validThrough' => $dates['validThrough'], 'sourceRef' => $sourceRef,
            ];
        }
        return $out;
    }

    /**
     * Indexes of tax rule rows whose validity period overlaps another row of the
     * same code (rows without a start are never anchors). Bounded: one sort and
     * one linear sweep per code, O(n log n). In from-order a row overlaps an
     * earlier row iff its start is not after the running maximum end, and
     * overlaps a later row iff the very next row starts within it, so no
     * pairwise scan is needed. Malformed (ambiguous) periods are still flagged.
     *
     * @param array<int,array<string,mixed>> $rules
     * @return array<int,true>
     */
    private static function overlappingTaxRuleIndexes(array $rules): array {
        $byCode = [];
        foreach ($rules as $index => $rule) {
            if (($rule['validFrom'] ?? null) !== null) {
                $byCode[(string)$rule['code']][] = [$rule['validFrom'],
                    $rule['validThrough'] ?? '9999-12-31', $index];
            }
        }
        $flagged = [];
        foreach ($byCode as $group) {
            $n = count($group);
            if ($n < 2) {
                continue;
            }
            usort($group, static fn(array $x, array $y): int
                => [$x[0], $x[1], $x[2]] <=> [$y[0], $y[1], $y[2]]);
            $maxEnd = null;
            for ($i = 0; $i < $n; ++$i) {
                if ($maxEnd !== null && $group[$i][0] <= $maxEnd) {
                    $flagged[$group[$i][2]] = true;
                }
                if ($i + 1 < $n && $group[$i + 1][0] <= $group[$i][1]) {
                    $flagged[$group[$i][2]] = true;
                }
                if ($maxEnd === null || $group[$i][1] > $maxEnd) {
                    $maxEnd = $group[$i][1];
                }
            }
        }
        return $flagged;
    }

    /**
     * Exact decimal percent to basis points. null: valid text with precision
     * finer than one basis point (unknown, never rounded); false: not a rate.
     */
    private static function percentToBps(string $percent): int|false|null {
        if (preg_match('/^(\d{1,4})(?:\.(\d{1,12}))?$/D', $percent, $m) !== 1) {
            return false;
        }
        $fraction = $m[2] ?? '';
        if (strlen($fraction) > 2 && rtrim(substr($fraction, 2), '0') !== '') {
            return null;
        }
        $bps = (int)$m[1] * 100 + (int)str_pad(substr($fraction, 0, 2), 2, '0');
        return $bps > 100000 ? false : $bps;
    }

    /**
     * Normalized revision hash of captured tax-rule dependencies, by source id.
     *
     * @param list<array<string,mixed>> $rows mapped tax rule rows
     * @return array<string,string>
     */
    public function taxRevisionHashes(array $rows): array {
        $out = [];
        foreach ($this->normalizeTaxRules(array_values($rows)) as $rule) {
            $out[$rule['sourceId']] = self::rowHash($rule);
        }
        return $out;
    }

    /**
     * Source tax rule ids whose durable mapping was written from a different
     * revision than the one the captured document depends on. A document is
     * never calculated against a mapped rule of another revision.
     *
     * @param list<array<string,mixed>> $taxDependencies
     * @param array<string,array<string,array<string,mixed>>> $existing
     * @return list<string>
     */
    private function taxRevisionMismatches(array $taxDependencies, array $existing): array {
        if ($taxDependencies === []) {
            return [];
        }
        $mismatch = [];
        foreach ($this->taxRevisionHashes($taxDependencies) as $sourceId => $hash) {
            $mapped = $existing['taxRule'][$sourceId] ?? null;
            if ($mapped !== null && !hash_equals((string)$mapped['payload_hash'], $hash)) {
                $mismatch[] = (string)$sourceId;
            }
        }
        return $mismatch;
    }

    /** @return array<string,array<string,array<string,mixed>>> */
    private function existing(int $spaceId, array $batch, ?string $instanceId = null): array {
        $result = ['contact' => [], 'category' => [], 'company' => [], 'account' => [],
            'item' => [], 'taxRule' => [], 'bill' => [], 'salesInvoice' => [],
            'customField' => [], 'customValue' => []];
        $recordColumns = ['source_record_id', 'target_id', 'payload_hash', 'created_at'];
        if ($instanceId !== null) {
            $recordColumns[] = 'source_instance_id';
        }
        if (($batch['company'] ?? null) !== null) {
            $q = $this->db->getQueryBuilder();
            $q->select(...$recordColumns)->from('lfm_records')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('source_system', $q->createNamedParameter($batch['source']['system'])))
                ->andWhere($q->expr()->eq('source_company_id', $q->createNamedParameter($batch['source']['companyId'])))
                ->andWhere($q->expr()->eq('record_kind', $q->createNamedParameter('company')))
                ->andWhere($q->expr()->eq('source_record_id', $q->createNamedParameter($batch['company']['sourceId'])));
            foreach ($q->executeQuery()->fetchAllAssociative() as $record) {
                $result['company'][$record['source_record_id']] = $record;
            }
        }
        foreach (['contact' => 'contacts', 'category' => 'categories',
            'account' => 'accounts', 'item' => 'items',
            'taxRule' => 'taxRules', 'bill' => 'bills',
            'salesInvoice' => 'salesInvoices', 'customField' => 'customFieldDefinitions',
            'customValue' => 'customFieldValues'] as $kind => $field) {
            $ids = array_column($batch[$field] ?? [], 'sourceId');
            // A value resolves its entity and definition only through durable mappings.
            foreach (($batch['customFieldValues'] ?? []) as $customValue) {
                if ($kind === self::CUSTOM_ENTITIES[$customValue['entityKind']]) {
                    $ids[] = $customValue['entitySourceId'];
                } elseif ($kind === 'customField') {
                    $ids[] = $customValue['definitionSourceId'];
                }
            }
            // Documents resolve their party and tax rules only through mappings.
            foreach (['bills' => 'supplierSourceId',
                'salesInvoices' => 'customerSourceId'] as $docField => $partyField) {
                foreach (($batch[$docField] ?? []) as $bill) {
                    if ($kind === 'contact') {
                        $ids[] = $bill[$partyField];
                    } elseif ($kind === 'category' && isset($bill['categorySourceId'])) {
                        $ids[] = $bill['categorySourceId'];
                    } elseif ($kind === 'taxRule') {
                        foreach ($bill['lines'] as $line) {
                            array_push($ids, ...$line['taxRuleSourceIds']);
                        }
                    }
                }
            }
            if ($kind === 'category') {
                $ids = array_merge($ids, array_filter(array_column(
                    $batch['categories'], 'parentSourceId'), static fn($v) => $v !== null));
            }
            $ids = array_values(array_unique($ids));
            if ($ids === []) {
                continue;
            }
            $q = $this->db->getQueryBuilder();
            $q->select(...$recordColumns)->from('lfm_records')
                ->where($q->expr()->eq('space_id',
                    $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('source_system',
                    $q->createNamedParameter($batch['source']['system'])))
                ->andWhere($q->expr()->eq('source_company_id',
                    $q->createNamedParameter($batch['source']['companyId'])))
                ->andWhere($q->expr()->eq('record_kind', $q->createNamedParameter($kind)))
                ->andWhere($q->expr()->in('source_record_id',
                    $q->createNamedParameter($ids, IQueryBuilder::PARAM_STR_ARRAY)));
            foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                $result[$kind][$row['source_record_id']] = $row;
            }
        }
        if ($instanceId !== null) {
            $this->assertOriginsProven($spaceId, $batch, $result, $instanceId);
        }
        // A journal value resolves only the historical journal posted for the source cash
        // transaction of this same source namespace (its key binds system and company). It is
        // not an origin mapping of this importer, so it is never adopted, rewritten or proven
        // as one; it only names the entity that receives the value.
        $journals = [];
        foreach (($batch['customFieldValues'] ?? []) as $customValue) {
            if ($customValue['entityKind'] === 'journal') {
                $journals[] = $customValue['entitySourceId'];
            }
        }
        $result['journal'] = [];
        foreach ($this->journalTargets($spaceId, $batch['source']['system'], $batch['source']['companyId'],
            $journals) as $sourceId => $journalId) {
            $result['journal'][$sourceId] = ['source_record_id' => $sourceId, 'target_id' => $journalId,
                'payload_hash' => null, 'created_at' => null];
        }
        return $result;
    }

    /**
     * Historical journals of source cash transactions (see HistoricalCashPostingService::key).
     *
     * @param list<string> $sourceIds
     * @return array<string,int> source transaction ID => journal ID
     */
    private function journalTargets(int $spaceId, string $system, string $companyId, array $sourceIds): array {
        $byKey = [];
        foreach (array_values(array_unique($sourceIds)) as $sourceId) {
            $byKey[HistoricalCashPostingService::key(HistoricalCashPostingService::TRANSACTION, $system,
                $companyId, (string)$sourceId)] = (string)$sourceId;
        }
        $out = [];
        foreach (array_chunk(array_keys($byKey), 500) as $keys) {
            $q = $this->db->getQueryBuilder();
            $q->select('id', 'external_key')->from('lf_journals')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->in('external_key', $q->createNamedParameter($keys, IQueryBuilder::PARAM_STR_ARRAY)));
            foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                $out[$byKey[(string)$row['external_key']]] = (int)$row['id'];
            }
        }
        return $out;
    }

    /** @return list<string> Custom-field entity kinds an import may carry values for. */
    public static function customEntityKinds(): array {
        return array_keys(self::CUSTOM_ENTITIES);
    }

    /**
     * Read-only: which of the given source entities of one custom-field entity kind already
     * have a destination in this source namespace (journals by their historical key; other
     * kinds by an origin mapping of the verified instance). Used by the staged review to
     * withhold a value whose entity was not imported instead of blocking its whole page.
     *
     * @param list<string> $sourceIds
     * @return array<string,int> source entity ID => destination ID
     */
    public function customEntityTargets(int $spaceId, string $system, string $companyId, string $instanceId,
        string $entityKind, array $sourceIds): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'imports.read');
        if (!isset(self::CUSTOM_ENTITIES[$entityKind]) || $sourceIds === []) {
            return [];
        }
        if ($entityKind === 'journal') {
            return $this->journalTargets($spaceId, $system, $companyId, $sourceIds);
        }
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('strval', $sourceIds))), 500) as $ids) {
            $q = $this->db->getQueryBuilder();
            $q->select('source_record_id', 'target_id')->from('lfm_records')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('source_system', $q->createNamedParameter($system)))
                ->andWhere($q->expr()->eq('source_company_id', $q->createNamedParameter($companyId)))
                ->andWhere($q->expr()->eq('source_instance_id', $q->createNamedParameter($instanceId)))
                ->andWhere($q->expr()->eq('record_kind', $q->createNamedParameter(self::CUSTOM_ENTITIES[$entityKind])))
                ->andWhere($q->expr()->in('source_record_id', $q->createNamedParameter($ids, IQueryBuilder::PARAM_STR_ARRAY)));
            foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                $out[(string)$row['source_record_id']] = (int)$row['target_id'];
            }
        }
        return $out;
    }

    /** Value reasons a staged value page withholds per value instead of refusing the page. */
    private const STAGED_VALUE_WITHHELD = ['custom_field_entity_not_imported',
        'custom_field_definition_not_imported', 'source_record_changed', 'custom_field_value_conflict',
        'invalid_custom_field_value'];

    /**
     * Read-only: the values of one staged custom-field value batch that the plan would refuse
     * for a per-value reason (entity or definition without a durable mapping of the verified
     * instance, a changed source value, an existing different value, a value the destination
     * definition does not accept). The staged review withholds exactly these, so the rest of
     * the page still applies; an identical replay stays unchanged and is never withheld.
     *
     * @return array<string,string> value source ID => first withholding reason
     */
    public function stagedCustomValueWithholds(int $spaceId, string $exportJson, string $instanceId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'imports.read');
        $batch = $this->parse($exportJson);
        if (($batch['customFieldValues'] ?? []) === []) {
            return [];
        }
        $existing = $this->existing($spaceId, $batch, $instanceId);
        $issues = [];
        $records = [];
        $counts = ['new' => 0, 'unchanged' => 0, 'conflict' => 0];
        $this->inspectCustomFields($spaceId, ['customFieldValues' => $batch['customFieldValues']], $existing,
            $issues, $records, $counts);
        $out = [];
        foreach ($issues as $issue) {
            if ($issue['kind'] === 'customValue' && in_array($issue['reason'], self::STAGED_VALUE_WITHHELD, true)) {
                $out[(string)$issue['sourceId']] ??= $issue['reason'];
            }
        }
        return $out;
    }

    /**
     * lfm_records.source_instance_id is explicit provenance, written only by a
     * staged application under a verified binding. In a staged application an
     * origin is reused only when its persisted source_instance_id equals the
     * verified instance: NULL (legacy / unverified writes) and a different
     * instance fail closed. Nothing is inferred from timestamps, amounts or
     * the current binding. The live binding is re-read in the same
     * transaction and must still name the verified instance.
     *
     * @param array<string,array<string,array<string,mixed>>> $existing
     */
    private function assertOriginsProven(int $spaceId, array $batch, array $existing,
        string $instanceId): void {
        $q = $this->db->getQueryBuilder();
        $q->select('instance_id')->from('lfm_source_bindings')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('source_system', $q->createNamedParameter($batch['source']['system'])))
            ->andWhere($q->expr()->eq('source_company_id', $q->createNamedParameter($batch['source']['companyId'])));
        $bound = $q->executeQuery()->fetchOne();
        if ($bound === false || $bound === null) {
            throw new DomainException('source_binding_required');
        }
        if (!hash_equals((string)$bound, $instanceId)) {
            throw new DomainException('source_binding_conflict');
        }
        foreach ($existing as $rows) {
            foreach ($rows as $row) {
                $origin = $row['source_instance_id'] ?? null;
                if (!is_string($origin) || !hash_equals($instanceId, $origin)) {
                    throw new DomainException('source_origin_unproven');
                }
            }
        }
    }

    /**
     * Custom-field definitions and typed values against the destination. A conflicting
     * definition (same entity kind and key with another type, options or required flag),
     * a conflicting value (an existing different value), an unsupported type or entity,
     * a definition-limit overrun, a required-field interaction and an unmapped entity are
     * each a distinct reason; nothing is ever overwritten.
     *
     * @param array<string,mixed> $batch
     * @param array<string,array<string,array<string,mixed>>> $existing
     * @param list<array<string,mixed>> $issues
     * @param list<array<string,mixed>> $records
     * @param array<string,int> $counts
     */
    private function inspectCustomFields(int $spaceId, array $batch, array $existing,
        array &$issues, array &$records, array &$counts): void {
        $definitions = $batch['customFieldDefinitions'] ?? [];
        $values = $batch['customFieldValues'] ?? [];
        if ($definitions === [] && $values === []) {
            return;
        }
        $entityKinds = [];
        foreach ($definitions as $row) {
            $entityKinds[$row['entityKind']] = true;
        }
        foreach ($values as $row) {
            $entityKinds[$row['entityKind']] = true;
        }
        $destination = [];
        $byId = [];
        foreach (array_keys($entityKinds) as $entityKind) {
            $destination[$entityKind] = $this->finance->importCustomFieldDefinitions(
                $spaceId, self::MODULE, (string)$entityKind);
            foreach ($destination[$entityKind] as $definition) {
                $byId[$entityKind][(int)$definition['id']] = $definition;
            }
        }
        $added = [];
        $populated = [];
        foreach ($definitions as $row) {
            $sourceId = $row['sourceId'];
            $entityKind = $row['entityKind'];
            $prior = $existing['customField'][$sourceId] ?? null;
            $status = $prior === null ? 'new'
                : ($prior['payload_hash'] === self::rowHash($row) ? 'unchanged' : 'conflict');
            $reasons = [];
            if ($prior !== null && $status === 'conflict') {
                $reasons[] = 'source_record_changed';
            }
            if (!in_array($row['type'], CustomFieldService::supportedTypes(), true)) {
                $reasons[] = 'custom_field_type_unsupported';
            }
            if ($prior === null && $reasons === []) {
                $match = null;
                foreach ($destination[$entityKind] as $definition) {
                    if ($definition['key'] === $row['key']) {
                        $match = $definition;
                    }
                }
                if ($match !== null) {
                    // Same key: only an identical definition may be adopted.
                    if (!self::sameDefinition($match, $row)) {
                        $reasons[] = 'custom_field_definition_conflict';
                    }
                } else {
                    $added[$entityKind] = ($added[$entityKind] ?? 0) + 1;
                    if (count($destination[$entityKind]) + $added[$entityKind]
                        > self::MAX_CUSTOM_DEFINITIONS) {
                        $reasons[] = 'custom_field_limit';
                    }
                    if ($row['required']) {
                        // A new required field would invalidate every entity that already
                        // exists without a value for it.
                        $populated[$entityKind] ??= $this->finance->importCustomFieldEntities(
                            $spaceId, self::MODULE, $entityKind) !== [];
                        $section = ['contact' => 'contacts', 'item' => 'items', 'bill' => 'bills',
                            'invoice' => 'salesInvoices'][$entityKind] ?? null;
                        $incoming = false;
                        foreach ($section === null ? [] : ($batch[$section] ?? []) as $entityRow) {
                            if (!isset($existing[self::CUSTOM_ENTITIES[$entityKind]][$entityRow['sourceId']])) {
                                $incoming = true;
                                break;
                            }
                        }
                        if ($populated[$entityKind] || $incoming) {
                            $reasons[] = 'required_custom_field_existing_entities';
                        }
                    }
                }
            }
            if ($prior !== null && $status === 'unchanged' && $reasons === []) {
                // A mapping is only unchanged while the exact live definition it points at is
                // still active and identical (same key, type, required flag and options).
                $live = $byId[$entityKind][(int)$prior['target_id']] ?? null;
                if ($live === null || $live['key'] !== $row['key']
                    || !self::sameDefinition($live, $row)) {
                    $reasons[] = 'custom_field_definition_drifted';
                }
            }
            foreach (array_unique($reasons) as $reason) {
                $issues[] = ['kind' => 'customField', 'sourceId' => $sourceId, 'reason' => $reason];
            }
            if ($reasons !== []) {
                $status = 'conflict';
            }
            ++$counts[$status];
            $records[] = ['kind' => 'customField', 'sourceId' => $sourceId, 'status' => $status];
        }
        $definitionRows = [];
        foreach ($definitions as $row) {
            $definitionRows[$row['sourceId']] = $row;
        }
        $entityIds = [];
        foreach ($values as $row) {
            $entity = $existing[self::CUSTOM_ENTITIES[$row['entityKind']]][$row['entitySourceId']] ?? null;
            if ($entity !== null) {
                $entityIds[$row['entityKind']][(int)$entity['target_id']] = true;
            }
        }
        $present = [];
        $stored = [];
        foreach ($entityIds as $entityKind => $set) {
            $ids = array_keys($set);
            $present[$entityKind] = $this->finance->importCustomFieldEntities(
                $spaceId, self::MODULE, (string)$entityKind, $ids);
            $stored[$entityKind] = $this->finance->importCustomFieldValues(
                $spaceId, self::MODULE, (string)$entityKind, $ids);
        }
        foreach ($values as $row) {
            $sourceId = $row['sourceId'];
            $entityKind = $row['entityKind'];
            $prior = $existing['customValue'][$sourceId] ?? null;
            $status = $prior === null ? 'new'
                : ($prior['payload_hash'] === self::rowHash($row) ? 'unchanged' : 'conflict');
            $reasons = [];
            if ($prior !== null && $status === 'conflict') {
                $reasons[] = 'source_record_changed';
            }
            $entity = $existing[self::CUSTOM_ENTITIES[$entityKind]][$row['entitySourceId']] ?? null;
            $mapped = $existing['customField'][$row['definitionSourceId']] ?? null;
            if ($entity === null) {
                $reasons[] = 'custom_field_entity_not_imported';
            } elseif (!isset($present[$entityKind][(int)$entity['target_id']])) {
                $reasons[] = 'custom_field_entity_target_missing';
            }
            if ($mapped === null) {
                $reasons[] = 'custom_field_definition_not_imported';
            } else {
                $definition = $byId[$entityKind][(int)$mapped['target_id']] ?? null;
                if ($definition === null) {
                    $reasons[] = 'custom_field_definition_target_missing';
                } elseif ($definition['type'] !== $row['type']) {
                    $reasons[] = 'custom_field_value_type_mismatch';
                } elseif ($definition['active'] !== true) {
                    $reasons[] = 'custom_field_definition_inactive';
                } elseif (!CustomFieldService::acceptsExactly($definition['type'],
                    $definition['options'], $row['value'])) {
                    $reasons[] = 'invalid_custom_field_value';
                } elseif ($prior === null && $entity !== null
                    && isset($present[$entityKind][(int)$entity['target_id']])) {
                    $current = $stored[$entityKind][(int)$entity['target_id']][(string)$definition['id']] ?? null;
                    if ($current !== null && $current !== $row['value']) {
                        $reasons[] = 'custom_field_value_conflict';
                    }
                } elseif ($prior !== null && $status === 'unchanged' && $entity !== null
                    && isset($present[$entityKind][(int)$entity['target_id']])) {
                    // Mapped and unchanged only while the live typed value on the mapped
                    // target is still exactly the mapped one (cleared or changed = drift).
                    $current = $stored[$entityKind][(int)$entity['target_id']][(string)$definition['id']] ?? null;
                    $sourceDefinition = $definitionRows[$row['definitionSourceId']] ?? null;
                    if ($current === null || $current !== $row['value']
                        || ($sourceDefinition !== null && $definition['key'] !== $sourceDefinition['key'])) {
                        $reasons[] = 'custom_field_value_drifted';
                    }
                }
            }
            foreach (array_unique($reasons) as $reason) {
                $issues[] = ['kind' => 'customValue', 'sourceId' => $sourceId, 'reason' => $reason];
            }
            if ($reasons !== []) {
                $status = 'conflict';
            }
            ++$counts[$status];
            $records[] = ['kind' => 'customValue', 'sourceId' => $sourceId, 'status' => $status];
        }
    }

    /** @return array<string,mixed> */
    private function inspect(int $spaceId, array $batch, array $existing,
        int $destinationCompanyId = 0): array {
        $issues = [];
        $records = [];
        $counts = ['new' => 0, 'unchanged' => 0, 'conflict' => 0];
        if (($batch['company'] ?? null) !== null) {
            $row = $batch['company'];
            $prior = $existing['company'][$row['sourceId']] ?? null;
            $status = $prior === null ? 'new'
                : ($prior['payload_hash'] === self::rowHash($row) ? 'unchanged' : 'conflict');
            // An explicitly selected destination company is never created, so
            // its tax ID cannot collide with a proposed create.
            if ($status === 'new' && $destinationCompanyId === 0 && $row['taxId'] !== null
                && $this->finance->importCompanyTaxIdInUse(
                    $spaceId, self::MODULE, $row['country'], $row['taxId'])) {
                $status = 'conflict';
                $issues[] = ['kind' => 'company', 'sourceId' => $row['sourceId'],
                    'reason' => 'company_tax_id_in_use'];
            }
            if ($status === 'new' && $destinationCompanyId === 0
                && ($block = $this->finance->importCompanyCreateBlock($spaceId, self::MODULE)) !== null) {
                $status = 'conflict';
                $issues[] = ['kind' => 'company', 'sourceId' => $row['sourceId'],
                    'reason' => $block];
            }
            if ($status === 'conflict' && $prior !== null) {
                $issues[] = ['kind' => 'company', 'sourceId' => $row['sourceId'],
                    'reason' => 'source_record_changed'];
            }
            ++$counts[$status];
            $records[] = ['kind' => 'company', 'sourceId' => $row['sourceId'], 'status' => $status];
        }
        $incomingBankAccounts = $batch['accounts'] ?? [];
        $existingBankCodes = $this->finance->importLiquidAccountCodes($spaceId,
            self::MODULE, array_column($incomingBankAccounts, 'code'));
        $spaceCurrency = $incomingBankAccounts === [] ? null
            : $this->finance->currency($spaceId, self::MODULE);
        $mappedAccountIds = array_values(array_map(static fn(array $v): int =>
            (int)$v['target_id'], $existing['account']));
        $snapshots = [];
        if ($mappedAccountIds !== []) {
            $snapshotQ = $this->db->getQueryBuilder();
            $snapshotQ->select('target_account_id')->from('lfm_liquid_origins')
                ->where($snapshotQ->expr()->eq('space_id',
                    $snapshotQ->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($snapshotQ->expr()->in('target_account_id',
                    $snapshotQ->createNamedParameter($mappedAccountIds,
                        IQueryBuilder::PARAM_INT_ARRAY)));
            foreach ($snapshotQ->executeQuery()->fetchAllAssociative() as $s) {
                $snapshots[(int)$s['target_account_id']] = true;
            }
        }
        foreach ($incomingBankAccounts as $row) {
            $prior = $existing['account'][$row['sourceId']] ?? null;
            $status = $prior === null ? 'new'
                : ($prior['payload_hash'] === self::rowHash($row)
                    ? 'unchanged' : 'conflict');
            if ($status === 'new' && isset($existingBankCodes[$row['code']])) {
                $status = 'conflict';
                $issues[] = ['kind' => 'account', 'sourceId' => $row['sourceId'],
                    'reason' => 'account_code_in_use'];
            }
            if ($row['currency'] === $spaceCurrency
                && CurrencyMetadata::readMetadata($spaceCurrency)['currencyPrecision'] === null) {
                $status = 'conflict';
                $issues[] = ['kind' => 'account', 'sourceId' => $row['sourceId'],
                    'reason' => 'unsupported_currency'];
            }
            if ($row['currency'] !== $spaceCurrency) {
                $status = 'conflict';
                $issues[] = ['kind' => 'account', 'sourceId' => $row['sourceId'],
                    'reason' => 'currency_mismatch'];
            }
            if ($prior !== null && $prior['payload_hash'] !== self::rowHash($row)) {
                $issues[] = ['kind' => 'account', 'sourceId' => $row['sourceId'],
                    'reason' => 'source_record_changed'];
            }
            if ($prior !== null && (
                ($existingBankCodes[$row['code']] ?? null) !== (int)$prior['target_id']
                || !isset($snapshots[(int)$prior['target_id']])
            )) {
                $status = 'conflict';
                $issues[] = ['kind' => 'account', 'sourceId' => $row['sourceId'],
                    'reason' => 'source_target_mapping_damaged'];
            }
            ++$counts[$status];
            $records[] = ['kind' => 'account', 'sourceId' => $row['sourceId'],
                'status' => $status];
        }

        $incomingItems = $batch['items'] ?? [];
        if ($incomingItems !== []) {
            $itemSkus = $this->finance->importItemSkus($spaceId, self::MODULE,
                array_column($incomingItems, 'sku'));
            $itemCurrency = $this->finance->currency($spaceId, self::MODULE);
            $itemScale = CurrencyMetadata::readMetadata($itemCurrency)['currencyPrecision'];
            $itemFieldRequired = $this->finance->importItemRequiresCustomField($spaceId, self::MODULE);
            foreach ($incomingItems as $row) {
                $sourceId = $row['sourceId'];
                $prior = $existing['item'][$sourceId] ?? null;
                $status = $prior === null ? 'new'
                    : ($prior['payload_hash'] === self::rowHash($row) ? 'unchanged' : 'conflict');
                $reasons = [];
                if ($prior !== null && $status === 'conflict') {
                    $reasons[] = 'source_record_changed';
                }
                if ($prior === null && isset($itemSkus[$row['sku']])) {
                    $reasons[] = 'item_sku_in_use';
                }
                if ($prior === null && $itemFieldRequired) {
                    $reasons[] = 'required_item_custom_field';
                }
                // Exact scale: the source amounts are minor units of the source
                // currency scale, so currency and scale must both match the
                // destination or the amounts would silently change value.
                if ($row['currency'] !== $itemCurrency) {
                    $reasons[] = 'currency_mismatch';
                } elseif ($itemScale === null) {
                    $reasons[] = 'unsupported_currency';
                } elseif ($row['currencyScale'] !== $itemScale) {
                    $reasons[] = 'currency_scale_mismatch';
                }
                foreach (array_unique($reasons) as $reason) {
                    $issues[] = ['kind' => 'item', 'sourceId' => $sourceId, 'reason' => $reason];
                }
                if ($reasons !== []) {
                    $status = 'conflict';
                }
                ++$counts[$status];
                $records[] = ['kind' => 'item', 'sourceId' => $sourceId, 'status' => $status];
            }
        }
        $incomingTaxRules = $batch['taxRules'] ?? [];
        $batchOverlaps = self::overlappingTaxRuleIndexes($incomingTaxRules);
        foreach ($incomingTaxRules as $index => $row) {
            $sourceId = $row['sourceId'];
            $prior = $existing['taxRule'][$sourceId] ?? null;
            $status = $prior === null ? 'new'
                : ($prior['payload_hash'] === self::rowHash($row) ? 'unchanged' : 'conflict');
            $reasons = [];
            if ($prior !== null && $status === 'conflict') {
                $reasons[] = 'source_record_changed';
            }
            if ($row['validFrom'] === null || $row['sourceRef'] === null) {
                $reasons[] = 'tax_validity_unknown';
            }
            if ($row['kind'] === null || $row['inclusive'] === null) {
                $reasons[] = 'tax_classification_unknown';
            }
            if ($row['rateBps'] === null) {
                $reasons[] = 'tax_precision_unknown';
            }
            if ($row['kind'] === 'withholding' && $row['inclusive'] === true) {
                $reasons[] = 'tax_withholding_inclusive';
            }
            if ($prior === null && $reasons === []) {
                $block = $this->finance->importTaxRuleBlock($spaceId, self::MODULE,
                    $row['code'], $row['validFrom'], $row['validThrough']);
                if ($block !== null) {
                    $reasons[] = $block;
                }
                // Revisions of one code in the same batch may not overlap either.
                if (isset($batchOverlaps[$index])) {
                    $reasons[] = 'tax_period_overlap';
                }
            }
            foreach (array_unique($reasons) as $reason) {
                $issues[] = ['kind' => 'taxRule', 'sourceId' => $sourceId, 'reason' => $reason];
            }
            if ($reasons !== []) {
                $status = 'conflict';
            }
            ++$counts[$status];
            $records[] = ['kind' => 'taxRule', 'sourceId' => $sourceId, 'status' => $status];
        }

        $this->inspectCustomFields($spaceId, $batch, $existing, $issues, $records, $counts);

        // Purchase bills and sales invoices share one evidence contract; sales
        // reasons carry the "invoice_" prefix instead of "bill_".
        foreach ([['bill', 'bills', 'supplierSourceId', 'contact'],
            ['salesInvoice', 'salesInvoices', 'customerSourceId', 'invoice']] as
            [$docKind, $docField, $partyField, $nativeKind]) {
        $incomingBills = $batch[$docField] ?? [];
        $reasonPrefix = fn(string $r): string => $docKind === 'bill' ? $r
            : ($r === 'bill_supplier_not_imported' ? 'invoice_customer_not_imported'
                : (str_starts_with($r, 'bill_') ? 'invoice_' . substr($r, 5) : $r));
        if ($incomingBills !== []) {
            $billCurrency = $this->finance->currency($spaceId, self::MODULE);
            $billScale = CurrencyMetadata::readMetadata($billCurrency)['currencyPrecision'];
            $supplierTargets = array_values(array_unique(array_map(
                static fn(array $b): int => (int)($existing['contact'][$b[$partyField]]['target_id'] ?? 0),
                $incomingBills)));
            $liveSuppliers = [];
            $supplierQ = $this->db->getQueryBuilder();
            $supplierQ->select('id')->from('lf_contacts')
                ->where($supplierQ->expr()->eq('space_id',
                    $supplierQ->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($supplierQ->expr()->in('id', $supplierQ->createNamedParameter(
                    $supplierTargets, IQueryBuilder::PARAM_INT_ARRAY)));
            // Historical documents verify the party in THIS workspace whether
            // it is active or archived (never reactivated); live drafts keep
            // requiring an active contact in InvoiceService.
            foreach ($supplierQ->executeQuery()->fetchAllAssociative() as $live) {
                $liveSuppliers[(int)$live['id']] = true;
            }
            $seenNumbers = [];
            foreach ($incomingBills as $row) {
                $sourceId = $row['sourceId'];
                $prior = $existing[$docKind][$sourceId] ?? null;
                $status = $prior === null ? 'new'
                    : ($prior['payload_hash'] === self::rowHash($row) ? 'unchanged' : 'conflict');
                $reasons = self::billStatusReasons($row);
                if ($row['paidMinor'] !== null && $row['paidMinor'] > $row['totalMinor']) {
                    $reasons[] = 'bill_payment_inconsistent';
                }
                if ($status === 'conflict') {
                    $reasons[] = 'source_record_changed';
                }
                if ($row['currency'] !== $billCurrency) {
                    $reasons[] = 'currency_mismatch';
                } elseif ($billScale === null) {
                    $reasons[] = 'unsupported_currency';
                } elseif ($row['currencyScale'] !== $billScale) {
                    $reasons[] = 'currency_scale_mismatch';
                }
                if ($row['dueOn'] < $row['issueOn']) {
                    $reasons[] = 'bill_period_invalid';
                }
                if (isset($seenNumbers[$row['number']])) {
                    $reasons[] = 'bill_number_in_use';
                }
                $seenNumbers[$row['number']] = true;
                if ($prior === null) {
                    $supplier = $existing['contact'][$row[$partyField]] ?? null;
                    if ($supplier === null || !isset($liveSuppliers[(int)$supplier['target_id']])) {
                        $reasons[] = 'bill_supplier_not_imported';
                    }
                    $relationsMissing = false;
                    if (isset($row['categorySourceId'])
                        && !isset($existing['category'][$row['categorySourceId']])) {
                        $reasons[] = 'bill_category_not_imported';
                        $relationsMissing = true;
                    }
                    foreach ($row['lines'] as $line) {
                        foreach ($line['taxRuleSourceIds'] as $taxSourceId) {
                            if (!isset($existing['taxRule'][$taxSourceId])) {
                                $reasons[] = 'bill_tax_rule_not_imported';
                                $relationsMissing = true;
                            }
                        }
                        if (!is_int($line['quantity'])) {
                            $reasons[] = 'bill_quantity_unsupported';
                            $relationsMissing = true;
                        }
                    }
                    $block = $this->finance->importBillBlock($spaceId, self::MODULE,
                        $row['number'], $batch['source']['system'],
                        $batch['source']['companyId'], $sourceId,
                        $docKind === 'bill' ? 'bill' : 'invoice');
                    if ($this->finance->importBillRequiresCustomField($spaceId, self::MODULE,
                        $docKind === 'bill' ? 'bill' : 'invoice')) {
                        $reasons[] = 'required_custom_field';
                    }
                    if ($block !== null) {
                        $reasons[] = $block;
                    } elseif (!$relationsMissing && !in_array('bill_supplier_not_imported', $reasons, true)) {
                        // Exact amounts: the source totals must equal what the
                        // native calculator will store; nothing is rounded.
                        $lines = self::nativeBillLines($row, $existing);
                        $calculated = $lines === null ? ['totals' => null,
                            'reason' => 'bill_calculation_rejected']
                            : $this->finance->importBillTotals($spaceId, self::MODULE,
                                $row['issueOn'], $lines, $row['country'], $row['region']);
                        if ($calculated['totals'] === null) {
                            $reasons[] = $calculated['reason'];
                        } elseif ($calculated['totals']['totalMinor'] !== $row['totalMinor']
                            || ($row['subtotalMinor'] !== null
                                && $calculated['totals']['baseMinor'] !== $row['subtotalMinor'])
                            || ($row['taxMinor'] !== null
                                && $calculated['totals']['taxMinor'] !== $row['taxMinor'])
                            || (isset($row['withheldMinor'])
                                && $calculated['totals']['withheldMinor'] !== $row['withheldMinor'])) {
                            $reasons[] = 'bill_total_mismatch';
                        }
                    }
                }
                $reasons = array_map($reasonPrefix, $reasons);
                foreach (array_unique($reasons) as $reason) {
                    $issues[] = ['kind' => $docKind, 'sourceId' => $sourceId, 'reason' => $reason];
                }
                if ($reasons !== []) {
                    $status = 'conflict';
                }
                ++$counts[$status];
                $records[] = ['kind' => $docKind, 'sourceId' => $sourceId, 'status' => $status];
            }
        }
        }

        $codeMap = [];
        foreach ($batch['categories'] as $category) {
            $codeMap[$category['sourceId']] = $category;
        }

        $allAccountCodes = array_values(array_unique(array_filter(array_column(
            $batch['categories'], 'accountCode'), static fn($v) => $v !== null)));
        $accounts = $this->finance->importAccountCodes($spaceId, self::MODULE, $allAccountCodes);
        $targetCategoryCodes = $this->finance->importCategoryCodes($spaceId, self::MODULE,
            array_column($batch['categories'], 'code'));
        // The native contact create rule: an active required custom field cannot
        // be satisfied by this export format, so new contacts cannot be written.
        $contactFieldRequired = ($batch['contacts'] ?? []) !== []
            && $this->finance->importContactRequiresCustomField($spaceId, self::MODULE);
        foreach (['contact' => 'contacts', 'category' => 'categories'] as $kind => $field) {
            foreach ($batch[$field] as $row) {
                $sourceId = $row['sourceId'];
                $prior = $existing[$kind][$sourceId] ?? null;
                $status = $prior === null ? 'new'
                    : (self::sameRow($prior['payload_hash'], $row) ? 'unchanged' : 'conflict');
                if ($status === 'conflict') {
                    $issues[] = ['kind' => $kind, 'sourceId' => $sourceId,
                        'reason' => 'source_record_changed'];
                }
                if ($kind === 'contact' && $status === 'new' && $contactFieldRequired) {
                    $status = 'conflict';
                    $issues[] = ['kind' => $kind, 'sourceId' => $sourceId,
                        'reason' => 'required_contact_custom_field'];
                }
                if ($kind === 'category') {
                    if ($status === 'new' && isset($targetCategoryCodes[$row['code']])) {
                        $status = 'conflict';
                        $issues[] = ['kind' => $kind, 'sourceId' => $sourceId,
                            'reason' => 'category_code_in_use'];
                    }
                    $parent = $row['parentSourceId'];
                    if ($parent !== null && !isset($codeMap[$parent])
                        && !isset($existing['category'][$parent])) {
                        $status = 'conflict';
                        $issues[] = ['kind' => $kind, 'sourceId' => $sourceId,
                            'reason' => 'parent_not_imported'];
                    }
                    if ($parent !== null && isset($codeMap[$parent])
                        && $codeMap[$parent]['kind'] !== $row['kind']) {
                        $status = 'conflict';
                        $issues[] = ['kind' => $kind, 'sourceId' => $sourceId,
                            'reason' => 'incompatible_parent_kind'];
                    }
                    $accountCode = $row['accountCode'];
                    if ($accountCode !== null) {
                        $account = $accounts[$accountCode] ?? null;
                        if ($account === null || $account['class'] !== (
                            $row['kind'] === 'income' ? 'revenue' : 'expense')) {
                            $status = 'conflict';
                            $issues[] = ['kind' => $kind, 'sourceId' => $sourceId,
                                'reason' => 'account_not_found_or_incompatible'];
                        }
                    }
                }
                ++$counts[$status];
                $records[] = ['kind' => $kind, 'sourceId' => $sourceId, 'status' => $status,
                    ...($kind === 'contact' && isset($row['profile']) ? ['profile' => $row['profile']] : []),
                    ...($kind === 'contact' && ($row['active'] ?? true) === false ? ['active' => false] : [])];
            }
        }

        // Full parent cycle detection, regardless of original category order.
        foreach ($codeMap as $category) {
            $walked = [];
            $cursor = $category['sourceId'];
            for ($step = 0; $cursor !== null && $step <= self::MAX_RECORDS; ++$step) {
                if (isset($walked[$cursor])) {
                    $issues[] = ['kind' => 'category', 'sourceId' => $category['sourceId'],
                        'reason' => 'parent_cycle'];
                    break;
                }
                $walked[$cursor] = true;
                $cursor = $codeMap[$cursor]['parentSourceId'] ?? null;
            }
        }
        // Rules CategoryService enforces on create, checked before any batch
        // commits: the same ancestor depth limit (including live ancestors of an
        // already-mapped parent) and a compatible, active live parent.
        $cycleMembers = [];
        foreach ($issues as $issue) {
            if ($issue['reason'] === 'parent_cycle') {
                $cycleMembers[$issue['sourceId']] = true;
            }
        }
        // Row lookups and chain lengths are memoized for this inspection only.
        $cache = ['live' => [], 'nodes' => []];
        $recordIndex = [];
        foreach ($records as $index => $record) {
            $recordIndex[$record['kind'] . "\0" . $record['sourceId']] = $index;
        }
        // A record that fails a late check is a conflict in the preview too.
        $conflictCategory = function (string $sourceId, string $reason) use (&$issues,
            &$records, &$counts, $recordIndex): void {
            $issues[] = ['kind' => 'category', 'sourceId' => $sourceId, 'reason' => $reason];
            $index = $recordIndex['category' . "\0" . $sourceId] ?? null;
            if ($index !== null && $records[$index]['status'] === 'new') {
                $records[$index]['status'] = 'conflict';
                --$counts['new'];
                ++$counts['conflict'];
            }
        };
        foreach ($batch['categories'] as $category) {
            $parent = $category['parentSourceId'];
            if ($parent === null || isset($existing['category'][$category['sourceId']])
                || isset($cycleMembers[$category['sourceId']])) {
                continue;
            }
            if (isset($existing['category'][$parent])) {
                $live = $this->liveCategory($spaceId,
                    (int)$existing['category'][$parent]['target_id'], $cache);
                // An archived (inactive) parent is kept as the source had it: imports are history.
                if ($live !== null && $live['kind'] !== $category['kind']) {
                    $conflictCategory($category['sourceId'], 'incompatible_parent_kind');
                }
            }
            // The native category list resolves the category itself plus its
            // ancestors in at most 48 steps: the parent chain may hold 47 nodes.
            // A leaf with its own ledger account never walks to the root, so
            // native create's 48 ancestors are enough for it.
            $maxParents = $category['accountCode'] !== null ? 48 : 47;
            if ($this->chainNodes($spaceId, $codeMap, $existing, $parent, $cache) > $maxParents) {
                $conflictCategory($category['sourceId'], 'category_depth_exceeded');
            }
        }
        return [
            'source' => $batch['source'],
            'previewHash' => $batch['digest'],
            'total' => count($records),
            'counts' => $counts, 'records' => $records, 'issues' => $issues,
            'ready' => $issues === [],
            // Internal-only field; removed by the controller before returning.
            '_account_map' => $accounts,
        ];
    }

    /** Nodes in the chain from this source category to its root (new or already mapped). */
    private function chainNodes(int $spaceId, array $codeMap, array $existing,
        string $sourceId, array &$cache, int $guard = 0): int {
        if ($guard > self::MAX_RECORDS + 2) {
            return 99;
        }
        if (isset($existing['category'][$sourceId])) {
            if (isset($cache['nodes'][$sourceId])) {
                return $cache['nodes'][$sourceId];
            }
            $result = 99;
            $cursor = (int)$existing['category'][$sourceId]['target_id'];
            for ($nodes = 0; $nodes < 50; ++$nodes) {
                $row = $this->liveCategory($spaceId, $cursor, $cache);
                if ($row === null) {
                    $result = $nodes;
                    break;
                }
                if ($row['parent_id'] === null) {
                    $result = $nodes + 1;
                    break;
                }
                $cursor = (int)$row['parent_id'];
            }
            return $cache['nodes'][$sourceId] = $result;
        }
        if (!isset($codeMap[$sourceId])) {
            return 0;
        }
        $parent = $codeMap[$sourceId]['parentSourceId'];
        return 1 + ($parent === null ? 0
            : $this->chainNodes($spaceId, $codeMap, $existing, $parent, $cache, $guard + 1));
    }

    /** @return array<string,mixed>|null */
    private function liveCategory(int $spaceId, int $id, array &$cache): ?array {
        if (array_key_exists($id, $cache['live'])) {
            return $cache['live'][$id];
        }
        $q = $this->db->getQueryBuilder();
        $q->select('kind', 'active', 'parent_id')->from('lf_categories')
            ->where($q->expr()->eq('space_id',
                $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        return $cache['live'][$id] = ($row === false ? null : $row);
    }

    private function record(int $spaceId, array $batch, string $kind,
        array $row, int $targetId, ?string $instanceId = null): void {
        // NULL provenance (the default) means instance-unverified.
        $this->insert('lfm_records', ($instanceId === null ? []
            : ['source_instance_id' => $instanceId]) + [
            'space_id' => $spaceId,
            'source_system' => $batch['source']['system'],
            'source_company_id' => $batch['source']['companyId'],
            'record_kind' => $kind,
            'source_record_id' => $row['sourceId'],
            'target_id' => $targetId,
            'payload_hash' => self::rowHash($row),
            'created_by' => $this->actor(),
            'created_at' => time(),
        ]);
    }

    /** @param array<string,int|string|null> $values */
    private function insert(string $table, array $values): void {
        $q = $this->db->getQueryBuilder();
        $params = [];
        foreach ($values as $name => $value) {
            $params[$name] = $q->createNamedParameter($value,
                is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR);
        }
        $q->insert($table)->values($params)->executeStatement();
    }

    private function actor(): string {
        $uid = $this->session->getUser()?->getUID();
        if ($uid === null || $uid === '') {
            throw new DomainException('authentication_required');
        }
        return $uid;
    }

    private static function rowHash(array $row): string {
        // A contact billing address is profile data, not identity: it stays out of the hash, so a source
        // that starts sending addresses replays its contacts unchanged and fills the missing address.
        // Without other profile data the row hashes exactly as a row that never had a profile.
        if (isset($row['profile']['billingAddress'])) {
            unset($row['profile']['billingAddress']);
            if ($row['profile'] === []) {
                unset($row['profile']);
            }
        }
        return self::storedRowHash($row);
    }

    /** The row hash as stored before contact billing addresses left it (document notes already out). */
    private static function storedRowHash(array $row): string {
        // Document notes are free-text evidence, not identity or amounts: they stay out of the hash, so a
        // source that starts sending them replays its documents unchanged and fills the missing notes.
        unset($row['notes']);
        return hash('sha256', json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /**
     * True when a stored mapping hash is this row: the current hash, or the hash a contact imported
     * with its billing address got before addresses left the hash (so that contact stays unchanged).
     */
    private static function sameRow(mixed $stored, array $row): bool {
        return hash_equals((string)$stored, self::rowHash($row))
            || hash_equals((string)$stored, self::storedRowHash($row));
    }

    /**
     * The billing address of a contact imported before its source sent one: written once, only while
     * the contact has no billing address at all (never overwritten, no other field touched), on the
     * contact of this workspace that the mapping points at.
     *
     * @param array<string,string> $address normalized ContactProfile billing address
     */
    private function fillMissingBillingAddress(int $spaceId, int $contactId, array $address): bool {
        $columns = array_filter(ContactProfile::patch(['billingAddress' => $address]),
            static fn(?string $v): bool => $v !== null);
        if ($columns === []) {
            return false;
        }
        $q = $this->db->getQueryBuilder();
        $q->update('lf_contacts');
        foreach ($columns as $column => $value) {
            $q->set($column, $q->createNamedParameter($value));
        }
        $q->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($contactId, IQueryBuilder::PARAM_INT)));
        foreach (ContactProfile::addressColumns('billingAddress') as $column) {
            $q->andWhere($q->expr()->isNull($column));
        }
        return $q->executeStatement() === 1;
    }

    private static function identifier(mixed $value, int $limit): bool {
        return is_string($value) && strlen($value) <= $limit
            && preg_match('/^[A-Za-z0-9_.:-]+$/D', $value) === 1;
    }

    private static function nullableIdentifier(mixed $value, int $limit): ?string {
        if ($value === null) {
            return null;
        }
        if (!self::identifier($value, $limit)) {
            throw new DomainException('invalid_import_category');
        }
        return $value;
    }

    private static function nullableText(mixed $value, int $limit): ?string {
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw new DomainException('invalid_import_contact');
        }
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (mb_strlen($value) > $limit) {
            throw new DomainException('invalid_import_contact');
        }
        return $value;
    }

    private static function onlyKeys(array $object, array $allowed): bool {
        return array_diff(array_keys($object), $allowed) === [];
    }
}
