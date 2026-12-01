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
$tables = [...$coreTables, ...array_keys($expectedCounts)];
foreach ($tables as $table) {
    $qb = $db->getQueryBuilder();
    $result = $qb->select('*')->from($table)->orderBy('id','ASC')->executeQuery();
    $rowCount = 0;
    while (($row = $result->fetchAssociative()) !== false) {
        ++$rowCount;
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
        ksort($row,SORT_STRING);
        echo $table, '|', json_encode($row,JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), PHP_EOL;
    }
    $result->closeCursor();
    if (isset($expectedCounts[$table]) && $rowCount !== $expectedCounts[$table]) {
        throw new RuntimeException("Expected {$expectedCounts[$table]} synthetic rows in $table, got $rowCount");
    }
}
if (getenv('LF_UPGRADE_PHASE') === 'after') {
    foreach (['lf_environment_spaces','lf_saas_company_workspaces','lf_environments'] as $table) {
        $qb = $db->getQueryBuilder();
        $count = $qb->selectAlias($qb->func()->count('*'),'count')->from($table)->executeQuery()->fetchOne();
        if ((int)$count !== 0) throw new RuntimeException('Upgrade inferred new SaaS ownership');
    }
    // Period definitions are additive: the tables exist and no definition is invented.
    foreach (['lf_fiscal_years', 'lf_fiscal_periods'] as $table) {
        $qb = $db->getQueryBuilder();
        $count = $qb->selectAlias($qb->func()->count('*'),'count')->from($table)->executeQuery()->fetchOne();
        if ((int)$count !== 0) throw new RuntimeException('Upgrade invented fiscal period definitions');
    }
}
