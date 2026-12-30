<?php

/*
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Projects;

use OCA\LibreFinance\Domain\Projects\DocumentSplit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DocumentSplitTest extends TestCase {
    /** @return iterable<string,array{int,array<int,int>,array<int,int>}> */
    public static function divisions(): iterable {
        yield 'the document itself' => [1000, [5 => 333, 9 => 667], [5 => 333, 9 => 667]];
        yield 'one cent' => [1, [5 => 1, 9 => 1, 11 => 1], [5 => 0, 9 => 1, 11 => 0]];
        yield 'thirds' => [100, [1 => 1, 2 => 1, 3 => 1], [1 => 33, 2 => 34, 3 => 33]];
        yield 'negative' => [-100, [1 => 1, 2 => 1, 3 => 1], [1 => -33, 2 => -34, 3 => -33]];
        yield 'nothing' => [0, [1 => 5, 2 => 5], [1 => 0, 2 => 0]];
        yield 'the order given does not matter' => [100, [3 => 1, 1 => 1, 2 => 1], [1 => 33, 2 => 34, 3 => 33]];
        yield 'large amounts' => [9000000000000001, [1 => 4500000000000000, 2 => 4500000000000001], [1 => 4500000000000000, 2 => 4500000000000001]];
    }

    #[DataProvider('divisions')]
    public function testDivision(int $amount, array $parts, array $expected): void {
        $divided = DocumentSplit::divide($amount, $parts);
        $this->assertSame($expected, $divided);
        $this->assertSame($amount, array_sum($divided));
    }
}
