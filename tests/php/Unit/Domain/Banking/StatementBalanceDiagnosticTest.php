<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Banking;

use DomainException;
use OCA\LibreFinance\Domain\Banking\StatementBalanceDiagnostic;
use PHPUnit\Framework\TestCase;

/**
 * Synthetic BRL fixture, hand calculated in minor units:
 * opening 100000 + salary 50000 - transfer leg 20000 - fee 1500 = closing 128500.
 */
final class StatementBalanceDiagnosticTest extends TestCase {
    private function statement(array $override = []): array {
        return array_replace([
            'account_id' => 'acc-1',
            'currency' => 'BRL',
            'precision' => 2,
            'cutoff' => '2026-11-30',
            'statementPeriod' => ['from' => '2026-11-01', 'through' => '2026-11-30'],
            'ledgerBalance' => ['date' => '2026-11-30', 'amount_minor' => 128500, 'currency' => 'BRL'],
            'availableBalance' => ['date' => '2026-11-30', 'amount_minor' => 120000, 'currency' => 'BRL'],
            'openingBalance' => ['date' => '2026-11-01', 'amount_minor' => 100000, 'currency' => 'BRL'],
        ], $override);
    }

    private function book(array $override = []): array {
        return array_replace([
            'account_id' => 'acc-1',
            'currency' => 'BRL',
            'precision' => 2,
            'cutoff' => '2026-11-30',
            'balance_minor' => 130000,
            'opening_date' => '2026-11-01',
            'opening_minor' => 100000,
        ], $override);
    }

    private function fee(): array {
        return ['id' => 'fee-1', 'account_id' => 'acc-1', 'amount_minor' => -1500,
            'side' => 'statement_only'];
    }

    public function testPendingFeeExplainsDifferenceExactly(): void {
        $r = StatementBalanceDiagnostic::compare($this->statement(), $this->book(), [$this->fee()]);
        self::assertSame('matched', $r['status']);
        self::assertSame(-1500, $r['difference_minor']);
        self::assertSame(-1500, $r['pending_statement_only_minor']);
        self::assertSame(0, $r['unresolved_difference_minor']);
        self::assertSame(0, $r['opening']['difference_minor']);
        self::assertFalse($r['certified']);
        self::assertFalse($r['period_closed']);
        self::assertNull($r['adjustment']);
        self::assertSame(120000, $r['available_balance']['amount_minor']);
        self::assertSame(128500, $r['statement_balance_minor']);
    }

    public function testUnexplainedDifferenceIsSignedAndNotAdjusted(): void {
        $r = StatementBalanceDiagnostic::compare($this->statement(), $this->book());
        self::assertSame('difference', $r['status']);
        self::assertSame(-1500, $r['unresolved_difference_minor']);
        self::assertNull($r['adjustment']);
    }

    public function testLedgerOnlyEvidenceIsSeparateAndSigned(): void {
        $cheque = ['id' => 'chq-1', 'account_id' => 'acc-1', 'amount_minor' => -3000,
            'side' => 'ledger_only'];
        $r = StatementBalanceDiagnostic::compare($this->statement(),
            $this->book(['balance_minor' => 127000]), [$this->fee(), $cheque]);
        self::assertSame(1500, $r['difference_minor']);
        self::assertSame(-3000, $r['pending_ledger_only_minor']);
        self::assertSame(0, $r['unresolved_difference_minor']);
        self::assertSame('matched', $r['status']);
    }

    public function testSingleTransferLegIsCountedOnce(): void {
        $leg = ['id' => 'leg-1', 'account_id' => 'acc-1', 'amount_minor' => -20000,
            'side' => 'statement_only', 'transfer_id' => 't-1'];
        $r = StatementBalanceDiagnostic::compare($this->statement(['ledgerBalance' =>
            ['date' => '2026-11-30', 'amount_minor' => 110000, 'currency' => 'BRL']]),
            $this->book(['balance_minor' => 130000]), [$leg]);
        self::assertSame(-20000, $r['difference_minor']);
        self::assertSame(0, $r['unresolved_difference_minor']);
    }

    public function testDuplicateTransferLegIsRejected(): void {
        $leg = ['id' => 'leg-1', 'account_id' => 'acc-1', 'amount_minor' => -20000,
            'side' => 'statement_only', 'transfer_id' => 't-1'];
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('invalid_statement_pending');
        StatementBalanceDiagnostic::compare($this->statement(), $this->book(),
            [$leg, ['id' => 'leg-2'] + $leg]);
    }

    public function testMissingCheckpointIsUnknownNotZero(): void {
        $r = StatementBalanceDiagnostic::compare($this->statement(['ledgerBalance' => null]), $this->book());
        self::assertSame('unknown', $r['status']);
        self::assertNull($r['statement_balance_minor']);
        self::assertNull($r['difference_minor']);
        self::assertNull($r['unresolved_difference_minor']);
        self::assertContains('missing_statement_balance', $r['unknown_reasons']);
    }

    public function testMismatchedStatementDateIsUnknown(): void {
        $r = StatementBalanceDiagnostic::compare($this->statement(['ledgerBalance' =>
            ['date' => '2026-11-29', 'amount_minor' => 128500, 'currency' => 'BRL']]), $this->book());
        self::assertSame('unknown', $r['status']);
        self::assertContains('statement_date_mismatch', $r['unknown_reasons']);
        self::assertNull($r['difference_minor']);
    }

    public function testMismatchedBookEffectiveDateIsUnknown(): void {
        $r = StatementBalanceDiagnostic::compare($this->statement(), $this->book(['cutoff' => '2026-11-29']));
        self::assertSame('unknown', $r['status']);
        self::assertContains('book_effective_date_mismatch', $r['unknown_reasons']);
    }

    public function testIncompleteCoverageIsUnknown(): void {
        foreach ([null, ['from' => null, 'through' => '2026-11-30'],
            ['from' => '2026-11-01', 'through' => null],
            ['from' => '2026-11-01', 'through' => '2026-11-20']] as $period) {
            $r = StatementBalanceDiagnostic::compare(
                $this->statement(['statementPeriod' => $period]), $this->book());
            self::assertSame('unknown', $r['status']);
            self::assertContains('incomplete_statement_coverage', $r['unknown_reasons']);
        }
    }

    public function testMissingBookBalanceIsUnknownNotZero(): void {
        $r = StatementBalanceDiagnostic::compare($this->statement(), $this->book(['balance_minor' => null]));
        self::assertSame('unknown', $r['status']);
        self::assertNull($r['ledger_balance_minor']);
        self::assertContains('missing_book_balance', $r['unknown_reasons']);
    }

    public function testOpeningIsNeverInferred(): void {
        $r = StatementBalanceDiagnostic::compare($this->statement(['openingBalance' => null]), $this->book());
        self::assertNull($r['opening']['statement_minor']);
        self::assertNull($r['opening']['difference_minor']);
    }

    public function testRejectsUnrelatedAccountCurrencyAndPrecision(): void {
        $cases = [
            [$this->statement(), $this->book(['account_id' => 'acc-2'])],
            [$this->statement(), $this->book(['currency' => 'USD'])],
            [$this->statement(), $this->book(['precision' => 0])],
            [$this->statement(['precision' => 3]), $this->book(['precision' => 3])],
            [$this->statement(['ledgerBalance' =>
                ['date' => '2026-11-30', 'amount_minor' => 1, 'currency' => 'USD']]), $this->book()],
        ];
        foreach ($cases as [$s, $b]) {
            try {
                StatementBalanceDiagnostic::compare($s, $b);
                self::fail('Expected rejection');
            } catch (DomainException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testRejectsUnrelatedPendingAccount(): void {
        $this->expectException(DomainException::class);
        StatementBalanceDiagnostic::compare($this->statement(), $this->book(),
            [['account_id' => 'acc-2'] + $this->fee()]);
    }

    public function testRejectsOverflow(): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('invalid_statement_amount');
        StatementBalanceDiagnostic::compare($this->statement(['ledgerBalance' =>
            ['date' => '2026-11-30', 'amount_minor' => 9000000000001, 'currency' => 'BRL']]), $this->book());
    }

    public function testRunningSumsAreNotRangeCheckedOnlyTheFinalTotals(): void {
        $item = static fn (string $id, int $amount): array => ['id' => $id, 'account_id' => 'acc-1',
            'amount_minor' => $amount, 'side' => 'statement_only'];
        $r = StatementBalanceDiagnostic::compare(
            $this->statement(['ledgerBalance' => ['date' => '2026-11-30', 'amount_minor' => 5000000000000, 'currency' => 'BRL']]),
            $this->book(['balance_minor' => 0]),
            [$item('a', 5000000000000), $item('b', 5000000000000), $item('c', -5000000000000)]);
        self::assertSame('matched', $r['status']);
        self::assertSame(5000000000000, $r['difference_minor']);
        self::assertSame(5000000000000, $r['pending_statement_only_minor']);
        self::assertSame(0, $r['unresolved_difference_minor']);
    }

    public function testRejectsFinalPendingTotalOutOfRange(): void {
        $item = static fn (string $id): array => ['id' => $id, 'account_id' => 'acc-1',
            'amount_minor' => 5000000000000, 'side' => 'statement_only'];
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('invalid_statement_amount');
        // Raw difference 2e12 keeps the residual (2e12 - 1e13 = -8e12) in range,
        // so only the final pending-total guard can reject this input.
        StatementBalanceDiagnostic::compare(
            $this->statement(['ledgerBalance' => ['date' => '2026-11-30', 'amount_minor' => 2000000000000, 'currency' => 'BRL']]),
            $this->book(['balance_minor' => 0]), [$item('a'), $item('b')]);
    }

    public function testRejectsSingleMovementOutOfRange(): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('invalid_statement_amount');
        StatementBalanceDiagnostic::compare($this->statement(), $this->book(), [
            ['id' => 'big', 'account_id' => 'acc-1', 'amount_minor' => 9000000000001, 'side' => 'ledger_only'],
            // Offsetting in-range item keeps the total at 1, so only the
            // per-movement guard can raise the error.
            ['id' => 'other', 'account_id' => 'acc-1', 'amount_minor' => -9000000000000, 'side' => 'ledger_only']]);
    }

    public function testRejectsDifferenceOverflow(): void {
        $this->expectException(DomainException::class);
        StatementBalanceDiagnostic::compare($this->statement(['ledgerBalance' =>
            ['date' => '2026-11-30', 'amount_minor' => 9000000000000, 'currency' => 'BRL']]),
            $this->book(['balance_minor' => -9000000000000]));
    }

    public function testRejectsNonIntegerAmountAndInvalidDate(): void {
        foreach ([
            [$this->statement(['ledgerBalance' =>
                ['date' => '2026-11-30', 'amount_minor' => 12.5, 'currency' => 'BRL']]), $this->book()],
            [$this->statement(['cutoff' => '2026-02-30']), $this->book()],
        ] as [$s, $b]) {
            try {
                StatementBalanceDiagnostic::compare($s, $b);
                self::fail('Expected rejection');
            } catch (DomainException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testRepeatedCallsAreIdentical(): void {
        $a = StatementBalanceDiagnostic::compare($this->statement(), $this->book(), [$this->fee()]);
        $b = StatementBalanceDiagnostic::compare($this->statement(), $this->book(), [$this->fee()]);
        self::assertSame($a, $b);
    }
}
