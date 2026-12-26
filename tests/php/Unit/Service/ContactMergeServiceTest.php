<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Service;

use DomainException;
use OCA\LibreFinance\Service\ContactMergeService;
use PHPUnit\Framework\TestCase;

/** Pure merge rules; moving references runs against a database in tests/integration/contact-merge.php. */
final class ContactMergeServiceTest extends TestCase {
    private static function contact(int $id, string $kind, array $columns = []): array {
        return ['id' => $id, 'kind' => $kind, 'active' => true, 'user_id' => null, 'logo_version' => null,
            'email' => null, 'tax_id' => null, 'contact_person' => null, 'phone' => null, 'website' => null,
            'billing_line1' => null, 'billing_line2' => null, 'billing_city' => null, 'billing_region' => null,
            'billing_postal_code' => null, 'billing_country' => null, 'shipping_line1' => null,
            'shipping_line2' => null, 'shipping_city' => null, 'shipping_region' => null,
            'shipping_postal_code' => null, 'shipping_country' => null, ...$columns];
    }

    public function testKindsAddUpBySide(): void {
        self::assertSame('both', ContactMergeService::mergedKind('vendor', ['customer']));
        self::assertSame('both', ContactMergeService::mergedKind('payee', ['customer']));
        self::assertSame('payee', ContactMergeService::mergedKind('payee', ['vendor', 'vendor']));
        self::assertSame('vendor', ContactMergeService::mergedKind('vendor', ['payee']));
        self::assertSame('customer', ContactMergeService::mergedKind('customer', ['customer']));
        self::assertSame('both', ContactMergeService::mergedKind('both', ['vendor']));
        $this->expectException(DomainException::class);
        ContactMergeService::mergedKind('vendor', ['partner']);
    }

    public function testEmptyDataIsFilledAndAddressesStayWhole(): void {
        $kept = self::contact(1, 'vendor', ['email' => 'kept@example.invalid', 'billing_city' => 'Rio']);
        $values = ContactMergeService::mergedValues($kept, [
            self::contact(2, 'customer', ['email' => 'other@example.invalid', 'tax_id' => '00000000191',
                'billing_line1' => 'Rua A', 'billing_city' => 'Niterói', 'shipping_line1' => 'Rua B',
                'shipping_country' => 'BR', 'active' => false]),
            self::contact(3, 'vendor', ['tax_id' => '11111111111', 'phone' => '+55 21 0000-0000']),
        ]);
        self::assertSame(['kind' => 'both', 'tax_id' => '00000000191', 'phone' => '+55 21 0000-0000',
            'shipping_line1' => 'Rua B', 'shipping_line2' => null, 'shipping_city' => null,
            'shipping_region' => null, 'shipping_postal_code' => null, 'shipping_country' => 'BR'], $values);
    }

    public function testArchivedKeptContactIsRestoredAndTakesAccountAndLogo(): void {
        $values = ContactMergeService::mergedValues(self::contact(1, 'vendor', ['active' => false]),
            [self::contact(2, 'vendor', ['user_id' => 'alice', 'logo_version' => 7])]);
        self::assertSame(['user_id' => 'alice', 'active' => true, 'logo_version' => 7, 'logo_from' => 2], $values);
        self::assertSame([], ContactMergeService::mergedValues(self::contact(1, 'vendor', ['user_id' => 'alice']),
            [self::contact(2, 'vendor', ['user_id' => 'alice'])]));
    }

    public function testTheKeptSupplierTakesAMergedDefaultCustomerWhenItHasNone(): void {
        $values = ContactMergeService::mergedValues(self::contact(1, 'vendor', ['default_attributed_contact_id' => null]),
            [self::contact(2, 'vendor', ['default_attributed_contact_id' => 9])]);
        self::assertSame(['default_attributed_contact_id' => 9], $values);
        // Its own default stays.
        self::assertSame([], ContactMergeService::mergedValues(self::contact(1, 'vendor', ['default_attributed_contact_id' => 8]),
            [self::contact(2, 'vendor', ['default_attributed_contact_id' => 9])]));
        // A default naming the kept or a merged contact would be a self reference: the next one is taken.
        self::assertSame(['default_attributed_contact_id' => 9], ContactMergeService::mergedValues(
            self::contact(1, 'vendor', ['default_attributed_contact_id' => 3]), [
                self::contact(2, 'vendor', ['default_attributed_contact_id' => 1]),
                self::contact(3, 'vendor', ['default_attributed_contact_id' => 2]),
                self::contact(4, 'vendor', ['default_attributed_contact_id' => 9]),
            ]));
        self::assertSame([], ContactMergeService::mergedValues(self::contact(1, 'vendor'),
            [self::contact(2, 'vendor', ['default_attributed_contact_id' => 1])]));
    }

    public function testTemplateLineAttributionsFollowTheMerge(): void {
        $lines = [
            ['description' => 'Hosting', 'attributedContactId' => 5],
            ['description' => 'Domain', 'attributedContactId' => '6'],
            ['description' => 'Support'],
            ['description' => 'Kept', 'attributedContactId' => 1],
            ['description' => 'Other', 'attributedContactId' => 9],
        ];
        // 5 and 6 merged into 1; the template belongs to 20.
        self::assertSame([
            ['description' => 'Hosting', 'attributedContactId' => 1],
            ['description' => 'Domain', 'attributedContactId' => 1],
            ['description' => 'Support'],
            ['description' => 'Kept', 'attributedContactId' => 1],
            ['description' => 'Other', 'attributedContactId' => 9],
        ], ContactMergeService::repointLines($lines, 1, [5, 6], 20));
        // A template of the kept contact drops the attributions that now name itself.
        self::assertSame([
            ['description' => 'Hosting'],
            ['description' => 'Domain'],
            ['description' => 'Support'],
            ['description' => 'Kept'],
            ['description' => 'Other', 'attributedContactId' => 9],
        ], ContactMergeService::repointLines($lines, 1, [5, 6], 1));
    }

    public function testContactsOfDifferentAccountsAreNotMerged(): void {
        $this->expectExceptionMessage('contact_merge_account_conflict');
        ContactMergeService::mergedValues(self::contact(1, 'vendor', ['user_id' => 'alice']),
            [self::contact(2, 'vendor', ['user_id' => 'bob'])]);
    }

    /** A new core table that keeps a contact id must be moved by the merge, or the merge would leave it dangling. */
    public function testEveryCoreContactColumnIsMoved(): void {
        $found = [];
        foreach (glob(__DIR__ . '/../../../../lib/Migration/*.php') ?: [] as $file) {
            $table = null;
            foreach (file($file) ?: [] as $line) {
                if (preg_match("~(?:createTable|getTable)\\('([a-z_]+)'\\)~", $line, $m)) {
                    $table = $m[1];
                }
                if ($table !== null && $table !== 'lf_contacts'
                    && preg_match("~addColumn\\('([a-z_]*contact_id)'~", $line, $m)) {
                    $found[$table][$m[1]] = $m[1];
                }
            }
        }
        $sorted = static function (array $columns): array {
            sort($columns);
            return $columns;
        };
        $found = array_map($sorted, $found);
        ksort($found);
        $covered = array_map($sorted, ContactMergeService::REFERENCES);
        ksort($covered);
        self::assertNotEmpty($found);
        self::assertSame($found, $covered);
    }
}
