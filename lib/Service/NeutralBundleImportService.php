<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use JsonException;
use OCA\LibreFinance\Domain\Banking\StatementClosingService;
use OCA\LibreFinance\Domain\Reports\MemberCapitalPositionService;
use OCA\LibreFinance\Domain\Currency\CurrencyMetadata;
use OCA\LibreFinance\Import\Interchange\BundleValidator;
use OCA\LibreFinance\Import\Interchange\NeutralRecordLayout;
use OCA\LibreFinance\Import\Interchange\NeutralRecordLayoutValidator;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCP\DB\QueryBuilder\IQueryBuilder;

/**
 * Connects a verified librefinance.interchange.v1 bundle to the existing
 * normalized mapping-plan / confirm / apply workflow (issue #369).
 *
 * It maps only the neutral layouts documented in docs/MIGRATION-MAPPING-V1.md
 * (accounts, categories, items, contacts, bills with bill_lines), emits
 * deterministic dependency-ordered librefinance.normalized.v1 batches and hands
 * each batch to ImportService, which keeps all per-batch plan, confirmation and
 * apply authority. This service owns no table and posts nothing: no journal,
 * payment, settlement, reconciliation or fiscal action. Every absent amount,
 * status or reference stays absent (never zero, never inferred) and every gap is
 * returned as its own diagnostic.
 */
final class NeutralBundleImportService {
    public const REVIEW_FORMAT = 'librefinance.neutral-import-review.v1';
    public const INVENTORY_FORMAT = 'librefinance.currency-inventory.v1';
    /** Fixed page cap of the currency inventory evidence rows; never silently exceeded. */
    public const MAX_INVENTORY_ROWS = 500;
    private const MODULE = 'librefinance_import';
    private const NORMALIZED = 'librefinance.normalized.v1';
    private const MAX_RECORDS = 100;
    // Native staging limits (MovementImportService / TransferImportService).
    private const MOVEMENT_BATCH_RECORDS = 100;
    private const TRANSFER_BATCH_RECORDS = 50;
    private const IMPORT_MAX_BYTES = 131072;
    private const MAX_BYTES = 131072;
    private const MAX_SCALE = 8;
    /** Largest scale BundleValidator accepts as verified transport evidence (inventory only). */
    private const MAX_DECLARED_SCALE = 9;
    /** Statuses the destination plan recognizes; any other value is withheld, never mapped. */
    private const BILL_STATUSES = ['open', 'partial', 'paid', 'draft', 'cancelled'];
    private const MAX_DIAGNOSTICS = 2000;
    private const SUPPORTED = ['accounts', 'contacts', 'categories', 'items', 'tax_rules', 'bills', 'bill_lines',
        'invoices', 'invoice_lines', 'custom_field_definitions', 'custom_field_values'];
    /** Optional collections: their absence is not a coverage gap and leaves earlier bundles unchanged. */
    private const OPTIONAL = ['tax_rules', 'invoices', 'invoice_lines', 'custom_field_definitions',
        'custom_field_values'];
    /**
     * Native entity kinds a custom field may be imported for, with the mapped section of their
     * entities. A journal has no section: its entity is the historical journal of an imported
     * source cash transaction (an effect), resolved by the destination plan, never here.
     */
    private const CUSTOM_ENTITIES = ['contact' => 'contacts', 'item' => 'items', 'bill' => 'bills',
        'invoice' => 'salesInvoices', 'journal' => null];
    private const MAX_CUSTOM_DEFINITIONS = 30;
    /** Financial-effect layouts: applied only by effectsApply, never through the normalized batches. */
    public const EFFECTS = ['movements', 'transfer_legs', 'settlements', 'payments', 'reconciliations',
        'statement_closings', 'member_capital_positions'];
    public const EFFECTS_FORMAT = 'librefinance.neutral-effects.v1';
    /** Dependency order of the normalized sections: tax rules always precede bills and sales invoices. */
    private const SECTIONS = ['accounts' => 0, 'contacts' => 1, 'categories' => 2, 'items' => 3,
        'taxRules' => 4, 'bills' => 5, 'salesInvoices' => 6,
        // Custom fields follow every entity they reference: definitions first, then values.
        'customFieldDefinitions' => 7, 'customFieldValues' => 8];
    private const TAX_KINDS = ['vat', 'sales', 'withholding', 'other'];
    private const MAX_TAX_RULES_PER_LINE = 10;
    private const KNOWN = [
        'accounts' => ['code', 'name', 'kind', 'enabled', 'bank_name', 'number', 'balance_as_of'],
        'contacts' => ['name', 'kind', 'email', 'tax_id', 'contact_person', 'phone', 'website',
            'billing_line1', 'billing_line2', 'billing_city', 'billing_region', 'billing_postal_code',
            'billing_country', 'shipping_line1', 'shipping_line2', 'shipping_city', 'shipping_region',
            'shipping_postal_code', 'shipping_country'],
        'categories' => ['code', 'name', 'kind', 'account_code', 'color'],
        'items' => ['sku', 'name', 'kind', 'enabled', 'description', 'unit_code', 'unit_label'],
        'bills' => ['number', 'issue_on', 'due_on', 'status', 'country', 'region', 'reference',
            'source_number', 'notes', 'order_reference', 'order_reference_verified',
            'rounding_adjustment_minor', 'rounding_adjustment_description', 'source_deleted_at'],
        'bill_lines' => ['description', 'quantity', 'tax_evidence', 'recorded_withholdings'],
        'invoices' => ['number', 'issue_on', 'due_on', 'status', 'country', 'region', 'reference',
            'source_number', 'notes', 'order_reference', 'order_reference_verified',
            'rounding_adjustment_minor', 'rounding_adjustment_description', 'source_deleted_at'],
        'invoice_lines' => ['description', 'quantity', 'tax_evidence', 'recorded_withholdings'],
        'tax_rules' => ['code', 'label', 'country', 'region', 'kind', 'tax_kind', 'rate_bps', 'inclusive',
            'valid_from', 'valid_through', 'source_ref'],
        'custom_field_definitions' => ['key', 'label', 'field_type', 'entity_kind', 'required', 'options'],
        'custom_field_values' => ['entity_kind', 'entity_id', 'definition_key', 'value'],
    ];
    private const ROLES = [
        'accounts' => ['opening_balance', 'current_balance'],
        'items' => ['unit_price', 'sale_price', 'purchase_price'],
        'bills' => ['total', 'subtotal', 'tax', 'paid', 'withheld'],
        'bill_lines' => ['unit_price', 'discount'],
        'invoices' => ['total', 'subtotal', 'tax', 'paid', 'withheld'],
        'invoice_lines' => ['unit_price', 'discount'],
        'contacts' => [], 'categories' => [], 'tax_rules' => [],
        'custom_field_definitions' => [], 'custom_field_values' => [],
    ];

    public function __construct(
        private FinanceApi $finance,
        private SourceInstanceBindingService $bindings,
        private ImportService $import,
        private BundleValidator $validator = new BundleValidator(),
        private ?MovementImportService $movements = null,
        private ?TransferImportService $transfers = null,
        private ?object $invoices = null,
        private ?object $banking = null,
        private ?\OCP\IDBConnection $db = null,
        private ?object $evidence = null,
    ) {}

    /** Native evidence service (observeFiles and confirm) of the existing Files evidence contract. */
    private function evidence(): object {
        return $this->evidence ??= \OCP\Server::get(EvidenceService::class);
    }

    private function db(): \OCP\IDBConnection {
        return $this->db ??= \OCP\Server::get(\OCP\IDBConnection::class);
    }

    private function movements(): MovementImportService {
        return $this->movements ??= \OCP\Server::get(MovementImportService::class);
    }

    private function transfers(): TransferImportService {
        return $this->transfers ??= \OCP\Server::get(TransferImportService::class);
    }

    /** Native invoicing and banking modules stay optional: their absence is module_not_found. */
    private function invoices(): \OCA\LibreFinance\Domain\Invoicing\InvoiceService {
        if ($this->invoices === null) {
            if (!class_exists(\OCA\LibreFinance\Domain\Invoicing\InvoiceService::class)) {
                throw new DomainException('module_not_found');
            }
            $this->invoices = \OCP\Server::get(\OCA\LibreFinance\Domain\Invoicing\InvoiceService::class);
        }
        return $this->invoices;
    }

    private function banking(): \OCA\LibreFinance\Domain\Banking\BankingService {
        if ($this->banking === null) {
            if (!class_exists(\OCA\LibreFinance\Domain\Banking\BankingService::class)) {
                throw new DomainException('module_not_found');
            }
            $this->banking = \OCP\Server::get(\OCA\LibreFinance\Domain\Banking\BankingService::class);
        }
        return $this->banking;
    }

    /**
     * Read-only coverage review: validated bundle, verified source binding, every
     * unavailable/unsupported collection and unqualified item, and the batches.
     *
     * @return array<string,mixed>
     */
    public function review(int $spaceId, string $bundleJson, string $sourceWorkspaceId,
        int $diagnosticOffset = 0): array {
        $diagnosticOffset = max(0, $diagnosticOffset);
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'imports.read');
        $m = $this->mapping($spaceId, $bundleJson, $sourceWorkspaceId);
        $diagnostics = $m['diagnostics'];
        return [
            'format' => self::REVIEW_FORMAT,
            'source' => ['system' => $m['system'], 'instanceId' => $m['instanceId'],
                'workspaceId' => $m['workspaceId'], 'bindingVerified' => true],
            'destination' => ['spaceId' => $spaceId],
            'manifestSha256' => $m['manifestSha256'],
            'bundleStatus' => $m['bundleStatus'],
            'mappingHash' => $m['mappingHash'],
            'coverage' => $m['coverage'],
            'records' => $m['records'],
            'controls' => $m['controls'],
            'diagnosticTotal' => count($diagnostics),
            'diagnosticsTruncated' => count($diagnostics) > $diagnosticOffset + self::MAX_DIAGNOSTICS,
            'diagnostics' => array_slice($diagnostics, $diagnosticOffset, self::MAX_DIAGNOSTICS),
            'batches' => array_map(static fn(array $b, int $i): array => [
                'index' => $i, 'sha256' => $b['sha256'], 'records' => $b['records'],
                'bytes' => $b['bytes'], 'counts' => $b['counts'],
            ], $m['batches'], array_keys($m['batches'])),
            'writes' => false,
        ];
    }

    /**
     * Read-only inventory of the currencies and declared monetary scales observed in
     * the verified bundle and in the staged batches built from it by mapping(). It
     * reuses the verified mapping path (bundle validation and source binding), adds
     * no decoder or persistence and never converts, revalues or posts anything.
     *
     * @return array<string,mixed>
     */
    public function currencyInventory(int $spaceId, string $bundleJson, string $sourceWorkspaceId,
        int $offset = 0): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'imports.read');
        $m = $this->mapping($spaceId, $bundleJson, $sourceWorkspaceId);
        return self::inventory($spaceId, $m, max(0, $offset));
    }

    /**
     * Pure inventory of an already validated mapping: no database, capability or write.
     *
     * @param array<string,mixed> $m mapping() result
     * @return array<string,mixed>
     */
    private static function inventory(int $spaceId, array $m, int $offset): array {
        // Observations per record: [source, resource, recordId] => list of [currency, scale].
        $records = [];
        foreach ($m['currencyEvidence'] as $e) {
            $records['bundle' . "\0" . $e['resource'] . "\0" . $e['recordId']] = ['source' => 'bundle',
                'resource' => (string)$e['resource'], 'recordId' => (string)$e['recordId'], 'pairs' => $e['pairs']];
        }
        foreach ($m['batches'] as $batch) {
            $document = json_decode((string)$batch['json'], true, 32);
            foreach (is_array($document) ? $document : [] as $section => $rows) {
                if (!isset(self::SECTIONS[$section]) || !is_array($rows)) {
                    continue;
                }
                foreach ($rows as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $id = (string)($row['sourceId'] ?? '');
                    $stage = [[$row]];
                    foreach ($row['lines'] ?? [] as $line) {
                        $stage[] = [$line];
                    }
                    foreach ($stage as [$item]) {
                        // A staged item that names a currency is evidence even when it declares
                        // no scale (accounts): the missing scale is recorded as null (unresolved).
                        if (!is_array($item) || !array_key_exists('currency', $item)) {
                            continue;
                        }
                        $key = 'staged' . "\0" . $section . "\0" . $id;
                        $records[$key] ??= ['source' => 'staged', 'resource' => (string)$section,
                            'recordId' => $id, 'pairs' => []];
                        $records[$key]['pairs'][] = [$item['currency'], $item['currencyScale'] ?? null];
                    }
                }
            }
        }
        $valid = static fn(mixed $c, mixed $s): bool => is_string($c) && preg_match('/^[A-Z]{3}$/D', $c) === 1
            && is_int($s) && $s >= 0 && $s <= self::MAX_DECLARED_SCALE;
        // Scales declared per currency within one resource: several are incompatible.
        $scalesOf = [];
        foreach ($records as $r) {
            foreach ($r['pairs'] as [$c, $s]) {
                if ($valid($c, $s)) {
                    $scalesOf[$r['source'] . "\0" . $r['resource'] . "\0" . $c][$s] = true;
                }
            }
        }
        $classNames = ['supported_creatable', 'supported_rate_only', 'unsupported_currency',
            'scale_mismatch', 'inconsistent', 'unresolved'];
        $classes = array_fill_keys($classNames, 0);
        $counts = [];
        $rows = [];
        $entries = 0;
        foreach ($records as $r) {
            $currencies = [];
            $scales = [];
            foreach ($r['pairs'] as [$c, $s]) {
                $currencies[self::encode($c)] = true;
                $scales[self::encode($s)] = true;
            }
            $detail = null;
            if (count($currencies) > 1) {
                $detail = 'multiple_currencies';
            } elseif (count($scales) > 1) {
                $detail = 'multiple_scales';
            }
            $entryClasses = [];
            foreach ($r['pairs'] as [$c, $s]) {
                $class = CurrencyMetadata::classify($c, $s);
                if ($class === 'unresolved' && $valid($c, $s)) {
                    // Verified scale above the native registry bound (9): never "malformed".
                    $class = CurrencyMetadata::classify($c, 0) === 'unsupported_currency'
                        ? 'unsupported_currency' : 'scale_mismatch';
                }
                $entryDetail = $detail;
                if ($entryDetail === null && $valid($c, $s)
                    && count($scalesOf[$r['source'] . "\0" . $r['resource'] . "\0" . $c]) > 1) {
                    $entryDetail = 'resource_scale_conflict';
                }
                if ($entryDetail !== null) {
                    $class = 'inconsistent';
                } elseif ($class === 'unresolved') {
                    $entryDetail = is_string($c) && preg_match('/^[A-Z]{3}$/D', $c) === 1
                        ? 'scale_missing_or_malformed' : 'currency_missing_or_malformed';
                }
                $entryClasses[$class] = true;
                $normalizedCurrency = is_string($c) && preg_match('/^[A-Z]{3}$/D', $c) === 1 ? $c : null;
                $normalizedScale = is_int($s) && $s >= 0 && $s <= self::MAX_DECLARED_SCALE ? $s : null;
                $countKey = implode("\0", [$r['source'], $r['resource'], (string)$normalizedCurrency,
                    $normalizedScale === null ? '' : (string)$normalizedScale, $class]);
                $counts[$countKey] ??= ['source' => $r['source'], 'resource' => $r['resource'],
                    'currency' => $normalizedCurrency, 'scale' => $normalizedScale,
                    'classification' => $class, 'records' => 0, 'entries' => 0, 'seen' => []];
                ++$counts[$countKey]['entries'];
                if (!isset($counts[$countKey]['seen'][$r['recordId']])) {
                    $counts[$countKey]['seen'][$r['recordId']] = true;
                    ++$counts[$countKey]['records'];
                }
                ++$classes[$class];
                ++$entries;
                $rowDetail ??= $entryDetail;
                $last = [$c, $s];
            }
            $rowClass = isset($entryClasses['inconsistent']) ? 'inconsistent' : (string)array_key_first($entryClasses);
            if (count($entryClasses) > 1 && $rowClass !== 'inconsistent') {
                $rowClass = 'inconsistent';
            }
            $single = $rowClass !== 'inconsistent' && $last !== null;
            $rows[] = ['source' => $r['source'], 'resource' => $r['resource'], 'recordId' => $r['recordId'],
                'currency' => $single && is_string($last[0]) && preg_match('/^[A-Z]{3}$/D', $last[0]) === 1 ? $last[0] : null,
                'scale' => $single && $valid('AAA', $last[1]) ? $last[1] : null,
                'classification' => $rowClass, 'entries' => count($r['pairs']),
                'detail' => $rowDetail ?? ($rowClass === 'inconsistent' ? 'multiple_evidence' : null)];
            unset($rowDetail, $last);
        }
        usort($rows, static fn(array $a, array $b): int => strcmp(
            implode("\0", [$a['source'], $a['resource'], $a['recordId']]),
            implode("\0", [$b['source'], $b['resource'], $b['recordId']])));
        ksort($counts, SORT_STRING);
        $counts = array_values(array_map(static function (array $c): array {
            unset($c['seen']);
            return $c;
        }, $counts));
        $total = count($rows);
        $page = array_slice($rows, $offset, self::MAX_INVENTORY_ROWS);
        $next = $offset + count($page);
        $truncated = $next < $total;
        $totals = ['records' => $total, 'entries' => $entries];
        $coverage = array_values($m['coverage']);
        $unavailable = [];
        foreach ($coverage as $c) {
            if (($c['state'] ?? null) === 'unavailable') {
                $unavailable[] = (string)$c['resource'];
            }
        }
        $hash = hash('sha256', self::encode(['librefinance.currency-inventory.v1', CurrencyMetadata::VERSION,
            $m['manifestSha256'], $m['mappingHash'], $totals, $classes, $counts, $rows,
            $coverage, $unavailable]));
        return [
            'format' => self::INVENTORY_FORMAT,
            'source' => ['system' => $m['system'], 'instanceId' => $m['instanceId'],
                'workspaceId' => $m['workspaceId'], 'bindingVerified' => true],
            'destination' => ['spaceId' => $spaceId],
            'manifestSha256' => $m['manifestSha256'],
            'mappingHash' => $m['mappingHash'],
            'registryVersion' => CurrencyMetadata::VERSION,
            'coverage' => $coverage,
            'evidenceComplete' => $unavailable === [],
            'unavailableResources' => $unavailable,
            'totals' => $totals,
            'classes' => $classes,
            'counts' => $counts,
            'total' => $total,
            'returned' => count($page),
            'offset' => $offset,
            'nextOffset' => $truncated ? $next : null,
            'truncated' => $truncated,
            'rows' => $page,
            'inventoryHash' => $hash,
            'writes' => false,
        ];
    }

    /**
     * Read-only mapping plan of ONE batch through the existing ImportService.
     * The plan hash is bound to the manifest, source workspace, mapping and space.
     *
     * @return array<string,mixed>
     */
    public function plan(int $spaceId, string $bundleJson, string $sourceWorkspaceId,
        int $batchIndex, string $mappingHash = '', string $cutoff = ''): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'imports.read');
        $m = $this->mapping($spaceId, $bundleJson, $sourceWorkspaceId);
        $this->assertMapping($m, $mappingHash, false);
        $batch = $this->batch($m, $batchIndex);
        $binding = $this->binding($spaceId, $m, $batchIndex);
        // The destination is the workspace only: neutral batches carry no company placement.
        $plan = $this->import->mappingPlan($spaceId, $batch['json'], $cutoff, 0, '', '', $binding);
        return [
            'batchIndex' => $batchIndex, 'batchCount' => count($m['batches']),
            'batchSha256' => $batch['sha256'], 'mappingHash' => $m['mappingHash'],
            'binding' => $binding, 'plan' => $plan,
        ];
    }

    /**
     * Confirmed apply of ONE batch. A changed bundle, mapping, source workspace or
     * destination changes the binding and so the plan hash: the confirmation is
     * refused (import_mapping_stale) and nothing is written.
     *
     * @return array<string,mixed>
     */
    public function apply(int $spaceId, string $bundleJson, string $sourceWorkspaceId,
        int $batchIndex, string $mappingHash, string $planHash, bool $confirmed,
        string $cutoff = '', int $limit = 0, int $offset = 0): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'imports.apply');
        if (!$confirmed) {
            throw new DomainException('import_confirmation_required');
        }
        if (preg_match('/^[0-9a-f]{64}$/D', $planHash) !== 1) {
            throw new DomainException('invalid_import_plan_binding');
        }
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'imports.read');
        $m = $this->mapping($spaceId, $bundleJson, $sourceWorkspaceId);
        $this->assertMapping($m, $mappingHash, true);
        $batch = $this->batch($m, $batchIndex);
        $binding = $this->binding($spaceId, $m, $batchIndex);
        // The normalized digest is recomputed from the recomputed batch, never trusted.
        $previewHash = (string)$this->import->preview($spaceId, $batch['json'])['previewHash'];
        return $this->import->apply($spaceId, $batch['json'], $previewHash, true, $planHash,
            0, $cutoff, $limit, $offset, $binding);
    }

    /** @param array<string,mixed> $m */
    private function assertMapping(array $m, string $mappingHash, bool $required): void {
        if ($mappingHash === '' && !$required) {
            return;
        }
        if (preg_match('/^[0-9a-f]{64}$/D', $mappingHash) !== 1) {
            throw new DomainException('invalid_import_plan_binding');
        }
        if (!hash_equals($m['mappingHash'], $mappingHash)) {
            throw new DomainException('import_mapping_stale');
        }
    }

    /**
     * @param array<string,mixed> $m
     * @return array<string,mixed>
     */
    private function batch(array $m, int $batchIndex): array {
        if ($batchIndex < 0 || !isset($m['batches'][$batchIndex])) {
            throw new DomainException('invalid_import_plan_binding');
        }
        return $m['batches'][$batchIndex];
    }

    /** @param array<string,mixed> $m */
    private function binding(int $spaceId, array $m, int $batchIndex): string {
        return hash('sha256', self::encode(['librefinance.neutral-binding.v1',
            $m['manifestSha256'], $spaceId, $m['system'], $m['instanceId'],
            $m['workspaceId'], $m['mappingHash'], $batchIndex,
            $m['batches'][$batchIndex]['sha256']]));
    }

    /**
     * @return array<string,mixed>
     */
    private function mapping(int $spaceId, string $bundleJson, string $workspaceId): array {
        [$manifestText, $chunks, $artifacts] = self::decodeBundle($bundleJson);
        // Manifest, chunk hashes, counts, references and coverage; fails closed.
        $report = $this->validator->inspectVerified($manifestText, $chunks, $artifacts);
        try {
            $manifest = json_decode($manifestText, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new DomainException('invalid_import_bundle');
        }
        $system = (string)$report['sourceIdentity']['system'];
        $instance = (string)$report['sourceIdentity']['instanceId'];
        if ($workspaceId === '') {
            throw new DomainException('source_workspace_required');
        }
        $workspace = null;
        foreach ($manifest['workspaces'] as $candidate) {
            if ((string)$candidate['id'] === $workspaceId) {
                $workspace = $candidate;
            }
        }
        if ($workspace === null) {
            throw new DomainException('source_workspace_not_found');
        }
        if (preg_match('/^[A-Za-z0-9_.:-]{1,64}$/D', $workspaceId) !== 1) {
            throw new DomainException('invalid_import_source');
        }
        // The explicit workspace ID is the source-company identity; the verified
        // binding is the authority. No label is split or interpreted.
        $bound = $this->bindings->verifiedInstances($spaceId, $system, [$workspaceId]);
        return $this->build($manifestText, $manifest, $report, $workspace, $system, $instance, $bound);
    }

    /**
     * Pure mapping of an already validated bundle: no database, capability or write.
     *
     * @param array<string,mixed> $manifest
     * @param array<string,mixed> $report BundleValidator result
     * @param array<string,mixed> $workspace Manifest workspace selected explicitly
     * @param array<string,string> $bound Verified instance by source company ID
     * @return array<string,mixed>
     */
    private function build(string $manifestText, array $manifest, array $report, array $workspace,
        string $system, string $instance, array $bound): array {
        $workspaceId = (string)$workspace['id'];
        if (!isset($bound[$workspaceId])) {
            throw new DomainException('source_binding_required');
        }
        if (!hash_equals($bound[$workspaceId], $instance)) {
            throw new DomainException('source_binding_conflict');
        }

        $diag = [];
        $coverage = $this->coverage($workspace, $manifest, $report, $diag);
        $usable = [];
        foreach ($coverage as $row) {
            $usable[$row['resource']] = in_array($row['state'], ['mapped', 'verified_empty'], true);
        }
        $byResource = [];
        $deliveredCount = [];
        foreach ($report['verifiedRecords'] as $record) {
            if ($record['workspaceId'] === $workspaceId && in_array($record['resource'], self::SUPPORTED, true)) {
                $deliveredCount[$record['resource']] = ($deliveredCount[$record['resource']] ?? 0) + 1;
            }
            if ($record['workspaceId'] === $workspaceId && ($usable[$record['resource']] ?? false)
                && in_array($record['resource'], self::SUPPORTED, true)) {
                $byResource[$record['resource']][$record['id']] = $record;
            }
        }
        foreach ($byResource as &$list) {
            ksort($list, SORT_STRING);
        }
        unset($list);
        // Observed money evidence of every verified record of the workspace (read-only inventory).
        $currencyEvidence = [];
        foreach ($report['verifiedRecords'] as $record) {
            if ($record['workspaceId'] !== $workspaceId || !is_array($record['money'] ?? null)
                || $record['money'] === []) {
                continue;
            }
            $pairs = [];
            foreach ($record['money'] as $money) {
                $pairs[] = [is_array($money) ? ($money['currency'] ?? null) : null,
                    is_array($money) ? ($money['scale'] ?? null) : null];
            }
            $currencyEvidence[] = ['resource' => (string)$record['resource'],
                'recordId' => (string)$record['id'], 'pairs' => $pairs];
        }
        $byResource = $this->applyLayouts($byResource, $coverage, $workspaceId, $diag);

        $rows = $this->mapRecords($byResource, $usable, $diag, $workspaceId);
        $batches = $this->batches($rows, $system, $workspaceId, $diag);
        $effects = $this->mapEffects($report, $workspaceId, $coverage, $diag,
            array_flip(array_map(static fn(array $b): string => (string)$b['sourceId'], $rows['bills'])));
        usort($diag, static fn(array $a, array $b): int => strcmp(
            implode("\0", [$a['resource'], $a['recordId'] ?? '', $a['code'], $a['field'] ?? '', $a['detail'] ?? '']),
            implode("\0", [$b['resource'], $b['recordId'] ?? '', $b['code'], $b['field'] ?? '', $b['detail'] ?? ''])));

        $totals = [];
        $sectionOf = ['tax_rules' => 'taxRules', 'invoices' => 'salesInvoices',
            'custom_field_definitions' => 'customFieldDefinitions',
            'custom_field_values' => 'customFieldValues'];
        foreach (self::SUPPORTED as $resource) {
            $verified = $deliveredCount[$resource] ?? 0;
            if (in_array($resource, ['invoices', 'invoice_lines', 'custom_field_definitions',
                'custom_field_values'], true) && $verified === 0) {
                // Bundles without a sales side keep exactly their previous record totals.
                continue;
            }
            // Only source-backed lines count: a generated rounding adjustment line has no source record.
            $sourceLines = static fn(array $b): int => count(array_filter($b['lines'],
                static fn(array $l): bool => $l['sourceId'] !== null));
            $mapped = $resource === 'bill_lines'
                ? array_sum(array_map($sourceLines, $rows['bills']))
                : ($resource === 'invoice_lines'
                    ? array_sum(array_map($sourceLines, $rows['salesInvoices']))
                    : count($rows[$sectionOf[$resource] ?? $resource]));
            $totals[$resource] = ['verified' => $verified, 'mapped' => $mapped,
                'withheld' => $verified - $mapped];
        }
        $sums = ['bills_total' => [], 'accounts_current_balance' => []];
        // Receivable controls: exact invoice totals and the evidenced outstanding amount (total - paid).
        foreach ($rows['salesInvoices'] as $invoice) {
            $k = $invoice['currency'] . "\0" . $invoice['currencyScale'];
            $sums['invoices_total'][$k] = ($sums['invoices_total'][$k] ?? 0) + $invoice['totalMinor'];
            $sums['invoices_outstanding'][$k] = ($sums['invoices_outstanding'][$k] ?? 0)
                + $invoice['totalMinor'] - (int)$invoice['paidMinor'];
        }
        // A control is never added across different scales of the same currency.
        $taxSums = [];
        $taxComplete = [];
        $taxed = [];
        foreach ($rows['bills'] as $bill) {
            $k = $bill['currency'] . "\0" . $bill['currencyScale'];
            $sums['bills_total'][$k] = ($sums['bills_total'][$k] ?? 0) + $bill['totalMinor'];
            // The tax control is only the explicit source tax; a missing tax is never inferred,
            // so the control is omitted for a currency where any bill lacks it.
            $taxComplete[$k] = ($taxComplete[$k] ?? true) && $bill['taxMinor'] !== null;
            $taxSums[$k] = ($taxSums[$k] ?? 0) + (int)($bill['taxMinor'] ?? 0);
            foreach ($bill['lines'] as $line) {
                // Untaxed bundles keep exactly their previous controls.
                $taxed[$k] = ($taxed[$k] ?? false) || $line['taxRuleSourceIds'] !== [];
            }
        }
        foreach ($taxSums as $k => $sum) {
            if ($taxComplete[$k] && ($taxed[$k] ?? false)) {
                $sums['bills_tax_total'][$k] = $sum;
            }
        }
        foreach ($rows['accounts'] as $account) {
            $k = $account['currency'] . "\0" . CurrencyMetadata::readMetadata($account['currency'])['currencyPrecision'];
            $sums['accounts_current_balance'][$k] =
                ($sums['accounts_current_balance'][$k] ?? 0) + $account['currentBalanceMinor'];
        }
        $controls = [];
        foreach ($sums as $name => $byCurrency) {
            ksort($byCurrency, SORT_STRING);
            foreach ($byCurrency as $key => $sum) {
                [$currency, $scale] = explode("\0", (string)$key, 2);
                $controls[] = ['control' => $name, 'currency' => $currency, 'scale' => (int)$scale,
                    'minor' => (string)$sum];
            }
        }
        $hashed = ['librefinance.neutral-mapping.v1',
            $system, $instance, $workspaceId,
            array_map(static fn(array $b): string => $b['sha256'], $batches),
            $coverage, $diag];
        if ($effects !== []) {
            // Bundles without financial-effect records keep their previous mapping hash.
            $hashed[] = $effects;
        }
        $mappingHash = hash('sha256', self::encode($hashed));
        if ($effects !== []) {
            $controls = array_merge($controls, $effects['controls']);
        }
        return [
            'system' => $system, 'instanceId' => $instance, 'workspaceId' => $workspaceId,
            'manifestSha256' => hash('sha256', $manifestText),
            'bundleStatus' => (string)$report['status'],
            'coverage' => $coverage, 'records' => $totals, 'controls' => $controls,
            'diagnostics' => $diag, 'batches' => $batches, 'mappingHash' => $mappingHash,
            'effects' => $effects, 'currencyEvidence' => $currencyEvidence,
        ];
    }

    /**
     * Financial-effect layouts (movements, transfer legs, settlements, payments,
     * reconciliations) qualified together with their documents. Every record that
     * is unqualified, unpaired, unbounded or unreferenced is returned unresolved;
     * nothing is inferred and only fully qualified records become effects.
     *
     * @param array<string,mixed> $report
     * @param list<array<string,mixed>> $coverage
     * @param list<array<string,mixed>> $diag
     * @return array<string,mixed> Empty when the workspace delivers no effect record.
     */
    private function mapEffects(array $report, string $workspaceId, array $coverage, array &$diag,
        array $mappedBills = []): array {
        $usable = [];
        $states = [];
        $incomplete = [];
        foreach ($coverage as $row) {
            $usable[$row['resource']] = in_array($row['state'], ['mapped', 'verified_empty'], true);
            $scope = $workspaceId . '/' . $row['resource'];
            $states[$scope] = (string)$row['status'];
            if ($row['state'] === 'unavailable') {
                $incomplete[$scope] = true;
            }
        }
        $entries = [];
        $any = false;
        $heldBack = [];
        $cashCategory = [];
        foreach ($report['verifiedRecords'] as $record) {
            $resource = (string)$record['resource'];
            if ($resource === 'movements' && $record['workspaceId'] === $workspaceId) {
                // The cash-basis category never decides whether bank evidence is imported: it is detached
                // here (one categories reference at most) and resolved only by the ledger posting phase.
                $categories = array_values(array_filter($record['references'], static fn(array $r): bool
                    => $r['role'] === 'category' && $r['resource'] === 'categories'));
                if (count($categories) === 1) {
                    $cashCategory[(string)$record['id']] = (string)$categories[0]['id'];
                    $record['references'] = array_values(array_filter($record['references'],
                        static fn(array $r): bool => $r['role'] !== 'category'));
                }
            }
            if ($record['workspaceId'] === $workspaceId && in_array($resource, self::EFFECTS, true)
                && !($usable[$resource] ?? false)) {
                // A delivered record of an incomplete collection is never applied but stays visible.
                $any = true;
                $heldBack[] = ['resource' => $resource, 'recordId' => (string)$record['id'],
                    'reasons' => ['collection_incomplete']];
                $diag[] = self::diagnostic('layout_unqualified', $resource, (string)$record['id'], null,
                    'collection_incomplete');
                continue;
            }
            if ($record['workspaceId'] !== $workspaceId || !($usable[$resource] ?? false)
                || !(in_array($resource, self::SUPPORTED, true) || in_array($resource, self::EFFECTS, true))) {
                continue;
            }
            $any = $any || in_array($resource, self::EFFECTS, true);
            $entries[$workspaceId . '/' . $resource . '/' . $record['id']] = [
                'workspaceId' => $workspaceId, 'resource' => $resource, 'id' => (string)$record['id'],
                'version' => $record['version'], 'sha256' => $record['sha256'], 'state' => $record['state'],
                'record' => ['id' => $record['id'], 'version' => $record['version'], 'kind' => $record['kind'],
                    'state' => $record['state'], 'createdAt' => $record['createdAt'],
                    'updatedAt' => $record['updatedAt'], 'money' => $record['money'],
                    'references' => $record['references'], 'artifacts' => [], 'fields' => $record['fields']],
            ];
        }
        if (!$any) {
            return [];
        }
        $qualified = (new NeutralRecordLayoutValidator())->qualify($entries, $states, $incomplete);
        $good = [];
        $unresolved = $heldBack;
        foreach ($qualified['items'] as $item) {
            if (!in_array($item['resource'], self::EFFECTS, true)) {
                continue;
            }
            if ($item['qualified']) {
                $good[$item['resource']][(string)$item['id']] = $item['values'];
                continue;
            }
            $unresolved[] = ['resource' => (string)$item['resource'], 'recordId' => (string)$item['id'],
                'reasons' => $item['reasons']];
            foreach ($item['reasons'] as $reason) {
                $diag[] = self::diagnostic('layout_unqualified', (string)$item['resource'], (string)$item['id'],
                    null, (string)$reason);
            }
        }
        $ref = static function (array $v, string $role): ?string {
            foreach ($v['references'] ?? [] as $r) {
                if ($r['role'] === $role) {
                    return (string)$r['id'];
                }
            }
            return null;
        };
        $amount = static function (array $v): array {
            foreach ($v['money'] as $m) {
                if ($m['role'] === 'amount') {
                    return $m;
                }
            }
            throw new DomainException('invalid_import_bundle');
        };
        $out = ['format' => self::EFFECTS_FORMAT, 'movements' => [], 'transfers' => [], 'settlements' => [],
            'reconciliations' => [], 'unresolved' => [], 'controls' => []];
        foreach ($good['movements'] ?? [] as $id => $v) {
            $m = $amount($v);
            $out['movements'][] = ['sourceId' => (string)$id, 'accountSourceId' => (string)$ref($v, 'account'),
                'type' => $v['direction'] === 'in' ? 'income' : 'expense', 'bookingDate' => $v['date'],
                'amountMinor' => (int)$m['minor'], 'currency' => $m['currency'], 'description' => $v['description']]
                // Present only when the source names one, so category-less effects keep their exact shape.
                + (isset($cashCategory[(string)$id]) ? ['categorySourceId' => $cashCategory[(string)$id]] : [])
                + (($v['counter_account_code'] ?? null) !== null
                    ? ['counterAccountCode' => (string)$v['counter_account_code']] : []);
        }
        foreach ($good['transfer_legs'] ?? [] as $id => $v) {
            if ($v['direction'] !== 'out') {
                continue;
            }
            $in = $good['transfer_legs'][(string)$ref($v, 'counterpart')] ?? null;
            if ($in === null) {
                continue;
            }
            $m = $amount($v);
            $out['transfers'][] = ['sourceId' => (string)$id, 'fromAccountSourceId' => (string)$ref($v, 'account'),
                'toAccountSourceId' => (string)$ref($in, 'account'), 'bookingDate' => $v['date'],
                'amountMinor' => (int)$m['minor'], 'currency' => $m['currency'], 'description' => $v['description']];
            // The inbound leg identity stays bound to its outbound leg (native staging checks
            // only the outbound one), so a later snapshot cannot reuse it for another transfer.
            $out['transferLegs'][(string)$id] = (string)$ref($v, 'counterpart');
        }
        $referenced = [];
        $settled = [];
        $net = [];
        foreach ($good['settlements'] ?? [] as $id => $v) {
            $paymentId = (string)$ref($v, 'payment');
            $p = $good['payments'][$paymentId] ?? null;
            if ($p === null) {
                continue;
            }
            $referenced[$paymentId] = true;
            if (!isset($mappedBills[(string)$ref($v, 'document')])) {
                // The referenced bill does not survive the current normalized mapping (withheld or
                // absent): an older destination bill of the same source ID is never settled.
                $unresolved[] = ['resource' => 'settlements', 'recordId' => (string)$id,
                    'reasons' => ['document_unmapped']];
                $diag[] = self::diagnostic('layout_unqualified', 'settlements', (string)$id, null, 'document_unmapped');
                continue;
            }
            $settled[$paymentId] = true;
            $m = $amount($v);
            $out['settlements'][] = ['sourceId' => (string)$id, 'documentSourceId' => (string)$ref($v, 'document'),
                'paymentSourceId' => $paymentId, 'accountSourceId' => (string)$ref($p, 'account'),
                'journalId' => isset($p['posted_journal_id']) ? (int)$p['posted_journal_id'] : null,
                'counteraccount' => $p['counteraccount'],
                'bookingDate' => $v['date'], 'paymentDate' => $p['date'] ?? null,
                'amountMinor' => (int)$m['minor'], 'currency' => $m['currency'],
                'scale' => (int)$m['scale']];
            $k = $m['currency'] . "\0" . $m['scale'];
            // Settlements target bills: the native allocation needs a credit (outflow) on the bank
            // account, so the signed net (in minus out) subtracts them; allocate() stays positive.
            $net[$k] = ($net[$k] ?? 0) - (int)$m['minor'];
        }
        foreach ($good['reconciliations'] ?? [] as $id => $v) {
            $m = $amount($v);
            $paymentId = $ref($v, 'payment');
            if ($paymentId !== null) {
                $referenced[$paymentId] = true;
            }
            if (!isset($v['posted_journal_id']) && ($paymentId === null || !isset($settled[$paymentId]))) {
                // Source-only: its journal exists only through a planned settlement of the payment.
                $unresolved[] = ['resource' => 'reconciliations', 'recordId' => (string)$id,
                    'reasons' => ['payment_unsettled']];
                $diag[] = self::diagnostic('layout_unqualified', 'reconciliations', (string)$id, null, 'payment_unsettled');
                continue;
            }
            $out['reconciliations'][] = ['sourceId' => (string)$id, 'movementSourceId' => (string)$ref($v, 'movement'),
                'journalId' => isset($v['posted_journal_id']) ? (int)$v['posted_journal_id'] : null,
                'evidence' => $v['evidence'],
                'bookingDate' => $v['date'], 'amountMinor' => (int)$m['minor'], 'currency' => $m['currency']];
            if (!isset($v['posted_journal_id']) && $paymentId !== null) {
                // Source-only: the journal is the one of the verified, applied payment.
                $out['reconciliations'][array_key_last($out['reconciliations'])]['paymentSourceId'] = $paymentId;
            }
        }
        foreach (array_keys($good['payments'] ?? []) as $id) {
            if (!isset($referenced[(string)$id])) {
                $unresolved[] = ['resource' => 'payments', 'recordId' => (string)$id,
                    'reasons' => ['payment_unreferenced']];
                $diag[] = self::diagnostic('layout_unqualified', 'payments', (string)$id, null, 'payment_unreferenced');
            }
        }
        foreach ($good['statement_closings'] ?? [] as $id => $v) {
            $closing = null;
            foreach ($v['money'] as $row) {
                if ($row['role'] === 'closing') {
                    $closing = $row;
                }
            }
            if ($closing === null) {
                throw new DomainException('invalid_import_bundle');
            }
            // Present only when the bundle has closings, so every other effects shape (and hash) is unchanged.
            $out['closings'][] = ['sourceId' => (string)$id, 'accountSourceId' => (string)$ref($v, 'account'),
                'periodFrom' => $v['period_from'] ?? null, 'periodThrough' => $v['period_through'],
                'closingMinor' => (int)$closing['minor'], 'currency' => $closing['currency'],
                'reconciled' => (bool)$v['reconciled'], 'sourceDeletedAt' => $v['source_deleted_at'] ?? null];
        }
        foreach ($good['member_capital_positions'] ?? [] as $id => $v) {
            $money = [];
            foreach ($v['money'] as $row) {
                $money[$row['role']] = $row;
            }
            if (!isset($money['subscribed'], $money['paid_in'])
                || $money['subscribed']['currency'] !== $money['paid_in']['currency']) {
                throw new DomainException('invalid_import_bundle');
            }
            // Present only when the bundle has positions, so every other effects shape (and hash) is unchanged.
            $out['memberCapital'][] = ['sourceId' => (string)$id, 'contactSourceId' => (string)$ref($v, 'member'),
                'asOf' => $v['as_of'], 'subscribedMinor' => (int)$money['subscribed']['minor'],
                'paidInMinor' => (int)$money['paid_in']['minor'], 'currency' => $money['subscribed']['currency'],
                'subscribedAccountCode' => $v['subscribed_account_code'],
                'unpaidAccountCode' => $v['unpaid_account_code'], 'counterAccountCode' => $v['counter_account_code']];
        }
        foreach (['movements', 'transfers', 'settlements', 'reconciliations', 'closings', 'memberCapital'] as $section) {
            if (isset($out[$section])) {
                usort($out[$section], static fn(array $a, array $b): int => strcmp($a['sourceId'], $b['sourceId']));
            }
        }
        usort($unresolved, static fn(array $a, array $b): int => strcmp(
            $a['resource'] . "\0" . $a['recordId'], $b['resource'] . "\0" . $b['recordId']));
        $out['unresolved'] = $unresolved;
        ksort($net, SORT_STRING);
        foreach ($net as $k => $sum) {
            [$currency, $scale] = explode("\0", (string)$k, 2);
            $out['controls'][] = ['control' => 'settlement_net', 'currency' => $currency, 'scale' => (int)$scale,
                'minor' => (string)$sum];
        }
        return $out;
    }

    /** HTTP status of an import domain error; destination-state conflicts are 409, invalid input 422. */
    public static function httpStatus(string $name): int {
        return match ($name) {
            'space_not_found', 'module_not_found', 'import_source_not_found', 'file_not_found', 'evidence_not_found',
                'destination_company_not_found' => 404,
            'module_disabled', 'permission_denied' => 403,
            'authentication_required' => 401,
            'evidence_stale_workspace', 'evidence_stale_revision', 'evidence_ambiguous_selection',
                'import_conflict', 'import_preview_changed', 'evidence_origin_conflict',
                'account_reference_busy', 'import_concurrent_change', 'category_code_conflict',
                'company_tax_id_conflict', 'import_mapping_stale',
                'import_bill_total_mismatch', 'import_bill_status_review',
                'import_source_unavailable', 'source_binding_conflict',
                'source_binding_stale', 'bank_transaction_matched',
                'journal_already_claimed', 'journal_not_available', 'fiscal_period_closed', 'invoice_overpayment',
                'invoice_not_issued', 'invoice_concurrent_change', 'idempotency_conflict' => 409,
            default => 422,
        };
    }

    /**
     * Read-only plan of the financial effects, bound to the manifest, workspace,
     * mapping hash and space through the effects hash.
     *
     * @return array<string,mixed>
     */
    public function effectsPlan(int $spaceId, string $bundleJson, string $sourceWorkspaceId,
        string $mappingHash = ''): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'imports.read');
        $m = $this->mapping($spaceId, $bundleJson, $sourceWorkspaceId);
        $this->assertMapping($m, $mappingHash, false);
        $fx = $m['effects'];
        return ['format' => self::EFFECTS_FORMAT, 'mappingHash' => $m['mappingHash'],
            'effectsHash' => $this->effectsHash($spaceId, $m),
            'effects' => $fx === [] ? null : array_diff_key($fx, ['format' => 1, 'transferLegs' => 1]), 'writes' => false];
    }

    /**
     * Confirmed apply of the financial effects, in order: standalone movements, paired
     * transfers, settlements (InvoiceService::allocate keyed by the origin identity) and
     * reconciliations (BankingService::match). The whole run is one transaction (any failure
     * rolls back every effect) and each effect keeps its own claim as the idempotency guard:
     * an exact replay or a rerun after an interruption returns the existing result and
     * never repeats a financial effect. A missing destination leaves the record unresolved.
     *
     * @return array<string,mixed>
     */
    public function effectsApply(int $spaceId, string $bundleJson, string $sourceWorkspaceId,
        string $mappingHash, string $effectsHash, bool $confirmed): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'imports.apply');
        if (!$confirmed) {
            throw new DomainException('import_confirmation_required');
        }
        if (preg_match('/^[0-9a-f]{64}$/D', $effectsHash) !== 1) {
            throw new DomainException('invalid_import_plan_binding');
        }
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'imports.read');
        $m = $this->mapping($spaceId, $bundleJson, $sourceWorkspaceId);
        $this->assertMapping($m, $mappingHash, true);
        $fx = $m['effects'];
        if ($fx === []) {
            throw new DomainException('no_financial_effects');
        }
        if (!hash_equals($this->effectsHash($spaceId, $m), $effectsHash)) {
            throw new DomainException('import_mapping_stale');
        }
        // One transaction for the whole run: any failure rolls back every effect, so an
        // interrupted run leaves nothing half applied and the rerun repeats nothing. The
        // per-effect claims below remain the idempotency guard for exact replays.
        return $this->atomically(fn (): array => $this->runEffects($spaceId, $m, $fx, $effectsHash));
    }

    public const ATTACHMENTS_FORMAT = 'librefinance.neutral-attachments.v1';
    private const ATTACHMENT_TOKEN = '/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,95}$/D';

    /**
     * Read-only preview of the neutral `attachments` relationships against the live Nextcloud
     * Files observation (EvidenceService::observeFiles). Nothing is written. Each record is
     * verified (size and SHA-256 equal the live observation), missing (no mapped or readable
     * file), mismatch (size or SHA-256 differ) or unsupported (unqualified record, derivative
     * role, or a file beyond the limit). A match is never claimed without a live hash.
     *
     * @param mixed $mappings list of {recordId, fileId, subjectId}: explicit destination file and subject
     * @return array<string,mixed>
     */
    public function attachmentsPlan(int $spaceId, string $bundleJson, string $sourceWorkspaceId,
        mixed $mappings): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'imports.read');
        $plan = $this->attachmentsPreview($spaceId, $bundleJson, $sourceWorkspaceId, $mappings);
        unset($plan['_origins']);
        return $plan;
    }

    /**
     * Confirmed linking of the verified attachments only, through EvidenceService::confirm
     * (stale-revision refusal, role/workspace re-check, idempotent duplicates). The preview
     * digest and the workspace revision are recomputed and must match, otherwise nothing is
     * written. A replay reports the same pairs as linked without a second row.
     *
     * @param mixed $mappings
     * @return array<string,mixed>
     */
    public function attachmentsLink(int $spaceId, string $bundleJson, string $sourceWorkspaceId,
        mixed $mappings, string $digest, string $workspaceRevision, bool $confirmed): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'imports.apply');
        if (!$confirmed) {
            throw new DomainException('import_confirmation_required');
        }
        if (preg_match('/^[0-9a-f]{64}$/D', $digest) !== 1
            || preg_match('/^w[0-9a-f]{24}$/D', $workspaceRevision) !== 1) {
            throw new DomainException('invalid_import_plan_binding');
        }
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'imports.read');
        $plan = $this->attachmentsPreview($spaceId, $bundleJson, $sourceWorkspaceId, $mappings);
        if (!hash_equals($plan['workspaceRevision'], $workspaceRevision)) {
            throw new DomainException('evidence_stale_workspace');
        }
        if (!hash_equals($plan['digest'], $digest)) {
            throw new DomainException('import_preview_changed');
        }
        $items = [];
        $byFile = [];
        $skipped = 0;
        foreach ($plan['entries'] as $entry) {
            if ($entry['status'] !== 'verified') {
                $skipped++;
                continue;
            }
            $items[] = ['fileId' => $entry['fileId'], 'subjectType' => $entry['subjectType'],
                'subjectId' => $entry['subjectId'], 'expectedRevision' => $entry['expectedRevision']];
            $byFile[$entry['fileId']] = $entry['recordId'];
        }
        if ($items === []) {
            throw new DomainException('no_verified_attachments');
        }
        // The durable source identity is bound atomically with the link, inside the per-item write
        // transaction (never rewritten): a source identity already bound to a different subject,
        // file or version, or a pair bound to a different origin, is refused with
        // evidence_origin_conflict and nothing is created or reassigned.
        $origins = [];
        foreach ($byFile as $fileId => $recordId) {
            if (isset($plan['_origins'][$recordId])) {
                $origins[$fileId] = $plan['_origins'][$recordId];
            }
        }
        $confirmedLinks = $this->evidence()->confirm($spaceId, $workspaceRevision, $items, $origins);
        $results = [];
        $linked = 0;
        foreach ($confirmedLinks['results'] as $r) {
            $linked += $r['result'] === 'linked' ? 1 : 0;
            $results[] = ['recordId' => $byFile[$r['fileId']]] + $r;
        }
        return ['format' => self::ATTACHMENTS_FORMAT, 'digest' => $digest, 'linked' => $linked,
            'skipped' => $skipped, 'results' => $results];
    }

    /**
     * @param mixed $mappings
     * @return array<string,array{fileId:int,subjectId:string}> by record ID
     */
    private static function attachmentMappings(mixed $mappings): array {
        if (!is_array($mappings) || !array_is_list($mappings) || count($mappings) > 50) {
            throw new DomainException('invalid_attachment_mapping');
        }
        $out = [];
        $files = [];
        foreach ($mappings as $m) {
            if (!is_array($m) || array_diff(array_keys($m), ['recordId', 'fileId', 'subjectId']) !== []
                || !is_string($m['recordId'] ?? null) || preg_match('/^[A-Za-z0-9_.:-]{1,80}$/D', $m['recordId']) !== 1
                || !is_int($m['fileId'] ?? null) || $m['fileId'] < 1
                || !is_string($m['subjectId'] ?? null) || preg_match(self::ATTACHMENT_TOKEN, $m['subjectId']) !== 1
                || isset($out[$m['recordId']]) || isset($files[$m['fileId']])) {
                // A repeated record or file is ambiguous: no pairing is chosen.
                throw new DomainException('invalid_attachment_mapping');
            }
            $out[$m['recordId']] = ['fileId' => $m['fileId'], 'subjectId' => $m['subjectId']];
            $files[$m['fileId']] = true;
        }
        return $out;
    }

    /**
     * @param mixed $mappings
     * @return array<string,mixed>
     */
    private function attachmentsPreview(int $spaceId, string $bundleJson, string $workspaceId,
        mixed $mappings): array {
        $maps = self::attachmentMappings($mappings);
        [$manifestText, $chunks, $artifacts] = self::decodeBundle($bundleJson);
        $report = $this->validator->inspectVerified($manifestText, $chunks, $artifacts);
        try {
            $manifest = json_decode($manifestText, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new DomainException('invalid_import_bundle');
        }
        $system = (string)$report['sourceIdentity']['system'];
        $instance = (string)$report['sourceIdentity']['instanceId'];
        if ($workspaceId === '') {
            throw new DomainException('source_workspace_required');
        }
        $workspace = null;
        foreach ($manifest['workspaces'] as $candidate) {
            if ((string)$candidate['id'] === $workspaceId) {
                $workspace = $candidate;
            }
        }
        if ($workspace === null) {
            throw new DomainException('source_workspace_not_found');
        }
        if (preg_match('/^[A-Za-z0-9_.:-]{1,64}$/D', $workspaceId) !== 1) {
            throw new DomainException('invalid_import_source');
        }
        $bound = $this->bindings->verifiedInstances($spaceId, $system, [$workspaceId]);
        return $this->attachmentsFrom($spaceId, $manifestText, $manifest, $report, $workspace,
            $system, $instance, $bound, $maps);
    }

    /**
     * Preview of an already validated bundle: no capability or binding lookup of its own; the
     * only I/O is the live read-only Files observation of the mapped nodes.
     *
     * @param array<string,mixed> $manifest
     * @param array<string,mixed> $report BundleValidator result
     * @param array<string,mixed> $workspace
     * @param array<string,string> $bound Verified instance by source company ID
     * @param array<string,array{fileId:int,subjectId:string}> $maps
     * @return array<string,mixed>
     */
    private function attachmentsFrom(int $spaceId, string $manifestText, array $manifest, array $report,
        array $workspace, string $system, string $instance, array $bound, array $maps): array {
        $workspaceId = (string)$workspace['id'];
        if (!isset($bound[$workspaceId])) {
            throw new DomainException('source_binding_required');
        }
        if (!hash_equals($bound[$workspaceId], $instance)) {
            throw new DomainException('source_binding_conflict');
        }
        $diag = [];
        $states = [];
        $incomplete = [];
        foreach ($this->coverage($workspace, $manifest, $report, $diag) as $row) {
            $scope = $workspaceId . '/' . $row['resource'];
            $states[$scope] = (string)$row['status'];
            if ($row['state'] === 'unavailable') {
                $incomplete[$scope] = true;
            }
        }
        $entries = [];
        foreach ($report['verifiedRecords'] as $record) {
            $resource = (string)$record['resource'];
            if ($record['workspaceId'] !== $workspaceId || !in_array($resource, ['attachments', 'bills', 'invoices'], true)) {
                continue;
            }
            $entries[$workspaceId . '/' . $resource . '/' . $record['id']] = [
                'workspaceId' => $workspaceId, 'resource' => $resource, 'id' => (string)$record['id'],
                'version' => $record['version'], 'sha256' => $record['sha256'], 'state' => $record['state'],
                'record' => ['id' => $record['id'], 'version' => $record['version'], 'kind' => $record['kind'],
                    'state' => $record['state'], 'createdAt' => $record['createdAt'],
                    'updatedAt' => $record['updatedAt'], 'money' => $record['money'],
                    'references' => $record['references'], 'artifacts' => [], 'fields' => $record['fields']],
            ];
        }
        $qualified = (new NeutralRecordLayoutValidator())->qualify($entries, $states, $incomplete);
        $records = [];
        foreach ($qualified['items'] as $item) {
            if ($item['resource'] === 'attachments') {
                $records[(string)$item['id']] = $item;
            }
        }
        foreach (array_keys($maps) as $recordId) {
            if (!isset($records[$recordId])) {
                throw new DomainException('invalid_attachment_mapping');
            }
        }
        ksort($records, SORT_STRING);
        $toObserve = [];
        foreach ($records as $id => $item) {
            if ($item['qualified'] && $item['values']['role'] === 'original' && isset($maps[$id])) {
                $toObserve[] = $maps[$id]['fileId'];
            }
        }
        $observed = $this->evidence()->observeFiles($spaceId, $toObserve);
        $entriesOut = [];
        $summary = ['verified' => 0, 'missing' => 0, 'mismatch' => 0, 'unsupported' => 0];
        foreach ($records as $id => $item) {
            $v = $item['qualified'] ? $item['values'] : null;
            $map = $maps[$id] ?? null;
            $entry = ['recordId' => (string)$id, 'originId' => $v['origin_id'] ?? null,
                'subjectType' => $v['subject_type'] ?? null, 'subjectId' => $map['subjectId'] ?? null,
                'role' => $v['role'] ?? null, 'fileId' => $map['fileId'] ?? null,
                'status' => 'unsupported', 'reasons' => array_values($item['reasons']),
                'size' => $v['size'] ?? null, 'sha256' => $v['sha256'] ?? null,
                'observedSize' => null, 'observedSha256' => null, 'expectedRevision' => null];
            if ($v !== null && $v['role'] !== 'original') {
                $entry['reasons'] = ['role_not_mapped'];
            } elseif ($v !== null && $map === null) {
                $entry['status'] = 'missing';
                $entry['reasons'] = ['file_mapping_absent'];
            } elseif ($v !== null) {
                $live = $observed['files'][$map['fileId']];
                if ($live['status'] === 'too_large') {
                    $entry['reasons'] = ['file_over_limit'];
                } elseif ($live['status'] !== 'ok') {
                    $entry['status'] = 'missing';
                    $entry['reasons'] = ['file_missing_or_unreadable'];
                } else {
                    $entry['observedSize'] = $live['size'];
                    $entry['observedSha256'] = $live['sha256'];
                    $reasons = [];
                    if ($live['size'] !== $v['size']) {
                        $reasons[] = 'size_mismatch';
                    }
                    if (!hash_equals((string)$live['sha256'], $v['sha256'])) {
                        $reasons[] = 'sha256_mismatch';
                    }
                    $entry['status'] = $reasons === [] ? 'verified' : 'mismatch';
                    $entry['reasons'] = $reasons;
                    $entry['expectedRevision'] = $reasons === [] ? $live['expectedRevision'] : null;
                }
            }
            $summary[$entry['status']]++;
            $entriesOut[] = $entry;
        }
        $digest = hash('sha256', self::encode(['librefinance.neutral-attachments-binding.v1',
            hash('sha256', $manifestText), $spaceId, $system, $instance, $workspaceId,
            $observed['workspaceRevision'], $entriesOut]));
        return ['format' => self::ATTACHMENTS_FORMAT, 'digest' => $digest,
            'workspaceRevision' => $observed['workspaceRevision'], 'summary' => $summary,
            'entries' => $entriesOut, 'writes' => false,
            // Internal only (removed from the response): the durable source identity per record, a
            // one-way digest of system, instance, source workspace and origin ID.
            '_origins' => array_map(static fn(array $e): ?string => $e['originId'] === null ? null
                : 'o' . hash('sha256', implode("\0", [$system, $instance, $workspaceId, $e['originId']])),
                array_column($entriesOut, null, 'recordId'))];
    }

    /**
     * Staged financial effects of one bounded page of the sealed store: standalone movements
     * and same-currency transfer pairs only. The reader supplies the verified page, the
     * referenced accounts and the counterpart legs; qualification is the core layout validator.
     * A leg whose counterpart is absent, blocked or conflicting is withheld as a whole group.
     *
     * @param array<string,list<array<string,mixed>>> $groups accounts/movements/transfer_legs entries
     * @param list<string> $primaryIds source identities of the page
     * @param array<string,array<string,string>> $blocked reason by resource and source identity
     * @return array{mapped:int,effects:array<string,mixed>,diagnostics:list<array<string,mixed>>}
     */
    public function mapStagedEffects(array $groups, string $resource, array $primaryIds, array $blocked,
        string $system, string $workspaceId): array {
        if (!in_array($resource, ['movements', 'transfer_legs', 'statement_closings', 'member_capital_positions'], true)
            || !array_is_list($primaryIds)
            || count($primaryIds) > self::MAX_RECORDS) {
            throw new DomainException('invalid_capture_scope');
        }
        $records = [];
        $coverage = [];
        $diag = [];
        $total = 0;
        foreach ($groups as $kind => $entries) {
            if (!in_array($kind, ['accounts', 'contacts', 'movements', 'transfer_legs', 'statement_closings',
                'member_capital_positions'], true)
                || !array_is_list($entries)) {
                throw new DomainException('invalid_capture_scope');
            }
            $total += count($entries);
            if ($total > 250) {
                throw new DomainException('invalid_capture_scope');
            }
            $coverage[] = ['resource' => $kind, 'status' => $entries === [] ? 'empty' : 'complete',
                'state' => $entries === [] ? 'verified_empty' : 'mapped'];
            $seen = [];
            foreach ($entries as $entry) {
                $record = json_decode(self::encode($entry['record']), true, 32, JSON_THROW_ON_ERROR);
                $id = (string)$record['id'];
                if (isset($seen[$id])) {
                    throw new DomainException('capture_content_integrity');
                }
                $seen[$id] = true;
                if (!isset($record['fields']['layout'])) {
                    $diag[] = self::diagnostic('layout_unqualified', $kind, $id, 'layout_missing', null);
                    continue;
                }
                if (isset($blocked[$kind][$id])) {
                    $diag[] = self::diagnostic('capture_mapping_conflict', $kind, $id, null, $blocked[$kind][$id]);
                    continue;
                }
                $records[] = $record + ['workspaceId' => $workspaceId, 'resource' => $kind,
                    'sha256' => $entry['sha256']];
            }
        }
        $fx = $this->mapEffects(['verifiedRecords' => $records], $workspaceId, $coverage, $diag);
        $primary = array_flip($primaryIds);
        $effects = ['format' => self::EFFECTS_FORMAT, 'movements' => [], 'transfers' => [], 'settlements' => [],
            'reconciliations' => [], 'unresolved' => [], 'controls' => [], 'transferLegs' => []];
        $mapped = [];
        if ($resource === 'member_capital_positions') {
            $effects['memberCapital'] = [];
            foreach ($fx['memberCapital'] ?? [] as $row) {
                if (isset($primary[$row['sourceId']])) {
                    $effects['memberCapital'][] = $row;
                    $mapped[$row['sourceId']] = true;
                }
            }
        } elseif ($resource === 'statement_closings') {
            $effects['closings'] = [];
            foreach ($fx['closings'] ?? [] as $row) {
                if (isset($primary[$row['sourceId']])) {
                    $effects['closings'][] = $row;
                    $mapped[$row['sourceId']] = true;
                }
            }
        } elseif ($resource === 'movements') {
            foreach ($fx['movements'] ?? [] as $row) {
                if (isset($primary[$row['sourceId']])) {
                    $effects['movements'][] = $row;
                    $mapped[$row['sourceId']] = true;
                }
            }
        } else {
            foreach ($fx['transfers'] ?? [] as $row) {
                $in = $fx['transferLegs'][$row['sourceId']] ?? null;
                $outHit = isset($primary[$row['sourceId']]);
                $inHit = $in !== null && isset($primary[$in]);
                if (!$outHit && !$inHit) {
                    continue;
                }
                $effects['transfers'][] = $row;
                $effects['transferLegs'][$row['sourceId']] = $in;
                $mapped[$row['sourceId']] = $outHit ? true : ($mapped[$row['sourceId']] ?? false);
                if ($inHit) {
                    $mapped[$in] = true;
                }
            }
        }
        $unresolved = [];
        foreach ($fx['unresolved'] ?? [] as $item) {
            if ($item['resource'] === $resource && isset($primary[$item['recordId']])) {
                $unresolved[$item['recordId']] = $item;
            }
        }
        foreach ($primaryIds as $id) {
            if (!isset($mapped[$id]) && !isset($unresolved[$id])) {
                $unresolved[$id] = ['resource' => $resource, 'recordId' => $id, 'reasons' => ['effect_unmapped']];
            }
        }
        ksort($unresolved, SORT_STRING);
        $effects['unresolved'] = array_values($unresolved);
        foreach (['movements', 'transfers', 'closings', 'memberCapital'] as $section) {
            if (isset($effects[$section])) {
                usort($effects[$section], static fn(array $a, array $b): int => strcmp($a['sourceId'], $b['sourceId']));
            }
        }
        ksort($effects['transferLegs'], SORT_STRING);
        return ['mapped' => count(array_intersect_key($mapped, $primary)), 'effects' => $effects,
            'diagnostics' => $diag];
    }

    /**
     * Confirmed apply of one staged effects page through the same runner as effectsApply
     * (movements, then paired transfers); settlements and reconciliations are never part of it.
     * One transaction: any failure rolls back every effect of the page.
     *
     * @param array<string,mixed> $effects Output of mapStagedEffects, recomputed by the caller
     * @return array<string,mixed>
     */
    public function stagedEffectsApply(int $spaceId, array $effects, string $system, string $workspaceId,
        string $instanceId, string $mappingHash, string $effectsHash): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'imports.apply');
        if ($effects['movements'] === [] && $effects['transfers'] === [] && ($effects['closings'] ?? []) === []
            && ($effects['memberCapital'] ?? []) === []) {
            throw new DomainException('no_financial_effects');
        }
        if ($effects['settlements'] !== [] || $effects['reconciliations'] !== []) {
            throw new DomainException('invalid_capture_scope');
        }
        // A staged capture is the complete source history: its effects are also posted to the ledger on a
        // cash basis (one journal per source transaction or transfer pair), in the same transaction.
        $m = ['system' => $system, 'workspaceId' => $workspaceId, 'instanceId' => $instanceId,
            'mappingHash' => $mappingHash, 'postCash' => true];
        return $this->atomically(fn (): array => $this->runEffects($spaceId, $m, $effects, $effectsHash));
    }

    /**
     * Cash-basis ledger posting of one applied effects page (staged captures only), inside the page
     * transaction: each movement becomes one journal on its own date (bank account against the effective
     * account of its source category) matched to its statement row; each transfer pair becomes one journal
     * (destination against source) bound to the pair. Rows that cannot be posted keep their evidence exactly
     * as before and are reported under ledger.unresolved; an exact re-apply only replays.
     *
     * @param list<array<string,mixed>> $movementRows
     * @param list<array<string,mixed>> $transferRows
     * @param array<string,array<string,mixed>> $known account eligibility by source id
     * @return array{posted:int,replayed:int,unresolved:list<array{sourceId:string,reason:string}>}
     */
    private function postCashHistory(int $spaceId, string $system, string $company, array $movementRows,
        array $transferRows, array $known): array {
        $out = ['posted' => 0, 'replayed' => 0, 'unresolved' => []];
        $cash = $this->cash();
        $denied = $cash->permissionReason($spaceId);
        if ($denied !== null) {
            foreach (array_merge($movementRows, $transferRows) as $row) {
                $out['unresolved'][] = ['sourceId' => (string)$row['sourceId'], 'reason' => $denied];
            }
            return $out;
        }
        $count = static function (array $r) use (&$out): void {
            $out[$r['replayed'] ? 'replayed' : 'posted']++;
        };
        if ($movementRows !== []) {
            $transactions = $this->movements()->targets($spaceId, $system, $company, 'transaction',
                array_column($movementRows, 'sourceId'));
            $categories = $this->movements()->targets($spaceId, $system, $company, 'category',
                array_values(array_filter(array_column($movementRows, 'categorySourceId'),
                    static fn($v): bool => $v !== null)));
            foreach ($movementRows as $row) {
                $sourceId = (string)$row['sourceId'];
                $txId = $transactions[$sourceId] ?? null;
                $account = $known[$row['accountSourceId']];
                $categorySource = $row['categorySourceId'] ?? null;
                $categoryId = $categorySource === null ? null : ($categories[$categorySource] ?? null);
                // Without a category, the source may name the counter ledger account directly by code.
                $counterCode = $categorySource === null ? ($row['counterAccountCode'] ?? null) : null;
                $counterId = $counterCode === null ? null : $this->accountIdByCode($spaceId, (string)$counterCode);
                $key = HistoricalCashPostingService::key(HistoricalCashPostingService::TRANSACTION, $system,
                    $company, $sourceId);
                $reason = $txId === null ? 'target_missing'
                    : ($categorySource !== null && $categoryId === null ? 'category_unmapped'
                        : ($counterCode !== null && $counterId === null ? 'counter_account_unmapped'
                            : $this->movementMatchReason($spaceId, (int)$txId, $key)));
                if ($reason !== null) {
                    $out['unresolved'][] = ['sourceId' => $sourceId, 'reason' => $reason];
                    continue;
                }
                $r = $cash->postTransaction($spaceId, $key, (string)$row['bookingDate'],
                    HistoricalCashPostingService::memo((string)$row['description'], 'Movement ' . $sourceId),
                    (int)$account['target_id'], (int)$row['amountMinor'], $row['type'] === 'income', $categoryId,
                    $counterId);
                if ($r['reason'] !== null) {
                    $out['unresolved'][] = ['sourceId' => $sourceId, 'reason' => $r['reason']];
                    continue;
                }
                $count($r);
                $this->banking()->match($spaceId, (int)$txId, (int)$r['journalId'], true,
                    !(bool)$account['active']);
            }
        }
        if ($transferRows !== []) {
            $pairs = $this->movements()->targets($spaceId, $system, $company, 'transfer',
                array_column($transferRows, 'sourceId'));
            $api = \OCP\Server::get(\OCA\LibreFinance\PublicAPI\BankTransferApi::class);
            foreach ($transferRows as $row) {
                $sourceId = (string)$row['sourceId'];
                $pairId = $pairs[$sourceId] ?? null;
                $reason = $pairId === null ? 'target_missing' : $this->transferBindReason($spaceId, (int)$pairId,
                    HistoricalCashPostingService::key(HistoricalCashPostingService::TRANSFER, $system, $company,
                        $sourceId));
                if ($reason !== null) {
                    $out['unresolved'][] = ['sourceId' => $sourceId, 'reason' => $reason];
                    continue;
                }
                $r = $cash->postTransfer($spaceId, HistoricalCashPostingService::key(
                    HistoricalCashPostingService::TRANSFER, $system, $company, $sourceId),
                    (string)$row['bookingDate'],
                    HistoricalCashPostingService::memo((string)$row['description'], 'Transfer ' . $sourceId),
                    (int)$known[$row['fromAccountSourceId']]['target_id'],
                    (int)$known[$row['toAccountSourceId']]['target_id'], (int)$row['amountMinor']);
                if ($r['reason'] !== null) {
                    $out['unresolved'][] = ['sourceId' => $sourceId, 'reason' => $r['reason']];
                    continue;
                }
                $count($r);
                $api->bindImportedJournal($spaceId, (int)$pairId, (int)$r['journalId']);
            }
        }
        return $out;
    }

    /** Ledger account of a counter account code in this workspace (exact code), or null. */
    private function accountIdByCode(int $spaceId, string $code): ?int {
        $q = $this->db()->getQueryBuilder();
        $q->select('id')->from('lf_accounts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('code', $q->createNamedParameter($code)));
        $id = $q->executeQuery()->fetchOne();
        return $id === false ? null : (int)$id;
    }

    /**
     * Read-only preflight of the statement match: the movement must still be pending, or already matched to
     * this very journal (replay). A movement an operator matched elsewhere is never re-matched or posted.
     */
    private function movementMatchReason(int $spaceId, int $transactionId, string $key): ?string {
        $q = $this->db()->getQueryBuilder();
        $q->select('t.status', 'j.external_key')->from('lfb_transactions', 't')
            ->leftJoin('t', 'lf_journals', 'j', 'j.id = t.matched_journal_id AND j.space_id = t.space_id')
            ->where($q->expr()->eq('t.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('t.id', $q->createNamedParameter($transactionId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false) {
            return 'target_missing';
        }
        if ((string)$row['status'] === 'pending' || ($row['external_key'] ?? null) === $key) {
            return null;
        }
        return 'bank_transaction_matched';
    }

    /** Read-only preflight of the pair binding: pending and unbooked, or already bound to this journal. */
    private function transferBindReason(int $spaceId, int $transferId, string $key): ?string {
        $q = $this->db()->getQueryBuilder();
        $q->select('t.status', 't.journal_id', 'j.external_key')->from('lfb_transfers', 't')
            ->leftJoin('t', 'lf_journals', 'j', 'j.id = t.journal_id AND j.space_id = t.space_id')
            ->where($q->expr()->eq('t.space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('t.id', $q->createNamedParameter($transferId, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false) {
            return 'target_missing';
        }
        if (($row['journal_id'] === null && (string)$row['status'] === 'pending_source_match')
            || ($row['external_key'] ?? null) === $key) {
            return null;
        }
        return 'transfer_journal_conflict';
    }

    /**
     * Source reconciliation closings of applied accounts become read-only statement history of the account
     * (StatementClosingService); a closing whose account was never imported or has another currency is
     * reported, never written. Nothing is posted or matched.
     *
     * @param list<array<string,mixed>> $rows
     * @param array<string,array<string,mixed>> $known account eligibility by source id
     * @return array{created:int,replayed:int,unresolved:list<array{sourceId:string,reason:string}>}
     */
    private function importClosings(int $spaceId, string $system, string $company, array $rows, array $known,
        callable $accountReason): array {
        $ready = [];
        $unresolved = [];
        foreach ($rows as $row) {
            $account = $known[$row['accountSourceId']] ?? null;
            $reason = $accountReason($account, (string)$row['currency']);
            if ($reason !== null) {
                $unresolved[] = ['sourceId' => (string)$row['sourceId'], 'reason' => $reason];
                continue;
            }
            $ready[] = ['key' => StatementClosingService::key($system, $company, (string)$row['sourceId']),
                'sourceId' => (string)$row['sourceId'], 'accountId' => (int)$account['target_id'],
                'currency' => (string)$row['currency'], 'periodFrom' => $row['periodFrom'],
                'periodThrough' => (string)$row['periodThrough'], 'closingMinor' => (int)$row['closingMinor'],
                'reconciled' => (bool)$row['reconciled'], 'sourceDeletedAt' => $row['sourceDeletedAt']];
        }
        $out = $this->closings()->importHistorical($spaceId, $ready);
        $out['unresolved'] = array_merge($unresolved, $out['unresolved']);
        usort($out['unresolved'], static fn(array $a, array $b): int => strcmp($a['sourceId'], $b['sourceId']));
        return $out;
    }

    /**
     * Source member capital positions of imported member contacts become one historical journal each, attributed
     * to the member (MemberCapitalPositionService); a position whose member was never imported is reported.
     *
     * @param list<array<string,mixed>> $rows
     * @return array{created:int,replayed:int,unresolved:list<array{sourceId:string,reason:string}>}
     */
    private function importMemberCapital(int $spaceId, string $system, string $company, array $rows): array {
        $contacts = $this->movements()->targets($spaceId, $system, $company, 'contact',
            array_values(array_unique(array_column($rows, 'contactSourceId'))));
        $ready = [];
        foreach ($rows as $row) {
            $ready[] = ['key' => MemberCapitalPositionService::key($system, $company, (string)$row['sourceId']),
                'sourceSystem' => $system, 'sourceCompanyId' => $company, 'sourceId' => (string)$row['sourceId'],
                'contactId' => $contacts[(string)$row['contactSourceId']] ?? null, 'asOf' => (string)$row['asOf'],
                'subscribedMinor' => (int)$row['subscribedMinor'], 'paidInMinor' => (int)$row['paidInMinor'],
                'currency' => (string)$row['currency'], 'subscribedAccountCode' => (string)$row['subscribedAccountCode'],
                'unpaidAccountCode' => (string)$row['unpaidAccountCode'],
                'counterAccountCode' => (string)$row['counterAccountCode'],
                'memo' => HistoricalCashPostingService::memo('Cota parte em ' . $row['asOf'], 'Cota parte')];
        }
        return \OCP\Server::get(MemberCapitalPositionService::class)->importHistorical($spaceId, $ready);
    }

    private function closings(): StatementClosingService {
        return \OCP\Server::get(StatementClosingService::class);
    }

    private function cash(): HistoricalCashPostingService {
        return \OCP\Server::get(HistoricalCashPostingService::class);
    }

    /**
     * All-or-nothing wrapper: commits on success; on any failure rolls back explicitly
     * (only while a transaction is open) and rethrows the original error.
     *
     * @param callable():array<string,mixed> $work
     * @return array<string,mixed>
     */
    private function atomically(callable $work, ?object $connection = null): array {
        $db = $connection ?? $this->db();
        $db->beginTransaction();
        try {
            $out = $work();
            $db->commit();
            return $out;
        } catch (\Throwable $e) {
            try {
                // A failed COMMIT (e.g. SQLITE_BUSY) can leave DBAL at nesting level zero
                // while the driver transaction stays open: roll back regardless and fall
                // back to a direct driver ROLLBACK (as LedgerService::abortTransaction).
                $db->rollBack();
            } catch (\Throwable) {
                try {
                    if (method_exists($db, 'executeStatement')) {
                        $db->executeStatement('ROLLBACK');
                    }
                } catch (\Throwable) {
                    // No transaction left at the driver; never replaces the original error.
                }
            }
            throw $e;
        }
    }

    /**
     * @param array<string,mixed> $m
     * @param array<string,mixed> $fx
     * @return array<string,mixed>
     */
    private function runEffects(int $spaceId, array $m, array $fx, string $effectsHash): array {
        $system = $m['system'];
        $company = $m['workspaceId'];
        $source = ['system' => $system, 'companyId' => $company];
        $result = ['movements' => ['created' => 0, 'skipped' => 0], 'transfers' => ['created' => 0, 'skipped' => 0],
            'settlements' => ['applied' => 0, 'replayed' => 0, 'unresolved' => []],
            'reconciliations' => ['applied' => 0, 'replayed' => 0, 'unresolved' => []]];
        $result['movements']['unresolved'] = [];
        $result['transfers']['unresolved'] = [];
        // Rows whose destination account was never imported stay unresolved; they must not
        // block their valid peers (the native services reject a whole not-ready batch).
        // The same predicates as the native inspections (imported, bank, active, currency).
        $known = $this->movements()->accountEligibility($spaceId, $system, $company, array_merge(
            array_column($fx['movements'], 'accountSourceId'),
            array_column($fx['transfers'], 'fromAccountSourceId'),
            array_column($fx['transfers'], 'toAccountSourceId'),
            array_column($fx['closings'] ?? [], 'accountSourceId')));
        $accountReason = static function (?array $a, string $currency): ?string {
            if ($a === null || $a['snapshot_id'] === null || $a['code'] === null) {
                return 'target_missing';
            }
            // Statement evidence is historical: an account archived at the source still
            // receives its own movements and transfer legs, without being reactivated.
            if (!$a['is_bank']) {
                return 'account_inactive';
            }
            return $a['currency'] !== $currency ? 'currency_mismatch' : null;
        };
        $movementRows = [];
        $withheld = [];
        $inactiveEvidence = [];
        foreach ($fx['movements'] as $row) {
            $reason = $accountReason($known[$row['accountSourceId']] ?? null, (string)$row['currency']);
            if ($reason !== null) {
                $result['movements']['unresolved'][] = ['sourceId' => $row['sourceId'], 'reason' => $reason];
                $withheld[(string)$row['sourceId']] = true;
                continue;
            }
            if (!($known[$row['accountSourceId']]['active'] ?? false)) {
                // Kept as historical evidence only: an inactive account takes no new match.
                $inactiveEvidence[(string)$row['sourceId']] = true;
            }
            $movementRows[] = $row;
        }
        // The cash-basis category is not part of the native movement format (nor of its row hashes).
        $nativeMovements = array_map(static function (array $row): array {
            unset($row['categorySourceId'], $row['counterAccountCode']);
            return $row;
        }, $movementRows);
        foreach ($this->effectBatches($nativeMovements, self::MOVEMENT_BATCH_RECORDS, 'librefinance.transactions.v1',
            'transactions', $source) as $json) {
            $hash = (string)$this->movements()->preview($spaceId, $json, true)['previewHash'];
            $r = $this->movements()->apply($spaceId, $json, $hash, true, true);
            $result['movements']['created'] += (int)$r['created'];
            $result['movements']['skipped'] += (int)$r['skipped'];
        }
        $transferRows = [];
        foreach ($fx['transfers'] as $row) {
            $from = $known[$row['fromAccountSourceId']] ?? null;
            $to = $known[$row['toAccountSourceId']] ?? null;
            $reason = $accountReason($from, (string)$row['currency']) ?? $accountReason($to, (string)$row['currency']);
            if ($reason === null && $from['target_id'] === $to['target_id']) {
                $reason = 'same_target_account';
            }
            if ($reason !== null) {
                $result['transfers']['unresolved'][] = ['sourceId' => $row['sourceId'], 'reason' => $reason];
                continue;
            }
            $transferRows[] = $row;
        }
        $legs = $fx['transferLegs'] ?? [];
        $activeLegs = array_intersect_key($legs, array_flip(array_column($transferRows, 'sourceId')));
        // Only transfer-bearing bundles depend on the banking module and bank.manage.
        $legConflicts = ($transferRows !== [] && $activeLegs !== [])
            ? array_flip($this->transfers()->conflictingInboundLegs($spaceId, $source, $activeLegs))
            : [];
        if ($legConflicts !== []) {
            $kept = [];
            foreach ($transferRows as $row) {
                if (isset($legConflicts[(string)$row['sourceId']])) {
                    $result['transfers']['unresolved'][] = ['sourceId' => $row['sourceId'],
                        'reason' => 'transfer_leg_conflict'];
                    continue;
                }
                $kept[] = $row;
            }
            $transferRows = $kept;
        }
        foreach ($this->effectBatches($transferRows, self::TRANSFER_BATCH_RECORDS, 'librefinance.transfers.v1',
            'transfers', $source) as $json) {
            $hash = (string)$this->transfers()->preview($spaceId, $json, true)['previewHash'];
            $r = $this->transfers()->apply($spaceId, $json, $hash, true, $activeLegs, true);
            $result['transfers']['created'] += (int)$r['created'];
            $result['transfers']['skipped'] += (int)$r['skipped'];
        }
        if ($transferRows !== []) {
            $outIds = array_column($transferRows, 'sourceId');
            $this->transfers()->bindInboundLegs($spaceId, $source,
                array_intersect_key($legs, array_flip($outIds)),
                $this->movements()->targets($spaceId, $system, $company, 'transfer', $outIds));
        }
        if (array_key_exists('closings', $fx)) {
            $result['closings'] = $this->importClosings($spaceId, $system, $company, $fx['closings'], $known,
                $accountReason);
        }
        if (array_key_exists('memberCapital', $fx)) {
            $result['memberCapital'] = $this->importMemberCapital($spaceId, $system, $company, $fx['memberCapital']);
        }
        if ($m['postCash'] ?? false) {
            $result['ledger'] = $this->postCashHistory($spaceId, $system, $company, $movementRows, $transferRows,
                $known);
        }
        $accounts = $this->movements()->targets($spaceId, $system, $company, 'account', array_merge(
            array_column($fx['settlements'], 'accountSourceId')));
        $bills = $this->movements()->targets($spaceId, $system, $company, 'bill',
            array_column($fx['settlements'], 'documentSourceId'));
        $paymentJournals = [];
        $settlementAccounts = $this->movements()->accountEligibility($spaceId, $system, $company,
            array_column($fx['settlements'], 'accountSourceId'));
        foreach ($fx['settlements'] as $s) {
            $invoiceId = $bills[$s['documentSourceId']] ?? null;
            $accountId = $accounts[$s['accountSourceId']] ?? null;
            if ($invoiceId === null || $accountId === null) {
                $result['settlements']['unresolved'][] = ['sourceId' => $s['sourceId'], 'reason' => 'target_missing'];
                continue;
            }
            // Archived source history is never settled: it has no obligation and no live balance.
            if ($this->documentArchived($spaceId, (int)$invoiceId)) {
                $result['settlements']['unresolved'][] = ['sourceId' => $s['sourceId'], 'reason' => 'document_archived'];
                continue;
            }
            // The confirmed currency and scale must equal the native bill, bank account and
            // workspace; the raw integer is never settled across a different currency/scale.
            if (!$this->settlementMatchesNative($spaceId, (int)$invoiceId, (int)$accountId, $s)) {
                $result['settlements']['unresolved'][] = ['sourceId' => $s['sourceId'], 'reason' => 'currency_mismatch'];
                continue;
            }
            // Both explicit-journal and source-only settlements need an active bank account;
            // otherwise allocate() would throw and roll back every valid peer.
            // The operation key IS the explicit origin identity of the settlement.
            $key = 'neutral:' . substr(hash('sha256', self::encode(['settlement', $system, $m['instanceId'],
                $company, $s['sourceId']])), 0, 40);
            // An allocation already recorded under this identity is resolved first: its replay (or
            // idempotency_conflict) needs no new posting, so a since-deactivated bank account must
            // not turn a recovery or replay into account_inactive. The active-bank requirement
            // stays for a new posting or allocation.
            $priorJournal = $this->priorAllocationJournal($spaceId, $key);
            $payAccount = $settlementAccounts[$s['accountSourceId']] ?? null;
            if ($priorJournal === null
                && ($payAccount === null || !$payAccount['is_bank'] || !$payAccount['active'])) {
                $result['settlements']['unresolved'][] = ['sourceId' => $s['sourceId'], 'reason' => 'account_inactive'];
                continue;
            }
            $journalId = $s['journalId'] ?? null;
            $payKey = 'neutralpay:' . substr(hash('sha256', self::encode(['payment', $system,
                $m['instanceId'], $company, $s['paymentSourceId']])), 0, 40);
            if ($journalId === null && $priorJournal !== null) {
                if (isset($s['paymentDate'])
                    && substr((string)$s['paymentDate'], 0, 10) !== substr((string)$s['bookingDate'], 0, 10)) {
                    $result['settlements']['unresolved'][] = ['sourceId' => $s['sourceId'], 'reason' => 'settlement_date_mismatch'];
                    continue;
                }
                // The replay must still be the same payment: the prior journal has to be the one
                // posted under the CURRENT payment identity, never another payment's journal.
                if ($this->journalIdByKey($spaceId, $payKey) !== $priorJournal) {
                    $result['settlements']['unresolved'][] = ['sourceId' => $s['sourceId'], 'reason' => 'payment_identity_mismatch'];
                    continue;
                }
                // The confirmed counteraccount must be the one the recorded journal posted to; an
                // exact retry still replays even when that account was deactivated meanwhile.
                if (!$this->journalPostsToCode($spaceId, $priorJournal, (string)$s['counteraccount'])) {
                    $result['settlements']['unresolved'][] = ['sourceId' => $s['sourceId'], 'reason' => 'counteraccount_mismatch'];
                    continue;
                }
                $journalId = $priorJournal;
            }
            if ($journalId === null) {
                // Source-only payment: its destination journal is created only now, after the
                // authorized confirmation, through the normal ledger posting boundary and under
                // a key bound to the explicit source payment identity (replay-safe). The bank
                // account comes from the verified account mapping and the counteraccount from
                // the explicit bundle code; neither is inferred. Bills are paid out of the bank.
                // The payment's own date must equal the settlement date; nothing is posted otherwise.
                if (isset($s['paymentDate'])
                    && substr((string)$s['paymentDate'], 0, 10) !== substr((string)$s['bookingDate'], 0, 10)) {
                    $result['settlements']['unresolved'][] = ['sourceId' => $s['sourceId'], 'reason' => 'settlement_date_mismatch'];
                    continue;
                }
                try {
                    $posted = $this->finance->postImportedPaymentJournal($spaceId, self::MODULE,
                        (string)$s['bookingDate'], 'Neutral import payment ' . substr($payKey, 11, 16), $payKey,
                        (int)$accountId, (string)$s['counteraccount'], (int)$s['amountMinor'], false);
                } catch (DomainException $e) {
                    if (in_array($e->getMessage(), ['account_not_found', 'account_not_postable', 'invalid_allocation'], true)) {
                        $result['settlements']['unresolved'][] = ['sourceId' => $s['sourceId'],
                            'reason' => 'counteraccount_unresolved'];
                        continue;
                    }
                    throw $e;
                }
                $journalId = $posted['journalId'];
            }
            $journalId = (int)$journalId;
            // The native allocation records the posted journal's effective date as the payment
            // date, so a confirmed settlement date that differs stays unresolved. A journal that
            // does not exist in this space is unresolved too and never blocks its valid peers.
            $journalDate = $this->journalDate($spaceId, $journalId);
            if ($journalDate === null) {
                $result['settlements']['unresolved'][] = ['sourceId' => $s['sourceId'], 'reason' => 'journal_unresolved'];
                continue;
            }
            if (substr($journalDate, 0, 10) !== substr((string)$s['bookingDate'], 0, 10)) {
                $result['settlements']['unresolved'][] = ['sourceId' => $s['sourceId'], 'reason' => 'settlement_date_mismatch'];
                continue;
            }
            // An exact retry returns the original allocation, a different payload is a conflict.
            $r = $this->invoices()->allocate($spaceId, $invoiceId, $accountId, $journalId,
                (int)$s['amountMinor'], $key);
            $paymentJournals[(string)$s['paymentSourceId']] = $journalId;
            $result['settlements'][$r['replayed'] ? 'replayed' : 'applied']++;
        }
        $txs = $this->movements()->targets($spaceId, $system, $company, 'transaction',
            array_column($fx['reconciliations'], 'movementSourceId'));
        $usedJournals = [];
        foreach ($fx['reconciliations'] as $rec) {
            $txId = $txs[$rec['movementSourceId']] ?? null;
            if (isset($withheld[(string)$rec['movementSourceId']])) {
                // The confirmed movement was withheld in this run: an older row with the same
                // source ID is not the evidence the reconciliation was confirmed against.
                $result['reconciliations']['unresolved'][] = ['sourceId' => $rec['sourceId'], 'reason' => 'movement_unresolved'];
                continue;
            }
            if (isset($inactiveEvidence[(string)$rec['movementSourceId']])) {
                // The movement is historical evidence of an inactive account: it stays pending and
                // the reconciliation is left unresolved before claiming its origin, never failing the run.
                $result['reconciliations']['unresolved'][] = ['sourceId' => $rec['sourceId'], 'reason' => 'account_inactive'];
                continue;
            }
            if ($txId === null) {
                $result['reconciliations']['unresolved'][] = ['sourceId' => $rec['sourceId'], 'reason' => 'target_missing'];
                continue;
            }
            // An explicit destination journal is used as given; otherwise only the journal of
            // the referenced, verified and applied payment. No other association is accepted.
            $journalId = $rec['journalId'] ?? ($paymentJournals[(string)($rec['paymentSourceId'] ?? '')] ?? null);
            if ($journalId === null) {
                $result['reconciliations']['unresolved'][] = ['sourceId' => $rec['sourceId'], 'reason' => 'journal_unresolved'];
                continue;
            }
            if (isset($usedJournals[(int)$journalId])) {
                $result['reconciliations']['unresolved'][] = ['sourceId' => $rec['sourceId'], 'reason' => 'journal_conflict'];
                continue;
            }
            // The reconciliation origin is bound to its exact movement and journal: a replay is
            // the same binding, any other linkage under the same origin stays unresolved.
            $claim = $this->movements()->claimReconciliation($spaceId, $system, $company,
                (string)$rec['sourceId'], (int)$txId, (int)$journalId);
            if ($claim === 'conflict') {
                $result['reconciliations']['unresolved'][] = ['sourceId' => $rec['sourceId'], 'reason' => 'origin_conflict'];
                continue;
            }
            $r = $this->banking()->match($spaceId, $txId, (int)$journalId, true);
            if ($r['released'] ?? false) {
                // The operator released this match: it is neither applied nor replayed, and the
                // journal is free again, so it is not reserved for this run. A binding first
                // recorded in this iteration is dropped so an unresolved outcome never owns the
                // origin; a pre-existing (replayed) binding is left untouched.
                if ($claim === 'new') {
                    $this->movements()->discardReconciliationClaim($spaceId, $system, $company,
                        (string)$rec['sourceId'], (int)$txId, (int)$journalId);
                }
                $result['reconciliations']['unresolved'][] = ['sourceId' => $rec['sourceId'], 'reason' => 'match_released'];
                continue;
            }
            $usedJournals[(int)$journalId] = true;
            $result['reconciliations'][($r['replayed'] ?? false) ? 'replayed' : 'applied']++;
        }
        return ['format' => self::EFFECTS_FORMAT, 'mappingHash' => $m['mappingHash'], 'effectsHash' => $effectsHash,
            'result' => $result, 'unresolved' => $fx['unresolved']];
    }

    /** Journal of the allocation already recorded under this settlement identity key, if any. */
    private function priorAllocationJournal(int $spaceId, string $key): ?int {
        $q = $this->db()->getQueryBuilder();
        $q->select('journal_id')->from('lfi_allocations')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('operation_key', $q->createNamedParameter($key)));
        $id = $q->executeQuery()->fetchOne();
        return $id === false || $id === null ? null : (int)$id;
    }

    /** Whether a journal of this space has a posting on the account with this code (active or not). */
    private function journalPostsToCode(int $spaceId, int $journalId, string $code): bool {
        $q = $this->db()->getQueryBuilder();
        $q->select('p.id')->from('lf_postings', 'p')
            ->innerJoin('p', 'lf_accounts', 'a', 'a.id = p.account_id AND a.space_id = p.space_id')
            ->where($q->expr()->eq('p.space_id', $q->createNamedParameter($spaceId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('p.journal_id', $q->createNamedParameter($journalId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('a.code', $q->createNamedParameter(strtoupper($code))))
            ->setMaxResults(1);
        return $q->executeQuery()->fetchOne() !== false;
    }

    /** Effective date of a journal of this space, or null when it does not exist. */
    private function journalDate(int $spaceId, int $journalId): ?string {
        $q = $this->db()->getQueryBuilder();
        $q->select('effective_on')->from('lf_journals')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($journalId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
        $on = $q->executeQuery()->fetchOne();
        return $on === false || $on === null ? null : (string)$on;
    }

    /** Journal posted under an external key in this space, if any. */
    private function journalIdByKey(int $spaceId, string $key): ?int {
        $q = $this->db()->getQueryBuilder();
        $q->select('id')->from('lf_journals')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('external_key', $q->createNamedParameter($key)));
        $id = $q->executeQuery()->fetchOne();
        return $id === false || $id === null ? null : (int)$id;
    }

    private function documentArchived(int $spaceId, int $invoiceId): bool {
        $q = $this->db()->getQueryBuilder();
        $q->select('status')->from('lfi_invoices')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($invoiceId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchOne() === \OCA\LibreFinance\Domain\Invoicing\InvoiceService::ARCHIVED;
    }

    /** @param array<string,mixed> $s */
    private function settlementMatchesNative(int $spaceId, int $invoiceId, int $accountId, array $s): bool {
        $currency = (string)($s['currency'] ?? '');
        $q = $this->db()->getQueryBuilder();
        $q->select('currency')->from('lfi_invoices')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($invoiceId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
        $billCurrency = $q->executeQuery()->fetchOne();
        $q = $this->db()->getQueryBuilder();
        $q->select('currency')->from('lf_accounts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($accountId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
        $accountCurrency = $q->executeQuery()->fetchOne();
        if ($billCurrency === false || $accountCurrency === false
            || (string)$billCurrency !== $currency || (string)$accountCurrency !== $currency) {
            return false;
        }
        $q = $this->db()->getQueryBuilder();
        $q->select('currency')->from('lf_spaces')
            ->where($q->expr()->eq('id', $q->createNamedParameter($spaceId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
        $workspaceCurrency = $q->executeQuery()->fetchOne();
        if ($workspaceCurrency === false || (string)$workspaceCurrency !== $currency) {
            return false;
        }
        $precision = \OCA\LibreFinance\Domain\Currency\CurrencyMetadata::readMetadata($currency)['currencyPrecision'];
        return $precision !== null && (int)$precision === (int)($s['scale'] ?? -1);
    }

    /**
     * Splits rows, in order, into encoded import documents that respect both the native
     * record limit and the native encoded byte limit of the staging services.
     *
     * @param list<array<string,mixed>> $rows
     * @param array<string,string> $source
     * @return list<string>
     */
    private function effectBatches(array $rows, int $maxRecords, string $format, string $key, array $source): array {
        $out = [];
        $chunk = [];
        foreach ($rows as $row) {
            $candidate = array_merge($chunk, [$row]);
            if ($chunk !== [] && (count($candidate) > $maxRecords
                || strlen(self::encode(['format' => $format, 'source' => $source, $key => $candidate])) > self::IMPORT_MAX_BYTES)) {
                $out[] = self::encode(['format' => $format, 'source' => $source, $key => $chunk]);
                $candidate = [$row];
            }
            $chunk = $candidate;
        }
        if ($chunk !== []) {
            $out[] = self::encode(['format' => $format, 'source' => $source, $key => $chunk]);
        }
        return $out;
    }

    /** @param array<string,mixed> $m */
    private function effectsHash(int $spaceId, array $m): string {
        return hash('sha256', self::encode(['librefinance.neutral-effects-binding.v1',
            $m['manifestSha256'], $spaceId, $m['system'], $m['instanceId'], $m['workspaceId'],
            $m['mappingHash'], $m['effects']]));
    }

    /**
     * Records that declare `fields.layout` are consumed only through the core
     * NeutralRecordLayoutValidator output (qualified values); an unqualified one is
     * withheld with one diagnostic per reason. Records without `fields.layout` keep the
     * documented `fields.observed` compatibility path, validated by the field rules below.
     *
     * @param array<string,array<string,array<string,mixed>>> $byResource
     * @param list<array<string,mixed>> $coverage
     * @param list<array<string,mixed>> $diag
     * @return array<string,array<string,array<string,mixed>>>
     */
    private function applyLayouts(array $byResource, array $coverage, string $workspaceId, array &$diag): array {
        $entries = [];
        foreach ($byResource as $resource => $records) {
            foreach ($records as $id => $record) {
                $entries[$workspaceId . '/' . $resource . '/' . $id] = [
                    'workspaceId' => $workspaceId, 'resource' => $resource, 'id' => (string)$id,
                    'version' => $record['version'], 'sha256' => $record['sha256'], 'state' => $record['state'],
                    'record' => ['id' => $record['id'], 'version' => $record['version'], 'kind' => $record['kind'],
                        'state' => $record['state'], 'createdAt' => $record['createdAt'],
                        'updatedAt' => $record['updatedAt'], 'money' => $record['money'],
                        'references' => $record['references'], 'artifacts' => [], 'fields' => $record['fields']],
                ];
            }
        }
        $any = false;
        foreach ($entries as $e) {
            $any = $any || (is_array($e['record']['fields']) && array_key_exists('layout', $e['record']['fields']));
        }
        if (!$any) {
            return $byResource;
        }
        $states = [];
        $incomplete = [];
        foreach ($coverage as $row) {
            $scope = $workspaceId . '/' . $row['resource'];
            $states[$scope] = (string)$row['status'];
            if ($row['state'] === 'unavailable') {
                $incomplete[$scope] = true;
            }
        }
        $qualified = (new NeutralRecordLayoutValidator())->qualify($entries, $states, $incomplete);
        $kinds = ['contact_kind' => 'kind', 'account_kind' => 'kind', 'category_kind' => 'kind', 'item_kind' => 'kind',
            'tax_kind' => 'kind'];
        foreach ($qualified['items'] as $item) {
            $resource = (string)$item['resource'];
            $id = (string)$item['id'];
            $record = $byResource[$resource][$id] ?? null;
            if ($record === null || !is_array($record['fields']) || !array_key_exists('layout', $record['fields'])) {
                continue;
            }
            if (!$item['qualified']) {
                foreach ($item['reasons'] as $reason) {
                    $diag[] = self::diagnostic('layout_unqualified', $resource, $id, (string)$reason, null);
                }
                $byResource[$resource][$id]['layoutRejected'] = true;
                continue;
            }
            $values = $item['values'];
            $observed = [];
            foreach ($values as $name => $value) {
                if (!in_array($name, ['state', 'money', 'references', 'lineCount'], true)) {
                    $observed[$kinds[$name] ?? $name] = $value;
                }
            }
            // Only qualified layout values are mapped: raw top-level fields are never copied.
            // Raw observed names that the qualified projection discards stay visible (names only).
            $rawObserved = $record['fields']['observed'] ?? null;
            if (is_array($rawObserved)) {
                foreach (array_keys($rawObserved) as $name) {
                    if (!array_key_exists((string)$name, $observed)) {
                        $diag[] = self::diagnostic('unmapped_field', $resource, $id, (string)$name, 'observed');
                    }
                }
            }
            $record['fields']['observed'] = $observed;
            $record['money'] = $values['money'] ?? [];
            foreach ($record['references'] as $i => $ref) {
                if (in_array($ref['role'], ['supplier', 'customer'], true) && $ref['resource'] === 'contacts') {
                    $record['references'][$i]['role'] = 'contact';
                }
            }
            $byResource[$resource][$id] = $record;
        }
        return $byResource;
    }

    /**
     * @return array{0:string,1:array<string,string>,2:array<array-key,mixed>}
     */
    private static function decodeBundle(string $bundleJson): array {
        if ($bundleJson === '' || strlen($bundleJson) > FinanceApi::IMPORT_PREVIEW_MAX_BUNDLE_BYTES) {
            throw new DomainException('invalid_import_bundle');
        }
        try {
            $input = json_decode($bundleJson, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new DomainException('invalid_import_bundle');
        }
        if (!is_array($input) || array_is_list($input)
            || array_diff(array_keys($input), ['manifest', 'chunks', 'artifacts']) !== []
            || !is_string($input['manifest'] ?? null)
            || !is_array($input['chunks'] ?? []) || !is_array($input['artifacts'] ?? [])) {
            throw new DomainException('invalid_import_bundle');
        }
        return [$input['manifest'], $input['chunks'] ?? [],
            HistoricalRelationshipPreviewService::decodeArtifacts($input['artifacts'] ?? [])];
    }

    /**
     * One row per declared resource, plus unknown (not declared) supported ones.
     * A resource with any unverified chunk is wholly unavailable.
     *
     * @param array<string,mixed> $workspace
     * @param array<string,mixed> $manifest
     * @param array<string,mixed> $report
     * @param list<array<string,mixed>> $diag
     * @return list<array<string,mixed>>
     */
    private function coverage(array $workspace, array $manifest, array $report, array &$diag): array {
        $missing = array_flip(array_map('strval', $report['checkpoint']['missingChunks']));
        $partial = [];
        foreach ($manifest['chunks'] as $desc) {
            if ((string)$desc['workspaceId'] === (string)$workspace['id'] && isset($missing[(string)$desc['id']])) {
                $partial[(string)$desc['resource']] = true;
            }
        }
        $declared = [];
        foreach ($workspace['resources'] as $r) {
            $declared[(string)$r['resource']] = $r;
        }
        foreach (self::SUPPORTED as $resource) {
            if (in_array($resource, self::OPTIONAL, true)) {
                // Optional collection: a bundle without taxes or sales invoices never declares it, so its
                // absence is not a gap and leaves the coverage, diagnostics and mapping hash unchanged.
                continue;
            }
            $declared[$resource] ??= ['resource' => $resource, 'status' => 'not_declared', 'count' => null];
        }
        ksort($declared, SORT_STRING);
        $rows = [];
        foreach ($declared as $resource => $r) {
            $resource = (string)$resource;
            $status = (string)$r['status'];
            $reason = null;
            if (isset($partial[$resource])) {
                $state = 'unavailable';
                $reason = 'chunk_unverified';
            } elseif (!in_array($status, ['complete', 'empty'], true)) {
                $state = 'unavailable';
                $reason = $status;
            } elseif (!in_array($resource, self::SUPPORTED, true) && !in_array($resource, self::EFFECTS, true)) {
                $state = 'unsupported';
                $reason = 'no_destination_mapper';
            } else {
                $state = $status === 'empty' ? 'verified_empty' : 'mapped';
            }
            $rows[] = ['resource' => $resource, 'status' => $status,
                'declaredCount' => $r['count'], 'state' => $state, 'reason' => $reason];
            if ($state === 'unavailable') {
                $diag[] = self::diagnostic('unavailable_collection', $resource, null, null, $reason);
            } elseif ($state === 'unsupported') {
                $diag[] = self::diagnostic('unsupported_resource', $resource, null, null, $reason);
            }
        }
        return $rows;
    }

    /**
     * @param array<string,array<string,array<string,mixed>>> $byResource
     * @param array<string,bool> $usable
     * @param list<array<string,mixed>> $diag
     * @return array<string,list<array<string,mixed>>>
     */
    private function mapRecords(array $byResource, array $usable, array &$diag, string $workspaceId = '',
        bool $staged = false): array {
        $out = ['accounts' => [], 'contacts' => [], 'categories' => [], 'items' => [], 'taxRules' => [],
            'bills' => [], 'salesInvoices' => [], 'customFieldDefinitions' => [], 'customFieldValues' => []];
        $dupes = [];
        foreach (['accounts', 'contacts', 'categories', 'items', 'tax_rules'] as $resource) {
            $section = $resource === 'tax_rules' ? 'taxRules' : $resource;
            foreach ($byResource[$resource] ?? [] as $id => $record) {
                $id = (string)$id;
                $d = self::reporter($diag, $resource, $id);
                // Contacts, bank/cash accounts, items and categories may be archived: they are imported
                // inactive (history only, never reactivated). Deleted stays withheld.
                if (!self::eligible($record, $d, in_array($resource, ['contacts', 'accounts', 'items', 'categories'], true))) {
                    continue;
                }
                // A category layout has no enabled flag: its archived state alone makes it inactive.
                if ($record['state'] === 'archived' && !in_array($resource, ['contacts', 'categories'], true)
                    && (self::observed($record)['enabled'] ?? null) !== false) {
                    // An archived record must not arrive enabled: its explicit status contradicts its state.
                    $d('unqualified_field', 'enabled', 'archived_record_enabled');
                    continue;
                }
                $row = match ($resource) {
                    'accounts' => self::account($record, $d),
                    'contacts' => self::contact($record, $d),
                    'categories' => self::category($record, $d),
                    'tax_rules' => self::taxRule($record, $d),
                    default => self::item($record, $d),
                };
                if ($row === null) {
                    continue;
                }
                self::leftovers($record, $resource, $d);
                $key = match ($resource) {
                    'accounts', 'categories' => $row['code'],
                    'items' => $row['sku'],
                    default => null,
                };
                if ($key !== null) {
                    $dupes[$resource][$key][] = $id;
                }
                $out[$section][$id] = $row;
            }
        }
        // A destination key shared by several records is ambiguous: none is guessed.
        foreach ($dupes as $resource => $keys) {
            foreach ($keys as $ids) {
                if (count($ids) < 2) {
                    continue;
                }
                foreach ($ids as $id) {
                    unset($out[$resource][$id]);
                    $diag[] = self::diagnostic('duplicate_destination_key', $resource, $id, null, null);
                }
            }
        }
        // Revisions of one tax code may not overlap: the applicable rate would be ambiguous.
        $overlapping = [];
        $byCode = [];
        foreach ($out['taxRules'] as $idA => $a) {
            $byCode[(string)$a['code']][] = [(string)$idA, $a['validFrom'], $a['validThrough'] ?? '9999-12-31'];
        }
        foreach ($byCode as $group) {
            if (count($group) < 2) {
                continue;
            }
            usort($group, static fn(array $x, array $y): int => [$x[1], $x[0]] <=> [$y[1], $y[0]]);
            $maxEnd = null;
            $maxId = null;
            foreach ($group as [$gid, $from, $through]) {
                if ($maxEnd !== null && $from <= $maxEnd) {
                    $overlapping[$gid] = true;
                    $overlapping[(string)$maxId] = true;
                }
                if ($maxEnd === null || $through > $maxEnd) {
                    $maxEnd = $through;
                    $maxId = $gid;
                }
            }
        }
        ksort($overlapping, SORT_STRING);
        foreach (array_keys($overlapping) as $id) {
            unset($out['taxRules'][$id]);
            $diag[] = self::diagnostic('duplicate_destination_key', 'tax_rules', (string)$id, 'code', 'tax_period_overlap');
        }
        $knownCategories = [];
        foreach (array_keys($byResource['categories'] ?? []) as $knownId) {
            $knownCategories[(string)$knownId] = true;
        }
        $out['categories'] = $this->orderCategories($out['categories'], $diag, $knownCategories);
        $out['accounts'] = array_values($out['accounts']);
        $out['contacts'] = array_values($out['contacts']);
        $out['items'] = array_values($out['items']);
        $taxById = $out['taxRules'];
        $out['taxRules'] = array_values($out['taxRules']);
        $out['bills'] = $this->mapBills($byResource, $usable, $out['contacts'], $diag, $taxById, $workspaceId,
            false, $out['categories']);
        $out['salesInvoices'] = $this->mapBills($byResource, $usable, $out['contacts'], $diag, $taxById,
            $workspaceId, true, $out['categories']);
        [$out['customFieldDefinitions'], $out['customFieldValues']] = $this->mapCustomFields($byResource, $out, $diag,
            $staged);
        return $out;
    }

    /**
     * Internal mapper for a bounded group from the sealed store. The staged
     * reader supplies the complete parent/child dependency closure and
     * global collision decisions, not arbitrary client records. Do not use
     * the raw-observed fallback for a staged record without a pinned layout.
     */
    public function mapStagedPage(array $groups, string $resource, array $primaryIds,
        array $blocked, string $system, string $workspaceId): array {
        if (!in_array($resource, self::SUPPORTED, true) || in_array($resource, ['bill_lines', 'invoice_lines'], true)
            || !array_is_list($primaryIds) || count($primaryIds) > self::MAX_RECORDS) {
            throw new DomainException('invalid_capture_scope');
        }
        $byResource = [];
        $diag = [];
        $coverage = [];
        $usable = [];
        $total = 0;
        foreach ($groups as $kind => $entries) {
            if (!in_array($kind, self::SUPPORTED, true) || !array_is_list($entries)) {
                throw new DomainException('invalid_capture_scope');
            }
            $total += count($entries);
            if ($total > 250) throw new DomainException('invalid_capture_scope');
            $byResource[$kind] = [];
            $coverage[] = ['resource' => $kind, 'status' => $entries === [] ? 'empty' : 'complete',
                'state' => $entries === [] ? 'verified_empty' : 'mapped'];
            $usable[$kind] = true;
            foreach ($entries as $entry) {
                $record = json_decode(self::encode($entry['record']), true, 32, JSON_THROW_ON_ERROR);
                $id = $record['id'];
                if (isset($byResource[$kind][$id])) throw new DomainException('capture_content_integrity');
                if (!isset($record['fields']['layout'])) {
                    $diag[] = self::diagnostic('layout_unqualified', $kind, $id, 'layout_missing', null);
                    $record['layoutRejected'] = true;
                }
                if (isset($blocked[$kind][$id])) {
                    $diag[] = self::diagnostic('capture_mapping_conflict', $kind, $id, null, $blocked[$kind][$id]);
                    $record['layoutRejected'] = true;
                }
                $byResource[$kind][$id] = $record + ['workspaceId' => $workspaceId,
                    'resource' => $kind, 'sha256' => $entry['sha256']];
            }
            ksort($byResource[$kind], SORT_STRING);
        }
        $qualified = $this->applyLayouts($byResource, $coverage, $workspaceId, $diag);
        $rows = $this->mapRecords($qualified, $usable, $diag, $workspaceId, true);
        $section = match ($resource) {
            'tax_rules' => 'taxRules', 'invoices' => 'salesInvoices',
            'custom_field_definitions' => 'customFieldDefinitions', 'custom_field_values' => 'customFieldValues',
            default => $resource,
        };
        $primary = array_values(array_filter($rows[$section],
            static fn(array $row): bool => in_array($row['sourceId'], $primaryIds, true)));
        $mapped = count($primary);
        // Category ancestry is applied in one ordered native batch, so a
        // parent whose source identity sorts after its child is not lost.
        // Other dependencies have their own earlier resource pages; native
        // mapping plans require those durable origin mappings to exist.
        $selected = $resource === 'categories' && $mapped > 0 ? $rows[$section] : $primary;
        try {
            $batches = $this->batches([$section => $selected] + array_fill_keys(array_keys(self::SECTIONS), []),
                $system, $workspaceId, $diag);
            if (count($batches) > 1 || ($selected !== [] && ($batches[0]['records'] ?? 0) !== count($selected))) {
                throw new DomainException('invalid_import_size');
            }
        } catch (DomainException $e) {
            if ($e->getMessage() !== 'invalid_import_size' || count($primaryIds) !== 1) throw $e;
            // A single primary record and its dependencies are atomic. Withhold
            // the complete group rather than offering a partial batch or stopping
            // the capture cursor. Multi-record pages are retried with fewer rows.
            $diag[] = self::diagnostic('capture_mapping_group_too_large', $resource, $primaryIds[0], null, null);
            return ['mapped' => 0, 'batch' => null, 'diagnostics' => $diag, 'taxDependencies' => []];
        }
        // The captured revision of every tax rule a document line depends on. The
        // batch carries only the document, so the native plan compares these with
        // the mapped origin instead of trusting the source rule id alone.
        $taxDependencies = [];
        if (in_array($resource, ['bills', 'invoices'], true)) {
            $taxById = [];
            foreach ($rows['taxRules'] as $taxRow) {
                $taxById[$taxRow['sourceId']] = $taxRow;
            }
            foreach ($selected as $document) {
                foreach ($document['lines'] as $documentLine) {
                    foreach ($documentLine['taxRuleSourceIds'] as $taxId) {
                        if (isset($taxById[$taxId])) {
                            $taxDependencies[$taxId] = $taxById[$taxId];
                        }
                    }
                }
            }
            ksort($taxDependencies, SORT_STRING);
        }
        return ['mapped' => $mapped, 'batch' => $batches[0] ?? null, 'diagnostics' => $diag,
            'taxDependencies' => array_values($taxDependencies)];
    }

    /**
     * A journal kind is accepted only on a staged page: there the destination plan resolves the
     * historical journal of the source cash transaction. A direct bundle keeps rejecting it per
     * record (custom_field_entity_unsupported), as before journal fields existed.
     */
    private static function customEntityAccepted(string $kind, bool $staged): bool {
        return array_key_exists($kind, self::CUSTOM_ENTITIES) && ($staged || $kind !== 'journal');
    }

    /**
     * Custom-field definitions and typed values. Each unsupported type, unsupported or unmapped
     * entity, unmapped definition, required-field interaction, definition-limit overrun and
     * ambiguous key is a distinct diagnostic and withholds only that record. Values stay exact
     * strings (a boolean is exactly "true"/"false"); nothing is coerced or defaulted. A staged page
     * ($staged) carries no entities: like a journal value, its entity is resolved only by the plan
     * through durable destinations (an unimported one is custom_field_entity_not_imported).
     *
     * @param array<string,array<string,array<string,mixed>>> $byResource
     * @param array<string,list<array<string,mixed>>> $mapped Already mapped entity sections
     * @param list<array<string,mixed>> $diag
     * @return array{0:list<array<string,mixed>>,1:list<array<string,mixed>>}
     */
    private function mapCustomFields(array $byResource, array $mapped, array &$diag, bool $staged = false): array {
        $entities = [];
        foreach (self::CUSTOM_ENTITIES as $kind => $section) {
            $entities[$kind] = $section === null ? [] : array_flip(array_map(
                static fn(array $r): string => (string)$r['sourceId'], $mapped[$section] ?? []));
        }
        $resource = 'custom_field_definitions';
        $definitions = [];
        $byIdentity = [];
        foreach ($byResource[$resource] ?? [] as $id => $record) {
            $id = (string)$id;
            $d = self::reporter($diag, $resource, $id);
            if (!self::eligible($record, $d)) {
                continue;
            }
            if (!array_key_exists('layout', is_array($record['fields']) ? $record['fields'] : [])) {
                $d('layout_unqualified', 'layout_missing');
                continue;
            }
            $o = self::observed($record);
            $kind = (string)($o['entity_kind'] ?? '');
            $type = (string)($o['field_type'] ?? '');
            $options = $o['options'] ?? [];
            $key = (string)($o['key'] ?? '');
            self::leftovers($record, $resource, $d);
            if (!self::customEntityAccepted($kind, $staged)) {
                $d('custom_field_entity_unsupported', 'entity_kind', $kind);
                continue;
            }
            if (!in_array($type, CustomFieldService::supportedTypes(), true)) {
                $d('custom_field_type_unsupported', 'field_type', $type);
                continue;
            }
            if (!is_array($options) || !array_is_list($options)
                || !is_string($o['label'] ?? null) || !is_bool($o['required'] ?? null)
                || CustomFieldService::definitionReason($key, $o['label'], $type, $o['required'], $options) !== null) {
                $d('unqualified_field', 'definition', 'native_rules');
                continue;
            }
            if ($o['required'] && $entities[$kind] !== []) {
                // Entities of this kind are imported without the field: a required field would
                // leave every one of them incomplete. Never imported by inference.
                $d('custom_field_required_interaction', 'required', 'entities_delivered_without_value');
                continue;
            }
            $definitions[$id] = ['sourceId' => $id, 'key' => $key, 'label' => $o['label'], 'type' => $type,
                'entityKind' => $kind, 'required' => $o['required'], 'options' => $options];
            $byIdentity[$kind . "\0" . $key][] = $id;
        }
        foreach ($byIdentity as $ids) {
            if (count($ids) < 2) {
                continue;
            }
            foreach ($ids as $id) {
                unset($definitions[$id]);
                $diag[] = self::diagnostic('duplicate_destination_key', $resource, $id, 'key', null);
            }
        }
        // Per-entity definition limit (native: 30): the excess, by origin ID, is withheld.
        ksort($definitions, SORT_STRING);
        $perKind = [];
        foreach ($definitions as $id => $row) {
            $perKind[$row['entityKind']] = ($perKind[$row['entityKind']] ?? 0) + 1;
            if ($perKind[$row['entityKind']] > self::MAX_CUSTOM_DEFINITIONS) {
                unset($definitions[$id]);
                $diag[] = self::diagnostic('custom_field_limit', $resource, (string)$id, 'entity_kind',
                    $row['entityKind']);
            }
        }
        $identity = [];
        foreach ($definitions as $row) {
            $identity[$row['entityKind'] . "\0" . $row['key']] = $row;
        }

        $resource = 'custom_field_values';
        $values = [];
        $targets = [];
        foreach ($byResource[$resource] ?? [] as $id => $record) {
            $id = (string)$id;
            $d = self::reporter($diag, $resource, $id);
            if (!self::eligible($record, $d)) {
                continue;
            }
            if (!array_key_exists('layout', is_array($record['fields']) ? $record['fields'] : [])) {
                $d('layout_unqualified', 'layout_missing');
                continue;
            }
            $o = self::observed($record);
            self::leftovers($record, $resource, $d);
            $kind = (string)($o['entity_kind'] ?? '');
            if (!self::customEntityAccepted($kind, $staged)) {
                $d('custom_field_entity_unsupported', 'entity_kind', $kind);
                continue;
            }
            $definition = $identity[$kind . "\0" . (string)($o['definition_key'] ?? '')] ?? null;
            if ($definition === null) {
                $d('custom_field_definition_unmapped', 'definition_key', (string)($o['definition_key'] ?? ''));
                continue;
            }
            $entityId = (string)($o['entity_id'] ?? '');
            if (!$staged && !isset($entities[$kind][$entityId])) {
                $d('custom_field_entity_unmapped', 'entity_id', $entityId);
                continue;
            }
            $raw = $o['value'] ?? null;
            $typed = $raw;
            if ($definition['type'] === 'boolean') {
                $typed = $raw === 'true' ? true : ($raw === 'false' ? false : null);
            }
            if ($typed === null || !CustomFieldService::acceptsExactly($definition['type'],
                $definition['options'], $typed)) {
                $d('unqualified_field', 'value', 'not_exact_for_' . $definition['type']);
                continue;
            }
            $targets[$kind . "\0" . $entityId . "\0" . $definition['sourceId']][] = $id;
            $values[$id] = ['sourceId' => $id, 'entityKind' => $kind, 'entitySourceId' => $entityId,
                'definitionSourceId' => $definition['sourceId'], 'type' => $definition['type'],
                'value' => $typed];
        }
        foreach ($targets as $ids) {
            if (count($ids) < 2) {
                continue;
            }
            foreach ($ids as $id) {
                unset($values[$id]);
                $diag[] = self::diagnostic('duplicate_destination_key', $resource, $id, 'definition_key', null);
            }
        }
        ksort($values, SORT_STRING);
        return [array_values($definitions), array_values($values)];
    }

    /**
     * Parents first (depth, then origin ID); unresolved or cyclic parents are withheld.
     *
     * @param array<string,array<string,mixed>> $rows
     * @param list<array<string,mixed>> $diag
     * @return list<array<string,mixed>>
     */
    private function orderCategories(array $rows, array &$diag, array $known = []): array {
        $children = [];
        $queue = [];
        $reason = [];
        foreach ($rows as $id => $row) {
            $parent = $row['parentSourceId'];
            if ($parent === null) {
                continue;
            }
            if (!isset($rows[$parent])) {
                $queue[] = $id;
                // A parent present in the source but not mapped (invalid native key, unsupported
                // kind, ambiguous) is distinguished from one absent from the source.
                $reason[$id] = isset($known[$parent]) ? 'parent_present_but_not_mapped' : 'parent_absent_from_source';
            } else {
                $children[$parent][] = $id;
                if ($rows[$parent]['kind'] !== $row['kind']) {
                    // The native planner would block the whole batch (incompatible_parent_kind).
                    $queue[] = $id;
                    $reason[$id] = 'incompatible_parent_kind';
                }
            }
        }
        // Withhold rows with a missing or kind-incompatible parent and cascade to their descendants (linear).
        for ($i = 0; $i < count($queue); $i++) {
            $id = $queue[$i];
            if (!isset($rows[$id])) {
                continue;
            }
            unset($rows[$id]);
            $diag[] = self::diagnostic('unresolved_reference', 'categories', (string)$id,
                'parent_category', $reason[$id] ?? 'target_unavailable_or_withheld');
            foreach ($children[$id] ?? [] as $child) {
                $queue[] = $child;
            }
        }
        $depth = [];
        $queue = [];
        foreach ($rows as $id => $row) {
            if ($row['parentSourceId'] === null) {
                $depth[$id] = 0;
                $queue[] = $id;
            }
        }
        $over = [];
        for ($i = 0; $i < count($queue); $i++) {
            $id = $queue[$i];
            foreach ($children[$id] ?? [] as $child) {
                if (isset($rows[$child]) && !isset($depth[$child])) {
                    $depth[$child] = $depth[$id] + 1;
                    // Native chain limit (ImportService): 47 ancestors, 48 with an account code.
                    $limit = $rows[$child]['accountCode'] !== null ? 48 : 47;
                    if (isset($over[$id]) || $depth[$child] > $limit) {
                        $over[$child] = true;
                    }
                    $queue[] = $child;
                }
            }
        }
        foreach ($rows as $id => $row) {
            if (!isset($depth[$id])) {
                unset($rows[$id]);
                $diag[] = self::diagnostic('unresolved_reference', 'categories', (string)$id,
                    'parent_category', 'reference_cycle');
            } elseif (isset($over[$id])) {
                unset($rows[$id]);
                $diag[] = self::diagnostic('unresolved_reference', 'categories', (string)$id,
                    'parent_category', 'category_depth_exceeded');
            }
        }
        uksort($rows, static fn($a, $b): int => [$depth[$a], (string)$a] <=> [$depth[$b], (string)$b]);
        return array_values($rows);
    }

    /**
     * @param array<string,array<string,array<string,mixed>>> $byResource
     * @param array<string,bool> $usable
     * @param list<array<string,mixed>> $contacts
     * @param list<array<string,mixed>> $diag
     * @return list<array<string,mixed>>
     */
    private function mapBills(array $byResource, array $usable, array $contacts, array &$diag,
        array $taxRules = [], string $workspaceId = '', bool $sales = false, array $categories = []): array {
        // Purchase bills and sales invoices share one evidence contract and one code path.
        $docRes = $sales ? 'invoices' : 'bills';
        $lineRes = $sales ? 'invoice_lines' : 'bill_lines';
        $role = $sales ? 'invoice' : 'bill';
        $code = $sales ? 'incompatible_invoice_layout' : 'incompatible_bill_layout';
        $known = [];
        foreach ($contacts as $contact) {
            $known[$contact['sourceId']] = (string)$contact['kind'];
        }
        // Only categories that this bundle itself carries into the plan can classify a document.
        $knownCategories = [];
        foreach ($categories as $category) {
            $knownCategories[(string)$category['sourceId']] = (string)$category['kind'];
        }
        // A historical document keeps the category the source gave it, a parent category included: only native
        // classification (new documents, reclassification) is restricted to leaves.
        $linesOf = [];
        $ambiguous = [];
        foreach ($byResource[$lineRes] ?? [] as $id => $record) {
            $d = self::reporter($diag, $lineRes, (string)$id);
            $parents = [];
            foreach ($record['references'] as $ref) {
                if ($ref['type'] === 'parent' && $ref['role'] === $role && $ref['resource'] === $docRes) {
                    $parents[] = (string)$ref['id'];
                }
            }
            if ($parents === []) {
                $d($code, $role, 'line_without_' . $role);
                continue;
            }
            if (count(array_unique($parents)) > 1 || count($parents) > 1) {
                // The owning document is unknowable: the line and every candidate are withheld.
                $d('ambiguous_reference', $role, 'several_' . $role . '_parents');
                foreach ($parents as $candidate) {
                    $ambiguous[$candidate] = true;
                }
                continue;
            }
            $linesOf[$parents[0]][(string)$id] = $record;
        }
        $bills = [];
        $numbers = [];
        foreach ($byResource[$docRes] ?? [] as $id => $record) {
            $id = (string)$id;
            $d = self::reporter($diag, $docRes, $id);
            // Archived: history of a document deleted in the source system (read-only, no live effect).
            if (!self::eligible($record, $d, true)) {
                continue;
            }
            if (!($usable[$lineRes] ?? false)) {
                $d($code, $lineRes, $lineRes . '_unavailable');
                continue;
            }
            if (isset($ambiguous[$id])) {
                $d($code, $lineRes, 'ambiguous_line_parent');
                continue;
            }
            // An archived line never belongs to a live document, nor a live line to archived history.
            foreach ($linesOf[$id] ?? [] as $line) {
                if (($line['state'] ?? null) !== $record['state']) {
                    $d('incompatible_bill_layout', 'state', 'line_state_mismatch');
                    continue 2;
                }
            }
            $row = self::bill($record, $linesOf[$id] ?? [], $known, $diag, $taxRules, $workspaceId, $sales,
                $knownCategories);
            if ($row === null) {
                continue;
            }
            self::leftovers($record, $docRes, $d);
            $numbers[$row['number']][] = $id;
            $bills[$id] = $row;
        }
        foreach ($numbers as $ids) {
            if (count($ids) > 1) {
                foreach ($ids as $id) {
                    unset($bills[$id]);
                    $diag[] = self::diagnostic('duplicate_destination_key', $docRes, $id, 'number', null);
                }
            }
        }
        // Lines whose document is not in a verified collection are individually visible.
        foreach ($linesOf as $billId => $lines) {
            if (!isset($byResource[$docRes][$billId])) {
                foreach (array_keys($lines) as $lineId) {
                    $diag[] = self::diagnostic('unresolved_reference', $lineRes, (string)$lineId,
                        $role, 'target_unavailable_or_absent');
                }
            }
        }
        if ($sales) {
            // The destination row names the party customerSourceId; nothing else differs.
            foreach ($bills as $id => $row) {
                $row['customerSourceId'] = $row['supplierSourceId'];
                unset($row['supplierSourceId']);
                $bills[$id] = $row;
            }
        }
        return array_values($bills);
    }

    /**
     * @param array<string,mixed> $record
     * @param array<string,array<string,mixed>> $lines
     * @param array<string,bool> $contacts
     * @param list<array<string,mixed>> $diag
     * @param array<string,array<string,mixed>> $taxRules Mapped tax rules of this workspace by origin ID
     * @return array<string,mixed>|null
     */
    private static function bill(array $record, array $lines, array $contacts, array &$diag,
        array $taxRules = [], string $workspaceId = '', bool $sales = false, array $categories = []): ?array {
        $docRes = $sales ? 'invoices' : 'bills';
        $d = self::reporter($diag, $docRes, (string)$record['id'], $sales);
        $o = self::observed($record);
        $ok = true;
        $bad = static function (string $field, ?string $detail = null) use (&$ok, $d): void {
            $ok = false;
            $d('unqualified_field', $field, $detail);
        };
        $rawNumber = $o['number'] ?? null;
        $number = is_string($rawNumber) && preg_match('/[\x00-\x1F\x7F]/', $rawNumber) === 0
            ? self::text($rawNumber, 80) : null;
        $number = $number === null ? null : strtoupper($number);
        if ($number === null || preg_match('~^[A-Z0-9_./: -]{2,80}$~D', $number) !== 1) {
            $bad('number');
            $number = null;
        }
        $issue = self::day($o['issue_on'] ?? null);
        $due = self::day($o['due_on'] ?? null);
        if ($issue === null) {
            $bad('issue_on');
        }
        if ($due === null) {
            $bad('due_on');
        }
        $status = self::text($o['status'] ?? null, 32);
        $status = $status === null ? null : strtolower($status);
        if ($status === null || preg_match('/^[a-z0-9_ -]{1,32}$/D', $status) !== 1) {
            $bad('status', 'explicit_status_required');
            $status = null;
        } elseif (!in_array($status, self::BILL_STATUSES, true)) {
            $bad('status', 'status_unrecognized');
            $status = null;
        }
        $country = self::text($o['country'] ?? null, 2);
        $country = $country === null ? null : strtoupper($country);
        if ($country === null || preg_match('/^[A-Z]{2}$/D', $country) !== 1) {
            $bad('country');
            $country = null;
        }
        $region = null;
        if (array_key_exists('region', $o) && $o['region'] !== null) {
            $region = self::text($o['region'], 32);
            $region = $region === null ? null : strtoupper($region);
            if ($region === null || preg_match('/^[A-Z0-9-]{1,32}$/D', $region) !== 1) {
                $bad('region');
                $region = null;
            }
        }
        $reference = null;
        if (array_key_exists('reference', $o) && $o['reference'] !== null) {
            $reference = self::text($o['reference'], 80);
            if ($reference === null) {
                $bad('reference');
            }
        }
        // Original document evidence: exact canonical text, no trimming or case-folding.
        $evidence = ['source_number' => null, 'notes' => null, 'order_reference' => null];
        foreach (['source_number' => 80, 'notes' => 10000, 'order_reference' => 80] as $field => $limit) {
            if (!array_key_exists($field, $o) || $o[$field] === null) {
                continue;
            }
            $evidence[$field] = self::exactText($o[$field], $limit, $field === 'notes');
            if ($evidence[$field] === null) {
                $bad($field);
            }
        }
        $sourceNumber = $evidence['source_number'];
        $sourceNotes = $evidence['notes'];
        $orderReference = $evidence['order_reference'];
        if (array_key_exists('order_reference_verified', $o) && !is_bool($o['order_reference_verified'])) {
            $bad('order_reference_verified');
        }
        // An order reference is carried only when the source marks it verified.
        if (($o['order_reference_verified'] ?? false) !== true) {
            $orderReference = null;
        }
        $supplier = null;
        $suppliers = [];
        $categoryRefs = [];
        foreach ($record['references'] as $ref) {
            if ($ref['type'] === 'reference' && $ref['role'] === 'contact' && $ref['resource'] === 'contacts') {
                $suppliers[] = (string)$ref['id'];
            } elseif ($ref['type'] === 'reference' && $ref['role'] === 'category' && $ref['resource'] === 'categories') {
                $categoryRefs[] = (string)$ref['id'];
            } else {
                $d('reference_not_carried', (string)$ref['role'], null);
            }
        }
        if (count($suppliers) > 1) {
            // Never pick one of several suppliers.
            $ok = false;
            $d('ambiguous_reference', 'contact', 'several_supplier_references');
            $supplier = null;
        } elseif ($suppliers !== []) {
            $supplier = $suppliers[0];
        }
        if (count($suppliers) > 1) {
            // Reported above; no extra supplier diagnostic.
        } elseif ($supplier === null) {
            $bad('contact', 'supplier_reference_required');
        } elseif (!isset($contacts[$supplier])) {
            $ok = false;
            $d('unresolved_reference', 'contact', 'target_unavailable_or_withheld');
            $supplier = null;
        } elseif ($sales && !in_array($contacts[$supplier], ['customer', 'both'], true)) {
            // A vendor-only contact is never guessed into a customer.
            $ok = false;
            $d('unresolved_reference', 'contact', 'contact_not_customer');
            $supplier = null;
        }
        // The category only classifies the document: an unresolvable one is reported and left out,
        // never guessed, and never withholds the financial evidence (it can be set natively later).
        $category = null;
        if (count($categoryRefs) > 1) {
            $d('ambiguous_reference', 'category', 'several_category_references');
        } elseif ($categoryRefs !== []) {
            $wanted = $sales ? 'income' : 'expense';
            if (!isset($categories[$categoryRefs[0]])) {
                $d('unresolved_reference', 'category', 'target_unavailable_or_withheld');
            } elseif ($categories[$categoryRefs[0]] !== $wanted) {
                $d('unresolved_reference', 'category', 'category_kind_mismatch');
            } else {
                $category = $categoryRefs[0];
            }
        }
        $money = self::money($record, $docRes, $d, true);
        if ($money === null) {
            $ok = false;
        }
        if ($money !== null && isset($money['_currency'])
            && CurrencyMetadata::readMetadata($money['_currency'])['currencyPrecision'] !== $money['_scale']) {
            $ok = false;
            $d('currency_scale_mismatch', 'currency', null);
        }
        $total = $money['total'] ?? null;
        if ($money !== null && $total === null) {
            $bad('total', 'amount_required');
        }
        $currency = $money['_currency'] ?? null;
        $scale = $money['_scale'] ?? null;
        $lineRows = [];
        if ($lines === []) {
            $ok = false;
            $d('incompatible_bill_layout', 'bill_lines', 'no_lines');
        } elseif (count($lines) > NeutralRecordLayout::MAX_BILL_LINES) {
            $ok = false;
            $d('incompatible_bill_layout', 'bill_lines', 'too_many_lines');
        } else {
            foreach ($lines as $line) {
                $row = self::billLine($line, $currency, $scale, $diag, $taxRules, $workspaceId, $sales);
                if ($row === null) {
                    $ok = false;
                    $d('incompatible_bill_layout', 'bill_lines', 'invalid_line');
                    continue;
                }
                $lineRows[] = $row;
            }
        }
        $adjustment = $o['rounding_adjustment_minor'] ?? null;
        $adjustmentLabel = $o['rounding_adjustment_description'] ?? null;
        if ($adjustment !== null || $adjustmentLabel !== null) {
            // A source rounding residue of exactly one minor unit becomes one explicit sourceless line (a
            // negative one is a historical adjustment: no tax, no discount); the totals below must still agree.
            $label = is_string($adjustmentLabel) ? self::exactText(trim($adjustmentLabel), 255) : null;
            if (!in_array($adjustment, [-1, 1], true) || $label === null || $label === ''
                || count($lineRows) >= NeutralRecordLayout::MAX_BILL_LINES) {
                $ok = false;
                $d('incompatible_bill_layout', 'rounding_adjustment_minor', 'invalid_rounding_adjustment');
            } elseif ($lineRows !== []) {
                $lineRows[] = ['sourceId' => null, 'description' => $label, 'quantity' => $adjustment,
                    'unitPriceMinor' => 1, 'discountMinor' => 0, 'taxRuleSourceIds' => []];
            }
        }
        // Archived history carries the exact instant of its deletion in the source system; a live
        // document never does.
        $deletedAt = $o['source_deleted_at'] ?? null;
        if ($record['state'] === 'archived') {
            $instant = is_string($deletedAt) ? \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z',
                $deletedAt, new \DateTimeZone('UTC')) : false;
            if ($instant === false || $instant->format('Y-m-d\TH:i:s\Z') !== $deletedAt) {
                $ok = false;
                $d('incompatible_bill_layout', 'source_deleted_at', 'archived_without_deletion_instant');
            }
        } elseif ($deletedAt !== null) {
            $bad('source_deleted_at', 'live_document_with_deletion_instant');
        }
        if ($issue !== null && $due !== null && $due < $issue) {
            $bad('due_on', 'due_before_issue');
        }
        $taxed = false;
        $recordedTax = false;
        $recordedIds = [];
        foreach ($lineRows as $lr) {
            $recordedTax = $recordedTax || isset($lr['recordedWithholdings']);
            $taxed = $taxed || $lr['taxRuleSourceIds'] !== [] || isset($lr['recordedWithholdings']);
            foreach ($lr['recordedWithholdings'] ?? [] as $component) {
                if (isset($recordedIds[$component['source_id']])) {
                    $ok = false;
                    $d('incompatible_bill_layout', 'recorded_withholdings', 'duplicate_historical_component');
                }
                $recordedIds[$component['source_id']] = true;
            }
        }
        if ($recordedTax && !isset($money['withheld'], $money['subtotal'], $money['tax'])) {
            $ok = false;
            $d('incompatible_bill_layout', 'withheld', 'recorded_withholding_total_required');
        }
        if ($ok && $taxed && $total !== null && $issue !== null && $country !== null) {
            // Rules apply by jurisdiction and effective date exactly as TaxService::ruleForDate,
            // and the expected totals come from TaxCalculator (the native authority). A source
            // value is only compared, never completed.
            $base = 0;
            $taxSum = 0;
            $expected = 0;
            $withheldSum = 0;
            foreach ($lineRows as $lr) {
                $snapshots = [];
                foreach ($lr['taxRuleSourceIds'] as $ruleId) {
                    $rule = $taxRules[$ruleId];
                    if ($rule['country'] !== $country || ($rule['region'] !== null && $rule['region'] !== $region)) {
                        $ok = false;
                        $d('incompatible_bill_layout', 'tax_rule', 'tax_jurisdiction_mismatch');
                        continue;
                    }
                    if ($issue < $rule['validFrom'] || ($rule['validThrough'] !== null && $issue > $rule['validThrough'])) {
                        $ok = false;
                        $d('incompatible_bill_layout', 'tax_rule', 'tax_rule_not_effective');
                        continue;
                    }
                    $snapshots[] = ['code' => $rule['code'], 'kind' => $rule['kind'],
                        'rate_bps' => $rule['rateBps'], 'inclusive' => $rule['inclusive']];
                }
                if (!$ok) {
                    break;
                }
                try {
                    $calc = match (true) {
                        isset($lr['recordedWithholdings']) => \OCA\LibreFinance\Domain\Invoicing\TaxCalculator::calculateRecordedWithholding(
                            $lr['quantity'], $lr['unitPriceMinor'], $lr['discountMinor'], $lr['recordedWithholdings']),
                        $lr['quantity'] < 0 => \OCA\LibreFinance\Domain\Invoicing\TaxCalculator::calculateHistoricalAdjustment(
                            $lr['quantity'], $lr['unitPriceMinor']),
                        default => \OCA\LibreFinance\Domain\Invoicing\TaxCalculator::calculateComponents(
                            $lr['quantity'], $lr['unitPriceMinor'], $lr['discountMinor'], $snapshots),
                    };
                } catch (DomainException $e) {
                    $ok = false;
                    $d('incompatible_bill_layout', 'tax_rule', $e->getMessage());
                    break;
                }
                $base += $calc['baseMinor'];
                $taxSum += $calc['taxMinor'];
                $expected += $calc['totalMinor'];
                $withheldSum += $calc['withheldMinor'];
            }
            // The historical contract bounds the final totals, not each prefix.
            // At most MAX_BILL_LINES (1000) individually bounded lines fit in a 64-bit accumulator.
            if ($ok && ($base < 0 || $expected <= 0)) {
                $ok = false;
                $d('incompatible_bill_layout', 'total', 'invalid_invoice_total');
            }
            foreach ([$base, $taxSum, $withheldSum, $expected] as $component) {
                if ($ok && abs($component) > \OCA\LibreFinance\Domain\Invoicing\TaxCalculator::MAX_MINOR) {
                    $ok = false;
                    $d('incompatible_bill_layout', 'total', 'invalid_invoice_total');
                    break;
                }
            }
            if ($ok && ($expected !== $total
                || (($money['subtotal'] ?? null) !== null && $money['subtotal'] !== $base)
                || (($money['tax'] ?? null) !== null && $money['tax'] !== $taxSum)
                || (($money['withheld'] ?? null) !== null && $money['withheld'] !== $withheldSum))) {
                $ok = false;
                $d('incompatible_bill_layout', 'total', 'total_mismatch_tax_rules');
            }
        } elseif ($ok && $total !== null && $lineRows !== []) {
            // Lines carry tax_evidence none, so the exact line sum must equal the total
            // (and any explicit subtotal; an explicit tax must be zero). No rounding.
            $sum = 0;
            foreach ($lineRows as $lr) {
                $sum += $lr['quantity'] * $lr['unitPriceMinor'] - $lr['discountMinor'];
            }
            if (!is_int($sum) || $sum !== $total
                || (($money['subtotal'] ?? null) !== null && $money['subtotal'] !== $sum)
                || (($money['tax'] ?? null) !== null && $money['tax'] !== 0)
                || (($money['withheld'] ?? null) !== null && $money['withheld'] !== 0)) {
                $ok = false;
                $d('incompatible_bill_layout', 'total', 'total_mismatch_lines');
            }
        }
        if ($ok && $total !== null && $total <= 0) {
            // Native historical bill import rejects paid >= total, so a non-positive total
            // would fail at apply (import_bill_status_review) and block its batch peers.
            $ok = false;
            $d('bill_payment_review_required', 'status', 'total_not_positive');
        }
        if ($ok && $status !== null && $total !== null) {
            // Native payment-evidence rules (ImportService::billStatusReasons): a bill whose
            // evidence needs review would make its whole batch not ready, so it is withheld
            // individually here. Absent evidence stays absent; explicit paid zero stays eligible.
            $paid = $money['paid'] ?? null;
            // A historical document may be paid by evidence only when the explicit paid amount equals the
            // total (outstanding zero); no payment or settlement is ever created from it.
            $consistent = match ($status) {
                'open' => $paid === 0,
                'partial' => $paid !== null && $paid > 0 && $paid < $total,
                'paid' => $total > 0 && $paid !== null && $paid === $total,
                'draft', 'cancelled' => $paid === 0,
                default => false,
            };
            if (!$consistent) {
                $ok = false;
                $d('bill_payment_review_required', 'status',
                    $paid === null && $status !== 'paid' ? 'payment_evidence_missing' : $status);
            }
        }
        if (!$ok || $number === null || $issue === null || $due === null || $status === null
            || $country === null || $supplier === null || $currency === null || $scale === null
            || $total === null) {
            return null;
        }
        $names = array_diff(array_keys($o), self::KNOWN['bills']);
        $unmapped = $record['fields']['unmapped'] ?? null;
        foreach (array_keys(is_array($unmapped) ? $unmapped : []) as $name) {
            $names[] = $name;
        }
        $names = array_values(array_unique(array_filter(array_map('strval', $names),
            static fn(string $n): bool => preg_match('/^[A-Za-z0-9_.:\[\]-]{1,64}$/D', $n) === 1)));
        sort($names, SORT_STRING);
        return [
            'sourceId' => (string)$record['id'], 'number' => $number,
            'supplierSourceId' => $supplier, 'issueOn' => $issue, 'dueOn' => $due,
            'reference' => $reference, 'currency' => $currency, 'currencyScale' => $scale,
            'status' => $status, 'totalMinor' => $total,
            'subtotalMinor' => $money['subtotal'] ?? null, 'taxMinor' => $money['tax'] ?? null,
            'paidMinor' => $money['paid'] ?? null,
            'country' => $country, 'region' => $region,
            'unmappedFields' => array_slice($names, 0, 50), 'lines' => $lineRows,
            // Legacy payloads without the evidence keep the exact previous row shape.
        ] + (isset($money['withheld']) ? ['withheldMinor' => $money['withheld']] : [])
            + array_filter(['sourceNumber' => $sourceNumber, 'notes' => $sourceNotes,
            'orderReference' => $orderReference, 'categorySourceId' => $category,
            // Archived history only: live rows keep the exact previous row shape (and payload hash).
            'sourceDeletedAt' => $record['state'] === 'archived' ? $deletedAt : null],
            static fn(?string $v): bool => $v !== null);
    }

    /**
     * @param array<string,mixed> $line
     * @param list<array<string,mixed>> $diag
     * @return array<string,mixed>|null
     */
    private static function billLine(array $line, ?string $currency, ?int $scale, array &$diag,
        array $taxRules = [], string $workspaceId = '', bool $sales = false): ?array {
        $lineRes = $sales ? 'invoice_lines' : 'bill_lines';
        $parentRole = $sales ? 'invoice' : 'bill';
        $d = self::reporter($diag, $lineRes, (string)$line['id'], $sales);
        if (!self::eligible($line, $d, true)) {
            return null;
        }
        $o = self::observed($line);
        $ok = true;
        $description = self::text($o['description'] ?? null, 255);
        if ($description === null) {
            $ok = false;
            $d('unqualified_field', 'description', null);
        }
        $quantity = $o['quantity'] ?? null;
        // Native TaxCalculator limit: quantities above 100000 are rejected for the whole batch.
        if (is_int($quantity) && $quantity !== 0 && $quantity >= -100000 && $quantity <= 100000) {
            $quantity = (int)$quantity;
        } elseif (is_string($quantity)
            && preg_match('/^(-?)([0-9]{1,12})(?:\.0{1,8})?$/D', $quantity, $qm) === 1
            && ($qs = ltrim($qm[2], '0')) !== '' && strlen($qs) <= 6 && (int)$qs <= 100000) {
            // Exact whole decimal text, preserving the sign of historical adjustments.
            $quantity = (int)($qm[1] . $qs);
        } else {
            $ok = false;
            $d('unqualified_field', 'quantity', 'explicit_quantity_required');
        }
        $money = self::money($line, $lineRes, $d, true);
        $unit = $money['unit_price'] ?? null;
        if ($money === null) {
            $ok = false;
        } elseif ($unit === null) {
            $ok = false;
            $d('unqualified_field', 'unit_price', 'amount_required');
        } elseif ($currency !== null && ($money['_currency'] !== $currency || $money['_scale'] !== $scale)) {
            $ok = false;
            $d('currency_mismatch', 'unit_price', 'line_currency_differs_from_bill');
        }
        // An absent discount is never an inferred zero; an explicit zero is valid.
        if ($money !== null && $unit !== null && ($money['discount'] ?? null) === null) {
            $ok = false;
            $d('unqualified_field', 'discount', 'amount_required');
        } elseif ($money !== null && $unit !== null && is_int($quantity)
            && $quantity > 0 && $money['discount'] > $quantity * $unit) {
            // The native calculator rejects a discount above the line gross (invalid_discount).
            $ok = false;
            $d('incompatible_bill_layout', 'discount', 'discount_exceeds_line_gross');
        }
        // The native calculator rejects a line whose gross exceeds its limit for the whole batch.
        if ($money !== null && $unit !== null && is_int($quantity) && $quantity !== 0
            && $unit > intdiv(\OCA\LibreFinance\Domain\Invoicing\TaxCalculator::MAX_MINOR, abs($quantity))) {
            $ok = false;
            $d('incompatible_bill_layout', 'unit_price', 'line_gross_exceeds_native_limit');
        }
        $evidence = $o['tax_evidence'] ?? null;
        $ruleIds = [];
        foreach ($line['references'] as $ref) {
            if ($ref['role'] === 'tax_rule' || $ref['resource'] === 'tax_rules') {
                if ($evidence !== 'rules') {
                    // Tax evidence none/absent cannot carry a rule: withheld, never dropped.
                    $ok = false;
                    $d('tax_rule_not_carried', 'tax_rule', null);
                    continue;
                }
                $target = (string)$ref['id'];
                if ($ref['role'] !== 'tax_rule' || $ref['resource'] !== 'tax_rules' || $ref['type'] !== 'reference') {
                    $ok = false;
                    $d('unresolved_reference', 'tax_rule', 'reference_invalid');
                } elseif (isset($ref['workspaceId']) && $workspaceId !== '' && (string)$ref['workspaceId'] !== $workspaceId) {
                    $ok = false;
                    $d('unresolved_reference', 'tax_rule', 'cross_workspace_reference');
                } elseif (!isset($taxRules[$target])) {
                    $ok = false;
                    $d('unresolved_reference', 'tax_rule', 'target_unavailable_or_withheld');
                } elseif (in_array($target, $ruleIds, true)) {
                    $ok = false;
                    $d('ambiguous_reference', 'tax_rule', 'duplicate_tax_rule_reference');
                } else {
                    $ruleIds[] = $target;
                }
            } elseif (!($ref['type'] === 'parent' && $ref['role'] === $parentRole)) {
                $d('reference_not_carried', (string)$ref['role'], null);
            }
        }
        sort($ruleIds, SORT_STRING);
        if ($evidence === 'rules') {
            if ($ruleIds === [] && $ok) {
                // Rules evidence without any resolvable rule is never an inferred zero tax.
                $ok = false;
                $d('unqualified_field', 'tax_evidence', 'tax_rule_reference_required');
            } elseif (count($ruleIds) > self::MAX_TAX_RULES_PER_LINE) {
                $ok = false;
                $d('incompatible_bill_layout', 'tax_rule', 'too_many_tax_rules');
            }
        } elseif ($evidence !== 'none' && $evidence !== 'recorded_withholding') {
            // Absent or unrecognized tax evidence is never an inferred zero tax.
            $ok = false;
            $d('unqualified_field', 'tax_evidence', 'explicit_tax_evidence_required');
        }
        $recorded = $o['recorded_withholdings'] ?? null;
        if ($evidence === 'recorded_withholding') {
            try {
                if (!is_array($recorded) || $ruleIds !== [] || !is_int($quantity)
                    || $unit === null || !isset($money['discount'])) {
                    throw new DomainException('invalid_historical_withholding');
                }
                \OCA\LibreFinance\Domain\Invoicing\TaxCalculator::calculateRecordedWithholding(
                    $quantity, $unit, $money['discount'], $recorded);
            } catch (DomainException) {
                $ok = false;
                $d('incompatible_bill_layout', 'recorded_withholdings', 'invalid_historical_withholding');
            }
        } elseif ($recorded !== null) {
            $ok = false;
            $d('incompatible_bill_layout', 'recorded_withholdings', 'tax_evidence_conflict');
        }
        if (is_int($quantity) && $quantity < 0
            && ($unit === null || $unit <= 0 || ($money['discount'] ?? null) !== 0
                || $evidence !== 'none' || $ruleIds !== [])) {
            $ok = false;
            $d('incompatible_bill_layout', 'quantity', 'historical_adjustment_requires_zero_tax_and_discount');
        }
        self::leftovers($line, $lineRes, $d);
        if (!$ok || $money === null || $description === null || $unit === null) {
            return null;
        }
        return ['sourceId' => (string)$line['id'], 'description' => $description,
            'quantity' => $quantity, 'unitPriceMinor' => $unit,
            'discountMinor' => $money['discount'], 'taxRuleSourceIds' => $ruleIds]
            + ($recorded !== null ? ['recordedWithholdings' => $recorded] : []);
    }

    /**
     * Neutral tax rule to the normalized taxRules row. Every value must be explicit:
     * rate, kind, inclusion, validity start and source reference are never inferred,
     * defaulted or rounded; a withholding rule can never be inclusive.
     *
     * @param array<string,mixed> $r
     * @return array<string,mixed>|null
     */
    private static function taxRule(array $r, callable $d): ?array {
        $o = self::observed($r);
        $ok = true;
        $bad = static function (string $field, ?string $detail = null) use (&$ok, $d): void {
            $ok = false;
            $d('unqualified_field', $field, $detail);
        };
        $code = self::text($o['code'] ?? null, 40);
        $code = $code === null ? null : strtoupper($code);
        if ($code === null || preg_match('/^[A-Z0-9_.-]{2,40}$/D', $code) !== 1) {
            $bad('code');
        }
        $label = self::text($o['label'] ?? null, 150);
        if ($label === null) {
            $bad('label');
        }
        $country = self::text($o['country'] ?? null, 2);
        $country = $country === null ? null : strtoupper($country);
        if ($country === null || preg_match('/^[A-Z]{2}$/D', $country) !== 1) {
            $bad('country');
        }
        $region = null;
        if (array_key_exists('region', $o) && $o['region'] !== null) {
            $region = self::text($o['region'], 32);
            $region = $region === null ? null : strtoupper($region);
            if ($region === null || preg_match('/^[A-Z0-9-]{1,32}$/D', $region) !== 1) {
                $bad('region');
                $region = null;
            }
        }
        $kind = $o['kind'] ?? $o['tax_kind'] ?? null;
        if (!is_string($kind) || !in_array($kind, self::TAX_KINDS, true)) {
            $bad('kind');
        }
        $rate = $o['rate_bps'] ?? null;
        if (!is_int($rate) || $rate < 0 || $rate > 100000) {
            $bad('rate_bps', 'explicit_rate_required');
        }
        if (!is_bool($o['inclusive'] ?? null)) {
            $bad('inclusive', 'explicit_status_required');
        } elseif ($kind === 'withholding' && $o['inclusive'] === true) {
            $bad('inclusive', 'withholding_cannot_be_inclusive');
        }
        $from = self::day($o['valid_from'] ?? null);
        if ($from === null) {
            $bad('valid_from');
        }
        $through = null;
        if (array_key_exists('valid_through', $o) && $o['valid_through'] !== null) {
            $through = self::day($o['valid_through']);
            if ($through === null || ($from !== null && $through < $from)) {
                $bad('valid_through');
                $through = null;
            }
        }
        $sourceRef = self::text($o['source_ref'] ?? null, 255);
        if ($sourceRef === null) {
            $bad('source_ref');
        }
        if (!$ok || $code === null || $label === null || $country === null || $from === null
            || $sourceRef === null || !is_int($rate) || !is_string($kind)) {
            return null;
        }
        return ['sourceId' => (string)$r['id'], 'code' => $code, 'label' => $label,
            'country' => $country, 'region' => $region, 'kind' => $kind, 'rateBps' => $rate,
            'inclusive' => $o['inclusive'], 'validFrom' => $from, 'validThrough' => $through,
            'sourceRef' => $sourceRef];
    }

    /**
     * @param array<string,mixed> $r
     * @return array<string,mixed>|null
     */
    private static function account(array $r, callable $d): ?array {
        $o = self::observed($r);
        $ok = true;
        $bad = static function (string $field, ?string $detail = null) use (&$ok, $d): void {
            $ok = false;
            $d('unqualified_field', $field, $detail);
        };
        $code = self::text($o['code'] ?? null, 32);
        $code = $code === null ? null : strtoupper($code);
        if ($code === null || preg_match('/^[A-Z0-9_-]{1,32}$/D', $code) !== 1) {
            $bad('code');
        }
        $name = self::text($o['name'] ?? null, 150);
        if ($name === null) {
            $bad('name');
        }
        $kind = $o['kind'] ?? null;
        if (!in_array($kind, ['bank', 'cash'], true)) {
            $bad('kind');
        }
        if (!is_bool($o['enabled'] ?? null)) {
            $bad('enabled', 'explicit_status_required');
        }
        $asOf = self::day($o['balance_as_of'] ?? null);
        if ($asOf === null) {
            $bad('balance_as_of');
        }
        $bankName = null;
        if (array_key_exists('bank_name', $o) && $o['bank_name'] !== null) {
            $bankName = self::text($o['bank_name'], 150);
            if ($bankName === null) {
                $bad('bank_name');
            }
        }
        $number = null;
        if (array_key_exists('number', $o) && $o['number'] !== null) {
            $number = self::text($o['number'], 80);
            if ($number === null || preg_match('/^[A-Za-z0-9 ._\/-]{1,80}$/D', $number) !== 1) {
                $bad('number');
            }
        }
        $money = self::money($r, 'accounts', $d, false);
        if ($money === null) {
            $ok = false;
        } else {
            foreach (['opening_balance', 'current_balance'] as $role) {
                if (($money[$role] ?? null) === null) {
                    $bad($role, 'amount_required');
                }
            }
            if (isset($money['_currency'])
                && CurrencyMetadata::readMetadata($money['_currency'])['currencyPrecision'] !== $money['_scale']) {
                $ok = false;
                $d('currency_scale_mismatch', 'currency', null);
            }
        }
        if (!$ok || $money === null || !isset($money['_currency'])) {
            return null;
        }
        return ['sourceId' => (string)$r['id'], 'code' => $code, 'name' => $name, 'kind' => $kind,
            'currency' => $money['_currency'],
            'openingBalanceMinor' => $money['opening_balance'],
            'currentBalanceMinor' => $money['current_balance'],
            'balanceAsOf' => $asOf, 'bankName' => $bankName, 'number' => $number,
            'enabled' => $o['enabled']];
    }

    /**
     * @param array<string,mixed> $r
     * @return array<string,mixed>|null
     */
    private static function contact(array $r, callable $d): ?array {
        $o = self::observed($r);
        $ok = true;
        $bad = static function (string $field, ?string $detail = null) use (&$ok, $d): void {
            $ok = false;
            $d('unqualified_field', $field, $detail);
        };
        $name = self::text($o['name'] ?? null, 150);
        if ($name === null) {
            $bad('name');
        }
        $kind = $o['kind'] ?? null;
        if (!in_array($kind, ['customer', 'vendor', 'both', 'payee'], true)) {
            $bad('kind');
        }
        // The true inactive state comes only from the sealed record state
        // ('archived'); 'deleted' never reaches here (withheld by eligible()).
        $enabled = ($r['state'] ?? 'active') !== 'archived';
        $email = null;
        if (array_key_exists('email', $o) && $o['email'] !== null) {
            $email = self::text($o['email'], 190);
            if ($email === null || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $bad('email');
            }
        }
        $taxId = null;
        if (array_key_exists('tax_id', $o) && $o['tax_id'] !== null) {
            $taxId = self::text($o['tax_id'], 40);
            if ($taxId === null || preg_match('~^[A-Za-z0-9./-]+$~', $taxId) !== 1) {
                $bad('tax_id');
            }
        }
        // Optional profile: only present fields, through the one ContactProfile validator.
        $profileInput = [];
        foreach (['contact_person' => 'contactPerson', 'phone' => 'phone', 'website' => 'website'] as $field => $key) {
            if (array_key_exists($field, $o) && $o[$field] !== null) {
                $profileInput[$key] = $o[$field];
            }
        }
        foreach (['billing' => 'billingAddress', 'shipping' => 'shippingAddress'] as $prefix => $key) {
            foreach (['line1' => 'line1', 'line2' => 'line2', 'city' => 'city', 'region' => 'region',
                'postal_code' => 'postalCode', 'country' => 'country'] as $field => $part) {
                if (array_key_exists($prefix . '_' . $field, $o) && $o[$prefix . '_' . $field] !== null) {
                    $profileInput[$key][$part] = $o[$prefix . '_' . $field];
                }
            }
        }
        $profile = [];
        try {
            $profile = ContactProfile::normalize($profileInput);
        } catch (\DomainException) {
            foreach (array_keys($o) as $field) {
                if (preg_match('/^(contact_person|phone|website|billing_.+|shipping_.+)$/D', (string)$field) === 1) {
                    $bad((string)$field);
                }
            }
            $ok = false;
        }
        if (!$ok) {
            return null;
        }
        return ['sourceId' => (string)$r['id'], 'name' => $name, 'kind' => $kind,
            'email' => $email, 'taxId' => $taxId,
            ...($enabled ? [] : ['active' => false]),
            ...($profile === [] ? [] : [
                'contactPerson' => $profile['contactPerson'] ?? null,
                'phone' => $profile['phone'] ?? null,
                'website' => $profile['website'] ?? null,
                'billingAddress' => $profile['billingAddress'] ?? null,
                'shippingAddress' => $profile['shippingAddress'] ?? null,
            ])];
    }

    /**
     * @param array<string,mixed> $r
     * @return array<string,mixed>|null
     */
    private static function category(array $r, callable $d): ?array {
        $o = self::observed($r);
        $ok = true;
        $bad = static function (string $field, ?string $detail = null) use (&$ok, $d): void {
            $ok = false;
            $d('unqualified_field', $field, $detail);
        };
        $code = self::text($o['code'] ?? null, 40);
        $code = $code === null ? null : strtoupper($code);
        if ($code === null || preg_match('/^[A-Z0-9_-]{2,40}$/D', $code) !== 1) {
            // The source code stays in the sealed record; it is never rewritten into a native key.
            $bad('code', 'source_code_not_native_key');
        }
        $name = self::text($o['name'] ?? null, 150);
        if ($name === null) {
            $bad('name');
        }
        $kind = $o['kind'] ?? null;
        if (!in_array($kind, ['income', 'expense'], true)) {
            // Other/unknown kinds are never classified as income or expense implicitly.
            $bad('kind', 'category_kind_requires_nonfinancial_contract');
        }
        $accountCode = null;
        if (array_key_exists('account_code', $o) && $o['account_code'] !== null) {
            $accountCode = self::text($o['account_code'], 32);
            $accountCode = $accountCode === null ? null : strtoupper($accountCode);
            if ($accountCode === null || preg_match('/^[A-Z0-9._-]{1,32}$/D', $accountCode) !== 1) {
                $bad('account_code');
            }
        }
        $parent = null;
        $parents = [];
        foreach ($r['references'] as $ref) {
            if (in_array($ref['type'], ['reference', 'parent'], true) && $ref['role'] === 'parent_category'
                && $ref['resource'] === 'categories') {
                $parents[] = (string)$ref['id'];
            } else {
                $d('reference_not_carried', (string)$ref['role'], null);
            }
        }
        if (count($parents) > 1) {
            // Never pick one of several parents.
            $ok = false;
            $d('ambiguous_reference', 'parent_category', 'several_parent_references');
        } elseif ($parents !== []) {
            $parent = $parents[0];
        }
        if ($parent !== null && (strlen($parent) > 80 || $parent === (string)$r['id'])) {
            $ok = false;
            $d('unresolved_reference', 'parent_category', 'invalid_parent');
        }
        // Optional #RRGGBB color; cosmetic, so another shape (possible only without a layout) is reported and
        // left out (default color) instead of withholding the category.
        $color = null;
        if (array_key_exists('color', $o) && $o['color'] !== null) {
            if (is_string($o['color']) && preg_match('/^#[0-9A-Fa-f]{6}$/D', $o['color']) === 1) {
                $color = strtoupper($o['color']);
            } else {
                $d('unmapped_field', 'color', 'invalid_color');
            }
        }
        if (!$ok) {
            return null;
        }
        return ['sourceId' => (string)$r['id'], 'code' => $code, 'name' => $name, 'kind' => $kind,
            'parentSourceId' => $parent, 'accountCode' => $accountCode,
            // Present only when carried, so batches without colors keep their replay hash.
            ...($color !== null ? ['color' => $color] : []),
            // Archived at the source: imported inactive (history only), never reactivated.
            ...(($r['state'] ?? 'active') === 'archived' ? ['active' => false] : [])];
    }

    /**
     * @param array<string,mixed> $r
     * @return array<string,mixed>|null
     */
    private static function item(array $r, callable $d): ?array {
        $o = self::observed($r);
        $ok = true;
        $bad = static function (string $field, ?string $detail = null) use (&$ok, $d): void {
            $ok = false;
            $d('unqualified_field', $field, $detail);
        };
        $sku = self::text($o['sku'] ?? null, 48);
        $sku = $sku === null ? null : strtoupper($sku);
        if ($sku === null || preg_match('/^[A-Z0-9._-]{1,48}$/D', $sku) !== 1) {
            $bad('sku');
        }
        $name = self::text($o['name'] ?? null, 160);
        if ($name === null) {
            $bad('name');
        }
        $kind = $o['kind'] ?? null;
        if (!in_array($kind, ['product', 'service'], true)) {
            $bad('kind');
        }
        if (!is_bool($o['enabled'] ?? null)) {
            $bad('enabled', 'explicit_status_required');
        }
        $description = null;
        if (array_key_exists('description', $o) && $o['description'] !== null) {
            $description = self::text($o['description'], 4000, true);
            if ($description === null) {
                $bad('description');
            }
        }
        $unitCode = null;
        if (array_key_exists('unit_code', $o) && $o['unit_code'] !== null) {
            $unitCode = self::text($o['unit_code'], 16);
            $unitCode = $unitCode === null ? null : strtoupper($unitCode);
            if ($unitCode === null || preg_match('/^[A-Z0-9._-]{1,16}$/D', $unitCode) !== 1) {
                $bad('unit_code');
            }
        }
        $unitLabel = null;
        if (array_key_exists('unit_label', $o) && $o['unit_label'] !== null) {
            $unitLabel = self::text($o['unit_label'], 40);
            if ($unitLabel === null) {
                $bad('unit_label');
            }
        }
        $money = self::money($r, 'items', $d, true);
        if ($money === null) {
            $ok = false;
        } elseif (($money['unit_price'] ?? null) === null) {
            $bad('unit_price', 'amount_required');
        }
        if ($money !== null && isset($money['_currency'])
            && CurrencyMetadata::readMetadata($money['_currency'])['currencyPrecision'] !== $money['_scale']) {
            $ok = false;
            $d('currency_scale_mismatch', 'currency', null);
        }
        if (!$ok || $money === null || !isset($money['_currency'])) {
            return null;
        }
        return ['sourceId' => (string)$r['id'], 'sku' => $sku, 'name' => $name, 'kind' => $kind,
            'description' => $description, 'currency' => $money['_currency'],
            'currencyScale' => $money['_scale'], 'unitPriceMinor' => $money['unit_price'],
            'unitCode' => $unitCode, 'unitLabel' => $unitLabel,
            'salePriceMinor' => $money['sale_price'] ?? null,
            'purchasePriceMinor' => $money['purchase_price'] ?? null,
            'enabled' => $o['enabled']];
    }

    /**
     * Money rows by role as exact integers, with the single currency and scale of
     * the record. Absent roles are absent keys, never zero. null means rejected.
     *
     * @param array<string,mixed> $record
     * @return array<string,mixed>|null
     */
    private static function money(array $record, string $resource, callable $d, bool $unsigned): ?array {
        $out = [];
        $currency = null;
        $scale = null;
        $ok = true;
        foreach ($record['money'] as $m) {
            $role = (string)$m['role'];
            if (!in_array($role, self::ROLES[$resource], true)) {
                $d('unmapped_money', $role, null);
                continue;
            }
            $amount = self::amount((string)$m['minor'], !$unsigned);
            if ($amount === null) {
                $ok = false;
                $d('amount_out_of_range', $role, null);
                continue;
            }
            if (!is_int($m['scale']) || $m['scale'] < 0 || $m['scale'] > self::MAX_SCALE) {
                // The normalized parsers reject larger scales for the whole batch.
                $ok = false;
                $d('currency_scale_unsupported', $role, null);
                continue;
            }
            if (($currency !== null && $currency !== $m['currency']) || ($scale !== null && $scale !== $m['scale'])) {
                $ok = false;
                $d('currency_mismatch', $role, null);
                continue;
            }
            $currency = (string)$m['currency'];
            $scale = (int)$m['scale'];
            $out[$role] = $amount;
        }
        if (!$ok) {
            return null;
        }
        $out['_currency'] = $currency;
        $out['_scale'] = $scale;
        return $out;
    }

    private static function amount(string $minor, bool $signed): ?int {
        $pattern = $signed ? '/^-?(?:0|[1-9][0-9]{0,12})$/D' : '/^(?:0|[1-9][0-9]{0,12})$/D';
        if (preg_match($pattern, $minor) !== 1) {
            return null;
        }
        $value = (int)$minor;
        return abs($value) <= 9000000000000 ? $value : null;
    }

    /**
     * A record is mapped only when it is active and its origin ID fits the
     * destination identity limit. Deleted or archived state is never inferred.
     *
     * @param array<string,mixed> $record
     */
    private static function eligible(array $record, callable $d, bool $archivedAllowed = false): bool {
        if (isset($record['layoutRejected'])) {
            // Already reported once per reason by the layout qualification.
            return false;
        }
        if (($record['kind'] ?? null) === 'source_only') {
            $d('record_kind_unsupported', 'kind', 'source_only');
            return false;
        }
        if ($record['state'] !== 'active' && !($archivedAllowed && $record['state'] === 'archived')) {
            $d('record_state_unsupported', 'state', (string)$record['state']);
            return false;
        }
        $id = (string)$record['id'];
        if (strlen($id) > 80 || preg_match('/^[A-Za-z0-9_.:-]+$/D', $id) !== 1) {
            $d('origin_id_unsupported', 'id', null);
            return false;
        }
        return true;
    }

    /** @param array<string,mixed> $record */
    private static function leftovers(array $record, string $resource, callable $d): void {
        // Attachments are verified by the bundle but never migrated: one diagnostic each, ID only.
        foreach ($record['artifactIds'] ?? [] as $artifactId) {
            $d('artifact_not_carried', 'artifacts', (string)$artifactId);
        }
        foreach (array_keys(self::observed($record)) as $name) {
            if (!in_array((string)$name, self::KNOWN[$resource], true)) {
                $d('unmapped_field', (string)$name, 'observed');
            }
        }
        $unmapped = $record['fields']['unmapped'] ?? null;
        if (is_array($unmapped)) {
            foreach (array_keys($unmapped) as $name) {
                $d('unmapped_field', (string)$name, 'unmapped');
            }
        }
        if (in_array($resource, ['contacts', 'categories', 'tax_rules'], true)) {
            // No money role is mapped for these resources; money() is not called.
            foreach ($record['money'] ?? [] as $m) {
                $d('unmapped_money', (string)($m['role'] ?? ''), null);
            }
        }
        if (in_array($resource, ['accounts', 'contacts', 'items', 'tax_rules'], true)) {
            foreach ($record['references'] as $ref) {
                $d('reference_not_carried', (string)$ref['role'], null);
            }
        }
    }

    /**
     * @param array<string,mixed> $record
     * @return array<string,mixed>
     */
    private static function observed(array $record): array {
        $observed = $record['fields']['observed'] ?? [];
        return is_array($observed) ? $observed : [];
    }

    private static function text(mixed $value, int $max, bool $multiline = false): ?string {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        if ($value === '' || mb_strlen($value) > $max) {
            return null;
        }
        $pattern = $multiline ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/' : '/[\x00-\x1F\x7F]/';
        return preg_match($pattern, $value) === 1 ? null : $value;
    }

    /** Exact canonical text: no trimming or case-folding; empty, oversized or control text is rejected. */
    private static function exactText(mixed $value, int $max, bool $multiline = false): ?string {
        // Multiline text (document notes) keeps tab and line feed; no other control character anywhere.
        if (!is_string($value) || $value === '' || mb_strlen($value) > $max
            || preg_match($multiline ? '/[\x00-\x08\x0B-\x1F\x7F]/' : '/[\x00-\x1F\x7F]/', $value) === 1
            || preg_match('//u', $value) !== 1) {
            return null;
        }
        return $value;
    }

    private static function day(mixed $value): ?string {
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date !== false && $date->format('Y-m-d') === $value ? $value : null;
    }

    /** @param list<array<string,mixed>> $diag */
    private static function reporter(array &$diag, string $resource, string $id, bool $sales = false): callable {
        return static function (string $code, ?string $field = null, ?string $detail = null) use (&$diag, $resource, $id, $sales): void {
            if ($sales && $code === 'incompatible_bill_layout') {
                // One shared document contract; the sales side reports under its own code.
                $code = 'incompatible_invoice_layout';
            }
            $diag[] = self::diagnostic($code, $resource, $id, $field, $detail);
        };
    }

    /** @return array<string,mixed> */
    private static function diagnostic(string $code, string $resource, ?string $id,
        ?string $field, ?string $detail): array {
        return ['code' => $code, 'resource' => $resource, 'recordId' => $id,
            'field' => $field, 'detail' => $detail];
    }

    /**
     * Deterministic dependency-ordered batches: records ordered by section and
     * origin ID (categories parents first), independent of the chunk layout.
     *
     * @param array<string,list<array<string,mixed>>> $rows
     * @param list<array<string,mixed>> $diag
     * @return list<array<string,mixed>>
     */
    private function batches(array $rows, string $system, string $workspaceId, array &$diag): array {
        $skeleton = ['format' => self::NORMALIZED,
            'source' => ['system' => $system, 'companyId' => $workspaceId]];
        foreach (array_keys(self::SECTIONS) as $section) {
            // An untaxed bundle never emits taxRules: keep the legacy byte budget.
            if (in_array($section, ['taxRules', 'salesInvoices', 'customFieldDefinitions', 'customFieldValues'], true)
                && $rows[$section] === []) {
                continue;
            }
            $skeleton[$section] = [];
        }
        $base = strlen(self::encode($skeleton));
        foreach (['accounts', 'contacts', 'items', 'taxRules', 'bills', 'salesInvoices',
            'customFieldDefinitions', 'customFieldValues'] as $section) {
            usort($rows[$section], static fn(array $a, array $b): int => strcmp($a['sourceId'], $b['sourceId']));
        }
        $batches = [];
        $current = [];
        $count = 0;
        $size = $base;
        $flush = function () use (&$batches, &$current, &$count, &$size, $base, $system, $workspaceId): void {
            if ($count === 0) {
                return;
            }
            $document = ['format' => self::NORMALIZED,
                'source' => ['system' => $system, 'companyId' => $workspaceId]];
            $counts = [];
            foreach (array_keys(self::SECTIONS) as $section) {
                if (isset($current[$section])) {
                    $document[$section] = $current[$section];
                    $counts[$section] = count($current[$section]);
                }
            }
            $json = self::encode($document);
            if (strlen($json) > self::MAX_BYTES) {
                throw new DomainException('invalid_import_size');
            }
            $batches[] = ['json' => $json, 'sha256' => hash('sha256', $json),
                'records' => $count, 'bytes' => strlen($json), 'counts' => $counts];
            $current = [];
            $count = 0;
            $size = $base;
        };
        foreach (array_keys(self::SECTIONS) as $section) {
            if (in_array($section, ['bills', 'salesInvoices', 'customFieldDefinitions', 'customFieldValues'], true)) {
                // The destination plan resolves a bill's supplier (or an invoice's customer) only through
                // an already applied mapping: they always start a batch after their contacts and tax rules.
                // A custom value likewise resolves its entity and definition only through applied mappings.
                $flush();
            }
            foreach ($rows[$section] as $row) {
                $length = strlen(self::encode($row)) + 1;
                if ($base + $length > self::MAX_BYTES) {
                    $diag[] = self::diagnostic('record_too_large', $section, (string)$row['sourceId'], null, null);
                    continue;
                }
                if ($count >= self::MAX_RECORDS || $size + $length > self::MAX_BYTES) {
                    $flush();
                }
                $current[$section][] = $row;
                ++$count;
                $size += $length;
            }
        }
        $flush();
        return $batches;
    }

    private static function encode(mixed $value): string {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
