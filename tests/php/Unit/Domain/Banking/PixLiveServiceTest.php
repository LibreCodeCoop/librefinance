<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Banking;

use OCA\LibreFinance\Domain\Banking\PixLiveService;
use PHPUnit\Framework\TestCase;

final class PixLiveServiceTest extends TestCase {
    private static function pix(int $id, string $date, int $at): array {
        return ['id' => $id, 'date' => $date, 'at' => $at];
    }

    private static function line(int $id, string $date, bool $pixHint = true): array {
        return ['id' => $id, 'date' => $date, 'pixHint' => $pixHint];
    }

    public function testLocalDateIsBrasilia(): void {
        // 2026-12-20 01:30 UTC is still the 19th in Brasília.
        $this->assertSame('2026-12-19', PixLiveService::localDate(1797730200));
    }

    public function testOnePixOneLineSameDayIsPaired(): void {
        $this->assertSame([[1, 10]], PixLiveService::pairs([self::pix(1, '2026-12-19', 100)], [self::line(10, '2026-12-19')]));
    }

    public function testNoLineNoPair(): void {
        $this->assertSame([], PixLiveService::pairs([self::pix(1, '2026-12-19', 100)], []));
    }

    public function testEqualCountsOnADateArePairedInOrder(): void {
        $pairs = PixLiveService::pairs(
            [self::pix(2, '2026-12-19', 300), self::pix(1, '2026-12-19', 100)],
            [self::line(21, '2026-12-19'), self::line(20, '2026-12-19')]);
        $this->assertSame([[1, 20], [2, 21]], $pairs);
    }

    public function testTwoPixOneLineIsAmbiguous(): void {
        $this->assertSame([], PixLiveService::pairs(
            [self::pix(1, '2026-12-19', 100), self::pix(2, '2026-12-19', 200)], [self::line(10, '2026-12-19')]));
    }

    public function testOnePixTwoLinesIsAmbiguous(): void {
        $this->assertSame([], PixLiveService::pairs(
            [self::pix(1, '2026-12-19', 100)], [self::line(10, '2026-12-19'), self::line(11, '2026-12-19')]));
    }

    public function testNextDayLineIsPairedWhenUnique(): void {
        $this->assertSame([[1, 10]], PixLiveService::pairs([self::pix(1, '2026-12-19', 100)], [self::line(10, '2026-12-20')]));
    }

    public function testLinesTwoDaysLaterOrEarlierAreNotCandidates(): void {
        $this->assertSame([], PixLiveService::pairs([self::pix(1, '2026-12-19', 100)],
            [self::line(10, '2026-12-21'), self::line(11, '2026-12-18')]));
    }

    public function testLinesMentioningPixArePreferred(): void {
        $this->assertSame([[1, 11]], PixLiveService::pairs([self::pix(1, '2026-12-19', 100)],
            [self::line(10, '2026-12-19', false), self::line(11, '2026-12-19', true)]));
    }

    public function testLinesWithoutHintAreUsedWhenNoneMentionsPix(): void {
        $this->assertSame([[1, 10]], PixLiveService::pairs([self::pix(1, '2026-12-19', 100)], [self::line(10, '2026-12-19', false)]));
    }

    public function testNextDayLineClaimedByTwoPixIsLeft(): void {
        // Rule 1 pairs the 19th exactly; the 18th's Pix and the 19th's leftover both claim nothing else.
        $pairs = PixLiveService::pairs(
            [self::pix(1, '2026-12-18', 100), self::pix(2, '2026-12-19', 200)],
            [self::line(10, '2026-12-19')]);
        $this->assertSame([[2, 10]], $pairs);
    }
}
