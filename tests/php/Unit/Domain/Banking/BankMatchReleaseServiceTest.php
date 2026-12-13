<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Banking;

use OCA\LibreFinance\Domain\Banking\BankMatchReleaseService;
use OCA\LibreFinance\Domain\Banking\BankingService;
use PHPUnit\Framework\TestCase;

/**
 * The unit suite runs without Nextcloud's OCP interfaces, so database and
 * authorization behaviour cannot be mocked here. The service contract is pinned
 * on its source; the real database behaviour (authorization, closed period,
 * wrong owner, retry, concurrent release, rematch, unchanged ledger balances)
 * is exercised by tests/integration/domains/banking.php and banking-candidates.php.
 */
final class BankMatchReleaseServiceTest extends TestCase {
    private function source(string $class, string $method): string {
        $reflection = new \ReflectionMethod($class, $method);
        $lines = file((string)$reflection->getFileName());
        $this->assertIsArray($lines);
        return implode('', array_slice($lines, $reflection->getStartLine() - 1,
            $reflection->getEndLine() - $reflection->getStartLine() + 1));
    }

    public function testBothCapabilitiesAndAReasonAreRequiredBeforeAnyTransaction(): void {
        $source = $this->source(BankMatchReleaseService::class, 'release');
        $bank = strpos($source, "'bank.reconcile'");
        $ledger = strpos($source, "'ledger.post'");
        $reason = strpos($source, "'invalid_release_reason'");
        $begin = strpos($source, 'beginTransaction');
        $this->assertNotFalse($bank);
        $this->assertLessThan($ledger, $bank);
        $this->assertLessThan($reason, $ledger);
        $this->assertLessThan($begin, $reason);
        $this->assertStringContainsString("trim(\$reason)", $source);
        $this->assertStringContainsString('MAX_REASON', $source);
    }

    public function testReleaseGoesThroughTheClaimServiceForOnlyTheSelectedReference(): void {
        $source = $this->source(BankMatchReleaseService::class, 'release');
        $this->assertStringContainsString("releaseJournalClaim(\$spaceId, self::MODULE, \$journalId,", $source);
        $this->assertStringContainsString("'bank:' . \$transactionId", $source);
        $this->assertStringContainsString("'journal_claim_not_found'", $source);
        $this->assertStringContainsString("'not_matched'", $source);
    }

    public function testStatementItemReturnsToPendingAndAuditIsAppendOnly(): void {
        $source = $this->source(BankMatchReleaseService::class, 'release');
        $this->assertStringContainsString("createNamedParameter('pending')", $source);
        $this->assertStringContainsString("'lfb_match_releases'", $source);
        $this->assertStringContainsString("'bank_transaction.match_released'", $source);
        $this->assertStringContainsString('REASON_UNIQUE_CONSTRAINT_VIOLATION', $source);
        $this->assertStringContainsString('rollBack', $source);
        $this->assertSame(0, substr_count($source, '->delete('));
    }

    public function testNoLedgerTableIsWritten(): void {
        $source = $this->source(BankMatchReleaseService::class, 'release');
        foreach (['lf_journals', 'lf_postings', 'lf_accounts', 'lf_journal_claims'] as $table) {
            $this->assertStringNotContainsString($table, $source);
        }
        $this->assertSame(1, substr_count($source, '->update('));
    }

    public function testBankingServiceDelegatesToTheReleaseService(): void {
        $source = $this->source(BankingService::class, 'releaseMatch');
        $this->assertStringContainsString('new BankMatchReleaseService(', $source);
        $this->assertStringContainsString('->release($spaceId, $transactionId, $reason, $expectedJournalId)', $source);
    }

    public function testStaleConfirmationOfAnotherJournalIsRejectedBeforeAnyWrite(): void {
        $source = $this->source(BankMatchReleaseService::class, 'release');
        $required = strpos($source, "'expected_journal_required'");
        $begin = strpos($source, 'beginTransaction');
        $compare = strpos($source, '$journalId !== $expectedJournalId');
        $claim = strpos($source, 'releaseJournalClaim');
        $this->assertNotFalse($required);
        $this->assertLessThan($begin, $required);
        $this->assertNotFalse($compare);
        $this->assertLessThan($claim, $compare);
        $this->assertStringContainsString("'matched_journal_id', \$u->createNamedParameter(\$journalId", $source);
    }

    public function testStatementFingerprintIncludesTheAppendOnlyReleaseHistory(): void {
        $source = $this->source(BankingService::class, 'statementReadFingerprint')
            . $this->source(BankingService::class, 'releaseHistoryRow');
        $this->assertStringContainsString("'lfb_match_releases'", $source);
        $this->assertStringContainsString('MAX(r.id)', $source);
        $this->assertStringContainsString("(int)\$released['n']", $source);
    }

    public function testReleaseHistoryBracketsTheMutableAggregates(): void {
        $source = $this->source(BankingService::class, 'statementReadFingerprint');
        $first = strpos($source, '$historyFirst ? $this->releaseHistoryRow(');
        $bank = strpos($source, "->from('lfb_transactions')");
        $postings = strpos($source, "->from('lf_postings')");
        $last = strpos($source, 'if ($released === null)');
        $this->assertNotFalse($first);
        $this->assertNotFalse($bank);
        $this->assertNotFalse($postings);
        $this->assertNotFalse($last);
        // Initial fingerprint: history first. Final fingerprint: history last.
        $this->assertLessThan($bank, $first);
        $this->assertLessThan($postings, $first);
        $this->assertGreaterThan($bank, $last);
        $this->assertGreaterThan($postings, $last);
        $caller = $this->source(BankingService::class, 'statementBalanceDiagnostic');
        $this->assertStringContainsString('$before = $this->statementReadFingerprint($spaceId, $bankAccountId);', $caller);
        $this->assertStringContainsString('$after = $this->statementReadFingerprint($spaceId, $bankAccountId, false);', $caller);
    }
}
