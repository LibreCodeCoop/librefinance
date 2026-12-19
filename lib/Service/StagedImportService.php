<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCA\LibreFinance\Domain\Invoicing\InvoiceService;
use OCA\LibreFinance\Import\Interchange\NeutralRecordLayout;
use OCA\LibreFinance\PublicAPI\FinanceApi;

/**
 * Native incremental application of a sealed capture.
 *
 * One bounded, deterministic page is reviewed and confirmed through ImportService.
 * Source identity binding, capture content, destination, cursor and exact mapping
 * participate in the native plan hash. Retry relies on durable native origin
 * mappings, not an in-memory cursor or a second financial write path.
 *
 * The reader provides indexed parent/child closure and collision evidence
 * across the whole sealed capture. This is not a cutover attestation.
 */
final class StagedImportService {
    private const MODULE = 'librefinance_import';
    private const PAGE = ['accounts' => 20, 'contacts' => 50, 'categories' => 1,
        'items' => 5, 'tax_rules' => 20, 'bills' => 1, 'invoices' => 1,
        // Optional custom fields: definitions first, then values (after their entities and, for a
        // journal value, after the cash effects that posted its journal).
        'custom_field_definitions' => 30, 'custom_field_values' => 25];
    /** Every definition of the capture travels with a value page (6 entity kinds x 30 native fields). */
    private const MAX_CUSTOM_DEFINITIONS = 180;
    /**
     * Bounded staged financial-effect pages: qualified movements, same-currency transfer legs and the
     * read-only statement closings (reconciliation checkpoints) of the accounts.
     */
    private const EFFECT_PAGE = ['movements' => 25, 'transfer_legs' => 20, 'statement_closings' => 25,
        'member_capital_positions' => 25];
    public const EFFECTS_FORMAT = 'librefinance.staged-effects.v1';
    private const GROUP_BYTES = 4194304;
    private const GROUP_ROWS = 250;

    public function __construct(
        private FinanceApi $finance,
        private StagedSnapshotService $staging,
        private SourceInstanceBindingService $bindings,
        private NeutralBundleImportService $mapper,
        private ImportService $import,
        private InvoiceService $invoices,
        private ?HistoricalCashPostingService $cash = null,
    ) {}

    private function cash(): HistoricalCashPostingService {
        return $this->cash ??= \OCP\Server::get(HistoricalCashPostingService::class);
    }

    /** Review a single page; an absent resource is not treated as an empty resource. */
    public function review(int $spaceId, string $captureId, string $resource, int $after = 0): array {
        return $this->present($this->mapping($spaceId, $captureId, $resource, $after));
    }

    public function plan(int $spaceId, string $captureId, string $resource, int $after,
        string $mappingHash): array {
        $mapping = $this->mapping($spaceId, $captureId, $resource, $after);
        $batch = $this->confirmedBatch($mapping, $mappingHash);
        return $this->present($mapping) + ['plan' => $this->import->stagedMappingPlan($spaceId,
            $batch['json'], $mapping['cutoffDay'], $mapping['binding'], self::stage($mapping))];
    }

    public function apply(int $spaceId, string $captureId, string $resource, int $after,
        string $mappingHash, string $planHash, bool $confirmed): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'imports.apply');
        if (!$confirmed) throw new DomainException('import_confirmation_required');
        if ($this->staging->status($spaceId, $captureId)['state'] !== 'retained') {
            throw new DomainException('capture_retention_required');
        }
        if (preg_match('/^[a-f0-9]{64}$/D', $planHash) !== 1) {
            throw new DomainException('invalid_import_plan_binding');
        }
        $mapping = $this->mapping($spaceId, $captureId, $resource, $after);
        $batch = $this->confirmedBatch($mapping, $mappingHash);
        $preview = $this->import->preview($spaceId, $batch['json']);
        // Revalidate the retained capture and source namespace immediately
        // before entering native application. Retention prevents stage cleanup
        // from erasing source evidence after any destination write.
        $evidence = $this->bindings->inspectCaptureEvidence($spaceId, $captureId);
        if (!hash_equals($mapping['evidenceDigest'], $evidence['evidenceDigest'])) {
            throw new DomainException('import_mapping_stale');
        }
        $history = $mapping['history'];
        $namespace = ['system' => $mapping['sourceSystem'], 'companyId' => $mapping['sourceWorkspaceId'],
            'instanceId' => $mapping['instanceId']];
        if ($history !== []) {
            // Pre-flight before any document write: unmapped, foreign or wrong-currency
            // accounts and claims held by another document refuse the whole step.
            $this->import->stagedHistoryTargets($spaceId, $namespace, $history['kind'],
                $history['sourceId'], $history['rows'], false);
        }
        // Bound to the confirmed mapping (its hash covers the group) and to the retained
        // capture, rechecked immediately before the history write. The history is recorded
        // in the SAME transaction as the documents of this page: a claim conflict or any
        // later failure leaves neither committed. It changes no allocation, obligation,
        // journal or paid amount; an identical replay is a no-op and a changed group conflicts.
        $recordHistory = $history === [] ? null : function () use ($spaceId, $captureId, $mapping, $namespace, $history): array {
            $evidence = $this->bindings->inspectCaptureEvidence($spaceId, $captureId);
            if (!hash_equals($mapping['evidenceDigest'], $evidence['evidenceDigest'])
                || $this->staging->status($spaceId, $captureId)['state'] !== 'retained') {
                throw new DomainException('import_mapping_stale');
            }
            $target = $this->import->stagedHistoryTargets($spaceId, $namespace, $history['kind'],
                $history['sourceId'], $history['rows'], true);
            $rows = array_map(static function (array $row): array {
                unset($row['categoryId'], $row['categoryUnmapped']);
                return $row;
            }, $target['rows']);
            $recorded = $this->invoices->recordHistoricalPayments($spaceId, $target['invoiceId'],
                $rows, $namespace);
            return ['historicalPayments' => ['state' => 'recorded', 'recorded' => $recorded['recorded'],
                'replayed' => $recorded['replayed'], 'totalMinor' => $recorded['totalMinor'],
                // Cash basis: each recorded payment is also its own journal (bank against its category).
                'ledger' => $this->cash()->postDocumentPayments($spaceId, $namespace, $target['invoiceId'],
                    $target['rows'])]];
        };
        return $this->import->stagedApply($spaceId, $batch['json'], $preview['previewHash'],
            $planHash, $mapping['cutoffDay'], $batch['records'], $mapping['binding'], self::stage($mapping),
            $recordHistory);
    }

    /**
     * Read-only review of one deterministic page of staged financial effects. Only the
     * verified, retained-capable sealed store is read; nothing is accepted from the client.
     */
    public function effectsReview(int $spaceId, string $captureId, string $resource, int $after = 0): array {
        return $this->presentEffects($this->effectsMapping($spaceId, $captureId, $resource, $after));
    }

    public function effectsPlan(int $spaceId, string $captureId, string $resource, int $after,
        string $mappingHash): array {
        $m = $this->effectsMapping($spaceId, $captureId, $resource, $after);
        $this->confirmedEffects($m, $mappingHash);
        return $this->presentEffects($m) + ['plan' => ['effectsHash' => $m['effectsHash'],
            'movements' => count($m['effects']['movements']), 'transfers' => count($m['effects']['transfers']),
            'unresolved' => count($m['effects']['unresolved']), 'ready' => true]
            + (isset($m['effects']['closings']) ? ['closings' => count($m['effects']['closings'])] : [])
            + (isset($m['effects']['memberCapital']) ? ['memberCapital' => count($m['effects']['memberCapital'])] : [])];
    }

    /**
     * Confirmed apply of one effects page through the neutral effects runner (movement origin
     * claims and paired transfer claims make an exact replay a no-op). Retention, the exact
     * mapping hash, the effects hash and the sealed evidence digest are all rechecked here.
     */
    public function effectsApply(int $spaceId, string $captureId, string $resource, int $after,
        string $mappingHash, string $effectsHash, bool $confirmed): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'imports.apply');
        if (!$confirmed) throw new DomainException('import_confirmation_required');
        if ($this->staging->status($spaceId, $captureId)['state'] !== 'retained') {
            throw new DomainException('capture_retention_required');
        }
        if (preg_match('/^[a-f0-9]{64}$/D', $effectsHash) !== 1) {
            throw new DomainException('invalid_import_plan_binding');
        }
        $m = $this->effectsMapping($spaceId, $captureId, $resource, $after);
        $this->confirmedEffects($m, $mappingHash);
        if (!hash_equals($m['effectsHash'], $effectsHash)) throw new DomainException('import_mapping_stale');
        $evidence = $this->bindings->inspectCaptureEvidence($spaceId, $captureId);
        if (!hash_equals($m['evidenceDigest'], $evidence['evidenceDigest'])) {
            throw new DomainException('import_mapping_stale');
        }
        $run = $this->mapper->stagedEffectsApply($spaceId, $m['effects'], $m['system'], $m['companyId'],
            $m['instanceId'], $m['mappingHash'], $m['effectsHash']);
        $result = $run['result'];
        $complete = $m['withheld'] === 0 && $result['movements']['unresolved'] === []
            && $result['transfers']['unresolved'] === [] && $m['effects']['unresolved'] === []
            && ($result['closings']['unresolved'] ?? []) === []
            && ($result['memberCapital']['unresolved'] ?? []) === [];
        // `complete` keeps its meaning (all evidence of the page applied); the ledger outcome is separate.
        return $this->presentEffects($m) + ['result' => ['movements' => $result['movements'],
            'transfers' => $result['transfers'],
            'ledger' => $result['ledger'] ?? ['posted' => 0, 'replayed' => 0, 'unresolved' => []]]
            + (isset($result['closings']) ? ['closings' => $result['closings']] : [])
            + (isset($result['memberCapital']) ? ['memberCapital' => $result['memberCapital']] : []),
            'complete' => $complete];
    }

    private function effectsMapping(int $spaceId, string $captureId, string $resource, int $after): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'imports.read');
        if (!isset(self::EFFECT_PAGE[$resource]) || $after < 0) {
            throw new DomainException('capture_mapping_resource_unsupported');
        }
        $evidence = $this->bindings->inspectCaptureEvidence($spaceId, $captureId);
        $run = $evidence['capture'];
        $source = $run['source'];
        if (!array_key_exists($resource, $run['counts'])) {
            throw new DomainException('capture_mapping_resource_unavailable');
        }
        $bound = $this->bindings->verifiedInstances($spaceId, $source['system'], [$source['workspaceId']]);
        if (!isset($bound[$source['workspaceId']])) throw new DomainException('source_binding_required');
        if (!hash_equals($bound[$source['workspaceId']], $source['instanceId'])) {
            throw new DomainException('source_binding_conflict');
        }
        $limit = self::EFFECT_PAGE[$resource];
        while (true) {
            $page = $this->staging->read($spaceId, $captureId, $resource, $after, $limit);
            try {
                [$groups, $blocked] = $this->effectGroups($spaceId, $captureId, $resource, $page['records'], $run['counts']);
                break;
            } catch (DomainException $e) {
                if ($e->getMessage() !== 'capture_lookup_byte_limit' || count($page['records']) <= 1) throw $e;
                $limit = max(1, intdiv(count($page['records']), 2));
            }
        }
        $primaryIds = array_map(static fn(array $entry): string => $entry['record']->id, $page['records']);
        $mapped = $this->mapper->mapStagedEffects($groups, $resource, $primaryIds, $blocked,
            $source['system'], $source['workspaceId']);
        $hash = hash('sha256', json_encode(['librefinance.staged-effects-mapping.v1', $evidence['evidenceDigest'],
            $resource, $after, $page['nextAfter'], array_column($page['records'], 'sha256'),
            $mapped['effects'], $mapped['diagnostics']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $effectsHash = hash('sha256', json_encode(['librefinance.staged-effects-binding.v1', $spaceId, $hash,
            $source['system'], $source['instanceId'], $source['workspaceId']], JSON_THROW_ON_ERROR));
        return ['captureId' => $captureId, 'resource' => $resource, 'after' => $after,
            'nextAfter' => $page['nextAfter'], 'verified' => count($page['records']), 'mapped' => $mapped['mapped'],
            'withheld' => count($page['records']) - $mapped['mapped'], 'diagnostics' => $mapped['diagnostics'],
            'mappingHash' => $hash, 'effectsHash' => $effectsHash, 'effects' => $mapped['effects'],
            'evidenceDigest' => $evidence['evidenceDigest'], 'cutoffDay' => substr($run['cutoff'], 0, 10),
            'system' => $source['system'], 'companyId' => $source['workspaceId'], 'instanceId' => $source['instanceId']];
    }

    /**
     * Bounded dependency group of an effects page: the referenced accounts and, for a transfer
     * leg, its counterpart. Reciprocal claims are checked against the whole sealed capture: a
     * leg referenced by any leg other than its own counterpart blocks that pair.
     */
    private function effectGroups(int $space, string $capture, string $resource, array $primary, array $coverage): array {
        $blocked = [];
        $ids = array_map(static fn(array $entry): string => $entry['record']->id, $primary);
        if ($resource === 'member_capital_positions') {
            $groups = [$resource => $primary, 'contacts' => []];
            if (!array_key_exists('contacts', $coverage)) {
                foreach ($ids as $id) $blocked[$resource][$id] = 'capture_mapping_dependency_unavailable';
                return [$groups, $blocked];
            }
            $members = [];
            foreach ($primary as $entry) {
                foreach ($entry['record']->references as $ref) {
                    if ($ref->role === 'member' && $ref->resource === 'contacts') $members[] = $ref->id;
                }
            }
            foreach (array_chunk(array_values(array_unique($members)), 25) as $part) {
                foreach ($this->staging->lookup($space, $capture, 'contacts', $part) as $found) {
                    $groups['contacts'][] = $found;
                }
            }
            return [$groups, $blocked];
        }
        $groups = [$resource => $primary, 'accounts' => []];
        $counterpartOf = static function (object $record): array {
            $out = [];
            foreach ($record->references as $ref) {
                if ($ref->role === 'counterpart' && $ref->resource === 'transfer_legs') $out[] = $ref->id;
            }
            return $out;
        };
        $accountsOf = static function (object $record): array {
            $out = [];
            foreach ($record->references as $ref) {
                if ($ref->role === 'account' && $ref->resource === 'accounts') $out[] = $ref->id;
            }
            return $out;
        };
        if (!array_key_exists('accounts', $coverage)) {
            foreach ($ids as $id) $blocked[$resource][$id] = 'capture_mapping_dependency_unavailable';
            return [$groups, $blocked];
        }
        $accountIds = [];
        if ($resource === 'transfer_legs') {
            $need = [];
            foreach ($primary as $entry) {
                $id = $entry['record']->id;
                $peer = $counterpartOf($entry['record']);
                if (count($peer) !== 1) continue; // the layout validator withholds it with its own reason
                foreach ([[$id, $peer[0]], [$peer[0], $id]] as [$leg, $expected]) {
                    $claims = $this->staging->children($space, $capture, 'transfer_legs', 'transfer_legs', $leg, 0, 3);
                    $by = array_map(static fn(array $c): string => $c['record']->id, $claims['records']);
                    if ($claims['nextAfter'] !== null || $by !== [$expected]) {
                        $blocked['transfer_legs'][$id] = 'transfer_leg_multiply_claimed';
                    }
                }
                if (!in_array($peer[0], $ids, true)) $need[] = $peer[0];
            }
            foreach (array_chunk(array_values(array_unique($need)), 25) as $part) {
                foreach ($this->staging->lookup($space, $capture, 'transfer_legs', $part) as $found) {
                    $groups['transfer_legs'][] = $found;
                }
            }
        }
        foreach ($groups[$resource] as $entry) {
            foreach ($accountsOf($entry['record']) as $account) $accountIds[] = $account;
        }
        foreach (array_chunk(array_values(array_unique($accountIds)), 25) as $part) {
            foreach ($this->staging->lookup($space, $capture, 'accounts', $part) as $found) {
                $groups['accounts'][] = $found;
            }
        }
        return [$groups, $blocked];
    }

    private function confirmedEffects(array $m, string $mappingHash): void {
        if (preg_match('/^[a-f0-9]{64}$/D', $mappingHash) !== 1) {
            throw new DomainException('invalid_import_plan_binding');
        }
        if (!hash_equals($m['mappingHash'], $mappingHash)) throw new DomainException('import_mapping_stale');
        if ($m['effects']['movements'] === [] && $m['effects']['transfers'] === []
            && ($m['effects']['closings'] ?? []) === [] && ($m['effects']['memberCapital'] ?? []) === []) {
            throw new DomainException('capture_page_no_mapping');
        }
    }

    private function presentEffects(array $m): array {
        $fx = $m['effects'];
        $effects = ['movements' => $fx['movements'], 'transfers' => $fx['transfers'], 'unresolved' => $fx['unresolved']]
            + (isset($fx['closings']) ? ['closings' => $fx['closings']] : [])
            + (isset($fx['memberCapital']) ? ['memberCapital' => $fx['memberCapital']] : []);
        unset($m['effects'], $m['system'], $m['companyId'], $m['instanceId'], $m['effectsHash']);
        return ['format' => self::EFFECTS_FORMAT] + $m + ['effects' => $effects,
            'counts' => ['movements' => count($effects['movements']), 'transfers' => count($effects['transfers']),
                'unresolved' => count($effects['unresolved'])]
                + (isset($effects['closings']) ? ['closings' => count($effects['closings'])] : [])
                + (isset($effects['memberCapital']) ? ['memberCapital' => count($effects['memberCapital'])] : []),
            'sourceAttested' => false, 'writes' => false, 'applyAuthorized' => false];
    }

    /** Verified source instance and captured tax dependencies of one mapped page. */
    private static function stage(array $mapping): array {
        return ['instanceId' => $mapping['instanceId'], 'taxDependencies' => $mapping['taxDependencies']];
    }

    private function mapping(int $spaceId, string $captureId, string $resource, int $after): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'imports.read');
        if (!isset(self::PAGE[$resource]) || $after < 0) {
            throw new DomainException('capture_mapping_resource_unsupported');
        }
        $evidence = $this->bindings->inspectCaptureEvidence($spaceId, $captureId);
        $run = $evidence['capture'];
        $source = $run['source'];
        if (!array_key_exists($resource, $run['counts'])) {
            throw new DomainException('capture_mapping_resource_unavailable');
        }
        $bound = $this->bindings->verifiedInstances($spaceId, $source['system'], [$source['workspaceId']]);
        if (!isset($bound[$source['workspaceId']])) throw new DomainException('source_binding_required');
        if (!hash_equals($bound[$source['workspaceId']], $source['instanceId'])) {
            throw new DomainException('source_binding_conflict');
        }
        // The reader and native normalized batch have different byte budgets.
        // Shrink a multi-record page on the exact native size error; re-read
        // from the same cursor so skipped suffix records remain on the next
        // page. Oversized single-record groups remain atomic and are withheld
        // with diagnostics; review can continue at the next source cursor.
        $limit = self::PAGE[$resource];
        $valueWithheld = [];
        while (true) {
            $page = $this->staging->read($spaceId, $captureId, $resource, $after, $limit);
            [$groups, $blocked, $groupDiagnostics, $history] = $this->dependencies($spaceId, $captureId, $resource, $page['records'], $run['counts'], $run);
            if ($resource === 'custom_field_values') {
                // A value whose entity has no destination yet (withheld, never imported, or a cash
                // transaction without a posted journal) is withheld with its reason; it never blocks
                // the other values of the page. Re-reviewing after the entity is imported carries it.
                foreach ($this->unresolvedCustomEntities($spaceId, $source, $page['records']) as $valueId) {
                    $blocked['custom_field_values'][$valueId] = 'custom_field_entity_not_imported';
                }
                foreach ($valueWithheld as $valueId => $reason) {
                    $blocked['custom_field_values'][$valueId] ??= $reason;
                }
            }
            foreach ($groups as $kind => $entries) {
                if ($kind === 'contacts' || in_array($kind, ['bill_lines', 'invoice_lines'], true) || $entries === []) continue;
                // A document's category chain is checked too: a category withheld on its own page for a duplicate
                // destination key is rejected here as well, so the document is kept without it (never withheld).
                foreach ($this->staging->mappingConflicts($spaceId, $captureId, $kind, $entries) as $conflict) {
                    $blocked[$kind][$conflict] = 'duplicate_destination_key';
                }
                // A live document always keeps its number: archived history using it is withheld.
                foreach ($this->staging->archivedShadowed($spaceId, $captureId, $kind, $entries) as $shadowed) {
                    $blocked[$kind][$shadowed] = 'archived_number_shadowed';
                }
            }
            $primaryIds = array_map(static fn(array $entry): string => $entry['record']->id, $page['records']);
            try {
                $mapped = $this->mapper->mapStagedPage($groups, $resource, $primaryIds, $blocked,
                    $source['system'], $source['workspaceId']);
                if ($resource === 'custom_field_values' && $mapped['batch'] !== null) {
                    // Per-value plan reasons (definition not imported for this instance, changed
                    // source value, different existing value, value the definition rejects) withhold
                    // only that value: map the page again without it, so the rest still applies.
                    $more = array_diff_key($this->import->stagedCustomValueWithholds($spaceId,
                        $mapped['batch']['json'], $source['instanceId']), $blocked['custom_field_values'] ?? []);
                    if ($more !== []) {
                        $valueWithheld += $more;
                        continue;
                    }
                }
                break;
            } catch (DomainException $e) {
                if ($e->getMessage() !== 'invalid_import_size' || count($page['records']) <= 1) throw $e;
                $limit = max(1, intdiv(count($page['records']), 2));
            }
        }
        $mapped['diagnostics'] = array_merge($groupDiagnostics, $mapped['diagnostics']);
        $batch = $mapped['batch'];
        $digest = $evidence['evidenceDigest'];
        // History is offered only with a mapped document; an absent/empty group leaves the hash as before.
        if ($mapped['mapped'] < 1 || $batch === null) $history = [];
        $hashed = ['librefinance.staged-mapping.v1', $digest, $resource, $after,
            $page['nextAfter'], array_column($page['records'], 'sha256'), $batch['sha256'] ?? null,
            $mapped['diagnostics']];
        if ($history !== []) $hashed[] = ['librefinance.staged-history.v1', $history];
        $hash = hash('sha256', json_encode($hashed, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return ['captureId' => $captureId, 'resource' => $resource, 'after' => $after,
            'nextAfter' => $page['nextAfter'], 'verified' => count($page['records']),
            'mapped' => $mapped['mapped'], 'withheld' => count($page['records']) - $mapped['mapped'],
            'diagnostics' => $mapped['diagnostics'], 'mappingHash' => $hash, 'batch' => $batch,
            'evidenceDigest' => $digest, 'cutoffDay' => substr($run['cutoff'], 0, 10),
            'binding' => hash('sha256', json_encode(['librefinance.staged-apply.v1', $spaceId, $hash], JSON_THROW_ON_ERROR)),
            'taxDependencies' => $mapped['taxDependencies'] ?? [],
            'instanceId' => $source['instanceId'], 'history' => $history,
            'sourceSystem' => $source['system'], 'sourceWorkspaceId' => $source['workspaceId'],
            'sourceAttested' => false, 'writes' => false];
    }

    /**
     * Collect only the bounded native dependency group. All primary pages
     * for accounts/items/contacts/tax rules are independent. Categories need
     * their complete ancestor chain; commercial documents need all live
     * child lines, their party and exact referenced tax revisions.
     */
    private function dependencies(int $space, string $capture, string $resource, array $primary, array $coverage, array $run): array {
        $groups = [$resource => $primary];
        $blocked = [];
        $diagnostics = [];
        $history = [];
        if ($resource === 'custom_field_values' && $primary !== []) {
            // A value names its definition by entity kind and key: every captured definition is
            // part of the group (bounded by the native per-kind limit), so the identity is exact.
            if (!array_key_exists('custom_field_definitions', $coverage)) {
                return [$groups, $blocked, $diagnostics, $history];
            }
            $definitions = [];
            $after = 0;
            do {
                $page = $this->staging->read($space, $capture, 'custom_field_definitions', $after, 100);
                array_push($definitions, ...$page['records']);
                $after = $page['nextAfter'];
            } while ($after !== null && count($definitions) <= self::MAX_CUSTOM_DEFINITIONS);
            if (count($definitions) > self::MAX_CUSTOM_DEFINITIONS) {
                foreach ($primary as $entry) {
                    $blocked[$resource][$entry['record']->id] = 'capture_mapping_group_limit';
                }
                return [$groups, $blocked, $diagnostics, $history];
            }
            $groups['custom_field_definitions'] = $definitions;
            return [$groups, $blocked, $diagnostics, $history];
        }
        if ($primary === [] || !in_array($resource, ['categories', 'bills', 'invoices'], true)) {
            return [$groups, $blocked, $diagnostics, $history];
        }
        $entry = $primary[0];
        $id = $entry['record']->id;
        // An archived category is imported inactive and still needs its ancestor chain; an archived document
        // (deleted in the source) is read-only history and still needs its own archived lines and parties.
        if (!isset($entry['record']->fields->layout) || !in_array($entry['record']->state, ['active', 'archived'], true)) {
            return [$groups, $blocked, $diagnostics, $history];
        }
        $documentState = $entry['record']->state;
        $bytes = 0;
        $records = 0;
        $seen = [];
        $add = function (string $kind, array $entry) use (&$groups, &$seen, &$bytes, &$records): void {
            $id = $entry['record']->id;
            if (isset($seen[$kind][$id])) return;
            $bytes += strlen(json_encode($entry['record'], JSON_THROW_ON_ERROR));
            if (++$records > self::GROUP_ROWS || $bytes > self::GROUP_BYTES) {
                throw new DomainException('capture_mapping_group_limit');
            }
            $seen[$kind][$id] = true;
            $groups[$kind][] = $entry;
        };
        $groups = [$resource => []];
        try {
            $add($resource, $entry);
            if ($resource === 'categories') {
                $current = $entry;
                while (true) {
                    $parents = array_values(array_filter($current['record']->references,
                        static fn(object $ref): bool => $ref->resource === 'categories' && $ref->role === 'parent_category'));
                    if ($parents === []) break;
                    if (count($parents) !== 1) throw new DomainException('capture_mapping_parent_ambiguous');
                    $parentId = $parents[0]->id;
                    if (isset($seen['categories'][$parentId])) throw new DomainException('capture_mapping_parent_cycle');
                    if (count($groups['categories']) >= 49) throw new DomainException('capture_mapping_parent_depth');
                    $parent = $this->staging->lookup($space, $capture, 'categories', [$parentId])[$parentId] ?? null;
                    if ($parent === null) throw new DomainException('capture_content_integrity');
                    $add('categories', $parent);
                    $current = $parent;
                }
            } else {
                $lineRes = $resource === 'bills' ? 'bill_lines' : 'invoice_lines';
                $role = $resource === 'bills' ? 'bill' : 'invoice';
                $partyRole = $resource === 'bills' ? 'supplier' : 'customer';
                if (!array_key_exists($lineRes, $coverage) || !array_key_exists('contacts', $coverage)) {
                    throw new DomainException('capture_mapping_dependency_unavailable');
                }
                $groups[$lineRes] = [];
                $parties = [];
                foreach ($entry['record']->references as $ref) {
                    if ($ref->role === $partyRole && $ref->resource === 'contacts') $parties[] = $ref->id;
                }
                foreach ($this->lookupGroup($space, $capture, 'contacts', $parties) as $party) $add('contacts', $party);
                // The document's category and its complete ancestor chain, so the reference validates; categories
                // have their own earlier pages, so only their durable origin mappings are used, never re-created.
                if (array_key_exists('categories', $coverage)) {
                    $groups['categories'] = [];
                    foreach ($entry['record']->references as $ref) {
                        if ($ref->role !== 'category' || $ref->resource !== 'categories') continue;
                        $categoryId = $ref->id;
                        $walk = [];
                        while ($categoryId !== null) {
                            // A chain the categories page withholds (cycle, depth, ambiguous parent) only rejects
                            // the category here: the document is kept without it, never withheld for it.
                            $broken = isset($walk[$categoryId]) ? 'capture_mapping_parent_cycle'
                                : (count($walk) >= 49 ? 'capture_mapping_parent_depth' : null);
                            if ($broken !== null) {
                                $blocked['categories'][$ref->id] = $broken;
                                break;
                            }
                            $walk[$categoryId] = true;
                            if (isset($seen['categories'][$categoryId])) break;
                            $category = $this->staging->lookup($space, $capture, 'categories', [$categoryId])[$categoryId] ?? null;
                            if ($category === null) throw new DomainException('capture_content_integrity');
                            $add('categories', $category);
                            $parents = array_values(array_filter($category['record']->references,
                                static fn(object $r): bool => $r->resource === 'categories' && $r->role === 'parent_category'));
                            if (count($parents) > 1) {
                                $blocked['categories'][$ref->id] = 'capture_mapping_parent_ambiguous';
                                break;
                            }
                            $categoryId = $parents[0]->id ?? null;
                        }
                    }
                }
                $taxIds = [];
                $after = 0;
                $inactive = 0;
                $examined = 0;
                do {
                    // Inactive history also consumes the dependency scan budget.
                    // Never offer an active subset until all children are examined.
                    $page = $this->staging->children($space, $capture, $lineRes, $resource, $id, $after,
                        min(50, self::GROUP_ROWS - $examined));
                    foreach ($page['records'] as $line) {
                        ++$examined;
                        // A document carries only the lines of its own lifecycle: a live document its active
                        // lines, archived history its archived lines (deleted with it in the source).
                        if ($line['record']->state !== $documentState) {
                            ++$inactive;
                            continue;
                        }
                        // Include every child of the same lifecycle. A raw/unqualified child
                        // may name its parent with another role; it must block
                        // the document, not disappear from its line total.
                        $parents = array_values(array_filter($line['record']->references,
                            static fn(object $ref): bool => $ref->type === 'parent'));
                        if (count($parents) !== 1 || $parents[0]->role !== $role
                            || $parents[0]->resource !== $resource || $parents[0]->id !== $id
                            || !isset($line['record']->fields->layout)) {
                            throw new DomainException('capture_mapping_child_unqualified');
                        }
                        if (count($groups[$lineRes]) >= NeutralRecordLayout::MAX_BILL_LINES) {
                            throw new DomainException('capture_mapping_line_limit');
                        }
                        $add($lineRes, $line);
                        foreach ($line['record']->references as $ref) {
                            if ($ref->role === 'tax_rule' && $ref->resource === 'tax_rules') $taxIds[] = $ref->id;
                        }
                    }
                    $after = $page['nextAfter'];
                    if ($after !== null && $examined >= self::GROUP_ROWS) {
                        throw new DomainException('capture_mapping_group_limit');
                    }
                } while ($after !== null);
                if ($inactive > 0) {
                    $diagnostics[] = ['code' => 'capture_inactive_children', 'resource' => $resource,
                        'recordId' => $id, 'field' => $lineRes, 'detail' => (string)$inactive];
                }
                foreach ($this->lookupGroup($space, $capture, 'tax_rules', $taxIds) as $tax) $add('tax_rules', $tax);
                // Archived history is read-only: it never records source payments (see recordHistoricalPayments).
                $history = $documentState === 'archived' ? []
                    : $this->historyGroup($space, $capture, $resource, $entry['record'], $coverage, $run, $diagnostics);
            }
        } catch (DomainException $e) {
            if (!in_array($e->getMessage(), ['capture_mapping_group_limit', 'capture_mapping_parent_ambiguous',
                'capture_mapping_parent_cycle', 'capture_mapping_parent_depth',
                'capture_mapping_child_unqualified', 'capture_mapping_line_limit', 'capture_mapping_dependency_unavailable'], true)
                && !str_starts_with($e->getMessage(), 'capture_mapping_history_')) throw $e;
            $blocked[$resource][$id] = $e->getMessage();
            // Do not offer dependencies of a group that was not completely
            // loaded, even if the truncated group could happen to validate.
            $groups = [$resource => $primary];
            $history = [];
        }
        return [$groups, $blocked, $diagnostics, $history];
    }

    /**
     * Complete, bounded source-payment history group of one mapped document,
     * proven against its own paid amount. Nothing is fabricated: a partial,
     * ambiguous, cross-source, wrong-direction, post-cutoff or unequal group
     * refuses the document; an absent resource or an empty group is reported
     * as a diagnostic and the document migrates without history.
     *
     * @return array{}|array{kind:string,sourceId:string,rows:list<array<string,mixed>>}
     */
    private function historyGroup(int $space, string $capture, string $resource, object $doc,
        array $coverage, array $run, array &$diagnostics): array {
        $id = $doc->id;
        $paid = null;
        $total = null;
        foreach ($doc->money as $m) {
            if ($m->role === 'paid') $paid = $m;
            if ($m->role === 'total') $total = $m;
        }
        if ($paid === null || $total === null || !is_string($paid->minor)
            || preg_match('/^(?:0|[1-9][0-9]{0,18})$/D', $paid->minor) !== 1) {
            // Not a proven document paid amount: the document mapper owns that refusal.
            return [];
        }
        $absent = function (string $detail) use (&$diagnostics, $resource, $id): void {
            $diagnostics[] = ['code' => 'capture_history_absent', 'resource' => $resource,
                'recordId' => $id, 'field' => 'historical_payments', 'detail' => $detail];
        };
        if (!array_key_exists('historical_payments', $coverage)) {
            if ($paid->minor !== '0') $absent('resource_absent');
            return [];
        }
        $role = $resource === 'bills' ? 'bill' : 'invoice';
        $direction = $resource === 'bills' ? 'out' : 'in';
        $workspace = $run['source']['workspaceId'];
        $cutoff = substr($run['cutoff'], 0, 10);
        $rows = [];
        $sum = 0;
        $examined = 0;
        $after = 0;
        do {
            $page = $this->staging->children($space, $capture, 'historical_payments', $resource, $id, $after,
                min(50, self::GROUP_ROWS - $examined));
            foreach ($page['records'] as $child) {
                ++$examined;
                $r = $child['record'];
                if ($r->state !== 'active') continue;
                $f = $r->fields;
                if (($f->layout ?? null) !== NeutralRecordLayout::HISTORICAL_PAYMENT_LAYOUT || $r->kind !== 'settlement'
                    || !is_string($r->id) || ($f->origin_id ?? null) !== $r->id
                    || preg_match('/^[A-Za-z0-9_.:-]{1,80}$/D', $r->id) !== 1) {
                    throw new DomainException('capture_mapping_history_unqualified');
                }
                $date = is_string($f->date ?? null) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $f->date) : false;
                if (!$date || $date->format('Y-m-d') !== $f->date) throw new DomainException('capture_mapping_history_unqualified');
                if ($f->date > $cutoff) throw new DomainException('capture_mapping_history_after_cutoff');
                if (($f->direction ?? null) !== $direction) throw new DomainException('capture_mapping_history_direction');
                $account = null;
                $category = null;
                $documents = 0;
                foreach ($r->references as $ref) {
                    if ($ref->workspaceId !== $workspace) throw new DomainException('capture_mapping_history_cross_source');
                    if ($ref->role === 'account' && $ref->resource === 'accounts' && $ref->type === 'reference' && $account === null) {
                        $account = $ref->id;
                    } elseif ($ref->role === 'category' && $ref->resource === 'categories' && $ref->type === 'reference'
                        && $category === null && is_string($ref->id)) {
                        // Optional cash-basis category of the payment transaction (ledger posting only).
                        $category = $ref->id;
                    } elseif ($ref->role === $role && $ref->resource === $resource && $ref->type === 'reference'
                        && $ref->id === $id && ++$documents === 1) {
                        continue;
                    } else {
                        throw new DomainException('capture_mapping_history_unqualified');
                    }
                }
                if ($account === null || $documents !== 1 || count($r->money) !== 1) {
                    throw new DomainException('capture_mapping_history_unqualified');
                }
                $amount = $r->money[0];
                if ($amount->role !== 'amount' || !is_string($amount->minor)
                    || preg_match('/^[1-9][0-9]{0,12}$/D', $amount->minor) !== 1
                    || (int)$amount->minor > NeutralRecordLayout::MAX_AMOUNT
                    || $amount->currency !== $paid->currency || $amount->scale !== $paid->scale) {
                    throw new DomainException('capture_mapping_history_unqualified');
                }
                if (count($rows) >= InvoiceService::HISTORICAL_PAYMENT_MAX_ROWS) {
                    throw new DomainException('capture_mapping_history_limit');
                }
                $sum += (int)$amount->minor;
                $rows[] = ['sourceId' => $r->id, 'bookingDate' => $f->date, 'direction' => $direction,
                    'amountMinor' => (int)$amount->minor, 'currency' => $amount->currency,
                    'scale' => $amount->scale, 'accountSourceId' => $account, 'categorySourceId' => $category];
            }
            $after = $page['nextAfter'];
            if ($after !== null && $examined >= self::GROUP_ROWS) {
                throw new DomainException('capture_mapping_history_limit');
            }
        } while ($after !== null);
        if ($rows === []) {
            if ($paid->minor !== '0') $absent('no_rows');
            return [];
        }
        if ((string)$sum !== $paid->minor) throw new DomainException('capture_mapping_history_sum');
        usort($rows, static fn(array $a, array $b): int => strcmp($a['sourceId'], $b['sourceId']));
        return ['kind' => $resource === 'bills' ? 'bill' : 'salesInvoice', 'sourceId' => $id, 'rows' => $rows];
    }

    /**
     * Values of a page whose entity has no destination in this verified source namespace.
     * Records the mapper rejects on its own (no layout, unsupported kind) are left to it.
     *
     * @param list<array{record:object}> $entries
     * @return list<string> value record IDs
     */
    private function unresolvedCustomEntities(int $spaceId, array $source, array $entries): array {
        $wanted = [];
        foreach ($entries as $entry) {
            $fields = $entry['record']->fields ?? null;
            $kind = $fields->entity_kind ?? null;
            $entity = $fields->entity_id ?? null;
            if (!isset($fields->layout) || !is_string($kind) || !is_string($entity) || $entity === ''
                || !in_array($kind, ImportService::customEntityKinds(), true)) {
                continue;
            }
            $wanted[$kind][(string)$entry['record']->id] = $entity;
        }
        $unresolved = [];
        foreach ($wanted as $kind => $byValue) {
            $found = $this->import->customEntityTargets($spaceId, $source['system'], $source['workspaceId'],
                $source['instanceId'], (string)$kind, array_values(array_unique($byValue)));
            foreach ($byValue as $valueId => $entity) {
                if (!isset($found[$entity])) {
                    $unresolved[] = (string)$valueId;
                }
            }
        }
        return $unresolved;
    }

    /** Bounded exact lookup; split byte-heavy sets, never turn them into missing references. */
    private function lookupGroup(int $space, string $capture, string $resource, array $ids): iterable {
        foreach (array_chunk(array_values(array_unique($ids)), 100) as $part) {
            try {
                $found = $this->staging->lookup($space, $capture, $resource, $part);
            } catch (DomainException $e) {
                if ($e->getMessage() !== 'capture_lookup_byte_limit' || count($part) < 2) throw $e;
                foreach (array_chunk($part, (int)ceil(count($part) / 2)) as $smaller) {
                    yield from $this->lookupGroup($space, $capture, $resource, $smaller);
                }
                continue;
            }
            if (count($found) !== count($part)) throw new DomainException('capture_content_integrity');
            yield from array_values($found);
        }
    }

    private function confirmedBatch(array $mapping, string $mappingHash): array {
        if (preg_match('/^[a-f0-9]{64}$/D', $mappingHash) !== 1) {
            throw new DomainException('invalid_import_plan_binding');
        }
        if (!hash_equals($mapping['mappingHash'], $mappingHash)) {
            throw new DomainException('import_mapping_stale');
        }
        if ($mapping['batch'] === null) throw new DomainException('capture_page_no_mapping');
        return $mapping['batch'];
    }

    private function present(array $mapping): array {
        $batch = $mapping['batch'];
        unset($mapping['batch'], $mapping['binding'], $mapping['taxDependencies'], $mapping['instanceId'],
            $mapping['history'], $mapping['sourceSystem'], $mapping['sourceWorkspaceId']);
        return $mapping + ['batchSha256' => $batch['sha256'] ?? null, 'applyAuthorized' => false];
    }
}
