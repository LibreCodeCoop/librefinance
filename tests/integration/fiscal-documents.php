<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__, 4) . '/lib/base.php';
require_once __DIR__ . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

// Core ships no fiscal document source: apps (for example NFS-e) provide them
// and test their own pages. Here: routing, authorization, validation and the
// contract end to end, with the sources of a synthetic app
// (tests/integration/fixtures/librefinance_fieldtest).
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

$fixture = 'librefinance_fieldtest';
$occ = static function (string ...$args): array {
    exec('php ' . escapeshellarg(\OC::$SERVERROOT . '/occ') . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1',
        $output, $code);
    return [$code, implode("\n", $output)];
};
$ids = static fn (array $r): array => array_column($r['sources'] ?? [], 'id');
$keys = static fn (array $r): array => array_column($r['documents'] ?? [], 'key');
$key = static fn (int $number): string => sprintf('S%d-%05d', (int)$space['id'], $number);
$december = '&from=2026-12-01&to=2026-12-31';

[$code, $out] = $occ('app:enable', $fixture);
$t->record('fixture source app enabled', $code === 0, $out);
try {
    $t->check('a registered source is listed', $a, 'GET', $root . '/fiscal-document-sources', null, 200,
        static fn (array $r): bool => in_array(['id' => 'synthetic-fiscal', 'label' => 'Synthetic documents',
            'appId' => $fixture], $r['sources'], true));
    $t->check('outsider cannot read a registered source', $b, 'GET', $docs . '?source=synthetic-fiscal' . $december, null, 404,
        static fn (array $r): bool => !isset($r['documents']));

    $t->check('first page has 200 documents of this workspace', $a, 'GET', $docs . '?source=synthetic-fiscal' . $december, null, 200,
        static fn (array $r): bool => $keys($r) === array_map($key, range(1, 200)) && $r['nextAfterKey'] === $key(200));
    $t->check('the cursor returns the rest once', $a, 'GET',
        $docs . '?source=synthetic-fiscal' . $december . '&afterKey=' . $key(200), null, 200,
        static fn (array $r): bool => $keys($r) === array_map($key, range(201, 205)) && $r['nextAfterKey'] === null);
    $t->check('a document keeps its fields, status and taxes', $a, 'GET',
        $docs . '?source=synthetic-fiscal&from=2026-11-01&to=2026-11-30', null, 200,
        static fn (array $r): bool => $r['nextAfterKey'] === null && $r['documents'] == [[
            'key' => $key(0), 'model' => 'nfse', 'direction' => 'outbound', 'status' => 'cancelled', 'number' => '0',
            'issuedAt' => 1796904000, 'competence' => '2026-11-30', 'issuerTaxId' => '11222333000181',
            'counterpartyTaxId' => null, 'totalMinor' => 10000, 'currency' => 'BRL', 'invoiceId' => null,
            'taxes' => [['tax' => 'ISS', 'baseMinor' => 10000, 'amountMinor' => 500, 'rate' => '5.00',
                'withheld' => true, 'situation' => null, 'classification' => null]],
        ]]);
    $t->check('a period without documents is empty', $a, 'GET',
        $docs . '?source=synthetic-fiscal&from=2026-10-01&to=2026-10-31', null, 200,
        static fn (array $r): bool => $r['documents'] === [] && $r['nextAfterKey'] === null);

    $t->check('an unordered source fails closed', $a, 'GET', $docs . '?source=synthetic-unordered' . $december, null, 502,
        static fn (array $r): bool => $r === ['error' => 'fiscal_source_invalid']);
    $t->check('a failing source does not leak its error', $a, 'GET', $docs . '?source=synthetic-failing' . $december, null, 503,
        static fn (array $r): bool => $r === ['error' => 'fiscal_source_unavailable']);
} finally {
    [$code, $out] = $occ('app:disable', $fixture);
}
$t->record('fixture source app disabled', $code === 0, $out);
$t->check('a disabled app loses its sources', $a, 'GET', $root . '/fiscal-document-sources', null, 200,
    static fn (array $r): bool => array_intersect($ids($r), ['synthetic-fiscal', 'synthetic-unordered', 'synthetic-failing']) === []);

$t->finish();
