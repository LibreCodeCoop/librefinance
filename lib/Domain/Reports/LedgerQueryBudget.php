<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Reports;

use DomainException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;

/**
 * Admit actual queries, not expiring leases. Database-backed locks remain held
 * on the connection executing the report; SQLite is single-host and uses
 * nonblocking OS file locks in the private data directory.
 */
final class LedgerQueryBudget {
    private const TABLE = 'lf_ledger_budget';
    private const SLOTS = 2;
    private const GLOBAL_SLOTS = 4;
    private const STARTS = 60;

    public function __construct(private IDBConnection $db, private ITimeFactory $clock,
        private IConfig $config) {}

    /** Acquire one lock without waiting. Return a release callback, or null. */
    private function tryLock(string $scope): ?callable {
        $name = hash('sha256', 'librefinance-ledger:' . $this->config->getSystemValueString('instanceid') . ':' . $scope);
        $provider = $this->db->getDatabaseProvider();
        if ($provider === IDBConnection::PLATFORM_POSTGRES) {
            // Transaction-scoped locks also work with transaction poolers.
            $parts = array_values(unpack('N2', hex2bin(substr($name, 0, 16))));
            $signed = static fn(int $n): int => $n > 0x7fffffff ? $n - 0x100000000 : $n;
            $value = $this->db->executeQuery('SELECT pg_try_advisory_xact_lock(CAST(? AS integer), CAST(? AS integer))',
                [$signed($parts[0]), $signed($parts[1])])->fetchOne();
            return in_array($value, [true, 1, '1', 't', 'true'], true) ? static function (): void {} : null;
        }
        if ($provider === IDBConnection::PLATFORM_MYSQL) {
            // GET_LOCK is session-scoped, so keep the primary transaction
            // open until the report and explicit release have both finished.
            $value = $this->db->executeQuery('SELECT GET_LOCK(?, 0)', [$name])->fetchOne();
            if ($value === null || $value === false) {
                throw new \RuntimeException('ledger_lock_unavailable');
            }
            if ((int)$value !== 1) {
                return null;
            }
            return function () use ($name): void {
                if ((int)$this->db->executeQuery('SELECT RELEASE_LOCK(?)', [$name])->fetchOne() !== 1) {
                    throw new \RuntimeException('ledger_lock_release_failed');
                }
            };
        }
        if ($provider !== IDBConnection::PLATFORM_SQLITE) {
            throw new \LogicException('unsupported_ledger_lock_provider');
        }
        $directory = $this->config->getSystemValueString('datadirectory') . '/librefinance-ledger-locks';
        if (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory)) {
            throw new \RuntimeException('ledger_lock_directory_unavailable');
        }
        // Keep the inode even after release: unlinking it would permit a
        // second worker to lock a newly created file while the old one is held.
        $file = @fopen($directory . '/' . $name . '.lock', 'c');
        if ($file === false) {
            throw new \RuntimeException('ledger_lock_file_unavailable');
        }
        if (!flock($file, LOCK_EX | LOCK_NB, $wouldBlock)) {
            fclose($file);
            if (!$wouldBlock) {
                throw new \RuntimeException('ledger_lock_unavailable');
            }
            return null;
        }
        return static function () use ($file): void { fclose($file); };
    }

    /** Called only while the corresponding workspace slot is locked. */
    private function start(int $spaceId, int $slot): bool {
        $window = intdiv($this->clock->getTime(), 60) * 60;
        $q = $this->db->getQueryBuilder();
        $q->select('starts', 'window_start')->from(self::TABLE)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('slot', $q->createNamedParameter($slot, IQueryBuilder::PARAM_INT)));
        $row = $q->executeQuery()->fetchAssociative();
        if ($row === false) {
            $q = $this->db->getQueryBuilder();
            $q->insert(self::TABLE)->values([
                'space_id' => $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT),
                'slot' => $q->createNamedParameter($slot, IQueryBuilder::PARAM_INT),
                'starts' => $q->createNamedParameter(1, IQueryBuilder::PARAM_INT),
                'window_start' => $q->createNamedParameter($window, IQueryBuilder::PARAM_INT),
                'token' => $q->createNamedParameter(''),
                'lease_until' => $q->createNamedParameter(0, IQueryBuilder::PARAM_INT),
            ])->executeStatement();
            return true;
        }
        $starts = (int)$row['window_start'] < $window ? 0 : (int)$row['starts'];
        if ($starts >= self::STARTS) {
            return false;
        }
        $q = $this->db->getQueryBuilder();
        $q->update(self::TABLE)
            ->set('starts', $q->createNamedParameter($starts + 1, IQueryBuilder::PARAM_INT))
            ->set('window_start', $q->createNamedParameter(max($window, (int)$row['window_start']), IQueryBuilder::PARAM_INT))
            // Old lease columns are retained for migration compatibility only.
            ->set('token', $q->createNamedParameter(''))
            ->set('lease_until', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT))
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('slot', $q->createNamedParameter($slot, IQueryBuilder::PARAM_INT)))
            ->executeStatement();
        return true;
    }

    /** @return array<string,mixed> */
    public function run(int $spaceId, callable $operation): array {
        if ($spaceId < 1 || $this->db->inTransaction()) {
            throw new \LogicException('invalid_ledger_budget_context');
        }
        $provider = $this->db->getDatabaseProvider();
        $transaction = $provider !== IDBConnection::PLATFORM_SQLITE;
        $releases = [];
        if ($transaction) {
            // Pin Nextcloud's primary connection for both locks and all report
            // reads. Nextcloud configures READ COMMITTED on this connection.
            $this->db->beginTransaction();
        }
        try {
            $global = false;
            for ($slot = 0; $slot < self::GLOBAL_SLOTS; ++$slot) {
                $release = $this->tryLock('global:' . $slot);
                if ($release !== null) {
                    $releases[] = $release;
                    $global = true;
                    break;
                }
            }
            if (!$global) {
                throw new DomainException('ledger_report_busy');
            }
            for ($slot = 0; $slot < self::SLOTS; ++$slot) {
                $release = $this->tryLock('space:' . $spaceId . ':' . $slot);
                if ($release === null) {
                    continue;
                }
                $releases[] = $release;
                if ($this->start($spaceId, $slot)) {
                    return $operation();
                }
            }
            throw new DomainException('ledger_report_busy');
        } finally {
            // Commit only operational counters. The supplied operation is
            // read-only. A database error may abort the transaction; in that
            // case the connection is closed rather than retaining session locks.
            try {
                if ($transaction) {
                    // Keep the locks through commit: a new worker must see
                    // the committed counter, not read the old start count.
                    $this->db->commit();
                }
                if ($provider === IDBConnection::PLATFORM_MYSQL && $releases !== []) {
                    // Named locks survive commit. Pin the same primary
                    // session for release rather than routing to a replica.
                    $this->db->beginTransaction();
                }
                foreach (array_reverse($releases) as $release) {
                    $release();
                }
                if ($provider === IDBConnection::PLATFORM_MYSQL && $releases !== []) {
                    $this->db->commit();
                }
            } catch (\Throwable $e) {
                if ($transaction) {
                    try {
                        if ($this->db->inTransaction()) {
                            $this->db->rollBack();
                        }
                    } finally {
                        $this->db->close();
                    }
                }
                throw $e;
            }
        }
    }
}
