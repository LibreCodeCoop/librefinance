<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once __DIR__ . '/TestHarness.php';
require_once '/var/www/html/lib/base.php';

use LibreFinance\Tests\Integration\TestHarness;

// When each contact was last used, and the workspace setting that hides the others.
$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$tag = bin2hex(random_bytes(6));
$space = $t->check('create isolated contact usage workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic contact usage ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$spaceId = (int)$space['id'];
$base = '/spaces/' . $spaceId;
$today = \OC::$server->get(\OCA\LibreFinance\Service\BusinessClock::class)->today($spaceId);
$ids = [];
foreach (['manual', 'never', 'old', 'planned', 'settled', 'cancelled'] as $name) {
    $ids[$name] = (int)$t->check('contact ' . $name, $a, 'POST', $base . '/contacts',
        ['name' => 'Synthetic ' . $name . ' ' . $tag, 'kind' => 'both'], 201)['id'];
}
// Every contact but the first came from an import: its registration date says nothing.
$db = \OC::$server->get(\OCP\IDBConnection::class);
foreach ($ids as $name => $id) {
    if ($name === 'manual') {
        continue;
    }
    $q = $db->getQueryBuilder();
    $q->insert('lfm_records')->values(array_map(static fn($value) => $q->createNamedParameter($value), [
        'space_id' => $spaceId, 'source_system' => 'synthetic', 'source_company_id' => '1', 'record_kind' => 'contact',
        'source_record_id' => $name, 'target_id' => $id, 'payload_hash' => str_repeat('0', 64),
        'created_by' => $a, 'created_at' => time(),
    ]));
    $q->executeStatement();
}
$invoice = static fn(string $contact, string $issue): array => $t->checkModule('invoice of ' . $contact, $a,
    'librefinance_invoicing', 'POST', $base . '/invoices', ['number' => 'USE-' . strtoupper($contact . '-' . $tag),
        'kind' => 'invoice', 'contactId' => $ids[$contact], 'issueOn' => $issue, 'dueOn' => $issue, 'country' => 'BR',
        'lines' => [['description' => 'Synthetic service', 'quantity' => 1, 'unitPriceMinor' => 10000]]], 201);
$invoice('old', '2019-03-10');
$future = (new DateTimeImmutable($today))->modify('+90 days')->format('Y-m-d');
$invoice('planned', $future);
$title = static fn(string $contact): array => $t->checkModule('payable of ' . $contact, $a, 'librefinance_obligations',
    'POST', $base . '/obligations', ['kind' => 'payable', 'description' => 'Synthetic rent ' . $contact, 'amountMinor' => 5000,
        'issuedOn' => '2019-05-02', 'dueOn' => '2019-06-02', 'reference' => 'USE-' . strtoupper($contact . '-' . $tag), 'contactId' => $ids[$contact]], 201);
$settled = $title('settled');
$cancelled = $title('cancelled');
$q = $db->getQueryBuilder();
$q->insert('lfob_settlements')->values(array_map(static fn($value) => $q->createNamedParameter($value), [
    'space_id' => $spaceId, 'obligation_id' => (int)$settled['id'], 'operation_key' => 'use-' . $tag,
    'request_hash' => str_repeat('0', 64), 'amount_minor' => 5000, 'paid_on' => '2021-07-01',
    'created_by' => $a, 'created_at' => time(),
]));
$q->executeStatement();
$q = $db->getQueryBuilder();
$q->update('lfob_obligations')->set('status', $q->createNamedParameter('cancelled'))
    ->where($q->expr()->eq('id', $q->createNamedParameter((int)$cancelled['id'], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
$q->executeStatement();

$t->check('each contact says when it was last used', $a, 'GET', $base . '/contacts', null, 200,
    static function (array $v) use ($ids, $today): bool {
        $used = array_map(static fn(array $c): array => [$c['last_used_on'], $c['has_planned']],
            array_column($v['contacts'], null, 'id'));
        return $used[$ids['manual']] === [$today, false]
            && $used[$ids['never']] === [null, false]
            && $used[$ids['old']] === ['2019-03-10', false]
            && $used[$ids['planned']] === [null, true]
            && $used[$ids['settled']] === ['2021-07-01', false]
            && $used[$ids['cancelled']] === [null, false];
    });

$years = static fn(array $v): ?int => array_column($v['spaces'], 'contactRecentYears', 'id')[$spaceId] ?? null;
$t->check('two years by default', $a, 'GET', '/spaces', null, 200, static fn(array $v): bool => $years($v) === 2);
$t->check('the owner changes the period', $a, 'PUT', $base . '/contact-recency', ['years' => 5], 200,
    static fn(array $v): bool => $v === ['id' => $spaceId, 'contactRecentYears' => 5]);
$t->check('and reads it back', $a, 'GET', '/spaces', null, 200, static fn(array $v): bool => $years($v) === 5);
$t->check('zero always lists every contact', $a, 'PUT', $base . '/contact-recency', ['years' => 0], 200,
    static fn(array $v): bool => $v['contactRecentYears'] === 0);
$t->check('a period out of range is refused', $a, 'PUT', $base . '/contact-recency', ['years' => 11], 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_contact_recent_years');
$t->check('a stranger cannot change it', $b, 'PUT', $base . '/contact-recency', ['years' => 1], 404);
$t->check('null returns to the default', $a, 'PUT', $base . '/contact-recency', ['years' => null], 200,
    static fn(array $v): bool => $v['contactRecentYears'] === 2);
$t->finish();
