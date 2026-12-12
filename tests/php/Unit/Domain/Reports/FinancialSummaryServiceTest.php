<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Reports;

use DomainException;
use OCA\LibreFinance\Domain\Reports\FinancialSummaryService;
use PHPUnit\Framework\TestCase;

/**
 * Hand-calculated synthetic cases for the pure parts of the service. The
 * database-backed behavior (reversals, discounts, withholding, partial
 * settlements, currencies, permissions) runs in
 * tests/integration/domains/reports-financial-summary.php.
 */
final class FinancialSummaryServiceTest extends TestCase {
    private static function call(string $method, mixed ...$args): mixed {
        return (new \ReflectionMethod(FinancialSummaryService::class, $method))->invoke(null, ...$args);
    }

    private static function aggregate(array $values): array {
        return array_replace(self::call('emptyAggregate'), $values);
    }

    private static function scope(string $report, string $source = 'ledger', string $basis = 'accrual'): array {
        return ['spaceId' => 1, 'report' => $report, 'from' => '2026-01-01', 'through' => '2026-03-31',
            'basis' => $basis, 'source' => $source, 'categoryId' => 0, 'partyId' => 0, 'currency' => '',
            'export' => false];
    }

    public function testLedgerProfitLossIsHandCalculatedAndNeverClaimsEquivalence(): void {
        // Income 5000; expense 1200 - 1200 (reversal) + 300 = 300; result 4700.
        $agg = ['BRL' => self::aggregate(['income' => 5000, 'expense' => 300, 'rows' => 3, 'reversalRows' => 1])];
        $buckets = ['BRL|2026-03|0' => ['income' => 5000, 'expense' => 300, 'rows' => 3]];
        $result = FinancialSummaryService::present(self::scope('profit_loss'), $agg, $buckets);
        $currency = $result['currencies'][0];
        self::assertSame('5000', $currency['incomeMinor']);
        self::assertSame('300', $currency['expenseMinor']);
        self::assertSame('4700', $currency['resultMinor']);
        self::assertSame(2, $currency['currencyPrecision']);
        self::assertSame(1, $currency['reversalRowCount']);
        self::assertSame('not_claimed', $result['equivalence']);
        self::assertTrue($result['limited']);
        self::assertSame(['ledger_source_has_no_discount_tax_or_withholding'], $result['limitations']);
        self::assertSame([['currency' => 'BRL', 'month' => '2026-03', 'categoryId' => 0,
            'incomeMinor' => '5000', 'expenseMinor' => '300', 'rowCount' => 3]], $result['breakdown']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $result['snapshot']);
        self::assertSame($result['snapshot'],
            FinancialSummaryService::present(self::scope('profit_loss'), $agg, $buckets)['snapshot']);
    }

    public function testSnapshotChangesWithAnyAmountAndIncomeOnlyOmitsExpense(): void {
        $one = FinancialSummaryService::present(self::scope('income'),
            ['BRL' => self::aggregate(['income' => 100, 'rows' => 1])], []);
        $two = FinancialSummaryService::present(self::scope('income'),
            ['BRL' => self::aggregate(['income' => 101, 'rows' => 1])], []);
        self::assertNotSame($one['snapshot'], $two['snapshot']);
        self::assertArrayNotHasKey('expenseMinor', $one['currencies'][0]);
        self::assertArrayNotHasKey('resultMinor', $one['currencies'][0]);
    }

    public function testCurrenciesAreNeverMixedOrConvertedAndAreSorted(): void {
        $result = FinancialSummaryService::present(self::scope('income_expense'), [
            'USD' => self::aggregate(['income' => 10, 'expense' => 30, 'rows' => 2]),
            'BRL' => self::aggregate(['income' => 500, 'expense' => 200, 'rows' => 2]),
        ], []);
        self::assertSame(['BRL', 'USD'], array_column($result['currencies'], 'currency'));
        self::assertSame(['300', '-20'], array_column($result['currencies'], 'resultMinor'));
        self::assertSame(4, $result['rowCount']);
    }

    public function testInvoiceTaxSummarySeparatesTaxFromWithholdingAndFlagsOmissions(): void {
        // Sale: base 9000, VAT 1800, withholding 450. Purchase: VAT 200. Net VAT 1600.
        $line = static fn(string $direction, string $kind, int $base, int $amount): array => [
            'direction' => $direction, 'kind' => $kind, 'code' => null, 'rateBps' => 2000, 'inclusive' => false,
            'count' => 1, 'taxableBaseMinor' => $base, 'amountMinor' => $amount];
        $agg = ['BRL' => self::aggregate(['rows' => 3, 'unavailable' => 1, 'partial' => 1, 'cancelled' => 2,
            'taxLines' => [
                'sales|vat||2000|0' => $line('sales', 'vat', 9000, 1800),
                'sales|withholding||2000|0' => $line('sales', 'withholding', 9000, 450),
                'purchases|vat||2000|0' => $line('purchases', 'vat', 1000, 200),
            ]])];
        $result = FinancialSummaryService::present(self::scope('tax', 'invoices'), $agg, []);
        $c = $result['currencies'][0];
        self::assertSame('1800', $c['outputTaxMinor']);
        self::assertSame('200', $c['inputTaxMinor']);
        self::assertSame('1600', $c['netTaxMinor']);
        self::assertSame('450', $c['withholdingOnSalesMinor']);
        self::assertSame('0', $c['withholdingOnPurchasesMinor']);
        self::assertCount(3, $c['taxLines']);
        self::assertSame(1, $c['unavailableCount']);
        self::assertSame(1, $c['partialCount']);
        self::assertSame(2, $c['excludedCancelledCount']);
        self::assertSame(['cancelled_documents_excluded', 'evidence_unavailable_values_omitted',
            'partial_settlement_components_omitted'], $result['limitations']);
        self::assertArrayNotHasKey('incomeMinor', $c);
    }

    public function testCashBasisAddsExplicitLimitationsAndSettledTotal(): void {
        $result = FinancialSummaryService::present(self::scope('income', 'invoices', 'cash'),
            ['BRL' => self::aggregate(['income' => 9000, 'settled' => 7850, 'rows' => 1])], []);
        self::assertSame('7850', $result['currencies'][0]['settledMinor']);
        self::assertContains('undated_historical_settlements_not_included', $result['limitations']);
        $ledger = FinancialSummaryService::present(self::scope('income', 'ledger', 'cash'), [], []);
        self::assertContains('cash_basis_is_journals_with_bank_posting', $ledger['limitations']);
        self::assertSame([], $ledger['currencies']);
    }

    public function testReconcileUsesTheStoredSnapshotAndOmitsWhatDoesNotAddUp(): void {
        // gross 10000 - discount 1000 = base 9000; VAT 20% = 1800; withholding 5% = 450; total 10350.
        $line = ['quantity' => 1, 'unit_price_minor' => 10000, 'base_minor' => 9000, 'tax_minor' => 1800,
            'withheld_minor' => 450, 'total_minor' => 10350, 'tax_snapshot' => [
                'contractVersion' => 'librefinance.commercial-calculation.v1', 'grossMinor' => 10000,
                'discountMinor' => 1000, 'components' => [
                    ['kind' => 'vat', 'code' => 'VAT', 'ruleId' => 1, 'rateBps' => 2000, 'inclusive' => false,
                        'taxableBaseMinor' => 9000, 'amountMinor' => 1800],
                    ['kind' => 'withholding', 'code' => 'WHT', 'ruleId' => 2, 'rateBps' => 500, 'inclusive' => false,
                        'taxableBaseMinor' => 9000, 'amountMinor' => 450]]]];
        $doc = ['subtotal_minor' => 9000, 'tax_minor' => 1800, 'withheld_minor' => 450, 'total_minor' => 10350];
        $evidence = self::call('reconcile', $doc, [$line]);
        self::assertSame(1000, $evidence['discount']);
        self::assertCount(2, $evidence['components']);
        self::assertNull(self::call('reconcile', array_replace($doc, ['total_minor' => 10351]), [$line]));
        self::assertNull(self::call('reconcile', $doc, []));
        $tampered = $line;
        $tampered['tax_snapshot']['components'][0]['amountMinor'] = 1799;
        self::assertNull(self::call('reconcile', $doc, [$tampered]));
    }

    public function testMoneyOverflowIsRefusedNotWrapped(): void {
        self::assertSame(5, self::call('add', 2, 3));
        foreach ([[PHP_INT_MAX, 1], [PHP_INT_MIN, -1]] as [$left, $right]) {
            try {
                self::call('add', $left, $right);
                self::fail('overflow accepted');
            } catch (\ReflectionException|DomainException $e) {
                self::assertSame('money_overflow', $e->getMessage());
            }
        }
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('money_overflow');
        self::call('negate', PHP_INT_MIN);
    }

    public function testIntegerParsingIsStrict(): void {
        self::assertSame(-12, self::call('integer', '-12'));
        foreach (['1.5', '01', '9223372036854775808', '', 'x'] as $bad) {
            try {
                self::call('integer', $bad);
                self::fail('malformed integer accepted: ' . $bad);
            } catch (DomainException $e) {
                self::assertSame('money_overflow', $e->getMessage());
            }
        }
    }

    /** @return array<string,array<string,mixed>> */
    private static function accumulateDocuments(int $documents, int $linesPerDocument): array {
        $service = (new \ReflectionClass(FinancialSummaryService::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(FinancialSummaryService::class, 'accumulate');
        $agg = [];
        $buckets = [];
        $component = ['kind' => 'vat', 'code' => 'VAT', 'ruleId' => 1, 'rateBps' => 2000, 'inclusive' => false,
            'taxableBaseMinor' => 1000, 'amountMinor' => 200];
        for ($i = 0; $i < $documents; ++$i) {
            $item = ['id' => $i + 1, 'currency' => 'BRL', 'evidence' => 'complete', 'settled' => null,
                'direction' => 'income', 'base' => 1000 * $linesPerDocument, 'discount' => 0,
                'tax' => 200 * $linesPerDocument, 'withheld' => 0, 'total' => 1200 * $linesPerDocument,
                'recognizedOn' => '2026-02-01', 'sales' => true,
                'components' => array_fill(0, $linesPerDocument, $component)];
            $method->invokeArgs($service, [&$agg, &$buckets, $item]);
        }
        return $agg;
    }

    public function testTaxGroupCountsEachDocumentOnceWhileSummingEveryLine(): void {
        $one = self::accumulateDocuments(1, 2)['BRL']['taxLines']['sales|vat|VAT|2000|0'];
        self::assertSame(1, $one['count']);
        self::assertSame(2000, $one['taxableBaseMinor']);
        self::assertSame(400, $one['amountMinor']);
        $two = self::accumulateDocuments(2, 2)['BRL']['taxLines']['sales|vat|VAT|2000|0'];
        self::assertSame(2, $two['count']);
        self::assertSame(4000, $two['taxableBaseMinor']);
        self::assertSame(800, $two['amountMinor']);
    }

    public function testCurrencyWithoutVerifiedContributionOmitsAmountsInsteadOfZero(): void {
        // A single historically part-paid bill on cash basis: evidence unavailable.
        $result = FinancialSummaryService::present(self::scope('expense', 'invoices', 'cash'),
            ['BRL' => self::aggregate(['rows' => 1, 'unavailable' => 1,
                'dirRows' => ['income' => 0, 'expense' => 1], 'dirUnverified' => ['income' => 0, 'expense' => 1]])], []);
        $c = $result['currencies'][0];
        foreach (['expenseMinor', 'settledMinor', 'discountMinor', 'taxMinor', 'withheldMinor', 'totalMinor'] as $key) {
            self::assertArrayNotHasKey($key, $c);
        }
        self::assertSame(1, $c['unavailableCount']);
        self::assertContains('evidence_unavailable_values_omitted', $result['limitations']);
        $tax = FinancialSummaryService::present(self::scope('tax', 'invoices'),
            ['BRL' => self::aggregate(['rows' => 1, 'unavailable' => 1])], [])['currencies'][0];
        self::assertArrayNotHasKey('netTaxMinor', $tax);
        self::assertArrayNotHasKey('taxLines', $tax);
        // Per direction: a verified sale must not turn an unavailable bill into a published zero.
        $mixed = FinancialSummaryService::present(self::scope('income_expense', 'invoices', 'cash'),
            ['BRL' => self::aggregate(['income' => 9000, 'rows' => 2, 'unavailable' => 1,
                'dirRows' => ['income' => 1, 'expense' => 1], 'dirUnverified' => ['income' => 0, 'expense' => 1]])], [])['currencies'][0];
        self::assertSame('9000', $mixed['incomeMinor']);
        self::assertArrayNotHasKey('expenseMinor', $mixed);
        self::assertArrayNotHasKey('resultMinor', $mixed);
        // Control: a verified document that nets to zero still prints "0".
        $zero = FinancialSummaryService::present(self::scope('expense', 'invoices', 'cash'),
            ['BRL' => self::aggregate(['rows' => 2, 'unavailable' => 1, 'settled' => 0])], [])['currencies'][0];
        self::assertSame('0', $zero['expenseMinor']);
        self::assertSame('0', $zero['settledMinor']);
        self::assertSame('0', $zero['totalMinor']);
    }

    public function testTaxTotalsAreOmittedPerDirectionWithoutVerifiedEvidence(): void {
        $line = ['direction' => 'sales', 'kind' => 'vat', 'code' => null, 'rateBps' => 2000, 'inclusive' => false,
            'count' => 1, 'taxableBaseMinor' => 9000, 'amountMinor' => 1800];
        $tax = ['sales|vat||2000|0' => $line];
        // Paid sale + partially paid bill: purchase side and net are omitted.
        $c = FinancialSummaryService::present(self::scope('tax', 'invoices', 'cash'),
            ['BRL' => self::aggregate(['rows' => 2, 'partial' => 1, 'taxLines' => $tax,
                'dirRows' => ['income' => 1, 'expense' => 1], 'dirUnverified' => ['income' => 0, 'expense' => 1]])], [])['currencies'][0];
        self::assertSame('1800', $c['outputTaxMinor']);
        self::assertSame('0', $c['withholdingOnSalesMinor']);
        foreach (['inputTaxMinor', 'withholdingOnPurchasesMinor', 'netTaxMinor'] as $key) {
            self::assertArrayNotHasKey($key, $c);
        }
        // Mirror: partial sale + paid bill.
        $m = FinancialSummaryService::present(self::scope('tax', 'invoices', 'cash'),
            ['BRL' => self::aggregate(['rows' => 2, 'partial' => 1,
                'dirRows' => ['income' => 1, 'expense' => 1], 'dirUnverified' => ['income' => 1, 'expense' => 0]])], [])['currencies'][0];
        self::assertSame('0', $m['inputTaxMinor']);
        foreach (['outputTaxMinor', 'withholdingOnSalesMinor', 'netTaxMinor'] as $key) {
            self::assertArrayNotHasKey($key, $m);
        }
        // Control: both verified, and a sale with no bills prints a true zero input.
        $ok = FinancialSummaryService::present(self::scope('tax', 'invoices', 'cash'),
            ['BRL' => self::aggregate(['rows' => 1, 'taxLines' => $tax,
                'dirRows' => ['income' => 1, 'expense' => 0]])], [])['currencies'][0];
        self::assertSame('0', $ok['inputTaxMinor']);
        self::assertSame('1800', $ok['netTaxMinor']);
    }

    public function testSnapshotCoversRowFingerprintAndStaysStableWithoutOne(): void {
        $agg = ['BRL' => self::aggregate(['income' => 100, 'rows' => 1])];
        $scope = self::scope('income', 'invoices');
        $plain = FinancialSummaryService::present($scope, $agg, [])['snapshot'];
        $a = FinancialSummaryService::present($scope, $agg, [], str_repeat('a', 64))['snapshot'];
        $b = FinancialSummaryService::present($scope, $agg, [], str_repeat('b', 64))['snapshot'];
        self::assertNotSame($a, $b);
        self::assertNotSame($plain, $a);
        self::assertSame($a, FinancialSummaryService::present($scope, $agg, [], str_repeat('a', 64))['snapshot']);
        self::assertSame($plain, FinancialSummaryService::present($scope, $agg, [])['snapshot']);
    }

    public function testDatesAreCanonicalOrRejected(): void {
        self::call('date', '2028-02-29');
        foreach (['', '2026-1-01', '2027-02-29', '0000-01-01', "2026-01-01\n", '2026-01-01T00:00:00Z'] as $bad) {
            try {
                self::call('date', $bad);
                self::fail('malformed date accepted');
            } catch (DomainException $e) {
                self::assertSame('invalid_date', $e->getMessage());
            }
        }
    }
}
