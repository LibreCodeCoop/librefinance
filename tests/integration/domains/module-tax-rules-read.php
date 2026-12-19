<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// Module tax-rule read API (synthetic only): FinanceApi::taxRules returns every dated tax-rule revision of
// ONE space (past, current and future) with id, code, label, kind, rateBps, inclusive, validFrom and
// validThrough, by afterId keyset (TAX_RULES_PAGE per page, id ascending). Rules of another space are never
// returned. Authorized like documents(): the calling module must be installed and enabled in the space and the
// caller needs invoice.read (viewer) and the module's own required role. Read-only.

if (PHP_SAPI !== 'cli' || !is_string(getenv('LF_TEST_USER_PASS')) || getenv('LF_TEST_USER_PASS') === '') {
    fwrite(STDERR, "BLOCKED: requires the disposable integration lab\n");
    exit(2);
}
require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;
use OCA\LibreFinance\Domain\Invoicing\TaxService;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$inv = 'librefinance_invoicing';
$caller = 'librefinance_reports';
$tag = strtoupper(bin2hex(random_bytes(4)));
$db = Server::get(IDBConnection::class);
$session = Server::get(IUserSession::class);
$users = Server::get(IUserManager::class);
$api = Server::get(FinanceApi::class);
$taxes = Server::get(TaxService::class);
$page = FinanceApi::TAX_RULES_PAGE;

$as = static function (string $uid, callable $fn) use ($session, $users): mixed {
    $previous = $session->getUser();
    $session->setUser($users->get($uid));
    try {
        return $fn();
    } finally {
        $session->setUser($previous);
    }
};
$code = static function (string $uid, callable $fn) use ($as): string {
    try {
        $as($uid, $fn);
        return 'ok';
    } catch (\DomainException $e) {
        return $e->getMessage();
    }
};
$count = static function (int $space) use ($db): int {
    $r = $db->executeQuery('SELECT COUNT(*) FROM `*PREFIX*lfi_tax_rules` WHERE `space_id` = ?', [$space]);
    try { return (int)$r->fetchOne(); } finally { $r->closeCursor(); }
};
$all = static function (int $space, string $module) use ($as, $api, $a): array {
    $rules = [];
    $pages = [];
    $after = 0;
    do {
        $p = $as($a, fn() => $api->taxRules($space, $module, $after));
        $pages[] = count($p['rules']);
        array_push($rules, ...$p['rules']);
        $after = $p['nextAfterId'];
    } while ($after !== null && count($pages) < 20);
    return [$rules, $pages];
};

$space = (int)$t->check('create tax-rule read workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic tax rules read ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$base = '/spaces/' . $space;
$other = (int)$t->check('create a second space', $a, 'POST', '/spaces',
    ['name' => 'Synthetic other tax space ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
foreach ([$space, $other] as $s) {
    foreach ([$inv, $caller] as $m) {
        $t->check('enable ' . $m . ' in space ' . $s, $a, 'PUT', '/spaces/' . $s . '/modules/' . $m, ['enabled' => true], 200);
    }
}

$t->record('an empty space has no tax rules and no next page',
    $as($a, fn() => $api->taxRules($space, $caller)) === ['rules' => [], 'nextAfterId' => null], 'empty');

// Field mapping: exclusive VAT with an end date, its open-ended future revision, an inclusive rule and a
// withholding rule.
$create = static fn(int $s, string $c, string $label, string $kind, int $bps, bool $incl, string $from, ?string $through,
    string $country = 'BR'): array => $as($a, fn() => $taxes->create($s, $c, $label, $country, $kind, $bps, $incl, $from,
    $through, null, 'synthetic:tax-rules-read'));
$vat = $create($space, 'VAT_' . $tag, 'Synthetic VAT', 'vat', 2000, false, '2026-01-01', '2026-12-31', 'GB');
$vatNext = $create($space, 'VAT_' . $tag, 'Synthetic VAT 2027', 'vat', 2100, false, '2027-01-01', null, 'GB');
$incl = $create($space, 'INCL_' . $tag, 'Synthetic inclusive VAT', 'vat', 1500, true, '2026-01-01', null, 'GB');
$iss = $create($space, 'ISS_' . $tag, 'Synthetic ISS retido', 'withholding', 500, false, '2026-06-01', null);
$foreign = $create($other, 'FOREIGN_' . $tag, 'Synthetic foreign rule', 'sales', 300, false, '2026-01-01', null);

$first = $as($a, fn() => $api->taxRules($space, $caller));
$byId = array_column($first['rules'], null, 'id');
$t->record('fields map the stored rule exactly', ($byId[(int)$vat['id']] ?? null) === ['id' => (int)$vat['id'],
    'code' => 'VAT_' . $tag, 'label' => 'Synthetic VAT', 'kind' => 'vat', 'rateBps' => 2000, 'inclusive' => false,
    'validFrom' => '2026-01-01', 'validThrough' => '2026-12-31'], 'vat', ['rule' => $byId[(int)$vat['id']] ?? null]);
$t->record('a future revision is a separate open-ended rule', ($byId[(int)$vatNext['id']] ?? null) === [
    'id' => (int)$vatNext['id'], 'code' => 'VAT_' . $tag, 'label' => 'Synthetic VAT 2027', 'kind' => 'vat',
    'rateBps' => 2100, 'inclusive' => false, 'validFrom' => '2027-01-01', 'validThrough' => null], 'revision');
$t->record('inclusive and withholding rules keep their kind and flag', ($byId[(int)$incl['id']]['inclusive'] ?? null) === true
    && ($byId[(int)$incl['id']]['rateBps'] ?? null) === 1500 && ($byId[(int)$iss['id']]['kind'] ?? null) === 'withholding'
    && ($byId[(int)$iss['id']]['label'] ?? null) === 'Synthetic ISS retido'
    && array_key_exists('validThrough', $byId[(int)$iss['id']]) && $byId[(int)$iss['id']]['validThrough'] === null, 'inclusive/withholding');
$t->record('one page, ordered by id, no next page', array_column($first['rules'], 'id') === [(int)$vat['id'],
    (int)$vatNext['id'], (int)$incl['id'], (int)$iss['id']] && $first['nextAfterId'] === null, 'order',
    ['ids' => array_column($first['rules'], 'id')]);
$t->record('every rule carries exactly the consumer fields', array_reduce($first['rules'], static fn(bool $ok, array $r): bool
    => $ok && array_keys($r) === ['id', 'code', 'label', 'kind', 'rateBps', 'inclusive', 'validFrom', 'validThrough']
    && is_int($r['id']) && is_string($r['code']) && is_string($r['label']) && is_string($r['kind'])
    && is_int($r['rateBps']) && is_bool($r['inclusive']) && is_string($r['validFrom'])
    && ($r['validThrough'] === null || is_string($r['validThrough'])), true), 'shape');

// Space scoping.
$t->record('the rule of another space is never returned', !in_array((int)$foreign['id'], array_column($first['rules'], 'id'), true)
    && !in_array('FOREIGN_' . $tag, array_column($first['rules'], 'code'), true), 'scope');
$foreignPage = $as($a, fn() => $api->taxRules($other, $caller));
$t->record('the other space sees only its own rule', array_column($foreignPage['rules'], 'id') === [(int)$foreign['id']]
    && $foreignPage['nextAfterId'] === null, 'other space');
$t->record('a cursor just before the foreign rule never returns it', !in_array((int)$foreign['id'],
    array_column($as($a, fn() => $api->taxRules($space, $caller, (int)$foreign['id'] - 1))['rules'], 'id'), true),
    'foreign cursor');

// Keyset pagination: fill the space past one page.
for ($i = count($first['rules']); $i <= $page; $i++) {
    $create($space, sprintf('FILL_%s_%03d', $tag, $i), 'Synthetic filler ' . $i, 'other', $i, false, '2026-01-01', null);
}
$total = $count($space);
$p1 = $as($a, fn() => $api->taxRules($space, $caller));
$t->record('a full first page points to its last id', count($p1['rules']) === $page
    && $p1['nextAfterId'] === end($p1['rules'])['id'], 'page 1', ['n' => count($p1['rules']), 'next' => $p1['nextAfterId']]);
$p2 = $as($a, fn() => $api->taxRules($space, $caller, (int)$p1['nextAfterId']));
$t->record('the next page continues after the cursor and is the last', count($p2['rules']) === $total - $page
    && $p2['rules'][0]['id'] > $p1['nextAfterId'] && $p2['nextAfterId'] === null, 'page 2',
    ['n' => count($p2['rules']), 'total' => $total]);
[$walked, $pages] = $all($space, $caller);
$ids = array_column($walked, 'id');
$sorted = $ids;
sort($sorted);
$t->record('walking every page returns each rule of the space once, ascending', count($ids) === $total && $ids === $sorted
    && count(array_unique($ids)) === $total && $pages === [$page, $total - $page], 'walk', ['pages' => $pages]);
$t->record('a cursor past the last rule returns an empty final page',
    $as($a, fn() => $api->taxRules($space, $caller, (int)end($ids))) === ['rules' => [], 'nextAfterId' => null], 'end');
$t->record('a negative cursor is refused', $code($a, fn() => $api->taxRules($space, $caller, -1)) === 'invalid_cursor',
    'invalid_cursor');

// Authorization and availability.
$t->record('a non-member is refused', $code($b, fn() => $api->taxRules($space, $caller)) !== 'ok', 'non-member');
$t->check('grant B viewer', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->record('a viewer may read through a viewer-level module', $code($b, fn() => $api->taxRules($space, $caller)) === 'ok',
    'viewer');
$t->record('a viewer is refused through a module requiring a higher role',
    $code($b, fn() => $api->taxRules($space, 'librefinance_import')) === 'permission_denied', 'module role');
$t->check('revoke B', $a, 'DELETE', $base . '/members/' . $b, null, 200);
$t->record('an unknown module is refused', $code($a, fn() => $api->taxRules($space, 'librefinance_unknown_' . strtolower($tag)))
    === 'module_not_found', 'module_not_found');
$t->check('disable the calling module in the space', $a, 'PUT', $base . '/modules/' . $caller, ['enabled' => false], 200);
$t->record('a disabled calling module is refused', $code($a, fn() => $api->taxRules($space, $caller)) === 'module_disabled',
    'module_disabled');
$t->check('re-enable the calling module', $a, 'PUT', $base . '/modules/' . $caller, ['enabled' => true], 200);

// Read-only.
$t->record('tax-rule reads never write', $count($space) === $total && $count($other) === 1, 'read-only');

$t->finish();
