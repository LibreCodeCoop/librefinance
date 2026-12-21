<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once __DIR__ . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

// Core ships no fiscal document source: apps (for example NFS-e) provide them
// and test their own pages. Here: routing, authorization and validation.
$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$tag = bin2hex(random_bytes(4));
$space = $t->check('create isolated fiscal ledger', $a, 'POST', '/spaces',
    ['name' => 'Synthetic fiscal ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$root = '/spaces/' . (int)$space['id'];
$docs = $root . '/fiscal-documents';

$t->check('sources list is a list', $a, 'GET', $root . '/fiscal-document-sources', null, 200,
    static fn (array $r): bool => is_array($r['sources']) && array_is_list($r['sources']));
$t->check('outsider cannot list sources', $b, 'GET', $root . '/fiscal-document-sources', null, 404);
$t->check('outsider cannot list documents', $b, 'GET', $docs . '?source=x&from=2026-12-01&to=2026-12-31', null, 404);

$t->check('unknown source is 404', $a, 'GET', $docs . '?source=synthetic-missing&from=2026-12-01&to=2026-12-31', null, 404,
    static fn (array $r): bool => $r['error'] === 'fiscal_source_not_found');
$t->check('missing dates are 422', $a, 'GET', $docs . '?source=synthetic-missing', null, 422,
    static fn (array $r): bool => $r['error'] === 'invalid_date');
$t->check('impossible date is 422', $a, 'GET', $docs . '?source=x&from=2026-02-30&to=2026-03-31', null, 422,
    static fn (array $r): bool => $r['error'] === 'invalid_date');
$t->check('reversed range is 422', $a, 'GET', $docs . '?source=x&from=2026-12-31&to=2026-12-01', null, 422,
    static fn (array $r): bool => $r['error'] === 'invalid_fiscal_document_range');
$t->check('range over 366 days is 422', $a, 'GET', $docs . '?source=x&from=2025-01-01&to=2026-01-02', null, 422,
    static fn (array $r): bool => $r['error'] === 'invalid_fiscal_document_range');
$t->check('malformed cursor is 422', $a, 'GET', $docs . '?source=x&from=2026-12-01&to=2026-12-31&afterKey=' . rawurlencode('a b'), null, 422,
    static fn (array $r): bool => $r['error'] === 'invalid_cursor');

$t->finish();
