<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Reports;

use DomainException;
use OCA\LibreFinance\Domain\Reports\MigrationControlTotalsService;
use OCA\LibreFinance\Import\Interchange\ControlTotalComparator;
use PHPUnit\Framework\TestCase;

final class MigrationControlTotalsServiceTest extends TestCase {
    private function scan(string $outstanding, int $verified = 1, array $unverified = [], array $ids = []): array {
        return ['outstanding' => $outstanding, 'verified' => $verified,
            'unverified' => $unverified, 'unverifiedIds' => $ids];
    }

    public function testDirectionsAreNeverNettedAndCurrenciesNeverSummed(): void {
        $shape = MigrationControlTotalsService::shape('7', '2026-03-31', [
            'receivable_outstanding' => ['BRL' => $this->scan('25000'), 'JPY' => $this->scan('500')],
            'payable_outstanding' => ['BRL' => $this->scan('7000'), 'KWD' => $this->scan('1500')],
        ]);
        self::assertSame([], $shape['diagnostics']);
        self::assertSame([
            ['workspaceId' => '7', 'currency' => 'BRL', 'scale' => 2, 'controls' => [
                ['name' => 'receivable_outstanding', 'minor' => '25000'],
                ['name' => 'payable_outstanding', 'minor' => '7000']]],
            ['workspaceId' => '7', 'currency' => 'JPY', 'scale' => 0, 'controls' => [
                ['name' => 'receivable_outstanding', 'minor' => '500'],
                ['name' => 'payable_outstanding', 'minor' => '0']]],
            ['workspaceId' => '7', 'currency' => 'KWD', 'scale' => 3, 'controls' => [
                ['name' => 'receivable_outstanding', 'minor' => '0'],
                ['name' => 'payable_outstanding', 'minor' => '1500']]],
        ], $shape['scopes']);
    }

    public function testUnverifiedControlIsOmittedWithDiagnosticNotZero(): void {
        $shape = MigrationControlTotalsService::shape('7', '2026-03-31', [
            'receivable_outstanding' => ['BRL' => $this->scan('100', 2, [
                'cancelled_without_effective_date' => 1, 'settlement_history_incomplete' => 2], [4, 9, 11])],
            'payable_outstanding' => ['BRL' => $this->scan('555')],
        ]);
        self::assertSame([['name' => 'payable_outstanding', 'minor' => '555']], $shape['scopes'][0]['controls']);
        self::assertSame([
            ['code' => 'unverified_control', 'control' => 'receivable_outstanding', 'currency' => 'BRL',
                'scale' => 2, 'reason' => 'cancelled_without_effective_date', 'count' => 1, 'obligationIds' => [4, 9, 11]],
            ['code' => 'unverified_control', 'control' => 'receivable_outstanding', 'currency' => 'BRL',
                'scale' => 2, 'reason' => 'settlement_history_incomplete', 'count' => 2, 'obligationIds' => [4, 9, 11]],
        ], $shape['diagnostics']);
        self::assertFalse($shape['diagnosticsTruncated']);
    }

    public function testVerifiedCancellationIsAZeroControlNotUnverified(): void {
        $cutoff = '2026-03-31T00:00:00Z';
        $plan = [['sourceWorkspaceId' => 'src', 'destinationWorkspaceId' => '7', 'currency' => 'BRL', 'scale' => 2,
            'requiredControls' => ['receivable_outstanding', 'payable_outstanding']]];
        $source = ['cutoff' => $cutoff, 'scopes' => [
            ['workspaceId' => 'src', 'currency' => 'BRL', 'scale' => 2, 'controls' => [
                ['name' => 'receivable_outstanding', 'minor' => '0'],
                ['name' => 'payable_outstanding', 'minor' => '700']]]]];
        // Two verified cancelled titles contribute exactly zero and no diagnostic.
        $verified = ['outstanding' => '0', 'verified' => 2, 'verifiedCancelled' => 2,
            'unverified' => [], 'unverifiedIds' => []];
        $shape = MigrationControlTotalsService::shape('7', $cutoff, [
            'receivable_outstanding' => ['BRL' => $verified],
            'payable_outstanding' => ['BRL' => $this->scan('700')],
        ]);
        self::assertSame([], $shape['diagnostics']);
        self::assertSame([['name' => 'receivable_outstanding', 'minor' => '0'],
            ['name' => 'payable_outstanding', 'minor' => '700']], $shape['scopes'][0]['controls']);
        $comparator = new ControlTotalComparator();
        self::assertSame('matched', $comparator->compare($cutoff, $plan, $source,
            ['cutoff' => $cutoff, 'scopes' => $shape['scopes']])['status']);
    }

    public function testUnverifiedCancellationReasonsOmitTheControl(): void {
        $shape = MigrationControlTotalsService::shape('7', '2026-03-31', [
            'receivable_outstanding' => ['BRL' => $this->scan('0', 1, [
                'cancelled_without_effective_date' => 1, 'cancelled_without_verified_evidence' => 1], [5, 6])],
            'payable_outstanding' => ['BRL' => $this->scan('0')],
        ]);
        self::assertSame([['name' => 'payable_outstanding', 'minor' => '0']], $shape['scopes'][0]['controls']);
        self::assertSame(['cancelled_without_effective_date', 'cancelled_without_verified_evidence'],
            array_column($shape['diagnostics'], 'reason'));
        self::assertSame([5, 6], $shape['diagnostics'][1]['obligationIds']);
    }

    public function testUnknownScaleIsUnverifiedAndOmittedFromScopes(): void {
        $shape = MigrationControlTotalsService::shape('7', '2026-03-31', [
            'receivable_outstanding' => ['XXX' => $this->scan('5')],
            'payable_outstanding' => [],
        ]);
        self::assertSame([], $shape['scopes']);
        self::assertSame('unsupported_currency_scale', $shape['diagnostics'][0]['reason']);
        self::assertNull($shape['diagnostics'][0]['scale']);
    }

    public function testDiagnosticsAreBoundedAndFlagged(): void {
        $receivable = [];
        $codes = ['AUD', 'BRL', 'CAD', 'CHF', 'CLP', 'CNY', 'EUR', 'GBP', 'JPY', 'KWD', 'USD'];
        foreach ($codes as $code) {
            $receivable[$code] = $this->scan('0', 0, ['a' => 1, 'b' => 1, 'c' => 1, 'd' => 1,
                'e' => 1, 'f' => 1, 'g' => 1, 'h' => 1, 'i' => 1, 'j' => 1], [1]);
        }
        $shape = MigrationControlTotalsService::shape('7', '2026-03-31', ['receivable_outstanding' => $receivable]);
        self::assertCount(100, $shape['diagnostics']);
        self::assertTrue($shape['diagnosticsTruncated']);
        self::assertSame('AUD', $shape['diagnostics'][0]['currency']);
    }

    public function testOversizedScopeSetIsRejected(): void {
        $payable = [];
        for ($i = 0; $i < 257; $i++) {
            $payable[sprintf('%c%c%c', 65 + intdiv($i, 676) % 26, 65 + intdiv($i, 26) % 26, 65 + $i % 26)] = $this->scan('1');
        }
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('ageing_scope_too_large');
        MigrationControlTotalsService::shape('7', '2026-03-31', ['payable_outstanding' => $payable]);
    }

    public function testComparatorMatchesDiffersAndReportsMissingEvidence(): void {
        $cutoff = '2026-03-31T00:00:00Z';
        $plan = [['sourceWorkspaceId' => 'src', 'destinationWorkspaceId' => '7', 'currency' => 'BRL', 'scale' => 2,
            'requiredControls' => ['receivable_outstanding', 'payable_outstanding']]];
        $source = fn(string $receivable): array => ['cutoff' => $cutoff, 'scopes' => [
            ['workspaceId' => 'src', 'currency' => 'BRL', 'scale' => 2, 'controls' => [
                ['name' => 'receivable_outstanding', 'minor' => $receivable],
                ['name' => 'payable_outstanding', 'minor' => '7000']]]]];
        // The comparator accepts only cutoff and scopes; diagnostics stay outside.
        $side = static fn(array $shape): array => ['cutoff' => $shape['cutoff'], 'scopes' => $shape['scopes']];
        $destination = $side(MigrationControlTotalsService::shape('7', $cutoff, [
            'receivable_outstanding' => ['BRL' => $this->scan('25000')],
            'payable_outstanding' => ['BRL' => $this->scan('7000')],
        ]));
        $comparator = new ControlTotalComparator();
        self::assertSame('matched', $comparator->compare($cutoff, $plan, $source('25000'), $destination)['status']);
        $different = $comparator->compare($cutoff, $plan, $source('25001'), $destination);
        self::assertSame('different', $different['status']);
        self::assertSame('changed_control', $different['diagnostics'][0]['code']);
        $unverified = $side(MigrationControlTotalsService::shape('7', $cutoff, [
            'receivable_outstanding' => ['BRL' => $this->scan('0', 1, ['settlement_history_incomplete' => 1], [3])],
            'payable_outstanding' => ['BRL' => $this->scan('7000')],
        ]));
        $result = $comparator->compare($cutoff, $plan, $source('25000'), $unverified);
        self::assertSame('unverified', $result['status']);
        self::assertSame('missing_control', $result['diagnostics'][0]['code']);
    }

    public function testLedgerBackedBankClosingBalanceIsAControlAndCanBeNegative(): void {
        $cutoff = '2026-03-31T00:00:00Z';
        $bank = ['currency' => 'BRL', 'precision' => 2, 'minor' => '-1250', 'reason' => null];
        $shape = MigrationControlTotalsService::shape('7', $cutoff, [
            'receivable_outstanding' => ['BRL' => $this->scan('25000')],
            'payable_outstanding' => ['BRL' => $this->scan('7000')],
        ], $bank);
        self::assertSame([], $shape['diagnostics']);
        self::assertSame([
            ['name' => 'receivable_outstanding', 'minor' => '25000'],
            ['name' => 'payable_outstanding', 'minor' => '7000'],
            ['name' => 'bank_closing_balance', 'minor' => '-1250'],
        ], $shape['scopes'][0]['controls']);

        $plan = [['sourceWorkspaceId' => 'src', 'destinationWorkspaceId' => '7', 'currency' => 'BRL', 'scale' => 2,
            'requiredControls' => ['receivable_outstanding', 'payable_outstanding', 'bank_closing_balance']]];
        $source = fn(string $minor): array => ['cutoff' => $cutoff, 'scopes' => [
            ['workspaceId' => 'src', 'currency' => 'BRL', 'scale' => 2, 'controls' => [
                ['name' => 'receivable_outstanding', 'minor' => '25000'],
                ['name' => 'payable_outstanding', 'minor' => '7000'],
                ['name' => 'bank_closing_balance', 'minor' => $minor]]]]];
        $destination = ['cutoff' => $shape['cutoff'], 'scopes' => $shape['scopes']];
        $comparator = new ControlTotalComparator();
        self::assertSame('matched', $comparator->compare($cutoff, $plan, $source('-1250'), $destination)['status']);
        self::assertSame('different', $comparator->compare($cutoff, $plan, $source('1250'), $destination)['status']);
    }

    public function testUnavailableBankClosingBalanceIsOmittedWithDiagnosticNotZero(): void {
        $shape = MigrationControlTotalsService::shape('7', '2026-03-31T00:00:00Z', [
            'receivable_outstanding' => ['BRL' => $this->scan('0', 0)],
            'payable_outstanding' => ['BRL' => $this->scan('0', 0)],
        ], ['currency' => 'BRL', 'precision' => 2, 'minor' => null, 'reason' => 'ledger_currency_mismatch']);
        foreach ($shape['scopes'][0]['controls'] as $control) {
            self::assertNotSame('bank_closing_balance', $control['name']);
        }
        self::assertSame([['code' => 'unverified_control', 'control' => 'bank_closing_balance', 'currency' => 'BRL',
            'scale' => 2, 'reason' => 'ledger_currency_mismatch', 'count' => 0, 'obligationIds' => []]],
            $shape['diagnostics']);
    }

    public function testBankClosingBalanceInAScanFreeCurrencyStillCreatesItsOwnScope(): void {
        $shape = MigrationControlTotalsService::shape('7', '2026-03-31T00:00:00Z', [],
            ['currency' => 'BRL', 'precision' => 2, 'minor' => '0', 'reason' => null]);
        self::assertSame('0', $shape['scopes'][0]['controls'][2]['minor']);
        self::assertSame('bank_closing_balance', $shape['scopes'][0]['controls'][2]['name']);
    }
}
