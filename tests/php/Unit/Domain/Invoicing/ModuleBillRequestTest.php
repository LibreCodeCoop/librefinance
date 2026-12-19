<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Invoicing;

use DomainException;
use OCA\LibreFinance\Domain\Invoicing\InvoiceService;
use OCA\LibreFinance\Domain\Invoicing\ModuleBillRequest;
use OCA\LibreFinance\Domain\Invoicing\TaxCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ModuleBillRequestTest extends TestCase {
    /** @return array<string,mixed> */
    private static function bill(array $override = []): array {
        return array_replace([
            'contactId' => 7, 'number' => 'pdc_2026-03_member-1', 'issueOn' => '2026-04-01', 'dueOn' => '2026-04-10',
            'categoryId' => 3, 'country' => 'br', 'reference' => 'run:42',
            'notes' => "Produção 2026-03\nBase 1.000,00",
            'lines' => [
                ['description' => 'Bruto produção', 'amountMinor' => 100000, 'withholdings' => [
                    ['code' => 'INSS', 'label' => 'INSS retido', 'amountMinor' => 11000],
                    ['code' => 'IRPF', 'label' => 'IRPF retido', 'amountMinor' => 5000, 'rateBps' => 750],
                ]],
                ['description' => 'Ajuda de custo', 'amountMinor' => 2000],
                ['description' => 'Adiantamento', 'amountMinor' => -3000],
            ],
        ], $override);
    }

    public function testCanonicalFormIsStableAndHashedOverTheWholeRequest(): void {
        $a = ModuleBillRequest::normalize([self::bill()], 'BRL');
        $b = ModuleBillRequest::normalize([self::bill(['number' => ' PDC_2026-03_MEMBER-1 ', 'country' => 'BR'])], 'BRL');
        self::assertSame($a, $b, 'case and padding of number and country are canonical');
        self::assertSame('PDC_2026-03_MEMBER-1', $a['bills'][0]['number']);
        self::assertSame('BRL', $a['bills'][0]['currency']);
        self::assertSame(0, $a['bills'][0]['lines'][0]['withholdings'][0]['rateBps']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $a['hash']);
        $changed = ModuleBillRequest::normalize([self::bill(['dueOn' => '2026-04-11'])], 'BRL');
        self::assertNotSame($a['hash'], $changed['hash'], 'any payload change changes the hash');
        $other = ModuleBillRequest::normalize([self::bill()], 'USD');
        self::assertNotSame($a['hash'], $other['hash'], 'the book currency is part of the request');
    }

    public function testNativeLinesCarryRecordedWithholdingsAndSignedAdjustments(): void {
        $bill = ModuleBillRequest::normalize([self::bill()], 'BRL')['bills'][0];
        $lines = ModuleBillRequest::nativeLines($bill);
        self::assertSame(['description' => 'Bruto produção', 'quantity' => 1, 'unitPriceMinor' => 100000,
            'discountMinor' => 0, 'recordedWithholdings' => [
                ['source_id' => 'L1:INSS', 'tax_id' => 'INSS', 'label' => 'INSS retido', 'rate_bps' => 0, 'amount_minor' => 11000],
                ['source_id' => 'L1:IRPF', 'tax_id' => 'IRPF', 'label' => 'IRPF retido', 'rate_bps' => 750, 'amount_minor' => 5000],
            ]], $lines[0]);
        self::assertSame(['description' => 'Ajuda de custo', 'quantity' => 1, 'unitPriceMinor' => 2000,
            'taxRuleId' => null], $lines[1]);
        self::assertSame(['description' => 'Adiantamento', 'quantity' => -1, 'unitPriceMinor' => 3000,
            'taxRuleIds' => [], 'discountMinor' => 0], $lines[2]);
        // The native calculators accept exactly these shapes.
        TaxCalculator::validateRecordedWithholdings($lines[0]['recordedWithholdings']);
        $withheld = TaxCalculator::calculateRecordedWithholding(1, 100000, 0, $lines[0]['recordedWithholdings']);
        self::assertSame(84000, $withheld['totalMinor']);
        self::assertSame(-3000, TaxCalculator::calculateHistoricalAdjustment(-1, 3000)['totalMinor']);
    }

    /** @return array<string,array{\Closure():mixed,string}> */
    public static function invalidRequests(): array {
        $one = static fn(array $override): \Closure => static fn() => ModuleBillRequest::normalize([self::bill($override)], 'BRL');
        $line = static fn(array $line): \Closure => $one(['lines' => [$line]]);
        return [
            'empty request' => [static fn() => ModuleBillRequest::normalize([], 'BRL'), 'invalid_module_bills'],
            'not a list' => [static fn() => ModuleBillRequest::normalize(['a' => self::bill()], 'BRL'), 'invalid_module_bills'],
            'too many bills' => [static fn() => ModuleBillRequest::normalize(array_fill(0, ModuleBillRequest::MAX_BILLS + 1,
                self::bill()), 'BRL'), 'invalid_module_bills'],
            'duplicate number' => [static fn() => ModuleBillRequest::normalize([self::bill(),
                self::bill(['number' => 'PDC_2026-03_member-1'])], 'BRL'), 'duplicate_bill_number'],
            'unknown key' => [$one(['status' => 'paid']), 'invalid_module_bill'],
            'missing contact' => [$one(['contactId' => 0]), 'contact_required'],
            'string contact' => [$one(['contactId' => '7']), 'contact_required'],
            'missing category' => [$one(['categoryId' => null]), 'category_required'],
            'foreign currency' => [$one(['currency' => 'USD']), 'bill_currency_mismatch'],
            'invalid number' => [$one(['number' => 'PDC#1']), 'invalid_invoice_number'],
            'impossible date' => [$one(['issueOn' => '2026-02-30']), 'invalid_date'],
            'due before issue' => [$one(['dueOn' => '2026-03-31']), 'invalid_invoice_period'],
            'invalid country' => [$one(['country' => 'BRA']), 'invalid_invoice_jurisdiction'],
            'control character in reference' => [$one(['reference' => "run\t42"]), 'invalid_module_reference'],
            'long reference' => [$one(['reference' => str_repeat('r', 81)]), 'invalid_module_reference'],
            'control character in notes' => [$one(['notes' => "a\x07b"]), 'invalid_module_notes'],
            'no lines' => [$one(['lines' => []]), 'invalid_invoice_lines'],
            'too many lines' => [$one(['lines' => array_fill(0, ModuleBillRequest::MAX_LINES + 1,
                ['description' => 'x', 'amountMinor' => 1])]), 'invalid_invoice_lines'],
            'empty description' => [$line(['description' => ' ', 'amountMinor' => 1]), 'invalid_invoice_lines'],
            'unknown line key' => [$line(['description' => 'x', 'amountMinor' => 1, 'taxRuleId' => 5]), 'invalid_invoice_lines'],
            'zero amount' => [$line(['description' => 'x', 'amountMinor' => 0]), 'invalid_line_amount'],
            'float amount' => [$line(['description' => 'x', 'amountMinor' => 1.5]), 'invalid_line_amount'],
            'amount above ceiling' => [$line(['description' => 'x', 'amountMinor' => TaxCalculator::MAX_MINOR + 1]), 'invalid_line_amount'],
            'only adjustments' => [$line(['description' => 'x', 'amountMinor' => -1]), 'invalid_invoice_total'],
            'withholding equals the payable' => [$line(['description' => 'x', 'amountMinor' => 100,
                'withholdings' => [['code' => 'IRPF', 'label' => 'IRPF', 'amountMinor' => 100]]]), 'invalid_invoice_total'],
            'withholding above the line' => [$line(['description' => 'x', 'amountMinor' => 100,
                'withholdings' => [['code' => 'IRPF', 'label' => 'IRPF', 'amountMinor' => 101]]]), 'invalid_module_withholding'],
            'withholding on an adjustment' => [$line(['description' => 'x', 'amountMinor' => -100,
                'withholdings' => [['code' => 'IRPF', 'label' => 'IRPF', 'amountMinor' => 1]]]), 'invalid_module_withholding'],
            'duplicate withholding code' => [$line(['description' => 'x', 'amountMinor' => 100, 'withholdings' => [
                ['code' => 'IRPF', 'label' => 'IRPF', 'amountMinor' => 1], ['code' => 'IRPF', 'label' => 'IRPF', 'amountMinor' => 1]]]),
                'invalid_module_withholding'],
            'zero withholding' => [$line(['description' => 'x', 'amountMinor' => 100,
                'withholdings' => [['code' => 'IRPF', 'label' => 'IRPF', 'amountMinor' => 0]]]), 'invalid_module_withholding'],
            'invalid withholding code' => [$line(['description' => 'x', 'amountMinor' => 100,
                'withholdings' => [['code' => 'IR PF', 'label' => 'IRPF', 'amountMinor' => 1]]]), 'invalid_module_withholding'],
            'rate out of range' => [$line(['description' => 'x', 'amountMinor' => 100,
                'withholdings' => [['code' => 'IRPF', 'label' => 'IRPF', 'amountMinor' => 1, 'rateBps' => 100001]]]),
                'invalid_module_withholding'],
            'unknown withholding key' => [$line(['description' => 'x', 'amountMinor' => 100,
                'withholdings' => [['code' => 'IRPF', 'label' => 'IRPF', 'amountMinor' => 1, 'taxRuleId' => 1]]]),
                'invalid_module_withholding'],
        ];
    }

    /** @param \Closure():mixed $call */
    #[DataProvider('invalidRequests')]
    public function testInvalidRequestsAreRejectedBeforeAnyWrite(\Closure $call, string $code): void {
        try {
            $call();
            self::fail('invalid request accepted');
        } catch (DomainException $e) {
            self::assertSame($code, $e->getMessage());
        }
    }

    /** @return array<string,array{string,bool}> */
    public static function keys(): array {
        return ['too short' => ['short-key-1', false], 'shortest' => ['run:2026-03:1', true],
            'longest' => [str_repeat('k', 64), true], 'too long' => [str_repeat('k', 65), false],
            'space' => ['run 2026-03 01', false], 'slash' => ['run/2026-03/01', false]];
    }

    #[DataProvider('keys')]
    public function testIdempotencyKeyShapeMatchesTheJournalKeys(string $key, bool $valid): void {
        try {
            ModuleBillRequest::assertKey($key);
            self::assertTrue($valid);
        } catch (DomainException $e) {
            self::assertFalse($valid);
            self::assertSame('invalid_idempotency_key', $e->getMessage());
        }
    }

    /** The write path is one transaction that decides a replay first and locks periods before writing. */
    public function testCreateDecidesReplayBeforePeriodsAndWritesInOneTransaction(): void {
        $method = new \ReflectionMethod(InvoiceService::class, 'createModuleBills');
        $file = file((string)$method->getFileName());
        $body = implode('', array_slice($file, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
        $begin = strpos($body, 'beginTransaction()');
        $replay = strpos($body, 'replayModuleBills(');
        $period = strpos($body, 'lockPeriodClosed(');
        $draft = strpos($body, 'createDraft(');
        $issue = strpos($body, '$this->issue(');
        $map = strpos($body, "insert('lfi_module_docs'");
        self::assertNotFalse($begin);
        self::assertTrue($begin < $replay && $replay < $period && $period < $draft && $draft < $issue && $issue < $map);
        self::assertSame(1, substr_count($body, 'beginTransaction()'));
        $normalize = strpos($body, 'ModuleBillRequest::normalize(');
        $nested = strpos($body, '$nested=$this->db->inTransaction()');
        self::assertTrue($normalize !== false && $nested !== false && $normalize < $begin && $nested < $begin,
            'the service hashes the request itself and records the caller transaction before opening its own');
        self::assertStringContainsString('if(!$nested && ', $body, 'no re-read or replay inside a caller transaction');
        self::assertStringContainsString("createDraft(\$spaceId,(string)\$bill['number'],'bill'", $body);
        self::assertStringContainsString('[],false,true)', $body, 'a module bill is live (not historical) with recorded amounts');
        self::assertStringContainsString("requireDocumentCategory(\$spaceId,self::MODULE,(int)\$bill['categoryId'],'bill')", $body,
            'live classification: active leaf category');
    }

    /** Each bill a void cancels is audited with the module and the key. */
    public function testVoidAuditsEachCancelledBill(): void {
        $method = new \ReflectionMethod(InvoiceService::class, 'voidModuleBills');
        $file = file((string)$method->getFileName());
        $body = implode('', array_slice($file, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
        $skip = strpos($body, 'self::CANCELLED){continue;}');
        $cancel = strpos($body, '$this->cancel(');
        $audit = strpos($body, "'invoice.module_bill_voided'");
        self::assertTrue($skip !== false && $cancel !== false && $audit !== false && $skip < $cancel && $cancel < $audit);
        self::assertStringContainsString("\$moduleId.' '.\$key", $body);
    }
}
