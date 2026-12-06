<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Service;

use OCA\LibreFinance\Service\AccountReferenceGuard;
use PHPUnit\Framework\TestCase;

/**
 * Pure classification checks for raw driver failures. The unit environment ships no
 * nextcloud/ocp types, so reserve() with a lock-timeout OCP\DB\Exception cannot be
 * exercised here. That case, with normal and unrelated-error controls, lives in
 * tests/integration/account-deletion-race.php (real OCP types, error mapping only).
 */
final class AccountReferenceGuardTest extends TestCase {
    public function testRawDriverClassificationNeedsNoOcpTypes(): void {
        self::assertTrue(AccountReferenceGuard::isRetryableLockFailure(new \PDOException('SQLSTATE[55P03]: lock not available')));
        self::assertTrue(AccountReferenceGuard::isRetryableLockFailure(new \PDOException('SQLSTATE[40001]: serialization failure')));
        self::assertTrue(AccountReferenceGuard::isRetryableLockFailure(new \PDOException('SQLSTATE[HY000]: General error: 5 database is locked')));
        self::assertFalse(AccountReferenceGuard::isRetryableLockFailure(new \PDOException('SQLSTATE[42601]: syntax error')));
        self::assertFalse(AccountReferenceGuard::isRetryableLockFailure(new \RuntimeException('database is locked')));
    }

    public function testRawDeadlockIsRetryableDirectlyAndWrapped(): void {
        self::assertTrue(AccountReferenceGuard::isRetryableLockFailure(new \PDOException('SQLSTATE[40P01]: Deadlock detected')));
        self::assertTrue(AccountReferenceGuard::isRetryableLockFailure(
            new \PDOException('commit failed', 0, new \PDOException('SQLSTATE[40P01]: Deadlock detected'))));
        self::assertFalse(AccountReferenceGuard::isRetryableLockFailure(new \PDOException('SQLSTATE[23505]: unique violation')));
        self::assertFalse(AccountReferenceGuard::isRetryableLockFailure(new \RuntimeException('SQLSTATE[40P01]: Deadlock detected')));
    }
}
