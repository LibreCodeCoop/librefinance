<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Documents;

use OCA\LibreFinance\Domain\Documents\InvoicePdfTemplate;
use PHPUnit\Framework\TestCase;

final class InvoicePdfTemplateTest extends TestCase {
    /** @param array<string,mixed> $over @return array<string,mixed> */
    private static function model(array $over = []): array {
        return $over + ['language' => 'pt_BR', 'number' => 'F-1', 'status' => 'issued', 'version' => 2, 'issueOn' => '2026-12-05',
            'dueOn' => '2027-01-04', 'currency' => 'BRL', 'precision' => 2,
            'issuer' => ['name' => 'Emissora <b>', 'tradeName' => null, 'taxId' => null, 'municipalRegistration' => null,
                'stateRegistration' => null, 'address' => [], 'contact' => []],
            'customer' => ['name' => 'Cliente & filhos', 'taxId' => null, 'address' => [], 'contact' => []],
            'lines' => [['description' => '<script>x</script>', 'quantity' => 2, 'unitPriceMinor' => 5000, 'discountMinor' => 0, 'taxes' => [],
                'totalMinor' => 10000]],
            'totals' => ['grossMinor' => 10000, 'discountMinor' => 0, 'baseMinor' => 10000, 'taxMinor' => 0, 'withheldMinor' => 0,
                'totalMinor' => 10000, 'paidMinor' => 0, 'dueMinor' => 10000],
            'payment' => ['charges' => [], 'bank' => ['holder' => null, 'bank' => null, 'iban' => null, 'account' => null, 'swift' => null,
                'details' => null]], 'notes' => null, 'footer' => null];
    }

    public function testEscapesEveryTextAndSaysItIsNotATaxDocument(): void {
        $html = InvoicePdfTemplate::html(self::model(), null);
        self::assertStringContainsString('&lt;script&gt;x&lt;/script&gt;', $html);
        self::assertStringContainsString('Emissora &lt;b&gt;', $html);
        self::assertStringContainsString('Cliente &amp; filhos', $html);
        self::assertStringNotContainsString('<script', $html);
        self::assertStringContainsString('não é um documento fiscal brasileiro', $html);
        self::assertStringContainsString('BRL 100,00', $html);
        self::assertStringNotContainsString('<img', $html);
        self::assertStringContainsString('<img', InvoicePdfTemplate::html(self::model(), 'data:image/png;base64,AA=='));
    }

    public function testMarksDraftsAndCancelledDocuments(): void {
        self::assertStringContainsString('RASCUNHO', InvoicePdfTemplate::html(self::model(['status' => 'draft']), null));
        self::assertStringContainsString('CANCELADA', InvoicePdfTemplate::html(self::model(['status' => 'cancelled']), null));
        self::assertStringContainsString('CANCELLED', InvoicePdfTemplate::html(self::model(['status' => 'cancelled', 'language' => 'en']), null));
        $issued = InvoicePdfTemplate::html(self::model(), null);
        self::assertStringNotContainsString('RASCUNHO', $issued);
        self::assertStringNotContainsString('CANCELADA', $issued);
    }

    public function testBothLanguagesHaveTheSameWords(): void {
        $words = (new \ReflectionClass(InvoicePdfTemplate::class))->getConstant('WORDS');
        self::assertSame(array_keys($words['pt_BR']), array_keys($words['en']));
    }
}
