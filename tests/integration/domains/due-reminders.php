<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;
use OCA\LibreFinance\Service\BusinessClock;
use OCA\LibreFinance\Service\DueReminderService;
use OCA\LibreFinance\Service\DueReminderSettings;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Notification\AlreadyProcessedException;
use OCP\Notification\IApp;
use OCP\Notification\IManager;
use OCP\Notification\INotification;

/**
 * Stands in for the notifications app, which the server source used in CI does
 * not include. Keeps what Nextcloud delivers and matches it the way that app does.
 */
final class SyntheticNotifications implements IApp {
    /** @var list<INotification> */
    public static array $stored = [];

    public function notify(INotification $notification): void {
        self::$stored[] = clone $notification;
    }

    public function markProcessed(INotification $notification): void {
        self::$stored = array_values(array_filter(self::$stored,
            static fn(INotification $n): bool => !self::matches($n, $notification)));
    }

    public function getCount(INotification $notification): int {
        return count(array_filter(self::$stored, static fn(INotification $n): bool => self::matches($n, $notification)));
    }

    private static function matches(INotification $n, INotification $filter): bool {
        foreach (['getApp', 'getUser', 'getObjectType', 'getObjectId', 'getSubject'] as $get) {
            if ($filter->$get() !== '' && $filter->$get() !== $n->$get()) {
                return false;
            }
        }
        return true;
    }
}

$server = \OC::$server;
$server->get(\OCP\App\IAppManager::class)->loadApp('librefinance');
$manager = $server->get(IManager::class);
$manager->registerApp(SyntheticNotifications::class);
if (($argv[1] ?? '') === 'worker') {
    // One of two background runs started together (see the end of this file).
    while (microtime(true) < (float)$argv[2]) {
        usleep(200);
    }
    echo $server->get(DueReminderService::class)->run();
    exit(0);
}
$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$app = 'librefinance_obligations';
$tag = bin2hex(random_bytes(6));
$db = $server->get(\OCP\IDBConnection::class);
// An interrupted earlier run may have left reminders on for the synthetic people.
$q = $db->getQueryBuilder();
$q->update('lf_due_reminders')->set('notifications', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT))
    ->where($q->expr()->in('uid', $q->createNamedParameter([$a, $b], IQueryBuilder::PARAM_STR_ARRAY)))->executeStatement();
$spaceId = (int)$t->check('create space for due reminders', $a, 'POST', '/spaces',
    ['name' => 'Synthetic reminders ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$base = '/spaces/' . $spaceId;
// A zone where it is between 11:00 and 13:00 now, so the sending hour never depends on when the test runs.
$offset = 12 - (int)gmdate('G');
$t->check('use a zone where it is midday', $a, 'PUT', $base . '/timezone',
    ['timezone' => $offset === 0 ? 'Etc/GMT' : sprintf('Etc/GMT%+d', -$offset)], 200);
$clock = $server->get(BusinessClock::class);
$clock->forget();
$today = $clock->today($spaceId);
$day = static fn(int $n): string => (new DateTimeImmutable($today))->modify(sprintf('%+d days', $n))->format('Y-m-d');
$title = static function (string $name, string $kind, int $due, int $amount = 10000) use ($t, $a, $app, $base, $tag, $day): int {
    return (int)$t->checkModule('open title ' . $name, $a, $app, 'POST', $base . '/obligations', ['kind' => $kind,
        'description' => 'Synthetic ' . $name . ' ' . $tag, 'amountMinor' => $amount, 'issuedOn' => $day(min(0, $due)),
        'dueOn' => $day($due), 'reference' => 'DR-' . strtoupper($name) . '-' . $tag], 201)['id'];
};
$choose = static fn(array $choice, string $user = 'lfmaintestA', int $status = 200): array => $t->check(
    'save reminders ' . json_encode($choice), $user, 'PUT', $base . '/due-reminders', $choice, $status);
$run = static fn(): int => $server->get(DueReminderService::class)->run();
// due date => what the person sees; reading also drops notifications with nothing left to say.
$shown = static function (string $user) use ($server, $manager, $spaceId): array {
    $session = $server->get(\OCP\IUserSession::class);
    $session->setUser($server->get(\OCP\IUserManager::class)->get($user));
    $out = [];
    try {
        foreach (SyntheticNotifications::$stored as $n) {
            if ($n->getUser() !== $user || !str_starts_with($n->getObjectId(), $spaceId . '-')) {
                continue;
            }
            try {
                $n = $manager->prepare(clone $n, 'en');
            } catch (AlreadyProcessedException) {
                continue;
            }
            $out[substr($n->getObjectId(), strlen($spaceId . '-'))][] = ['subject' => $n->getParsedSubject(),
                'message' => $n->getParsedMessage(), 'link' => $n->getLink()];
        }
    } finally {
        $session->setUser(null);
    }
    return $out;
};
// Delivered notifications of a day, without rendering them.
$stored = static fn(string $dueOn): int => count(array_filter(SyntheticNotifications::$stored,
    static fn(INotification $n): bool => $n->getUser() === $a && $n->getObjectId() === $spaceId . '-' . $dueOn));
// Move the due date the way an edited document does, straight in the synthetic row.
$move = static function (int $id, int $due) use ($db, $day): void {
    $q = $db->getQueryBuilder();
    $q->update('lfob_obligations')->set('due_on', $q->createNamedParameter($day($due)))
        ->where($q->expr()->eq('id', $q->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
};

$rent = $title('rent', 'payable', 2, 123456);
$fee = $title('fee', 'receivable', 2);
$tax = $title('tax', 'payable', 0);
$title('far', 'payable', 9);
$title('old', 'payable', -3);
$gone = $title('gone', 'payable', 2);
$t->checkModule('cancel one title', $a, $app, 'POST', $base . '/obligations/' . $gone . '/cancel', null, 200);

$t->check('reminders are off by default', $a, 'GET', '/due-reminders', null, 200, static function (array $v) use ($spaceId): bool {
    $r = array_column($v['reminders'], null, 'spaceId')[$spaceId] ?? null;
    return $r !== null && !$r['notifications'] && !$r['calendarAlarms'] && !$r['showDetails'];
});
$run();
$t->record('nothing is sent while off', $shown($a) === [], 'local assertion', []);

$choose(['notifications' => true], $b, 404);
$choose(['notifications' => true, 'kinds' => 'all'], $a, 422);
$choose(['notifications' => true, 'daysBefore' => 31], $a, 422);
$choose(['notifications' => true, 'daysBefore' => 3]);
$sent = $run();
$s = $shown($a);
$soon = $s[$day(2)][0] ?? [];
$t->record('one notification per day: two days ahead and today', $sent === 2 && count($s) === 2
    && count($s[$day(2)] ?? []) === 1 && count($s[$today] ?? []) === 1, 'local assertion', ['sent' => $sent, 'shown' => array_keys($s)]);
$text = ($soon['subject'] ?? '') . ' ' . ($soon['message'] ?? '');
$t->record('the notification counts the open titles only', str_starts_with($soon['subject'] ?? '', '2 '), 'local assertion', ['text' => $text]);
$t->record('no name, amount or workspace by default', $text !== ' ' && !str_contains($text, 'Synthetic')
    && !str_contains($text, '234') && !str_contains($text, $tag), 'local assertion', ['text' => $text]);
$t->record('the link opens the list of that day', str_contains($soon['link'] ?? '', 'spaceId=' . $spaceId)
    && str_contains($soon['link'], 'view=finance') && str_contains($soon['link'], 'from=' . $day(2))
    && str_contains($soon['link'], 'through=' . $day(2)) && !str_contains($soon['link'], 'direction='),
    'local assertion', ['link' => $soon['link'] ?? null]);
$t->record('a title already overdue when turned on is not announced', !isset($s[$day(-3)]), 'local assertion', []);
$t->record('another person gets nothing', $shown($b) === [], 'local assertion', []);
$t->record('running again sends nothing', $run() === 0 && count($shown($a)[$day(2)]) === 1, 'local assertion', []);

$choose(['notifications' => true, 'daysBefore' => 3, 'showDetails' => true]);
$t->checkModule('pay part of the rent', $a, $app, 'POST', $base . '/obligations/' . $rent . '/settlements',
    ['amountMinor' => 23456, 'paidOn' => $today, 'operationKey' => 'dr-part-' . $tag], 201);
$soon = $shown($a)[$day(2)][0] ?? [];
$t->record('with details, a partly paid title shows the open amount', str_contains($soon['message'] ?? '', 'Synthetic rent ' . $tag)
    && str_contains($soon['message'], 'BRL 1000,00') && !str_contains($soon['message'], '1234,56'), 'local assertion', ['message' => $soon['message'] ?? null]);
$choose(['notifications' => true, 'daysBefore' => 3]);

$t->checkModule('pay the tax', $a, $app, 'POST', $base . '/obligations/' . $tax . '/settlements',
    ['amountMinor' => 10000, 'paidOn' => $today, 'operationKey' => 'dr-full-' . $tag], 201);
$t->record('the paid title still has a stored notification', $stored($today) === 1, 'local assertion', []);
$run();
$t->record('the job removes the notification of a paid title', $stored($today) === 0, 'local assertion', []);

$move($fee, 3);
$t->record('a changed due date leaves the old day', str_starts_with($shown($a)[$day(2)][0]['subject'] ?? '', '1 ')
    && str_contains($shown($a)[$day(2)][0]['link'], 'direction=out'), 'local assertion', []);
$t->record('and is announced for the new one', $run() === 1 && count($shown($a)[$day(3)] ?? []) === 1, 'local assertion', []);
$move($fee, 2);
$t->record('moving it back does not repeat the first reminder', $run() === 0 && !isset($shown($a)[$day(3)])
    && str_starts_with($shown($a)[$day(2)][0]['subject'], '2 '), 'local assertion', []);
$title('added', 'payable', 2);
$t->record('a title added later is announced, replacing the notification of the day', $run() === 1
    && $stored($day(2)) === 1 && str_starts_with($shown($a)[$day(2)][0]['subject'], '3 '), 'local assertion', []);

// The same service with another "now": the same title before, on and after its due date.
$at = static function (int $timestamp) use ($server, $db): DueReminderService {
    $time = new class($timestamp) extends \OC\AppFramework\Utility\TimeFactory {
        public function __construct(private int $at) {
            parent::__construct();
        }
        public function getTime(): int {
            return $this->at;
        }
    };
    $clock = new BusinessClock($time, $server->get(\OCP\IDateTimeZone::class), $db, $server->get(\OCP\IConfig::class));
    $access = $server->get(\OCA\LibreFinance\Service\AccessService::class);
    $finance = $server->get(\OCA\LibreFinance\PublicAPI\FinanceApi::class);
    return new DueReminderService(new DueReminderSettings($access, $finance, $clock, $db), $finance, $clock, $db,
        $server->get(\OCP\IUserManager::class), $server->get(\OCP\IUserSession::class),
        $server->get(\OCP\Notification\IManager::class), $server->get(\Psr\Log\LoggerInterface::class));
};
$local = static fn(int $days, string $hour): int => (new DateTimeImmutable($day($days) . ' ' . $hour, $clock->timeZone($spaceId)))->getTimestamp();
$t->record('nothing is sent before 8:00 in the workspace', $at($local(2, '07:59'))->run() === 0, 'local assertion', []);
$t->record('on the due date the titles are announced once more', $at($local(2, '08:00'))->run() === 1
    && $at($local(2, '23:59'))->run() === 0 && $stored($day(2)) === 1, 'local assertion', []);
$t->record('the day after, in the workspace zone, they are overdue', $at($local(3, '08:00'))->run() === 1
    && $at($local(4, '12:00'))->run() === 0 && $stored($day(2)) === 1, 'local assertion', []);
$t->record('a job that comes too late does not announce old news', $at($local(40, '12:00'))->run() === 0, 'local assertion', []);

$choose(['notifications' => true, 'kinds' => 'receivable', 'daysBefore' => 3]);
$t->record('only receivables are counted when chosen', str_starts_with($shown($a)[$day(2)][0]['subject'] ?? '', '1 '), 'local assertion', []);
$choose(['notifications' => false]);
$q = $db->getQueryBuilder();
$q->select($q->func()->count('*'))->from('lf_due_reminder_log')->where($q->expr()->eq('uid', $q->createNamedParameter($a)))
    ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
    ->andWhere($q->expr()->eq('cleared', $q->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
$t->record('turning off removes the pending notifications at once', (int)$q->executeQuery()->fetchOne() === 0
    && $shown($a) === [] && $stored($day(2)) === 0 && $run() === 0, 'local assertion', []);

// Access is checked when sending and when showing, not only when saving.
$t->check('give another person read access', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$choose(['notifications' => true, 'daysBefore' => 3], $b);
$t->record('a reader gets their own reminder', $run() === 1 && isset($shown($b)[$day(2)]), 'local assertion', []);
$revoke = static function () use ($db, $spaceId, $b): void {
    $q = $db->getQueryBuilder();
    $q->delete('lf_members')->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
        ->andWhere($q->expr()->eq('uid', $q->createNamedParameter($b)))->executeStatement();
};
$revoke();
$title('secret', 'payable', 1);
$t->record('after losing access the person sees nothing', $shown($b) === [], 'local assertion', []);
$t->record('and nothing new is sent', $run() === 0 && $shown($b) === [], 'local assertion', []);
$q = $db->getQueryBuilder();
$q->select($q->func()->count('*'))->from('lf_due_reminder_log')->where($q->expr()->eq('uid', $q->createNamedParameter($b)))
    ->andWhere($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
    ->andWhere($q->expr()->eq('due_on', $q->createNamedParameter($day(1))));
$t->record('the reminder of a person without access is not even claimed', (int)$q->executeQuery()->fetchOne() === 0, 'local assertion', []);

// A day with very many titles is announced once as a whole.
$db->beginTransaction();
for ($i = 0; $i <= DueReminderService::MAX_TITLES; $i++) {
    $q = $db->getQueryBuilder();
    $row = ['space_id' => $spaceId, 'kind' => 'payable', 'description' => 'Synthetic bulk', 'reference' => 'DR-BULK-' . $i . '-' . $tag,
        'amount_minor' => 100, 'paid_minor' => 0, 'currency' => 'BRL', 'issued_on' => $today, 'due_on' => $day(5),
        'status' => 'open', 'version' => 0, 'created_by' => $a, 'created_at' => time()];
    $q->insert('lfob_obligations')->values(array_map(static fn(mixed $v): object => $q->createNamedParameter($v), $row))->executeStatement();
}
$db->commit();
$choose(['notifications' => true, 'daysBefore' => 5]);
$run();
$t->record('a day with many titles is one notification', $stored($day(5)) === 1
    && str_starts_with($shown($a)[$day(5)][0]['subject'] ?? '', (DueReminderService::MAX_TITLES + 1) . ' '), 'local assertion', []);
$t->record('and is not announced again', $run() === 0, 'local assertion', []);

$q = $db->getQueryBuilder();
$q->delete('lfob_obligations')->where($q->expr()->eq('space_id', $q->createNamedParameter($spaceId, IQueryBuilder::PARAM_INT)))
    ->andWhere($q->expr()->eq('description', $q->createNamedParameter('Synthetic bulk')))->executeStatement();

// Two background runs at the same moment.
$title('race', 'payable', 4);
$start = (string)(microtime(true) + 3);
$workers = [];
foreach ([1, 2] as $i) {
    $workers[] = proc_open([PHP_BINARY, __FILE__, 'worker', $start], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
}
$totals = [];
foreach ([1, 2] as $i) {
    $totals[] = trim((string)stream_get_contents($pipes[$i][1]));
    proc_close($workers[$i - 1]);
}
sort($totals);
$t->record('two runs at the same time send it once', $totals === ['0', '1'], 'local assertion', ['sent' => $totals]);

// Calendar alarms: a separate choice, only on open titles, and understood by Nextcloud's own reminders.
$choose(['notifications' => false, 'calendarAlarms' => false, 'daysBefore' => 3]);
$t->check('copy the dates into a new calendar', $a, 'PUT', $base . '/calendar-feed', ['mode' => 'copy', 'calendarId' => 0], 200);
$object = 'librefinance-' . $spaceId . '/librefinance-' . $spaceId . '-title-' . $rent . '.ics';
$r = $t->calDav($a, 'GET', $object);
$t->record('no alarm without the choice', $r['code'] === 200 && !str_contains($r['body'], 'VALARM'), 'HTTP ' . $r['code'], []);
$alarms = static function (int $id) use ($db, $spaceId): array {
    $q = $db->getQueryBuilder();
    $q->select('notification_date')->from('calendar_reminders')
        ->where($q->expr()->eq('uid', $q->createNamedParameter('librefinance-' . $spaceId . '-title-' . $id . '@librefinance')))
        ->orderBy('notification_date', 'ASC');
    return array_map('intval', $q->executeQuery()->fetchFirstColumn());
};
$far = $title('alarm', 'payable', 20);
$choose(['notifications' => false, 'calendarAlarms' => true, 'daysBefore' => 3]);
$r = $t->calDav($a, 'GET', dirname($object) . '/librefinance-' . $spaceId . '-title-' . $far . '.ics');
$t->record('the event has both alarms at once', substr_count($r['body'], 'BEGIN:VALARM') === 2
    && str_contains($r['body'], 'TRIGGER:-P2DT15H') && str_contains($r['body'], 'TRIGGER:PT9H'), 'HTTP ' . $r['code'], []);
$dates = $alarms($far);
$t->record('Nextcloud schedules them three days apart', count($dates) === 2 && $dates[1] - $dates[0] === 3 * 86400,
    'local assertion', ['dates' => $dates]);
$t->record('alarms do not turn notifications on', $run() === 0 && $shown($a) === [], 'local assertion', []);
$choose(['notifications' => false, 'calendarAlarms' => true, 'kinds' => 'receivable', 'daysBefore' => 3]);
$t->record('alarms follow the chosen kind', $alarms($far) === [], 'local assertion', []);
$choose(['notifications' => false, 'calendarAlarms' => false]);
$t->check('turn the calendar copy off', $a, 'PUT', $base . '/calendar-feed', ['mode' => 'off'], 200);
$t->finish();
