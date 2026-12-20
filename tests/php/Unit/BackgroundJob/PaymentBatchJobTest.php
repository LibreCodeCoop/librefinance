<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\BackgroundJob;

use PHPUnit\Framework\TestCase;

/**
 * The unit environment ships no Nextcloud TimedJob base class, so the job's
 * scheduling contract is asserted on its source; sending, leases and
 * concurrent runs are exercised by the installed integration tests
 * (tests/integration/domains/banking-payment-batches.php).
 */
final class PaymentBatchJobTest extends TestCase {
    private function source(): string {
        $source = file_get_contents(dirname(__DIR__, 3) . '/../lib/BackgroundJob/PaymentBatchJob.php');
        self::assertIsString($source);
        return $source;
    }

    public function testJobIsAMinuteTimedJobThatForbidsParallelRuns(): void {
        $source = $this->source();
        self::assertStringContainsString('extends TimedJob', $source);
        self::assertStringContainsString('public const INTERVAL = 60;', $source);
        self::assertStringContainsString('setAllowParallelRuns(false)', $source);
        self::assertStringContainsString('IJob::TIME_SENSITIVE', $source);
    }

    public function testJobOnlyDelegatesToTheExecutor(): void {
        $source = $this->source();
        self::assertStringContainsString('$this->executor->runDue()', $source);
        foreach (['sendPayment', 'IDBConnection', 'forObligation', 'forInvoice'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $source, $forbidden);
        }
    }

    public function testJobNeverLogsPaymentData(): void {
        $source = $this->source();
        foreach (['destination', 'amount', 'request_key', 'getMessage'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $source, $forbidden);
        }
    }
}
