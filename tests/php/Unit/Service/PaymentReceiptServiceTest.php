<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Service;

use DomainException;
use OCA\LibreFinance\Service\PaymentReceiptService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PaymentReceiptServiceTest extends TestCase {
    public function testOnlyTheEndOfACustomerDocumentIsPrinted(): void {
        self::assertSame('***4725', PaymentReceiptService::shortDocument('529.982.247-25'));
        self::assertSame('***34XY', PaymentReceiptService::shortDocument('AB 12.34-XY'));
    }

    public function testAMissingOrShortDocumentPrintsNothing(): void {
        self::assertNull(PaymentReceiptService::shortDocument(null));
        self::assertNull(PaymentReceiptService::shortDocument('123-45'));
    }

    public function testTheFooterIsTrimmedAndAnEmptyOneIsNull(): void {
        self::assertSame('Volte sempre', PaymentReceiptService::footer(58, 'hidden', ' Volte sempre '));
        self::assertNull(PaymentReceiptService::footer(80, 'short', '  '));
    }

    /** @return array<string,array{int,string,string}> */
    public static function invalid(): array {
        return [
            'another paper' => [76, 'hidden', ''],
            'the whole document' => [80, 'full', ''],
            'a footer that is too long' => [80, 'hidden', str_repeat('a', 201)],
        ];
    }

    #[DataProvider('invalid')]
    public function testAnInvalidLayoutIsRefused(int $paper, string $document, string $footer): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('invalid_receipt_layout');
        PaymentReceiptService::footer($paper, $document, $footer);
    }
}
