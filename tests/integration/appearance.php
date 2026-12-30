<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__, 4) . '/lib/base.php';
require_once __DIR__ . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

// Each user's own theme: saved on the server, never read or changed by another user.
$t = new TestHarness();
[$a, $b] = ['lfmaintestA', 'lfmaintestB'];
$theme = static fn(array $r): string => (string)($r['theme'] ?? '');

foreach ([$a, $b] as $uid) {
    $t->check('clean start', $uid, 'PUT', '/appearance', ['theme' => 'nextcloud'], 200);
}
$r = $t->check('nothing chosen follows Nextcloud', $a, 'GET', '/appearance', null, 200);
$t->record('the default is Nextcloud, not enforced', $theme($r) === 'nextcloud' && $r['enforced'] === false, 'local assertion', $r);
$t->check('a user chooses dark', $a, 'PUT', '/appearance', ['theme' => 'dark'], 200);
$t->record('the choice is kept on the server', $theme($t->check('read again', $a, 'GET', '/appearance', null, 200)) === 'dark', 'local assertion', []);
$t->record('another user is not affected', $theme($t->check('read as another user', $b, 'GET', '/appearance', null, 200)) === 'nextcloud', 'local assertion', []);
$t->check('an unknown theme is refused', $a, 'PUT', '/appearance', ['theme' => 'dark" onload="x'], 422);
$t->record('a refused theme changes nothing', $theme($t->check('read after refusal', $a, 'GET', '/appearance', null, 200)) === 'dark', 'local assertion', []);
$config = \OC::$server->get(\OCP\IConfig::class);
$t->record('the Nextcloud theme is untouched', $config->getUserValue($a, 'theming', 'enabled-themes', 'none') === 'none'
    || !str_contains($config->getUserValue($a, 'theming', 'enabled-themes'), 'dark'), 'local assertion', []);
$t->check('back to Nextcloud', $a, 'PUT', '/appearance', ['theme' => 'nextcloud'], 200);
// The configuration of this process still has the values of the first read: ask the database.
$q = \OC::$server->get(\OCP\IDBConnection::class)->getQueryBuilder();
$q->select('configvalue')->from('preferences')->where($q->expr()->eq('userid', $q->createNamedParameter($a)))
    ->andWhere($q->expr()->eq('appid', $q->createNamedParameter('librefinance')))->andWhere($q->expr()->eq('configkey', $q->createNamedParameter('theme')));
$t->record('nothing stays stored', $q->executeQuery()->fetchOne() === false, 'local assertion', []);
$t->finish();
