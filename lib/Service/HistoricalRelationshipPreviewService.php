<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use JsonException;
use OCA\LibreFinance\Import\Interchange\BundleValidator;
use OCA\LibreFinance\Import\Interchange\ControlTotalComparator;
use OCA\LibreFinance\PublicAPI\FinanceApi;

/**
 * Strictly read-only preview of historical payment, allocation, cash movement,
 * transfer and reconciliation relationships of a validated neutral bundle.
 *
 * It resolves source and destination relationships through the existing
 * lfm_records mapping and the movement/transfer staging identities, classifies
 * each economic event exactly once, and reports unresolved targets, conflicts
 * and unknown (inaccessible) collections as per-record evidence. It never
 * posts, pays, reconciles, activates a source or writes any table.
 */
final class HistoricalRelationshipPreviewService {
    private const MODULE = 'librefinance_import';
    public const MAX_LIMIT = 100;
    /** Upper bound of one decoded artifact; mirrors the validator's per-artifact limit. */
    private const MAX_ARTIFACT_BYTES = 4194304;
    private const MOVEMENTS = ['settlements', 'payments'];
    private const DOCUMENTS = ['bills', 'invoices'];
    private const RELEVANT = ['accounts', 'settlements', 'payments', 'transfers',
        'reconciliations', 'bank_statement_lines', 'bills', 'invoices'];
    private const REFERENCE_ONLY = ['bank_statements'];
    private const MAX_COMPARED_SCOPES = 256;

    public function __construct(
        private FinanceApi $finance,
        private SourceInstanceBindingService $bindings,
        private BundleValidator $validator = new BundleValidator(),
    ) {}

    /**
     * Artifacts are opaque bytes. A JSON string is taken verbatim (text); binary content is
     * sent as {"encoding":"base64","data":"<base64>"} and decoded before validation.
     *
     * @param array<array-key,mixed> $artifacts
     * @return array<array-key,mixed>
     * @throws DomainException
     */
    public static function decodeArtifacts(array $artifacts): array {
        $out = [];
        foreach ($artifacts as $artifactId => $artifact) {
            if (is_array($artifact)) {
                $keys = array_keys($artifact);
                sort($keys, SORT_STRING);
                if ($keys !== ['data', 'encoding'] || $artifact['encoding'] !== 'base64'
                    || !is_string($artifact['data'])
                    || strlen($artifact['data']) > intdiv(self::MAX_ARTIFACT_BYTES + 2, 3) * 4) {
                    throw new DomainException('invalid_import_bundle');
                }
                $decoded = base64_decode($artifact['data'], true);
                if ($decoded === false || strlen($decoded) > self::MAX_ARTIFACT_BYTES) {
                    throw new DomainException('invalid_import_bundle');
                }
                $artifact = $decoded;
            }
            $out[$artifactId] = $artifact;
        }
        return $out;
    }

    /**
     * @return array<string,mixed>
     * @throws DomainException
     */
    public function preview(int $spaceId, string $bundleJson, int $limit = 50, int $offset = 0): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'imports.read');
        if ($limit < 1 || $limit > self::MAX_LIMIT || $offset < 0) {
            throw new DomainException('invalid_import_limits');
        }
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
        $chunks = $input['chunks'] ?? [];
        $artifacts = self::decodeArtifacts($input['artifacts'] ?? []);
        $report = $this->validator->inspect($input['manifest'], $chunks, $artifacts);
        $manifest = json_decode($input['manifest'], true, 32, JSON_THROW_ON_ERROR);
        $missing = array_flip(array_map('strval', $report['checkpoint']['missingChunks']));

        $unknownChunkScopes = [];
        $descriptors = [];
        foreach ($manifest['chunks'] as $desc) {
            $descriptors[(string)$desc['id']] = $desc;
            if (isset($missing[(string)$desc['id']])) {
                $unknownChunkScopes[$desc['workspaceId'] . '/' . $desc['resource']] = true;
            }
        }
        $collections = [];
        foreach ($manifest['workspaces'] as $workspace) {
            $declared = [];
            foreach ($workspace['resources'] as $r) {
                $declared[$r['resource']] = $r['status'];
            }
            foreach ([...self::RELEVANT, ...self::REFERENCE_ONLY] as $resource) {
                $status = $declared[$resource] ?? 'not_declared';
                if (in_array($resource, self::REFERENCE_ONLY, true) && $status === 'not_declared') {
                    continue; // Undeclared reference scopes stay unknown through their absence.
                }
                $known = in_array($status, ['complete', 'empty'], true)
                    && !isset($unknownChunkScopes[$workspace['id'] . '/' . $resource]);
                $collections[] = ['workspaceId' => (string)$workspace['id'],
                    'resource' => $resource, 'status' => (string)$status, 'known' => $known];
            }
        }

        $records = [];
        $referenceIndex = [];
        foreach ($descriptors as $id => $desc) {
            $referenceOnly = in_array($desc['resource'], self::REFERENCE_ONLY, true);
            if ((!$referenceOnly && !in_array($desc['resource'], self::RELEVANT, true))
                || !array_key_exists($id, $chunks)) {
                continue;
            }
            $chunk = json_decode($chunks[$id], true, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            if ($referenceOnly) {
                // Verified identities only: parent records never become plan items.
                foreach ($chunk['records'] as $r) {
                    $referenceIndex[] = $desc['workspaceId'] . '/' . $desc['resource'] . '/' . $r['id'];
                }
                continue;
            }
            foreach ($chunk['records'] as $r) {
                $records[] = ['workspaceId' => (string)$desc['workspaceId'],
                    'resource' => (string)$desc['resource'], 'id' => (string)$r['id'],
                    'kind' => (string)$r['kind'], 'state' => (string)$r['state'],
                    'money' => $r['money'], 'references' => $r['references'],
                    'fields' => $r['fields']];
            }
        }

        $bundle = ['source' => ['system' => (string)$manifest['source']['system'],
                'instanceId' => (string)$manifest['source']['instanceId']],
            'snapshotId' => (string)$manifest['snapshotId'], 'cutoff' => (string)$manifest['cutoff'],
            'status' => (string)$report['status'], 'collections' => $collections, 'records' => $records,
            'referenceIndex' => $referenceIndex];

        [$mappings, $targets] = self::lookupMappings($records,
            fn (string $workspaceId, string $kind, array $sourceIds): array
                => $this->finance->historicalMappings($spaceId, self::MODULE,
                    $bundle['source']['system'], $workspaceId, $kind, $sourceIds));
        $staged = [];
        foreach ($targets as $kind => $targetIds) {
            // An empty probe still verifies bank.read: null keeps the collection unknown.
            $staged[$kind] = $this->finance->historicalStagedStatuses($spaceId, $kind, $targetIds);
        }
        // lfm_records persists no source instance. Only a company namespace with an
        // explicitly confirmed binding (lfm_source_bindings) can be tied to this
        // bundle's instance; plan() resolves a mapping only on an exact match and
        // keeps legacy or unbound namespaces as unresolved provenance.
        $verified = $this->bindings->verifiedInstances($spaceId, $bundle['source']['system'],
            array_map(static fn ($w): string => (string)$w['id'], $manifest['workspaces']));
        return $this->plan($bundle, $mappings, $staged, $limit, $offset, $verified);
    }

    /**
     * Resolves the persisted lfm_records lookups of a record set through a read-only callback.
     * Bills are queried under the persisted kind 'bill' and stored under the planner's 'document'.
     *
     * @param list<array<string,mixed>> $records
     * @param callable(string,string,list<string>):array<string,array{targetId:int,payloadHash:string}> $lookup
     * @return array{0:array<string,mixed>,1:array<string,list<int>>}
     */
    public static function lookupMappings(array $records, callable $lookup): array {
        $ids = [];
        foreach ($records as $r) {
            $ids[$r['workspaceId']]['account'] ??= [];
            if ($r['resource'] === 'accounts') {
                $ids[$r['workspaceId']]['account'][$r['id']] = true;
            }
            foreach ($r['references'] as $ref) {
                if ($ref['resource'] === 'accounts') {
                    $ids[$r['workspaceId']]['account'][(string)$ref['id']] = true;
                }
            }
            $kind = match (true) {
                $r['resource'] === 'transfers' => 'transfer',
                in_array($r['resource'], self::MOVEMENTS, true) => 'transaction',
                // lfm_records persists imported bills as 'bill' and invoices as 'salesInvoice'.
                $r['resource'] === 'bills' => 'bill',
                $r['resource'] === 'invoices' => 'salesInvoice',
                default => null,
            };
            if ($kind !== null) {
                $ids[$r['workspaceId']][$kind][$r['id']] = true;
            }
        }
        $mappings = [];
        $targets = ['transaction' => [], 'transfer' => []];
        foreach ($ids as $workspaceId => $byKind) {
            if (strlen((string)$workspaceId) > 64) {
                continue; // The mapping contract bounds the source company identifier.
            }
            foreach ($byKind as $kind => $set) {
                if ($set === []) {
                    continue;
                }
                $found = $lookup((string)$workspaceId, $kind, array_map('strval', array_keys($set)));
                // The planner classifies bills as 'document'; the persisted lookup kind is 'bill'.
                $planKind = $kind === 'bill' ? 'document' : ($kind === 'salesInvoice' ? 'invoice' : $kind);
                $mappings[$planKind][(string)$workspaceId] = $found;
                if (isset($targets[$kind])) {
                    foreach ($found as $m) {
                        $targets[$kind][] = $m['targetId'];
                    }
                }
            }
        }
        return [$mappings, $targets];
    }

    /**
     * Pure classification. No I/O: every input is already authorized.
     *
     * @param array<string,mixed> $bundle
     * @param array<string,array<string,array<string,array{targetId:int,payloadHash:string}>>> $mappings
     *        kind => workspaceId => sourceId => mapping
     * @param array<string,array<int,string>|null> $staged kind => target id => status; null is unknown
     * @param array<string,string> $mappingInstances workspaceId => source instance established as owner of the mapping key
     * @return array<string,mixed>
     */
    public function plan(array $bundle, array $mappings, array $staged, int $limit, int $offset,
        array $mappingInstances = []): array {
        // lfm_records is keyed by system and company only. A mapping is a confirmed
        // destination only when the instance owning that company key is established
        // and equals the bundle's source instance; otherwise it is unresolved provenance.
        $unverified = [];
        foreach ($mappings as $mKind => $byWorkspace) {
            foreach ($byWorkspace as $mWorkspace => $byId) {
                if (($mappingInstances[(string)$mWorkspace] ?? null) !== $bundle['source']['instanceId']) {
                    $unverified[$mKind][$mWorkspace] = $byId;
                    unset($mappings[$mKind][$mWorkspace]);
                }
            }
        }
        $sourceKey = ['system' => $bundle['source']['system']];
        $referenceIndex = array_fill_keys($bundle['referenceIndex'] ?? [], true);
        $known = [];
        foreach ($bundle['collections'] as $c) {
            $known[$c['workspaceId'] . '/' . $c['resource']] = $c['known'];
        }
        // An undeclared `payments` collection is never an empty one, whatever source.system
        // claims: no producer-written marker exists in the manifest, so it stays unknown.
        $movementsKnown = static fn (string $workspaceId): bool
            => ($known[$workspaceId . '/settlements'] ?? false)
            && ($known[$workspaceId . '/payments'] ?? false);
        $index = [];
        foreach ($bundle['records'] as $r) {
            $index[$r['workspaceId'] . '/' . $r['resource'] . '/' . $r['id']] = $r;
        }
        ksort($index, SORT_STRING);

        $rows = [];
        $ev = [];
        $add = static function (string $key, string $code) use (&$ev): void {
            $ev[$key][$code] = true;
        };
        $details = [];
        foreach ($index as $key => $r) {
            $obs = self::observed($r);
            $amount = null;
            foreach ($r['money'] as $m) {
                if ($m['role'] === 'amount') {
                    $amount = $m;
                }
            }
            $type = self::text($obs, 'type');
            $details[$key] = [
                'type' => $type,
                'reference' => self::text($obs, 'reference') ?? self::text($obs, 'transaction_reference'),
                'split' => self::text($obs, 'split_id')
                    ?? (isset($obs['split_id']) && is_int($obs['split_id']) ? (string)$obs['split_id'] : null),
                'amount' => $amount,
                'refs' => $r['references'],
            ];
            $classification = match (true) {
                $r['resource'] === 'accounts' => 'account',
                $r['resource'] === 'transfers' => 'transfer',
                in_array($r['resource'], self::DOCUMENTS, true) => 'document',
                $r['resource'] === 'reconciliations' => 'reconciliation',
                $r['resource'] === 'bank_statement_lines' => 'bank_evidence',
                default => 'standalone_movement',
            };
            $direction = null;
            if (in_array($r['resource'], self::MOVEMENTS, true) && $type !== null) {
                $direction = str_starts_with($type, 'income') ? 'inflow'
                    : (str_starts_with($type, 'expense') ? 'outflow' : null);
            }
            $account = null;
            foreach ($r['references'] as $ref) {
                if ($ref['resource'] === 'accounts' && $ref['role'] === 'account') {
                    $account = (string)$ref['id'];
                }
            }
            $rows[$key] = [
                'workspaceId' => $r['workspaceId'], 'resource' => $r['resource'], 'id' => $r['id'],
                'classification' => $classification,
                'counted' => false, 'inTotals' => false,
                'sourceState' => $r['state'], 'status' => self::text($obs, 'status'),
                'date' => self::date($obs),
                'currency' => $amount['currency'] ?? null, 'scale' => $amount['scale'] ?? null,
                'amountMinor' => $amount['minor'] ?? null,
                'direction' => $direction, 'accountSourceId' => $account,
                'counterAccountSourceId' => null, 'destinationAccountId' => null,
                'destination' => ['state' => 'not_applicable', 'targetId' => null,
                    'targetStatus' => null, 'stagingExternalId' => null],
                'eventKey' => $key, 'relatedIds' => [], 'allocation' => null, 'evidence' => [],
            ];
        }

        // Economic events: every movement, transfer is a candidate; later steps
        // decide whether it is counted or only evidence of another event.
        $postings = [];
        $legOf = [];
        $claimants = [];
        $ineligibleClaims = [];
        $ineligibleTransfers = [];
        $ambiguousTransfers = [];
        foreach ($rows as $key => $row) {
            if ($row['classification'] !== 'transfer') {
                continue;
            }
            // A role must map to exactly one present leg, and one leg to one role; otherwise the
            // transfer cannot own its legs and every referenced leg stays a counted movement.
            $roleLegs = ['from_transaction' => [], 'to_transaction' => []];
            $legRoles = [];
            foreach ($details[$key]['refs'] as $ref) {
                $legKey = $ref['workspaceId'] . '/' . $ref['resource'] . '/' . $ref['id'];
                if (isset($roleLegs[$ref['role']]) && isset($rows[$legKey])
                    && in_array($ref['resource'], self::MOVEMENTS, true)) {
                    $roleLegs[$ref['role']][$legKey] = true;
                    $legRoles[$legKey][$ref['role']] = true;
                }
            }
            $legAmbiguous = count($roleLegs['from_transaction']) > 1 || count($roleLegs['to_transaction']) > 1;
            foreach ($legRoles as $roles) {
                if (count($roles) > 1) {
                    $legAmbiguous = true;
                }
            }
            if ($legAmbiguous) {
                $ambiguousTransfers[$key] = true;
                continue;
            }
            foreach ($details[$key]['refs'] as $ref) {
                $legKey = $ref['workspaceId'] . '/' . $ref['resource'] . '/' . $ref['id'];
                if (in_array($ref['resource'], self::MOVEMENTS, true)
                    && in_array($ref['role'], ['from_transaction', 'to_transaction'], true)) {
                    // A transfer owns its legs only when it can represent the event itself:
                    // active, with a non-negative amount and a currency.
                    $eligible = $row['sourceState'] !== 'deleted'
                        && $row['amountMinor'] !== null
                        && !str_starts_with($row['amountMinor'], '-')
                        && $row['currency'] !== null;
                    $claimants[$legKey][$key] = $eligible;
                    if (!$eligible && $row['sourceState'] !== 'deleted') {
                        $ineligibleClaims[$legKey][$key] = true;
                        $ineligibleTransfers[$key] = true;
                    }
                }
            }
        }
        // Each leg has one owner: the first active claimant in key order. Deleted claimants
        // are evidence only and never remove an active movement from counting or pairing.
        $activeClaims = [];
        foreach ($claimants as $legKey => $byTransfer) {
            $active = array_keys(array_filter($byTransfer));
            $activeClaims[$legKey] = $active;
            if ($active !== []) {
                $legOf[$legKey] = $active[0];
            }
        }
        $pairGroups = [];
        foreach ($rows as $key => &$row) {
            if (!in_array($row['resource'], self::MOVEMENTS, true)) {
                continue;
            }
            $d = $details[$key];
            $hasDocument = false;
            foreach ($d['refs'] as $ref) {
                if (in_array($ref['resource'], self::DOCUMENTS, true) && $ref['type'] === 'parent') {
                    $hasDocument = true;
                }
            }
            $transferLike = $d['type'] !== null && str_contains($d['type'], 'transfer');
            if (isset($legOf[$key])) {
                $row['classification'] = 'transfer_leg';
            } elseif ($transferLike) {
                $row['classification'] = 'transfer_leg';
                $pairKey = $d['split'] !== null ? 'split|' . $d['split']
                    : ($d['reference'] !== null ? 'ref|' . $d['reference'] : null);
                if ($pairKey !== null) {
                    $pairGroups[$row['workspaceId'] . '|' . $pairKey][] = $key;
                }
            } elseif ($hasDocument) {
                $row['classification'] = 'document_settlement';
            }
            $row['counted'] = $row['sourceState'] !== 'deleted' && !isset($legOf[$key]);
            if ($row['sourceState'] === 'deleted') {
                $add($key, 'source_deleted');
            }
            if ($row['amountMinor'] === null) {
                $add($key, 'amount_missing');
            } elseif (str_starts_with($row['amountMinor'], '-')) {
                $add($key, 'negative_amount');
            }
            if ($row['direction'] === null) {
                $add($key, 'direction_unknown');
            }
            if ($row['date'] === null) {
                $add($key, 'date_missing');
            }
            self::resolveAccount($row, $key, $known, $index, $mappings, $unverified, $add);
        }
        unset($row);

        // Paired transfer legs outside an explicit transfer record.
        ksort($pairGroups, SORT_STRING);
        foreach ($pairGroups as $allKeys) {
            // Deleted legs never take part in inferred pairing; they keep their own evidence.
            $keys = array_values(array_filter($allKeys,
                static fn(string $k): bool => $rows[$k]['sourceState'] !== 'deleted'));
            sort($keys, SORT_STRING);
            $paired = false;
            if (count($keys) === 2) {
                [$a, $b] = [$rows[$keys[0]], $rows[$keys[1]]];
                $out = $a['direction'] === 'outflow' ? $keys[0] : ($b['direction'] === 'outflow' ? $keys[1] : null);
                $in = $a['direction'] === 'inflow' ? $keys[0] : ($b['direction'] === 'inflow' ? $keys[1] : null);
                if ($out !== null && $in !== null && $out !== $in
                    && $rows[$out]['amountMinor'] !== null
                    && $rows[$out]['amountMinor'] === $rows[$in]['amountMinor']
                    && $rows[$out]['currency'] === $rows[$in]['currency']
                    && $rows[$out]['scale'] === $rows[$in]['scale']) {
                    $paired = true;
                    $first = $keys[0];
                    $second = $keys[1];
                    $rows[$first]['eventKey'] = $rows[$second]['eventKey'] = $first;
                    $rows[$first]['relatedIds'] = [$rows[$second]['id']];
                    $rows[$second]['relatedIds'] = [$rows[$first]['id']];
                    $rows[$second]['counted'] = false;
                    $rows[$first]['direction'] = $rows[$second]['direction'] = 'transfer';
                    $outAccount = $rows[$out]['accountSourceId'];
                    $inAccount = $rows[$in]['accountSourceId'];
                    $rows[$first]['accountSourceId'] = $outAccount;
                    $rows[$first]['counterAccountSourceId'] = $inAccount;
                    $add($first, 'paired_transfer');
                    $add($second, 'paired_transfer');
                }
            }
            if (!$paired) {
                foreach ($keys as $k) {
                    $add($k, count($keys) === 2 ? 'transfer_pair_conflict' : 'transfer_leg_unpaired');
                }
            }
        }
        foreach ($rows as $key => $row) {
            if ($row['classification'] === 'transfer_leg' && !isset($legOf[$key]) && !isset($ev[$key]['paired_transfer'])
                && !isset($ev[$key]['transfer_pair_conflict']) && !isset($ev[$key]['transfer_leg_unpaired'])) {
                $add($key, 'transfer_leg_unpaired');
            }
        }

        // Explicit transfer records.
        foreach ($rows as $key => &$row) {
            if ($row['classification'] !== 'transfer') {
                continue;
            }
            // A transfer that cannot represent its claimed legs (no usable amount or currency)
            // is relationship evidence only: its legs stay the counted cash events.
            $representsNothing = isset($ineligibleTransfers[$key]) || isset($ambiguousTransfers[$key]);
            if (isset($ambiguousTransfers[$key])) {
                $add($key, 'transfer_leg_ambiguous');
            }
            $row['counted'] = $row['sourceState'] !== 'deleted' && !$representsNothing;
            $row['direction'] = 'transfer';
            if ($row['sourceState'] === 'deleted') {
                $add($key, 'source_deleted');
            }
            if ($row['amountMinor'] === null) {
                $add($key, 'amount_missing');
            } elseif (str_starts_with($row['amountMinor'], '-')) {
                $add($key, 'negative_amount');
            }
            if ($row['date'] === null) {
                $add($key, 'date_missing');
            }
            $from = $to = null;
            $legs = [];
            foreach ($details[$key]['refs'] as $ref) {
                $target = $ref['workspaceId'] . '/' . $ref['resource'] . '/' . $ref['id'];
                if ($ref['role'] === 'from_account') {
                    $from = (string)$ref['id'];
                } elseif ($ref['role'] === 'to_account') {
                    $to = (string)$ref['id'];
                } elseif (in_array($ref['role'], ['from_transaction', 'to_transaction'], true)) {
                    $legs[$target][$ref['role']] = true;
                }
            }
            if ($from === null || $to === null) {
                $add($key, 'transfer_account_missing');
                // Preserve per-account attribution from the single, unambiguous leg of each role.
                foreach (['from_transaction' => 'from', 'to_transaction' => 'to'] as $role => $side) {
                    if (($side === 'from' ? $from : $to) !== null || isset($ambiguousTransfers[$key])) {
                        continue;
                    }
                    $account = null;
                    foreach ($legs as $legKey => $roles) {
                        $legKey = (string)$legKey;
                        if (isset($roles[$role]) && isset($rows[$legKey])
                            && in_array($rows[$legKey]['resource'], self::MOVEMENTS, true)) {
                            $account = $rows[$legKey]['accountSourceId'];
                        }
                    }
                    if ($side === 'from') {
                        $from = $account;
                    } else {
                        $to = $account;
                    }
                }
            }
            $row['accountSourceId'] = $from;
            $row['counterAccountSourceId'] = $to;
            foreach ([$from, $to] as $accountId) {
                if ($accountId !== null) {
                    $code = self::accountMappingCode($mappings, $unverified, $row['workspaceId'], $accountId);
                    if ($code !== null) {
                        $add($key, $code);
                    }
                }
            }
            $row['destinationAccountId'] = $from !== null
                ? ($mappings['account'][$row['workspaceId']][$from]['targetId'] ?? null) : null;
            ksort($legs, SORT_STRING);
            $presentLegs = [];
            $presentRoles = [];
            foreach ($legs as $legKey => $roles) {
                $legKey = (string)$legKey;
                if (!isset($rows[$legKey]) || !in_array($rows[$legKey]['resource'], self::MOVEMENTS, true)) {
                    continue;
                }
                $presentLegs[$legKey] = true;
                foreach ($roles as $role => $_) {
                    $presentRoles[$role] = true;
                }
                $row['relatedIds'][] = $rows[$legKey]['id'];
                if (isset($ineligibleClaims[$legKey][$key]) && ($legOf[$legKey] ?? null) !== $key) {
                    // The transfer cannot represent the cash amount: the leg stays counted.
                    $add($key, 'transfer_amount_unusable');
                    $add($legKey, 'transfer_amount_unusable');
                }
                if (!isset($legOf[$legKey])) {
                    continue;
                }
                if (count($activeClaims[$legKey] ?? []) > 1) {
                    // Two active transfers claim one leg: only the owner is a counted event.
                    $add($legKey, 'transfer_leg_multiple_owners');
                    if ($row['counted']) {
                        $add($key, 'transfer_leg_multiple_owners');
                        if ($legOf[$legKey] !== $key) {
                            $row['counted'] = false;
                            $row['eventKey'] = $legOf[$legKey];
                        }
                    }
                }
                if ($legOf[$legKey] !== $key) {
                    continue;
                }
                $rows[$legKey]['eventKey'] = $key;
                $rows[$legKey]['relatedIds'] = [$row['id']];
                if ($rows[$legKey]['amountMinor'] !== $row['amountMinor']
                    || $rows[$legKey]['currency'] !== $row['currency']
                    || $rows[$legKey]['scale'] !== $row['scale']) {
                    $add($key, 'transfer_leg_conflict');
                    $add($legKey, 'transfer_leg_conflict');
                } elseif (isset($roles['from_transaction']) !== isset($roles['to_transaction'])) {
                    $isFrom = isset($roles['from_transaction']);
                    $expectedDirection = $isFrom ? 'outflow' : 'inflow';
                    $expectedAccount = $isFrom ? $from : $to;
                    $legDirection = $rows[$legKey]['direction'];
                    $legAccount = $rows[$legKey]['accountSourceId'];
                    if (($legDirection !== null && $legDirection !== $expectedDirection)
                        || ($legAccount !== null && $expectedAccount !== null && $legAccount !== $expectedAccount)) {
                        $add($key, 'transfer_leg_conflict');
                        $add($legKey, 'transfer_leg_conflict');
                    }
                }
            }
            if (count($presentLegs) < 2 || !isset($presentRoles['from_transaction'], $presentRoles['to_transaction'])) {
                $unknown = !$movementsKnown($row['workspaceId']);
                $add($key, $unknown ? 'transfer_leg_collection_unknown' : 'transfer_leg_missing');
            }
        }
        unset($row);

        // A leg whose owning transfer lost its own event (it was demoted by another owner of a
        // different leg) is represented by nobody: it is evaluated on its own and stays counted.
        foreach ($legOf as $legKey => $owner) {
            if (isset($rows[$legKey], $rows[$owner]) && !$rows[$owner]['counted']
                && $rows[$legKey]['sourceState'] !== 'deleted' && !$rows[$legKey]['counted']) {
                $rows[$legKey]['counted'] = true;
                $rows[$legKey]['eventKey'] = $legKey;
                $add($legKey, 'transfer_leg_owner_lost');
            }
        }

        // One economic event per origin: identical referenced movements count once.
        $fingerprints = [];
        $byReference = [];
        foreach ($rows as $key => &$row) {
            if (!in_array($row['resource'], self::MOVEMENTS, true)) {
                continue;
            }
            $reference = $details[$key]['reference'];
            if ($reference === null || isset($ev[$key]['paired_transfer'])) {
                continue;
            }
            $byReference[json_encode([$row['workspaceId'], $reference], JSON_THROW_ON_ERROR)][] = $key;
            if (!$row['counted'] || $row['classification'] === 'transfer_leg') {
                continue;
            }
            $parents = [];
            foreach ($details[$key]['refs'] as $ref) {
                if (in_array($ref['resource'], self::DOCUMENTS, true) && $ref['type'] === 'parent') {
                    $parents[$ref['workspaceId'] . '/' . $ref['resource'] . '/' . $ref['id']] = true;
                }
            }
            $parents = array_keys($parents);
            sort($parents, SORT_STRING);
            $fp = json_encode([$row['workspaceId'], $reference, $details[$key]['type'] ?? '',
                $row['accountSourceId'] ?? '', $row['date'] ?? '', $row['currency'] ?? '',
                $row['scale'], $row['amountMinor'], $parents], JSON_THROW_ON_ERROR);
            if (isset($fingerprints[$fp])) {
                $row['counted'] = false;
                $row['eventKey'] = $fingerprints[$fp];
                $row['relatedIds'][] = $rows[$fingerprints[$fp]]['id'];
                $add($key, 'duplicate_origin');
                $add($fingerprints[$fp], 'duplicate_origin');
            } else {
                $fingerprints[$fp] = $key;
            }
        }
        unset($row);
        foreach ($byReference as $keys) {
            if (count($keys) > 1) {
                foreach ($keys as $k) {
                    $add($k, 'shared_transaction_reference');
                }
            }
        }

        // Destination relationships: durable mapping and staging identities only.
        $originTargets = [];
        foreach ($rows as $key => &$row) {
            $kind = match (true) {
                $row['classification'] === 'transfer' => 'transfer',
                $row['classification'] === 'document' => 'document',
                in_array($row['resource'], self::MOVEMENTS, true) => 'transaction',
                default => null,
            };
            if ($kind === null) {
                continue;
            }
            $companyKey = ['system' => $sourceKey['system'], 'companyId' => $row['workspaceId']];
            $external = match ($kind) {
                'transaction' => MovementImportService::externalId($companyKey, $row['id']),
                'transfer' => TransferImportService::externalId($companyKey, $row['id']),
                default => null,
            };
            // Bills persist as 'bill' and invoices as 'salesInvoice'; other documents stay unmapped.
            $mapKind = $kind === 'document'
                ? ($row['resource'] === 'invoices' ? 'invoice' : ($row['resource'] === 'bills' ? 'document' : null))
                : $kind;
            $hasMappingKind = $mapKind !== null;
            $map = $hasMappingKind ? ($mappings[$mapKind][$row['workspaceId']][$row['id']] ?? null) : null;
            if ($map !== null && $kind === 'transaction'
                && isset($index[$row['workspaceId'] . '/settlements/' . $row['id']],
                    $index[$row['workspaceId'] . '/payments/' . $row['id']])) {
                // The legacy transaction mapping is not resource aware: refuse to guess.
                $row['destination'] = ['state' => 'ambiguous', 'targetId' => null,
                    'targetStatus' => null, 'stagingExternalId' => $external];
                $add($key, 'destination_ambiguous');
                continue;
            }
            if ($map === null && $hasMappingKind && isset($unverified[$mapKind][$row['workspaceId']][$row['id']])) {
                $row['destination'] = ['state' => 'mapped_instance_unverified', 'targetId' => null,
                    'targetStatus' => null, 'stagingExternalId' => $external];
                $add($key, 'destination_instance_unverified');
                continue;
            }
            if ($map === null && $kind !== 'document' && array_key_exists($kind, $staged) && $staged[$kind] === null) {
                // The banking collection is inaccessible: mappings were withheld, so unmapped is unproven.
                $state = 'mapped_state_unknown';
                $status = null;
                $add($key, 'destination_state_unknown');
            } elseif ($map === null) {
                $state = 'unmapped';
                $status = null;
            } elseif ($kind === 'document' || !array_key_exists($kind, $staged) || $staged[$kind] === null) {
                $state = 'mapped_state_unknown';
                $status = null;
                $add($key, 'destination_state_unknown');
            } elseif (isset($staged[$kind][$map['targetId']])) {
                $state = 'mapped_present';
                $status = $staged[$kind][$map['targetId']];
            } else {
                $state = 'mapped_target_missing';
                $status = null;
                $add($key, 'destination_target_missing');
            }
            $row['destination'] = ['state' => $state, 'targetId' => $map['targetId'] ?? null,
                'targetStatus' => $status, 'stagingExternalId' => $external];
            if ($map !== null) {
                $originTargets[$kind . '|' . $row['workspaceId'] . '|' . $map['targetId']][] = $key;
            }
            if ($row['classification'] === 'transfer_leg' && $map !== null) {
                $add($key, 'leg_also_mapped_as_transaction');
            }
        }
        unset($row);
        foreach ($originTargets as $keys) {
            if (count($keys) > 1) {
                foreach ($keys as $k) {
                    $add($k, 'duplicate_origin');
                }
            }
        }

        // Document allocations: settlements grouped by their explicit parent document.
        $byDocument = [];
        $parentsOf = [];
        foreach ($rows as $sKey => $s) {
            $ownedLeg = $s['classification'] === 'transfer_leg' && isset($legOf[$sKey]);
            if ($s['classification'] !== 'document_settlement' && !$ownedLeg) {
                continue;
            }
            $parentsOf[$sKey] = [];
            foreach ($details[$sKey]['refs'] as $ref) {
                if (in_array($ref['resource'], self::DOCUMENTS, true) && $ref['type'] === 'parent') {
                    $docKey = $ref['workspaceId'] . '/' . $ref['resource'] . '/' . $ref['id'];
                    if (!isset($parentsOf[$sKey][$docKey])) {
                        $parentsOf[$sKey][$docKey] = true;
                        $byDocument[$docKey][] = $sKey;
                    }
                }
            }
        }
        foreach ($rows as $key => $doc) {
            if ($doc['classification'] !== 'document') {
                continue;
            }
            $total = $details[$key]['amount'];
            $rows[$key]['currency'] = $total['currency'] ?? null;
            $rows[$key]['scale'] = $total['scale'] ?? null;
            $rows[$key]['amountMinor'] = $total['minor'] ?? null;
            if ($doc['sourceState'] === 'deleted') {
                $add($key, 'source_deleted');
            }
            $settlementsKnown = $movementsKnown($doc['workspaceId']);
            $allocated = '0';
            $ids = [];
            $members = [];
            $conflict = false;
            $ambiguous = false;
            $units = [];
            $expected = $doc['resource'] === 'bills' ? 'outflow' : 'inflow';
            foreach ($byDocument[$key] ?? [] as $sKey) {
                $s = $rows[$sKey];
                if (isset($legOf[$sKey])) {
                    // A transfer-owned leg with an explicit document parent is a disputed member:
                    // it never increases the allocation but is not treated as absent.
                    $members[] = $sKey;
                    $ids[] = $s['id'];
                    $rows[$sKey]['relatedIds'][] = $doc['id'];
                    $conflict = true;
                    $add($sKey, 'conflicting_allocation');
                    continue;
                }
                if (!$s['counted']) {
                    continue;
                }
                $members[] = $sKey;
                $ids[] = $s['id'];
                $rows[$sKey]['relatedIds'][] = $doc['id'];
                if (count($parentsOf[$sKey]) > 1) {
                    // One amount cannot be split across several parents without per-parent amounts.
                    $ambiguous = true;
                    $add($sKey, 'ambiguous_allocation');
                    continue;
                }
                // An unestablished direction (null) never satisfies a document balance.
                $bad = $s['direction'] !== $expected;
                $units[($s['currency'] ?? '') . '|' . ($s['scale'] ?? '')] = $s['currency'] !== null && $s['scale'] !== null;
                if ($total !== null && ($s['currency'] !== $total['currency'] || $s['scale'] !== $total['scale'])) {
                    $bad = true;
                }
                if ($s['amountMinor'] === null || str_starts_with($s['amountMinor'], '-')) {
                    $bad = true;
                }
                if ($bad) {
                    $conflict = true;
                    $add($sKey, 'conflicting_allocation');
                } else {
                    $allocated = self::addUnsigned($allocated, $s['amountMinor']);
                }
            }
            $totalMinor = $total['minor'] ?? null;
            if ($totalMinor === null || str_starts_with($totalMinor, '-')) {
                $state = 'total_unavailable';
                $remaining = null;
            } elseif (!$settlementsKnown) {
                $state = 'unknown';
                $remaining = null;
            } elseif ($ambiguous) {
                $state = 'ambiguous';
                $remaining = null;
            } elseif ($conflict || self::cmpUnsigned($allocated, $totalMinor) > 0) {
                $state = 'conflict';
                $remaining = null;
            } else {
                $remaining = self::subUnsigned($totalMinor, $allocated);
                $state = $ids === [] ? 'unallocated' : ($remaining === '0' ? 'settled' : 'partial');
            }
            sort($ids, SORT_STRING);
            if ($total === null) {
                // Without a document total no unit is established: a mixed sum is not a monetary figure.
                $allocated = null;
            }
            $rows[$key]['allocation'] = ['state' => $state, 'allocatedMinor' => $allocated,
                'remainingMinor' => $remaining, 'settlementIds' => $ids];
            $rows[$key]['relatedIds'] = $ids;
            if ($state === 'conflict') {
                $add($key, 'conflicting_allocation');
                foreach ($members as $sKey) {
                    $add($sKey, 'conflicting_allocation');
                }
            } elseif ($state === 'partial') {
                foreach ($members as $sKey) {
                    $add($sKey, 'partial_payment');
                }
            } elseif ($state === 'ambiguous') {
                $add($key, 'ambiguous_allocation');
            } elseif ($state === 'unknown') {
                $add($key, 'settlement_collection_unknown');
            } elseif ($state === 'total_unavailable') {
                $add($key, 'document_total_unavailable');
            }
        }
        foreach ($rows as $key => $row) {
            if ($row['classification'] !== 'document_settlement' && empty($parentsOf[$key])) {
                continue;
            }
            $linked = false;
            foreach ($details[$key]['refs'] as $ref) {
                if (!in_array($ref['resource'], self::DOCUMENTS, true) || $ref['type'] !== 'parent') {
                    continue;
                }
                $linked = true;
                $target = $ref['workspaceId'] . '/' . $ref['resource'] . '/' . $ref['id'];
                if (!isset($index[$target])) {
                    $add($key, ($known[$ref['workspaceId'] . '/' . $ref['resource']] ?? false)
                        ? 'document_target_unresolved' : 'document_collection_unknown');
                }
            }
            if (!$linked) {
                $add($key, 'document_target_unresolved');
            }
        }

        // Reconciliations and bank evidence are relationships, never events.
        $reconciledBy = [];
        foreach ($rows as $key => &$row) {
            if (!in_array($row['classification'], ['reconciliation', 'bank_evidence'], true)) {
                continue;
            }
            $movements = 0;
            foreach ($details[$key]['refs'] as $ref) {
                $target = $ref['workspaceId'] . '/' . $ref['resource'] . '/' . $ref['id'];
                $row['relatedIds'][] = (string)$ref['id'];
                if (isset($referenceIndex[$target])) {
                    continue; // A verified parent record outside the plan items.
                }
                if (!isset($index[$target])) {
                    $add($key, ($known[$ref['workspaceId'] . '/' . $ref['resource']] ?? false)
                        ? 'reconciliation_target_unresolved' : 'reconciliation_target_collection_unknown');
                    continue;
                }
                if (in_array($ref['resource'], array_merge(self::MOVEMENTS, ['transfers']), true)) {
                    ++$movements;
                    if ($row['classification'] === 'reconciliation') {
                        $reconciledBy[$target][$key] = true;
                    }
                }
            }
            if ($row['classification'] === 'reconciliation' && $movements === 0) {
                $add($key, 'reconciliation_without_movement');
            }
        }
        unset($row);
        foreach ($reconciledBy as $target => $set) {
            $by = array_keys($set);
            if (count($by) > 1) {
                foreach (array_merge([$target], $by) as $k) {
                    $add($k, 'multiple_reconciliations');
                }
            }
        }

        // Control totals: only counted events, exact minor units per account and currency.
        $buckets = [];
        $scopes = [];
        $post = function (array $row, ?string $account, string $side, string $minor) use (&$buckets, &$scopes, $mappings): void {
            $bk = implode("\x1f", [$row['workspaceId'], $account ?? '', $row['currency'], (string)$row['scale']]);
            $buckets[$bk] ??= ['workspaceId' => $row['workspaceId'], 'accountSourceId' => $account,
                'destinationAccountId' => $account === null ? null
                    : ($mappings['account'][$row['workspaceId']][$account]['targetId'] ?? null),
                'currency' => $row['currency'], 'scale' => $row['scale'],
                'inflowMinor' => '0', 'outflowMinor' => '0', 'events' => 0];
            $field = $side === 'in' ? 'inflowMinor' : 'outflowMinor';
            $buckets[$bk][$field] = self::addUnsigned($buckets[$bk][$field], $minor);
            ++$buckets[$bk]['events'];
            $sk = implode("\x1f", [$row['workspaceId'], $row['currency'], (string)$row['scale']]);
            $scopes[$sk] ??= ['workspaceId' => $row['workspaceId'], 'currency' => $row['currency'],
                'scale' => $row['scale'], 'in' => '0', 'out' => '0'];
            $scopes[$sk][$side === 'in' ? 'in' : 'out'] = self::addUnsigned($scopes[$sk][$side === 'in' ? 'in' : 'out'], $minor);
        };
        foreach ($rows as $key => &$row) {
            $eligible = $row['counted'] && $row['amountMinor'] !== null
                && !str_starts_with($row['amountMinor'], '-') && $row['currency'] !== null
                && in_array($row['classification'], ['standalone_movement', 'document_settlement',
                    'transfer_leg', 'transfer'], true);
            if (!$eligible) {
                continue;
            }
            if ($row['direction'] === 'transfer') {
                $post($row, $row['accountSourceId'], 'out', $row['amountMinor']);
                $post($row, $row['counterAccountSourceId'], 'in', $row['amountMinor']);
                $row['inTotals'] = true;
            } elseif ($row['direction'] === 'inflow' || $row['direction'] === 'outflow') {
                $post($row, $row['accountSourceId'], $row['direction'] === 'inflow' ? 'in' : 'out', $row['amountMinor']);
                $row['inTotals'] = true;
            }
        }
        unset($row);
        foreach ($rows as $key => &$row) {
            $row['destinationAccountId'] = $row['accountSourceId'] === null ? null
                : ($mappings['account'][$row['workspaceId']][$row['accountSourceId']]['targetId'] ?? null);
        }
        unset($row);
        $controlTotals = array_values($buckets);
        foreach ($controlTotals as &$t) {
            $t['netMinor'] = self::net($t['inflowMinor'], $t['outflowMinor']);
        }
        unset($t);
        usort($controlTotals, static fn(array $a, array $b): int =>
            strcmp($a['workspaceId'] . "\x1f" . ($a['accountSourceId'] ?? '') . "\x1f" . $a['currency'] . "\x1f" . $a['scale'],
                $b['workspaceId'] . "\x1f" . ($b['accountSourceId'] ?? '') . "\x1f" . $b['currency'] . "\x1f" . $b['scale']));
        $check = $this->compareTotals($bundle['cutoff'], $scopes, $controlTotals);
        foreach ($ev as $codes) {
            if (isset($codes['transfer_leg_multiple_owners']) || isset($codes['transfer_leg_ambiguous'])) {
                // Ambiguous leg ownership: the totals cannot be called matched.
                $check['status'] = 'unverified';
                break;
            }
            if (isset($codes['transfer_leg_conflict']) && $check['status'] === 'matched') {
                // The transfer replaced the conflicting leg's contribution: not verifiable.
                $check['status'] = 'unverified';
            }
        }

        // Evidence is attached last, sorted and unique.
        $summary = [];
        foreach ($rows as $key => &$row) {
            $codes = array_keys($ev[$key] ?? []);
            sort($codes, SORT_STRING);
            $row['evidence'] = $codes;
            $row['relatedIds'] = array_values(array_unique($row['relatedIds']));
            sort($row['relatedIds'], SORT_STRING);
            foreach ($codes as $c) {
                $summary[$c] = ($summary[$c] ?? 0) + 1;
            }
        }
        unset($row);
        ksort($summary, SORT_STRING);
        $evidenceSummary = [];
        foreach ($summary as $code => $count) {
            $evidenceSummary[] = ['code' => (string)$code, 'count' => $count];
        }

        $counts = ['records' => count($rows), 'economicEvents' => 0, 'standaloneMovements' => 0,
            'documentSettlements' => 0, 'transferLegs' => 0, 'transfers' => 0, 'documents' => 0,
            'reconciliations' => 0, 'bankEvidence' => 0];
        foreach ($rows as $row) {
            if ($row['counted']) {
                ++$counts['economicEvents'];
            }
            $name = match ($row['classification']) {
                'standalone_movement' => 'standaloneMovements', 'document_settlement' => 'documentSettlements',
                'transfer_leg' => 'transferLegs', 'transfer' => 'transfers', 'document' => 'documents',
                'reconciliation' => 'reconciliations', 'bank_evidence' => 'bankEvidence', default => null,
            };
            if ($name !== null) {
                ++$counts[$name];
            }
        }
        $collections = $bundle['collections'];
        usort($collections, static fn(array $a, array $b): int =>
            strcmp($a['workspaceId'] . '/' . $a['resource'], $b['workspaceId'] . '/' . $b['resource']));
        $complete = $bundle['status'] === 'complete';
        foreach ($collections as $c) {
            $complete = $complete && $c['known'];
        }
        // Accounts are context only and are not plan items.
        $items = [];
        foreach ($rows as $row) {
            if ($row['classification'] !== 'account') {
                $items[] = $row;
            }
        }
        $counts['records'] = count($items);
        $hash = hash('sha256', json_encode([$items, $controlTotals, $counts, $evidenceSummary],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $page = array_slice($items, $offset, $limit);
        $next = $offset + $limit < count($items) ? $offset + $limit : null;

        return [
            'format' => 'librefinance.historical-relationship-preview.v1',
            'source' => $bundle['source'], 'snapshotId' => $bundle['snapshotId'],
            'cutoff' => $bundle['cutoff'], 'bundleStatus' => $bundle['status'],
            'complete' => $complete, 'planHash' => $hash,
            'collections' => $collections, 'counts' => $counts,
            'controlTotals' => $controlTotals, 'controlTotalCheck' => $check,
            'evidenceSummary' => $evidenceSummary,
            'items' => $page, 'total' => count($items), 'offset' => $offset, 'nextOffset' => $next,
            'readOnly' => true, 'postingCreated' => false, 'paymentCreated' => false,
            'reconciliationCreated' => false, 'sourceActivated' => false,
        ];
    }

    /**
     * Recomputes each currency scope from the events and from the account
     * buckets, then compares them exactly with the existing comparator.
     *
     * @return array{status:string,scopes:int,differences:int}
     */
    private function compareTotals(string $cutoff, array $scopes, array $controlTotals): array {
        ksort($scopes, SORT_STRING);
        if ($scopes === []) {
            return ['status' => 'matched', 'scopes' => 0, 'differences' => 0];
        }
        if (count($scopes) > self::MAX_COMPARED_SCOPES) {
            return ['status' => 'unverified', 'scopes' => count($scopes), 'differences' => 0];
        }
        $byAccount = [];
        foreach ($controlTotals as $t) {
            $sk = $t['workspaceId'] . "\x1f" . $t['currency'] . "\x1f" . $t['scale'];
            $byAccount[$sk] ??= ['in' => '0', 'out' => '0'];
            $net = $t['netMinor'];
            if (str_starts_with($net, '-')) {
                $byAccount[$sk]['out'] = self::addUnsigned($byAccount[$sk]['out'], substr($net, 1));
            } else {
                $byAccount[$sk]['in'] = self::addUnsigned($byAccount[$sk]['in'], $net);
            }
        }
        $required = [];
        $source = [];
        $destination = [];
        $wide = 0;
        $wideDifferences = 0;
        foreach ($scopes as $sk => $s) {
            $a = $byAccount[$sk] ?? ['in' => '0', 'out' => '0'];
            $sourceNet = self::net($s['in'], $s['out']);
            $destinationNet = self::net($a['in'], $a['out']);
            if (strlen(ltrim($sourceNet, '-')) > 38 || strlen(ltrim($destinationNet, '-')) > 38) {
                // Beyond the comparator's range: compare the exact strings here.
                ++$wide;
                if ($sourceNet !== $destinationNet) {
                    ++$wideDifferences;
                }
                continue;
            }
            $required[] = ['sourceWorkspaceId' => $s['workspaceId'],
                'destinationWorkspaceId' => $s['workspaceId'], 'currency' => $s['currency'],
                'scale' => $s['scale'], 'requiredControls' => ['settlement_net']];
            $source[] = ['workspaceId' => $s['workspaceId'], 'currency' => $s['currency'],
                'scale' => $s['scale'], 'controls' => [['name' => 'settlement_net', 'minor' => $sourceNet]]];
            $destination[] = ['workspaceId' => $s['workspaceId'], 'currency' => $s['currency'],
                'scale' => $s['scale'], 'controls' => [['name' => 'settlement_net', 'minor' => $destinationNet]]];
        }
        $status = 'matched';
        $differences = 0;
        if ($required !== []) {
            try {
                $at = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $cutoff, new DateTimeZone('UTC'));
                $stamp = $at === false ? '1970-01-01T00:00:00Z' : $at->format('Y-m-d\TH:i:s\Z');
                $result = (new ControlTotalComparator())->compare($stamp, $required,
                    ['cutoff' => $stamp, 'scopes' => $source], ['cutoff' => $stamp, 'scopes' => $destination]);
            } catch (DomainException) {
                return ['status' => 'unverified', 'scopes' => count($scopes), 'differences' => 0];
            }
            $status = $result['status'];
            $differences = count($result['diagnostics']);
        }
        if ($wideDifferences > 0 && $status !== 'unverified') {
            $status = 'different';
        }
        return ['status' => $status, 'scopes' => count($scopes),
            'differences' => $differences + $wideDifferences];
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string,bool> $known
     * @param array<string,array<string,mixed>> $index
     */
    private static function resolveAccount(array &$row, string $key, array $known, array $index,
        array $mappings, array $unverified, callable $add): void {
        $account = $row['accountSourceId'];
        if ($account === null) {
            $add($key, 'account_reference_missing');
            return;
        }
        if (!isset($index[$row['workspaceId'] . '/accounts/' . $account])) {
            $add($key, ($known[$row['workspaceId'] . '/accounts'] ?? false)
                ? 'account_target_unresolved' : 'account_collection_unknown');
        }
        $code = self::accountMappingCode($mappings, $unverified, $row['workspaceId'], $account);
        if ($code !== null) {
            $add($key, $code);
        }
    }

    /**
     * Shared account-mapping verdict: null when confirmed, an unverified-instance code when
     * the mapping exists without a verified source instance, otherwise unmapped.
     *
     * @param array<string,mixed> $mappings
     * @param array<string,mixed> $unverified
     */
    private static function accountMappingCode(array $mappings, array $unverified, string $workspaceId,
        string $account): ?string {
        if (isset($mappings['account'][$workspaceId][$account])) {
            return null;
        }
        return isset($unverified['account'][$workspaceId][$account])
            ? 'destination_account_instance_unverified' : 'destination_account_unmapped';
    }

    /** @param array<string,mixed> $record */
    private static function observed(array $record): array {
        $fields = is_array($record['fields']) ? $record['fields'] : [];
        return is_array($fields['observed'] ?? null) ? $fields['observed'] : $fields;
    }

    private static function text(array $obs, string $name): ?string {
        $value = $obs[$name] ?? null;
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private static function date(array $obs): ?string {
        foreach (['paid_at', 'booked_at', 'date', 'issued_at'] as $name) {
            $value = self::text($obs, $name);
            if ($value !== null && preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $value, $m) === 1
                && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
                return substr($value, 0, 10);
            }
        }
        return null;
    }

    private static function cmpUnsigned(string $a, string $b): int {
        return strlen($a) <=> strlen($b) ?: strcmp($a, $b);
    }

    private static function addUnsigned(string $a, string $b): string {
        $out = '';
        $carry = 0;
        for ($i = strlen($a) - 1, $j = strlen($b) - 1; $i >= 0 || $j >= 0 || $carry > 0; --$i, --$j) {
            $sum = ($i >= 0 ? (int)$a[$i] : 0) + ($j >= 0 ? (int)$b[$j] : 0) + $carry;
            $out = (string)($sum % 10) . $out;
            $carry = intdiv($sum, 10);
        }
        return $out === '' ? '0' : $out;
    }

    /** Requires $a >= $b. */
    private static function subUnsigned(string $a, string $b): string {
        $out = '';
        $borrow = 0;
        for ($i = strlen($a) - 1, $j = strlen($b) - 1; $i >= 0; --$i, --$j) {
            $d = (int)$a[$i] - $borrow - ($j >= 0 ? (int)$b[$j] : 0);
            $borrow = $d < 0 ? 1 : 0;
            $out = (string)($d + 10 * $borrow) . $out;
        }
        $out = ltrim($out, '0');
        return $out === '' ? '0' : $out;
    }

    private static function net(string $in, string $out): string {
        $cmp = self::cmpUnsigned($in, $out);
        if ($cmp === 0) {
            return '0';
        }
        return $cmp > 0 ? self::subUnsigned($in, $out) : '-' . self::subUnsigned($out, $in);
    }
}
