<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Reports;

use OCA\LibreFinance\Domain\Reports\AuditInconsistenciesService;
use PHPUnit\Framework\TestCase;

/**
 * Hand-calculated synthetic facts through the pure evaluation. Each applicable
 * check has an independent positive and negative case. Database-backed behavior
 * (403, cross-space isolation, 409) runs in
 * tests/integration/domains/reports-audit-inconsistencies.php.
 */
final class AuditInconsistenciesServiceTest extends TestCase {
    private const READ_ALL = ['category' => true, 'journal' => true, 'fiscal_period' => true,
        'invoice' => true, 'obligation' => true, 'bank_transaction' => true];

    /** @return array<string,mixed> */
    private static function build(array $facts, array $readable = self::READ_ALL): array {
        return AuditInconsistenciesService::build('BRL', 2, $facts, $readable);
    }

    /** @return list<string> */
    private static function codes(array $result, string $check): array {
        $codes = [];
        foreach ($result['findings'] as $finding) {
            if ($finding['check'] === $check) {
                $codes[] = $finding['code'];
            }
        }
        sort($codes);
        return $codes;
    }

    private static function entry(array $result, string $check): array {
        foreach ($result['checks'] as $entry) {
            if ($entry['check'] === $check) {
                return $entry;
            }
        }
        self::fail('check missing: ' . $check);
    }

    private static function invoice(int $id, int $paid = 0, int $total = 1100): array {
        return ['id' => $id, 'kind' => 'invoice', 'status' => 'open', 'subtotal_minor' => 1000,
            'tax_minor' => 100, 'withheld_minor' => 0, 'total_minor' => $total, 'paid_minor' => $paid];
    }

    private static function lines(int $invoiceId, int $total = 1100): array {
        return ['invoice_id' => $invoiceId, 'base' => 1000, 'tax' => 100, 'withheld' => 0, 'total' => $total];
    }

    public function testEveryRequestedCheckIsListedAndUnsupportedOnesNeverLookClean(): void {
        $result = self::build([]);
        self::assertSame(AuditInconsistenciesService::CHECKS, array_column($result['checks'], 'check'));
        foreach (['fiscal_tax_postings' => 'no_tax_posting_policy',
            'bank_statement_balance' => 'no_persisted_statement_balance',
            'member_capital' => 'no_member_capital_source',
            'annual_reserve' => 'no_annual_reserve_source'] as $check => $reason) {
            self::assertSame(['check' => $check, 'status' => 'unsupported', 'reason' => $reason, 'omitted' => 0],
                self::entry($result, $check));
        }
        foreach (['categories', 'documents', 'settlements', 'fiscal_periods', 'bank_lines'] as $check) {
            self::assertSame('checked', self::entry($result, $check)['status']);
        }
        self::assertSame([], $result['findings']);
    }

    // ---- categories -------------------------------------------------------------------------

    public function testCategoriesPositive(): void {
        $result = self::build([
            'categories' => [
                ['id' => 1, 'parent_id' => 9, 'account_id' => null, 'active' => true],
                ['id' => 2, 'parent_id' => 3, 'account_id' => null, 'active' => true],
                ['id' => 3, 'parent_id' => 2, 'account_id' => null, 'active' => true],
                ['id' => 4, 'parent_id' => null, 'account_id' => 77, 'active' => true],
            ],
            'accounts' => [['id' => 5]],
            'journalCategories' => [
                ['id' => 10, 'category_id' => 8, 'category_row' => null],
                ['id' => 11, 'category_id' => 4, 'category_row' => 4],
            ],
        ]);
        $codes = self::codes($result, 'categories');
        foreach (['category_parent_missing', 'category_parent_cycle', 'category_account_missing',
            'journal_category_missing', 'journal_category_inactive'] as $code) {
            self::assertContains($code, $codes);
        }
    }

    public function testCategoriesNegative(): void {
        $result = self::build([
            'categories' => [
                ['id' => 1, 'parent_id' => null, 'account_id' => 5, 'active' => true],
                ['id' => 2, 'parent_id' => 1, 'account_id' => null, 'active' => true],
            ],
            'accounts' => [['id' => 5]],
            'journalCategories' => [],
        ]);
        self::assertSame([], self::codes($result, 'categories'));
        self::assertSame('checked', self::entry($result, 'categories')['status']);
    }

    // ---- documents --------------------------------------------------------------------------

    public function testDocumentTotalsPositiveWithExactDecimalEvidence(): void {
        $result = self::build(['invoices' => [self::invoice(1)], 'invoiceLines' => [self::lines(1, 1000)]]);
        self::assertSame(['document_total_mismatch'], self::codes($result, 'documents'));
        $evidence = $result['findings'][0]['evidence']['amounts'];
        self::assertSame('11.00', $evidence['totalHeader']);
        self::assertSame('10.00', $evidence['totalLines']);
        self::assertSame(['type' => 'invoice', 'id' => 1, 'capability' => 'invoice.read'], $result['findings'][0]['drilldown']);
    }

    public function testDocumentTotalsNegative(): void {
        $result = self::build(['invoices' => [self::invoice(1)], 'invoiceLines' => [self::lines(1)]]);
        self::assertSame([], self::codes($result, 'documents'));
    }

    public function testMissingAndOrphanedJournalsPositive(): void {
        $result = self::build([
            'invoices' => [self::invoice(1)], 'invoiceLines' => [self::lines(1)],
            'allocationJournals' => [['id' => 1, 'invoice_id' => 1, 'journal_id' => 9, 'amount_minor' => 500,
                'journal_row' => null, 'journal_status' => null, 'bank_postings' => 0, 'bank_pos_match' => null, 'bank_neg_match' => null]],
            'claims' => [['journal_id' => 40, 'module_id' => 'librefinance_invoicing', 'reference' => 'invoice:99']],
            'orphanClaims' => [['journal_id' => 41, 'module_id' => 'librefinance_invoicing']],
            'unbalanced' => [['journal_id' => 42, 'total' => 100]],
            'orphanPostings' => [['journal_id' => 43]],
            'emptyJournals' => [['id' => 44]],
        ]);
        $codes = self::codes($result, 'documents');
        foreach (['allocation_journal_missing', 'claim_target_missing', 'claim_journal_missing',
            'journal_unbalanced', 'posting_journal_missing', 'journal_without_postings'] as $code) {
            self::assertContains($code, $codes);
        }
    }

    public function testDocumentJournalsAndClaimsNegative(): void {
        $result = self::build([
            'invoices' => [self::invoice(1, 500)], 'invoiceLines' => [self::lines(1)],
            'allocationJournals' => [['id' => 1, 'invoice_id' => 1, 'journal_id' => 9, 'amount_minor' => 500,
                'journal_row' => 9, 'journal_status' => 'posted', 'bank_postings' => 2, 'bank_pos_match' => 1, 'bank_neg_match' => 0]],
            'claims' => [['journal_id' => 9, 'module_id' => 'librefinance_invoicing', 'reference' => 'invoice:1']],
        ]);
        self::assertSame([], self::codes($result, 'documents'));
    }

    public function testAllocationAmountAgainstBankPostingPositive(): void {
        $result = self::build([
            'invoices' => [self::invoice(1, 500)], 'invoiceLines' => [self::lines(1)],
            'allocationJournals' => [['id' => 1, 'invoice_id' => 1, 'journal_id' => 9, 'amount_minor' => 500,
                'journal_row' => 9, 'journal_status' => 'posted', 'bank_postings' => 2, 'bank_pos_match' => 0, 'bank_neg_match' => 0]],
            'claims' => [['journal_id' => 9, 'module_id' => 'librefinance_invoicing', 'reference' => 'invoice:1']],
        ]);
        self::assertSame(['allocation_amount_mismatch'], self::codes($result, 'documents'));
    }

    // ---- settlements ------------------------------------------------------------------------

    public function testSettlementsPositive(): void {
        $result = self::build([
            'invoices' => [self::invoice(1, 1200), self::invoice(2, 300)],
            'allocations' => [['id' => 1, 'invoice_id' => 1, 'amount_minor' => 1200]],
            'obligations' => [['id' => 5, 'amount_minor' => 1000, 'paid_minor' => 1200],
                ['id' => 6, 'amount_minor' => 1000, 'paid_minor' => 400]],
            'settlements' => [['id' => 1, 'obligation_id' => 6, 'amount_minor' => 500, 'journal_id' => null]],
            'settlementJournals' => [['id' => 1, 'obligation_id' => 6, 'amount_minor' => 500]],
        ]);
        $codes = self::codes($result, 'settlements');
        foreach (['invoice_over_settled', 'invoice_paid_allocation_mismatch', 'obligation_over_settled',
            'obligation_paid_settlement_mismatch', 'settlement_journal_missing'] as $code) {
            self::assertContains($code, $codes);
        }
        $over = array_values(array_filter($result['findings'], static fn(array $f): bool => $f['code'] === 'invoice_over_settled'))[0];
        self::assertSame('12.00', $over['evidence']['amounts']['paid']);
        self::assertSame('11.00', $over['evidence']['amounts']['total']);
    }

    public function testSettlementsNegativeIncludingPartialPayment(): void {
        $result = self::build([
            'invoices' => [self::invoice(1, 500)],
            'allocations' => [['id' => 1, 'invoice_id' => 1, 'amount_minor' => 500]],
            'obligations' => [['id' => 6, 'amount_minor' => 1000, 'paid_minor' => 400]],
            'settlements' => [['id' => 1, 'obligation_id' => 6, 'amount_minor' => 400, 'journal_id' => 7]],
            'claims' => [['journal_id' => 7, 'module_id' => 'librefinance_obligations', 'reference' => 'obligation:6']],
        ]);
        self::assertSame([], self::codes($result, 'settlements'));
    }

    public function testHistoricalPaidBoundsNativeAllocationsOnly(): void {
        $origin = [['invoice_id' => 1, 'obligation_id' => 1, 'source_paid_minor' => 300]];
        $facts = static fn(int $paid, int $alloc, array $extra = []): array => $extra + [
            'invoices' => [self::invoice(1, $paid, 1000)],
            'allocations' => [['id' => 1, 'invoice_id' => 1, 'amount_minor' => $alloc]],
            'billOrigins' => $origin,
        ];
        // Positive control: fully paid, 300 historical + 700 native allocations is valid.
        self::assertNotContains('invoice_over_settled', self::codes(self::build($facts(1000, 700)), 'settlements'));
        // Negative: 800 native allocations exceed the 700 remaining payable amount.
        self::assertContains('invoice_over_settled', self::codes(self::build($facts(800, 800)), 'settlements'));
        // Incomplete origin scan: no historical inference.
        self::assertNotContains('invoice_over_settled', self::codes(
            self::build($facts(800, 800, ['_unavailable' => ['billOrigins' => 'scope_too_large']])), 'settlements'));
    }

    public function testSettlementOverflowMakesTheCheckUnverifiedNotClean(): void {
        $result = self::build([
            'invoices' => [self::invoice(1)],
            'allocations' => [['id' => 1, 'invoice_id' => 1, 'amount_minor' => PHP_INT_MAX],
                ['id' => 2, 'invoice_id' => 1, 'amount_minor' => 1]],
        ]);
        self::assertSame(['check' => 'settlements', 'status' => 'unverified', 'reason' => 'money_overflow', 'omitted' => 0],
            self::entry($result, 'settlements'));
    }

    // ---- fiscal periods ---------------------------------------------------------------------

    public function testFiscalPeriodsPositive(): void {
        $result = self::build([
            'periods' => [
                ['id' => 1, 'starts_on' => '2026-01-01', 'ends_on' => '2026-01-31', 'status' => 'closed', 'closed_at' => null, 'cutoff' => null],
                ['id' => 2, 'starts_on' => '2026-01-15', 'ends_on' => '2026-02-15', 'status' => 'open', 'closed_at' => null, 'cutoff' => null],
                ['id' => 3, 'starts_on' => '2026-05-10', 'ends_on' => '2026-05-01', 'status' => 'open', 'closed_at' => null, 'cutoff' => null],
            ],
            'lateJournals' => [['id' => 30]],
        ]);
        $codes = self::codes($result, 'fiscal_periods');
        foreach (['period_lock_incomplete', 'period_overlap', 'period_range_invalid', 'journal_posted_into_closed_period'] as $code) {
            self::assertContains($code, $codes);
        }
    }

    public function testFiscalPeriodsNegative(): void {
        $result = self::build(['periods' => [
            ['id' => 1, 'starts_on' => '2026-01-01', 'ends_on' => '2026-01-31', 'status' => 'closed',
                'closed_at' => '2026-02-01 10:00:00', 'cutoff' => '2026-01-31'],
            ['id' => 2, 'starts_on' => '2026-02-01', 'ends_on' => '2026-02-28', 'status' => 'open', 'closed_at' => null, 'cutoff' => null],
        ]]);
        self::assertSame([], self::codes($result, 'fiscal_periods'));
    }

    // ---- bank lines -------------------------------------------------------------------------

    private static function line(int $id, string $status, ?int $journal, int $amount = 500, string $date = '2026-01-02',
        string $description = 'synthetic'): array {
        return ['id' => $id, 'bank_account_id' => 1, 'booking_date' => $date, 'amount_minor' => $amount,
            'description' => $description, 'status' => $status, 'matched_journal_id' => $journal];
    }

    public function testBankLinesPositive(): void {
        $result = self::build([
            'bankLines' => [
                self::line(1, 'matched', null),
                self::line(2, 'pending', null, 700, '2026-01-03', 'a'),
                self::line(3, 'pending', null, 900, '2026-01-04', 'dup'),
                self::line(4, 'pending', null, 900, '2026-01-04', 'dup'),
                self::line(5, 'matched', 20),
                self::line(6, 'matched', 21, 800, '2026-01-06', 'x'),
            ],
            'bankMatches' => [
                ['id' => 5, 'journal_row' => 20, 'bank_postings' => 1, 'bank_match' => 0],
                ['id' => 6, 'journal_row' => null, 'bank_postings' => 0, 'bank_match' => null],
            ],
        ]);
        $codes = self::codes($result, 'bank_lines');
        foreach (['bank_line_match_state_mismatch', 'bank_lines_unmatched', 'bank_line_duplicate',
            'bank_line_amount_mismatch', 'bank_line_journal_missing'] as $code) {
            self::assertContains($code, $codes);
        }
        $unmatched = array_values(array_filter($result['findings'], static fn(array $f): bool => $f['code'] === 'bank_lines_unmatched'))[0];
        self::assertSame('3', $unmatched['evidence']['amounts']['unmatchedCount']);
        self::assertSame('25.00', $unmatched['evidence']['amounts']['unmatchedSum']);
    }

    public function testBankLinesNegative(): void {
        $result = self::build([
            'bankLines' => [self::line(5, 'matched', 20), self::line(6, 'matched', 21, 800, '2026-01-06', 'other')],
            'bankMatches' => [
                ['id' => 5, 'journal_row' => 20, 'bank_postings' => 2, 'bank_match' => 1],
                ['id' => 6, 'journal_row' => 21, 'bank_postings' => 1, 'bank_match' => 1],
            ],
            'claims' => [
                ['journal_id' => 20, 'module_id' => 'librefinance_banking', 'reference' => 'bank:5'],
                ['journal_id' => 21, 'module_id' => 'librefinance_banking', 'reference' => 'bank:6'],
            ],
        ]);
        self::assertSame([], self::codes($result, 'bank_lines'));
        self::assertSame('checked', self::entry($result, 'bank_lines')['status']);
    }

    public function testBankLineStatusJournalPairsAreStrict(): void {
        $valid = self::build(['bankLines' => [self::line(1, 'pending', null, 700, '2026-01-03', 'a')]]);
        self::assertNotContains('bank_line_match_state_mismatch', self::codes($valid, 'bank_lines'));
        self::assertContains('bank_lines_unmatched', self::codes($valid, 'bank_lines'));
        foreach ([[2, 'weird', null], [3, 'pending', 20], [4, 'unmatched', null]] as [$id, $status, $journal]) {
            $bad = self::build(['bankLines' => [self::line($id, $status, $journal, 700, '2026-01-03', 'b')]]);
            self::assertContains('bank_line_match_state_mismatch', self::codes($bad, 'bank_lines'), $status);
        }
    }

    // ---- never clean without evidence; permissions; fingerprint ------------------------------

    public function testUnavailableEvidenceIsUnverifiedNotClean(): void {
        $result = self::build(['_unavailable' => ['bankLines' => 'scope_too_large']]);
        self::assertSame(['check' => 'bank_lines', 'status' => 'unverified', 'reason' => 'scope_too_large', 'omitted' => 0],
            self::entry($result, 'bank_lines'));
        $unknown = AuditInconsistenciesService::build('BRL', null, [], self::READ_ALL);
        self::assertSame('unknown_currency_precision', self::entry($unknown, 'documents')['reason']);
    }

    public function testUnreadableEntitiesAreRedactedWithoutLeakingExistenceOrChangingTheFingerprint(): void {
        $hidden = array_merge(self::READ_ALL, ['invoice' => false]);
        $one = self::build(['invoices' => [self::invoice(1, 1200), self::invoice(2, 1300)]], $hidden);
        $none = self::build(['invoices' => []], $hidden);
        self::assertSame([], $one['findings']);
        self::assertSame(['error' => 0, 'warning' => 0, 'info' => 0], $one['summary']);
        self::assertSame('unverified', self::entry($one, 'settlements')['status']);
        self::assertSame('permission_restricted', self::entry($one, 'settlements')['reason']);
        self::assertSame($none['fingerprint'], $one['fingerprint']);
        self::assertStringNotContainsString('1300', json_encode($one, JSON_THROW_ON_ERROR));
    }

    public function testRelatedRecordsTheCallerCannotReadAreRemoved(): void {
        $readable = array_merge(self::READ_ALL, ['category' => false]);
        $result = self::build(['journalCategories' => [['id' => 10, 'category_id' => 4, 'category_row' => 4]]], $readable);
        self::assertSame(['journal_category_inactive'], self::codes($result, 'categories'));
        self::assertSame([], $result['findings'][0]['evidence']['records']);
        self::assertSame('permission_restricted', self::entry($result, 'categories')['reason']);
    }

    public function testFingerprintIsStableAndChangesWithVisibleResult(): void {
        $facts = ['invoices' => [self::invoice(1, 1200)]];
        $a = self::build($facts);
        self::assertSame($a['fingerprint'], self::build($facts)['fingerprint']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $a['fingerprint']);
        self::assertNotSame($a['fingerprint'], self::build(['invoices' => [self::invoice(1, 1100)]])['fingerprint']);
        $ledger = self::build(['ledgerState' => [['n' => 3, 'max_id' => 9]]]);
        self::assertNotSame(self::build([])['fingerprint'], $ledger['fingerprint']);
        self::assertSame(['postedPostings' => '3', 'maxPostingId' => '9'], $ledger['ledger']);
    }

    private static function bankLine(int $id, int $amount, int $account = 1): array {
        return ['id' => $id, 'bank_account_id' => $account, 'booking_date' => '2026-01-0' . $id, 'amount_minor' => $amount,
            'description' => 'd' . $id, 'status' => 'pending', 'matched_journal_id' => null];
    }

    private static function finding(array $result, string $code): array {
        foreach ($result['findings'] as $f) {
            if ($f['code'] === $code) {
                return $f;
            }
        }
        self::fail('finding missing: ' . $code);
    }

    public function testBankUnmatchedOverflowIsStickyPerAccount(): void {
        $result = self::build(['bankLines' => [self::bankLine(1, PHP_INT_MAX), self::bankLine(2, 1),
            self::bankLine(3, 5), self::bankLine(4, 7, 2)]]);
        self::assertSame(['check' => 'bank_lines', 'status' => 'unverified', 'reason' => 'money_overflow', 'omitted' => 0],
            self::entry($result, 'bank_lines'));
        $byAccount = [];
        foreach ($result['findings'] as $f) {
            if ($f['code'] === 'bank_lines_unmatched') {
                $byAccount[$f['evidence']['amounts']['bankAccountId']] = $f['evidence']['amounts'];
            }
        }
        self::assertSame('3', $byAccount['1']['unmatchedCount']);
        self::assertArrayNotHasKey('unmatchedSum', $byAccount['1']);
        self::assertSame('0.07', $byAccount['2']['unmatchedSum']);
    }

    public function testBankUnmatchedWithoutOverflowStaysChecked(): void {
        $result = self::build(['bankLines' => [self::bankLine(1, 10), self::bankLine(2, 20), self::bankLine(3, 5)]]);
        self::assertSame('checked', self::entry($result, 'bank_lines')['status']);
        self::assertSame('0.35', self::finding($result, 'bank_lines_unmatched')['evidence']['amounts']['unmatchedSum']);
    }

    public function testTruncatedBankScanNeverPublishesPartialTotalsAsExact(): void {
        $facts = ['bankLines' => [self::bankLine(1, 10), self::bankLine(2, 20), self::bankLine(3, 5)],
            '_unavailable' => ['bankLines' => 'scope_too_large']];
        $result = self::build($facts);
        self::assertSame('unverified', self::entry($result, 'bank_lines')['status']);
        $amounts = self::finding($result, 'bank_lines_unmatched')['evidence']['amounts'];
        self::assertArrayNotHasKey('unmatchedSum', $amounts);
        self::assertArrayNotHasKey('unmatchedCount', $amounts);
        // Control: a complete scan keeps the exact totals.
        unset($facts['_unavailable']);
        $exact = self::finding(self::build($facts), 'bank_lines_unmatched')['evidence']['amounts'];
        self::assertSame('0.35', $exact['unmatchedSum']);
        self::assertSame('3', $exact['unmatchedCount']);
    }

    public function testNestedFiscalPeriodOverlapsAreAllReported(): void {
        $p = static fn(int $id, string $s, string $e): array => ['id' => $id, 'starts_on' => $s, 'ends_on' => $e,
            'status' => 'open', 'closed_at' => null, 'cutoff' => null];
        $result = self::build(['periods' => [$p(1, '2026-01-01', '2026-01-31'), $p(2, '2026-01-05', '2026-01-10'),
            $p(3, '2026-01-15', '2026-01-20')]]);
        $ids = [];
        foreach ($result['findings'] as $f) {
            if ($f['code'] === 'period_overlap') {
                $ids[] = $f['entity']['id'];
            }
        }
        self::assertSame([2, 3], $ids);
        $touching = self::build(['periods' => [$p(1, '2026-01-01', '2026-01-10'), $p(2, '2026-01-10', '2026-01-20')]]);
        self::assertSame(['period_overlap'], self::codes($touching, 'fiscal_periods'));
        $clean = self::build(['periods' => [$p(1, '2026-01-01', '2026-01-10'), $p(2, '2026-01-11', '2026-01-20'),
            $p(3, '2026-01-21', '2026-01-31')]]);
        self::assertSame([], self::codes($clean, 'fiscal_periods'));
    }

    public function testClaimTargetMissingDependsOnReadableTargetType(): void {
        $claim = ['journal_id' => 7, 'module_id' => 'librefinance_invoicing', 'reference' => 'invoice:99'];
        $hidden = array_merge(self::READ_ALL, ['invoice' => false]);
        self::assertNotContains('claim_target_missing', self::codes(self::build(['claims' => [$claim]], $hidden), 'documents'));
        // The target existing or not must be indistinguishable to a caller who cannot read it.
        $present = ['claims' => [$claim], 'invoices' => [self::invoice(99, 0, 1100)], 'invoiceLines' => [self::lines(99)]];
        self::assertSame(self::build(['claims' => [$claim]], $hidden)['fingerprint'],
            self::build($present, $hidden)['fingerprint']);
        self::assertContains('claim_target_missing', self::codes(self::build(['claims' => [$claim]]), 'documents'));
    }

    public function testHiddenObligationAndBankScopeDoNotAffectDocumentsStatusOrFingerprint(): void {
        $readable = array_merge(self::READ_ALL, ['obligation' => false, 'bank_transaction' => false]);
        $plain = self::build([], $readable);
        $facts = ['_unavailable' => ['bankLines' => 'scope_too_large', 'obligations' => 'scope_too_large']];
        $flagged = self::build($facts, $readable);
        // Unreadable claim targets mean part of the evidence was never examined: never clean.
        self::assertSame('unverified', self::entry($flagged, 'documents')['status']);
        self::assertSame('permission_restricted', self::entry($flagged, 'documents')['reason']);
        self::assertSame($plain['fingerprint'], $flagged['fingerprint']);
        self::assertSame('unverified', self::entry(self::build(['_unavailable' => ['bankLines' => 'scope_too_large']]),
            'documents')['status']);
    }

    public function testInvoiceLinesUnavailableDoesNotInventMissingLines(): void {
        $facts = ['invoices' => [self::invoice(1)], 'invoiceLines' => [],
            '_unavailable' => ['invoiceLines' => 'money_overflow']];
        self::assertNotContains('document_lines_missing', self::codes(self::build($facts), 'documents'));
        unset($facts['_unavailable']);
        self::assertSame(['document_lines_missing'], self::codes(self::build($facts), 'documents'));
        $mismatch = ['invoices' => [self::invoice(1)], 'invoiceLines' => [self::lines(1, 999)],
            '_unavailable' => ['invoiceLines' => 'scope_too_large']];
        self::assertContains('document_total_mismatch', self::codes(self::build($mismatch), 'documents'));
    }

    public function testInvoiceBackedSettlementAcceptsInvoicingClaim(): void {
        $base = ['obligations' => [['id' => 5, 'amount_minor' => 1000, 'paid_minor' => 200]],
            'settlements' => [['id' => 1, 'obligation_id' => 5, 'amount_minor' => 200, 'journal_id' => 9,
                'operation_key' => 'invoice:5:journal:9']]];
        $ok = $base + ['claims' => [['journal_id' => 9, 'module_id' => 'librefinance_invoicing', 'reference' => 'invoice:5']]];
        self::assertNotContains('settlement_claim_missing', self::codes(self::build($ok), 'settlements'));
        self::assertContains('settlement_claim_missing', self::codes(self::build($base), 'settlements'));
        $other = $base + ['claims' => [['journal_id' => 9, 'module_id' => 'librefinance_invoicing', 'reference' => 'invoice:6']]];
        self::assertContains('settlement_claim_missing', self::codes(self::build($other), 'settlements'));
        $standalone = ['obligations' => $base['obligations'],
            'settlements' => [['id' => 1, 'obligation_id' => 5, 'amount_minor' => 200, 'journal_id' => 9]],
            'claims' => $ok['claims']];
        self::assertContains('settlement_claim_missing', self::codes(self::build($standalone), 'settlements'));
    }

    public function testHistoricalPaidBaselineIsAcceptedOnlyWhenItMatchesTheLinkedInvoice(): void {
        $facts = static fn(int $obligationPaid): array => [
            'invoices' => [self::invoice(5, 500, 1000)],
            'allocations' => [['id' => 1, 'invoice_id' => 5, 'amount_minor' => 200]],
            'obligations' => [['id' => 5, 'amount_minor' => 1000, 'paid_minor' => $obligationPaid]],
            'settlements' => [['id' => 1, 'obligation_id' => 5, 'amount_minor' => 200, 'journal_id' => 9,
                'operation_key' => 'invoice:5:journal:9']],
            'claims' => [['journal_id' => 9, 'module_id' => 'librefinance_invoicing', 'reference' => 'invoice:5']],
        ];
        self::assertNotContains('obligation_paid_settlement_mismatch', self::codes(self::build($facts(500)), 'settlements'));
        self::assertContains('obligation_paid_settlement_mismatch', self::codes(self::build($facts(600)), 'settlements'));
    }

    public function testUnprovableHistoricalGapIsAWarningNeverAnError(): void {
        $facts = static fn(array $link, int $paid): array => [
            'invoices' => [self::invoice(5, 0, 1000)],
            'invoiceLinks' => $link,
            'obligations' => [['id' => 5, 'amount_minor' => 1000, 'paid_minor' => $paid]],
            'settlements' => [['id' => 1, 'obligation_id' => 5, 'amount_minor' => 200, 'journal_id' => 9]],
        ];
        $link = [['invoice_id' => 5, 'obligation_id' => 5]];
        foreach ([[], $link] as $l) {
            $codes = self::codes(self::build($facts($l, 500)), 'settlements');
            self::assertNotContains('obligation_paid_settlement_mismatch', $codes);
            self::assertContains('obligation_paid_without_settlements', $codes);
        }
        // Controls: paid below settled is provably wrong; paid equal to settled is clean.
        self::assertContains('obligation_paid_settlement_mismatch', self::codes(self::build($facts([], 100)), 'settlements'));
        $equal = self::codes(self::build($facts([], 200)), 'settlements');
        self::assertNotContains('obligation_paid_settlement_mismatch', $equal);
        self::assertNotContains('obligation_paid_without_settlements', $equal);
    }

    public function testRecordedHistoricalPaidPlusNativeSettlementsMustEqualObligationPaid(): void {
        $facts = static fn(int $paid, int $settled, array $origins): array => [
            'invoices' => [self::invoice(5, 0, 1000)],
            'invoiceLinks' => [['invoice_id' => 5, 'obligation_id' => 5]],
            'billOrigins' => $origins,
            'obligations' => [['id' => 5, 'amount_minor' => 1000, 'paid_minor' => $paid]],
            'settlements' => $settled > 0
                ? [['id' => 1, 'obligation_id' => 5, 'amount_minor' => $settled, 'journal_id' => 9]] : [],
        ];
        $origin = [['invoice_id' => 5, 'obligation_id' => 5, 'source_paid_minor' => 300]];
        $codes = static fn(array $f): array => array_values(array_filter(self::codes(self::build($f), 'settlements'),
            static fn(string $c): bool => str_starts_with($c, 'obligation_paid')));
        // 300 historical + 200 native = 500: clean; 600 is an error.
        self::assertSame([], $codes($facts(500, 200, $origin)));
        self::assertContains('obligation_paid_settlement_mismatch', $codes($facts(600, 200, $origin)));
        // Historical paid only, no settlements: clean at 300, error otherwise.
        self::assertSame([], $codes($facts(300, 0, $origin)));
        self::assertContains('obligation_paid_settlement_mismatch', $codes($facts(400, 0, $origin)));
        // Controls: no origin keeps the existing comparison.
        self::assertSame([], $codes($facts(200, 200, [])));
        self::assertContains('obligation_paid_settlement_mismatch', $codes($facts(100, 200, [])));
        self::assertContains('obligation_paid_without_settlements', $codes($facts(300, 0, [])));
        // Unavailable origin evidence is unverified, never an error nor clean.
        $unknown = $facts(600, 200, []) + ['_unavailable' => ['billOrigins' => 'scope_too_large']];
        self::assertSame([], array_values(array_filter(self::codes(self::build($unknown), 'settlements'),
            static fn(string $c): bool => str_starts_with($c, 'obligation_paid'))));
        self::assertSame('unverified', self::entry(self::build($unknown), 'settlements')['status']);
        // Hidden invoice: the origin is hidden state, so 500 and 600 are indistinguishable.
        $hidden = array_merge(self::READ_ALL, ['invoice' => false]);
        self::assertSame(self::build($facts(500, 200, $origin), $hidden)['fingerprint'],
            self::build($facts(600, 200, $origin), $hidden)['fingerprint']);
    }

    public function testOffsettingBankLegsAndExtremeAmountsDoNotAbortOrFalselyMismatch(): void {
        $alloc = static fn(int $amount, int $pos, int $neg): array => [
            'invoices' => [self::invoice(1, 0, 1000)],
            'invoiceLines' => [self::lines(1)],
            'allocationJournals' => [['id' => 1, 'invoice_id' => 1, 'journal_id' => 9, 'amount_minor' => $amount,
                'journal_row' => 9, 'journal_status' => 'posted', 'bank_postings' => 2,
                'bank_pos_match' => $pos, 'bank_neg_match' => $neg]],
            'claims' => [['journal_id' => 9, 'module_id' => 'librefinance_invoicing', 'reference' => 'invoice:1']],
        ];
        // +100 and -30 legs with allocation 100: the exact posting exists, so no mismatch.
        self::assertNotContains('allocation_amount_mismatch', self::codes(self::build($alloc(100, 1, 0)), 'documents'));
        // Control: no exact posting.
        self::assertContains('allocation_amount_mismatch', self::codes(self::build($alloc(100, 0, 0)), 'documents'));
        // Extreme amount: the report is returned without throwing.
        self::assertArrayHasKey('fingerprint', self::build($alloc(PHP_INT_MIN, 0, 0)));
        $line = static fn(int $match): array => [
            'bankLines' => [self::line(5, 'matched', 20)],
            'bankMatches' => [['id' => 5, 'journal_row' => 20, 'bank_postings' => 2, 'bank_match' => $match]],
            'claims' => [['journal_id' => 20, 'module_id' => 'librefinance_banking', 'reference' => 'bank:5']],
        ];
        self::assertNotContains('bank_line_amount_mismatch', self::codes(self::build($line(1)), 'bank_lines'));
        self::assertContains('bank_line_amount_mismatch', self::codes(self::build($line(0)), 'bank_lines'));
    }

    public function testDocumentsUnverifiedWhenClaimTargetTypesAreUnreadable(): void {
        $facts = ['claims' => [['journal_id' => 9, 'module_id' => 'librefinance_obligations', 'reference' => 'obligation:77']],
            'obligations' => [], 'claimsJournal' => []];
        $hidden = array_merge(self::READ_ALL, ['obligation' => false]);
        $result = self::build($facts, $hidden);
        self::assertSame('unverified', self::entry($result, 'documents')['status']);
        self::assertNotContains('claim_target_missing', self::codes($result, 'documents'));
        self::assertContains('claim_target_missing', self::codes(self::build($facts), 'documents'));
    }

    public function testHiddenInvoiceNeverCreatesOrSuppressesAnObligationFinding(): void {
        $facts = static fn(int $invoicePaid): array => [
            'invoices' => [self::invoice(5, $invoicePaid, 1000)],
            'invoiceLinks' => [['invoice_id' => 5, 'obligation_id' => 5]],
            'allocations' => [['id' => 1, 'invoice_id' => 5, 'amount_minor' => 200]],
            'obligations' => [['id' => 5, 'amount_minor' => 1000, 'paid_minor' => 500]],
            'settlements' => [['id' => 1, 'obligation_id' => 5, 'amount_minor' => 200, 'journal_id' => 9,
                'operation_key' => 'invoice:5:journal:9']],
            'claims' => [['journal_id' => 9, 'module_id' => 'librefinance_invoicing', 'reference' => 'invoice:5']],
        ];
        // Control: with invoice readable the allowance depends on the invoice, as before.
        self::assertNotContains('obligation_paid_settlement_mismatch', self::codes(self::build($facts(500)), 'settlements'));
        self::assertContains('obligation_paid_without_settlements', self::codes(self::build($facts(600)), 'settlements'));
        self::assertNotContains('obligation_paid_without_settlements', self::codes(self::build($facts(500)), 'settlements'));
        $hidden = array_merge(self::READ_ALL, ['invoice' => false]);
        $a = self::build($facts(500), $hidden);
        $b = self::build($facts(600), $hidden);
        self::assertSame($a['fingerprint'], $b['fingerprint']);
        self::assertSame($a['summary'], $b['summary']);
        self::assertSame(self::codes($a, 'settlements'), self::codes($b, 'settlements'));
    }

    public function testHiddenInvoiceLinkPresenceIsIndistinguishableForLinkedAndUnlinkedObligations(): void {
        $facts = static fn(bool $linked): array => [
            'invoices' => $linked ? [self::invoice(5, 500, 1000)] : [],
            'invoiceLinks' => $linked ? [['invoice_id' => 5, 'obligation_id' => 5]] : [],
            'obligations' => [['id' => 5, 'amount_minor' => 1000, 'paid_minor' => 500]],
            'settlements' => [['id' => 1, 'obligation_id' => 5, 'amount_minor' => 200, 'journal_id' => 9,
                'operation_key' => 'obligation:5:journal:9']],
            'claims' => [['journal_id' => 9, 'module_id' => 'librefinance_obligations', 'reference' => 'obligation:5']],
        ];
        $hidden = array_merge(self::READ_ALL, ['invoice' => false]);
        $a = self::build($facts(true), $hidden);
        $b = self::build($facts(false), $hidden);
        self::assertSame(self::codes($a, 'settlements'), self::codes($b, 'settlements'));
        self::assertNotContains('obligation_paid_without_settlements', self::codes($b, 'settlements'));
        self::assertSame($a['summary'], $b['summary']);
        self::assertSame($a['fingerprint'], $b['fingerprint']);
    }

    public function testTruncatedAllocationsNeverInflateTheObligationBaseline(): void {
        $facts = [
            'invoices' => [self::invoice(1, 200, 1000)],
            'invoiceLinks' => [['invoice_id' => 1, 'obligation_id' => 1]],
            'allocations' => [['id' => 1, 'invoice_id' => 1, 'amount_minor' => 100]],
            'obligations' => [['id' => 1, 'amount_minor' => 1000, 'paid_minor' => 500]],
            'settlements' => [['id' => 1, 'obligation_id' => 1, 'amount_minor' => 200, 'journal_id' => 9]],
        ];
        $truncated = $facts + ['_unavailable' => ['allocations' => 'scope_too_large']];
        $codes = self::codes(self::build($truncated), 'settlements');
        self::assertNotContains('obligation_paid_without_settlements', $codes);
        self::assertNotContains('obligation_paid_settlement_mismatch', $codes);
        self::assertSame('unverified', self::entry(self::build($truncated), 'settlements')['status']);
        // Overflow is equally incomplete: no partial allocation sum may become a zero baseline.
        $overflow = array_merge($facts, ['allocations' => [
            ['id' => 1, 'invoice_id' => 1, 'amount_minor' => PHP_INT_MAX],
            ['id' => 2, 'invoice_id' => 1, 'amount_minor' => 1],
        ]]);
        $overflowCodes = self::codes(self::build($overflow), 'settlements');
        self::assertNotContains('obligation_paid_without_settlements', $overflowCodes);
        self::assertNotContains('obligation_paid_settlement_mismatch', $overflowCodes);
        // Native settlements greater than recorded paid remain independently provable.
        $underpaid = array_merge($truncated, ['obligations' => [
            ['id' => 1, 'amount_minor' => 1000, 'paid_minor' => 100],
        ]]);
        self::assertContains('obligation_paid_settlement_mismatch', self::codes(self::build($underpaid), 'settlements'));
        // Control: complete allocations keep the baseline-based error.
        self::assertContains('obligation_paid_settlement_mismatch', self::codes(self::build($facts), 'settlements'));
    }

    public function testTruncatedInvoicesNeverProduceBaselineDependentWarning(): void {
        $facts = [
            'invoices' => [],
            'invoiceLinks' => [['invoice_id' => 7, 'obligation_id' => 1]],
            'allocations' => [],
            'obligations' => [['id' => 1, 'amount_minor' => 1000, 'paid_minor' => 500]],
            'settlements' => [['id' => 1, 'obligation_id' => 1, 'amount_minor' => 200, 'journal_id' => 9]],
        ];
        $truncated = $facts + ['_unavailable' => ['invoices' => 'scope_too_large']];
        self::assertNotContains('obligation_paid_without_settlements', self::codes(self::build($truncated), 'settlements'));
        // Control: invoice present and complete, gap equals baseline: no finding.
        $complete = array_merge($facts, ['invoices' => [self::invoice(7, 300, 1000)]]);
        self::assertNotContains('obligation_paid_without_settlements', self::codes(self::build($complete), 'settlements'));
        // Control: genuinely unexplained gap still warns.
        $unexplained = array_merge($complete, ['invoices' => [self::invoice(7, 0, 1000)]]);
        self::assertContains('obligation_paid_without_settlements', self::codes(self::build($unexplained), 'settlements'));
    }

    public function testDanglingInvoiceLinkIsNeverReportedClean(): void {
        $facts = [
            'invoices' => [],
            'invoiceLinks' => [['invoice_id' => 99, 'obligation_id' => 1]],
            'allocations' => [],
            'obligations' => [['id' => 1, 'amount_minor' => 500, 'paid_minor' => 500]],
            'settlements' => [['id' => 1, 'obligation_id' => 1, 'amount_minor' => 200, 'journal_id' => 9]],
        ];
        $entry = self::entry(self::build($facts), 'settlements');
        self::assertSame('unverified', $entry['status']);
        self::assertSame('dangling_invoice_link', $entry['reason']);
        // Control: invoice 99 present with gap 300 keeps the check clean.
        $complete = array_merge($facts, ['invoices' => [self::invoice(99, 300, 1000)]]);
        self::assertSame('checked', self::entry(self::build($complete), 'settlements')['status']);
    }

    public function testPaidBelowNativeSettlementsIsReportedEvenWithHiddenInvoice(): void {
        $facts = static fn(int $paid): array => [
            'invoices' => [self::invoice(1, 0, 1000)],
            'invoiceLinks' => [['invoice_id' => 1, 'obligation_id' => 1]],
            'obligations' => [['id' => 1, 'amount_minor' => 1000, 'paid_minor' => $paid]],
            'settlements' => [['id' => 1, 'obligation_id' => 1, 'amount_minor' => 200, 'journal_id' => 9]],
        ];
        $hidden = array_merge(self::READ_ALL, ['invoice' => false]);
        self::assertContains('obligation_paid_settlement_mismatch', self::codes(self::build($facts(100), $hidden), 'settlements'));
        // Positive gap still needs invoice evidence: neither reported nor suppressed.
        $positive = self::codes(self::build($facts(300), $hidden), 'settlements');
        self::assertNotContains('obligation_paid_settlement_mismatch', $positive);
        self::assertNotContains('obligation_paid_without_settlements', $positive);
        self::assertContains('obligation_paid_settlement_mismatch', self::codes(self::build($facts(100)), 'settlements'));
    }

    public function testPerEntityOverflowNeverPublishesPartialTotals(): void {
        $result = self::build([
            'invoices' => [self::invoice(1, PHP_INT_MAX, PHP_INT_MAX), self::invoice(2, 100)],
            'allocations' => [['id' => 1, 'invoice_id' => 1, 'amount_minor' => PHP_INT_MAX],
                ['id' => 2, 'invoice_id' => 1, 'amount_minor' => 1], ['id' => 3, 'invoice_id' => 2, 'amount_minor' => 50]],
            'obligations' => [['id' => 8, 'amount_minor' => 5, 'paid_minor' => 1]],
            'settlements' => [['id' => 1, 'obligation_id' => 8, 'amount_minor' => PHP_INT_MAX, 'journal_id' => 3],
                ['id' => 2, 'obligation_id' => 8, 'amount_minor' => 1, 'journal_id' => 4]],
        ]);
        self::assertSame('unverified', self::entry($result, 'settlements')['status']);
        $mismatches = array_values(array_filter($result['findings'],
            static fn(array $f): bool => $f['code'] === 'invoice_paid_allocation_mismatch'));
        self::assertCount(1, $mismatches);
        self::assertSame(2, $mismatches[0]['entity']['id']);
        self::assertSame('0.50', $mismatches[0]['evidence']['amounts']['allocated']);
        self::assertNotContains('obligation_paid_settlement_mismatch', self::codes($result, 'settlements'));
        $claimMissing = array_filter($result['findings'], static fn(array $f): bool => $f['code'] === 'settlement_claim_missing');
        self::assertCount(2, $claimMissing);
    }

    public function testEmptyAmountsEncodeAsJsonObject(): void {
        $result = self::build(['categories' => [['id' => 1, 'parent_id' => 9, 'account_id' => null, 'active' => true]]]);
        $wired = AuditInconsistenciesService::wire($result);
        self::assertStringContainsString('"amounts":{}', json_encode($wired, JSON_THROW_ON_ERROR));
        $bank = AuditInconsistenciesService::wire(self::build(['bankLines' => [self::bankLine(1, 10)]]));
        self::assertStringContainsString('"unmatchedSum":"0.10"', json_encode($bank, JSON_THROW_ON_ERROR));
    }

    public function testOrphanJournalFindingsKeepTheIdButOfferNoDrilldown(): void {
        $result = self::build(['orphanClaims' => [['journal_id' => 41, 'module_id' => 'librefinance_invoicing']], 'orphanPostings' => [['journal_id' => 42]],
            'emptyJournals' => [['id' => 43]]]);
        $byCode = [];
        foreach ($result['findings'] as $f) {
            $byCode[$f['code']] = $f;
        }
        foreach (['claim_journal_missing' => 41, 'posting_journal_missing' => 42] as $code => $id) {
            self::assertSame($id, $byCode[$code]['entity']['id']);
            self::assertFalse($byCode[$code]['drilldown']['available']);
        }
        // Control: an existing journal keeps its drill-down.
        self::assertArrayNotHasKey('available', $byCode['journal_without_postings']['drilldown']);
    }

    public function testMixedCurrencyJournalBeyondTheForeignScanCapHasNoDrilldown(): void {
        // The bounded per-journal lookup (foreignAmong) is independent of the capped foreignPostings scan.
        $categoryRows = [['id' => 900, 'category_id' => 3, 'category_row' => 3],
            ['id' => 901, 'category_id' => 3, 'category_row' => 3]];
        $result = self::build(['journalCategories' => $categoryRows, 'foreignAmong' => [['journal_id' => 900]],
            '_unavailable' => ['foreignPostings' => 'scope_too_large']]);
        $byId = [];
        foreach ($result['findings'] as $f) {
            if ($f['code'] === 'journal_category_inactive') {
                $byId[$f['entity']['id']] = $f;
            }
        }
        self::assertFalse($byId[900]['drilldown']['available']);
        self::assertSame('ledger_currency_mismatch', $byId[900]['drilldown']['reason']);
        // Control: a single-currency journal keeps its drill-down.
        self::assertArrayNotHasKey('available', $byId[901]['drilldown']);
    }

    public function testLateJournalBeyondTheForeignScanCapHasNoDrilldown(): void {
        // foreignPostings is truncated before the late journal; the bounded lookup (foreignAmong) covers it.
        $result = self::build(['lateJournals' => [['id' => 950], ['id' => 951]], 'foreignAmong' => [['journal_id' => 950]],
            '_unavailable' => ['foreignPostings' => 'scope_too_large']]);
        $byId = [];
        foreach ($result['findings'] as $f) {
            if ($f['code'] === 'journal_posted_into_closed_period') {
                $byId[$f['entity']['id']] = $f;
            }
        }
        self::assertFalse($byId[950]['drilldown']['available']);
        self::assertSame('ledger_currency_mismatch', $byId[950]['drilldown']['reason']);
        // Control: a single-currency late journal keeps its drill-down.
        self::assertArrayNotHasKey('available', $byId[951]['drilldown']);
    }

    public function testNegativePaidAgainstZeroNativeSettlementsIsAMismatch(): void {
        $facts = static fn(int $paid, array $extra = []): array => $extra + [
            'obligations' => [['id' => 5, 'amount_minor' => 1000, 'paid_minor' => $paid]],
            'settlements' => [],
        ];
        $negative = self::build($facts(-1));
        self::assertContains('obligation_paid_settlement_mismatch', self::codes($negative, 'settlements'));
        $linksUnavailable = self::build($facts(-1, ['_unavailable' => ['invoiceLinks' => 'scope_too_large']]));
        self::assertContains('obligation_paid_settlement_mismatch', self::codes($linksUnavailable, 'settlements'));
        // Control: paid 0 with no settlements stays clean.
        $codes = self::codes(self::build($facts(0)), 'settlements');
        self::assertSame([], array_filter($codes, static fn(string $c): bool => str_starts_with($c, 'obligation_paid')));
    }

    public function testOrphanClaimOfUnreadableModuleIsNotDisclosed(): void {
        $facts = ['orphanClaims' => [['journal_id' => 41, 'module_id' => 'librefinance_invoicing']]];
        self::assertContains('claim_journal_missing', self::codes(self::build($facts), 'documents'));
        $hidden = array_merge(self::READ_ALL, ['invoice' => false]);
        self::assertNotContains('claim_journal_missing', self::codes(self::build($facts, $hidden), 'documents'));
        self::assertStringNotContainsString('41', json_encode(self::build($facts, $hidden)['findings']));
    }

    public function testOrphanClaimOfUnmappedOwnerIsReportedAndNeverClean(): void {
        // Positive: an orphan claim of a module outside invoicing, obligations and banking is not skipped.
        $orphan = self::build(['orphanClaims' => [['journal_id' => 77, 'module_id' => 'librefinance_reports']]]);
        self::assertContains('claim_journal_missing', self::codes($orphan, 'documents'));
        // Without the journal capability the id stays redacted.
        $noJournal = self::build(['orphanClaims' => [['journal_id' => 77, 'module_id' => 'librefinance_reports']]],
            array_merge(self::READ_ALL, ['journal' => false]));
        self::assertNotContains('claim_journal_missing', self::codes($noJournal, 'documents'));
        self::assertStringNotContainsString('77', json_encode($noJournal['findings']));
        // A claim whose owner has no target mapping cannot be verified: unverified, never checked.
        $claimed = self::build(['claims' => [['journal_id' => 5, 'module_id' => 'librefinance_reports', 'reference' => 'x:1']]]);
        $entry = self::entry($claimed, 'documents');
        self::assertSame('unverified', $entry['status']);
        self::assertSame('claim_owner_unsupported', $entry['reason']);
        // Negative control: no claims at all stays checked with no finding.
        $clean = self::build([]);
        self::assertSame('checked', self::entry($clean, 'documents')['status']);
        self::assertSame([], self::codes($clean, 'documents'));
    }

    public function testHiddenOriginDoesNotChangeObligationOutputWhenInvoicesAreUnreadable(): void {
        $facts = static fn(array $origins): array => [
            'obligations' => [['id' => 5, 'amount_minor' => 1000, 'paid_minor' => 500]],
            'billOrigins' => $origins, 'settlements' => [],
        ];
        $origin = [['invoice_id' => 5, 'obligation_id' => 5, 'source_paid_minor' => 500]];
        $hidden = array_merge(self::READ_ALL, ['invoice' => false]);
        $with = self::build($facts($origin), $hidden);
        $without = self::build($facts([]), $hidden);
        self::assertSame($without['findings'], $with['findings']);
        self::assertSame($without['fingerprint'], $with['fingerprint']);
        // Control: readable invoices still reconcile the origin-backed obligation.
        self::assertSame([], self::codes(self::build($facts($origin)), 'settlements'));
        self::assertContains('obligation_paid_without_settlements', self::codes(self::build($facts([])), 'settlements'));
    }

    public function testLateJournalInOverlappingClosedPeriodsIsReportedOnce(): void {
        $result = self::build(['lateJournals' => [['id' => 8], ['id' => 8], ['id' => 9]]]);
        $codes = self::codes($result, 'fiscal_periods');
        self::assertSame(['journal_posted_into_closed_period', 'journal_posted_into_closed_period'], $codes);
    }

    public function testOmittedCountsAndFullSummarySurviveTheResponseCap(): void {
        $categories = [];
        for ($i = 1; $i <= 501; ++$i) {
            $categories[] = ['id' => $i, 'parent_id' => 99999, 'account_id' => null, 'active' => true];
        }
        $facts = ['categories' => $categories, 'accounts' => [],
            'invoices' => [self::invoice(1, 0, 1100)], 'invoiceLines' => [self::lines(1, 999)]];
        $result = self::build($facts);
        self::assertTrue($result['findingsTruncated']);
        self::assertCount(AuditInconsistenciesService::MAX_FINDINGS, $result['findings']);
        self::assertSame(502 - 0, $result['summary']['error']);
        self::assertSame(2, array_sum(array_column($result['checks'], 'omitted')));
        self::assertSame(2, self::entry($result, 'documents')['omitted'] + self::entry($result, 'categories')['omitted']);
        self::assertSame(1, self::entry($result, 'categories')['omitted']);
        self::assertSame(1, self::entry($result, 'documents')['omitted']);
        foreach ($result['checks'] as $check) {
            if (!in_array($check['check'], ['categories', 'documents'], true)) {
                self::assertSame(0, $check['omitted'], $check['check']);
            }
        }
        $clean = self::build([]);
        self::assertFalse($clean['findingsTruncated']);
        self::assertSame(array_fill(0, count($clean['checks']), 0), array_column($clean['checks'], 'omitted'));
    }

    public function testTruncatedCategoriesNeverInventAMissingParent(): void {
        $facts = ['categories' => [['id' => 1, 'parent_id' => 77, 'account_id' => null, 'active' => true]],
            'accounts' => []];
        self::assertContains('category_parent_missing', self::codes(self::build($facts), 'categories'));
        $truncated = self::build($facts + ['_unavailable' => ['categories' => 'scope_too_large']]);
        self::assertNotContains('category_parent_missing', self::codes($truncated, 'categories'));
        self::assertSame('unverified', self::entry($truncated, 'categories')['status']);
        $cycle = ['categories' => [['id' => 1, 'parent_id' => 2, 'account_id' => null, 'active' => true],
            ['id' => 2, 'parent_id' => 1, 'account_id' => null, 'active' => true]], 'accounts' => [],
            '_unavailable' => ['categories' => 'scope_too_large']];
        self::assertContains('category_parent_cycle', self::codes(self::build($cycle), 'categories'));
    }

    public function testRepeatedLinesReconciledApartAreOnlyInformation(): void {
        $severity = static function (array $lines): string {
            $found = array_values(array_filter(self::build(['bankLines' => $lines])['findings'],
                static fn(array $f): bool => $f['code'] === 'bank_line_duplicate'));
            self::assertCount(1, $found);
            return $found[0]['severity'];
        };
        $line = static fn(int $id, ?int $journal): array => self::line($id, $journal === null ? 'pending' : 'matched',
            $journal, 900, '2026-01-04', 'same');
        self::assertSame('info', $severity([$line(1, 10), $line(2, 11)]));
        self::assertSame('warning', $severity([$line(1, 10), $line(2, 10)]));
        self::assertSame('warning', $severity([$line(1, 10), $line(2, null)]));
        self::assertSame('warning', $severity([$line(1, null), $line(2, null)]));
    }

    public function testInvalidUtf8BankDescriptionStillGroupsDuplicates(): void {
        $facts = ['bankLines' => [
            self::line(1, 'pending', null, 900, '2026-01-04', "bad\xFF"),
            self::line(2, 'pending', null, 900, '2026-01-04', "bad\xFF"),
            self::line(3, 'pending', null, 900, '2026-01-04', 'other'),
        ]];
        $result = self::build($facts);
        $dups = array_filter($result['findings'], static fn(array $f): bool => $f['code'] === 'bank_line_duplicate');
        $dups = array_values($dups);
        self::assertCount(1, $dups);
        self::assertSame(1, $dups[0]['entity']['id']);
        self::assertSame([['type' => 'bank_transaction', 'id' => 2]], $dups[0]['evidence']['records']);
        // Line 3 differs by description: neither primary nor listed as a duplicate.
        self::assertNotContains(3, array_column($dups[0]['evidence']['records'], 'id'));
    }

    /** @return array<string,mixed> */
    private static function overSettledFacts(array $extra = []): array {
        return $extra + ['obligations' => [['id' => 7, 'amount_minor' => 100, 'paid_minor' => 120]],
            'settlements' => [['id' => 1, 'obligation_id' => 7, 'amount_minor' => 60, 'journal_id' => null,
                'operation_key' => null]]];
    }

    public function testTruncatedSettlementsNeverPresentSettledTotalAsExact(): void {
        $truncated = self::build(self::overSettledFacts(['_unavailable' => ['settlements' => 'scope_too_large']]));
        $found = array_values(array_filter($truncated['findings'],
            static fn(array $f): bool => $f['code'] === 'obligation_over_settled'));
        self::assertCount(1, $found);
        self::assertArrayHasKey('amount', (array)$found[0]['evidence']['amounts']);
        self::assertArrayHasKey('paid', (array)$found[0]['evidence']['amounts']);
        self::assertArrayNotHasKey('settled', (array)$found[0]['evidence']['amounts']);

        $complete = self::build(self::overSettledFacts());
        $found = array_values(array_filter($complete['findings'],
            static fn(array $f): bool => $f['code'] === 'obligation_over_settled'));
        self::assertCount(1, $found);
        self::assertArrayHasKey('settled', (array)$found[0]['evidence']['amounts']);

        $ok = self::build(self::overSettledFacts(['obligations' => [['id' => 7, 'amount_minor' => 100, 'paid_minor' => 90]],
            '_unavailable' => ['settlements' => 'scope_too_large']]));
        self::assertNotContains('obligation_over_settled', self::codes($ok, 'settlements'));
    }

    public function testHiddenInvoicingClaimsNeitherCreateNorSuppressSettlementClaimFinding(): void {
        $base = ['obligations' => [['id' => 7, 'amount_minor' => 100, 'paid_minor' => 50]],
            'settlements' => [['id' => 1, 'obligation_id' => 7, 'amount_minor' => 50, 'journal_id' => 9,
                'operation_key' => 'invoice:5:journal:9']]];
        $hidden = self::READ_ALL;
        $hidden['invoice'] = false;
        $withClaim = self::build($base + ['claims' => [['journal_id' => 9,
            'module_id' => 'librefinance_invoicing', 'reference' => 'invoice:5']]], $hidden);
        $without = self::build($base, $hidden);
        self::assertNotContains('settlement_claim_missing', self::codes($withClaim, 'settlements'));
        self::assertNotContains('settlement_claim_missing', self::codes($without, 'settlements'));
        self::assertSame($withClaim['findings'], $without['findings']);
        // Control: readable invoicing reports the missing claim.
        self::assertContains('settlement_claim_missing', self::codes(self::build($base), 'settlements'));
    }

    public function testHiddenInvoiceLinkNeitherCreatesNorSuppressesPositivePaidGapWithoutSettlements(): void {
        $hidden = self::READ_ALL;
        $hidden['invoice'] = false;
        $facts = static fn(array $links, int $paid): array => [
            'invoiceLinks' => $links,
            'obligations' => [['id' => 5, 'amount_minor' => 1000, 'paid_minor' => $paid]],
            'settlements' => [],
        ];
        $link = [['invoice_id' => 5, 'obligation_id' => 5]];
        $paidCodes = static fn(array $r): array => array_values(array_filter(self::codes($r, 'settlements'),
            static fn(string $c): bool => str_starts_with($c, 'obligation_paid')));
        $linked300 = self::build($facts($link, 300), $hidden);
        $linked0 = self::build($facts($link, 0), $hidden);
        self::assertSame([], $paidCodes($linked300));
        self::assertSame($linked0['findings'], $linked300['findings']);
        // A standalone obligation is indistinguishable from a linked one when invoices are unreadable.
        self::assertSame([], $paidCodes(self::build($facts([], 300), $hidden)));
        self::assertSame($linked300['findings'], self::build($facts([], 300), $hidden)['findings']);
        // Control: a readable invoice keeps the warning.
        self::assertContains('obligation_paid_without_settlements', $paidCodes(self::build($facts([], 300))));
    }

    public function testPaidBelowNativeSettlementsIsReportedWhenInvoiceLinksAreUnavailable(): void {
        $facts = static fn(int $paid, bool $unavailable): array => [
            'obligations' => [['id' => 5, 'amount_minor' => 1000, 'paid_minor' => $paid]],
            'settlements' => [['id' => 1, 'obligation_id' => 5, 'amount_minor' => 200, 'journal_id' => null,
                'operation_key' => null]],
        ] + ($unavailable ? ['_unavailable' => ['invoiceLinks' => 'scope_too_large']] : []);
        $paidCodes = static fn(array $f): array => array_values(array_filter(self::codes(self::build($f), 'settlements'),
            static fn(string $c): bool => str_starts_with($c, 'obligation_paid')));
        self::assertContains('obligation_paid_settlement_mismatch', $paidCodes($facts(100, true)));
        self::assertSame([], $paidCodes($facts(200, true)));
        // Control: complete link scan reports the same mismatch.
        self::assertContains('obligation_paid_settlement_mismatch', $paidCodes($facts(100, false)));
    }

    public function testCurrencyMismatchIsReportedEvenWhenPostingsSumToZero(): void {
        $codes = static fn(array $facts): array => self::codes(self::build($facts), 'documents');
        self::assertSame(['journal_currency_mismatch'], $codes(['foreignPostings' => [['journal_id' => 3]]]));
        self::assertSame(['journal_unbalanced'], $codes(['unbalanced' => [['journal_id' => 3, 'total' => '100']]]));
        self::assertSame([], $codes(['unbalanced' => [], 'foreignPostings' => []]));
    }

    public function testCurrencyMismatchSurvivesAnOverflowedAmountScan(): void {
        $facts = ['foreignPostings' => [['journal_id' => 4]],
            '_unavailable' => ['unbalanced' => 'money_overflow']];
        $result = self::build($facts);
        self::assertContains('journal_currency_mismatch', self::codes($result, 'documents'));
        $documents = array_values(array_filter($result['checks'], static fn(array $c): bool => $c['check'] === 'documents'));
        self::assertSame('unverified', $documents[0]['status']);
        self::assertSame('money_overflow', $documents[0]['reason']);
    }

    public function testJournalDrilldownIsUnavailableOnlyWhereTheLedgerCannotOpenIt(): void {
        $drill = static function (array $facts): array {
            return array_values(array_filter(self::build($facts)['findings'],
                static fn(array $f): bool => $f['check'] === 'documents'));
        };
        $mixed = $drill(['foreignPostings' => [['journal_id' => 3]]]);
        self::assertSame('journal_currency_mismatch', $mixed[0]['code']);
        self::assertFalse($mixed[0]['drilldown']['available']);
        // Control: a single-currency unbalanced journal keeps its drill-down.
        $plain = $drill(['unbalanced' => [['journal_id' => 3, 'total' => '100']]]);
        self::assertSame('journal_unbalanced', $plain[0]['code']);
        self::assertArrayNotHasKey('available', $plain[0]['drilldown']);
    }

    public function testJournalDrilldownUnavailabilityAppliesAcrossChecks(): void {
        $result = self::build([
            'foreignPostings' => [['journal_id' => 3]],
            // A truncated amount scan holding only low ids must not matter: the fact is independent.
            '_unavailable' => ['unbalanced' => 'scope_too_large'],
            'journalCategories' => [
                ['id' => 3, 'category_id' => 4, 'category_row' => 4],
                ['id' => 5, 'category_id' => 4, 'category_row' => 4],
            ],
        ]);
        $inactive = array_values(array_filter($result['findings'],
            static fn(array $f): bool => $f['check'] === 'categories' && $f['code'] === 'journal_category_inactive'));
        $byJournal = [];
        foreach ($inactive as $f) {
            $byJournal[$f['entity']['id']] = $f;
        }
        self::assertCount(2, $byJournal);
        self::assertFalse($byJournal[3]['drilldown']['available']);
        self::assertSame('ledger_currency_mismatch', $byJournal[3]['drilldown']['reason']);
        // Control: a journal with no foreign postings keeps its drill-down.
        self::assertArrayNotHasKey('available', $byJournal[5]['drilldown']);
    }

    public function testFingerprintIsBoundToTheWorkspace(): void {
        $a = AuditInconsistenciesService::build('BRL', 2, [], self::READ_ALL, 1);
        $b = AuditInconsistenciesService::build('BRL', 2, [], self::READ_ALL, 2);
        $again = AuditInconsistenciesService::build('BRL', 2, [], self::READ_ALL, 1);
        self::assertNotSame($a['fingerprint'], $b['fingerprint']);
        self::assertSame($a['fingerprint'], $again['fingerprint']);
        self::assertArrayNotHasKey('space', $a);
    }

    public function testOverflowingHistoryStillReportsProvableObligationErrors(): void {
        $origins = [['obligation_id' => 7, 'source_paid_minor' => PHP_INT_MAX],
            ['obligation_id' => 7, 'source_paid_minor' => 1]];
        $codes = static fn(array $facts): array => self::codes(self::build($facts), 'settlements');
        $over = ['billOrigins' => $origins, 'settlements' => [],
            'obligations' => [['id' => 7, 'amount_minor' => 100, 'paid_minor' => 120]]];
        self::assertContains('obligation_over_settled', $codes($over));
        $result = self::build($over);
        $settlements = array_values(array_filter($result['checks'], static fn(array $c): bool => $c['check'] === 'settlements'));
        self::assertSame('money_overflow', $settlements[0]['reason']);
        $below = ['billOrigins' => $origins,
            'obligations' => [['id' => 7, 'amount_minor' => 1000, 'paid_minor' => 100]],
            'settlements' => [['id' => 1, 'obligation_id' => 7, 'amount_minor' => 200, 'journal_id' => null,
                'operation_key' => null]]];
        self::assertContains('obligation_paid_settlement_mismatch', $codes($below));
        // Control: overflowing history with paid within amount and no settlements reports nothing.
        $clean = ['billOrigins' => $origins, 'settlements' => [],
            'obligations' => [['id' => 7, 'amount_minor' => 1000, 'paid_minor' => 100]]];
        self::assertSame([], array_values(array_filter($codes($clean),
            static fn(string $c): bool => str_starts_with($c, 'obligation_paid'))));
    }

    public function testTruncatedInvoicesDoNotHideStandaloneObligationFinding(): void {
        $facts = ['_unavailable' => ['invoices' => 'scope_too_large'],
            'obligations' => [['id' => 7, 'amount_minor' => 1000, 'paid_minor' => 300]], 'settlements' => []];
        self::assertContains('obligation_paid_without_settlements', self::codes(self::build($facts), 'settlements'));
        // Control: a linked obligation whose invoice is absent stays unreported.
        $linked = $facts + ['invoiceLinks' => [['invoice_id' => 9, 'obligation_id' => 7]]];
        self::assertNotContains('obligation_paid_without_settlements', self::codes(self::build($linked), 'settlements'));
    }

    public function testDecimalStringsAreExact(): void {
        self::assertSame('0.05', AuditInconsistenciesService::decimal(5, 2));
        self::assertSame('-0.05', AuditInconsistenciesService::decimal(-5, 2));
        self::assertSame('0.00', AuditInconsistenciesService::decimal('-0', 2));
        self::assertSame('123456', AuditInconsistenciesService::decimal(123456, 0));
        self::assertSame('92233720368547758.07', AuditInconsistenciesService::decimal(PHP_INT_MAX, 2));
        self::assertNull(AuditInconsistenciesService::decimal(1, null));
        self::assertNull(AuditInconsistenciesService::decimal(null, 2));
        self::assertNull(AuditInconsistenciesService::decimal('1e3', 2));
    }
}
