<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once __DIR__ . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$tag = bin2hex(random_bytes(4));
$space = $t->check('create isolated mapping ledger', $a, 'POST', '/spaces',
    ['name' => 'Synthetic mappings ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$other = $t->check('create separate ledger', $b, 'POST', '/spaces',
    ['name' => 'Synthetic mappings sibling ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$root = '/spaces/' . (int)$space['id'];
$otherRoot = '/spaces/' . (int)$other['id'];
$mappings = $root . '/account-mappings';

$chart = $t->check('accounts expose derived nature and no override', $a, 'GET', $root . '/accounts', null, 200,
    static function (array $r): bool {
        foreach ($r['accounts'] as $row) {
            $expected = ['asset' => 'asset', 'liability' => 'liability', 'equity' => 'equity',
                'revenue' => 'result', 'expense' => 'result'][$row['class']] ?? null;
            if ($row['nature'] !== $expected || $row['nature_override'] !== null) {
                return false;
            }
        }
        return $r['accounts'] !== [];
    });
$leaf = null;
$leaves = 0;
$balances = [];
foreach ($chart['accounts'] as $row) {
    $balances[$row['id']] = $row['balance_minor'];
    if ($row['kind'] === 'leaf' && $row['active']) {
        $leaves++;
        $leaf ??= $row;
    }
}
if ($leaf === null) {
    fwrite(STDERR, "FAIL: default chart has no active leaf account\n");
    exit(1);
}
$leafId = (int)$leaf['id'];
$otherChart = $t->check('read sibling chart', $b, 'GET', $otherRoot . '/accounts', null, 200);
$foreignId = (int)$otherChart['accounts'][0]['id'];
$journalsBefore = $t->check('read journals before mappings', $a, 'GET', $root . '/journals', null, 200);

// --- Schemes and authorization ----------------------------------------------
$t->check('built-in custom scheme is listed', $a, 'GET', $root . '/account-schemes', null, 200,
    static fn (array $r): bool => in_array('custom', array_column($r['schemes'], 'id'), true));
$t->check('outsider cannot list schemes', $b, 'GET', $root . '/account-schemes', null, 404);
$t->check('outsider cannot list mappings', $b, 'GET', $mappings, null, 404);
$t->check('outsider cannot create a mapping', $b, 'POST', $mappings,
    ['accountId' => $leafId, 'scheme' => 'custom', 'code' => 'X', 'validFrom' => '2027-01-01'], 404);
$t->check('new ledger has no mappings', $a, 'GET', $mappings, null, 200,
    static fn (array $r): bool => $r['mappings'] === [] && $r['nextAfterId'] === null);

// --- Validation -------------------------------------------------------------
$t->check('unknown scheme', $a, 'POST', $mappings,
    ['accountId' => $leafId, 'scheme' => 'no-such-scheme', 'code' => 'X', 'validFrom' => '2027-01-01'], 404,
    static fn (array $r): bool => $r === ['error' => 'account_scheme_not_found']);
$t->check('invalid code', $a, 'POST', $mappings,
    ['accountId' => $leafId, 'scheme' => 'custom', 'code' => "1\n2", 'validFrom' => '2027-01-01'], 422,
    static fn (array $r): bool => $r === ['error' => 'invalid_account_scheme_code']);
$t->check('invalid start date', $a, 'POST', $mappings,
    ['accountId' => $leafId, 'scheme' => 'custom', 'code' => 'X', 'validFrom' => '2027-02-30'], 422,
    static fn (array $r): bool => $r === ['error' => 'invalid_date']);
$t->check('end before start', $a, 'POST', $mappings,
    ['accountId' => $leafId, 'scheme' => 'custom', 'code' => 'X', 'validFrom' => '2027-02-01',
        'validThrough' => '2027-01-31'], 422,
    static fn (array $r): bool => $r === ['error' => 'invalid_mapping_period']);
$t->check('account of another workspace', $a, 'POST', $mappings,
    ['accountId' => $foreignId, 'scheme' => 'custom', 'code' => 'X', 'validFrom' => '2027-01-01'], 404,
    static fn (array $r): bool => $r === ['error' => 'account_not_found']);

// --- Validity ranges ----------------------------------------------------------
$open = $t->check('open-ended mapping from 2027', $a, 'POST', $mappings,
    ['accountId' => $leafId, 'scheme' => 'custom', 'code' => '1.01.01', 'validFrom' => '2027-01-01'], 201,
    static fn (array $r): bool => $r['accountId'] === $leafId && $r['scheme'] === 'custom'
        && $r['schemeInstalled'] === true && $r['code'] === '1.01.01' && $r['codeLabel'] === null
        && $r['validFrom'] === '2027-01-01' && $r['validThrough'] === null);
$t->check('overlap inside the open range is refused', $a, 'POST', $mappings,
    ['accountId' => $leafId, 'scheme' => 'custom', 'code' => '1.01.02', 'validFrom' => '2027-06-01'], 409,
    static fn (array $r): bool => $r === ['error' => 'account_mapping_overlap']);
$t->check('range ending on the open start is refused', $a, 'POST', $mappings,
    ['accountId' => $leafId, 'scheme' => 'custom', 'code' => '1.01.02', 'validFrom' => '2026-01-01',
        'validThrough' => '2027-01-01'], 409,
    static fn (array $r): bool => $r === ['error' => 'account_mapping_overlap']);
$closed = $t->check('adjacent earlier range is accepted', $a, 'POST', $mappings,
    ['accountId' => $leafId, 'scheme' => 'custom', 'code' => '1.01.00', 'validFrom' => '2026-01-01',
        'validThrough' => '2026-12-31'], 201,
    static fn (array $r): bool => $r['validThrough'] === '2026-12-31');

$t->check('filter by scheme and account', $a, 'GET', $mappings . '?scheme=custom&accountId=' . $leafId, null, 200,
    static fn (array $r): bool => array_column($r['mappings'], 'code') === ['1.01.01', '1.01.00']);
$t->check('filter by another scheme is empty', $a, 'GET', $mappings . '?scheme=other', null, 200,
    static fn (array $r): bool => $r['mappings'] === []);

// --- Completeness ---------------------------------------------------------------
$t->check('completeness in 2027 counts the mapped leaf', $a, 'GET',
    $mappings . '/completeness?scheme=custom&date=2027-03-01', null, 200,
    static fn (array $r): bool => $r['leafAccounts'] === $leaves && $r['mapped'] === 1
        && count($r['unmapped']) === $leaves - 1 && !in_array($leafId, array_column($r['unmapped'], 'id'), true));
$t->check('completeness before any range is empty', $a, 'GET',
    $mappings . '/completeness?scheme=custom&date=2025-12-31', null, 200,
    static fn (array $r): bool => $r['mapped'] === 0 && count($r['unmapped']) === $leaves);
$t->check('completeness of unknown scheme', $a, 'GET',
    $mappings . '/completeness?scheme=nope&date=2027-03-01', null, 404);
$t->check('completeness with invalid date', $a, 'GET',
    $mappings . '/completeness?scheme=custom&date=2027-13-01', null, 422);

// --- Nature override --------------------------------------------------------------
$t->check('outsider cannot change nature', $b, 'PUT', $root . '/accounts/' . $leafId . '/nature',
    ['nature' => 'memorandum'], 404);
$t->check('invalid nature is refused', $a, 'PUT', $root . '/accounts/' . $leafId . '/nature',
    ['nature' => 'revenue'], 422, static fn (array $r): bool => $r === ['error' => 'invalid_account_nature']);
$t->check('override nature', $a, 'PUT', $root . '/accounts/' . $leafId . '/nature', ['nature' => 'memorandum'], 200,
    static fn (array $r): bool => $r === ['id' => $leafId, 'nature' => 'memorandum', 'natureOverride' => 'memorandum']);
$t->check('accounts list shows the override', $a, 'GET', $root . '/accounts', null, 200,
    static function (array $r) use ($leafId): bool {
        foreach ($r['accounts'] as $row) {
            if ($row['id'] === $leafId) {
                return $row['nature'] === 'memorandum' && $row['nature_override'] === 'memorandum';
            }
        }
        return false;
    });
$derived = ['asset' => 'asset', 'liability' => 'liability', 'equity' => 'equity',
    'revenue' => 'result', 'expense' => 'result'][$leaf['class']];
$t->check('clearing the override derives the nature again', $a, 'PUT', $root . '/accounts/' . $leafId . '/nature',
    ['nature' => null], 200,
    static fn (array $r): bool => $r === ['id' => $leafId, 'nature' => $derived, 'natureOverride' => null]);

// --- Deletion and ledger integrity ------------------------------------------------
$t->check('outsider cannot delete', $b, 'DELETE', $mappings . '/' . (int)$open['id'], null, 404);
$t->check('delete mapping', $a, 'DELETE', $mappings . '/' . (int)$open['id'], null, 200,
    static fn (array $r): bool => $r === ['deleted' => true, 'id' => (int)$open['id']]);
$t->check('deleted mapping is gone', $a, 'DELETE', $mappings . '/' . (int)$open['id'], null, 404,
    static fn (array $r): bool => $r === ['error' => 'account_mapping_not_found']);
$t->check('only the earlier range remains', $a, 'GET', $mappings, null, 200,
    static fn (array $r): bool => array_column($r['mappings'], 'id') === [(int)$closed['id']]);
$t->check('balances unchanged', $a, 'GET', $root . '/accounts', null, 200,
    static function (array $r) use ($balances): bool {
        foreach ($r['accounts'] as $row) {
            if (($balances[$row['id']] ?? null) !== $row['balance_minor']) {
                return false;
            }
        }
        return count($r['accounts']) === count($balances);
    });
$t->check('no journal was posted', $a, 'GET', $root . '/journals', null, 200,
    static fn (array $r): bool => $r == $journalsBefore);

$t->finish();
