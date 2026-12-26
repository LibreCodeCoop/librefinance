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

    public function testSettingTheAttributionNeedsTheKey(): void {
        self::assertSame(5, AttributedCustomerService::requiredId(['attributedContactId' => 5]));
        // An explicit null clears.
        self::assertNull(AttributedCustomerService::requiredId(['attributedContactId' => null]));
        $this->expectExceptionMessage('invalid_attributed_contact');
        AttributedCustomerService::requiredId(['spaceId' => 1]);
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

    public function testAnEditChecksOnlyTheAttributionsItChanges(): void {
        // Nothing changed: an archived contact kept on the document or a line does not block the edit.
        self::assertSame([], AttributedCustomerService::changedIds(7, [null, 8], 7, [null, 8]));
        // A new document value and a new line value are checked.
        self::assertSame([9, 10], AttributedCustomerService::changedIds(9, [10, 8], 7, [null, 8]));
        // A value already stored on the document's lines, moved to another line or line order, is not new.
        self::assertSame([], AttributedCustomerService::changedIds(7, [8, null, 8], 7, [null, 8]));
        // The stored document value pushed down to a line is not new either.
        self::assertSame([], AttributedCustomerService::changedIds(null, [7], 7, [null]));
        // Clearing is never checked.
        self::assertSame([], AttributedCustomerService::changedIds(null, [null], 7, [8]));
    }

    public function testTemplateLinesAreParsedLikeDocumentLines(): void {
        self::assertSame([null, 4, 5, null], AttributedCustomerService::lineIds([
            ['description' => 'a'], ['attributedContactId' => 4], ['attributedContactId' => '5'], 'not a line']));
        $this->expectExceptionMessage('invalid_attributed_contact');
        AttributedCustomerService::lineIds([['attributedContactId' => 0]]);
    }

    public function testALineWithoutItsOwnAttributionInheritsTheDocument(): void {
        self::assertSame(4, AttributedCustomerService::effective(null, 4));
        self::assertSame(6, AttributedCustomerService::effective(6, 4));
        self::assertNull(AttributedCustomerService::effective(null, null));
    }
}
