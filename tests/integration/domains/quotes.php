<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/** Quotes (#623): no ledger effect, frozen versions, private links, one invoice, isolation and roles. */
require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';
use LibreFinance\Tests\Integration\TestHarness;
use OCA\LibreFinance\Domain\Quotes\QuoteService;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$app = 'librefinance_invoicing';
$tag = strtoupper(bin2hex(random_bytes(4)));
$code = static fn(string $expected): callable => static fn(array $r): bool => ($r['error'] ?? null) === $expected;
$id = (int)$t->check('create the workspace', $a, 'POST', '/spaces', ['name' => 'Quotes ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$base = '/spaces/' . $id;
$t->check('discover the modules', $a, 'GET', $base . '/modules', null, 200);
$contact = (int)$t->check('a customer', $a, 'POST', $base . '/contacts', ['name' => 'Cliente <b>', 'kind' => 'customer'], 201)['id'];
$tax = (int)$t->checkModule('a tax rule', $a, $app, 'POST', $base . '/tax-rules', ['code' => 'ISS' . $tag, 'label' => 'ISS', 'country' => 'BR', 'region' => null,
    'kind' => 'sales', 'rateBps' => 333, 'inclusive' => false, 'validFrom' => '2020-01-01', 'validThrough' => null, 'sourceRef' => 'synthetic'], 201)['id'];
$lines = [['description' => 'Serviço <script>', 'quantity' => 3, 'unitPriceMinor' => 3333, 'taxRuleId' => $tax],
    ['description' => 'Peça', 'quantity' => 1, 'unitPriceMinor' => 5000, 'taxRuleIds' => [$tax], 'discountMinor' => 101]];
$input = ['contactId' => $contact, 'issueOn' => '2026-12-01', 'validUntil' => '2099-01-31', 'country' => 'BR', 'region' => null, 'terms' => "Linha 1\nLinha 2", 'lines' => $lines];
$count = static fn(string $path, string $key): int => count($t->check('count ' . $key, $a, 'GET', $base . $path, null, 200)[$key]);
$before = [$count('/journals', 'journals'), $count('/obligations', 'obligations')];

// --- drafts, numbers and templates ---
$quote = $t->check('create a quote', $a, 'POST', $base . '/quotes', ['quote' => $input], 201, static fn(array $r): bool => $r['state'] === 'draft'
    && $r['number'] === 'ORC-0001' && $r['version'] === 1 && $r['totalMinor'] === $r['subtotalMinor'] + $r['taxMinor']);
$q = $base . '/quotes/' . $quote['id'];
$t->check('the next number', $a, 'POST', $base . '/quotes', ['quote' => $input], 201, static fn(array $r): bool => $r['number'] === 'ORC-0002');
$t->check('a number is unique', $a, 'POST', $base . '/quotes', ['quote' => $input, 'number' => 'orc-0001'], 409, $code('quote_number_conflict'));
$t->check('a quote needs a customer', $a, 'POST', $base . '/quotes', ['quote' => ['contactId' => null] + $input], 422, $code('contact_required'));
$t->check('the validity cannot end first', $a, 'POST', $base . '/quotes', ['quote' => ['validUntil' => '2026-11-30'] + $input], 422, $code('invalid_quote_validity'));
$template = $t->check('a template without customer', $a, 'POST', $base . '/quotes', ['quote' => ['contactId' => null] + $input, 'template' => true], 201,
    static fn(array $r): bool => $r['isTemplate'] && $r['number'] === 'MOD-0001');
$t->check('a template is not sent', $a, 'POST', $base . '/quotes/' . $template['id'] . '/send', ['expectedRevision' => 1], 409, $code('quote_is_template'));
$t->check('make a template of a quote', $a, 'POST', $q . '/duplicate', ['template' => true], 201, static fn(array $r): bool => $r['isTemplate']
    && $r['totalMinor'] === $quote['totalMinor']);
$t->check('duplicate a quote', $a, 'POST', $q . '/duplicate', [], 201, static fn(array $r): bool => $r['state'] === 'draft' && $r['lines'] === $quote['lines']
    && $r['id'] !== $quote['id']);

// --- the exact rules of invoices ---
$draft = $t->checkModule('the same content as an invoice', $a, $app, 'POST', $base . '/invoices', ['number' => 'SAME-' . $tag, 'kind' => 'invoice', 'contactId' => $contact,
    'issueOn' => '2026-12-01', 'dueOn' => '2026-12-01', 'country' => 'BR', 'lines' => $lines], 201);
$t->record('gives the same totals', [$draft['subtotalMinor'], $draft['taxMinor'], $draft['withheldMinor'], $draft['totalMinor']]
    === [$quote['subtotalMinor'], $quote['taxMinor'], $quote['withheldMinor'], $quote['totalMinor']], json_encode($draft) ?: '');

// --- sending freezes, a correction makes a version ---
$t->check('change the draft', $a, 'PUT', $q, ['expectedRevision' => 1, 'quote' => ['terms' => 'v1'] + $input], 200, static fn(array $r): bool => $r['terms'] === 'v1' && $r['revision'] === 2);
$t->check('a stale change is refused', $a, 'PUT', $q, ['expectedRevision' => 1, 'quote' => $input], 409, $code('quote_concurrent_change'));
$t->check('a draft has no link', $a, 'POST', $q . '/links', [], 409, $code('quote_state_conflict'));
$t->check('a draft is not converted', $a, 'POST', $q . '/invoice', ['number' => 'X-' . $tag, 'issueOn' => '2026-12-02', 'dueOn' => '2026-12-02'], 409, $code('quote_state_conflict'));
$t->check('send it', $a, 'POST', $q . '/send', ['expectedRevision' => 2], 200, static fn(array $r): bool => $r['state'] === 'sent' && $r['versions'][0]['sentAt'] > 0);
$t->check('a sent quote does not change', $a, 'PUT', $q, ['expectedRevision' => 3, 'quote' => $input], 409, $code('quote_state_conflict'));
$config = \OC::$server->get(\OCP\IAppConfig::class);
$forbidLinks = static function (bool $forbid) use ($config): void {
    $forbid ? $config->setValueString('core', 'shareapi_allow_links', 'no') : $config->deleteKey('core', 'shareapi_allow_links');
    sleep(4); // The web server may keep the configuration for 3 seconds.
};
$forbidLinks(true);
$t->check('no link where the instance forbids them', $a, 'POST', $q . '/links', [], 409, $code('quote_links_disabled'));
$forbidLinks(false);
$link = $t->check('a private link', $a, 'POST', $q . '/links', [], 201, static fn(array $r): bool => $r['expiresOn'] === '2099-01-31');
$tokenOf = static fn(array $made): string => substr((string)$made['url'], -48);
$token = $tokenOf($link);
$t->record('the address is never read again', !str_contains(json_encode($t->check('read the quote', $a, 'GET', $q, null, 200)) ?: '', $token), '');

$service = \OC::$server->getRegisteredAppContainer('librefinance')->get(QuoteService::class);
$public = $service->publicView($token);
$t->record('the link shows this quote', $public['number'] === 'ORC-0001' && $public['totalMinor'] === $quote['totalMinor'] && $public['answer'] === null, '');
$t->record('and no identifier, history or other quote', array_intersect(array_keys($public), ['id', 'spaceId', 'contactId', 'versions', 'links', 'invoiceId', 'lines']) === [],
    implode(',', array_keys($public)));
$t->check('rename the customer', $a, 'PUT', $base . '/contacts/' . $contact, ['name' => 'Outro nome', 'kind' => 'customer'], 200);
$t->record('the names stay as they were sent', $service->publicView($token)['contactName'] === 'Cliente <b>' && $service->publicView($token)['issuer'] === 'Quotes ' . $tag, '');
$nameless = '';
try {
    $service->publicAnswer($token, 'accepted', '  ', null);
} catch (DomainException $e) {
    $nameless = $e->getMessage();
}
$t->record('an answer needs a name', $nameless === 'quote_person_required' && $service->publicView($token)['answer'] === null, $nameless);
$forbidLinks(true);
$t->record('the link stops when the instance forbids links', $service->publicView($token) === null, '');
$forbidLinks(false);
$appConfig = \OC::$server->get(\OCP\IConfig::class);
$governance = $appConfig->getAppValue('librefinance', 'managed_spaces', 'no');
$appConfig->setAppValue('librefinance', 'managed_spaces', 'yes');
$t->record('and when the workspace is not open to people', $service->publicView($token) === null, '');
// A hosted environment: its link needs the policy for external sharing, and stops when the environment is suspended.
$db = \OC::$server->get(\OCP\IDBConnection::class);
$groups = \OC::$server->get(\OCP\IGroupManager::class);
$gid = 'lfquote' . strtolower($tag);
$group = $groups->createGroup($gid);
$now = time();
$put = static function (string $table, array $values) use ($db): int {
    $q = $db->getQueryBuilder();
    $q->insert($table)->values(array_map(static fn(int|string $v) => $q->createNamedParameter($v), $values))->executeStatement();
    return (int)$db->lastInsertId('*PREFIX*' . $table);
};
$environment = $put('lf_environments', ['public_id' => bin2hex(random_bytes(16)), 'name' => 'Quotes ' . $tag, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
$put('lf_environment_groups', ['environment_id' => $environment, 'group_gid' => $gid, 'state' => 'active', 'created_at' => $now, 'updated_at' => $now]);
$put('lf_environment_spaces', ['environment_id' => $environment, 'space_id' => $id, 'review_state' => 'confirmed', 'created_at' => $now]);
$policy = null;
try {
    $t->record('external sharing is off by default, and so is the link', $service->publicView($token) === null
        && $service->publicAnswer($token, 'accepted', 'x', null) === false, '');
    $group?->addUser(\OC::$server->get(\OCP\IUserManager::class)->get('lfmaintestA'));
    sleep(4); // The web server may keep the configuration for 3 seconds.
    $t->check('and no new link is made', $a, 'POST', $q . '/links', [], 409, $code('quote_links_disabled'));
    $policy = $put('lf_saas_policy_values', ['scope_key' => 'instance', 'scope_type' => 'instance', 'policy_key' => 'externalSharing.enabled',
        'value_json' => 'true', 'is_cleared' => 0, 'revision' => 1, 'updated_by' => 'lfmaintestA', 'updated_at' => $now]);
    $t->record('the link works in an active environment that allows it', $service->publicView($token) !== null, '');
    $q2 = $db->getQueryBuilder();
    $q2->update('lf_environments')->set('status', $q2->createNamedParameter('suspended'))->where($q2->expr()->eq('id', $q2->createNamedParameter($environment)))->executeStatement();
    $t->record('and stops in a suspended one', $service->publicView($token) === null && $service->publicAnswer($token, 'accepted', 'x', null) === false, '');
} finally {
    if ($policy !== null) {
        $q2 = $db->getQueryBuilder();
        $q2->delete('lf_saas_policy_values')->where($q2->expr()->eq('id', $q2->createNamedParameter($policy)))->executeStatement();
    }
    foreach (['lf_environment_spaces' => 'environment_id', 'lf_environment_groups' => 'environment_id', 'lf_environments' => 'id'] as $table => $column) {
        $q2 = $db->getQueryBuilder();
        $q2->delete($table)->where($q2->expr()->eq($column, $q2->createNamedParameter($environment)))->executeStatement();
    }
    $group?->delete();
    $appConfig->setAppValue('librefinance', 'managed_spaces', $governance);
    sleep(4);
}
$t->record('a guessed link shows nothing', $service->publicView(str_repeat('a', 48)) === null && $service->publicView('x') === null, '');

// The page over HTTP, without any account.
$root = preg_replace('~/api$~', '', (string)getenv('LF_BASE_URL'));
$jar = tempnam(sys_get_temp_dir(), 'lfq');
$http = static function (string $path, ?array $post = null) use ($root, $jar): array {
    $c = curl_init($root . $path);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 60, CURLOPT_HEADER => true]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $body = (string)curl_exec($c);
    return ['code' => (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE), 'body' => $body];
};
$page = $http('/quote/' . $token);
$t->record('the page opens without an account', $page['code'] === 200 && str_contains($page['body'], 'ORC-0001') && str_contains($page['body'], 'Referrer-Policy: no-referrer'),
    'HTTP ' . $page['code']);
$t->record('what people wrote is escaped', str_contains($page['body'], '&lt;script&gt;') && !str_contains($page['body'], 'Serviço <script>') && !str_contains($page['body'], 'Cliente <b>'), '');
$t->record('the total has the symbol of the currency', str_contains($page['body'], 'R$ '), '');
$t->record('an unknown link is a plain 404', $http('/quote/' . str_repeat('b', 48))['code'] === 404, '');
$t->record('an answer from another site is refused', $http('/quote/' . $token, ['answer' => 'accepted', 'person' => 'x'])['code'] === 412
    && $service->publicView($token)['answer'] === null, '');

$t->check('a correction starts version 2', $a, 'POST', $q . '/versions', ['expectedRevision' => 3], 200, static fn(array $r): bool => $r['version'] === 2 && $r['state'] === 'draft'
    && count($r['versions']) === 2);
$t->record('the old link stops', $service->publicView($token) === null && $service->publicAnswer($token, 'accepted', 'x', null) === false && $http('/quote/' . $token)['code'] === 404, '');
$t->check('version 1 is still there', $a, 'GET', $q . '?version=1', null, 200, static fn(array $r): bool => $r['terms'] === 'v1' && $r['shownVersion'] === 1);
$t->check('send version 2', $a, 'POST', $q . '/send', ['expectedRevision' => 4], 200);
$revoked = $t->check('a link to revoke', $a, 'POST', $q . '/links', [], 201);
$t->check('revoke it', $a, 'DELETE', $q . '/links/' . $revoked['id'], null, 200);
$t->record('a revoked link shows nothing', $service->publicView($tokenOf($revoked)) === null, '');
$t->check('a link cannot be born expired', $a, 'POST', $q . '/links', ['expiresOn' => '2020-01-01'], 422, $code('quote_link_expired'));
$token = $tokenOf($t->check('the link of version 2', $a, 'POST', $q . '/links', [], 201));

// --- access ---
foreach ([['GET', '', null], ['POST', '/send', ['expectedRevision' => 5]], ['POST', '/links', []], ['POST', '/answer', ['expectedRevision' => 5, 'answer' => 'accepted']]] as [$verb, $suffix, $body]) {
    $t->check('an outsider: ' . $verb . ' ' . $suffix, $b, $verb, $q . $suffix, $body, 404, $code('space_not_found'));
}
$foreign = (int)$t->check('another workspace', $a, 'POST', '/spaces', ['name' => 'Other ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$t->check('its modules', $a, 'GET', '/spaces/' . $foreign . '/modules', null, 200);
$t->check('does not know the quote', $a, 'GET', '/spaces/' . $foreign . '/quotes/' . $quote['id'], null, 404, $code('quote_not_found'));
$t->check('nor its customer', $a, 'POST', '/spaces/' . $foreign . '/quotes', ['quote' => ['lines' => [['description' => 'x', 'quantity' => 1, 'unitPriceMinor' => 1]]] + $input], 404);
$t->check('a viewer', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->check('reads', $b, 'GET', $q, null, 200);
$t->check('does not create', $b, 'POST', $base . '/quotes', ['quote' => $input], 403, $code('permission_denied'));
$t->check('nor makes links', $b, 'POST', $q . '/links', [], 403, $code('permission_denied'));

// --- the customer accepts on the page ---
$page = $http('/quote/' . $token);
preg_match('/name="requesttoken" value="([^"]+)"/', $page['body'], $match);
$done = $http('/quote/' . $token, ['requesttoken' => html_entity_decode($match[1] ?? ''), 'answer' => 'accepted', 'person' => 'Ana', 'note' => 'ok']);
$t->record('the customer accepts', $done['code'] === 200 && !str_contains($done['body'], 'name="answer"'), 'HTTP ' . $done['code']);
$t->check('date, version and origin are kept', $a, 'GET', $q, null, 200, static fn(array $r): bool => $r['state'] === 'accepted' && $r['versions'][0]['answer'] === null
    && $r['versions'][1]['answer']['origin'] === 'link' && $r['versions'][1]['answer']['person'] === 'Ana' && $r['versions'][1]['answer']['answeredAt'] > 0);
$t->record('a second answer changes nothing', $service->publicAnswer($token, 'declined', null, null) === false && $service->publicView($token)['answer']['answer'] === 'accepted', '');

// --- one draft invoice ---
$convert = ['number' => 'CONV-' . $tag, 'issueOn' => '2026-12-02', 'dueOn' => '2027-01-02'];
$t->check('a taken invoice number leaves the quote as it was', $a, 'POST', $q . '/invoice', ['number' => 'SAME-' . $tag] + $convert, 409);
$made = $t->check('turn it into an invoice', $a, 'POST', $q . '/invoice', $convert, 200, static fn(array $r): bool => $r['created'] && $r['totalMinor'] === $r['quoteTotalMinor']);
$t->check('twice gives the same invoice', $a, 'POST', $q . '/invoice', ['number' => 'CONV2-' . $tag] + $convert, 200, static fn(array $r): bool => !$r['created']
    && $r['invoiceId'] === $made['invoiceId']);
$t->checkModule('it is a draft for a person to review', $a, $app, 'GET', $base . '/invoices/' . $made['invoiceId'], null, 200, static fn(array $r): bool => $r['invoice']['status'] === 'draft'
    && $r['invoice']['total_minor'] === $quote['totalMinor']);
$t->check('a converted quote is not cancelled', $a, 'POST', $q . '/cancel', ['expectedRevision' => $t->check('revision', $a, 'GET', $q, null, 200)['revision']], 409, $code('quote_converted'));

$t->checkModule('remove that draft', $a, $app, 'DELETE', $base . '/invoices/' . $made['invoiceId'] . '?expectedVersion=0', null, 200);
$t->check('the quote is free again', $a, 'GET', $q, null, 200, static fn(array $r): bool => $r['invoiceId'] === null && in_array('convert', $r['actions'], true));
$t->check('and becomes another invoice', $a, 'POST', $q . '/invoice', ['number' => 'CONV3-' . $tag] + $convert, 200, static fn(array $r): bool => $r['created']
    && $r['invoiceId'] !== $made['invoiceId']);

// --- expiry, answers by a user and lists ---
$old = $t->check('an old quote', $a, 'POST', $base . '/quotes', ['quote' => ['validUntil' => '2026-12-01'] + $input], 201);
$t->check('an expired draft is not sent', $a, 'POST', $base . '/quotes/' . $old['id'] . '/send', ['expectedRevision' => 1], 409, $code('quote_expired'));
$other = $t->check('another quote', $a, 'POST', $base . '/quotes', ['quote' => $input], 201);
$o = $base . '/quotes/' . $other['id'];
$t->check('send it', $a, 'POST', $o . '/send', ['expectedRevision' => 1], 200);
$t->check('list the sent ones', $a, 'GET', $base . '/quotes?filter=sent', null, 200, static fn(array $r): bool => array_column($r['quotes'], 'id') === [$other['id']]);
$t->check('a user records a refusal', $a, 'POST', $o . '/answer', ['expectedRevision' => 2, 'answer' => 'declined', 'note' => 'Preço'], 200,
    static fn(array $r): bool => $r['versions'][0]['answer']['origin'] === 'user' && $r['versions'][0]['answer']['actorUid'] === 'lfmaintestA');
$t->check('list the templates', $a, 'GET', $base . '/quotes?filter=template', null, 200, static fn(array $r): bool => count($r['quotes']) === 2);
$t->check('none is about to expire', $a, 'GET', $base . '/quotes?filter=expiring', null, 200, static fn(array $r): bool => $r['quotes'] === []);
$t->check('an unknown filter is refused', $a, 'GET', $base . '/quotes?filter=x', null, 422, $code('invalid_status'));
$t->record('no quote touched the ledger or the titles', [$count('/journals', 'journals'), $count('/obligations', 'obligations')] === $before, '');
$t->finish();
