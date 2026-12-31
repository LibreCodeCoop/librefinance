<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Documents;

use OCA\LibreFinance\Domain\Documents\IssuerSnapshotService;
use PHPUnit\Framework\TestCase;

final class IssuerSnapshotServiceTest extends TestCase {
    public function testIdentityKeepsOnlyFilledFields(): void {
        $identity = IssuerSnapshotService::identity(['legal_name' => 'Emissora Ltda', 'trade_name' => 'Emissora Ltda', 'tax_id' => '1',
            'municipal_registration' => '', 'address_line1' => 'Rua A, 1', 'city' => 'Niterói', 'region' => 'RJ', 'postal_code' => null,
            'country' => 'BR', 'contact_email' => 'a@example.test']);
        self::assertNull($identity['tradeName']);
        self::assertNull($identity['municipalRegistration']);
        self::assertSame(['Rua A, 1', 'Niterói - RJ, BR'], $identity['address']);
        self::assertSame(['a@example.test'], $identity['contact']);
    }

    public function testAnEmptyAddressHasNoLines(): void {
        self::assertSame([], IssuerSnapshotService::addressLines(null, '', null, null, null, null));
    }
}
