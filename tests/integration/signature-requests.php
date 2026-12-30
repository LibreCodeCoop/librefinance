<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__, 4) . '/lib/base.php';
require_once __DIR__ . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;
use OCA\LibreFinance\Service\SignatureService;

// Which linked file has a request in LibreSign (#609). LibreFinance never calls LibreSign on the
// server, so the only thing replaced here is whether that app is enabled for the person.
$t = new TestHarness();
[$a, $b] = ['lfmaintestA', 'lfmaintestB'];
$server = \OC::$server;
$server->get(\OCP\App\IAppManager::class)->loadApp('librefinance');
$session = $server->get(\OCP\IUserSession::class);
$users = $server->get(\OCP\IUserManager::class);
$db = $server->get(\OCP\IDBConnection::class);
$service = new class($server->get(\OCA\LibreFinance\Service\EvidenceService::class), $server->get(\OCA\LibreFinance\Service\AccessService::class),
    $server->get(\OCA\LibreFinance\Service\BusinessClock::class), $db, $server->get(\OCP\App\IAppManager::class)) extends SignatureService {
    protected function available(): bool { return true; }
};
$as = static function (string $uid, callable $work) use ($session, $users): mixed {
    \OC_Util::tearDownFS();
    $session->setUser($users->get($uid));
    \OC_Util::setupFS($uid);
    try { return $work(); } catch (\DomainException $e) { return $e->getMessage(); } finally { \OC_Util::tearDownFS(); $session->setUser(null); }
};
$tag = bin2hex(random_bytes(5));
$space = (int)$t->check('create an isolated workspace', $a, 'POST', '/spaces', ['name' => 'Signatures ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$other = (int)$t->check('create another workspace', $a, 'POST', '/spaces', ['name' => 'Other ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$base = "/spaces/{$space}";
$files = [];
register_shutdown_function(static function () use ($t, &$files): void {
    foreach ($files as [$uid, $name]) {
        try { $t->davDelete($uid, $name); } catch (\Throwable) { }
    }
});
$link = static function (string $uid, string $name) use ($t, &$files, $space, $tag): array {
    $name .= '-' . $tag . '.txt';
    $files[] = [$uid, $name];
    $t->record("upload $name", $t->davPut($uid, $name, 'synthetic contract ' . $name)['code'] === 201, 'WebDAV');
    $id = (int)$t->davFileId($uid, $name);
    return [$name, $id, (string)$t->check("link $name", $uid, 'POST', "/evidence/v1/spaces/$space/evidence",
        ['fileId' => $id, 'subjectType' => 'document', 'subjectId' => 'invoice:1'], 201)['evidenceId']];
};
[$name, $fileId, $evidence] = $link($a, 'contract');
$query = '?subjectType=document&subjectId=invoice%3A1';

// The installed app, over HTTP, without LibreSign.
$t->check('without LibreSign there is nothing to show', $a, 'GET', $base . '/signatures' . $query, null, 200,
    static fn(array $v): bool => $v === ['available' => false, 'requests' => []]);
$t->check('and nothing to ask', $a, 'POST', $base . '/signatures', ['evidenceId' => $evidence], 422);
$t->check('an outsider cannot list requests', $b, 'GET', $base . '/signatures' . $query, null, 404);
$t->check('an outsider cannot reserve a file', $b, 'POST', $base . '/signatures', ['evidenceId' => $evidence], 404);

// With LibreSign.
$list = static fn(string $uid): mixed => $as($uid, fn() => $service->list($space, 'document', 'invoice:1'));
$t->record('a file of another workspace is refused', is_string($as($a, fn() => $service->start($other, $evidence))), 'refused');
$first = $as($a, fn() => $service->start($space, $evidence));
$t->record('the file is reserved before anything is sent', isset($first['id']) && $list($a)['requests'][0]['requestId'] === null, json_encode($first));
$t->record('a retry gets the same reservation', $as($a, fn() => $service->start($space, $evidence)) === $first && count($list($a)['requests']) === 1, 'one row');
$t->check('add an operator', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'operator'], 200);
$t->record('nobody else can ask meanwhile', in_array($as($b, fn() => $service->start($space, $evidence)), ['signature_file_unavailable', 'signature_already_requested'], true), 'refused');
$t->record('nobody else can finish it', $as($b, fn() => $service->finish($space, $first['id'], 9)) === 'signature_not_found', 'refused');
$t->record('an invalid number is refused', $as($a, fn() => $service->finish($space, $first['id'], 0)) === 'invalid_signature_request', 'refused');
$t->record('the number of LibreSign is kept', $as($a, fn() => $service->finish($space, $first['id'], 9)) === $first, 'saved');
$t->record('once', $as($a, fn() => $service->finish($space, $first['id'], 10)) === 'signature_not_found' && $list($a)['requests'][0]['requestId'] === 9, 'unchanged');
$t->record('a second request for the file is refused', $as($a, fn() => $service->start($space, $evidence)) === 'signature_already_requested', 'refused');
$seen = $list($a)['requests'][0];
$t->record('the original is unchanged', $seen['changed'] === false && $seen['mine'] === true && $seen['fileId'] === $fileId, json_encode($seen));
$t->record('a member who cannot open the file does not see its request', $list($b)['requests'] === [], json_encode($list($b)));
$t->record('nor removes it', $as($b, fn() => $service->forget($space, $first['id'])) === 'signature_not_found', 'refused');
$t->check('make the person a viewer', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->record('a viewer cannot list', $list($b) === 'permission_denied', json_encode($list($b)));

$t->record('replace the file', in_array($t->davPut($a, $name, 'another synthetic text')['code'], [200, 204], true), 'WebDAV');
$t->record('the change is detected', $list($a)['requests'][0]['changed'] === true, json_encode($list($a)));
$t->record('the request can be forgotten', $as($a, fn() => $service->forget($space, $first['id'])) === $first && $list($a)['requests'] === [], 'removed');
$t->record('a changed file cannot start a request', $as($a, fn() => $service->start($space, $evidence)) === 'signature_file_unavailable', 'refused');

// Abandoned by a member who left before LibreSign answered.
[, , $abandoned] = $link($a, 'abandoned');
$row = $as($a, fn() => $service->start($space, $abandoned));
$as($a, fn() => $db->executeStatement('UPDATE *PREFIX*lfk_signatures SET created_by = ?, created_at = created_at - 60 WHERE id = ?', ['gone-' . $tag, $row['id']]));
$t->record('a recent reservation of another person holds', $as($a, fn() => $service->start($space, $abandoned)) === 'signature_already_requested', 'refused');
$as($a, fn() => $db->executeStatement('UPDATE *PREFIX*lfk_signatures SET created_at = created_at - 600 WHERE id = ?', [$row['id']]));
$t->record('an old one is taken over', $as($a, fn() => $service->start($space, $abandoned)) === $row && $list($a)['requests'][0]['mine'] === true, 'taken over');
$t->check('forget it over HTTP', $a, 'DELETE', $base . '/signatures/' . $row['id'], null, 200);
$t->check('a second time there is nothing', $a, 'DELETE', $base . '/signatures/' . $row['id'], null, 404);
$t->finish();
