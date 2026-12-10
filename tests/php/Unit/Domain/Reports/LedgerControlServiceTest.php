<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Reports;

use DomainException;
use OCA\LibreFinance\Domain\Reports\LedgerControlService;
use OCA\LibreFinance\Import\Interchange\ControlTotalComparator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Hand-calculated synthetic cases. Database-backed behavior (cutoff boundary,
 * reversals, pages, stale continuation, permissions) runs in
 * tests/integration/domains/reports-general-ledger.php on every database.
 */
final class LedgerControlServiceTest extends TestCase {
    public function testCutoffLabelIsUtcEndOfTheInclusiveDate(): void {
        self::assertSame('2026-01-31T23:59:59Z', LedgerControlService::cutoffLabel('2026-01-31'));
        self::assertSame('2028-02-29T23:59:59Z', LedgerControlService::cutoffLabel('2028-02-29'));
    }

    #[DataProvider('malformedDates')]
    public function testMalformedDateIsRejectedNotAdjusted(string $date): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('invalid_date');
        LedgerControlService::cutoffLabel($date);
    }

    public static function malformedDates(): array {
        return [[''], ['2026-1-01'], ['2026-02-30'], ['2027-02-29'], ['0000-01-01'],
            ['2026-01-01T00:00:00Z'], ['2026-01-01 '], ["2026-01-01\n"], ['01-01-2026']];
    }

    public function testTokenRoundTripAndTamperingAreStrict(): void {
        $encode = new \ReflectionMethod(LedgerControlService::class, 'encode');
        $decode = new \ReflectionMethod(LedgerControlService::class, 'decode');
        $fingerprint = hash('sha256', 'synthetic');
        $token = $encode->invoke(null, 7, '2026-01-31', 50, $fingerprint);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/D', $token);
        self::assertSame(['s' => 7, 'd' => '2026-01-31', 'a' => 50, 'f' => $fingerprint], $decode->invoke(null, $token));
        foreach (['', '!!', 'e30', substr($token, 0, -4), $encode->invoke(null, 7, '2026-02-30', 50, $fingerprint),
            $encode->invoke(null, 7, '2026-01-31', 0, $fingerprint),
            $encode->invoke(null, 7, '2026-01-31', 50, 'not-a-digest')] as $bad) {
            try {
                $decode->invoke(null, $bad);
                self::fail('malformed continuation accepted');
            } catch (DomainException $e) {
                self::assertContains($e->getMessage(), ['invalid_cursor', 'invalid_date']);
            }
        }
    }

    /** @return array{cutoff:string,scopes:list<array<string,mixed>>} */
    private function side(string $cutoff, array $controls, string $workspace = 'ledger-a', int $scale = 2, string $currency = 'BRL'): array {
        return ['cutoff' => $cutoff, 'scopes' => [['workspaceId' => $workspace, 'currency' => $currency,
            'scale' => $scale, 'controls' => $controls]]];
    }

    private function plan(int $scale = 2, string $currency = 'BRL'): array {
        return [['sourceWorkspaceId' => 'book-a', 'destinationWorkspaceId' => 'ledger-a', 'currency' => $currency,
            'scale' => $scale, 'requiredControls' => ['ledger_debit_total', 'ledger_credit_total']]];
    }

    /**
     * Hand calculation. Postings (minor units): +1250, -350, +350 (reversal of the
     * credit), +1 x 3. Debit = 1250 + 350 + 3 = 1603; credit = |-350| = 350.
     * Both are positive, independent sums; net = 1253.
     */
    public function testExactDestinationTotalsMatchSourceThroughComparator(): void {
        $cutoff = LedgerControlService::cutoffLabel('2026-01-01');
        $controls = [['name' => 'ledger_debit_total', 'minor' => '1603'], ['name' => 'ledger_credit_total', 'minor' => '350']];
        $source = $this->side($cutoff, $controls, 'book-a');
        $destination = $this->side($cutoff, $controls);
        self::assertSame(['status' => 'matched', 'diagnostics' => []],
            (new ControlTotalComparator())->compare($cutoff, $this->plan(), $source, $destination));
    }

    public function testOneMinorUnitDifferenceIsDetectedPerControl(): void {
        $cutoff = LedgerControlService::cutoffLabel('2026-01-01');
        $source = $this->side($cutoff, [['name' => 'ledger_debit_total', 'minor' => '1603'],
            ['name' => 'ledger_credit_total', 'minor' => '350']], 'book-a');
        $destination = $this->side($cutoff, [['name' => 'ledger_debit_total', 'minor' => '1604'],
            ['name' => 'ledger_credit_total', 'minor' => '350']]);
        $result = (new ControlTotalComparator())->compare($cutoff, $this->plan(), $source, $destination);
        self::assertSame('different', $result['status']);
        self::assertCount(1, $result['diagnostics']);
        self::assertSame('ledger_debit_total', $result['diagnostics'][0]['control']);
    }

    public function testIncompatibleCutoffIsReportedNeverAdjusted(): void {
        $cutoff = LedgerControlService::cutoffLabel('2026-01-01');
        $other = LedgerControlService::cutoffLabel('2026-01-02');
        $controls = [['name' => 'ledger_debit_total', 'minor' => '1603'], ['name' => 'ledger_credit_total', 'minor' => '350']];
        $result = (new ControlTotalComparator())->compare($cutoff, $this->plan(),
            $this->side($cutoff, $controls, 'book-a'), $this->side($other, $controls));
        self::assertSame('unverified', $result['status']);
        self::assertSame([['code' => 'cutoff_mismatch', 'side' => 'destination',
            'expectedCutoff' => $cutoff, 'actualCutoff' => $other]], $result['diagnostics']);
    }

    public function testOmittedUnavailableControlIsUnverifiedNeverZero(): void {
        $cutoff = LedgerControlService::cutoffLabel('2026-01-01');
        $source = $this->side($cutoff, [['name' => 'ledger_debit_total', 'minor' => '0'],
            ['name' => 'ledger_credit_total', 'minor' => '0']], 'book-a');
        $omitted = $this->side($cutoff, [['name' => 'ledger_debit_total', 'minor' => '0']]);
        $result = (new ControlTotalComparator())->compare($cutoff, $this->plan(), $source, $omitted);
        self::assertSame('unverified', $result['status']);
        self::assertSame('missing_control', $result['diagnostics'][0]['code']);
        // Unknown precision: no scope exists at all.
        $none = ['cutoff' => $cutoff, 'scopes' => []];
        self::assertSame('unverified',
            (new ControlTotalComparator())->compare($cutoff, $this->plan(), $source, $none)['status']);
    }

    /**
     * The unit environment has no OCP classes, so the database-free decisions of
     * state() are exercised directly through its extracted static helpers.
     */
    private function call(string $method, mixed ...$arguments): mixed {
        return (new \ReflectionMethod(LedgerControlService::class, $method))->invoke(null, ...$arguments);
    }

    /**
     * @param array<string,mixed> $state
     * @return array{scopes:list<array<string,mixed>>,unavailable:list<array<string,string>>}
     */
    private function destinationScopes(array $state, ?int $precision = 2): array {
        return $this->call('destinationScopes', 7, 'BRL', $precision, $state);
    }

    /** @return array<string,mixed> */
    private function compareUnavailable(array $built): array {
        $cutoff = LedgerControlService::cutoffLabel('2026-01-01');
        $source = $this->side($cutoff, [['name' => 'ledger_debit_total', 'minor' => '0'],
            ['name' => 'ledger_credit_total', 'minor' => '0']], 'book-a');
        $scopes = $built['scopes'];
        if ($scopes !== []) {
            $scopes[0]['workspaceId'] = 'ledger-a';
        }
        return (new ControlTotalComparator())->compare($cutoff, $this->plan(), $source,
            ['cutoff' => $cutoff, 'scopes' => $scopes]);
    }

    public function testMixedPostingCurrenciesOmitBothControlsAsMismatch(): void {
        self::assertTrue($this->call('compatibleCurrency', ['min_currency' => null, 'max_currency' => null], 'BRL'));
        self::assertTrue($this->call('compatibleCurrency', ['min_currency' => 'BRL', 'max_currency' => 'BRL'], 'BRL'));
        self::assertFalse($this->call('compatibleCurrency', ['min_currency' => 'BRL', 'max_currency' => 'USD'], 'BRL'));
        self::assertFalse($this->call('compatibleCurrency', ['min_currency' => 'USD', 'max_currency' => 'USD'], 'BRL'));
        $built = $this->destinationScopes(['compatible' => false, 'debit' => null, 'credit' => null]);
        self::assertSame([], $built['scopes'][0]['controls']);
        self::assertSame([['control' => 'ledger_debit_total', 'reason' => 'ledger_currency_mismatch'],
            ['control' => 'ledger_credit_total', 'reason' => 'ledger_currency_mismatch']], $built['unavailable']);
        self::assertSame('unverified', $this->compareUnavailable($built)['status']);
    }

    public function testUnknownCurrencyPrecisionYieldsNoScopeNeverZero(): void {
        $built = $this->destinationScopes(['compatible' => true, 'debit' => '100', 'credit' => '40'], null);
        self::assertSame([], $built['scopes']);
        self::assertSame([['control' => 'ledger_debit_total', 'reason' => 'unknown_currency_precision'],
            ['control' => 'ledger_credit_total', 'reason' => 'unknown_currency_precision']], $built['unavailable']);
        self::assertSame('unverified', $this->compareUnavailable($built)['status']);
    }

    public function testOnlyThePhpIntMinimumIsNotNegatable(): void {
        self::assertFalse($this->call('negatable', ['min_amount' => (string)PHP_INT_MIN]));
        self::assertFalse($this->call('negatable', ['min_amount' => PHP_INT_MIN]));
        self::assertTrue($this->call('negatable', ['min_amount' => (string)(PHP_INT_MIN + 1)]));
        self::assertTrue($this->call('negatable', ['min_amount' => null]));
    }

    public function testMinimumIntegerAmountMakesCreditUnavailableNotZero(): void {
        // state() records money_overflow for the credit side when MIN(amount) is
        // PHP_INT_MIN, because that amount cannot be negated exactly.
        $built = $this->destinationScopes(['compatible' => true, 'debit' => '100', 'credit' => null,
            'creditReason' => 'money_overflow']);
        self::assertSame([['name' => 'ledger_debit_total', 'minor' => '100']], $built['scopes'][0]['controls']);
        self::assertSame([['control' => 'ledger_credit_total', 'reason' => 'money_overflow']], $built['unavailable']);
        $result = $this->compareUnavailable($built);
        self::assertSame('unverified', $result['status']);
        self::assertSame('missing_control', $result['diagnostics'][0]['code']);
    }

    #[DataProvider('nonCanonicalSums')]
    public function testNonCanonicalSumIsUnavailableNotZero(mixed $sum): void {
        self::assertNull($this->call('canonicalTotal', $sum));
        $built = $this->destinationScopes(['compatible' => true, 'debit' => null, 'credit' => null,
            'debitReason' => 'money_overflow', 'creditReason' => 'money_overflow']);
        self::assertSame([], $built['scopes'][0]['controls']);
        self::assertSame([['control' => 'ledger_debit_total', 'reason' => 'money_overflow'],
            ['control' => 'ledger_credit_total', 'reason' => 'money_overflow']], $built['unavailable']);
        self::assertSame('unverified', $this->compareUnavailable($built)['status']);
    }

    public static function nonCanonicalSums(): array {
        return [['1.5'], ['-3'], ['007'], ['1e3'], ['9.2233720368548E+18'], [''], [1.5],
            ['100000000000000000000000000000000000000']];
    }

    public function testCanonicalTotalsAndAbsentSumAreExactZeroOrDigits(): void {
        self::assertSame('0', $this->call('canonicalTotal', null));
        self::assertSame('0', $this->call('canonicalTotal', 0));
        self::assertSame('1603', $this->call('canonicalTotal', '1603'));
        self::assertSame('9223372036854775807', $this->call('canonicalTotal', PHP_INT_MAX));
    }

    // Budget exhaustion (ledger_report_busy, HTTP 429 with Retry-After) cannot be
    // unit tested here: LedgerQueryBudget needs OCP\IDBConnection, which this
    // suite does not provide, and FinanceApi is final. It is covered by
    // tests/ci/check-ledger-budget.php, which requests /ledger-controls while the
    // workspace admission slots are held (429) and again after release (200).

    /** Scales 0 (JPY), 2 (BRL) and 3 (KWD): 5000 + 1234 = 6234 debit, 0 credit, etc. */
    #[DataProvider('scales')]
    public function testSupportedScalesMatchOnlyInTheirOwnScope(string $currency, int $scale, string $debit): void {
        $cutoff = LedgerControlService::cutoffLabel('2026-03-01');
        $controls = [['name' => 'ledger_debit_total', 'minor' => $debit], ['name' => 'ledger_credit_total', 'minor' => '0']];
        $comparator = new ControlTotalComparator();
        self::assertSame('matched', $comparator->compare($cutoff, $this->plan($scale, $currency),
            $this->side($cutoff, $controls, 'book-a', $scale, $currency),
            $this->side($cutoff, $controls, 'ledger-a', $scale, $currency))['status']);
        $wrong = $this->side($cutoff, $controls, 'ledger-a', $scale === 2 ? 3 : 2, $currency);
        self::assertSame('unverified', $comparator->compare($cutoff, $this->plan($scale, $currency),
            $this->side($cutoff, $controls, 'book-a', $scale, $currency), $wrong)['status']);
    }

    public static function scales(): array {
        return [['JPY', 0, '6234'], ['BRL', 2, '1603'], ['KWD', 3, '14346']];
    }
}
