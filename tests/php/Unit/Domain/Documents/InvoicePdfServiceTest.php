<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Documents;

use OCA\LibreFinance\Domain\Documents\InvoicePdfService;
use PHPUnit\Framework\TestCase;

final class InvoicePdfServiceTest extends TestCase {
    public function testComposesTheStoredTotalsWithoutRecalculatingThem(): void {
        $invoice = ['number' => 'F/1', 'status' => 'partially_paid', 'issue_on' => '2026-12-05', 'due_on' => '2027-01-04', 'currency' => 'JPY',
            'subtotal_minor' => 900, 'tax_minor' => 90, 'withheld_minor' => 9, 'total_minor' => 981, 'paid_minor' => 81,
            'historical_paid_minor' => 100, 'remaining_minor' => 800];
        $lines = [['description' => 'a', 'quantity' => 2, 'unit_price_minor' => 500, 'total_minor' => 981,
            'tax_snapshot' => ['discountMinor' => 100, 'rules' => [['label' => 'VAT'], ['code' => 'WH']]]],
            ['description' => 'b', 'quantity' => 1, 'unit_price_minor' => 0, 'total_minor' => 0, 'tax_snapshot' => null]];
        $issuer = ['name' => 'E', 'address' => [], 'contact' => []];
        $customer = ['name' => 'C', 'email' => 'c@example.test', 'profile' => ['billingAddress' => ['city' => 'Lisboa', 'country' => 'PT']]];
        $model = InvoicePdfService::compose(['invoice' => $invoice, 'lines' => $lines], $issuer, $customer, 'en',
            ['charges' => [], 'bank' => []], null, 'f');
        self::assertSame(['grossMinor' => 1000, 'discountMinor' => 100, 'baseMinor' => 900, 'taxMinor' => 90, 'withheldMinor' => 9,
            'totalMinor' => 981, 'paidMinor' => 181, 'dueMinor' => 800], $model['totals']);
        self::assertSame(0, $model['precision']);
        self::assertSame(['VAT', 'WH'], $model['lines'][0]['taxes']);
        self::assertSame([], $model['lines'][1]['taxes']);
        self::assertSame(['Lisboa, PT'], $model['customer']['address']);
        self::assertSame(['c@example.test'], $model['customer']['contact']);
    }

    public function testFileNamesAreSafeAndSayTheVersion(): void {
        $model = ['number' => '../FAT 1/ç', 'language' => 'pt_BR', 'status' => 'issued', 'version' => 3];
        self::assertSame('fatura-FAT-1-v3.pdf', InvoicePdfService::fileName($model));
        self::assertSame('invoice-FAT-1-draft.pdf', InvoicePdfService::fileName(['language' => 'en', 'status' => 'draft', 'version' => null] + $model));
    }
}
