<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Assets;

use DomainException;

/** Physical side of an asset: who has it, where and how it is. None of it changes an amount or posts an entry. */
final class AssetCustody {
    public const CONDITIONS = ['new', 'good', 'fair', 'poor', 'unusable'];
    public const SITUATIONS = ['in_use', 'stored', 'lent', 'maintenance', 'missing'];
    private const FIELDS = ['name', 'reference', 'location', 'responsible', 'asset_condition', 'situation'];
    private const NAMES = ['asset_condition' => 'condition'];

    /** What makes two tags the same: case and spaces do not. */
    public static function key(?string $reference): ?string {
        $key = mb_strtoupper((string)preg_replace('/\s+/u', '', (string)$reference));
        // An upper-case letter may take more room than the one typed (ß becomes SS).
        return $key === '' ? null : mb_substr($key, 0, 64);
    }

    /** @param list<string> $allowed */
    public static function choice(string $value, array $allowed): ?string {
        if ($value !== '' && !in_array($value, $allowed, true)) {
            throw new DomainException('invalid_asset_state');
        }
        return $value === '' ? null : $value;
    }

    /**
     * @param array<string,mixed> $before
     * @param array<string,?string> $after
     * @return list<array{field:string,from:?string,to:?string}>
     */
    public static function changes(array $before, array $after): array {
        $changes = [];
        foreach (self::FIELDS as $field) {
            if (array_key_exists($field, $after) && $before[$field] !== $after[$field]) {
                $changes[] = ['field' => self::NAMES[$field] ?? $field, 'from' => $before[$field], 'to' => $after[$field]];
            }
        }
        return $changes;
    }
}
