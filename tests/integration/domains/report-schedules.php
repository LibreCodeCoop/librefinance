<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;
use OCA\LibreFinance\Service\ReportScheduleService;
use OCP\Mail\IEMailTemplate;
use OCP\Mail\IMailer;
use OCP\Mail\IMessage;

// Weekly and monthly delivery of saved reports, with a mailer that keeps the messages.
$t = new TestHarness();
[$a, $b] = ['lfmaintestA', 'lfmaintestB'];
$server = \OC::$server;
$db = $server->get(\OCP\IDBConnection::class);
$users = $server->get(\OCP\IUserManager::class);
$files = $server->get(\OCP\Files\IRootFolder::class);
$session = $server->get(\OCP\IUserSession::class);

$mailer = new class($server->get(IMailer::class)) implements IMailer {
    /** @var list<array{to:array<mixed>,body:string}> */
    public array $sent = [];
    public bool $fails = false;
    public function __construct(private IMailer $real) {}
    public function createMessage(): IMessage { return $this->real->createMessage(); }
    public function createAttachment($data = null, $filename = null, $contentType = null): \OCP\Mail\IAttachment { return $this->real->createAttachment($data, $filename, $contentType); }
    public function createAttachmentFromPath(string $path, $contentType = null): \OCP\Mail\IAttachment { return $this->real->createAttachmentFromPath($path, $contentType); }
    public function createEMailTemplate(string $emailId, array $data = []): IEMailTemplate { return $this->real->createEMailTemplate($emailId, $data); }
    public function send(IMessage $message): array {
        if ($this->fails) { throw new \RuntimeException('Synthetic mail server failure'); }
        $this->sent[] = ['to' => $message->getTo(), 'body' => $message->getSubject() . "\n" . $message->getPlainBody()];
        return [];
    }
    public function validateMailAddress(string $email): bool { return $this->real->validateMailAddress($email); }
};
$service = new ReportScheduleService($server->get(\OCA\LibreFinance\PublicAPI\FinanceApi::class),
    $server->get(\OCA\LibreFinance\Service\BusinessClock::class), $db, $session, $users, $files, $mailer,
    $server->get(\OCP\IURLGenerator::class), $server->get(\OCP\L10N\IFactory::class), $server->get(\Psr\Log\LoggerInterface::class));
$users->get($a)->setSystemEMailAddress('synthetic-a@example.org');
$users->get($b)->setSystemEMailAddress('synthetic-b@example.org');

$space = (int)$t->check('create an isolated workspace', $a, 'POST', '/spaces',
    ['name' => 'Schedules ' . bin2hex(random_bytes(4)), 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$base = "/spaces/{$space}";
// Not the time zone of the server, which is different in each lab.
$db->executeStatement('UPDATE *PREFIX*lf_spaces SET timezone = ? WHERE id = ?', ['America/Sao_Paulo', $space]);
$path = $base . '/report-schedules';
$t->check('enable reports', $a, 'PUT', $base . '/modules/librefinance_reports', ['enabled' => true], 200);
$accounts = array_column($t->check('list accounts', $a, 'GET', $base . '/accounts', null, 200)['accounts'], 'id', 'code');
$month = (new DateTimeImmutable('first day of last month'))->format('Y-m');
$t->check('post an expense last month', $a, 'POST', $base . '/journals', ['debitId' => (int)$accounts['5000'],
    'creditId' => (int)$accounts['1000'], 'amountMinor' => 123456, 'date' => $month . '-15',
    'memo' => 'Synthetic expense', 'externalKey' => 'schedule-' . bin2hex(random_bytes(6))], 201);
$report = (int)$t->check('save a report', $a, 'POST', $base . '/saved-reports',
    ['name' => 'Result: a/b', 'kind' => 'profit_loss', 'from' => '2020-01-01', 'through' => '2020-01-31'], 201)['id'];
$payload = ['reportId' => $report, 'frequency' => 'monthly', 'channel' => 'email', 'recipients' => [$a, $b]];
$rows = static fn(): array => $t->check('list schedules', $a, 'GET', $path, null, 200)['schedules'];
$lastOf = static function (int $id, string $uid) use ($rows): ?array {
    $schedule = array_values(array_filter($rows(), static fn(array $s): bool => $s['id'] === $id))[0];
    return array_column($schedule['recipients'], 'last', 'uid')[$uid];
};
$makeDue = static function (int $id) use ($db): void {
    $q = $db->getQueryBuilder();
    $q->update('lfr_schedules')->set('next_on', $q->createNamedParameter('2020-01-01'))
        ->where($q->expr()->eq('id', $q->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))->executeStatement();
};

// Who can schedule, and for whom.
$t->check('an outsider cannot list', $b, 'GET', $path, null, 404);
$t->check('an outsider cannot schedule', $b, 'POST', $path, $payload, 404);
$t->check('an outsider cannot be a recipient', $a, 'POST', $path, $payload, 422);
$t->check('an unknown account gets the same answer', $a, 'POST', $path, ['recipients' => ['nobody']] + $payload, 422);
$t->check('add a viewer', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->check('a viewer cannot list', $b, 'GET', $path, null, 403);
$t->check('a viewer cannot schedule', $b, 'POST', $path, $payload, 403);
$t->check('an unknown frequency is refused', $a, 'POST', $path, ['frequency' => 'daily'] + $payload, 422);
$t->check('an unknown channel is refused', $a, 'POST', $path, ['channel' => 'fax'] + $payload, 422);
$t->check('a report of nowhere is refused', $a, 'POST', $path, ['reportId' => 2147483000] + $payload, 404);

$mail = $t->check('schedule an e-mail', $a, 'POST', $path, $payload, 201);
$file = $t->check('schedule a file for oneself', $a, 'POST', $path, ['channel' => 'files', 'recipients' => [$b]] + $payload, 201);
$t->record('a file never goes into the files of another person', array_column($file['recipients'], 'uid') === [$a], 'local assertion', []);
$service->runDue();
$t->record('nothing is sent before the period ends', $mailer->sent === [] && $lastOf($mail['id'], $a) === null, 'local assertion', []);

$makeDue($mail['id']);
$makeDue($file['id']);
$service->runDue();
$t->record('each member receives one e-mail', count($mailer->sent) === 2, 'local assertion', []);
$body = $mailer->sent[0]['body'] ?? '';
$from = $month . '-01';
$through = (new DateTimeImmutable($from))->format('Y-m-t');
$t->record('it has the period, the time zone and a link', str_contains($body, $from) && str_contains($body, $through)
    && str_contains($body, 'America/Sao_Paulo') && str_contains($body, 'report=' . $report), 'local assertion', ['body' => $body]);
$t->record('it has no amounts', preg_match('/1[.,]?234[.,]56|123456/', $body) === 0, 'local assertion', []);
$t->record('the schedule moves to the next month', $rows()[0]['nextOn'] === (new DateTimeImmutable('first day of next month'))->format('Y-m-d'),
    'local assertion', []);

$folder = $files->getUserFolder($a)->get('LibreFinance/Reports');
$name = "Result- a-b {$from} {$through} ({$file['id']}).csv";
$content = $folder->nodeExists($name) ? $folder->get($name)->getContent() : '';
$t->record('the file has the period, the time zone and exact amounts', str_contains($content, $from)
    && str_contains($content, 'America/Sao_Paulo') && str_contains($content, ',1234.56,BRL')
    && str_contains($content, ',-1234.56,BRL'), 'local assertion', ['content' => $content]);

$makeDue($mail['id']);
$service->runDue();
$t->record('running the same period again sends nothing', count($mailer->sent) === 2, 'local assertion', []);

// A failure is visible and an e-mail is not tried again.
$weekly = $t->check('schedule a weekly e-mail', $a, 'POST', $path, ['frequency' => 'weekly'] + $payload, 201);
$mailer->fails = true;
$makeDue($weekly['id']);
$service->runDue();
$mailer->fails = false;
$t->record('a failed e-mail is visible', ($lastOf($weekly['id'], $a)['status'] ?? '') === 'failed'
    && $lastOf($weekly['id'], $a)['error'] === 'report_mail_not_sent', 'local assertion', []);
$makeDue($weekly['id']);
$service->runDue();
$t->record('and never sent twice', count($mailer->sent) === 2, 'local assertion', []);

// An interrupted delivery is not repeated either.
$clear = static function (int $id) use ($db): void {
    $q = $db->getQueryBuilder();
    $q->delete('lfr_deliveries')->where($q->expr()->eq('schedule_id', $q->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))->executeStatement();
};
$set = static function (int $id, string $status) use ($db): void {
    $q = $db->getQueryBuilder();
    $q->update('lfr_deliveries')->set('status', $q->createNamedParameter($status))
        ->where($q->expr()->eq('schedule_id', $q->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))->executeStatement();
};
$set($weekly['id'], 'sending');
$makeDue($weekly['id']);
$service->runDue();
$t->record('an interrupted delivery is not repeated', count($mailer->sent) === 2, 'local assertion', []);

// A person without an address, and lost access.
$users->get($b)->setSystemEMailAddress('');
$clear($weekly['id']);
$makeDue($weekly['id']);
$service->runDue();
$t->record('a person without an e-mail address is reported', count($mailer->sent) === 3
    && $lastOf($weekly['id'], $b)['error'] === 'recipient_without_email', 'local assertion', []);
$users->get($b)->setSystemEMailAddress('synthetic-b@example.org');
$t->check('remove the viewer', $a, 'DELETE', $base . '/members/' . $b, null, 200);
$clear($weekly['id']);
$makeDue($weekly['id']);
$service->runDue();
$t->record('who lost access receives nothing', count($mailer->sent) === 4
    && $lastOf($weekly['id'], $b)['status'] === 'skipped' && $lastOf($weekly['id'], $b)['error'] === 'space_not_found', 'local assertion', []);

// The person who scheduled it loses the right to manage reports.
$t->check('add a manager', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'manager'], 200);
$own = $t->check('the manager schedules for the owner', $b, 'POST', $path, ['recipients' => [$a]] + $payload, 201);
$t->check('the manager becomes a viewer', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$makeDue($own['id']);
$service->runDue();
$stopped = array_column($rows(), 'stoppedReason', 'id');
$t->record('the schedule stops and nothing is sent', count($mailer->sent) === 4 && $stopped[$own['id']] === 'permission_denied',
    'local assertion', $stopped);

$t->check('archive the report', $a, 'DELETE', $base . '/saved-reports/' . $report, null, 200);
$makeDue($mail['id']);
$service->runDue();
$t->record('an archived report stops its schedules', array_column($rows(), 'stoppedReason', 'id')[$mail['id']] === 'saved_report_not_found',
    'local assertion', []);
$t->record('the session of the caller is restored', $session->getUser() === null, 'local assertion', []);

foreach ([$mail, $file, $weekly, $own] as $schedule) {
    $t->check('remove a schedule', $a, 'DELETE', $path . '/' . $schedule['id'], null, 200);
}
$t->check('removing it again is not found', $a, 'DELETE', $path . '/' . $mail['id'], null, 404);
$folder->get($name)->delete();
$t->check('archive the workspace', $a, 'POST', $base . '/archive', null, 200);
$t->finish();
