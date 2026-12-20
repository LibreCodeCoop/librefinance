<?php
/** SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Banking\Providers;

use InvalidArgumentException;
use OCA\LibreFinance\Domain\Banking\Providers\PaymentReceipt;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PaymentReceiptTest extends TestCase {
    public function testValidReceipts(): void {
        foreach (PaymentReceipt::MIME_TYPES as $mime) {
            $this->assertSame($mime, (new PaymentReceipt($mime, 'x', 'E1'))->mimeType);
        }
        $max = new PaymentReceipt('application/pdf', str_repeat('a', PaymentReceipt::MAX_BYTES), 'TED42');
        $this->assertSame(2097152, strlen($max->content));
    }

    public static function invalidProvider(): array {
        return [
            'unknown mime type' => ['text/html', 'x', 'E1'],
            'empty content' => ['application/pdf', '', 'E1'],
            'content above 2 MiB' => ['application/pdf', str_repeat('a', PaymentReceipt::MAX_BYTES + 1), 'E1'],
            'empty reference' => ['application/pdf', 'x', ''],
            'reference with slash' => ['application/pdf', 'x', 'E/1'],
        ];
    }

    #[DataProvider('invalidProvider')]
    public function testInvalid(string $mime, string $content, string $reference): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_payment_receipt');
        new PaymentReceipt($mime, $content, $reference);
    }
}
