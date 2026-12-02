<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\LibreFinance\Domain\Invoicing;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserSession;

/**
 * Authoritative origin identities of native commercial documents. An identity
 * is the full key (workspace, source namespace, source company, document
 * resource, source record ID). Documents without a row have the explicit
 * status "unknown"; nothing is guessed or backfilled, and documents are never
 * merged or modified.
 */
final class OriginIdentityService {
    private const MODULE = 'librefinance_invoicing';
    private const TABLE = 'lfi_origin_identities';
    private const MAX_ATTEMPTS = 5;

    public function __construct(
        private FinanceApi $finance,
        private IDBConnection $db,
        private IUserSession $session,
    ) {}

    /**
     * Normalize the five-component key. Namespace and resource are
     * case-insensitive identifiers; company and record ID are exact
     * source values (only surrounding whitespace is removed).
     *
     * @return array{sourceNamespace:string,sourceCompany:string,resource:string,sourceRecordId:string}
     */
    public static function normalize(string $sourceNamespace, string $sourceCompany,
        string $resource, string $sourceRecordId): array {
        $namespace = strtolower(trim($sourceNamespace));
        $resource = strtolower(trim($resource));
        $company = trim($sourceCompany);
        $record = trim($sourceRecordId);
        if (!preg_match('~^[a-z0-9][a-z0-9._:-]{0,63}$~D', $namespace)) {
            throw new DomainException('invalid_origin_namespace');
        }
        if (!preg_match('~^[A-Za-z0-9][A-Za-z0-9._:/@+=-]{0,127}$~D', $company)) {
            throw new DomainException('invalid_origin_company');
        }
        if (!preg_match('~^[a-z][a-z0-9_.-]{0,31}$~D', $resource)) {
            throw new DomainException('invalid_origin_resource');
        }
        if (!preg_match('~^[A-Za-z0-9][A-Za-z0-9._:/@+=-]{0,127}$~D', $record)) {
            throw new DomainException('invalid_origin_record');
        }
        return ['sourceNamespace' => $namespace, 'sourceCompany' => $company,
            'resource' => $resource, 'sourceRecordId' => $record];
    }

    /**
     * Record one identity for an authorized native document. Replaying the
     * same mapping is a no-op (replayed=true); mapping the identity to
     * another document, or the document to another identity of the same
     * source namespace and company, is an explicit conflict.
     *
     * @return array<string,mixed>
     */
    public function record(int $spaceId, int $invoiceId, string $sourceNamespace,
        string $sourceCompany, string $resource, string $sourceRecordId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.manage');
        $key = self::normalize($sourceNamespace, $sourceCompany, $resource, $sourceRecordId);
        $uid = $this->uid();
        // Bounded retry: a retryable lock failure (e.g. SQLite busy snapshot
        // when a concurrent identical request committed first) is retried
        // from the winner lookup after rollback; each attempt keeps the
        // identity and audit inserts in one transaction.
        for ($attempt = 1;; ++$attempt) {
            $existing = $this->findByKey($spaceId, $key);
            if ($existing !== null) {
                // The target must belong to this workspace before any
                // replay/conflict outcome is revealed.
                if (!$this->invoiceExists($spaceId, $invoiceId)) {
                    throw new DomainException('invoice_not_found');
                }
                return $this->outcome($existing, $invoiceId);
            }
            try {
                $this->insertOnce($spaceId, $invoiceId, $key, $uid);
                break;
            } catch (\Throwable $e) {
                if ($e instanceof \OCP\DB\Exception) {
                    // Whatever the driver reported (unique violation, busy/locked
                    // snapshot), a concurrent writer may already have committed
                    // this exact key: re-read outside the failed transaction.
                    $winner = $this->findByKey($spaceId, $key);
                    if ($winner !== null) {
                        if (!$this->invoiceExists($spaceId, $invoiceId)) {
                            throw new DomainException('invoice_not_found');
                        }
                        return $this->outcome($winner, $invoiceId);
                    }
                    if ($e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                        // The document already has another identity for this namespace and company.
                        throw new DomainException('origin_identity_conflict', previous: $e);
                    }
                    if ($attempt < self::MAX_ATTEMPTS) {
                        usleep(50000 * $attempt);
                        continue;
                    }
                }
                throw $e;
            }
        }
        $row = $this->findByKey($spaceId, $key);
        if ($row === null) {
            throw new DomainException('origin_identity_not_found');
        }
        return ['replayed' => false, 'identity' => self::present($row)];
    }

    private function invoiceExists(int $spaceId, int $invoiceId): bool {
        $q = $this->db->getQueryBuilder();
        $q->select('id')->from('lfi_invoices')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)));
        return $q->executeQuery()->fetchOne() !== false;
    }

    /**
     * One atomic attempt: identity and audit rows commit together or not at all.
     *
     * @param array{sourceNamespace:string,sourceCompany:string,resource:string,sourceRecordId:string} $key
     */
    private function insertOnce(int $spaceId, int $invoiceId, array $key, string $uid): void {
        $this->db->beginTransaction();
        try {
            $q = $this->db->getQueryBuilder();
            $q->select('id')->from('lfi_invoices')
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('id', $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)));
            if ($q->executeQuery()->fetchOne() === false) {
                throw new DomainException('invoice_not_found');
            }
            $q = $this->db->getQueryBuilder();
            $q->insert(self::TABLE)->values([
                'space_id' => $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
                'source_namespace' => $q->createNamedParameter($key['sourceNamespace']),
                'source_company' => $q->createNamedParameter($key['sourceCompany']),
                'resource' => $q->createNamedParameter($key['resource']),
                'source_record_id' => $q->createNamedParameter($key['sourceRecordId']),
                'invoice_id' => $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT),
                'recorded_by' => $q->createNamedParameter($uid),
                'created_at' => $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
            ])->executeStatement();
            $q = $this->db->getQueryBuilder();
            $q->insert('lfi_audit')->values([
                'space_id' => $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
                'invoice_id' => $q->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT),
                'action' => $q->createNamedParameter('invoice.origin_identity_recorded'),
                'actor_uid' => $q->createNamedParameter($uid),
                'occurred_at' => $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
            ])->executeStatement();
            $this->db->commit();
        } catch (\Throwable $e) {
            try {
                $this->db->rollBack();
            } catch (\Throwable) {
                // The driver already ended the transaction; keep the original failure.
            }
            throw $e;
        }
    }

    /**
     * Exact match by the complete key inside one workspace. A miss and an
     * identity of another workspace are indistinguishable.
     *
     * @return array<string,mixed>
     */
    public function lookup(int $spaceId, string $sourceNamespace, string $sourceCompany,
        string $resource, string $sourceRecordId): array {
        $this->finance->requireModuleCapability($spaceId, self::MODULE, 'invoice.read');
        $key = self::normalize($sourceNamespace, $sourceCompany, $resource, $sourceRecordId);
        $row = $this->findByKey($spaceId, $key);
        if ($row === null) {
            throw new DomainException('origin_identity_not_found');
        }
        return ['status' => 'verified', 'invoiceId' => (int)$row['invoice_id'],
            'identity' => self::present($row)];
    }

    /**
     * Batched origin projection. The caller has already authorized reading
     * the documents of this workspace.
     *
     * @param list<int> $invoiceIds
     * @return array<int,array{status:string,identities:list<array<string,mixed>>}>
     */
    public function originFor(int $spaceId, array $invoiceIds): array {
        $result = [];
        foreach ($invoiceIds as $id) {
            $result[(int)$id] = ['status' => 'unknown', 'identities' => []];
        }
        if ($result === []) {
            return $result;
        }
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::TABLE)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->in('invoice_id',
                $q->createNamedParameter(array_keys($result), IQueryBuilder::PARAM_INT_ARRAY)))
            ->orderBy('id', 'ASC');
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            $id = (int)$row['invoice_id'];
            $result[$id]['status'] = 'verified';
            $result[$id]['identities'][] = self::present($row);
        }
        return $result;
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function outcome(array $row, int $invoiceId): array {
        if ((int)$row['invoice_id'] !== $invoiceId) {
            throw new DomainException('origin_identity_conflict');
        }
        return ['replayed' => true, 'identity' => self::present($row)];
    }

    /** @param array{sourceNamespace:string,sourceCompany:string,resource:string,sourceRecordId:string} $key */
    private function findByKey(int $spaceId, array $key): ?array {
        $q = $this->db->getQueryBuilder();
        $q->select('*')->from(self::TABLE)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('source_namespace', $q->createNamedParameter($key['sourceNamespace'])))
            ->andWhere($q->expr()->eq('source_company', $q->createNamedParameter($key['sourceCompany'])))
            ->andWhere($q->expr()->eq('resource', $q->createNamedParameter($key['resource'])))
            ->andWhere($q->expr()->eq('source_record_id', $q->createNamedParameter($key['sourceRecordId'])));
        return $q->executeQuery()->fetchAssociative() ?: null;
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private static function present(array $row): array {
        return ['id' => (int)$row['id'], 'sourceNamespace' => (string)$row['source_namespace'],
            'sourceCompany' => (string)$row['source_company'], 'resource' => (string)$row['resource'],
            'sourceRecordId' => (string)$row['source_record_id'], 'invoiceId' => (int)$row['invoice_id'],
            'recordedBy' => (string)$row['recorded_by'], 'recordedAt' => (int)$row['created_at']];
    }

    private function uid(): string {
        $uid = $this->session->getUser()?->getUID();
        if (!$uid) {
            throw new DomainException('authentication_required');
        }
        return $uid;
    }
}
