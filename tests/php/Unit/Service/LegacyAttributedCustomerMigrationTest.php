<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Service;

use OCA\LibreFinance\Service\LegacyAttributedCustomerMigration;
use PHPUnit\Framework\TestCase;

/** Resolution rules; the writes run against a database through the occ command. */
final class LegacyAttributedCustomerMigrationTest extends TestCase {
    private const CONTACTS = [10 => true, 11 => true, 12 => true, 20 => true];
    private const BY_TAX_ID = ['00000000000191' => [10], '11111111000111' => [11, 12]];

    public function testTaxIdsAreComparedByTheirDigits(): void {
        self::assertSame('00000000000191', LegacyAttributedCustomerMigration::digits('00.000.000/0001-91'));
        self::assertSame('', LegacyAttributedCustomerMigration::digits(' - '));
    }

    public function testTheSingleContactWithTheSameTaxIdIsTheCustomer(): void {
        self::assertSame(['status' => 'resolved', 'contactId' => 10], LegacyAttributedCustomerMigration::resolve(
            [], self::BY_TAX_ID, '00000000000191', self::CONTACTS));
    }

    public function testAnUnknownOrSharedTaxIdIsNotResolved(): void {
        self::assertSame(['status' => 'unknown', 'contactId' => null], LegacyAttributedCustomerMigration::resolve(
            [], self::BY_TAX_ID, '22222222000122', self::CONTACTS));
        self::assertSame(['status' => 'unknown', 'contactId' => null], LegacyAttributedCustomerMigration::resolve(
            [], self::BY_TAX_ID, '', self::CONTACTS));
        self::assertSame(['status' => 'ambiguous', 'contactId' => null], LegacyAttributedCustomerMigration::resolve(
            [], self::BY_TAX_ID, '11111111000111', self::CONTACTS));
    }

    public function testASectorAnswerOfAModuleWinsOverTheTaxId(): void {
        self::assertSame(['status' => 'resolved', 'contactId' => 20], LegacyAttributedCustomerMigration::resolve(
            [20], self::BY_TAX_ID, '00000000000191', self::CONTACTS));
        // Even a tax id shared by two contacts resolves through the sector.
        self::assertSame(['status' => 'resolved', 'contactId' => 12], LegacyAttributedCustomerMigration::resolve(
            [12, 12], self::BY_TAX_ID, '11111111000111', self::CONTACTS));
    }

    public function testDifferentSectorAnswersAreAmbiguous(): void {
        self::assertSame(['status' => 'ambiguous', 'contactId' => null], LegacyAttributedCustomerMigration::resolve(
            [11, 20], self::BY_TAX_ID, '00000000000191', self::CONTACTS));
    }

    public function testAnAnswerOutsideTheWorkspaceIsIgnored(): void {
        self::assertSame(['status' => 'resolved', 'contactId' => 10], LegacyAttributedCustomerMigration::resolve(
            [999], self::BY_TAX_ID, '00000000000191', self::CONTACTS));
    }

    public function testApplyingOnlyFillsAnEmptyAttribution(): void {
        self::assertSame('migrate', LegacyAttributedCustomerMigration::plan(null, 10, 5));
        self::assertSame('already', LegacyAttributedCustomerMigration::plan(10, 10, 5));
        self::assertSame('conflict', LegacyAttributedCustomerMigration::plan(11, 10, 5));
        // A customer that is the document's own contact is not an attribution.
        self::assertSame('conflict', LegacyAttributedCustomerMigration::plan(null, 5, 5));
        self::assertSame('migrate', LegacyAttributedCustomerMigration::plan(null, 5, null));
    }

    public function testStoredValuesAreReadAsText(): void {
        self::assertSame('00.000.000/0001-91', LegacyAttributedCustomerMigration::text('" 00.000.000/0001-91 "'));
        self::assertSame('191', LegacyAttributedCustomerMigration::text('191'));
        self::assertNull(LegacyAttributedCustomerMigration::text('null'));
        self::assertNull(LegacyAttributedCustomerMigration::text('["a"]'));
    }
}
