<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Reports;

use DomainException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DatabaseException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * A database-backed workspace budget shared by browsing and exports, including
 * across PHP workers and web nodes. No financial transaction is held open
 * while the report runs. Each of two slots permits 60 starts per minute.
 */
final class LedgerQueryBudget {
    private const TABLE = 'lf_ledger_budget';
    private const SLOTS = 2;
    private const STARTS = 60;
    private const LEASE_SECONDS = 900;

    public function __construct(private IDBConnection $db, private ITimeFactory $clock) {}

    /** @return array{slot:int,token:string} */
    public function acquire(int $spaceId): array {
        $now = $this->clock->getTime();
        $window = intdiv($now, 60) * 60;
        $token = bin2hex(random_bytes(32));
        for ($slot = 0; $slot < self::SLOTS; ++$slot) {
            $q = $this->db->getQueryBuilder();
            // Evaluate starts before changing window_start (MySQL evaluates
            // single-table UPDATE assignments from left to right).
            $startWindow = $q->createNamedParameter($window, IQueryBuilder::PARAM_INT);
            $resetWindow = $q->createNamedParameter($window, IQueryBuilder::PARAM_INT);
            $newWindow = $q->createNamedParameter($window, IQueryBuilder::PARAM_INT);
            $q->update(self::TABLE)
                ->set('starts', $q->createFunction('CASE WHEN window_start < ' . $startWindow . ' THEN 1 ELSE starts + 1 END'))
                ->set('window_start', $q->createFunction('CASE WHEN window_start < ' . $resetWindow . ' THEN ' . $newWindow . ' ELSE window_start END'))
                ->set('token', $q->createNamedParameter($token))
                ->set('lease_until', $q->createNamedParameter($now + self::LEASE_SECONDS, IQueryBuilder::PARAM_INT))
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('slot', $q->createNamedParameter($slot, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->lte('lease_until', $q->createNamedParameter($now, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->orX(
                    $q->expr()->lt('window_start', $q->createNamedParameter($window, IQueryBuilder::PARAM_INT)),
                    $q->expr()->lt('starts', $q->createNamedParameter(self::STARTS, IQueryBuilder::PARAM_INT)),
                ));
            if ($q->executeStatement() === 1) {
                return ['slot' => $slot, 'token' => $token];
            }
            // At most two rows per workspace. Never overwrite an active lease
            // or reset an exhausted budget on a duplicate-key race.
            $q = $this->db->getQueryBuilder();
            $q->select('slot')->from(self::TABLE)
                ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
                ->andWhere($q->expr()->eq('slot', $q->createNamedParameter($slot, IQueryBuilder::PARAM_INT)));
            if ($q->executeQuery()->fetchOne() !== false) {
                continue;
            }
            $q = $this->db->getQueryBuilder();
            $q->insert(self::TABLE)->values([
                'space_id' => $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
                'slot' => $q->createNamedParameter($slot, IQueryBuilder::PARAM_INT),
                'starts' => $q->createNamedParameter(1, IQueryBuilder::PARAM_INT),
                'window_start' => $q->createNamedParameter($window, IQueryBuilder::PARAM_INT),
                'token' => $q->createNamedParameter($token),
                'lease_until' => $q->createNamedParameter($now + self::LEASE_SECONDS, IQueryBuilder::PARAM_INT),
            ]);
            try {
                $q->executeStatement();
                return ['slot' => $slot, 'token' => $token];
            } catch (DatabaseException $e) {
                if ($e->getReason() !== DatabaseException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                    throw $e;
                }
            }
        }
        throw new DomainException('ledger_report_busy');
    }

    /** @param array{slot:int,token:string} $lease */
    public function release(int $spaceId, array $lease): void {
        $q = $this->db->getQueryBuilder();
        $q->update(self::TABLE)
            ->set('token', $q->createNamedParameter(''))
            ->set('lease_until', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('slot', $q->createNamedParameter($lease['slot'], IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('token', $q->createNamedParameter($lease['token'])))
            ->executeStatement();
    }

    /** Do not return results after losing the lease to expiry or recovery. */
    private function assertActive(int $spaceId, array $lease): void {
        $q = $this->db->getQueryBuilder();
        $q->select('slot')->from(self::TABLE)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('slot', $q->createNamedParameter($lease['slot'], IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('token', $q->createNamedParameter($lease['token'])))
            ->andWhere($q->expr()->gt('lease_until', $q->createNamedParameter($this->clock->getTime(), IQueryBuilder::PARAM_INT)));
        if ($q->executeQuery()->fetchOne() === false) {
            throw new DomainException('ledger_report_busy');
        }
    }

    /** @return array<string,mixed> */
    public function run(int $spaceId, callable $operation): array {
        $lease = $this->acquire($spaceId);
        try {
            $result = $operation();
            $this->assertActive($spaceId, $lease);
            return $result;
        } finally {
            $this->release($spaceId, $lease);
        }
    }
}
