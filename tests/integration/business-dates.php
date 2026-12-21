<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

use LibreFinance\Tests\Integration\TestHarness;
use OCA\LibreFinance\Service\BusinessClock;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;

// Space calendar (docs/DATES.md): business dates follow the space's time zone,
// then the owner's Nextcloud time zone, then the instance default. Runs inside
// the basic suite (journal-reversal.php), which owns the harness.
if (!(($t ?? null) instanceof TestHarness)) {
    throw new RuntimeException('Business date checks must run through the basic integration suite');
}

$bdOwner = 'lfmaintestA';
$bdTag = bin2hex(random_bytes(6));
$bdConfig = \OC::$server->get(IConfig::class);
$bdClock = \OC::$server->get(BusinessClock::class);
$bdPrevious = $bdConfig->getUserValue($bdOwner, 'core', 'timezone', '');
$bdConfig->setUserValue($bdOwner, 'core', 'timezone', 'America/Sao_Paulo');
try {
    $bdSpace = $t->check('create isolated business-date workspace', $bdOwner, 'POST', '/spaces',
        ['kind' => 'organization', 'currency' => 'BRL', 'name' => 'Synthetic business dates ' . $bdTag], 201);
    $bdId = (int)$bdSpace['id'];
    $bdBase = '/spaces/' . $bdId;
    $bdFind = static fn(array $v): ?array => array_values(array_filter($v['spaces'] ?? [],
        static fn(array $s): bool => (int)$s['id'] === $bdId))[0] ?? null;
    $bdClock->forget();
    $t->check('a space without its own zone follows its owner\'s Nextcloud time zone', $bdOwner, 'GET', '/spaces', null, 200,
        static fn(array $v): bool => ($s = $bdFind($v)) !== null && $s['timezone'] === 'America/Sao_Paulo'
            && $s['timezoneSource'] === 'owner' && $s['timezoneSetting'] === null);
    $t->check('an unknown time zone is refused', $bdOwner, 'PUT', $bdBase . '/timezone', ['timezone' => 'Mars/Olympus'], 422,
        static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_timezone');
    $t->check('the owner sets the space time zone', $bdOwner, 'PUT', $bdBase . '/timezone', ['timezone' => 'Pacific/Kiritimati'], 200,
        static fn(array $v): bool => $v['timezone'] === 'Pacific/Kiritimati' && $v['timezoneSource'] === 'space'
            && $v['timezoneSetting'] === 'Pacific/Kiritimati');
    $bdClock->forget();
    $t->check('the space list shows the space time zone', $bdOwner, 'GET', '/spaces', null, 200,
        static fn(array $v): bool => ($s = $bdFind($v)) !== null && $s['timezone'] === 'Pacific/Kiritimati'
            && $s['timezoneSource'] === 'space');
    $bdZone = new DateTimeZone('Pacific/Kiritimati');
    $t->record('today is counted in the space calendar, not the server UTC day',
        $bdClock->today($bdId) === BusinessClock::dateIn(time(), $bdZone)
        && $bdClock->dateOf(1797730200, $bdId) === '2026-12-20', 'business-dates', ['today' => $bdClock->today($bdId)]);

    // A reversal is dated today in the space calendar (UTC+14 here), whatever the server's day.
    $bdAccounts = $t->check('read business-date accounts', $bdOwner, 'GET', $bdBase . '/accounts', null, 200);
    $bdByCode = array_column($bdAccounts['accounts'], 'id', 'code');
    $bdUtcToday = gmdate('Y-m-d', time());
    $bdJournal = $t->check('post a journal to reverse in the space calendar', $bdOwner, 'POST', $bdBase . '/journals', [
        'debitId' => (int)$bdByCode['5000'], 'creditId' => (int)$bdByCode['1000'], 'amountMinor' => 4242,
        'date' => $bdUtcToday, 'memo' => 'Synthetic business-date reversal', 'externalKey' => 'bd-' . $bdTag,
    ], 201);
    $bdReversal = $t->check('reverse it', $bdOwner, 'POST', $bdBase . '/journals/' . (int)$bdJournal['id'] . '/reverse', null, 200);
    $bdDb = \OC::$server->get(IDBConnection::class);
    $bdQ = $bdDb->getQueryBuilder();
    $bdQ->select('effective_on')->from('lf_journals')
        ->where($bdQ->expr()->eq('id', $bdQ->createNamedParameter((int)$bdReversal['id'], IQueryBuilder::PARAM_INT)));
    $bdOn = (string)$bdQ->executeQuery()->fetchOne();
    $t->record('the reversal is dated today in the space calendar', $bdOn === $bdClock->today($bdId),
        'business-dates', ['effective_on' => $bdOn, 'spaceToday' => $bdClock->today($bdId), 'utcToday' => $bdUtcToday]);

    $t->check('the owner clears the space time zone', $bdOwner, 'PUT', $bdBase . '/timezone', ['timezone' => null], 200,
        static fn(array $v): bool => $v['timezone'] === 'America/Sao_Paulo' && $v['timezoneSource'] === 'owner'
            && $v['timezoneSetting'] === null);
    $bdConfig->deleteUserValue($bdOwner, 'core', 'timezone');
    $bdClock->forget();
    $bdDefault = \OC::$server->get(\OCP\IDateTimeZone::class)->getDefaultTimeZone()->getName();
    $t->record('without space or owner zone the instance default applies',
        $bdClock->timeZone($bdId)->getName() === $bdDefault && $bdClock->timeZoneSource($bdId) === 'instance',
        'business-dates', ['zone' => $bdClock->timeZone($bdId)->getName(), 'default' => $bdDefault]);
} finally {
    if ($bdPrevious === '') {
        $bdConfig->deleteUserValue($bdOwner, 'core', 'timezone');
    } else {
        $bdConfig->setUserValue($bdOwner, 'core', 'timezone', $bdPrevious);
    }
    $bdClock->forget();
}
