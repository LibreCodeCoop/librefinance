<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Service;

use OCA\LibreFinance\Service\AttributedCustomerService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The request and defaulting rules; the contact checks run against a database in the integration suite. */
final class AttributedCustomerServiceTest extends TestCase {
    public function testRequestValuesAreNullOrPositiveIds(): void {
        self::assertNull(AttributedCustomerService::parseId(null));
        self::assertSame(7, AttributedCustomerService::parseId(7));
        self::assertSame(42, AttributedCustomerService::parseId('42'));
    }

    /** @return iterable<string,array{mixed}> */
    public static function invalidValues(): iterable {
        yield 'zero' => [0];
        yield 'negative' => [-3];
        yield 'zero text' => ['0'];
        yield 'leading zero' => ['07'];
        yield 'text' => ['abc'];
        yield 'empty' => [''];
        yield 'float' => [1.5];
        yield 'bool' => [true];
        yield 'array' => [[1]];
        yield 'too large' => [2147483648];
    }

    #[DataProvider('invalidValues')]
    public function testMalformedValuesAreRefused(mixed $value): void {
        $this->expectExceptionMessage('invalid_attributed_contact');
        AttributedCustomerService::parseId($value);
    }

    public function testANewBillWithoutAnAttributionTakesTheSupplierDefault(): void {
        self::assertSame(9, AttributedCustomerService::forNewDocument('bill', false, null, 9));
        self::assertNull(AttributedCustomerService::forNewDocument('bill', false, null, null));
    }

    public function testAnExplicitAttributionWinsOverTheSupplierDefault(): void {
        self::assertSame(5, AttributedCustomerService::forNewDocument('bill', true, 5, 9));
        // An explicit null means none, even when the supplier has a default.
        self::assertNull(AttributedCustomerService::forNewDocument('bill', true, null, 9));
    }

    public function testASalesInvoiceNeverTakesASupplierDefault(): void {
        self::assertNull(AttributedCustomerService::forNewDocument('invoice', false, null, 9));
        self::assertSame(3, AttributedCustomerService::forNewDocument('invoice', true, 3, 9));
    }

    public function testALineWithoutItsOwnAttributionInheritsTheDocument(): void {
        self::assertSame(4, AttributedCustomerService::effective(null, 4));
        self::assertSame(6, AttributedCustomerService::effective(6, 4));
        self::assertNull(AttributedCustomerService::effective(null, null));
    }
}
