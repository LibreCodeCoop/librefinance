<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use JsonException;
use OCA\LibreFinance\Import\Interchange\BundleValidator;
use OCA\LibreFinance\Import\Source\SourceSystem;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserSession;

/**
 * Workspace-scoped binding of (destination workspace, source system, source company)
 * to a verified source instance (issue #368).
 *
 * lfm_records stores system and company but no instance, so legacy mappings stay
 * instance-unverified. A binding is created only by an explicit confirmation of an
 * authorized actor (imports.apply) tied to the inspected bundle evidence, its digest
 * and the selected source company. It never infers a binding from legacy rows or from
 * a self-asserted label, never rewrites lfm_records, and writes no journal, payment,
 * reconciliation, settlement or production record. The unique key on
 * (space, system, company) makes the insert an atomic compare-and-set.
 */
final class SourceInstanceBindingService {
    private const MODULE = 'librefinance_import';

    public function __construct(
        private FinanceApi $finance,
        private IDBConnection $db,
        private IUserSession $session,
        private StagedSnapshotService $staging,
        private BundleValidator $validator = new BundleValidator(),
    ) {}

    /**
     * @return array{system:string,instanceId:string,evidenceDigest:string,companies:list<string>}
     * @throws DomainException
     */
    public function inspectEvidence(string $bundleJson): array {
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
        try {
            $artifacts = HistoricalRelationshipPreviewService::decodeArtifacts($input['artifacts'] ?? []);
            $this->validator->inspect($input['manifest'], $input['chunks'] ?? [], $artifacts);
            $manifest = json_decode($input['manifest'], true, 32, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw new DomainException('invalid_import_bundle');
        }
        $system = $manifest['source']['system'] ?? null;
        $instance = $manifest['source']['instanceId'] ?? null;
        if (!SourceSystem::valid($system) || !is_string($instance)
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}$/D', $instance) !== 1) {
            throw new DomainException('invalid_import_bundle');
        }
        $companies = [];
        foreach ($manifest['workspaces'] ?? [] as $workspace) {
            $companies[] = (string)$workspace['id'];
        }
        return ['system' => $system, 'instanceId' => $instance,
            'evidenceDigest' => hash('sha256', $input['manifest']), 'companies' => $companies];
    }

    /**
     * Confirm that the inspected bundle's instance owns the selected source-company
     * namespace. A matching repeat is idempotent; a different instance on a bound
     * namespace is a conflict; a stale expected revision is refused.
     *
     * @return array<string,mixed>
     * @throws DomainException
     */
    public function confirm(int $spaceId, string $bundleJson, string $sourceCompanyId,
        string $evidenceDigest, int $expectedRevision = 0): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'imports.apply');
        $this->validateConfirmation($sourceCompanyId, $evidenceDigest, $expectedRevision);
        return $this->confirmEvidence($spaceId, $this->inspectEvidence($bundleJson), $sourceCompanyId,
            $evidenceDigest, $expectedRevision);
    }

    /**
     * A sealed capture supplies immutable evidence without a bundle upload.
     * Confirmation identifies the source instance; it does not attest that
     * the source's declared scope is complete or authorize financial writes.
     */
    public function inspectCaptureEvidence(int $spaceId, string $captureId): array {
        $run = $this->staging->status($spaceId, $captureId);
        if (!in_array($run['state'], ['sealed', 'retained'], true) || $run['verifiedThrough'] !== $run['rowCount']
            || !is_array($run['counts'])) {
            throw new DomainException('capture_state_conflict');
        }
        $source = $run['source'];
        $digest = hash('sha256', json_encode(['librefinance.capture-binding.v1', $spaceId, $captureId,
            $source['system'], $source['instanceId'], $source['workspaceId'], $run['cutoff'],
            $run['chainSha256'], $run['rowCount'], $run['counts'], $run['unavailable']], JSON_THROW_ON_ERROR));
        return ['system' => $source['system'], 'instanceId' => $source['instanceId'],
            'evidenceDigest' => $digest, 'companies' => [$source['workspaceId']],
            'sourceAttested' => false, 'applyAuthorized' => false, 'capture' => $run];
    }

    public function confirmCapture(int $spaceId, string $captureId, string $evidenceDigest,
        int $expectedRevision = 0): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'imports.apply');
        $evidence = $this->inspectCaptureEvidence($spaceId, $captureId);
        return $this->confirmEvidence($spaceId, $evidence, $evidence['companies'][0],
            $evidenceDigest, $expectedRevision);
    }

    private function confirmEvidence(int $spaceId, array $evidence, string $sourceCompanyId,
        string $evidenceDigest, int $expectedRevision): array {
        $this->validateConfirmation($sourceCompanyId, $evidenceDigest, $expectedRevision);
        $actor = $this->session->getUser()?->getUID();
        if ($actor === null || $actor === '') {
            throw new DomainException('authentication_required');
        }
        if (!hash_equals($evidence['evidenceDigest'], $evidenceDigest)) {
            throw new DomainException('source_binding_evidence_mismatch');
        }
        if (!in_array($sourceCompanyId, $evidence['companies'], true)) {
            throw new DomainException('source_binding_company_not_in_evidence');
        }
        $system = $evidence['system'];
        $instance = $evidence['instanceId'];

        $existing = $this->row($spaceId, $system, $sourceCompanyId);
        if ($existing !== null) {
            return $this->resolveExisting($existing, $instance, $expectedRevision);
        }
        if ($expectedRevision !== 0) {
            throw new DomainException('source_binding_stale');
        }
        $now = time();
        $q = $this->db->getQueryBuilder();
        try {
            // The unique (space, system, company) key is the atomic compare-and-set.
            $q->insert('lfm_source_bindings')->values([
                'space_id' => $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
                'source_system' => $q->createNamedParameter($system),
                'source_company_id' => $q->createNamedParameter($sourceCompanyId),
                'instance_id' => $q->createNamedParameter($instance),
                'evidence_digest' => $q->createNamedParameter($evidenceDigest),
                'revision' => $q->createNamedParameter(1, IQueryBuilder::PARAM_INT),
                'confirmed_by' => $q->createNamedParameter($actor),
                'confirmed_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
                'updated_at' => $q->createNamedParameter($now, IQueryBuilder::PARAM_INT),
            ])->executeStatement();
        } catch (DbException $e) {
            if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw $e;
            }
            $winner = $this->row($spaceId, $system, $sourceCompanyId);
            if ($winner === null) {
                throw new DomainException('source_binding_stale', previous: $e);
            }
            // A concurrent competitor won: the same instance is a replay, another is refused.
            return $this->resolveExisting($winner, $instance, $expectedRevision);
        }
        $row = $this->row($spaceId, $system, $sourceCompanyId);
        if ($row === null) {
            throw new DomainException('source_binding_stale');
        }
        return self::present($row, true);
    }

    private function validateConfirmation(string $company, string $digest, int $revision): void {
        if ($revision < 0 || preg_match('/^[0-9a-f]{64}$/D', $digest) !== 1
            || preg_match('/^[A-Za-z0-9_.:-]{1,64}$/D', $company) !== 1) {
            throw new DomainException('invalid_source_binding');
        }
    }

    /**
     * Read the binding of one namespace; null means unknown (never inferred).
     *
     * @return array<string,mixed>|null
     */
    public function get(int $spaceId, string $system, string $sourceCompanyId): ?array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'imports.read');
        $row = $this->row($spaceId, $system, $sourceCompanyId);
        return $row === null ? null : self::present($row, false);
    }

    /**
     * Verified instance per source company of one workspace and system. Companies
     * without a binding are absent: their instance stays unknown.
     *
     * @param list<string> $companyIds
     * @return array<string,string> companyId => verified instance id
     */
    public function verifiedInstances(int $spaceId, string $system, array $companyIds): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'imports.read');
        $out = [];
        foreach (array_chunk(array_values(array_unique($companyIds)), 500) as $part) {
            $q = $this->db->getQueryBuilder();
            $q->select('source_company_id', 'instance_id')->from('lfm_source_bindings')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('source_system', $q->createNamedParameter($system)))
                ->andWhere($q->expr()->in('source_company_id',
                    $q->createNamedParameter($part, IQueryBuilder::PARAM_STR_ARRAY)));
            foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
                $out[(string)$row['source_company_id']] = (string)$row['instance_id'];
            }
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $existing
     * @return array<string,mixed>
     */
    private function resolveExisting(array $existing, string $instance, int $expectedRevision): array {
        if ((string)$existing['instance_id'] !== $instance) {
            throw new DomainException('source_binding_conflict');
        }
        if ($expectedRevision !== 0 && $expectedRevision !== (int)$existing['revision']) {
            throw new DomainException('source_binding_stale');
        }
        return self::present($existing, false);
    }

    /** @return array<string,mixed>|null */
    private function row(int $spaceId, string $system, string $companyId): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from('lfm_source_bindings')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('source_system', $q->createNamedParameter($system)))
            ->andWhere($q->expr()->eq('source_company_id', $q->createNamedParameter($companyId)));
        $row = $q->executeQuery()->fetchAssociative();
        return $row === false ? null : $row;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function present(array $row, bool $created): array {
        return [
            'spaceId' => (int)$row['space_id'],
            'system' => (string)$row['source_system'],
            'sourceCompanyId' => (string)$row['source_company_id'],
            'instanceId' => (string)$row['instance_id'],
            'evidenceDigest' => (string)$row['evidence_digest'],
            'revision' => (int)$row['revision'],
            'confirmedBy' => (string)$row['confirmed_by'],
            'confirmedAt' => (int)$row['confirmed_at'],
            'status' => 'verified',
            'created' => $created,
            'journalCreated' => false,
            'paymentCreated' => false,
            'reconciliationCreated' => false,
            'settlementCreated' => false,
            'recordsRewritten' => false,
        ];
    }
}
