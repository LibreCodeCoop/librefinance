<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Expenses;

use DateTimeImmutable;
use DomainException;

/** What an expense claim or an advance may contain, and how an advance pays for expenses. */
final class ExpenseClaimRules {
    public const MAX_ITEMS = 50;
    private const MAX_MINOR = 900_000_000_000_000;

    /**
     * @param array<string,mixed> $in
     * @return array{kind:string,title:string,notes:?string,advanceId:?int,totalMinor:int,items:list<array{spentOn:string,description:string,amountMinor:int,fileId:?int}>}
     */
    public static function claim(array $in, string $today): array {
        $kind = (string)($in['kind'] ?? '');
        $title = trim((string)($in['title'] ?? ''));
        $notes = trim((string)($in['notes'] ?? ''));
        $advanceId = (int)($in['advanceId'] ?? 0);
        if (!in_array($kind, ['expense', 'advance'], true) || $title === '' || mb_strlen($title) > 200
            || mb_strlen($notes) > 2000 || $advanceId < 0 || ($kind === 'advance' && $advanceId !== 0)) {
            throw new DomainException('invalid_expense_claim');
        }
        $rows = $in['items'] ?? [];
        if (!is_array($rows)) {
            throw new DomainException('invalid_expense_item');
        }
        if ($kind === 'advance') {
            if ($rows !== []) {
                throw new DomainException('invalid_expense_claim');
            }
            $items = [];
            $total = self::amount($in['amountMinor'] ?? null);
        } else {
            $items = self::items($rows, $today);
            $total = self::amount(array_sum(array_column($items, 'amountMinor')));
        }
        return ['kind' => $kind, 'title' => $title, 'notes' => $notes === '' ? null : $notes,
            'advanceId' => $advanceId === 0 ? null : $advanceId, 'totalMinor' => $total, 'items' => $items];
    }

    /**
     * Part of an expense that the money already advanced covers. Only what was really paid out,
     * and was not accounted for yet, counts.
     */
    public static function covered(int $totalMinor, int $paidMinor, int $appliedMinor, int $returnedMinor): int {
        return max(0, min($totalMinor, $paidMinor - $appliedMinor - $returnedMinor));
    }

    /**
     * @param array<array-key,mixed> $rows
     * @return list<array{spentOn:string,description:string,amountMinor:int,fileId:?int}>
     */
    private static function items(array $rows, string $today): array {
        if ($rows === [] || count($rows) > self::MAX_ITEMS) {
            throw new DomainException('invalid_expense_item');
        }
        $items = [];
        foreach ($rows as $row) {
            $description = is_array($row) ? trim((string)($row['description'] ?? '')) : '';
            if (!is_array($row) || $description === '' || mb_strlen($description) > 200) {
                throw new DomainException('invalid_expense_item');
            }
            $spentOn = (string)($row['spentOn'] ?? '');
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $spentOn);
            if ($date === false || $date->format('Y-m-d') !== $spentOn || $spentOn > $today) {
                throw new DomainException('invalid_expense_date');
            }
            $fileId = $row['fileId'] ?? null;
            if ($fileId !== null && (!is_int($fileId) || $fileId < 1)) {
                throw new DomainException('receipt_not_found');
            }
            $items[] = ['spentOn' => $spentOn, 'description' => $description,
                'amountMinor' => self::amount($row['amountMinor'] ?? null), 'fileId' => $fileId];
        }
        return $items;
    }

    private static function amount(mixed $value): int {
        if (!is_int($value) || $value < 1 || $value > self::MAX_MINOR) {
            throw new DomainException('invalid_amount');
        }
        return $value;
    }
}
