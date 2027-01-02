<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Assets;

use DomainException;
use OCA\LibreFinance\Domain\Assets\AssetCustody;
use PHPUnit\Framework\TestCase;

final class AssetCustodyTest extends TestCase {
    public function testTagsDifferingOnlyInCaseAndSpacesAreTheSame(): void {
        self::assertSame('PAT-0012Ã', AssetCustody::key(" pat-00 12\u{00A0}ã "));
        self::assertNotSame(AssetCustody::key('PAT-1'), AssetCustody::key('PAT-01'));
        self::assertNull(AssetCustody::key(null));
        self::assertNull(AssetCustody::key('  '));
        self::assertSame(64, mb_strlen((string)AssetCustody::key(str_repeat('ß', 64))));
    }

    public function testOnlyListedChoicesAreAccepted(): void {
        self::assertSame('good', AssetCustody::choice('good', AssetCustody::CONDITIONS));
        self::assertNull(AssetCustody::choice('', AssetCustody::CONDITIONS));
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('invalid_asset_state');
        AssetCustody::choice('lent', AssetCustody::CONDITIONS);
    }

    public function testOnlyWhatChangedIsKept(): void {
        $before = ['name' => 'Synthetic', 'reference' => null, 'location' => 'Room 1', 'responsible' => 'Ana',
            'asset_condition' => 'good', 'situation' => null, 'cost_minor' => 5];
        self::assertSame([['field' => 'location', 'from' => 'Room 1', 'to' => null], ['field' => 'condition', 'from' => 'good', 'to' => 'poor']],
            AssetCustody::changes($before, ['name' => 'Synthetic', 'location' => null, 'asset_condition' => 'poor']));
        self::assertSame([], AssetCustody::changes($before, ['situation' => null]));
    }
}
