<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * A category filter means the category and every subcategory below it, in one
 * workspace. A category of another workspace yields only its own id, which
 * matches nothing there.
 */
final class CategoryTree {
    /** @return list<int> */
    public static function withDescendants(IDBConnection $db, int $spaceId, int $categoryId): array {
        $q = $db->getQueryBuilder();
        $q->select('id', 'parent_id')->from('lf_categories')
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)));
        $children = [];
        foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
            if ($row['parent_id'] !== null) {
                $children[(int)$row['parent_id']][] = (int)$row['id'];
            }
        }
        $ids = [$categoryId];
        for ($i = 0; $i < count($ids); $i++) {
            foreach ($children[$ids[$i]] ?? [] as $child) {
                if (!in_array($child, $ids, true)) {
                    $ids[] = $child;
                }
            }
        }
        return $ids;
    }
}
