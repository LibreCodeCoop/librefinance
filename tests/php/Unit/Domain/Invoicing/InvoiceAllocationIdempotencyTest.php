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

    public function testReplayPathNeverWritesAuditsOrChecksPeriodState(): void {
        $source = self::source('lib/Domain/Invoicing/InvoiceService.php');
        $start = strpos($source, 'private function replayAllocation(');
        $end = strpos($source, 'private function historicalPaid');
        self::assertNotFalse($start);
        $replay = substr($source, $start, $end - $start);
        foreach (['insert(', 'update(', 'claimJournal', '->audit(', 'lockJournalPeriod', 'recordInvoiceAllocation'] as $write) {
            self::assertStringNotContainsString($write, $replay, 'replay must not use ' . $write);
        }
        // The only audit and write happen after the key lookup, status and period checks of a new allocation.
        $body = substr($source, strpos($source, 'private function allocateAttempt('), $start - strpos($source, 'private function allocateAttempt('));
        $lookup = strpos($body, 'findAllocationByKey($spaceId,$operationKey)');
        $period = strpos($body, 'lockJournalPeriod(');
        $audit = strpos($body, "audit(\$spaceId,\$invoiceId,'invoice.allocation_linked')");
        self::assertNotFalse($audit);
        self::assertLessThan($period, $lookup, 'replay is resolved before the period lock and closure checks');
        self::assertLessThan($audit, $period);
        self::assertSame(1, substr_count($body, "'invoice.allocation_linked'"), 'a single audit write exists');
        // The replay branch returns from inside the transaction after commit, before any new write.
        self::assertLessThan($audit, strpos($body, 'return $result;'));
    }

    public function testIntegrationSuiteCoversReplayAfterClosureDeniedCallersAndUnchangedState(): void {
        $suite = self::source('tests/integration/domains/invoicing.php');
        foreach ([
            'keyed replay after period closure returns the original allocation',
            'viewer cannot replay a keyed allocation',
            'revoked member cannot replay a keyed allocation',
            'replay changed no audit row, allocation, version, amount or status',
            'replays inside a closed period changed no audit, allocation, version, amount or status',
            'denied callers changed no audit, allocation, version, amount or status',
        ] as $case) {
            self::assertStringContainsString($case, $suite);
        }
        self::assertStringContainsString("from('lfi_audit')", $suite);
    }

    public function testUpgradeSnapshotChecksKeyColumnsUniqueIndexAndNoBackfill(): void {
        $snapshot = self::source('tests/ci/upgrade-saas-snapshot.php');
        self::assertStringContainsString("['space_id', 'operation_key']", $snapshot);
        self::assertStringContainsString('Invoice allocation column must be nullable', $snapshot);
        self::assertStringContainsString('Upgrade backfilled historical allocation keys or hashes', $snapshot);
        self::assertStringContainsString("'operation_key', 'request_hash'", $snapshot);
    }

    public function testOpenApiPilotRejectsStaleAllocationContract(): void {
        $pilot = self::source('tests/openapi/native-pilot.mjs');
        self::assertStringContainsString('allocation request lacks operationKey', $pilot);
        self::assertStringContainsString('lacks replayed', $pilot);
        self::assertStringContainsString("['200', '201']", $pilot);
    }

    public function testBrowserSpecKeepsPendingKeyRedactsEvidenceAndRenewsAfterEdit(): void {
        $spec = self::source('tests/e2e/invoice-allocation-retry.spec.mjs');
        self::assertStringContainsString("route.abort('connectionreset')", $spec);
        self::assertStringContainsString('expect(keys[1]).toBe(keys[0])', $spec);
        self::assertStringContainsString("key: '[redacted]'", $spec);
        self::assertStringContainsString('expect(keysB[1]).not.toBe(keysB[0])', $spec);
    }

    public function testMigrationIsAdditiveAndWorkspaceScoped(): void {
        $source = self::source('lib/Migration/Version004000Date20261211015322.php');
        self::assertStringContainsString("'operation_key', 'string', ['notnull' => false", $source);
        self::assertStringContainsString("'request_hash', 'string', ['notnull' => false", $source);
        self::assertStringContainsString("addUniqueIndex(['space_id', 'operation_key']", $source);
        self::assertStringNotContainsString('dropColumn', $source);
    }
}
