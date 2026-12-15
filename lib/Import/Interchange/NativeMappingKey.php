<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Import\Interchange;

use DateTimeImmutable;
use stdClass;

/**
 * Candidate key projection, not qualification. Every active declared-layout
 * record that could claim the same canonical key participates, even when its
 * other fields are invalid. Withhold ambiguous groups instead of picking the
 * first page. Tax revisions may share a code only for disjoint known periods.
 */
final class NativeMappingKey {
    /** 3 adds the sortable tax period order used by the persisted overlap sweep. */
    public const VERSION = 3;
    /** Sorts before every valid day: a malformed tax period is explicit, never NULL. */
    public const ORDER_MALFORMED = '0000-00-00';

    public static function project(string $resource, stdClass $record, int $version = self::VERSION): array {
        $empty = ['native_key' => null, 'native_from' => null, 'native_through' => null];
        if ($version >= 3) $empty['native_order'] = null;
        $field = match ($resource) {
            'accounts', 'categories', 'tax_rules' => 'code',
            'items' => 'sku',
            'bills', 'invoices' => 'number',
            default => null,
        };
        $layout = NeutralRecordLayout::forResource($resource);
        if ($field === null || $layout === null || $record->state !== 'active'
            || ($version < 2 && $record->kind !== $layout['kind'])
            || ($record->fields->layout ?? null) !== $layout['id']) {
            return $empty;
        }
        $raw = $record->fields->$field ?? null;
        $spec = $layout['fields'][$field];
        if (!is_string($raw)) return $empty;
        // The canonical layout already requires uppercase ASCII. The native
        // mapper normalizes case and whitespace; use that same key for
        // potential collisions, including invalid declarations.
        $key = strtoupper(trim($raw));
        if (strlen($key) > $spec['max'] || preg_match($spec['pattern'], $key) !== 1) return $empty;
        $empty['native_key'] = hash('sha256', $key);
        if ($resource === 'tax_rules') {
            $from = self::day($record->fields->valid_from ?? null);
            $through = ($record->fields->valid_through ?? null) === null
                ? '9999-12-31' : self::day($record->fields->valid_through);
            if ($from !== null && $through !== null && $from <= $through) {
                $empty['native_from'] = $from;
                $empty['native_through'] = $through;
                if ($version >= 3) $empty['native_order'] = $from;
            } elseif ($version >= 3) {
                $empty['native_order'] = self::ORDER_MALFORMED;
            }
        }
        return $empty;
    }

    private static function day(mixed $value): ?string {
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1) return null;
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $day !== false && $day->format('Y-m-d') === $value ? $value : null;
    }
}
