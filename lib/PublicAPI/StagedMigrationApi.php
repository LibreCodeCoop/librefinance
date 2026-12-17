<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\PublicAPI;

use OCA\LibreFinance\Service\SourceInstanceBindingService;
use OCA\LibreFinance\Service\StagedImportService;
use OCA\LibreFinance\Service\StagedSnapshotService;

/**
 * Versioned, workspace/actor-scoped contract for native migration source apps.
 *
 * Source providers deliver verified chunks and declared counts. The core owns
 * capture storage, reference verification, source binding, mapping and native
 * writes. No call grants authority to post financial movements or attests
 * source completeness. The existing imports capabilities are required at each
 * operation; the provider cannot supply a different actor.
 */
final class StagedMigrationApi {
    public const CONTRACT_VERSION = 1;
    private const MODULE = 'librefinance_import';

    public function __construct(
        private FinanceApi $finance,
        private StagedSnapshotService $snapshots,
        private SourceInstanceBindingService $bindings,
        private StagedImportService $imports,
    ) {}

    /** Preflight all explicitly selected destinations before opening the source. */
    public function requireCaptureAccess(int $spaceId): void {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'imports.read');
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'imports.apply');
    }

    public function start(int $spaceId, string $system, string $instance, string $company,
        string $cutoff, array $resources, array $unavailable = []): array {
        return $this->snapshots->start($spaceId, $system, $instance, $company, $cutoff, $resources, $unavailable);
    }

    public function append(int $spaceId, string $captureId, int $sequence, array $descriptor, string $bytes): array {
        return $this->snapshots->append($spaceId, $captureId, $sequence, $descriptor, $bytes);
    }

    public function finishCapture(int $spaceId, string $captureId, int $pages, string $chain, array $counts): array {
        return $this->snapshots->finishCapture($spaceId, $captureId, $pages, $chain, $counts);
    }

    public function status(int $spaceId, string $captureId): array {
        return $this->snapshots->status($spaceId, $captureId);
    }

    public function verifyNext(int $spaceId, string $captureId): array {
        return $this->snapshots->verifyNext($spaceId, $captureId);
    }

    /** Retention is required before native apply; it cannot be undone by stage cleanup. */
    public function retain(int $spaceId, string $captureId, string $chain, bool $confirmed): array {
        return $this->snapshots->retain($spaceId, $captureId, $chain, $confirmed);
    }

    public function discardNext(int $spaceId, string $captureId): array {
        return $this->snapshots->discardNext($spaceId, $captureId);
    }

    public function bindingEvidence(int $spaceId, string $captureId): array {
        return $this->bindings->inspectCaptureEvidence($spaceId, $captureId);
    }

    public function confirmBinding(int $spaceId, string $captureId, string $evidenceDigest,
        int $expectedRevision = 0): array {
        return $this->bindings->confirmCapture($spaceId, $captureId, $evidenceDigest, $expectedRevision);
    }

    /**
     * Bounded page-level currency/scale inventory of one verified resource. Read-only:
     * never an aggregate of the capture, never a posting or apply authority. The owner
     * path needs imports.read; the retained audit path needs audit.read.
     */
    public function currencyInventory(int $spaceId, string $captureId, string $resource, int $after = 0,
        string $chain = '', bool $retained = false): array {
        return $this->snapshots->currencyInventory($spaceId, $captureId, $resource, $after, $chain, $retained);
    }

    public function review(int $spaceId, string $captureId, string $resource, int $after = 0): array {
        return $this->imports->review($spaceId, $captureId, $resource, $after);
    }

    public function plan(int $spaceId, string $captureId, string $resource, int $after, string $mappingHash): array {
        return $this->imports->plan($spaceId, $captureId, $resource, $after, $mappingHash);
    }

    public function apply(int $spaceId, string $captureId, string $resource, int $after,
        string $mappingHash, string $planHash, bool $confirmed): array {
        return $this->imports->apply($spaceId, $captureId, $resource, $after, $mappingHash, $planHash, $confirmed);
    }

    /**
     * Staged financial effects: resources `movements` and `transfer_legs` only. The same
     * capabilities, source binding and retention gates as the entity pages; settlements,
     * payments and reconciliations are not available here.
     */
    public function effectsReview(int $spaceId, string $captureId, string $resource, int $after = 0): array {
        return $this->imports->effectsReview($spaceId, $captureId, $resource, $after);
    }

    public function effectsPlan(int $spaceId, string $captureId, string $resource, int $after,
        string $mappingHash): array {
        return $this->imports->effectsPlan($spaceId, $captureId, $resource, $after, $mappingHash);
    }

    public function effectsApply(int $spaceId, string $captureId, string $resource, int $after,
        string $mappingHash, string $effectsHash, bool $confirmed): array {
        return $this->imports->effectsApply($spaceId, $captureId, $resource, $after, $mappingHash,
            $effectsHash, $confirmed);
    }
}
