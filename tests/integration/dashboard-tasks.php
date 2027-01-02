<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__, 4) . '/lib/base.php';
require_once __DIR__ . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;
use OCP\DB\QueryBuilder\IQueryBuilder;

// The "Financial tasks" widget, read as the Nextcloud dashboard reads it (OCS widget-items).
$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$tag = bin2hex(random_bytes(6));
$make = static function (string $name) use ($t, $a, $tag): int {
    return (int)$t->check('create space ' . $name, $a, 'POST', '/spaces',
        ['name' => 'Synthetic ' . $name . ' ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
};
$spaceId = $make('tasks');
$otherId = $make('not chosen');
$base = '/spaces/' . $spaceId;
$today = \OC::$server->get(\OCA\LibreFinance\Service\BusinessClock::class)->today($spaceId);
$day = static fn(int $offset): string => (new DateTimeImmutable($today))->modify($offset . ' days')->format('Y-m-d');
$title = static function (int $space, string $name, string $kind, int $due) use ($t, $a, $tag, $day): int {
    return (int)$t->check('open title ' . $name, $a, 'POST', '/spaces/' . $space . '/obligations', ['kind' => $kind,
        'description' => 'Synthetic ' . $name . ' ' . $tag, 'amountMinor' => 123456, 'issuedOn' => $day(min($due, 0)),
        'dueOn' => $day($due), 'reference' => 'DT-' . $name . '-' . $tag], 201)['id'];
};
$widget = static function (string $user, int $limit = 30) use ($t): array {
    $r = $t->ocs($user, 'GET', '/ocs/v2.php/apps/dashboard/api/v2/widget-items?widgets%5B%5D=librefinance-tasks&limit=' . $limit);
    if ($r['code'] !== 200 || !isset($r['data']['librefinance-tasks'])) {
        throw new RuntimeException('Dashboard answered HTTP ' . $r['code']);
    }
    return $r['data']['librefinance-tasks'];
};
$has = static fn(array $w, string $text): bool => str_contains(json_encode($w['items'], JSON_THROW_ON_ERROR), $text);
$choose = static fn(array $ids, array $more = []): array => $t->check('choose the workspaces', $a, 'PUT',
    '/dashboard-tasks', ['spaceIds' => $ids] + $more, 200);

$title($spaceId, 'late', 'payable', -3);
$title($spaceId, 'soon', 'receivable', 2);
$title($spaceId, 'far', 'payable', 20);
$cancelled = $title($spaceId, 'cancelled', 'payable', 1);
$t->check('cancel one title', $a, 'POST', $base . '/obligations/' . $cancelled . '/cancel', null, 200);
$title($otherId, 'elsewhere', 'payable', -1);

$choose([]);
$w = $widget($a);
$t->record('without a choice the widget asks for one and shows nothing', $w['items'] === []
    && $w['emptyContentMessage'] !== '', 'local assertion', $w);

$t->check('an outsider cannot choose the workspace', $b, 'PUT', '/dashboard-tasks', ['spaceIds' => [$spaceId]], 404,
    static fn(array $v): bool => ($v['error'] ?? null) === 'space_not_found');
$t->check('an unknown number of days is refused', $a, 'PUT', '/dashboard-tasks',
    ['spaceIds' => [$spaceId], 'daysAhead' => 5], 422, static fn(array $v): bool => $v['error'] === 'invalid_days_ahead');
$t->check('something else than identifiers is refused', $a, 'PUT', '/dashboard-tasks',
    ['spaceIds' => ['x']], 422, static fn(array $v): bool => $v['error'] === 'invalid_space_selection');

$saved = $choose([$spaceId]);
$mine = array_column($saved['spaces'], 'enabled', 'spaceId');
$t->record('only the chosen workspace is on, amounts are off', $mine[$spaceId] === true && $mine[$otherId] === false
    && $saved['showAmounts'] === false && $saved['daysAhead'] === 7, 'local assertion', $saved);
$w = $widget($a);
$t->record('overdue and soon due titles appear, oldest first', count($w['items']) === 2
    && str_contains($w['items'][0]['title'], 'late') && str_contains($w['items'][1]['title'], 'soon'), 'local assertion', $w);
$t->record('a cancelled, a later and another workspace\'s title do not appear', !$has($w, 'cancelled')
    && !$has($w, 'far') && !$has($w, 'elsewhere'), 'local assertion', $w);
$t->record('no amount is shown by default', !preg_match('/1\.?234|123456|BRL/', json_encode($w['items'])), 'local assertion', $w);
parse_str((string)parse_url($w['items'][0]['link'], PHP_URL_QUERY), $link);
$t->record('an item links to the filtered list of its workspace', $link === ['view' => 'finance', 'spaceId' => (string)$spaceId,
    'state' => 'planned', 'direction' => 'out', 'from' => $day(-3), 'through' => $day(-3), 'search' => strtoupper('DT-late-' . $tag)],
    'local assertion', $link);
$t->check('that filter lists exactly the item', $a, 'GET', $base . '/activity?state=planned&direction=out&from=' . $day(-3)
    . '&through=' . $day(-3) . '&search=DT-late-' . $tag, null, 200,
    static fn(array $v): bool => count($v['items']) === 1 && str_contains((string)$v['items'][0]['description'], 'late'));
$choose([$spaceId], ['showAmounts' => true, 'daysAhead' => 30]);
$w = $widget($a);
$t->record('amounts and a longer period only by choice', count($w['items']) === 3 && $has($w, '1234,56'), 'local assertion', $w);
$t->record('the list never exceeds the limit asked', count($widget($a, 1)['items']) === 1, 'local assertion', []);

// A payment batch submitted by someone else waits for this person; their own does not.
$db = \OC::$server->get(\OCP\IDBConnection::class);
$batch = static function (string $name, string $preparedBy, string $status) use ($db, $spaceId, $tag): void {
    $q = $db->getQueryBuilder();
    $values = ['description' => 'Batch ' . $name . ' ' . $tag, 'source' => 'manual', 'status' => $status, 'prepared_by' => $preparedBy];
    $numbers = ['space_id' => $spaceId, 'connection_id' => 999999, 'bank_account_id' => 999999, 'scheduled_at' => time() + 86400,
        'total_cents' => 5000, 'submission' => 1, 'created_at' => time(), 'updated_at' => time()];
    $q->insert('lf_payment_batches')->values(
        array_map(static fn(string $v) => $q->createNamedParameter($v), $values)
        + array_map(static fn(int $v) => $q->createNamedParameter($v, IQueryBuilder::PARAM_INT), $numbers))
        ->executeStatement();
};
$t->check('B becomes an operator', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'operator'], 200);
$batch('fromB', $b, 'pending_approval');
$batch('own', $a, 'pending_approval');
$batch('draft', $b, 'draft');
$w = $widget($a);
$t->record('a batch that waits for this person comes first and opens the pending payments', $has($w, 'Batch fromB')
    && str_contains($w['items'][0]['title'], 'Batch fromB') && str_contains($w['items'][0]['link'], 'view=payments')
    && str_contains($w['items'][0]['link'], 'status=pending_approval'), 'local assertion', $w);
$t->record('an own batch and a draft do not wait for this person', !$has($w, 'Batch own') && !$has($w, 'Batch draft'), 'local assertion', $w);

// Another member sees titles by their own choice, but no approval their role cannot give.
$t->check('B chooses the workspace now', $b, 'PUT', '/dashboard-tasks', ['spaceIds' => [$spaceId]], 200);
$w = $widget($b);
$t->record('an operator sees the titles and no approval', $has($w, 'late') && !$has($w, 'Batch'), 'local assertion', $w);
$t->check('turn off the obligations module', $a, 'PUT', $base . '/modules/librefinance_obligations', ['enabled' => false], 200);
$t->record('a disabled module shows nothing', $widget($b)['items'] === [], 'local assertion', []);
$t->check('turn it on again', $a, 'PUT', $base . '/modules/librefinance_obligations', ['enabled' => true], 200);
$t->check('revoke B', $a, 'DELETE', $base . '/members/' . $b, null, 200);
$w = $widget($b);
$t->record('after access is lost the chosen workspace shows nothing', $w['items'] === [], 'local assertion', $w);
$t->check('and it leaves the settings', $b, 'GET', '/dashboard-tasks', null, 200,
    static fn(array $v): bool => !in_array($spaceId, array_column($v['spaces'], 'spaceId'), true));

$choose([]);
$t->finish();
