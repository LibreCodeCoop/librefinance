<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;

/**
 * Native incremental application of a sealed capture.
 *
 * One bounded, deterministic page is reviewed and confirmed through ImportService.
 * Source identity binding, capture content, destination, cursor and exact mapping
 * participate in the native plan hash. Retry relies on durable native origin
 * mappings, not an in-memory cursor or a second financial write path.
 *
 * This first supported resource has no cross-page mapping dependencies. Other
 * resources must use the same workflow after their complete dependency and
 * duplicate-key mapping is implemented. This is not a cutover attestation.
 */
final class StagedImportService {
    private const MODULE = 'librefinance_import';
    private const PAGE = 50;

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
        return $this->present($mapping) + ['plan' => $this->import->mappingPlan($spaceId,
            $batch['json'], $mapping['cutoffDay'], 0, '', '', $mapping['binding'])];
    }

    public function apply(int $spaceId, string $captureId, string $resource, int $after,
        string $mappingHash, string $planHash, bool $confirmed): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'imports.apply');
        if (!$confirmed) throw new DomainException('import_confirmation_required');
        if (preg_match('/^[a-f0-9]{64}$/D', $planHash) !== 1) {
            throw new DomainException('invalid_import_plan_binding');
        }
        $mapping = $this->mapping($spaceId, $captureId, $resource, $after);
        $batch = $this->confirmedBatch($mapping, $mappingHash);
        $preview = $this->import->preview($spaceId, $batch['json']);
        // Revalidate the sealed capture and source namespace immediately before
        // entering native application. Discard is not a rollback of writes that
        // have already entered application; it prevents later page reads.
        $evidence = $this->bindings->inspectCaptureEvidence($spaceId, $captureId);
        if (!hash_equals($mapping['evidenceDigest'], $evidence['evidenceDigest'])) {
            throw new DomainException('import_mapping_stale');
        }
        return $this->import->apply($spaceId, $batch['json'], $preview['previewHash'], true,
            $planHash, 0, $mapping['cutoffDay'], $batch['records'], 0, $mapping['binding']);
    }

    private function mapping(int $spaceId, string $captureId, string $resource, int $after): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'imports.read');
        if ($resource !== 'contacts' || $after < 0) {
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
        $page = $this->staging->read($spaceId, $captureId, $resource, $after, self::PAGE);
        $mapped = $this->mapper->mapStagedContactPage($page['records'], $source['system'], $source['workspaceId']);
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
            'sourceAttested' => false, 'writes' => false];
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
        unset($mapping['batch'], $mapping['binding']);
        return $mapping + ['batchSha256' => $batch['sha256'] ?? null, 'applyAuthorized' => false];
    }
}
