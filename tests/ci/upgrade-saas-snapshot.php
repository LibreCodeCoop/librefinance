<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// Read-only comparison of every historical row in the disposable fixture DB.
if (getenv('LF_SYNTHETIC_SAAS_UPGRADE') !== 'yes') {
    throw new RuntimeException('Synthetic upgrade opt-in required');
}
require_once '/var/www/html/lib/base.php';
$db = \OC::$server->get(\OCP\IDBConnection::class);
$coreTables = ['lf_spaces', 'lf_members', 'lf_group_grants', 'lf_accounts', 'lf_journals',
    'lf_postings', 'lf_audit', 'lf_companies'];
// Require the populated fixture on both sides so an empty snapshot cannot pass by equality.
$expectedCounts = [
    'lf_journal_claims' => 2,
    'lf_contacts' => 1,
    'lfb_transactions' => 2,
    'lfb_audit' => 3,
    'lfi_tax_series' => 1,
    'lfi_tax_rules' => 1,
    'lfi_invoices' => 1,
    'lfi_invoice_lines' => 2,
    'lfi_allocations' => 1,
    'lfi_audit' => 3,
    'lf_invoice_obligation_links' => 1,
    'lfob_obligations' => 1,
    'lfob_settlements' => 1,
    'lfob_audit' => 2,
    'lfr_saved_reports' => 2,
    'lf_items' => 2,
];
// Additive nullable columns created after the reviewed SaaS intermediate (0.18.38): the
// historical rows must keep NULL, nothing is inferred or backfilled. Only a snapshot taken
// on an intermediate-phase run may lack them.
$additiveNullable = [
    'lf_contacts' => ['logo_version', 'user_id'],
    'lfb_transactions' => ['counterparty'],
];
// Transitional columns added and dropped again after the intermediate (Version008100, Version008400):
// the target has none of them.
$droppedColumns = [
    'lf_contacts' => ['default_attributed_contact_id'],
    'lf_journals' => ['attributed_contact_id'],
    'lfi_invoices' => ['attributed_contact_id'],
    'lfi_invoice_lines' => ['attributed_contact_id'],
];
$onTarget = getenv('LF_UPGRADE_PHASE') === 'after' && getenv('LF_UPGRADE_INTERMEDIATE_PHASE') !== 'yes';
$tables = [...$coreTables, ...array_keys($expectedCounts)];
foreach ($tables as $table) {
    $qb = $db->getQueryBuilder();
    $result = $qb->select('*')->from($table)->orderBy('id','ASC')->executeQuery();
    $rowCount = 0;
    while (($row = $result->fetchAssociative()) !== false) {
        ++$rowCount;
        foreach ($additiveNullable[$table] ?? [] as $column) {
            if ($onTarget && !array_key_exists($column, $row)) {
                throw new RuntimeException("Missing additive column $table.$column");
            }
            if (($row[$column] ?? null) !== null) {
                throw new RuntimeException("Invented historical value in $table.$column");
            }
            unset($row[$column]);
        }
        foreach ($droppedColumns[$table] ?? [] as $column) {
            if ($onTarget && array_key_exists($column, $row)) {
                throw new RuntimeException("Dropped column still present: $table.$column");
            }
            unset($row[$column]);
        }
        if ($table === 'lf_journal_claims') {
            // Version008000: a bank claim covers the posting of its statement line, so it gets
            // the account of that line; every other claim keeps 0, the whole journal.
            if ($onTarget && !array_key_exists('account_id', $row)) {
                throw new RuntimeException('Missing additive column lf_journal_claims.account_id');
            }
            if (array_key_exists('account_id', $row)) {
                $expectedAccount = 0;
                if ($row['module_id'] === 'librefinance_banking') {
                    $line = $db->getQueryBuilder();
                    $expectedAccount = (int)$line->select('bank_account_id')->from('lfb_transactions')
                        ->where($line->expr()->eq('id', $line->createNamedParameter(
                            (int)substr((string)$row['reference'], strlen('bank:')), \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                        ->andWhere($line->expr()->eq('space_id', $line->createNamedParameter(
                            (int)$row['space_id'], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
                        ->executeQuery()->fetchOne();
                    if ($expectedAccount < 1) {
                        throw new RuntimeException('Historical bank claim lost its statement line');
                    }
                }
                if ((int)$row['account_id'] !== $expectedAccount) {
                    throw new RuntimeException('Historical claim does not cover the posting of its statement line');
                }
            }
            unset($row['account_id']);
        }
        if ($table === 'lfob_obligations') {
            // Version008200 renames the generated English description of a sale's receivable.
            // Require exactly that change, then compare the row by its original text.
            $expectedDescription = $onTarget ? 'Venda UPGRADE-INV' : 'Invoice UPGRADE-INV';
            if ($row['description'] !== $expectedDescription) {
                throw new RuntimeException('Unexpected historical obligation description');
            }
            $row['description'] = 'Invoice UPGRADE-INV';
        }
        if ($table === 'lf_spaces') {
            // Additive nullable time zone: historical spaces keep NULL (the
            // owner's/instance zone applies) and no zone is ever invented. The
            // column is absent at intermediate versions of a chained upgrade.
            if (array_key_exists('timezone', $row) && $row['timezone'] !== null) {
                throw new RuntimeException('Invented historical space time zone');
            }
            unset($row['timezone']);
            // Additive nullable setting as well: historical spaces keep NULL (the default).
            if (($row['contact_recent_years'] ?? null) !== null) {
                throw new RuntimeException('Invented historical space contact setting');
            }
            unset($row['contact_recent_years']);
        }
        if ($table === 'lf_contacts') {
            // These nullable columns are additive. Historical contacts must
            // retain every old value and must not acquire invented addresses.
            $profileColumns = ['contact_person', 'phone', 'website'];
            foreach (['billing_', 'shipping_'] as $prefix) {
                foreach (['line1', 'line2', 'city', 'region', 'postal_code', 'country'] as $field) {
                    $profileColumns[] = $prefix . $field;
                }
            }
            foreach ($profileColumns as $column) {
                if (getenv('LF_UPGRADE_PHASE') === 'after'
                    && (!array_key_exists($column, $row) || $row[$column] !== null)) {
                    throw new RuntimeException('Missing or invented historical contact profile field: ' . $column);
                }
                if (array_key_exists($column, $row) && $row[$column] !== null) {
                    throw new RuntimeException('Unexpected populated contact profile in legacy fixture');
                }
                unset($row[$column]);
            }
        }
        if ($table === 'lfb_transactions') {
            // Additive nullable source_id: historical imports keep NULL and are
            // reported as source_unpreserved; no provenance is ever backfilled.
            if (getenv('LF_UPGRADE_PHASE') === 'after'
                && (!array_key_exists('source_id', $row) || $row['source_id'] !== null)) {
                throw new RuntimeException('Missing or invented historical bank source_id');
            }
            if (array_key_exists('source_id', $row) && $row['source_id'] !== null) {
                throw new RuntimeException('Unexpected populated bank source_id in legacy fixture');
            }
            unset($row['source_id']);
        }
        if ($table === 'lf_items') {
            // Additive nullable catalog columns: legacy rows must stay NULL (missing)
            // and unit_price_minor must never be copied into sale/purchase price.
            foreach (['unit_code', 'unit_label', 'sale_price_minor', 'purchase_price_minor'] as $column) {
                if (getenv('LF_UPGRADE_PHASE') === 'after'
                    && (!array_key_exists($column, $row) || $row[$column] !== null)) {
                    throw new RuntimeException('Missing or invented historical catalog field: ' . $column);
                }
                if (array_key_exists($column, $row) && $row[$column] !== null) {
                    throw new RuntimeException('Unexpected populated catalog field in legacy fixture');
                }
                unset($row[$column]);
            }
        }
        if ($table === 'lfi_audit') {
            // Additive nullable cancellation reason: historical audit rows keep
            // NULL and no reason is ever backfilled or invented.
            if (getenv('LF_UPGRADE_PHASE') === 'after'
                && (!array_key_exists('reason', $row) || $row['reason'] !== null)) {
                throw new RuntimeException('Missing or invented historical invoice audit reason');
            }
            if (array_key_exists('reason', $row) && $row['reason'] !== null) {
                throw new RuntimeException('Unexpected populated invoice audit reason in legacy fixture');
            }
            unset($row['reason']);
        }
        if ($table === 'lf_accounts') {
            // Additive hierarchy columns. The restore rehearsal also snapshots with
            // phase "after", so the check must accept any valid hierarchy state: the
            // columns must exist with a valid kind and a null or integer parent. The
            // original columns stay compared unchanged; the legacy fixture itself
            // has no hierarchy columns before the upgrade.
            $normalizedParent = null;
            if (getenv('LF_UPGRADE_PHASE') === 'after') {
                $rawParent = $row['parent_id'] ?? null;
                $validParent = !array_key_exists('parent_id', $row) ? false
                    : ($rawParent === null
                        || (is_int($rawParent) && $rawParent > 0)
                        || (is_string($rawParent) && preg_match('/^[1-9][0-9]*$/', $rawParent) === 1));
                if (!in_array($row['kind'] ?? null, ['leaf', 'group'], true) || !$validParent) {
                    throw new RuntimeException('Historical account lacks a valid hierarchy state');
                }
                $normalizedParent = $rawParent === null ? null : (int)$rawParent;
            }
            // Phase "before" is only the legacy side of an upgrade comparison; any snapshot of an
            // already migrated instance (including manual restore rehearsals) must use "after".
            if (getenv('LF_UPGRADE_PHASE') !== 'after'
                && (array_key_exists('kind', $row) || array_key_exists('parent_id', $row))) {
                throw new RuntimeException('Unexpected hierarchy columns in legacy fixture');
            }
            // The row line stays comparable with the legacy fixture (no new columns).
            // The hierarchy is emitted on its own line: the legacy side states the
            // invariant (flat account = leaf without parent) and the "after" side
            // prints the stored values, so an upgrade must yield leaf/null and a
            // restore comparison detects any lost parent or changed kind.
            $hierarchy = getenv('LF_UPGRADE_PHASE') === 'after'
                ? ['kind' => $row['kind'], 'parent_id' => $normalizedParent]
                : ['kind' => 'leaf', 'parent_id' => null];
            unset($row['kind'], $row['parent_id']);
            echo 'lf_account_hierarchy|', (int)$row['id'], '|',
                json_encode($hierarchy, JSON_THROW_ON_ERROR), PHP_EOL;
            // The creation idempotency records live in their own table (lf_acct_requests): the
            // historical lf_accounts rows gain no further column.
            // Additive nullable nature override (Version007500): historical accounts keep NULL
            // (nature derived from the class); an override is never inferred or backfilled. The
            // reviewed SaaS intermediate predates the column, so only a snapshot taken on an
            // intermediate-phase run may lack it.
            $natureMayBeAbsent = getenv('LF_UPGRADE_INTERMEDIATE_PHASE') === 'yes';
            if (getenv('LF_UPGRADE_PHASE') === 'after'
                && ((!$natureMayBeAbsent && !array_key_exists('nature', $row))
                    || ($row['nature'] ?? null) !== null)) {
                throw new RuntimeException('Missing or invented historical account nature');
            }
            if (array_key_exists('nature', $row) && $row['nature'] !== null) {
                throw new RuntimeException('Unexpected populated account nature in legacy fixture');
            }
            unset($row['nature']);
            // Additive nullable cash flow activity (Version008500), NULL being operating: same rule.
            if (getenv('LF_UPGRADE_PHASE') === 'after' && !$natureMayBeAbsent && !array_key_exists('cash_flow_activity', $row)
                || ($row['cash_flow_activity'] ?? null) !== null) {
                throw new RuntimeException('Missing or invented historical cash flow activity');
            }
            unset($row['cash_flow_activity']);
        }
        if ($table === 'lf_postings') {
            // Additive typed posting columns: historical rows keep NULL (legacy
            // identity semantics). Nothing may be backfilled or invented; IDs,
            // amount_minor and currency are still compared verbatim below.
            foreach (['functional_currency', 'functional_scale', 'original_currency', 'original_scale',
                'original_minor', 'leg_kind', 'leg_reason', 'leg_evidence', 'fx_rate_id', 'fx_rate',
                'fx_source_scale', 'fx_target_scale', 'fx_metadata_version', 'fx_effective_on',
                'policy_version'] as $column) {
                if (getenv('LF_UPGRADE_PHASE') === 'after'
                    && (!array_key_exists($column, $row) || $row[$column] !== null)) {
                    throw new RuntimeException('Missing or invented historical typed posting field: ' . $column);
                }
                if (array_key_exists($column, $row) && $row[$column] !== null) {
                    throw new RuntimeException('Unexpected populated typed posting field in legacy fixture');
                }
                unset($row[$column]);
            }
        }
        if ($table === 'lfi_invoices') {
            // Additive nullable document category (Version005500): historical
            // documents keep NULL; a category is never inferred or backfilled. The
            // reviewed SaaS intermediate (0.18.38) predates the column, so only a
            // snapshot taken on an intermediate-phase run may lack it.
            $categoryMayBeAbsent = getenv('LF_UPGRADE_INTERMEDIATE_PHASE') === 'yes';
            if (getenv('LF_UPGRADE_PHASE') === 'after'
                && ((!$categoryMayBeAbsent && !array_key_exists('category_id', $row))
                    || ($row['category_id'] ?? null) !== null)) {
                throw new RuntimeException('Missing or invented historical document category');
            }
            if (array_key_exists('category_id', $row) && $row['category_id'] !== null) {
                throw new RuntimeException('Unexpected populated document category in legacy fixture');
            }
            unset($row['category_id']);
        }
        if ($table === 'lfi_allocations') {
            // Additive nullable idempotency columns (issue #378): historical
            // allocations keep NULL; no key or hash is ever backfilled.
            foreach (['operation_key', 'request_hash'] as $column) {
                if (getenv('LF_UPGRADE_PHASE') === 'after'
                    && (!array_key_exists($column, $row) || $row[$column] !== null)) {
                    throw new RuntimeException('Missing or invented historical allocation field: ' . $column);
                }
                if (array_key_exists($column, $row) && $row[$column] !== null) {
                    throw new RuntimeException('Unexpected populated allocation field in legacy fixture');
                }
                unset($row[$column]);
            }
        }
        ksort($row,SORT_STRING);
        echo $table, '|', json_encode($row,JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), PHP_EOL;
    }
    $result->closeCursor();
    if (isset($expectedCounts[$table]) && $rowCount !== $expectedCounts[$table]) {
        throw new RuntimeException("Expected {$expectedCounts[$table]} synthetic rows in $table, got $rowCount");
    }
}
// Consumed account-create tokens (request_hash and account_id survive the account's deletion), so a
// restore that drops one is visible. Read only on the migrated side ("after"); the legacy side has no
// such table, and an empty table (the ordinary upgrade fixture) prints nothing. Not part of
// $expectedCounts (that list requires rows). A restore comparison proves token survival only
// when the seed or runner actually creates a consumed token.
if (getenv('LF_UPGRADE_PHASE') === 'after') {
    try {
        $qb = $db->getQueryBuilder();
        $tokens = $qb->select('*')->from('lf_acct_requests')->orderBy('id', 'ASC')->executeQuery();
        while (($row = $tokens->fetchAssociative()) !== false) {
            ksort($row, SORT_STRING);
            echo 'lf_acct_requests|', json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), PHP_EOL;
        }
        $tokens->closeCursor();
    } catch (\OCP\DB\Exception $e) {
        throw new RuntimeException('The migrated schema lacks a readable lf_acct_requests table', 0, $e);
    }
}
// Explicit historical grant and ownership IDs. The before/after row diff proves they are unchanged.
$qb = $db->getQueryBuilder();
$member = $qb->select('id', 'space_id', 'role')->from('lf_members')
    ->where($qb->expr()->eq('uid', $qb->createNamedParameter('lfmaintestB')))
    ->andWhere($qb->expr()->eq('role', $qb->createNamedParameter('viewer')))
    ->executeQuery()->fetchAllAssociative();
$qb = $db->getQueryBuilder();
$grant = $qb->select('id', 'space_id', 'role')->from('lf_group_grants')
    ->where($qb->expr()->eq('group_gid', $qb->createNamedParameter('lf_synth_legacy_upgrade')))
    ->andWhere($qb->expr()->eq('role', $qb->createNamedParameter('viewer')))
    ->executeQuery()->fetchAllAssociative();
if (count($member) !== 1 || count($grant) !== 1 || (int)$member[0]['id'] < 1 || (int)$grant[0]['id'] < 1
    || (int)$member[0]['space_id'] !== (int)$grant[0]['space_id']) {
    throw new RuntimeException('Historical viewer member or group grant did not retain its ID, space and role');
}
echo 'legacy_grant_ids|', json_encode(['member' => (int)$member[0]['id'], 'group' => (int)$grant[0]['id'],
    'space' => (int)$member[0]['space_id']], JSON_THROW_ON_ERROR), PHP_EOL;
// Chained post-SaaS run only (explicit opt-in): the SaaS rows were created on purpose by the
// synthetic 'postseed' action, so dump them in a deterministic order (by id, sorted keys) for a
// byte-equality comparison across a second upgrade. The legacy-only run never sets this flag.
$postSaas = getenv('LF_UPGRADE_POST_SAAS') === 'yes';
if ($postSaas) {
    if (getenv('LF_UPGRADE_PHASE') !== 'after') {
        throw new RuntimeException('The post-SaaS snapshot requires the migrated phase');
    }
    foreach (['lf_environments', 'lf_environment_groups', 'lf_environment_spaces',
        'lf_saas_company_workspaces', 'lf_saas_space_claims', 'lf_governance_delegates',
        'lf_saas_external_grants', 'lf_saas_external_audit', 'lf_environment_audit',
        'lf_saas_policy_values', 'lf_saas_policy_audit'] as $table) {
        $qb = $db->getQueryBuilder();
        $result = $qb->select('*')->from($table)->orderBy('id', 'ASC')->executeQuery();
        while (($row = $result->fetchAssociative()) !== false) {
            ksort($row, SORT_STRING);
            echo 'post_saas:', $table, '|', json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), PHP_EOL;
        }
        $result->closeCursor();
    }
}
if (getenv('LF_UPGRADE_PHASE') === 'after') {
    // The legacy-only run keeps this guard: no ownership may be inferred. Only the explicit
    // post-SaaS flag skips these three emptiness checks.
    foreach ($postSaas ? [] : ['lf_environment_spaces','lf_saas_company_workspaces','lf_environments'] as $table) {
        $qb = $db->getQueryBuilder();
        $count = $qb->selectAlias($qb->func()->count('*'),'count')->from($table)->executeQuery()->fetchOne();
        if ((int)$count !== 0) throw new RuntimeException('Upgrade inferred new SaaS ownership');
    }
    // Origin identities are additive: the table exists and no provenance is
    // guessed, so every historical document remains "unknown".
    $qb = $db->getQueryBuilder();
    $count = $qb->selectAlias($qb->func()->count('*'), 'count')->from('lfi_origin_identities')->executeQuery()->fetchOne();
    if ((int)$count !== 0) throw new RuntimeException('Upgrade invented origin identities');
    // Party identity snapshots (#445) are additive and never backfilled from the live
    // contacts: the table exists, is empty, and its (space, invoice) key is unique, so every
    // historical document stays "unknown" until a real issue transaction records one.
    $qb = $db->getQueryBuilder();
    $count = $qb->selectAlias($qb->func()->count('*'), 'count')->from('lfi_party_snapshots')->executeQuery()->fetchOne();
    if ((int)$count !== 0) throw new RuntimeException('Upgrade backfilled party snapshots from contacts');
    $snapPrefix = (string)\OC::$server->get(\OCP\IConfig::class)->getSystemValueString('dbtableprefix', 'oc_');
    $snapUnique = [];
    foreach ($db->createSchema()->getTable($snapPrefix . 'lfi_party_snapshots')->getIndexes() as $index) {
        if ($index->isUnique() && !$index->isPrimary()) $snapUnique[] = $index->getColumns();
    }
    if (!in_array(['space_id', 'invoice_id'], $snapUnique, true)) {
        throw new RuntimeException('Missing party snapshot unique key');
    }
    // Recurrence templates and occurrences are additive: both tables exist and the upgrade
    // never infers a schedule or generates an obligation from historical titles.
    foreach (['lfob_rec_templates', 'lfob_rec_occurrences'] as $table) {
        $qb = $db->getQueryBuilder();
        $count = $qb->selectAlias($qb->func()->count('*'), 'count')->from($table)->executeQuery()->fetchOne();
        if ((int)$count !== 0) throw new RuntimeException('Upgrade invented recurrence data in ' . $table);
    }
    // Approved recurring invoice/bill templates (#418) are additive: both tables exist, are empty
    // (no schedule or draft is inferred from historical invoices), the occurrence identity is unique
    // per template, and historical invoices keep their counts and statuses.
    foreach (['lfi_rec_templates', 'lfi_rec_occurrences'] as $table) {
        $qb = $db->getQueryBuilder();
        $count = $qb->selectAlias($qb->func()->count('*'), 'count')->from($table)->executeQuery()->fetchOne();
        if ((int)$count !== 0) throw new RuntimeException('Upgrade invented recurring commercial data in ' . $table);
    }
    $recPrefix = (string)\OC::$server->get(\OCP\IConfig::class)->getSystemValueString('dbtableprefix', 'oc_');
    $recSchema = $db->createSchema();
    $recUnique = [];
    foreach ($recSchema->getTable($recPrefix . 'lfi_rec_occurrences')->getIndexes() as $index) {
        if ($index->isUnique() && !$index->isPrimary()) $recUnique[] = $index->getColumns();
    }
    if (!in_array(['template_id', 'occurrence_index'], $recUnique, true)) {
        throw new RuntimeException('Missing recurring occurrence identity unique key');
    }
    $qb = $db->getQueryBuilder();
    $qb->select('id')->from('lfi_invoices')->where($qb->expr()->like('number', $qb->createNamedParameter('REC-%')));
    if ($qb->setMaxResults(1)->executeQuery()->fetchOne() !== false) {
        throw new RuntimeException('Upgrade generated a recurring draft');
    }
    // Bank connections (#332) are additive: both tables exist and the upgrade never infers a
    // provider binding, credential reference or lifecycle event from historical bank rows.
    foreach (['lfb_connections', 'lfb_connection_events'] as $table) {
        $qb = $db->getQueryBuilder();
        $count = $qb->selectAlias($qb->func()->count('*'), 'count')->from($table)->executeQuery()->fetchOne();
        if ((int)$count !== 0) throw new RuntimeException('Upgrade invented bank connection data in ' . $table);
    }
    // Provider account binding (#387) is additive: the nullable bounded column exists and the
    // upgrade never infers an account identifier for any legacy connection row.
    $bindTable = (string)\OC::$server->get(\OCP\IConfig::class)->getSystemValueString('dbtableprefix', 'oc_')
        . 'lfb_connections';
    $bindSchema = $db->createSchema();
    if (!$bindSchema->getTable($bindTable)->hasColumn('provider_account_ref')) {
        throw new RuntimeException('Missing provider_account_ref column');
    }
    $bindColumn = $bindSchema->getTable($bindTable)->getColumn('provider_account_ref');
    if ($bindColumn->getNotnull() || $bindColumn->getLength() !== 20) {
        throw new RuntimeException('provider_account_ref must be nullable and bounded to 20 characters');
    }
    $qb = $db->getQueryBuilder();
    $count = $qb->selectAlias($qb->func()->count('*'), 'count')->from('lfb_connections')
        ->where($qb->expr()->isNotNull('provider_account_ref'))->executeQuery()->fetchOne();
    if ((int)$count !== 0) throw new RuntimeException('Upgrade invented a provider account binding');
    // Scheduled catch-up (#372): auto_sync exists with its scan index, no connection is opted
    // in by the upgrade, and the timed job is registered.
    $connSchema = $db->createSchema();
    $connTable = $connSchema->getTable((string)\OC::$server->get(\OCP\IConfig::class)->getSystemValueString('dbtableprefix', 'oc_') . 'lfb_connections');
    if (!$connTable->hasColumn('auto_sync') || !$connTable->hasIndex('lfbc_auto_scan')) {
        throw new RuntimeException('Missing bank auto_sync column or scan index');
    }
    $qb = $db->getQueryBuilder();
    $count = $qb->selectAlias($qb->func()->count('*'), 'count')->from('lfb_connections')
        ->where($qb->expr()->neq('auto_sync', $qb->createNamedParameter(0, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
        ->executeQuery()->fetchOne();
    if ((int)$count !== 0) throw new RuntimeException('Upgrade opted a connection into automatic sync');
    if (!\OC::$server->get(\OCP\BackgroundJob\IJobList::class)->has(\OCA\LibreFinance\BackgroundJob\BankSynchronizationJob::class, null)) {
        throw new RuntimeException('BankSynchronizationJob is not registered');
    }
    // Synchronization checkpoints (#352) are additive: both tables exist and the upgrade never
    // infers a checkpoint, lease or sync history from historical bank rows or connections.
    foreach (['lfb_sync_checkpoints', 'lfb_sync_history'] as $table) {
        $qb = $db->getQueryBuilder();
        $count = $qb->selectAlias($qb->func()->count('*'), 'count')->from($table)->executeQuery()->fetchOne();
        if ((int)$count !== 0) throw new RuntimeException('Upgrade invented sync progress in ' . $table);
    }
    // Safe synchronization status (#361) is additive: the five nullable columns exist and the
    // upgrade never infers a status, failure code, attempt time or staged count for any row.
    $syncTable = (string)\OC::$server->get(\OCP\IConfig::class)->getSystemValueString('dbtableprefix', 'oc_')
        . 'lfb_sync_checkpoints';
    $syncSchema = $db->createSchema();
    foreach (['last_status', 'last_failure_code', 'last_attempt_at', 'last_success_at', 'staged_count'] as $column) {
        if (!$syncSchema->getTable($syncTable)->hasColumn($column)) {
            throw new RuntimeException('Missing sync status column: ' . $column);
        }
        if ($syncSchema->getTable($syncTable)->getColumn($column)->getNotnull()) {
            throw new RuntimeException('Sync status column must be nullable: ' . $column);
        }
        $qb = $db->getQueryBuilder();
        $count = $qb->selectAlias($qb->func()->count('*'), 'count')->from('lfb_sync_checkpoints')
            ->where($qb->expr()->isNotNull($column))->executeQuery()->fetchOne();
        if ((int)$count !== 0) throw new RuntimeException('Upgrade invented sync status in ' . $column);
    }
    // Provider statement batches (#351) are additive: the replay ledger exists, is empty (no
    // historical bank row is attributed to a provider batch) and keeps its unique replay key.
    $qb = $db->getQueryBuilder();
    $count = $qb->selectAlias($qb->func()->count('*'), 'count')->from('lfb_provider_batches')->executeQuery()->fetchOne();
    if ((int)$count !== 0) throw new RuntimeException('Upgrade invented provider statement batches');
    $batchTable = (string)\OC::$server->get(\OCP\IConfig::class)->getSystemValueString('dbtableprefix', 'oc_')
        . 'lfb_provider_batches';
    $batchSchema = $db->createSchema();
    if (!$batchSchema->hasTable($batchTable)) throw new RuntimeException('Missing provider batch table');
    $batchUnique = [];
    foreach ($batchSchema->getTable($batchTable)->getIndexes() as $index) {
        if ($index->isUnique() && !$index->isPrimary()) $batchUnique[] = $index->getColumns();
    }
    if (!in_array(['space_id', 'connection_id', 'batch_key'], $batchUnique, true)) {
        throw new RuntimeException('Missing provider batch replay unique key');
    }
    // Historical purchase-bill status evidence (#355) is additive: the table exists and the
    // upgrade never infers a bill origin, paid amount or status from historical documents.
    $qb = $db->getQueryBuilder();
    $count = $qb->selectAlias($qb->func()->count('*'), 'count')->from('lfi_bill_origins')->executeQuery()->fetchOne();
    if ((int)$count !== 0) throw new RuntimeException('Upgrade invented historical bill evidence');
    // Original document evidence (#435) is additive: three nullable columns exist, a legacy origin row
    // (written without them) survives untouched with null evidence, and the guarded migration re-runs.
    $originTable = (string)\OC::$server->get(\OCP\IConfig::class)->getSystemValueString('dbtableprefix', 'oc_')
        . 'lfi_bill_origins';
    $originSchema = $db->createSchema();
    foreach (['source_number' => 80, 'source_notes' => null, 'source_order_reference' => 80] as $column => $length) {
        if (!$originSchema->getTable($originTable)->hasColumn($column)) {
            throw new RuntimeException('Missing bill origin evidence column: ' . $column);
        }
        $definition = $originSchema->getTable($originTable)->getColumn($column);
        if ($definition->getNotnull() || ($length !== null && $definition->getLength() !== $length)) {
            throw new RuntimeException('Bill origin evidence column must be nullable and bounded: ' . $column);
        }
    }
    $legacy = $db->getQueryBuilder();
    $legacyInt = \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT;
    $legacy->insert('lfi_bill_origins')->values([
        'space_id' => $legacy->createNamedParameter(987654, $legacyInt),
        'invoice_id' => $legacy->createNamedParameter(987655, $legacyInt),
        'obligation_id' => $legacy->createNamedParameter(null, $legacyInt),
        'source_status' => $legacy->createNamedParameter('open'),
        'source_reference' => $legacy->createNamedParameter('legacy-ref'),
        'source_total_minor' => $legacy->createNamedParameter(1000, $legacyInt),
        'source_paid_minor' => $legacy->createNamedParameter(0, $legacyInt),
        'outstanding_minor' => $legacy->createNamedParameter(1000, $legacyInt),
        'created_by' => $legacy->createNamedParameter('legacy-user'),
        'created_at' => $legacy->createNamedParameter(1700000000, $legacyInt),
    ])->executeStatement();
    $output = new class implements \OCP\Migration\IOutput {
        public function debug(string $message): void {}
        public function info($message): void {}
        public function warning($message): void {}
        public function startProgress($max = 0): void {}
        public function advance($step = 1, $description = ''): void {}
        public function finishProgress(): void {}
    };
    // The migration looks tables up by their UNPREFIXED name, as in production. Use the pinned
    // Nextcloud SchemaWrapper (see tests/integration/account-deletion.php) over the real connection
    // and prove the unprefixed table is visible, so the re-run cannot pass by finding nothing.
    $migrationWrapper = new \OC\DB\SchemaWrapper(\OC::$server->get(\OC\DB\Connection::class));
    if (!$migrationWrapper->hasTable('lfi_bill_origins')) {
        throw new RuntimeException('Unprefixed lfi_bill_origins is not visible to the migration schema');
    }
    foreach (['source_number', 'source_notes', 'source_order_reference'] as $column) {
        if (!$migrationWrapper->getTable('lfi_bill_origins')->hasColumn($column)) {
            throw new RuntimeException('Migration schema lacks evidence column: ' . $column);
        }
    }
    $rerun = (new \OCA\LibreFinance\Migration\Version005000Date20261214025248())
        ->changeSchema($output, static fn() => $migrationWrapper, []);
    if ($rerun !== null) throw new RuntimeException('Evidence migration is not idempotent on re-run');
    $qb = $db->getQueryBuilder();
    $row = $qb->select('source_status', 'source_reference', 'source_total_minor', 'outstanding_minor',
        'source_number', 'source_notes', 'source_order_reference')->from('lfi_bill_origins')
        ->where($qb->expr()->eq('invoice_id', $qb->createNamedParameter(987655, $legacyInt)))
        ->executeQuery()->fetchAssociative();
    if ($row === false || $row['source_status'] !== 'open' || $row['source_reference'] !== 'legacy-ref'
        || (int)$row['source_total_minor'] !== 1000 || (int)$row['outstanding_minor'] !== 1000
        || $row['source_number'] !== null || $row['source_notes'] !== null
        || $row['source_order_reference'] !== null) {
        throw new RuntimeException('Legacy bill origin did not survive with null evidence');
    }
    // An imported row that already carries evidence survives a further guarded re-run byte-for-byte
    // (no new migration; the existing origin columns are reused and nothing is rewritten).
    $kept = $db->getQueryBuilder();
    $keptText = '<b>nota</b> & "x" Orig-Nº 00042/a';
    $kept->insert('lfi_bill_origins')->values([
        'space_id' => $kept->createNamedParameter(987654, $legacyInt),
        'invoice_id' => $kept->createNamedParameter(987656, $legacyInt),
        'obligation_id' => $kept->createNamedParameter(null, $legacyInt),
        'source_status' => $kept->createNamedParameter('open'),
        'source_reference' => $kept->createNamedParameter('kept-ref'),
        'source_number' => $kept->createNamedParameter('Orig-Nº 00042/a'),
        'source_notes' => $kept->createNamedParameter($keptText),
        'source_order_reference' => $kept->createNamedParameter('po-9001'),
        'source_total_minor' => $kept->createNamedParameter(1000, $legacyInt),
        'source_paid_minor' => $kept->createNamedParameter(0, $legacyInt),
        'outstanding_minor' => $kept->createNamedParameter(1000, $legacyInt),
        'created_by' => $kept->createNamedParameter('legacy-user'),
        'created_at' => $kept->createNamedParameter(1700000000, $legacyInt),
    ])->executeStatement();
    $rerun = (new \OCA\LibreFinance\Migration\Version005000Date20261214025248())
        ->changeSchema($output, static fn() => $migrationWrapper, []);
    if ($rerun !== null) throw new RuntimeException('Evidence migration is not idempotent on second re-run');
    $qb = $db->getQueryBuilder();
    $row = $qb->select('source_number', 'source_notes', 'source_order_reference', 'source_total_minor', 'outstanding_minor')
        ->from('lfi_bill_origins')
        ->where($qb->expr()->eq('invoice_id', $qb->createNamedParameter(987656, $legacyInt)))
        ->executeQuery()->fetchAssociative();
    if ($row === false || $row['source_number'] !== 'Orig-Nº 00042/a' || $row['source_notes'] !== $keptText
        || $row['source_order_reference'] !== 'po-9001' || (int)$row['source_total_minor'] !== 1000
        || (int)$row['outstanding_minor'] !== 1000) {
        throw new RuntimeException('Imported bill origin evidence did not survive the upgrade re-run exactly');
    }
    $qb = $db->getQueryBuilder();
    $qb->delete('lfi_bill_origins')
        ->where($qb->expr()->in('invoice_id', $qb->createNamedParameter([987655, 987656],
            \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))->executeStatement();
    // Historical sales invoices (#359) reuse the same evidence table and the same origin identity
    // table: the upgrade never maps a sales document to a source or invents a collected amount.
    $qb = $db->getQueryBuilder();
    $count = $qb->selectAlias($qb->func()->count('*'), 'count')->from('lfm_records')
        ->where($qb->expr()->eq('record_kind', $qb->createNamedParameter('salesInvoice')))
        ->executeQuery()->fetchOne();
    if ((int)$count !== 0) throw new RuntimeException('Upgrade invented historical sales invoice mappings');
    // Evidence references are additive: the table exists, is empty (no historical
    // evidence or provenance is fabricated) and has its unique and subject indexes.
    $qb = $db->getQueryBuilder();
    $count = $qb->selectAlias($qb->func()->count('*'), 'count')->from('lf_evidence')->executeQuery()->fetchOne();
    if ((int)$count !== 0) throw new RuntimeException('Upgrade invented financial evidence');
    // Member equity attribution (#403) is additive: the table exists, is empty (no historical
    // posting is attributed to a member, year, month or classification by the upgrade) and has
    // its one-attribution-per-posting unique key and scope index.
    $qb = $db->getQueryBuilder();
    $count = $qb->selectAlias($qb->func()->count('*'), 'count')->from('lf_member_equity')->executeQuery()->fetchOne();
    if ((int)$count !== 0) throw new RuntimeException('Upgrade invented member equity attribution');
    $equityTable = (string)\OC::$server->get(\OCP\IConfig::class)->getSystemValueString('dbtableprefix', 'oc_')
        . 'lf_member_equity';
    $equitySchema = $db->createSchema();
    if (!$equitySchema->hasTable($equityTable)) throw new RuntimeException('Missing member equity table');
    $equityUnique = [];
    $equityIndexes = [];
    foreach ($equitySchema->getTable($equityTable)->getIndexes() as $index) {
        if ($index->isUnique() && !$index->isPrimary()) $equityUnique[] = $index->getColumns();
        $equityIndexes[] = $index->getColumns();
    }
    if (!in_array(['space_id', 'posting_id'], $equityUnique, true)
        || !in_array(['space_id', 'competence_year', 'contact_id'], $equityIndexes, true)) {
        throw new RuntimeException('Missing member equity unique or scope index');
    }
    foreach (['space_id', 'posting_id', 'contact_id', 'competence_year', 'competence_month', 'classification',
        'origin', 'evidence_id'] as $column) {
        if (!$equitySchema->getTable($equityTable)->hasColumn($column)
            || !$equitySchema->getTable($equityTable)->getColumn($column)->getNotnull()) {
            throw new RuntimeException('Member equity column missing or nullable: ' . $column);
        }
    }
    // A historical equity posting stays unattributed: no row may reference an existing posting.
    $qb = $db->getQueryBuilder();
    $qb->select('m.id')->from('lf_member_equity', 'm')
        ->innerJoin('m', 'lf_postings', 'p', 'p.id = m.posting_id');
    if ($qb->setMaxResults(1)->executeQuery()->fetchOne() !== false) {
        throw new RuntimeException('Upgrade attributed a historical posting to a member');
    }
    // The verified 0.18.38 intermediate predates migration 004400.
    // The target must satisfy the original complete schema assertions below.
    if (getenv('LF_UPGRADE_INTERMEDIATE_PHASE') === 'yes') {
        $config = \OC::$server->get(\OCP\IConfig::class);
        if ($config->getAppValue('librefinance', 'installed_version', '') !== '0.18.38'
            || $db->createSchema()->hasTable($config->getSystemValueString('dbtableprefix', 'oc_') . 'lfb_match_releases')) {
            throw new RuntimeException('Unexpected intermediate schema for the real chained SaaS upgrade');
        }
    } else {
        // Bank match release audit (#419) is additive and append-only: the table exists, is empty
        // (no historical match is released or invented) and keeps one release per claim.
        $qb = $db->getQueryBuilder();
        $count = $qb->selectAlias($qb->func()->count('*'), 'count')->from('lfb_match_releases')->executeQuery()->fetchOne();
        if ((int)$count !== 0) throw new RuntimeException('Upgrade invented bank match releases');
        $releaseTable = (string)\OC::$server->get(\OCP\IConfig::class)->getSystemValueString('dbtableprefix', 'oc_')
            . 'lfb_match_releases';
        $releaseSchema = $db->createSchema();
        if (!$releaseSchema->hasTable($releaseTable)) throw new RuntimeException('Missing bank match release table');
        $releaseUnique = [];
        foreach ($releaseSchema->getTable($releaseTable)->getIndexes() as $index) {
            if ($index->isUnique() && !$index->isPrimary()) $releaseUnique[] = $index->getColumns();
        }
        if (!in_array(['space_id', 'claim_id'], $releaseUnique, true)) {
            throw new RuntimeException('Missing bank match release unique claim key');
        }
        foreach (['space_id', 'transaction_id', 'claim_id', 'journal_id', 'module_id', 'reference', 'reason',
            'actor_uid', 'outcome', 'released_at'] as $column) {
            if (!$releaseSchema->getTable($releaseTable)->hasColumn($column)
                || !$releaseSchema->getTable($releaseTable)->getColumn($column)->getNotnull()) {
                throw new RuntimeException('Bank match release column missing or nullable: ' . $column);
            }
        }
        // Neutral attachment source identity (#443) is additive: lf_evidence gains a nullable
        // source_origin and a unique (space_id, source_origin) key; no historical evidence row is
        // given an origin, rewritten or removed.
        $evidenceTable = (string)\OC::$server->get(\OCP\IConfig::class)->getSystemValueString('dbtableprefix', 'oc_')
            . 'lf_evidence';
        $evidenceSchema = $db->createSchema();
        if (!$evidenceSchema->hasTable($evidenceTable)
            || !$evidenceSchema->getTable($evidenceTable)->hasColumn('source_origin')
            || $evidenceSchema->getTable($evidenceTable)->getColumn('source_origin')->getNotnull()) {
            throw new RuntimeException('Missing nullable evidence source_origin column');
        }
        $evidenceUnique = [];
        foreach ($evidenceSchema->getTable($evidenceTable)->getIndexes() as $index) {
            if ($index->isUnique() && !$index->isPrimary()) $evidenceUnique[] = $index->getColumns();
        }
        if (!in_array(['space_id', 'source_origin'], $evidenceUnique, true)
            || !in_array(['space_id', 'evidence_id'], $evidenceUnique, true)) {
            throw new RuntimeException('Missing evidence origin unique key or lost the evidence key');
        }
        $qb = $db->getQueryBuilder();
        $qb->selectAlias($qb->func()->count('*'), 'count')->from('lf_evidence')
            ->where($qb->expr()->isNotNull('source_origin'));
        if ((int)$qb->executeQuery()->fetchOne() !== 0) {
            throw new RuntimeException('Upgrade invented an evidence source origin');
        }
        // Row-level form of the same guarantee: every row present after the upgrade has a NULL origin.
        $qb = $db->getQueryBuilder();
        $qb->select('id')->from('lf_evidence')->where($qb->expr()->isNotNull('source_origin'))->setMaxResults(1);
        if ($qb->executeQuery()->fetchOne() !== false) {
            throw new RuntimeException('Upgrade gave a pre-existing evidence row a source origin');
        }
    }
    // Posting dimension allocations (#168) are additive: the table exists, no historical posting
    // (categorized or unallocated) is allocated by the upgrade, and its keys and indexes exist.
    $qb = $db->getQueryBuilder();
    $count = $qb->selectAlias($qb->func()->count('*'), 'count')->from('lf_posting_allocations')->executeQuery()->fetchOne();
    if ((int)$count !== 0) throw new RuntimeException('Upgrade invented posting allocations');
    $allocationTable = (string)\OC::$server->get(\OCP\IConfig::class)
        ->getSystemValueString('dbtableprefix', 'oc_') . 'lf_posting_allocations';
    $allocationSchema = $db->createSchema();
    if (!$allocationSchema->hasTable($allocationTable)) throw new RuntimeException('Missing posting allocation table');
    $allocations = $allocationSchema->getTable($allocationTable);
    foreach (['space_id', 'journal_id', 'posting_id', 'definition_id', 'value_id', 'amount_minor', 'definition_code',
        'value_code', 'value_label', 'value_revision', 'reversal_of_id', 'created_at'] as $column) {
        if (!$allocations->hasColumn($column)) throw new RuntimeException('Missing allocation column: ' . $column);
    }
    $uniqueColumns = [];
    foreach ($allocations->getIndexes() as $index) {
        if ($index->isUnique() && !$index->isPrimary()) $uniqueColumns[] = $index->getColumns();
    }
    if (!in_array(['posting_id', 'value_id'], $uniqueColumns, true)) {
        throw new RuntimeException('Missing unique allocation key per posting and value');
    }
    // Idempotent invoice allocation (#378): nullable key/hash columns and the workspace-scoped
    // unique index exist on every supported database; no historical allocation was backfilled.
    $invoiceAllocationTable = (string)\OC::$server->get(\OCP\IConfig::class)
        ->getSystemValueString('dbtableprefix', 'oc_') . 'lfi_allocations';
    if (!$allocationSchema->hasTable($invoiceAllocationTable)) throw new RuntimeException('Missing invoice allocation table');
    $invoiceAllocations = $allocationSchema->getTable($invoiceAllocationTable);
    foreach (['operation_key', 'request_hash'] as $column) {
        if (!$invoiceAllocations->hasColumn($column)) throw new RuntimeException('Missing invoice allocation column: ' . $column);
        if ($invoiceAllocations->getColumn($column)->getNotnull()) {
            throw new RuntimeException('Invoice allocation column must be nullable: ' . $column);
        }
    }
    $invoiceUnique = [];
    foreach ($invoiceAllocations->getIndexes() as $index) {
        if ($index->isUnique() && !$index->isPrimary()) $invoiceUnique[] = $index->getColumns();
    }
    if (!in_array(['space_id', 'operation_key'], $invoiceUnique, true)) {
        throw new RuntimeException('Missing workspace-scoped unique invoice allocation operation key');
    }
    $qb = $db->getQueryBuilder();
    $backfilled = (int)$qb->selectAlias($qb->func()->count('*'), 'count')->from('lfi_allocations')
        ->where($qb->expr()->orX($qb->expr()->isNotNull('operation_key'), $qb->expr()->isNotNull('request_hash')))
        ->executeQuery()->fetchOne();
    if ($backfilled !== 0) throw new RuntimeException('Upgrade backfilled historical allocation keys or hashes');
    $qb = $db->getQueryBuilder();
    $historicalAllocations = (int)$qb->selectAlias($qb->func()->count('*'), 'count')->from('lfi_allocations')->executeQuery()->fetchOne();
    if ($historicalAllocations < 1) throw new RuntimeException('Historical invoice allocations were not preserved');
    // Existing categorized and unallocated postings keep their journals and amounts (compared above
    // against the legacy snapshot); the upgrade must not have touched the journal category column.
    $qb = $db->getQueryBuilder();
    $journalCount = (int)$qb->selectAlias($qb->func()->count('*'), 'count')->from('lf_postings')->executeQuery()->fetchOne();
    if ($journalCount < 1) throw new RuntimeException('Historical postings were not preserved');
    // Real schema introspection through the native IDBConnection::createSchema().
    // createSchema() introspects physical names: configured prefix plus table.
    $evidenceTable = (string)\OC::$server->get(\OCP\IConfig::class)
        ->getSystemValueString('dbtableprefix', 'oc_') . 'lf_evidence';
    $schema = $db->createSchema();
    if (!$schema->hasTable($evidenceTable)) throw new RuntimeException('Missing evidence table');
    $evidence = $schema->getTable($evidenceTable);
    foreach (['space_id', 'evidence_id', 'subject_type', 'subject_id', 'file_id', 'version_id', 'sha256',
        'kind', 'derivative_id', 'state', 'created_by', 'created_at', 'revoked_at'] as $column) {
        if (!$evidence->hasColumn($column)) throw new RuntimeException('Missing evidence column: ' . $column);
    }
    // The audit record identifies the row by its integer ID: it must be the autoincrement primary key.
    if (!$evidence->hasColumn('id') || !$evidence->getColumn('id')->getAutoincrement()
        || !$evidence->hasPrimaryKey()
        || array_map('strtolower', $evidence->getPrimaryKey()->getColumns()) !== ['id']) {
        throw new RuntimeException('Evidence id is not the autoincrement primary key');
    }
    // A partial index would not enforce uniqueness (or lookup) for every row: PostgreSQL predicates
    // are exposed by Doctrine as the "where" option; its SQLite schema manager drops them, so the
    // native SQLite index metadata ("partial" flag, as in check-ledger-index.php) is used there.
    $partialNames = [];
    if ($db->getDatabaseProvider() === \OCP\IDBConnection::PLATFORM_SQLITE) {
        // Identifiers are bound values (table-valued pragma functions), never concatenated.
        $result = $db->executeQuery('SELECT * FROM pragma_index_list(?)', [$evidenceTable]);
        while (($row = $result->fetch()) !== false) {
            if ((int)($row['partial'] ?? 0) !== 0) $partialNames[strtolower((string)$row['name'])] = true;
        }
        $result->closeCursor();
    }
    // An expression key (for example lower(subject_id)) is dropped from Doctrine's column list, so
    // an index that is not unique over the plain columns would still look like (space_id, evidence_id).
    // Read the keys from the native catalog and reject any index that has an expression key, and
    // any index PostgreSQL marks invalid (an interrupted concurrent build cannot be used).
    $expressionNames = [];
    if ($db->getDatabaseProvider() === \OCP\IDBConnection::PLATFORM_POSTGRES) {
        $result = $db->executeQuery(
            'SELECT c.relname AS name FROM pg_index x JOIN pg_class c ON c.oid = x.indexrelid '
            . 'JOIN pg_class t ON t.oid = x.indrelid WHERE t.relname = ? AND (x.indexprs IS NOT NULL OR NOT x.indisvalid)',
            [$evidenceTable]
        );
        while (($row = $result->fetch()) !== false) {
            $expressionNames[strtolower((string)$row['name'])] = true;
        }
        $result->closeCursor();
    } elseif ($db->getDatabaseProvider() === \OCP\IDBConnection::PLATFORM_SQLITE) {
        $result = $db->executeQuery('SELECT * FROM pragma_index_list(?)', [$evidenceTable]);
        $listed = [];
        while (($row = $result->fetch()) !== false) $listed[] = (string)$row['name'];
        $result->closeCursor();
        foreach ($listed as $name) {
            $keys = $db->executeQuery('SELECT * FROM pragma_index_xinfo(?)', [$name]);
            while (($row = $keys->fetch()) !== false) {
                if ((int)($row['key'] ?? 0) === 1 && (int)($row['cid'] ?? 0) === -2) {
                    $expressionNames[strtolower($name)] = true;
                }
            }
            $keys->closeCursor();
        }
    }
    $unique = false;
    $subject = false;
    foreach ($evidence->getIndexes() as $index) {
        $columns = array_map('strtolower', $index->getColumns());
        $partial = ($index->hasOption('where') && $index->getOption('where') !== null && $index->getOption('where') !== '')
            || isset($partialNames[strtolower($index->getName())])
            || isset($expressionNames[strtolower($index->getName())]);
        if (!$partial && $index->isUnique() && !$index->isPrimary() && $columns === ['space_id', 'evidence_id']) $unique = true;
        if (!$partial && !$index->isUnique() && $columns === ['space_id', 'subject_type', 'subject_id']) $subject = true;
    }
    if (!$unique) throw new RuntimeException('Missing unique evidence index on (space_id, evidence_id)');
    if (!$subject) throw new RuntimeException('Missing evidence subject lookup index');
    // Statement sources are additive: the table exists, is empty (no original hash
    // or correction is fabricated for history) and keeps its unique source key.
    $qb = $db->getQueryBuilder();
    $count = $qb->selectAlias($qb->func()->count('*'), 'count')->from('lfb_statement_sources')->executeQuery()->fetchOne();
    if ((int)$count !== 0) throw new RuntimeException('Upgrade invented statement sources');
    $prefix = (string)\OC::$server->get(\OCP\IConfig::class)->getSystemValueString('dbtableprefix', 'oc_');
    $sources = $schema->getTable($prefix . 'lfb_statement_sources');
    foreach (['space_id', 'bank_account_id', 'source_id', 'evidence_id', 'sha256', 'format', 'row_count',
        'kind', 'supersedes_source_id', 'created_by', 'created_at'] as $column) {
        if (!$sources->hasColumn($column)) throw new RuntimeException('Missing statement source column: ' . $column);
    }
    $sourceUnique = false;
    foreach ($sources->getIndexes() as $index) {
        if ($index->isUnique() && !$index->isPrimary()
            && array_map('strtolower', $index->getColumns()) === ['space_id', 'source_id']) $sourceUnique = true;
    }
    if (!$sourceUnique) throw new RuntimeException('Missing unique statement source index');
    if (!$schema->getTable($prefix . 'lfb_transactions')->hasColumn('source_id')) {
        throw new RuntimeException('Missing lfb_transactions.source_id');
    }
    // Period definitions are additive: the tables exist and no definition is invented.
    foreach (['lf_fiscal_years', 'lf_fiscal_periods'] as $table) {
        $qb = $db->getQueryBuilder();
        $count = $qb->selectAlias($qb->func()->count('*'),'count')->from($table)->executeQuery()->fetchOne();
        if ((int)$count !== 0) throw new RuntimeException('Upgrade invented fiscal period definitions');
    }
    // Closure state is additive: the event table exists, is empty, and no
    // existing period (none exist in the historical fixture) is closed by upgrade.
    $qb = $db->getQueryBuilder();
    $count = $qb->selectAlias($qb->func()->count('*'),'count')->from('lf_fiscal_period_events')->executeQuery()->fetchOne();
    if ((int)$count !== 0) throw new RuntimeException('Upgrade invented fiscal period closure events');
    $qb = $db->getQueryBuilder();
    $closed = $qb->selectAlias($qb->func()->count('*'),'count')->from('lf_fiscal_periods')
        ->where($qb->expr()->neq('status', $qb->createNamedParameter('open')))
        ->executeQuery()->fetchOne();
    if ((int)$closed !== 0) throw new RuntimeException('Upgrade closed an accounting period');
    // Separate case (the historical fixture above stays unchanged): a period
    // written with ONLY the pre-closure columns, exactly as a row that existed
    // before the closure migration, must read back open through the column
    // default (never NULL), with null closure metadata and untouched definition
    // and revision. The synthetic rows are removed again so the byte-compared
    // stdout and every historical count stay unchanged.
    $spaceId = (int)$member[0]['space_id'];
    $yearId = 0;
    $periodId = 0;
    try {
        $qb = $db->getQueryBuilder();
        $qb->insert('lf_fiscal_years')->values([
            'space_id' => $qb->createNamedParameter($spaceId),
            'public_key' => $qb->createNamedParameter('upgrade-synth-year'),
            'label' => $qb->createNamedParameter('Synthetic upgrade year'),
            'starts_on' => $qb->createNamedParameter('2031-01-01'),
            'ends_on' => $qb->createNamedParameter('2031-12-31'),
            'created_by' => $qb->createNamedParameter('lfmaintestB'),
            'created_at' => $qb->createNamedParameter(1),
            'updated_by' => $qb->createNamedParameter('lfmaintestB'),
            'updated_at' => $qb->createNamedParameter(1),
        ])->executeStatement();
        $yearId = (int)$db->lastInsertId('*PREFIX*lf_fiscal_years');
        $qb = $db->getQueryBuilder();
        $qb->insert('lf_fiscal_periods')->values([
            'space_id' => $qb->createNamedParameter($spaceId),
            'year_id' => $qb->createNamedParameter($yearId),
            'public_key' => $qb->createNamedParameter('upgrade-synth-period'),
            'label' => $qb->createNamedParameter('Synthetic upgrade period'),
            'starts_on' => $qb->createNamedParameter('2031-01-01'),
            'ends_on' => $qb->createNamedParameter('2031-01-31'),
            'created_by' => $qb->createNamedParameter('lfmaintestB'),
            'created_at' => $qb->createNamedParameter(1),
            'updated_by' => $qb->createNamedParameter('lfmaintestB'),
            'updated_at' => $qb->createNamedParameter(1),
        ])->executeStatement();
        $periodId = (int)$db->lastInsertId('*PREFIX*lf_fiscal_periods');
        $qb = $db->getQueryBuilder();
        $period = $qb->select('*')->from('lf_fiscal_periods')
            ->where($qb->expr()->eq('id', $qb->createNamedParameter($periodId)))
            ->executeQuery()->fetchAssociative();
        if ($period === false || ($period['status'] ?? null) !== 'open') {
            throw new RuntimeException('Existing period did not become open through the column default');
        }
        foreach (['closed_at', 'closed_by', 'close_reason', 'close_revision', 'cutoff'] as $column) {
            if (!array_key_exists($column, $period) || $period[$column] !== null) {
                throw new RuntimeException('Upgrade invented closure metadata: ' . $column);
            }
        }
        if ((string)$period['public_key'] !== 'upgrade-synth-period' || (string)$period['starts_on'] !== '2031-01-01'
            || (string)$period['ends_on'] !== '2031-01-31' || (int)$period['revision'] !== 1) {
            throw new RuntimeException('Upgrade changed the period definition or revision');
        }
        $qb = $db->getQueryBuilder();
        $events = $qb->selectAlias($qb->func()->count('*'),'count')->from('lf_fiscal_period_events')
            ->executeQuery()->fetchOne();
        if ((int)$events !== 0) throw new RuntimeException('Upgrade invented fiscal period closure events');
    } finally {
        if ($periodId > 0) {
            $qb = $db->getQueryBuilder();
            $qb->delete('lf_fiscal_periods')->where($qb->expr()->eq('id', $qb->createNamedParameter($periodId)))
                ->executeStatement();
        }
        if ($yearId > 0) {
            $qb = $db->getQueryBuilder();
            $qb->delete('lf_fiscal_years')->where($qb->expr()->eq('id', $qb->createNamedParameter($yearId)))
                ->executeStatement();
        }
    }
}
// Catalog item/tax-rule origin identities (issue #333): historical mappings keep
// their kinds and the upgraded kind column can hold the new kinds.
if (getenv('LF_UPGRADE_PHASE') === 'after') {
    $qb = $db->getQueryBuilder();
    $kinds = $qb->selectDistinct('record_kind')->from('lfm_records')->executeQuery()->fetchFirstColumn();
    foreach ($kinds as $kind) {
        // The historical fixture contains no custom-field mappings; those kinds are only
        // exercised by the insert probe below. Reject invented mappings before the probe.
        if (!in_array($kind, ['company', 'contact', 'category', 'account', 'item', 'taxRule', 'transaction', 'transfer'], true)) {
            throw new RuntimeException('Upgrade invented an origin mapping kind: ' . (string)$kind);
        }
    }
    $probe = 'upgrade-synth-' . bin2hex(random_bytes(4));
    try {
        // The upgraded kind column holds the custom-field kinds too (Version005100 only widens a short
        // historical column, idempotently), and no custom-field mapping is ever backfilled for a historical row.
        foreach (['item', 'taxRule', 'customField', 'customValue'] as $kind) {
            $qb = $db->getQueryBuilder();
            $qb->insert('lfm_records')->values([
                'space_id' => $qb->createNamedParameter(0, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
                'source_system' => $qb->createNamedParameter('generic'),
                'source_company_id' => $qb->createNamedParameter($probe),
                'record_kind' => $qb->createNamedParameter($kind),
                'source_record_id' => $qb->createNamedParameter($probe),
                'target_id' => $qb->createNamedParameter(0, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
                'payload_hash' => $qb->createNamedParameter(str_repeat('0', 64)),
                'created_by' => $qb->createNamedParameter('upgrade-synth'),
                'created_at' => $qb->createNamedParameter(0, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
            ])->executeStatement();
        }
    } finally {
        $qb = $db->getQueryBuilder();
        $qb->delete('lfm_records')->where($qb->expr()->eq('source_company_id',
            $qb->createNamedParameter($probe)))->executeStatement();
    }
}
// Verified source-instance bindings (issue #368): additive table, never inferred from
// legacy lfm_records, and the legacy record identity key is untouched.
if (getenv('LF_UPGRADE_PHASE') === 'after') {
    // Rows are printed in a stable order (nothing when empty, as in the ordinary upgrade
    // fixture), so an upgrade that invents a binding differs from the legacy snapshot and a
    // restore comparison detects a lost or changed confirmed binding.
    $qb = $db->getQueryBuilder();
    $bindingRows = $qb->select('*')->from('lfm_source_bindings')
        ->orderBy('space_id', 'ASC')->addOrderBy('source_system', 'ASC')
        ->addOrderBy('source_company_id', 'ASC')->executeQuery();
    while (($bindingRow = $bindingRows->fetchAssociative()) !== false) {
        if ((string)($bindingRow['instance_id'] ?? '') === ''
            || !preg_match('/^[0-9a-f]{64}$/', (string)($bindingRow['evidence_digest'] ?? ''))
            || (int)($bindingRow['revision'] ?? 0) < 1) {
            throw new RuntimeException('Invalid source instance binding row');
        }
        ksort($bindingRow, SORT_STRING);
        echo 'lfm_source_bindings|', json_encode($bindingRow, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), PHP_EOL;
    }
    $bindingRows->closeCursor();
    $prefix = (string)\OC::$server->get(\OCP\IConfig::class)->getSystemValueString('dbtableprefix', 'oc_');
    $bindingSchema = $db->createSchema();
    if (!$bindingSchema->hasTable($prefix . 'lfm_source_bindings')) {
        throw new RuntimeException('Missing source binding table');
    }
    $bindingTable = $bindingSchema->getTable($prefix . 'lfm_source_bindings');
    foreach (['space_id', 'source_system', 'source_company_id', 'instance_id', 'evidence_digest',
        'revision', 'confirmed_by', 'confirmed_at', 'updated_at'] as $column) {
        if (!$bindingTable->hasColumn($column)) throw new RuntimeException('Missing binding column: ' . $column);
    }
    $bindingUnique = [];
    foreach ($bindingTable->getIndexes() as $index) {
        if ($index->isUnique() && !$index->isPrimary()) $bindingUnique[] = $index->getColumns();
    }
    if (!in_array(['space_id', 'source_system', 'source_company_id'], $bindingUnique, true)) {
        throw new RuntimeException('Missing source binding unique key');
    }
    $recordUnique = [];
    foreach ($bindingSchema->getTable($prefix . 'lfm_records')->getIndexes() as $index) {
        if ($index->isUnique() && !$index->isPrimary()) $recordUnique[] = $index->getColumns();
    }
    if (!in_array(['space_id', 'source_system', 'source_company_id', 'record_kind', 'source_record_id'],
        $recordUnique, true) || $bindingSchema->getTable($prefix . 'lfm_records')->hasColumn('instance_id')) {
        throw new RuntimeException('Upgrade changed the lfm_records identity');
    }
}
// stderr: stdout is byte-compared before/after by the caller and must not change.
fwrite(STDERR, 'RESULT|upgrade-saas-snapshot|database=' . $db->getDatabaseProvider(true)
    . '|phase=' . (string)(getenv('LF_UPGRADE_PHASE') ?: 'unset') . '|status=passed' . PHP_EOL);
