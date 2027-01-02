<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;
use OCA\LibreFinance\Service\MessageGateway;
use OCA\LibreFinance\Service\MessageService;
use OCP\DB\QueryBuilder\IQueryBuilder;

// Reminders in a messaging app, with a gateway that keeps the messages. No message leaves the server.
final class SyntheticService {
    /** @var list<array{channel:string,address:string,text:string,extra:array<string,mixed>}> */
    public array $sent = [];
    public bool $fails = false;
    /** @var list<string> */
    public array $configured = ['signal', 'whatsappbusiness'];
    public function isGatewayComplete(string $channel): bool { return in_array($channel, $this->configured, true); }
    /** @param array<string,mixed> $extra */
    public function send(string $channel, string $address, string $text, array $extra = []): void {
        $this->sent[] = compact('channel', 'address', 'text', 'extra');
        if ($this->fails) { throw new \RuntimeException('Failed for ' . $address . ': ' . $text); }
    }
}
final class SyntheticGateway extends MessageGateway {
    public bool $installed = true;
    public ?SyntheticService $app = null;
    protected function service(): ?object { return $this->installed ? $this->app : null; }
}
/** Keeps what is logged, to prove that addresses and texts are not. */
final class SyntheticLogger extends \Psr\Log\AbstractLogger {
    public string $text = '';
    public function log($level, string|\Stringable $message, array $context = []): void { $this->text .= $message . json_encode($context) . "\n"; }
}

$t = new TestHarness();
[$a, $b] = ['lfmaintestA', 'lfmaintestB'];
$server = \OC::$server;
$db = $server->get(\OCP\IDBConnection::class);
$users = $server->get(\OCP\IUserManager::class);
$session = $server->get(\OCP\IUserSession::class);
$log = new SyntheticLogger();
$gateway = new SyntheticGateway($server->get(\OCP\App\IAppManager::class), $server->get(\Psr\Container\ContainerInterface::class),
    $server->get(\OCA\LibreFinance\AppInfo\Application::class)->getContainer()->get(\OCP\AppFramework\Services\IAppConfig::class), $log);
$gateway->app = $fake = new SyntheticService();
$service = new MessageService($gateway, $server->get(\OCA\LibreFinance\Service\DueReminderService::class),
    $server->get(\OCA\LibreFinance\Service\AccessService::class), $server->get(\OCA\LibreFinance\Service\BusinessClock::class), $db,
    $server->get(\OCP\Security\ICrypto::class), $server->get(\OCP\Security\IHasher::class), $server->get(\OCP\Security\ISecureRandom::class),
    $users, $server->get(\OCP\L10N\IFactory::class), $server->get(\OCP\IURLGenerator::class), $log);
$as = static function (string $uid, callable $work) use ($session, $users): mixed {
    $session->setUser($users->get($uid));
    try { return $work(); } catch (\DomainException $e) { return $e->getMessage(); } finally { $session->setUser(null); }
};
$tag = bin2hex(random_bytes(5));
$space = (int)$t->check('create an isolated workspace', $a, 'POST', '/spaces',
    ['name' => 'Messages Secret ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$base = "/spaces/{$space}";
$t->check('enable payables', $a, 'PUT', $base . '/modules/librefinance_obligations', ['enabled' => true], 200);
$contact = (int)$t->check('create a contact', $a, 'POST', $base . '/contacts', ['name' => 'Synthetic vendor', 'kind' => 'vendor'], 201)['id'];
$today = $server->get(\OCA\LibreFinance\Service\BusinessClock::class)->today($space);
$title = static fn(string $reference): int => (int)$t->checkModule("open title $reference", $a, 'librefinance_obligations', 'POST', $base . '/obligations',
    ['kind' => 'payable', 'description' => 'Synthetic rent', 'amountMinor' => 123456, 'issuedOn' => $today, 'dueOn' => $today,
        'reference' => $reference . '-' . $tag, 'contactId' => $contact], 201)['id'];
// What DueReminderService writes when it notifies a person.
$remind = static function (string $uid, int $title, string $phase = 'today') use ($db, $space, $today): void {
    $q = $db->getQueryBuilder();
    $q->insert('lf_due_reminder_log')->values(['uid' => $q->createNamedParameter($uid), 'space_id' => $q->createNamedParameter($space, IQueryBuilder::PARAM_INT),
        'due_on' => $q->createNamedParameter($today), 'phase' => $q->createNamedParameter($phase),
        'obligation_id' => $q->createNamedParameter($title, IQueryBuilder::PARAM_INT), 'sent_at' => $q->createNamedParameter(time(), IQueryBuilder::PARAM_INT)])->executeStatement();
};
$forgetMessages = static function () use ($db, $space): void {
    $q = $db->getQueryBuilder();
    $q->delete('lfn_log')->where($q->expr()->eq('space_id', $q->createNamedParameter($space, IQueryBuilder::PARAM_INT)))->executeStatement();
};
$service->forgetUser($a);
$service->forgetUser($b);
$run = static function () use ($service, $fake): array {
    $fake->sent = [];
    $service->sendDue();
    return $fake->sent;
};

// Without the gateway app, over HTTP.
$t->check('no channel without the gateway app', $a, 'GET', '/messages/contact', null, 200,
    static fn(array $v): bool => $v['channels'] === [] && $v['contact'] === null);
$t->check('an address cannot be chosen without a channel', $a, 'PUT', '/messages/contact', ['channel' => 'signal', 'address' => '+5511900000000'], 422);
$t->check('a person who is not an administrator cannot read the channels', $a, 'GET', '/admin/messages', null, 403);
$t->check('a person who is not an administrator cannot allow a channel', $a, 'PUT', '/admin/messages', ['channels' => ['sms']], 403);
$t->check('an outsider cannot read the workspace', $b, 'GET', $base . '/messages', null, 404);
$t->check('an outsider cannot turn messages on', $b, 'PUT', $base . '/messages', ['enabled' => true], 404);
$t->check('add a viewer', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->check('a viewer cannot turn messages on', $b, 'PUT', $base . '/messages', ['enabled' => true], 403);
$t->check('messages are off by default', $a, 'GET', $base . '/messages', null, 200, static fn(array $v): bool => $v['enabled'] === false);
$t->check('turn reminders on', $a, 'PUT', $base . '/due-reminders', ['notifications' => true, 'showDetails' => true], 200);
$first = $title('MSG-1');
$remind($a, $first);

try {
    $refused = static function (array $channels, string $template = '', string $language = '') use ($gateway): string {
        try { $gateway->save($channels, $template, $language); return ''; } catch (\DomainException $e) { return $e->getMessage(); }
    };
    $gateway->save([], '', '');
    $t->record('no channel is allowed by default', $as($a, fn() => $service->mine())['channels'] === [], 'channels');
    $t->record('an unknown channel is refused', $refused(['email']) === 'invalid_message_channel', 'validation');
    $t->record('WhatsApp Business needs a template', $refused(['whatsappbusiness']) === 'invalid_message_template', 'validation');
    $gateway->save(['signal', 'sms', 'whatsappbusiness'], 'finance_reminder', 'pt_BR');
    $t->record('only channels that are allowed and configured can be chosen',
        $as($a, fn() => $service->mine())['channels'] === ['signal', 'whatsappbusiness'], 'channels');

    // Address and code.
    $t->record('a channel that is not configured is refused', $as($a, fn() => $service->choose('sms', '+5511900000000')) === 'message_channel_unavailable', 'refused');
    $t->record('an invalid address is refused', $as($a, fn() => $service->choose('signal', '11900000000')) === 'invalid_message_contact', 'refused');
    $as($a, fn() => $service->choose('signal', '+55 11 90000-0000'));
    $code = $fake->sent[0]['extra']['code'] ?? '';
    $t->record('a code of six digits is sent to the address', count($fake->sent) === 1 && preg_match('/^\d{6}$/', $code) === 1
        && $fake->sent[0]['address'] === '+5511900000000' && str_contains($fake->sent[0]['text'], $code), 'sent ' . count($fake->sent));
    $mine = $as($a, fn() => $service->mine());
    $t->record('the address is shown masked', $mine['contact']['confirmed'] === false && !str_contains(json_encode($mine), '119000'), json_encode($mine['contact']));
    $q = $db->getQueryBuilder();
    $q->select('address', 'code_hash')->from('lfn_contacts')->where($q->expr()->eq('uid', $q->createNamedParameter($a)));
    $row = json_encode($q->executeQuery()->fetchAssociative());
    $t->record('the address and the code are not readable in the database', !str_contains($row, '9000') && !str_contains($row, $code), 'encrypted');
    $t->check('turn messages of the workspace on', $a, 'PUT', $base . '/messages', ['enabled' => true], 200, static fn(array $v): bool => $v['enabled']);
    $t->record('no reminder before the confirmation', $run() === [], 'none');
    $wrong = $code === '000000' ? '111111' : '000000';
    $t->record('another person cannot use the code', $as($b, fn() => $service->confirm($code)) === 'invalid_message_code', 'refused');
    foreach (range(1, 5) as $try) { $as($a, fn() => $service->confirm($wrong)); }
    $t->record('after five wrong tries the right code is refused', $as($a, fn() => $service->confirm($code)) === 'invalid_message_code', 'refused');
    $fake->sent = [];
    $as($a, fn() => $service->choose('signal', '+5511900000000'));
    $as($a, fn() => $service->confirm($fake->sent[0]['extra']['code']));
    $t->record('the right code confirms the address', $as($a, fn() => $service->mine())['contact']['confirmed'] === true, 'confirmed');

    // Reminders.
    $t->check('turn messages of the workspace off', $a, 'PUT', $base . '/messages', ['enabled' => false], 200);
    $t->record('no reminder while the workspace does not allow it', $run() === [], 'none');
    $t->check('turn messages of the workspace on again', $a, 'PUT', $base . '/messages', ['enabled' => true], 200);
    $gateway->installed = false;
    $t->record('no reminder and no error without the gateway app', $run() === [], 'none');
    $gateway->installed = true;
    $sent = $run();
    $text = $sent[0]['text'] ?? '';
    $t->record('one reminder with a link, without names or amounts, even when details are on', count($sent) === 1 && str_contains($text, 'spaceId=' . $space)
        && !str_contains($text, 'Secret') && !str_contains($text, 'rent') && !str_contains($text, '1.234') && !str_contains($text, '123456'), $text);
    $t->record('the person sees "sent"', $as($a, fn() => $service->mine())['last']['status'] === 'sent', 'sent');
    $t->record('it is not sent again', $run() === [], 'none');
    $second = $title('MSG-2');
    $remind($a, $second);
    $t->record('nor is another one sent on the same day', $run() === [], 'none');

    $forgetMessages();
    foreach ([$first, $second] as $id) {
        $t->checkModule('pay a title', $a, 'librefinance_obligations', 'POST', $base . "/obligations/$id/settlements",
            ['amountMinor' => 123456, 'paidOn' => $today, 'operationKey' => "messages:$id:$tag"], 201);
    }
    $t->record('no reminder of what was paid', $run() === [], 'none');

    $third = $title('MSG-3');
    $remind($a, $third);
    $fake->fails = true;
    $sent = $run();
    $fake->fails = false;
    $t->record('a failure is visible and is not tried again', count($sent) === 1 && $as($a, fn() => $service->mine())['last']['status'] === 'failed' && $run() === [], 'failed');
    $t->record('logs have no address and no text', $log->text !== '' && !str_contains($log->text, '9000') && !str_contains($log->text, 'payables'), $log->text);

    // The template of WhatsApp Business.
    $fake->sent = [];
    $as($a, fn() => $service->choose('whatsappbusiness', '+5511900000000'));
    $as($a, fn() => $service->confirm($fake->sent[0]['extra']['code']));
    $forgetMessages();
    $extra = $run()[0]['extra'] ?? [];
    $t->record('WhatsApp Business receives the template with the link', ($extra['template_name'] ?? '') === 'finance_reminder' && $extra['template_language'] === 'pt_BR'
        && count($extra['body_parameters']) === 1 && str_starts_with($extra['body_parameters'][0], 'http') && $extra['expected_body_parameter_count'] === 1, json_encode($extra));

    // Access is read right before sending.
    $t->check('the viewer turns reminders on', $b, 'PUT', $base . '/due-reminders', ['notifications' => true], 200);
    $remind($b, $third);
    $fake->sent = [];
    $as($b, fn() => $service->choose('signal', '+5511900000001'));
    $as($b, fn() => $service->confirm($fake->sent[0]['extra']['code']));
    $t->check('remove the viewer', $a, 'DELETE', $base . '/members/' . $b, null, 200);
    $t->record('a person who lost access receives nothing', $run() === [], 'none');

    $as($a, fn() => $service->remove());
    $forgetMessages();
    $t->record('nothing is sent after the person stops', $run() === [] && $as($a, fn() => $service->mine())['contact'] === null, 'none');
} finally {
    $gateway->save([], '', '');
    $service->forgetUser($a);
    $service->forgetUser($b);
    $t->check('turn reminders off', $a, 'PUT', $base . '/due-reminders', ['notifications' => false], 200);
}
$t->finish();
