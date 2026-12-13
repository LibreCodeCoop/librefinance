<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;

final class MovementImportServiceTest extends TestCase {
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
