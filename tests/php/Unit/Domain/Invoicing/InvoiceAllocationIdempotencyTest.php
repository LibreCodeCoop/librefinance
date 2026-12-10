<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Invoicing;

use PHPUnit\Framework\TestCase;

/**
 * Source contract of the idempotent invoice allocation (issue #378). Nextcloud
 * classes are not loadable in the unit suite, so database behavior (replay,
 * conflict, races, unchanged balances) is covered by
 * tests/integration/domains/invoicing.php; this verifies the structural contract.
 */
final class InvoiceAllocationIdempotencyTest extends TestCase {
    private static function source(string $path): string {
        return (string)file_get_contents(dirname(__DIR__, 5) . '/' . $path);
    }

    public function testOperationKeyIsOptionalForLegacyCallers(): void {
        self::assertStringContainsString('int $amountMinor,?string $operationKey=null):array',
            self::source('lib/Domain/Invoicing/InvoiceService.php'));
        self::assertStringContainsString('int $journalId,int $amountMinor,?string $operationKey=null):JSONResponse',
            self::source('lib/Controller/InvoiceController.php'));
    }

    public function testServiceValidatesKeyAfterCapabilityAndResolvesItBeforeStatusChecks(): void {
        $source = self::source('lib/Domain/Invoicing/InvoiceService.php');
        $start = strpos($source, 'public function allocate(');
        $body = substr($source, $start, strpos($source, 'private function historicalPaid') - $start);
        $capability = strpos($body, "requireModuleCapability(\$spaceId, self::MODULE, 'invoice.manage')");
        $key = strpos($body, "'invalid_idempotency_key'");
        $lookup = strpos($body, 'findAllocationByKey($spaceId,$operationKey)');
        $status = strpos($body, "'invoice_not_issued'");
        $overpay = strpos($body, "'invoice_overpayment'");
        self::assertNotFalse($capability);
        self::assertLessThan($key, $capability);
        self::assertLessThan($lookup, $key);
        self::assertLessThan($status, $lookup);
        self::assertLessThan($overpay, $lookup);
        self::assertStringContainsString("'idempotency_conflict'", $body);
        self::assertStringContainsString('REASON_UNIQUE_CONSTRAINT_VIOLATION', $body);
        self::assertStringContainsString("'journal_already_allocated'", $body);
        self::assertStringContainsString('[$invoiceId,$bankAccountId,$journalId,$amountMinor]', $body);
    }

    public function testClosedPeriodRaceReconcilesByKeyAndMissRethrows(): void {
        $source = self::source('lib/Domain/Invoicing/InvoiceService.php');
        $start = strpos($source, 'public function allocate(');
        $body = substr($source, $start, strpos($source, 'private function historicalPaid') - $start);
        $catch = strpos($body, 'catch(\Throwable $e)');
        self::assertNotFalse($catch);
        $tail = substr($body, $catch);
        $list = strpos($tail, "'fiscal_period_closed'");
        $lookup = strpos($tail, 'findAllocationByKey($spaceId,$operationKey)');
        $replay = strpos($tail, 'replayAllocation(');
        $rethrow = strrpos($tail, 'throw $e;');
        self::assertNotFalse($list);
        // Key hit (post-rollback lookup) replays; a miss falls through to the original error.
        self::assertLessThan($lookup, $list);
        self::assertLessThan($replay, $lookup);
        self::assertLessThan($rethrow, $replay);
        // A mismatching payload on a found key is resolved by replayAllocation as idempotency_conflict.
        self::assertStringContainsString("'idempotency_conflict'", $body);
    }

    public function testDeactivatedBankAccountRaceReconcilesByKeyAndKeylessKeepsError(): void {
        $source = self::source('lib/Domain/Invoicing/InvoiceService.php');
        $start = strpos($source, 'public function allocate(');
        $body = substr($source, $start, strpos($source, 'private function historicalPaid') - $start);
        $tail = substr($body, strpos($body, 'catch(\Throwable $e)'));
        $list = strpos($tail, "'bank_account_not_found'");
        $lookup = strpos($tail, 'findAllocationByKey($spaceId,$operationKey)');
        self::assertNotFalse($list);
        self::assertLessThan($lookup, $list);
        // Reconciliation only runs for keyed requests; keyless ones rethrow the original error.
        self::assertStringContainsString('$operationKey!==null&&', $tail);
        self::assertStringContainsString('throw $e;', $tail);
    }

    public function testKeyedBusyRetryUsesTransientClassificationOnly(): void {
        $source = self::source('lib/Domain/Invoicing/InvoiceService.php');
        $start = strpos($source, 'private function allocateAttempt(');
        self::assertNotFalse($start);
        $body = substr($source, $start);
        // Lock-wait timeouts must fail at once; only deadlock/SQLite contention retries.
        self::assertStringContainsString('FiscalPeriodService::isRetryableBusy($e)', $body);
        self::assertStringNotContainsString("&&\$e->getMessage()==='account_reference_busy'){", $body);
        $fiscal = self::source('lib/Service/FiscalPeriodService.php');
        self::assertStringContainsString('REASON_DEADLOCK', $fiscal);
        self::assertStringContainsString("'database is locked'", $fiscal);
    }

    public function testControllerMapsConflictAndReplayStatuses(): void {
        $source = self::source('lib/Controller/InvoiceController.php');
        self::assertStringContainsString("'idempotency_conflict',", $source);
        self::assertStringContainsString("(\$data['replayed']??false)===true", $source);
        self::assertStringContainsString('setStatus(200)', $source);
        self::assertStringContainsString('Http::STATUS_OK|Http::STATUS_CREATED, LibreFinanceInvoiceAllocated', $source);
        self::assertStringContainsString('replayed: bool', self::source('lib/ResponseDefinitions.php'));
    }

    public function testMigrationIsAdditiveAndWorkspaceScoped(): void {
        $source = self::source('lib/Migration/Version004000Date20261210214628.php');
        self::assertStringContainsString("'operation_key', 'string', ['notnull' => false", $source);
        self::assertStringContainsString("'request_hash', 'string', ['notnull' => false", $source);
        self::assertStringContainsString("addUniqueIndex(['space_id', 'operation_key']", $source);
        self::assertStringNotContainsString('dropColumn', $source);
    }
}
