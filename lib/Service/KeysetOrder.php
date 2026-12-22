<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;

/**
 * Sorting of paginated lists on the server: a key, then the id, both in the
 * same direction, and the next page as the rows after the last (key, id).
 * The key is an SQL expression, so it may be an aggregate (then it goes in HAVING).
 */
final class KeysetOrder {
    /** Equal keys follow the cursor's row, so they belong to the next page. */
    public const TIES_AFTER = 1;
    /** Equal keys come before the cursor's row, so they were already listed. */
    public const TIES_BEFORE = -1;
    /** Equal keys are ordered by id. */
    public const TIES_BY_ID = 0;

    public static function order(IQueryBuilder $q, string $key, string $id, bool $desc): void {
        $direction = $desc ? 'DESC' : 'ASC';
        $q->orderBy($q->createFunction($key), $direction)->addOrderBy($id, $direction);
    }

    public static function after(IQueryBuilder $q, string $key, string $id, bool $desc, string|int $value,
        int $afterId, bool $having = false, int $ties = self::TIES_BY_ID): void {
        $type = is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR;
        $x = $q->expr();
        $column = $q->createFunction($key);
        $beyond = fn() => $desc
            ? $x->lt($column, $q->createNamedParameter($value, $type))
            : $x->gt($column, $q->createNamedParameter($value, $type));
        if ($ties === self::TIES_AFTER) {
            $condition = $desc ? $x->lte($column, $q->createNamedParameter($value, $type))
                : $x->gte($column, $q->createNamedParameter($value, $type));
        } elseif ($ties === self::TIES_BEFORE) {
            $condition = $beyond();
        } else {
            $condition = $x->orX($beyond(), $x->andX(
                $x->eq($column, $q->createNamedParameter($value, $type)),
                $desc ? $x->lt($id, $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT))
                    : $x->gt($id, $q->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)),
            ));
        }
        $having ? $q->andHaving($condition) : $q->andWhere($condition);
    }
}
