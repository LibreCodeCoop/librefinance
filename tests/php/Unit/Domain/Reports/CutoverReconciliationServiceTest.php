<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Reports;

use DomainException;
use OCA\LibreFinance\Domain\Reports\CutoverReconciliationService;
use OCA\LibreFinance\Domain\Reports\LedgerControlService;
use OCA\LibreFinance\Domain\Reports\MigrationControlTotalsService;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CutoverReconciliationServiceTest extends TestCase {
    private const CUTOFF = '2026-03-31T00:00:00Z';

    private function source(array $overrides = [], array $drop = []): array {
        $values = array_merge(['receivable_outstanding' => '25000', 'payable_outstanding' => '7000',
            'ledger_debit_total' => '90000', 'ledger_credit_total' => '90000'], $overrides);
        $rows = [];
        foreach ($values as $name => $minor) {
            if (!in_array($name, $drop, true)) {
                $rows[] = ['name' => $name, 'minor' => $minor];
            }
        }
        return $rows;
    }

    private function ageing(?array $controls = null, array $diagnostics = []): array {
        $controls ??= [['name' => 'receivable_outstanding', 'minor' => '25000'],
            ['name' => 'payable_outstanding', 'minor' => '7000']];
        return ['cutoff' => self::CUTOFF, 'scopes' => [['workspaceId' => '7', 'currency' => 'BRL',
            'scale' => 2, 'controls' => $controls]], 'diagnostics' => $diagnostics, 'diagnosticsTruncated' => false];
    }

    private function ledger(?array $controls = null, array $unavailable = [], string $currency = 'BRL', ?int $scale = 2): array {
        $controls ??= [['name' => 'ledger_debit_total', 'minor' => '90000'],
            ['name' => 'ledger_credit_total', 'minor' => '90000']];
        return ['currency' => $currency, 'currencyPrecision' => $scale,
            'destination' => ['cutoff' => '2026-03-31T23:59:59Z', 'scopes' => [['workspaceId' => '7',
                'currency' => $currency, 'scale' => $scale ?? 2, 'controls' => $controls]]],
            'unavailable' => $unavailable];
    }

    private function outcome(array $source, array $ageing, array $ledger, string $currency = 'BRL', int $scale = 2): array {
        return CutoverReconciliationService::compose('7', 'legacy-1', $currency, $scale, self::CUTOFF,
            $source, $ageing, $ledger);
    }

    public function testExactMatchOfAllFourControls(): void {
        $result = $this->outcome($this->source(), $this->ageing(), $this->ledger());
        self::assertSame('matched', $result['status']);
        self::assertSame([], $result['diagnostics']);
        self::assertSame(['receivable_outstanding', 'payable_outstanding', 'ledger_debit_total', 'ledger_credit_total'],
            array_column($result['controls'], 'name'));
        self::assertSame(['matched', 'matched', 'matched', 'matched'], array_column($result['controls'], 'status'));
        self::assertSame(self::CUTOFF, $result['cutoff']);
        self::assertContains('no_accounting_equivalence', $result['limitations']);
    }

    public function testDiscrepancyIsDifferentForOnlyTheChangedControl(): void {
        $result = $this->outcome($this->source(['payable_outstanding' => '7001']), $this->ageing(), $this->ledger());
        self::assertSame('different', $result['status']);
        self::assertSame(['matched', 'different', 'matched', 'matched'], array_column($result['controls'], 'status'));
        self::assertSame('changed_control', $result['diagnostics'][0]['code']);
        self::assertStringNotContainsString('7001', json_encode($result['diagnostics']));
    }

    public function testMissingSourceEvidenceIsUnverifiedNotZero(): void {
        $result = $this->outcome($this->source([], ['ledger_credit_total']), $this->ageing(), $this->ledger());
        self::assertSame('unverified', $result['status']);
        self::assertSame('unverified', $result['controls'][3]['status']);
        self::assertSame('source_evidence_missing', $result['controls'][3]['reason']);
        $empty = $this->outcome([], $this->ageing(), $this->ledger());
        self::assertSame(['unverified', 'unverified', 'unverified', 'unverified'], array_column($empty['controls'], 'status'));
    }

    public function testMissingDestinationEvidenceIsUnverifiedNotZeroEvenWhenSourceIsZero(): void {
        $source = $this->source(['receivable_outstanding' => '0']);
        $ageing = $this->ageing([['name' => 'payable_outstanding', 'minor' => '7000']], [
            ['code' => 'unverified_control', 'control' => 'receivable_outstanding', 'currency' => 'BRL',
                'scale' => 2, 'reason' => 'imported_balance_without_settlements', 'count' => 1, 'obligationIds' => [3]]]);
        $result = $this->outcome($source, $ageing, $this->ledger());
        self::assertSame('unverified', $result['status']);
        self::assertSame('unverified', $result['controls'][0]['status']);
        self::assertSame('imported_balance_without_settlements', $result['controls'][0]['reason']);
        $ledger = $this->ledger([], [['control' => 'ledger_debit_total', 'reason' => 'money_overflow'],
            ['control' => 'ledger_credit_total', 'reason' => 'money_overflow']]);
        $result = $this->outcome($this->source(), $this->ageing(), $ledger);
        self::assertSame('money_overflow', $result['controls'][2]['reason']);
        $none = $this->outcome($this->source(), ['scopes' => [], 'diagnostics' => []], $this->ledger());
        self::assertSame('destination_evidence_missing', $none['controls'][0]['reason']);
    }

    public function testIncompatibleCurrencyAndScaleAreRejected(): void {
        foreach ([['USD', 2], ['BRL', 3]] as [$currency, $scale]) {
            try {
                $this->outcome($this->source(), $this->ageing(), $this->ledger(), $currency, $scale);
                self::fail('expected incompatibility');
            } catch (DomainException $e) {
                self::assertSame($currency === 'USD' ? 'incompatible_currency' : 'incompatible_scale', $e->getMessage());
            }
        }
        $this->expectExceptionMessage('incompatible_scale');
        $this->outcome($this->source(), $this->ageing(), $this->ledger(null, [], 'BRL', null));
    }

    public function testCutoffMustBeExplicitUtcMidnight(): void {
        foreach (['2026-03-31', '2026-03-31T12:00:00Z', '2026-02-30T00:00:00Z', ''] as $cutoff) {
            try {
                CutoverReconciliationService::validate('legacy-1', 'BRL', 2, $cutoff, []);
                self::fail('expected invalid_date for ' . $cutoff);
            } catch (DomainException $e) {
                self::assertSame('invalid_date', $e->getMessage());
            }
        }
        self::assertSame('2026-03-31', CutoverReconciliationService::validate('legacy-1', 'BRL', 2, self::CUTOFF, []));
    }

    #[DataProvider('malformed')]
    public function testMalformedInputIsRejected(string $workspace, string $currency, int $scale, array $controls, string $error): void {
        try {
            CutoverReconciliationService::validate($workspace, $currency, $scale, self::CUTOFF, $controls);
            self::fail('expected ' . $error);
        } catch (DomainException $e) {
            self::assertSame($error, $e->getMessage());
        }
    }

    public static function malformed(): array {
        $ok = [['name' => 'ledger_debit_total', 'minor' => '1']];
        return [
            'workspace' => ['', 'BRL', 2, $ok, 'invalid_source_workspace'],
            'currency' => ['w1', 'brl', 2, $ok, 'invalid_currency'],
            'scale' => ['w1', 'BRL', 10, $ok, 'invalid_scale'],
            'negative scale' => ['w1', 'BRL', -1, $ok, 'invalid_scale'],
            'non canonical minor' => ['w1', 'BRL', 2, [['name' => 'ledger_debit_total', 'minor' => '01']], 'invalid_source_controls'],
            'decimal minor' => ['w1', 'BRL', 2, [['name' => 'ledger_debit_total', 'minor' => '1.5']], 'invalid_source_controls'],
            'int minor' => ['w1', 'BRL', 2, [['name' => 'ledger_debit_total', 'minor' => 1]], 'invalid_source_controls'],
            'extra key' => ['w1', 'BRL', 2, [['name' => 'ledger_debit_total', 'minor' => '1', 'x' => 1]], 'invalid_source_controls'],
            'too many' => ['w1', 'BRL', 2, array_fill(0, 5, $ok[0]), 'invalid_source_controls'],
            'unsupported' => ['w1', 'BRL', 2, [['name' => 'bank_closing_balance', 'minor' => '1']], 'unsupported_source_control'],
            'not a list' => ['w1', 'BRL', 2, ['a' => $ok[0]], 'invalid_source_controls'],
        ];
    }

    private function reconcileWith(array $ledgerResults): array {
        $finance = $this->createStub(FinanceApi::class);
        $migration = $this->createStub(MigrationControlTotalsService::class);
        $migration->method('controls')->willReturn($this->ageing());
        $ledger = $this->createMock(LedgerControlService::class);
        $ledger->expects(self::exactly(2))->method('controls')->willReturnOnConsecutiveCalls(...$ledgerResults);
        $service = new CutoverReconciliationService($finance, $migration, $ledger);
        return $service->reconcile(7, 'legacy-1', 'BRL', 2, self::CUTOFF, $this->source());
    }

    #[DataProvider('badScales')]
    public function testScaleTextIsNeverCoerced(string $scale): void {
        $this->expectExceptionMessage('invalid_scale');
        CutoverReconciliationService::parseScale($scale);
    }

    public static function badScales(): array {
        return [['abc'], ['2.5'], [''], ['-1'], ['02'], [' 2']];
    }

    public function testCanonicalScaleIsAccepted(): void {
        self::assertSame(0, CutoverReconciliationService::parseScale('0'));
        self::assertSame(2, CutoverReconciliationService::parseScale('2'));
        self::assertSame(3, CutoverReconciliationService::parseScale(3));
    }

    public function testLedgerChangedBetweenReadsIsRejectedAsConflict(): void {
        $changed = $this->ledger([['name' => 'ledger_debit_total', 'minor' => '10500'],
            ['name' => 'ledger_credit_total', 'minor' => '10500']]);
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('ledger_report_changed');
        $this->reconcileWith([$this->ledger(), $changed]);
    }

    public function testStableLedgerReadsStillMatch(): void {
        $result = $this->reconcileWith([$this->ledger(), $this->ledger()]);
        self::assertSame('matched', $result['status']);
    }

    public function testDuplicateSourceControlIsAmbiguousNotMatched(): void {
        $source = $this->source();
        $source[] = ['name' => 'payable_outstanding', 'minor' => '7000'];
        $result = $this->outcome($source, $this->ageing(), $this->ledger());
        self::assertSame('unverified', $result['status']);
        self::assertSame('ambiguous_source_evidence', $result['controls'][1]['reason']);
    }
}
