<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// Read-only physical index check, including after historical upgrades.
if (getenv('LF_SYNTHETIC_LEDGER_INDEX') !== 'yes') {
    throw new RuntimeException('Ledger index check requires a disposable lab opt-in');
}
require '/var/www/html/config/config.php';
if (!isset($CONFIG) || !is_array($CONFIG)) {
    throw new RuntimeException('Missing synthetic Nextcloud configuration');
}
$type = (string)($CONFIG['dbtype'] ?? '');
$prefix = (string)($CONFIG['dbtableprefix'] ?? 'oc_');
if (!preg_match('/^[A-Za-z0-9_]+$/D', $prefix)) {
    throw new RuntimeException('Invalid database table prefix');
}
$table = $prefix . 'lf_postings';
if ($type === 'sqlite3') {
    $db = new PDO('sqlite:' . (string)$CONFIG['datadirectory'] . '/' . (string)$CONFIG['dbname'] . '.db');
} elseif (in_array($type, ['pgsql', 'mysql'], true)) {
    $db = new PDO($type . ':host=' . (string)$CONFIG['dbhost'] . ';dbname=' . (string)$CONFIG['dbname'],
        (string)$CONFIG['dbuser'], (string)$CONFIG['dbpassword']);
} else {
    throw new RuntimeException('Unsupported disposable database engine');
}
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$indexes = [];
if ($type === 'sqlite3') {
    foreach ($db->query('PRAGMA index_list(' . $db->quote($table) . ')')->fetchAll(PDO::FETCH_ASSOC) as $index) {
        if ((int)$index['partial'] !== 0) {
            continue;
        }
        $columns = $db->query('PRAGMA index_info(' . $db->quote($index['name']) . ')')->fetchAll(PDO::FETCH_ASSOC);
        $indexes[$index['name']] = array_column($columns, 'name');
    }
} elseif ($type === 'pgsql') {
    $query = $db->prepare("SELECT i.relname AS index_name, a.attname AS column_name
        FROM pg_class t JOIN pg_namespace n ON n.oid = t.relnamespace
        JOIN pg_index x ON x.indrelid = t.oid JOIN pg_class i ON i.oid = x.indexrelid
        CROSS JOIN LATERAL unnest(x.indkey::smallint[]) WITH ORDINALITY AS k(attnum, ordinality)
        JOIN pg_attribute a ON a.attrelid = t.oid AND a.attnum = k.attnum
        WHERE n.nspname = current_schema() AND t.relname = ? AND x.indisvalid
        AND x.indpred IS NULL AND x.indexprs IS NULL AND k.ordinality <= x.indnkeyatts
        ORDER BY i.relname, k.ordinality");
    $query->execute([$table]);
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $indexes[$row['index_name']][] = $row['column_name'];
    }
} else {
    $query = $db->prepare('SELECT INDEX_NAME AS index_name, COLUMN_NAME AS column_name
        FROM information_schema.statistics WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
        ORDER BY INDEX_NAME, SEQ_IN_INDEX');
    $query->execute([$table]);
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $indexes[$row['index_name']][] = $row['column_name'];
    }
}
if (!in_array(['space_id', 'account_id', 'journal_id'], $indexes, true)) {
    throw new RuntimeException('Missing scoped ledger join index on ' . $type);
}
if (in_array(['space_id', 'account_id'], $indexes, true)) {
    throw new RuntimeException('Redundant legacy ledger account index on ' . $type);
}
echo "PASS: scoped ledger join index on $type\n";
