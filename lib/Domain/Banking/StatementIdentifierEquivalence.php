<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;
use RuntimeException;

/**
 * Partition the bounded, opaque upload identifiers using the database's
 * storage equality. No data rows are read or written by this operation.
 */
final class StatementIdentifierEquivalence {
    public function __construct(private IDBConnection $db, private IConfig $config) {}

    private static function identifier(string $name): string {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    /** @return array<int,int> Upload ordinal => first equivalent ordinal. */
    public function representatives(array $ids, string $table = 'lfb_transactions'): array {
        if ($ids === [] || count($ids) > 500 || !array_is_list($ids)) {
            throw new RuntimeException('Invalid bounded statement identifiers');
        }
        $physicalTable = $this->config->getSystemValueString('dbtableprefix', 'oc_') . $table;
        $identity = range(0, count($ids) - 1);
        // Both parsers guarantee ASCII identifiers with no spaces and exact
        // spelling uniqueness. Binary/deterministic equality needs no grouping.
        $provider = $this->db->getDatabaseProvider();
        if ($provider === IDBConnection::PLATFORM_MYSQL) {
            $metadata = $this->db->executeQuery(
                "SELECT CHARACTER_SET_NAME AS charset_name, COLLATION_NAME AS collation_name
                 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'external_id'",
                [$physicalTable])->fetchAssociative();
            $charset = $metadata['charset_name'] ?? '';
            $collation = $metadata['collation_name'] ?? '';
            // These are server-provided SQL identifiers, not request data.
            if (!preg_match('/\\A[A-Za-z0-9_]+\\z/', $charset)
                || !preg_match('/\\A[A-Za-z0-9_]+\\z/', $collation)) {
                throw new RuntimeException('Unknown statement identifier collation');
            }
            if (str_ends_with($collation, '_bin') || $collation === 'binary') {
                return $identity;
            }
            $expression = 'CONVERT(? USING ' . $charset . ') COLLATE ' . $collation;
        } elseif ($provider === IDBConnection::PLATFORM_POSTGRES) {
            $metadata = $this->db->executeQuery(
                "SELECT n.nspname AS collation_schema, c.collname AS collation_name,
                        CASE WHEN c.collisdeterministic THEN 1 ELSE 0 END AS deterministic
                 FROM pg_catalog.pg_attribute a
                 JOIN pg_catalog.pg_collation c ON c.oid = a.attcollation
                 JOIN pg_catalog.pg_namespace n ON n.oid = c.collnamespace
                 WHERE a.attrelid = to_regclass(?) AND a.attname = 'external_id' AND NOT a.attisdropped",
                [self::identifier($physicalTable)])->fetchAssociative();
            if (!$metadata) {
                throw new RuntimeException('Unknown statement identifier collation');
            }
            if ((int)$metadata['deterministic'] === 1) {
                return $identity;
            }
            $expression = 'CAST(? AS VARCHAR(128)) COLLATE '
                . self::identifier($metadata['collation_schema']) . '.' . self::identifier($metadata['collation_name']);
        } elseif ($provider === IDBConnection::PLATFORM_SQLITE) {
            $metadata = $this->db->executeQuery(
                "SELECT DISTINCT x.coll AS collation_name FROM pragma_index_list(?) i
                 JOIN pragma_index_xinfo(i.name) x
                 WHERE i.\"unique\" = 1 AND i.partial = 0 AND x.key = 1 AND x.name = 'external_id'",
                [$physicalTable])->fetchAllAssociative();
            if (count($metadata) !== 1) {
                throw new RuntimeException('Unknown statement identifier collation');
            }
            $collation = $metadata[0]['collation_name'];
            if (strcasecmp($collation, 'BINARY') === 0) {
                return $identity;
            }
            $expression = 'CAST(? AS TEXT) COLLATE ' . self::identifier($collation);
        } else {
            throw new RuntimeException('Unsupported statement identifier database');
        }
        // One bounded relation spans the WHOLE upload, not each lookup batch.
        // All ID values are bound. Ordinals are internal integers.
        $selects = [];
        foreach ($ids as $index => $_) {
            $selects[] = 'SELECT ' . $expression . ' AS candidate, ' . $index . ' AS ordinal';
        }
        $groups = $this->db->executeQuery(
            'SELECT ordinal, MIN(ordinal) OVER (PARTITION BY candidate) AS first_ordinal FROM ('
            . implode(' UNION ALL ', $selects) . ') AS uploaded_ids ORDER BY ordinal',
            $ids, array_fill(0, count($ids), IQueryBuilder::PARAM_STR))->fetchAllAssociative();
        if (count($groups) !== count($ids)) {
            throw new RuntimeException('Incomplete statement identifier partition');
        }
        return array_map(static fn(array $row): int => (int)$row['first_ordinal'], $groups);
    }
}
