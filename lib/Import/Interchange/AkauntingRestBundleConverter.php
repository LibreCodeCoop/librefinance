<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Import\Interchange;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use JsonException;
use OCA\LibreFinance\Import\Source\AkauntingRestExportSource;
use OCA\LibreFinance\Import\Source\SourceSystem;
use stdClass;

/**
 * Pure, offline, in-memory conversion of the decoded
 * `akaunting-3.3.2-public-rest-json` bundle into the existing
 * `librefinance.interchange.v1` transport. No network, DB, ledger or
 * filesystem access. It grants no source authorization and no apply
 * authority, and it makes no completeness or financial-equivalence claim.
 *
 * Structural checks (profile, version, namespaced instance labels, page
 * chains, totals, duplicate IDs, empty-only resources) are delegated to
 * AkauntingRestExportSource and are neither re-implemented nor loosened.
 * Everything else the export cannot prove (currency, scale, attachment bytes,
 * explicit record versions) is caller-supplied evidence that is only checked,
 * never invented. Error codes never contain source values.
 *
 * Evidence: [
 *   'instanceId' => string,   // stable source identity chosen by the caller, never derived from the roster
 *   'snapshotId' => string, 'cutoff' => string,    // must equal the bundle's (snapshotId: interchange-safe ID)
 *   'money' => [<instance>:<company> => [<source resource> => ['currency' => 'USD', 'scale' => 2]]],
 *   'versions' => [<instance>:<company> => [<source resource> => [<native id> => <version>]]],  // optional
 *   'artifacts' => [<artifact id> => ['workspaceId' => <instance>:<company>,
 *       'record' => '<instance>:<company>:<resource>:<native id>', 'role' => string,
 *       'mediaType' => string, 'bytes' => string, 'sha256' => ?string]],               // optional
 * ]
 * Money values must be exact decimal strings or integers; JSON floats are rejected.
 *
 * The manifest declares only complete/empty resources so the validator can
 * report `complete`. Resources the export cannot supply (reports, attachments,
 * fiscal_artifacts, companies, currencies, declared-unavailable names and
 * never-supplied empty-only collections) are returned in `unavailable`, never
 * as empty. A never-supplied data collection fails closed.
 */
final class AkauntingRestBundleConverter {
    private const MAX_CHUNK_RECORDS = 250;
    private const MAX_CHUNK_BYTES = 1048576;
    private const MAX_ARTIFACT_BYTES = 4194304;
    private const DATA = ['accounts', 'categories', 'items', 'contacts', 'transactions', 'bills'];
    private const EMPTY_ONLY = ['invoices', 'taxes', 'transfers', 'reconciliations'];
    private const ALWAYS_UNAVAILABLE = ['reports', 'attachments', 'fiscal_artifacts', 'companies', 'currencies'];
    /** Neutral resources in dependency order: parents precede children. */
    private const ORDER = ['accounts', 'categories', 'items', 'contacts', 'bills', 'bill_lines', 'settlements'];
    private const COMMON = ['company_id', 'created_at', 'updated_at', 'deleted_at', 'enabled'];
    private const SECRET_KEY = '/password|passphrase|secret|credential|token|private[._-]?key|api[._-]?key|authorization[._-]?header/';
    /** field => [target resource, role, type] */
    private const CONFIG = [
        'accounts' => ['kind' => 'master_data', 'money' => ['opening_balance', 'current_balance'],
            'known' => ['name', 'type', 'currency_code'], 'refs' => [], 'currencyRequired' => false],
        'categories' => ['kind' => 'master_data', 'money' => [], 'known' => ['name', 'type'],
            'refs' => ['parent_id' => ['categories', 'parent_category', 'reference']], 'currencyRequired' => false],
        'items' => ['kind' => 'master_data', 'money' => ['sale_price', 'purchase_price'], 'known' => ['name', 'type'],
            'refs' => ['category_id' => ['categories', 'category', 'reference']], 'currencyRequired' => false],
        'contacts' => ['kind' => 'master_data', 'money' => [],
            'known' => ['name', 'type', 'currency_code', 'reference', 'user_id'], 'refs' => [], 'currencyRequired' => false],
        'transactions' => ['kind' => 'settlement', 'money' => ['amount'],
            'known' => ['type', 'number', 'paid_at', 'currency_code', 'currency_rate', 'payment_method', 'reference',
                'parent_id', 'split_id'],
            'refs' => ['account_id' => ['accounts', 'account', 'reference'],
                'category_id' => ['categories', 'category', 'reference'],
                'contact_id' => ['contacts', 'contact', 'reference'],
                'document_id' => ['bills', 'bill', 'parent']], 'currencyRequired' => true],
        'bills' => ['kind' => 'commercial_document', 'money' => ['amount'],
            'known' => ['type', 'document_number', 'status', 'issued_at', 'due_at', 'currency_code', 'currency_rate'],
            'refs' => ['category_id' => ['categories', 'category', 'reference'],
                'contact_id' => ['contacts', 'contact', 'reference']], 'currencyRequired' => true],
        'bill_lines' => ['kind' => 'commercial_document', 'money' => ['price', 'total'], 'known' => ['name'],
            'refs' => ['document_id' => ['bills', 'bill', 'parent'], 'item_id' => ['items', 'item', 'reference']],
            // Line money has no currency of its own: it must agree with the parent bill's currency_code.
            'currencyRequired' => true],
    ];

    private int $versionsSeen = 0;

    public function __construct(
        private readonly BundleValidator $validator = new BundleValidator(),
        private readonly BundleRepacker $repacker = new BundleRepacker(new BundleValidator()),
    ) {
    }

    /**
     * @param array<string,mixed> $bundle Decoded akaunting-3.3.2-public-rest-json bundle.
     * @param array<string,mixed> $evidence Caller-verified evidence (see class comment).
     * @return array{manifest:string,chunks:array<string,string>,artifacts:array<string,string>,
     *     inspection:array<string,mixed>,unavailable:array<string,array<string,string>>}
     * @throws DomainException With a stable code and never a source value.
     */
    public function convert(array $bundle, array $evidence): array {
        try {
            $source = new AkauntingRestExportSource($bundle);
        } catch (InvalidArgumentException) {
            $this->fail('akaunting_export_rejected');
        }
        $this->versionsSeen = 0;
        $meta = $source->describe();
        if (!SourceSystem::valid($meta['sourceSystem'])) {
            $this->fail('akaunting_export_rejected');
        }
        // The wire format is narrower than the adapter's snapshot ID; never rewrite it silently.
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}$/D', $bundle['snapshotId']) !== 1) {
            $this->fail('akaunting_snapshot_id_unsupported');
        }
        $labels = array_map('strval', array_keys($bundle['instances']));
        sort($labels, SORT_STRING);
        $ev = $this->checkEvidence($bundle, $labels, $evidence);
        $diagnostics = $source->diagnostics();

        $rows = [];
        $ids = [];
        $unavailable = [];
        $emptyOnly = [];
        foreach ($labels as $label) {
            $status = $diagnostics[$label] ?? [];
            foreach (array_merge(self::DATA, ['bill_lines']) as $resource) {
                $state = $status[$resource] ?? 'unavailable';
                if ($state !== 'ok') {
                    $this->fail('akaunting_collection_' . $state);
                }
                $rows[$label][$resource] = $resource === 'bill_lines'
                    ? $this->lines($rows[$label]['bills'])
                    : $this->flatten($bundle, $label, $resource);
                foreach ($rows[$label][$resource] as $raw) {
                    $ids[$label][$resource][$this->native($raw['id'] ?? null)] = true;
                }
                if (count($ids[$label][$resource] ?? []) !== count($rows[$label][$resource])) {
                    $this->fail('akaunting_source_disagreement');
                }
            }
            foreach (self::EMPTY_ONLY as $resource) {
                $state = $status[$resource] ?? 'unavailable';
                if ($state === 'unavailable') {
                    $unavailable[$label][$resource] = 'unavailable';
                } elseif ($state === 'ok') {
                    $emptyOnly[$label][] = $resource;
                } else {
                    $this->fail('akaunting_collection_' . $state);
                }
            }
            foreach (array_merge(self::ALWAYS_UNAVAILABLE, array_diff(array_keys($meta['resources']),
                array_keys($meta['resources'], 'supported', true))) as $resource) {
                // A declared name must not collide with a resource this bundle emits (e.g. settlements).
                // The adapter already rejects source-resource names; `settlements` is the remaining neutral name.
                if (in_array($resource, self::ORDER, true)) {
                    $this->fail('akaunting_unavailable_name_ambiguous');
                }
                if ($resource !== 'payments' && !isset($unavailable[$label][$resource])) {
                    $unavailable[$label][$resource] = 'missing_capability';
                }
            }
            ksort($unavailable[$label], SORT_STRING);
        }
        $artifactPlan = $this->artifactPlan($ev['artifacts'], $labels, $ids);

        $built = [];
        foreach ($labels as $label) {
            $billCurrency = [];
            foreach ($rows[$label]['bills'] as $bill) {
                $billCurrency[$this->native($bill['id'])] = $bill['currency_code'] ?? null;
            }
            foreach ($rows[$label] as $resource => $list) {
                foreach ($list as $raw) {
                    [$neutral, $record] = $this->record($label, $resource, $raw, $ids[$label], $ev, $artifactPlan,
                        $billCurrency);
                    $built[$label][$neutral][] = $record;
                }
            }
        }
        if ($this->versionsSeen !== $ev['versionCount']) {
            $this->fail('akaunting_invalid_evidence');
        }
        $this->verifySourceIdentities($source, $bundle['snapshotId'], $labels, $built);

        $workspaces = [];
        $descriptors = [];
        $chunks = [];
        foreach ($labels as $label) {
            $resources = [];
            foreach (self::ORDER as $neutral) {
                $records = $built[$label][$neutral] ?? [];
                $resources[] = ['resource' => $neutral, 'status' => $records === [] ? 'empty' : 'complete',
                    'count' => count($records)];
                foreach ($this->partition($records, $label, $neutral) as $part) {
                    $id = sprintf('chunk-%03d', count($descriptors) + 1);
                    $bytes = $this->encode(['format' => BundleValidator::CHUNK_FORMAT, 'id' => $id,
                        'workspaceId' => $label, 'resource' => $neutral, 'records' => $part]);
                    $chunks[$id] = $bytes;
                    $descriptors[] = ['id' => $id, 'workspaceId' => $label, 'resource' => $neutral,
                        'count' => count($part), 'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
                }
            }
            foreach ($emptyOnly[$label] ?? [] as $resource) {
                $resources[] = ['resource' => $resource, 'status' => 'empty', 'count' => 0];
            }
            $workspaces[] = ['id' => $label, 'resources' => $resources];
        }
        $artifactDescriptors = [];
        $artifactBytes = [];
        foreach ($artifactPlan['entries'] as $id => $entry) {
            $artifactBytes[$id] = $entry['bytes'];
            // PHP turns a numeric string key into an int; the wire ID is always a string.
            $artifactDescriptors[] = ['id' => (string)$id, 'workspaceId' => $entry['workspaceId'],
                'bytes' => strlen($entry['bytes']), 'sha256' => hash('sha256', $entry['bytes']),
                'mediaType' => $entry['mediaType']];
        }
        // Source identity is established by the caller and never derived from the workspace roster.
        $manifest = $this->encode(['format' => BundleValidator::FORMAT,
            'source' => ['system' => $meta['sourceSystem'], 'instanceId' => $ev['instanceId'],
                'version' => $meta['sourceVersion']],
            'snapshotId' => $bundle['snapshotId'], 'cutoff' => $bundle['cutoff'],
            'workspaces' => $workspaces, 'chunks' => $descriptors, 'artifacts' => $artifactDescriptors]);

        $inspection = $this->validator->inspect($manifest, $chunks, $artifactBytes);
        if ($inspection['status'] !== 'complete' || $inspection['applyAuthorized'] !== false
            || $inspection['sourceAttested'] !== false) {
            $this->fail('akaunting_conversion_not_complete');
        }
        return ['manifest' => $manifest, 'chunks' => $chunks, 'artifacts' => $artifactBytes,
            'inspection' => $inspection, 'unavailable' => $unavailable];
    }

    /**
     * Splits records in order so every encoded chunk stays within both the record
     * and the byte limit of the validator. The compact encoding is additive, so the
     * size is the empty envelope plus each record and the separating commas.
     * @param list<array<string,mixed>> $records
     * @return list<list<array<string,mixed>>>
     */
    private function partition(array $records, string $label, string $neutral): array {
        // Reserve the longest ID BundleRepacker can assign so a later repartition never overflows the limit.
        $envelope = strlen($this->encode(['format' => BundleValidator::CHUNK_FORMAT, 'id' => 'repacked-256',
            'workspaceId' => $label, 'resource' => $neutral, 'records' => []]));
        $parts = [];
        $current = [];
        $size = $envelope;
        foreach ($records as $record) {
            $length = strlen($this->encode($record));
            if ($envelope + $length > self::MAX_CHUNK_BYTES) {
                $this->fail('akaunting_record_too_large');
            }
            $added = $length + ($current === [] ? 0 : 1);
            if ($current !== [] && (count($current) >= self::MAX_CHUNK_RECORDS || $size + $added > self::MAX_CHUNK_BYTES)) {
                $parts[] = $current;
                $current = [];
                $size = $envelope;
                $added = $length;
            }
            $current[] = $record;
            $size += $added;
        }
        if ($current !== []) {
            $parts[] = $current;
        }
        return $parts;
    }

    /**
     * Lossless repartitioning through the existing BundleRepacker.
     * @param array{manifest:string,chunks:array<string,string>,artifacts:array<string,string>} $converted
     * @return array{manifest:string,chunks:array<string,string>,artifacts:array<string,string>}
     */
    public function repartition(array $converted, int $recordsPerChunk): array {
        return $this->repacker->repack($converted['manifest'], $converted['chunks'], $converted['artifacts'],
            $recordsPerChunk);
    }

    /** @return array{money:array<string,array<string,array{currency:string,scale:int}>>,
     *     versions:array<string,array<string,array<string,string>>>,artifacts:array<string,mixed>,versionCount:int} */
    private function checkEvidence(array $bundle, array $labels, array $evidence): array {
        if (array_diff(array_keys($evidence), ['instanceId', 'snapshotId', 'cutoff', 'money', 'versions', 'artifacts']) !== []
            || !is_string($evidence['instanceId'] ?? null)
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}$/D', $evidence['instanceId']) !== 1
            || ($evidence['snapshotId'] ?? null) !== $bundle['snapshotId']
            || ($evidence['cutoff'] ?? null) !== $bundle['cutoff']
            || !is_array($evidence['money'] ?? null)) {
            $this->fail('akaunting_invalid_evidence');
        }
        $money = [];
        foreach ($evidence['money'] as $label => $resources) {
            if (!in_array((string)$label, $labels, true) || !is_array($resources)) {
                $this->fail('akaunting_invalid_evidence');
            }
            foreach ($resources as $resource => $unit) {
                if (!in_array((string)$resource, ['accounts', 'items', 'transactions', 'bills', 'bill_lines'], true)
                    || !is_array($unit) || count($unit) !== 2 || !isset($unit['currency'], $unit['scale'])
                    || !is_string($unit['currency']) || preg_match('/^[A-Z]{3}$/D', $unit['currency']) !== 1
                    || !is_int($unit['scale']) || $unit['scale'] < 0 || $unit['scale'] > 9) {
                    $this->fail('akaunting_invalid_evidence');
                }
                $money[(string)$label][(string)$resource] = $unit;
            }
        }
        $versions = [];
        $count = 0;
        $versionEvidence = $evidence['versions'] ?? [];
        if (!is_array($versionEvidence)) {
            $this->fail('akaunting_invalid_evidence');
        }
        foreach ($versionEvidence as $label => $resources) {
            if (!in_array((string)$label, $labels, true) || !is_array($resources)) {
                $this->fail('akaunting_invalid_evidence');
            }
            foreach ($resources as $resource => $byId) {
                if (!in_array((string)$resource, array_merge(self::DATA, ['bill_lines']), true) || !is_array($byId)) {
                    $this->fail('akaunting_invalid_evidence');
                }
                foreach ($byId as $native => $version) {
                    if (!is_string($version) || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]*$/D', $version) !== 1
                        || strlen($version) > 128) {
                        $this->fail('akaunting_invalid_evidence');
                    }
                    $versions[(string)$label][(string)$resource][(string)$native] = $version;
                    ++$count;
                }
            }
        }
        $artifacts = $evidence['artifacts'] ?? [];
        if (!is_array($artifacts)) {
            $this->fail('akaunting_invalid_evidence');
        }
        return ['instanceId' => $evidence['instanceId'], 'money' => $money, 'versions' => $versions,
            'artifacts' => $artifacts, 'versionCount' => $count];
    }

    /**
     * @param array<string,mixed> $artifacts
     * @param list<string> $labels
     * @param array<string,array<string,array<string,bool>>> $ids
     * @return array{entries:array<string,array<string,string>>,byRecord:array<string,list<array{id:string,role:string}>>}
     */
    private function artifactPlan(array $artifacts, array $labels, array $ids): array {
        $entries = [];
        $byRecord = [];
        ksort($artifacts, SORT_STRING);
        foreach ($artifacts as $artifactId => $entry) {
            $artifactId = (string)$artifactId;
            $keys = is_array($entry) ? array_keys($entry) : [];
            sort($keys, SORT_STRING);
            if (!is_array($entry) || array_diff($keys, ['workspaceId', 'record', 'role', 'mediaType', 'bytes', 'sha256']) !== []
                || array_diff(['workspaceId', 'record', 'role', 'mediaType', 'bytes'], $keys) !== []
                || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}$/D', $artifactId) !== 1
                || !is_string($entry['role']) || preg_match('/^[a-z][a-z0-9_.-]{0,63}$/D', $entry['role']) !== 1
                || !is_string($entry['record']) || !is_string($entry['workspaceId'])
                || preg_match('/^([a-z][a-z0-9-]{0,62}:[1-9][0-9]{0,9}):(accounts|categories|items|contacts|transactions|bills|bill_lines):([1-9][0-9]{0,18})$/D',
                    $entry['record'], $m) !== 1) {
                $this->fail('akaunting_artifact_reference_invalid');
            }
            if (!in_array($m[1], $labels, true) || $entry['workspaceId'] !== $m[1]) {
                $this->fail('akaunting_artifact_scope_mismatch');
            }
            if (!isset($ids[$m[1]][$m[2]][$m[3]])) {
                $this->fail('akaunting_artifact_unreferenced');
            }
            if (!is_string($entry['mediaType'])
                || preg_match('/^[a-z0-9][a-z0-9.+-]{0,63}\/[a-z0-9][a-z0-9.+-]{0,63}$/D', $entry['mediaType']) !== 1) {
                $this->fail('akaunting_artifact_media_type_invalid');
            }
            if (!is_string($entry['bytes']) || $entry['bytes'] === '') {
                $this->fail('akaunting_artifact_missing_content');
            }
            if (strlen($entry['bytes']) > self::MAX_ARTIFACT_BYTES) {
                $this->fail('akaunting_artifact_too_large');
            }
            if (array_key_exists('sha256', $entry) && $entry['sha256'] !== null) {
                if (!is_string($entry['sha256']) || preg_match('/^[a-f0-9]{64}$/D', $entry['sha256']) !== 1) {
                    $this->fail('akaunting_artifact_hash_invalid');
                }
                if (!hash_equals($entry['sha256'], hash('sha256', $entry['bytes']))) {
                    $this->fail('akaunting_artifact_hash_mismatch');
                }
            }
            $entries[$artifactId] = ['workspaceId' => $m[1], 'bytes' => $entry['bytes'], 'mediaType' => $entry['mediaType']];
            $byRecord[$m[1] . '|' . $m[2] . '|' . $m[3]][] = ['id' => $artifactId, 'role' => $entry['role']];
        }
        return ['entries' => $entries, 'byRecord' => $byRecord];
    }

    /** @return list<array<string,mixed>> Rows of an already validated page chain. */
    private function flatten(array $bundle, string $label, string $resource): array {
        $byCursor = [];
        foreach ($bundle['instances'][$label]['collections'][$resource]['pages'] as $page) {
            $byCursor[$page['cursor'] === null ? '' : 'c:' . $page['cursor']] = $page;
        }
        $rows = [];
        $key = '';
        $seen = [];
        while (isset($byCursor[$key]) && !isset($seen[$key])) {
            $seen[$key] = true;
            foreach ($byCursor[$key]['data'] as $row) {
                $rows[] = $row;
            }
            if ($byCursor[$key]['next'] === null) {
                return $rows;
            }
            $key = 'c:' . $byCursor[$key]['next'];
        }
        $this->fail('akaunting_source_disagreement');
    }

    /** @return list<array<string,mixed>> */
    private function lines(array $bills): array {
        $lines = [];
        foreach ($bills as $bill) {
            foreach ($bill['items']['data'] as $line) {
                $lines[] = $line;
            }
        }
        return $lines;
    }

    /**
     * @param array<string,array<string,bool>> $ids
     * @return array{0:string,1:array<string,mixed>}
     */
    private function record(string $label, string $resource, array $raw, array $ids, array $ev, array $plan,
        array $billCurrency): array {
        $config = self::CONFIG[$resource];
        $native = $this->native($raw['id']);
        // One stable neutral identity per transaction; a bill link is only the explicit parent reference.
        $neutral = $resource === 'transactions' ? 'settlements' : $resource;

        $references = [];
        foreach ($config['refs'] as $field => [$target, $role, $type]) {
            if (($raw[$field] ?? null) === null) {
                continue;
            }
            $targetId = $this->native($raw[$field]);
            if (!isset($ids[$target][$targetId])) {
                $this->fail('akaunting_missing_reference');
            }
            $references[] = ['workspaceId' => $label, 'resource' => $target, 'id' => $targetId,
                'role' => $role, 'type' => $type];
        }

        $currencySource = $resource === 'bill_lines'
            ? ['currency_code' => $billCurrency[$this->native($raw['document_id'])] ?? null] : null;
        [$money, $absent] = $this->moneyRows($raw, $config['money'], $ev['money'][$label][$resource] ?? null,
            $config['currencyRequired'], $currencySource);

        $observed = [];
        foreach (array_merge($config['known'], self::COMMON) as $field) {
            if (array_key_exists($field, $raw)) {
                $observed[$field] = $this->plain($raw[$field], 0);
            }
        }
        $handled = array_merge(['id'], $config['known'], self::COMMON, $config['money'],
            array_keys($config['refs']), $resource === 'bills' ? ['items'] : []);
        $unmapped = [];
        foreach ($raw as $key => $value) {
            // An unsupported money value is never emitted as money, but stays verbatim as evidence.
            if (!in_array((string)$key, $handled, true) || ($absent[(string)$key] ?? null) === 'unsupported') {
                $this->fieldKey((string)$key);
                $unmapped[(string)$key] = $this->plain($value, 0);
            }
        }

        $hashed = $raw;
        if ($resource === 'bills') {
            unset($hashed['items']);
        }
        $version = $ev['versions'][$label][$resource][$native] ?? null;
        if ($version !== null) {
            ++$this->versionsSeen;
        }
        $version ??= 'row-' . substr(hash('sha256', $this->canonical($hashed)), 0, 32);

        $enabled = $raw['enabled'] ?? true;
        if (!in_array($enabled, [true, false, 1, 0, '1', '0'], true)) {
            $this->fail('akaunting_invalid_state');
        }
        $deleted = $raw['deleted_at'] ?? null;
        if ($deleted !== null && !is_string($deleted)) {
            $this->fail('akaunting_invalid_state');
        }
        $state = $deleted !== null ? 'deleted' : (in_array($enabled, [false, 0, '0'], true) ? 'archived' : 'active');

        return [$neutral, [
            'id' => $native, 'version' => $version, 'kind' => $config['kind'], 'state' => $state,
            'createdAt' => $this->timestamp($raw['created_at'] ?? null),
            'updatedAt' => $this->timestamp($raw['updated_at'] ?? null),
            'money' => $money, 'references' => $references,
            'artifacts' => $plan['byRecord'][$label . '|' . $resource . '|' . $native] ?? [],
            'fields' => (object)['observed' => (object)$observed,
                'unmapped' => (object)['status' => $unmapped === [] ? 'none' : 'preserved_unmapped',
                    'fields' => (object)$unmapped],
                'absent' => (object)$absent],
        ]];
    }

    /**
     * @param list<string> $fields
     * @param ?array{currency:string,scale:int} $unit
     * @return array{0:list<array<string,mixed>>,1:array<string,string>}
     */
    private function moneyRows(array $raw, array $fields, ?array $unit, bool $currencyRequired,
        ?array $currencySource = null): array {
        $rows = [];
        $absent = [];
        foreach ($fields as $field) {
            if (!array_key_exists($field, $raw)) {
                $absent[$field] = 'absent';
                continue;
            }
            $value = $raw[$field];
            if ($value === null) {
                $absent[$field] = 'null';
                continue;
            }
            if (is_float($value)) {
                $this->fail('akaunting_money_inexact');
            }
            if (!is_int($value) && !is_string($value)) {
                $absent[$field] = 'unsupported';
                continue;
            }
            if ($unit === null) {
                $this->fail('akaunting_money_evidence_missing');
            }
            $code = ($currencySource ?? $raw)['currency_code'] ?? null;
            if ($code !== null ? $code !== $unit['currency'] : $currencyRequired) {
                $this->fail('akaunting_currency_mismatch');
            }
            $rows[] = ['role' => $field, 'minor' => $this->minor($value, $unit['scale']),
                'currency' => $unit['currency'], 'scale' => $unit['scale']];
        }
        return [$rows, $absent];
    }

    /** Exact decimal string to canonical minor units by string arithmetic only. */
    private function minor(string|int $value, int $scale): string {
        if (preg_match('/^(-?)([0-9]+)(?:\.([0-9]+))?$/D', (string)$value, $m) !== 1) {
            $this->fail('akaunting_money_not_numeric');
        }
        $fraction = $m[3] ?? '';
        if (strlen($fraction) > $scale) {
            $this->fail('akaunting_money_excess_precision');
        }
        $digits = ltrim($m[2] . str_pad($fraction, $scale, '0'), '0');
        if ($digits === '') {
            return '0';
        }
        if (strlen($digits) > 38) {
            $this->fail('akaunting_money_out_of_range');
        }
        return $m[1] . $digits;
    }

    private function timestamp(mixed $value): ?string {
        if (!is_string($value)
            || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D', $value) !== 1) {
            return null;
        }
        $normalized = str_ends_with($value, 'Z') ? substr($value, 0, -1) . '+00:00' : $value;
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $normalized);
        if ($date === false || $date->format('Y-m-d\TH:i:sP') !== $normalized) {
            return null;
        }
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    private function fieldKey(string $key): void {
        if (preg_match(self::SECRET_KEY, $key) === 1) {
            $this->fail('akaunting_secret_like_field');
        }
        if (preg_match('/^[a-z][a-z0-9_.-]{0,63}$/D', $key) !== 1) {
            $this->fail('akaunting_field_not_representable');
        }
    }

    /** Verbatim value, or an explicit rejection. Never drops or coerces. */
    private function plain(mixed $value, int $depth): mixed {
        if ($depth > 8) {
            $this->fail('akaunting_field_not_representable');
        }
        if ($value === null || is_bool($value)) {
            return $value;
        }
        if (is_string($value)) {
            if (strlen($value) > 4096) {
                $this->fail('akaunting_field_not_representable');
            }
            return $value;
        }
        if (is_int($value)) {
            if ($value < -9007199254740991 || $value > 9007199254740991) {
                $this->fail('akaunting_field_not_representable');
            }
            return $value;
        }
        if (is_array($value)) {
            // A decoded empty array is either JSON {} or []; the original shape is unrecoverable, so fail closed.
            if ($value === []) {
                $this->fail('akaunting_field_shape_ambiguous');
            }
            if (array_is_list($value)) {
                return array_map(fn(mixed $item): mixed => $this->plain($item, $depth + 1), $value);
            }
            $object = new stdClass();
            foreach ($value as $key => $item) {
                $this->fieldKey((string)$key);
                $object->{(string)$key} = $this->plain($item, $depth + 1);
            }
            return $object;
        }
        $this->fail('akaunting_field_not_representable');
    }

    private function canonical(mixed $value): string {
        $sort = function (mixed $v) use (&$sort): mixed {
            if (!is_array($v)) {
                return $v;
            }
            if (!array_is_list($v)) {
                ksort($v, SORT_STRING);
            }
            return array_map($sort, $v);
        };
        try {
            return json_encode($sort($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
                | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        } catch (JsonException) {
            $this->fail('akaunting_field_not_representable');
        }
    }

    private function native(mixed $value): string {
        if (is_int($value) && $value > 0) {
            return (string)$value;
        }
        if (is_string($value) && preg_match('/^[1-9][0-9]{0,18}$/D', $value) === 1) {
            return $value;
        }
        $this->fail('akaunting_source_disagreement');
    }

    /**
     * Cross-checks the converted identities and relations against what the
     * source adapter itself reports for the same snapshot.
     * @param list<string> $labels
     * @param array<string,array<string,list<array<string,mixed>>>> $built
     */
    private function verifySourceIdentities(AkauntingRestExportSource $source, string $snapshotId,
        array $labels, array $built): void {
        foreach ($labels as $label) {
            $expected = [];
            $expectedRefs = [];
            foreach ($built[$label] ?? [] as $neutral => $records) {
                foreach ($records as $record) {
                    $resource = in_array($neutral, ['settlements', 'payments'], true) ? 'transactions' : $neutral;
                    $id = $label . ':' . $resource . ':' . $record['id'];
                    $expected[] = $id;
                    foreach ($record['references'] as $ref) {
                        $expectedRefs[] = $id . '>' . $label . ':' . $ref['resource'] . ':' . $ref['id'];
                    }
                }
            }
            $actual = [];
            $actualRefs = [];
            foreach (array_merge(self::DATA, ['bill_lines']) as $resource) {
                $cursor = null;
                do {
                    $page = $source->records($snapshotId, $label, $resource, $cursor, 250);
                    if ($page->status !== 'ok') {
                        $this->fail('akaunting_source_disagreement');
                    }
                    foreach ($page->records as $row) {
                        $actual[] = $row['id'];
                        foreach ($row['references'] ?? [] as $ref) {
                            $actualRefs[] = $row['id'] . '>' . $ref['id'];
                        }
                    }
                    $cursor = $page->nextCursor;
                } while ($cursor !== null);
            }
            sort($expected, SORT_STRING);
            sort($actual, SORT_STRING);
            sort($expectedRefs, SORT_STRING);
            sort($actualRefs, SORT_STRING);
            if ($expected !== $actual || $expectedRefs !== $actualRefs) {
                $this->fail('akaunting_source_disagreement');
            }
        }
    }

    private function encode(mixed $value): string {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
                | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
        } catch (JsonException) {
            $this->fail('akaunting_field_not_representable');
        }
    }

    private function fail(string $code): never {
        throw new DomainException($code);
    }
}
