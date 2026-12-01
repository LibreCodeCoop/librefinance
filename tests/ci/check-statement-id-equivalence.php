<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

if (getenv('LF_SYNTHETIC_STATEMENT_IDS') !== 'yes') {
    throw new RuntimeException('Statement ID test requires a disposable lab opt-in');
}
require_once '/var/www/html/lib/base.php';
require_once dirname(__DIR__, 2) . '/lib/Domain/Banking/StatementIdentifierEquivalence.php';

use OCA\LibreFinance\Domain\Banking\StatementIdentifierEquivalence;
use OCP\IDBConnection;
use OCP\IConfig;

$db = \OC::$server->get(IDBConnection::class);
$config = \OC::$server->get(IConfig::class);
$prefix = $config->getSystemValueString('dbtableprefix', 'oc_');
if (!preg_match('/\A[A-Za-z0-9_]+\z/', $prefix)) {
    throw new RuntimeException('Invalid disposable table prefix');
}
$logical = 'lf_id_eq_' . bin2hex(random_bytes(6));
$physical = $prefix . $logical;
$provider = $db->getDatabaseProvider();
$service = new StatementIdentifierEquivalence($db, $config);
$ids = ['alias-a'];
for ($i = 1; $i < 499; ++$i) {
    $ids[] = 'filler-' . $i;
}
$ids[] = 'ALIAS-a';
$identity = range(0, 499);
$equivalent = $identity;
$equivalent[499] = 0;
$collation = $logical . '_ci';
$created = false;
$createdCollation = false;
try {
    if ($provider === IDBConnection::PLATFORM_MYSQL) {
        $type = 'VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci';
    } elseif ($provider === IDBConnection::PLATFORM_SQLITE) {
        $type = 'VARCHAR(128) COLLATE NOCASE';
    } elseif ($provider === IDBConnection::PLATFORM_POSTGRES) {
        $db->executeStatement("CREATE COLLATION $collation (provider = icu, locale = 'und-u-ks-level2', deterministic = false)");
        $createdCollation = true;
        $type = "VARCHAR(128) COLLATE $collation";
    } else {
        throw new RuntimeException('Unsupported disposable database');
    }
    $db->executeStatement("CREATE TABLE $physical (space_id INT NOT NULL, bank_account_id INT NOT NULL,
        external_id $type NOT NULL, UNIQUE (space_id, bank_account_id, external_id))");
    $created = true;
    if ($service->representatives($ids, $logical) !== $equivalent) {
        throw new RuntimeException('Collation-equivalent absent IDs were not grouped across all 500 ordinals');
    }
    // The table stays empty throughout; comparison never creates evidence.
    if ((int)$db->executeQuery("SELECT COUNT(*) FROM $physical")->fetchOne() !== 0) {
        throw new RuntimeException('Read-only ID partition modified fixture data');
    }
    echo "PASS: 500 absent IDs grouped with real case-insensitive collation on $provider\n";
} finally {
    if ($created) {
        $db->executeStatement("DROP TABLE $physical");
    }
    if ($createdCollation) {
        $db->executeStatement("DROP COLLATION $collation");
    }
}
// Explicitly test distinct spellings under the ordinary case-sensitive schema.
if ($service->representatives($ids) !== $identity) {
    throw new RuntimeException('Default statement schema did not preserve opaque case-sensitive identifiers');
}
echo "PASS: default case-sensitive statement schema preserves all 500 IDs\n";
echo "ALL CHECKS PASSED: 2\n";
