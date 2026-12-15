<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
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
        'items' => 5, 'tax_rules' => 20, 'bills' => 1, 'invoices' => 1];
    private const GROUP_BYTES = 4194304;
    private const GROUP_ROWS = 250;

    public function __construct(
        private FinanceApi $finance,
        private StagedSnapshotService $staging,
        private SourceInstanceBindingService $bindings,
        private NeutralBundleImportService $mapper,
        private ImportService $import,
    ) {}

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
        return $this->import->stagedApply($spaceId, $batch['json'], $preview['previewHash'],
            $planHash, $mapping['cutoffDay'], $batch['records'], $mapping['binding'], self::stage($mapping));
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
        while (true) {
            $page = $this->staging->read($spaceId, $captureId, $resource, $after, $limit);
            [$groups, $blocked, $groupDiagnostics] = $this->dependencies($spaceId, $captureId, $resource, $page['records'], $run['counts']);
            foreach ($groups as $kind => $entries) {
                if ($kind === 'contacts' || in_array($kind, ['bill_lines', 'invoice_lines'], true) || $entries === []) continue;
                foreach ($this->staging->mappingConflicts($spaceId, $captureId, $kind, $entries) as $conflict) {
                    $blocked[$kind][$conflict] = 'duplicate_destination_key';
                }
            }
            $primaryIds = array_map(static fn(array $entry): string => $entry['record']->id, $page['records']);
            try {
                $mapped = $this->mapper->mapStagedPage($groups, $resource, $primaryIds, $blocked,
                    $source['system'], $source['workspaceId']);
                break;
            } catch (DomainException $e) {
                if ($e->getMessage() !== 'invalid_import_size' || count($page['records']) <= 1) throw $e;
                $limit = max(1, intdiv(count($page['records']), 2));
            }
        }
        $mapped['diagnostics'] = array_merge($groupDiagnostics, $mapped['diagnostics']);
        $batch = $mapped['batch'];
        $digest = $evidence['evidenceDigest'];
        $hash = hash('sha256', json_encode(['librefinance.staged-mapping.v1', $digest, $resource, $after,
            $page['nextAfter'], array_column($page['records'], 'sha256'), $batch['sha256'] ?? null,
            $mapped['diagnostics']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return ['captureId' => $captureId, 'resource' => $resource, 'after' => $after,
            'nextAfter' => $page['nextAfter'], 'verified' => count($page['records']),
            'mapped' => $mapped['mapped'], 'withheld' => count($page['records']) - $mapped['mapped'],
            'diagnostics' => $mapped['diagnostics'], 'mappingHash' => $hash, 'batch' => $batch,
            'evidenceDigest' => $digest, 'cutoffDay' => substr($run['cutoff'], 0, 10),
            'binding' => hash('sha256', json_encode(['librefinance.staged-apply.v1', $spaceId, $hash], JSON_THROW_ON_ERROR)),
            'taxDependencies' => $mapped['taxDependencies'] ?? [],
            'instanceId' => $source['instanceId'],
            'sourceAttested' => false, 'writes' => false];
    }

    /**
     * Collect only the bounded native dependency group. All primary pages
     * for accounts/items/contacts/tax rules are independent. Categories need
     * their complete ancestor chain; commercial documents need all live
     * child lines, their party and exact referenced tax revisions.
     */
    private function dependencies(int $space, string $capture, string $resource, array $primary, array $coverage): array {
        $groups = [$resource => $primary];
        $blocked = [];
        $diagnostics = [];
        if ($primary === [] || !in_array($resource, ['categories', 'bills', 'invoices'], true)) {
            return [$groups, $blocked, $diagnostics];
        }
        $entry = $primary[0];
        $id = $entry['record']->id;
        if (!isset($entry['record']->fields->layout) || $entry['record']->state !== 'active') {
            return [$groups, $blocked, $diagnostics];
        }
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
                        if ($line['record']->state !== 'active') {
                            ++$inactive;
                            continue;
                        }
                        // Include all active children. A raw/unqualified child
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
            }
        } catch (DomainException $e) {
            if (!in_array($e->getMessage(), ['capture_mapping_group_limit', 'capture_mapping_parent_ambiguous',
                'capture_mapping_parent_cycle', 'capture_mapping_parent_depth',
                'capture_mapping_child_unqualified', 'capture_mapping_line_limit', 'capture_mapping_dependency_unavailable'], true)) throw $e;
            $blocked[$resource][$id] = $e->getMessage();
            // Do not offer dependencies of a group that was not completely
            // loaded, even if the truncated group could happen to validate.
            $groups = [$resource => $primary];
        }
        return [$groups, $blocked, $diagnostics];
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
        unset($mapping['batch'], $mapping['binding'], $mapping['taxDependencies'], $mapping['instanceId']);
        return $mapping + ['batchSha256' => $batch['sha256'] ?? null, 'applyAuthorized' => false];
    }
}
