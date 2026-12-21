<?php

/*
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Service;

use OCA\LibreFinance\PublicAPI\FiscalDocumentSourceInterface;
use OCA\LibreFinance\Service\FiscalDocumentSourceRegistry;
use PHPUnit\Framework\TestCase;

final class FiscalDocumentSourceRegistryTest extends TestCase {
    private static function source(string $id, string $appId = 'example_app'): FiscalDocumentSourceInterface {
        return new class($id, $appId) implements FiscalDocumentSourceInterface {
            public function __construct(private string $id, private string $appId) {}
            public function id(): string {
                return $this->id;
            }
            public function appId(): string {
                return $this->appId;
            }
            public function label(): string {
                return 'Synthetic ' . $this->id;
            }
            public function documents(int $spaceId, string $from, string $to, string $afterKey, int $limit): array {
                return [];
            }
        };
    }

    public function testKeepsValidSourcesSortedById(): void {
        $result = FiscalDocumentSourceRegistry::evaluate([self::source('nfse'), self::source('nfe')], static fn (): bool => true, false);
        self::assertSame(['nfe', 'nfse'], array_keys($result));
    }

    public function testDuplicatedIdsRefuseEveryClaimant(): void {
        $result = FiscalDocumentSourceRegistry::evaluate([self::source('nfse', 'a'), self::source('nfse', 'b'), self::source('nfe')], static fn (): bool => true, false);
        self::assertSame(['nfe'], array_keys($result));
    }

    public function testDropsInvalidIdsAndDisabledApps(): void {
        $result = FiscalDocumentSourceRegistry::evaluate(
            [self::source('NFSE'), self::source(''), self::source('nfse', 'disabled_app'), self::source('nfe')],
            static fn (string $app): bool => $app !== 'disabled_app',
            false,
        );
        self::assertSame(['nfe'], array_keys($result));
    }

    public function testOverflowFailsClosed(): void {
        self::assertSame([], FiscalDocumentSourceRegistry::evaluate([self::source('nfse')], static fn (): bool => true, true));
    }
}
