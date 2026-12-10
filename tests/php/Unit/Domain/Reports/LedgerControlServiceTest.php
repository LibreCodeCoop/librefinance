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
