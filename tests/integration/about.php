<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__, 4) . '/lib/base.php';
require_once __DIR__ . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;
use OCA\LibreFinance\Service\AboutService;

// The "About and help" page: every user reads it, only instance administrators change the support contact.
$t = new TestHarness();
$a = 'lfmaintestA';
$contact = ['name' => 'Synthetic help desk', 'url' => 'https://help.example.org', 'email' => 'help@example.org',
    'phone' => '', 'notes' => 'Weekdays'];
$appConfig = \OC::$server->get(\OCP\IAppConfig::class);
$users = \OC::$server->get(\OCP\IUserManager::class);
$groups = \OC::$server->get(\OCP\IGroupManager::class);
$session = \OC::$server->get(\OCP\IUserSession::class);
$original = $appConfig->getValueArray('librefinance', 'support_contact');
$appConfig->deleteKey('librefinance', 'support_contact');

$keys = ['version', 'nextcloudVersion', 'phpVersion', 'database', 'administrator', 'extensions', 'support', 'paidServices'];
$t->check('any user reads the versions, without server internals', $a, 'GET', '/about', null, 200,
    static fn(array $v): bool => array_keys($v) === $keys && $v['version'] !== '' && $v['nextcloudVersion'] !== ''
        && $v['phpVersion'] === null && $v['database'] === null && $v['administrator'] === false && $v['support'] === null);
$t->check('a user cannot set the support contact', $a, 'PUT', '/about/support', $contact, 403);

// The name of the administrator is different in each lab.
$admin = array_values($groups->get('admin')?->getUsers() ?? [])[0] ?? null;
$t->record('the lab has an administrator', $admin !== null, 'local assertion', []);
$service = \OC::$server->get(AboutService::class);
$session->setUser($users->get($a));
$denied = '';
try {
    $service->saveSupport($contact);
} catch (DomainException $e) {
    $denied = $e->getMessage();
}
$t->record('the service refuses a user too', $denied === 'permission_denied', $denied, []);
$session->setUser($admin);
$t->record('an administrator sets the contact', $service->saveSupport($contact) === $contact, 'local assertion', []);
$own = $service->about();
$t->record('an administrator also reads PHP and the kind of database', $own['administrator'] === true
    && $own['phpVersion'] === PHP_VERSION && $own['database'] !== '', 'local assertion', $own);
// Another PHP process may keep the app configuration in its local cache for a few seconds.
for ($try = 0; $try < 10 && ($t->request($a, 'GET', '/about')['body']['support'] ?? null) === null; $try++) {
    sleep(1);
}
$t->check('every user reads the contact', $a, 'GET', '/about', null, 200,
    static fn(array $v): bool => $v['support'] === $contact);
$t->record('empty fields remove the contact', $service->saveSupport([]) === null && $service->support() === null, 'local assertion', []);
$session->setUser(null);
$original === [] ? $appConfig->deleteKey('librefinance', 'support_contact')
    : $appConfig->setValueArray('librefinance', 'support_contact', $original);
$t->finish();
