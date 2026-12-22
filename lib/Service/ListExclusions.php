<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use DomainException;
use OCP\DB\QueryBuilder\IQueryBuilder;

/**
 * "Is not" and "not between" for list filters: the `exclude` parameter names,
 * comma separated, the filters of a list whose condition is inverted.
 */
final class ListExclusions {
    /**
     * @param list<string> $allowed Filters of this list that can be inverted
     * @return list<string>
     */
    public static function parse(string $exclude, array $allowed, string $error): array {
        $names = $exclude === '' ? [] : explode(',', $exclude);
        foreach ($names as $name) {
            if (!in_array($name, $allowed, true)) {
                throw new DomainException($error);
            }
        }
        return array_values(array_unique($names));
    }

    /**
     * An amount range on a magnitude expression (never null), inverted when
     * asked: "not between 10 and 10" is "different from 10".
     */
    public static function amountRange(IQueryBuilder $q, string $magnitude, int $min, int $max, bool $exclude): ?string {
        $bounds = [];
        if ($min > 0) {
            $bounds[] = (string)$q->expr()->gte($q->createFunction($magnitude),
                $q->createNamedParameter($min, IQueryBuilder::PARAM_INT));
        }
        if ($max > 0) {
            $bounds[] = (string)$q->expr()->lte($q->createFunction($magnitude),
                $q->createNamedParameter($max, IQueryBuilder::PARAM_INT));
        }
        if ($bounds === []) {
            return null;
        }
        $range = '(' . implode(' AND ', $bounds) . ')';
        return $exclude ? 'NOT ' . $range : $range;
    }
}
