<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Tests\Unit\Domain\Invoicing;

use DomainException;
use OCA\LibreFinance\Domain\Invoicing\DraftList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DraftListTest extends TestCase {
    /** @return array<string,mixed> */
    private static function row(mixed $id, mixed $version = 0): array {
        return ['id' => $id, 'expectedVersion' => $version];
    }

    public function testKeepsTheOrderAndAcceptsTheLimit(): void {
        self::assertSame([self::row(7, 2), self::row(3)], DraftList::parse('issue', [self::row(7, 2) + ['note' => 'ignored'], self::row(3)]));
        self::assertCount(DraftList::MAX_ROWS, DraftList::parse('remove', array_map(self::row(...), range(1, DraftList::MAX_ROWS))));
    }

    public function testTheDueDateBelongsToItsActionOnly(): void {
        self::assertSame('2028-02-29', DraftList::dueDate('due', '2028-02-29'));
        self::assertNull(DraftList::dueDate('issue', null));
        foreach ([['due', null, 'invalid_draft_list'], ['issue', '2026-12-10', 'invalid_draft_list'], ['remove', '', 'invalid_draft_list'],
            ['due', '', 'invalid_date'], ['due', '2026-02-29', 'invalid_date'], ['due', '10/12/2026', 'invalid_date']] as [$action, $date, $error]) {
            try {
                DraftList::dueDate($action, $date);
                self::fail($action . ' ' . $date);
            } catch (DomainException $e) {
                self::assertSame($error, $e->getMessage());
            }
        }
    }

    /** @return iterable<string,array{string,array<array-key,mixed>}> */
    public static function refused(): iterable {
        yield 'another action' => ['cancel', [self::row(1)]];
        yield 'no row' => ['issue', []];
        yield 'too many' => ['issue', array_map(self::row(...), range(1, DraftList::MAX_ROWS + 1))];
        yield 'not a list' => ['issue', ['a' => self::row(1)]];
        yield 'not an object' => ['issue', [1]];
        yield 'same document twice' => ['issue', [self::row(1), self::row(1, 2)]];
        yield 'text' => ['issue', [self::row('1')]];
        yield 'no version' => ['remove', [['id' => 1]]];
        yield 'negative version' => ['remove', [self::row(1, -1)]];
    }

    /** @param array<array-key,mixed> $rows */
    #[DataProvider('refused')]
    public function testRefusesAnUnclearList(string $action, array $rows): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('invalid_draft_list');
        DraftList::parse($action, $rows);
    }
}
