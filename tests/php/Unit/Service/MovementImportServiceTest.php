<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;

final class MovementImportServiceTest extends TestCase {
    public function testStagingIdentityIsStableOpaqueAndFitsTheStatementIdentifierShape(): void {
        $source = ['system' => 'sys', 'companyId' => 'co'];
        $id = \OCA\LibreFinance\Service\MovementImportService::externalId($source, 'row-1');
        self::assertSame($id, \OCA\LibreFinance\Service\MovementImportService::externalId($source, 'row-1'));
        self::assertMatchesRegularExpression('/\Alfm:[0-9a-f]{64}\z/D', $id);
        self::assertNotSame($id, \OCA\LibreFinance\Service\MovementImportService::externalId($source, 'row-2'));
        // Same lfm: space and the statement id pattern of CSV/OFX rows and provider rows, so a
        // statement row can carry exactly the identifier a provider entry derives.
        self::assertSame(1, preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D', $id));
        // The provider derivation has a distinct leading element, so the spaces never collide.
        $provider = 'lfm:' . hash('sha256', json_encode(['bank_provider', 'sys', 1, 'row-1']));
        self::assertNotSame($id, $provider);
    }

    public function testTargetLookupChunksStayBelowTheSqliteParameterLimitAndLoseNoId(): void {
        $ids = [];
        for ($i = 1; $i <= 1200; $i++) {
            $ids[] = 'acc-' . $i;
        }
        $chunks = \OCA\LibreFinance\Service\MovementImportService::lookupChunks(array_merge($ids, ['acc-1']));
        self::assertSame([500, 500, 200], array_map('count', $chunks));
        self::assertSame($ids, array_merge(...$chunks));
        foreach ($chunks as $chunk) {
            // Chunk IDs plus the four scalar bindings of the lookup stay below 999.
            self::assertLessThan(999, count($chunk) + 4);
        }
        // Positive control: a small set is still one chunk with the same IDs.
        self::assertSame([['acc-2', 'acc-3']],
            \OCA\LibreFinance\Service\MovementImportService::lookupChunks(['acc-2', 'acc-3', 'acc-2']));
        self::assertSame([], \OCA\LibreFinance\Service\MovementImportService::lookupChunks([]));
    }
}
