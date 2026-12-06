<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use LogicException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Serializes account deletion/deactivation with the creation of new references
 * across independently installed finance modules.
 *
 * MUST be invoked inside the SAME DB transaction as the reference INSERT.
 * A conditional UPDATE acquires an exclusive account-row lock on PostgreSQL
 * and MariaDB and a SQLite writer lock. Even an unchanged boolean UPDATE
 * locks the matched row; rowCount is intentionally not used because MySQL
 * may count only changed values. An independent SELECT checks availability.
 *
 * Read-only validation is NOT a substitute for this reservation.
 */
final class AccountReferenceGuard {
    public function __construct(private IDBConnection $db) {}

    /**
     * @param bool $includeInactive lock the row even when inactive (hierarchy
     *        maintenance only; never use for creating posting references)
     */
    public function reserve(int $spaceId, int $accountId, bool $bankOnly = false, bool $includeInactive = false): string {
        if (!$this->db->inTransaction()) {
            throw new LogicException('account_reference_guard_requires_transaction');
        }
        if ($spaceId < 1 || $accountId < 1) {
            throw new DomainException($bankOnly ? 'bank_account_not_found' : 'account_not_found');
        }

        $q = $this->db->getQueryBuilder();
        $q->update('lf_accounts');
        if ($includeInactive) {
            // Same-value write: locks the row without reactivating it.
            $q->set('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT));
        } else {
            $q->set('active', $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL));
        }
        $q->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)));
        if (!$includeInactive) {
            $q->andWhere($q->expr()->eq('active', $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)));
        }
        if ($bankOnly) {
            $q->andWhere($q->expr()->eq('is_bank', $q->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)));
        }
        try {
            $q->executeStatement();
        } catch (\OCP\DB\Exception $e) {
            if (self::isRetryableAccountLock($e)) {
                // SQLite can fail to promote a stale read snapshot to writer
                // while another request deletes this account. Do not retry
                // inside that transaction: abort and let the caller retry.
                throw new DomainException('account_reference_busy', previous: $e);
            }
            throw $e;
        }

        $q = $this->db->getQueryBuilder();
        $q->select('currency', 'active', 'is_bank')->from('lf_accounts')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq('id', $q->createNamedParameter($accountId, IQueryBuilder::PARAM_INT)));
        // SQLite does not support SELECT FOR UPDATE. Its UPDATE above already
        // obtained the only writer lock. PostgreSQL and MySQL/MariaDB must
        // use a current locking read, not a stale repeatable-read snapshot.
        if ($this->db->getDatabaseProvider() !== IDBConnection::PLATFORM_SQLITE) {
            $q->forUpdate();
        }
        try {
            $account = $q->executeQuery()->fetchAssociative();
        } catch (\OCP\DB\Exception $e) {
            // The locking read can wait on a hierarchy edit (e.g. for an inactive row the
            // UPDATE skipped) and time out; same retryable mapping as the UPDATE.
            if (self::isRetryableAccountLock($e)) {
                throw new DomainException('account_reference_busy', previous: $e);
            }
            throw $e;
        }
        if ($account === false || (!$includeInactive && !(bool)$account['active'])
            || ($bankOnly && !(bool)$account['is_bank'])) {
            throw new DomainException($bankOnly ? 'bank_account_not_found' : 'account_not_found');
        }
        return (string)$account['currency'];
    }

    /**
     * Restrict transient handling to recognized locking conditions; do not
     * convert arbitrary SQL errors, missing tables or authorization failures.
     */
    /**
     * Same recognized contention conditions for any database failure, including the
     * raw driver/DBAL exception that COMMIT can propagate instead of an OCP exception.
     * Unrelated errors are never classified as retryable.
     */
    public static function isRetryableLockFailure(\Throwable $e): bool {
        if ($e instanceof \OCP\DB\Exception) {
            return self::isRetryableAccountLock($e);
        }
        if (!($e instanceof \PDOException) && !($e instanceof \Doctrine\DBAL\Exception)) {
            return false;
        }
        for ($p = $e; $p !== null; $p = $p->getPrevious()) {
            $message = $p->getMessage();
            if (str_contains($message, 'SQLSTATE[55P03]') || str_contains($message, 'SQLSTATE[40001]')
                || str_contains($message, 'SQLSTATE[40P01]')) {
                return true;
            }
            if (str_contains($message, 'SQLSTATE[HY000]')
                && (str_contains(strtolower($message), 'database is locked')
                    || str_contains(strtolower($message), 'database is busy'))) {
                return true;
            }
        }
        return false;
    }

    public static function isRetryableAccountLock(\OCP\DB\Exception $e): bool {
        if (in_array($e->getReason(), [
            \OCP\DB\Exception::REASON_DEADLOCK,
            \OCP\DB\Exception::REASON_LOCK_WAIT_TIMEOUT,
        ], true)) {
            return true;
        }
        // PostgreSQL lock_timeout (lock_not_available) is surfaced by DBAL as a
        // generic driver error; recognize only that exact SQLSTATE.
        for ($p = $e; $p !== null; $p = $p->getPrevious()) {
            // 40001 (serialization_failure) is raised at PostgreSQL REPEATABLE READ /
            // SERIALIZABLE when a competing writer committed after the snapshot; the
            // whole transaction was rolled back and a fresh attempt can succeed.
            if (str_contains($p->getMessage(), 'SQLSTATE[55P03]')
                || str_contains($p->getMessage(), 'SQLSTATE[40001]')) {
                return true;
            }
        }
        // SQLite lock upgrade in an existing read transaction is not
        // necessarily classified as retryable by DBAL/Nextcloud.
        // The same SQLSTATE and message checks as for a raw PDO error, over the whole chain.
        for ($p = $e; $p !== null; $p = $p->getPrevious()) {
            $message = strtolower($p->getMessage());
            if (str_contains($message, 'sqlstate[hy000]')
                && (str_contains($message, 'database is locked') || str_contains($message, 'database is busy'))) {
                return true;
            }
        }
        return false;
    }
}
