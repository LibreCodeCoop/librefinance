<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Invoicing;

use DomainException;

/** Drafts of one request to confirm, remove or postpone several: the whole list is checked before any is touched. */
final class DraftList {
    public const MAX_ROWS = 50;
    public const ACTIONS = ['issue', 'remove', 'due'];

    /** The new due date belongs to the action 'due' only: with another one it would be silently ignored. */
    public static function dueDate(string $action, ?string $dueOn): ?string {
        if (($action === 'due') !== ($dueOn !== null)) {
            throw new DomainException('invalid_draft_list');
        }
        if ($dueOn !== null) {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $dueOn);
            if (!$parsed || $parsed->format('Y-m-d') !== $dueOn) {
                throw new DomainException('invalid_date');
            }
        }
        return $dueOn;
    }

    /**
     * @param array<array-key,mixed> $rows
     * @return list<array{id:int,expectedVersion:int}>
     */
    public static function parse(string $action, array $rows): array {
        if (!in_array($action, self::ACTIONS, true) || $rows === [] || !array_is_list($rows) || count($rows) > self::MAX_ROWS) {
            throw new DomainException('invalid_draft_list');
        }
        $parsed = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_int($row['id'] ?? null) || $row['id'] < 1 || !is_int($row['expectedVersion'] ?? null)
                || $row['expectedVersion'] < 0 || isset($parsed[$row['id']])) {
                throw new DomainException('invalid_draft_list');
            }
            $parsed[$row['id']] = ['id' => $row['id'], 'expectedVersion' => $row['expectedVersion']];
        }
        return array_values($parsed);
    }
}
