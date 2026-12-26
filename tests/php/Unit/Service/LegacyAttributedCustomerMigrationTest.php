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
    private const BY_TAX_ID = ['00000000000191' => [10], '11111111000111' => [11, 12], '12ABC34501DE35' => [20]];

    public function testTaxIdsAreComparedByTheirDigits(): void {
        self::assertSame('00000000000191', LegacyAttributedCustomerMigration::digits('00.000.000/0001-91'));
        self::assertSame('', LegacyAttributedCustomerMigration::digits(' - '));
    }

    public function testTaxIdsAreNormalizedLikeTheRestOfTheSystem(): void {
        self::assertSame('00000000000191', LegacyAttributedCustomerMigration::normalizeTaxId(' 00.000.000/0001-91 '));
        // Alphanumeric CNPJ and foreign ids keep their letters, upper-cased.
        self::assertSame('12ABC34501DE35', LegacyAttributedCustomerMigration::normalizeTaxId('12.abc.345/01de-35'));
        self::assertSame('GB123456789', LegacyAttributedCustomerMigration::normalizeTaxId("gb 123\t456 789"));
        self::assertSame('', LegacyAttributedCustomerMigration::normalizeTaxId(' - ./'));
    }

    public function testAnAlphanumericTaxIdResolves(): void {
        self::assertSame(['status' => 'resolved', 'contactId' => 20], LegacyAttributedCustomerMigration::resolve(
            [], self::BY_TAX_ID, LegacyAttributedCustomerMigration::normalizeTaxId('12.ABC.345/01DE-35'), self::CONTACTS));
        // Digits alone would have named another id.
        self::assertSame(['status' => 'unknown', 'contactId' => null], LegacyAttributedCustomerMigration::resolve(
            [], self::BY_TAX_ID, '123450135', self::CONTACTS));
    }

    public function testASectorWithoutAnswerIsNotResolvedByTheTaxId(): void {
        self::assertSame(['status' => 'sector_unresolved', 'contactId' => null], LegacyAttributedCustomerMigration::resolve(
            [], self::BY_TAX_ID, '00000000000191', self::CONTACTS, 'Filial Norte'));
        // An answer outside the workspace is no answer.
        self::assertSame(['status' => 'sector_unresolved', 'contactId' => null], LegacyAttributedCustomerMigration::resolve(
            [999], self::BY_TAX_ID, '00000000000191', self::CONTACTS, 'Filial Norte'));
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
            [20], self::BY_TAX_ID, '00000000000191', self::CONTACTS, 'Filial Norte'));
        // Even a tax id shared by two contacts resolves through the sector.
        self::assertSame(['status' => 'resolved', 'contactId' => 12], LegacyAttributedCustomerMigration::resolve(
            [12, 12], self::BY_TAX_ID, '11111111000111', self::CONTACTS, 'Filial Sul'));
    }

    public function testDifferentSectorAnswersAreAmbiguous(): void {
        self::assertSame(['status' => 'ambiguous', 'contactId' => null], LegacyAttributedCustomerMigration::resolve(
            [11, 20], self::BY_TAX_ID, '00000000000191', self::CONTACTS, 'Filial Norte'));
    }

    public function testAnAnswerOutsideTheWorkspaceIsIgnored(): void {
        self::assertSame(['status' => 'resolved', 'contactId' => 10], LegacyAttributedCustomerMigration::resolve(
            [999], self::BY_TAX_ID, '00000000000191', self::CONTACTS));
    }

    public function testApplyingOnlyFillsAnEmptyAttribution(): void {
        self::assertSame('migrate', LegacyAttributedCustomerMigration::plan(null, 10, 5));
        self::assertSame('already', LegacyAttributedCustomerMigration::plan(10, 10, 5));
        self::assertSame('conflict', LegacyAttributedCustomerMigration::plan(11, 10, 5));
        // A customer that is the document's own contact needs no attribution: not written, not a conflict.
        self::assertSame('own_contact', LegacyAttributedCustomerMigration::plan(null, 5, 5));
        self::assertSame('conflict', LegacyAttributedCustomerMigration::plan(11, 5, 5));
        self::assertSame('migrate', LegacyAttributedCustomerMigration::plan(null, 5, null));
    }

    public function testStoredValuesAreReadAsText(): void {
        self::assertSame('00.000.000/0001-91', LegacyAttributedCustomerMigration::text('" 00.000.000/0001-91 "'));
        self::assertSame('191', LegacyAttributedCustomerMigration::text('191'));
        self::assertNull(LegacyAttributedCustomerMigration::text('null'));
        self::assertNull(LegacyAttributedCustomerMigration::text('["a"]'));
    }
}
