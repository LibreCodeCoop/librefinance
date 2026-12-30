<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Records;

use OCA\LibreFinance\Domain\Records\RecordLink;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(RecordLink::class)]
final class RecordLinkTest extends TestCase {
    private const PAGES = ['https://cloud.example.org/apps/librefinance/', 'https://cloud.example.org/index.php/apps/librefinance/'];

    public function testItsOwnAddressIsRead(): void {
        $link = RecordLink::of(5, 'invoice-12');
        self::assertNotNull($link);
        foreach (self::PAGES as $page) {
            self::assertEquals($link, RecordLink::fromUrl($page . '?' . http_build_query($link->query()) . '#top', self::PAGES));
        }
        self::assertSame('finance', RecordLink::of(5, 'obligation-7')?->query()['view']);
    }

    #[DataProvider('others')]
    public function testOtherAddressesAreIgnored(string $url): void {
        self::assertNull(RecordLink::fromUrl($url, self::PAGES));
    }

    /** @return iterable<array{string}> */
    public static function others(): iterable {
        yield ['https://cloud.example.org/apps/librefinance/?view=documents&spaceId=5'];
        yield ['https://other.example.org/apps/librefinance/?spaceId=5&record=invoice-12'];
        yield ['https://cloud.example.org/apps/librefinance/evil?spaceId=5&record=invoice-12'];
        yield ['https://cloud.example.org/apps/librefinance/?spaceId=5&record=journal-12'];
        yield ['https://cloud.example.org/apps/librefinance/?spaceId=5&record=invoice-012'];
        yield ['https://cloud.example.org/apps/librefinance/?spaceId[]=5&record[]=invoice-12'];
        yield ['https://cloud.example.org/apps/librefinance/?spaceId=0&record=invoice-12'];
    }
}
