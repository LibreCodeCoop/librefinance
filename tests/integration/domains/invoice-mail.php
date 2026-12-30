<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/** E-mail of invoices and reminders (#610). The mailer is replaced: this suite never opens a connection. */
require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';
use LibreFinance\Tests\Integration\TestHarness;
use OCA\LibreFinance\Domain\Mail\InvoiceMailService;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Mail\IAttachment;
use OCP\Mail\IEMailTemplate;
use OCP\Mail\IMailer;
use OCP\Mail\IMessage;
use OCP\Server;

$recorder = new class(Server::get(IMailer::class)) implements IMailer {
    /** @var list<\OC\Mail\Message> */
    public array $sent = [];
    public bool $refuse = false;
    public ?\Closure $before = null;
    public function __construct(private IMailer $real) {}
    public function createMessage(): IMessage { return $this->real->createMessage(); }
    public function createAttachment($data = null, $filename = null, $contentType = null): IAttachment {
        ($this->before ?? static fn() => null)();
        return $this->real->createAttachment($data, $filename, $contentType);
    }
    public function createAttachmentFromPath(string $path, $contentType = null): IAttachment { return $this->real->createAttachmentFromPath($path, $contentType); }
    public function createEMailTemplate(string $emailId, array $data = []): IEMailTemplate { return $this->real->createEMailTemplate($emailId, $data); }
    public function send(IMessage $message): array {
        if ($this->refuse) {
            return array_values($message->getTo());
        }
        // The real mailer completes the message like this just before it sends.
        if ($message->getFrom() === []) {
            $message->setFrom([\OCP\Util::getDefaultEmailAddress('no-reply') => 'Nextcloud']);
        }
        $message->setRecipients();
        $this->sent[] = $message;
        return [];
    }
    public function validateMailAddress(string $email): bool { return $this->real->validateMailAddress($email); }
};
\OC::$server->registerService(IMailer::class, static fn(): IMailer => $recorder);

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$app = 'librefinance_invoicing';
$tag = strtoupper(bin2hex(random_bytes(4)));
$code = static fn(string $expected): callable => static fn(array $r): bool => ($r['error'] ?? null) === $expected;
$db = Server::get(IDBConnection::class);
$session = Server::get(IUserSession::class);
$users = Server::get(IUserManager::class);
$mails = \OC::$server->getRegisteredAppContainer('librefinance')->get(InvoiceMailService::class);

$id = (int)$t->check('create the workspace', $a, 'POST', '/spaces', ['name' => 'Mail ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$base = '/spaces/' . $id;
$t->check('discover the modules', $a, 'GET', $base . '/modules', null, 200);
$t->check('the issuer', $a, 'POST', $base . '/companies', ['legalName' => 'Emissora <i>Sintética</i>', 'country' => 'BR', 'taxId' => null,
    'profile' => ['contactEmail' => 'cobranca@example.test']], 201);
$contact = static fn(string $name, ?string $email): int => (int)$t->check('contact ' . $name, $a, 'POST', $base . '/contacts',
    ['name' => $name, 'kind' => 'customer'] + ($email === null ? [] : ['email' => $email]), 201)['id'];
$customer = $contact('Ana <script>alert(1)</script>', 'ana@example.test');
$silent = $contact('Sem endereço', null);
$other = $contact('Bruno', 'bruno@example.test');
$invoice = static function (string $number, int $contactId, string $due, bool $issue = true) use ($t, $a, $app, $base): int {
    $new = (int)$t->checkModule('invoice ' . $number, $a, $app, 'POST', $base . '/invoices', ['number' => $number, 'kind' => 'invoice',
        'contactId' => $contactId, 'issueOn' => '2027-01-01', 'dueOn' => $due, 'country' => 'BR',
        'lines' => [['description' => 'x', 'quantity' => 1, 'unitPriceMinor' => 10000]]], 201)['id'];
    if ($issue) {
        $t->check('issue ' . $number, $a, 'POST', $base . '/invoices/' . $new . '/issue', [], 200);
    }
    return $new;
};
$first = $invoice('M1-' . $tag, $customer, '2027-01-10');
$foreign = $invoice('M2-' . $tag, $other, '2027-01-10');
$draft = $invoice('M3-' . $tag, $customer, '2027-01-10', false);
$noAddress = $invoice('M4-' . $tag, $silent, '2027-01-10');
$path = $base . '/invoices/' . $first;

// --- access, without sending ---
$settings = $base . '/mail-settings';
foreach ([['GET', $path . '/mails'], ['GET', $path . '/mail-preview'], ['GET', $settings]] as [$method, $url]) {
    $t->check('outsider: ' . $method . ' ' . substr($url, strlen($base)), $b, $method, $url, null, 404, $code('space_not_found'));
}
$request = ['requestKey' => 'mail-request-' . $tag];
$t->check('an outsider sends nothing', $b, 'POST', $path . '/mails', $request, 404, $code('space_not_found'));
$t->check('a viewer', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->check('reads the history', $b, 'GET', $path . '/mails', null, 200, static fn(array $r): bool => $r['mails'] === [] && $r['remindersEnabled'] === false);
$t->check('and sends nothing', $b, 'POST', $path . '/mails', $request, 403, $code('permission_denied'));
$t->check('nor holds reminders', $b, 'PUT', $path . '/reminder-hold', ['reason' => 'paused'], 403, $code('permission_denied'));
$t->check('nor pauses a customer', $b, 'PUT', $base . '/contacts/' . $customer . '/reminders', ['paused' => true], 403, $code('permission_denied'));
$t->check('an operator', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'operator'], 200);
$t->check('does not approve reminders', $b, 'PUT', $settings . '/reminders', ['enabled' => true, 'expectedVersion' => 1], 403, $code('permission_denied'));
$t->check('a draft is not sent', $a, 'POST', $base . '/invoices/' . $draft . '/mails', $request, 409, $code('invoice_not_issued'));
$t->check('a customer without address gets nothing', $a, 'POST', $base . '/invoices/' . $noAddress . '/mails', $request, 409, $code('mail_no_address'));
$t->check('a short request key is refused', $a, 'POST', $path . '/mails', ['requestKey' => 'x'], 422, $code('invalid_idempotency_key'));

// --- settings ---
$defaults = $t->check('reminders are off by default', $a, 'GET', $settings, null, 200, static fn(array $r): bool => $r['enabled'] === false
    && $r['version'] === 0 && $r['before'] === [3] && $r['after'] === [1, 7]);
$t->check('nothing saved, nothing to approve', $a, 'PUT', $settings . '/reminders', ['enabled' => true, 'expectedVersion' => 0], 409, $code('mail_settings_changed'));
$values = ['expectedVersion' => 0, 'before' => [3], 'after' => [1, 7], 'limitPerContact' => 2, 'templates' => $defaults['templates']];
$t->check('an unknown field is refused', $a, 'PUT', $settings, array_replace_recursive($values,
    ['templates' => ['en' => ['after' => ['body' => 'Send to {password}']]]]), 422, $code('invalid_mail_template'));
$t->check('save the rules', $a, 'PUT', $settings, $values, 200, static fn(array $r): bool => $r['version'] === 1 && $r['enabled'] === false);
$t->check('an old version is refused', $a, 'PUT', $settings, $values, 409, $code('mail_settings_changed'));
$preview = $t->check('preview the invoice message', $a, 'GET', $path . '/mail-preview', null, 200, static fn(array $r): bool => $r['problem'] === null
    && $r['recipient'] === 'ana@example.test' && str_contains($r['body'], 'BRL 100,00') && str_contains($r['body'], '10/01/2027'));
$t->check('preview a reminder in English', $a, 'GET', $path . '/mail-preview?kind=after&language=en', null, 200,
    static fn(array $r): bool => str_contains($r['body'], '10 Jan 2027') && str_contains($r['subject'], 'still open'));

// --- manual sending, in this process because of the replaced mailer ---
$session->setUser($users->get($a));
$sent = $mails->send($id, $first, null, $request['requestKey']);
$again = $mails->send($id, $first, null, $request['requestKey']);
$message = $recorder->sent[0] ?? null;
$raw = $message?->getSymfonyEmail()->toString() ?? '';
$html = (string)$message?->getSymfonyEmail()->getHtmlBody();
$t->record('the invoice was handed over once', $sent['status'] === 'sent' && $again['id'] === $sent['id'] && count($recorder->sent) === 1, json_encode($sent) ?: '');
$t->record('only to the registered address', $message !== null && (array)$message->getTo() === ['ana@example.test'] || $message !== null
    && array_keys($message->getTo()) === ['ana@example.test'], json_encode($message?->getTo()) ?: '');
$t->record('answers go to the issuer', str_contains((string)json_encode($message?->getReplyTo()), 'cobranca@example.test'), '');
$t->record('with the PDF attached', str_contains($raw, 'application/pdf') && str_ends_with((string)$sent['attachment'], '-v1.pdf'), (string)$sent['attachment']);
$t->record('user text is escaped', !str_contains($html, '<script>') && !str_contains($html, '<i>Sint') && str_contains($html, '&lt;script&gt;'), '');
$t->record('nothing about another customer', !str_contains($raw . $html, 'Bruno') && !str_contains($raw . $html, 'M2-'), '');
$recorder->refuse = true;
$failed = $mails->send($id, $first, 'en', 'mail-refused-' . $tag);
$t->record('a refusal is visible', $failed['status'] === 'failed' && $failed['error'] === 'mail_not_accepted', json_encode($failed) ?: '');
$recorder->refuse = false;
$recorder->sent = [];

// --- reminders ---
$run = static function (string $day) use ($mails, $recorder, $session): array {
    $session->setUser(null);
    $recorder->sent = [];
    $mails->sendDue($day);
    $to = [];
    foreach ($recorder->sent as $m) {
        $to[] = (array_is_list($m->getTo()) ? $m->getTo()[0] : array_key_first($m->getTo())) . ' ' . $m->getSubject();
    }
    sort($to);
    return $to;
};
$expect = static function (string $name, array $got, int $count, string $contains = '') use ($t): void {
    $t->record($name, count($got) === $count && ($contains === '' || array_filter($got, static fn(string $s): bool => !str_contains($s, $contains)) === []),
        json_encode($got, JSON_UNESCAPED_UNICODE) ?: '');
};
$expect('off by default: nothing is sent', $run('2027-01-07'), 0);
$approve = static fn(bool $on, int $version): array => $t->check($on ? 'approve the reminders' : 'stop the reminders', $a, 'PUT', $settings . '/reminders',
    ['enabled' => $on, 'expectedVersion' => $version], 200, static fn(array $r): bool => $r['enabled'] === $on);
$approve(true, 1);
$paused = $invoice('M5-' . $tag, $other, '2027-01-10');
$disputed = $invoice('M6-' . $tag, $other, '2027-01-10');
$paid = $invoice('M7-' . $tag, $other, '2027-01-10');
$cancelled = $invoice('M8-' . $tag, $other, '2027-01-10');
$t->check('pause one', $a, 'PUT', $base . '/invoices/' . $paused . '/reminder-hold', ['reason' => 'paused'], 200);
$t->check('dispute another', $a, 'PUT', $base . '/invoices/' . $disputed . '/reminder-hold', ['reason' => 'disputed'], 200);
$t->check('an unknown reason is refused', $a, 'PUT', $base . '/invoices/' . $disputed . '/reminder-hold', ['reason' => 'x'], 422, $code('invalid_reminder_hold'));
$chart = array_column($t->check('the chart', $a, 'GET', $base . '/accounts', null, 200)['accounts'], 'id', 'code');
$t->checkModule('pay the third', $a, $app, 'POST', $base . '/invoices/' . $paid . '/cash-payments', ['bankAccountId' => (int)$chart['1000'],
    'counterAccountId' => (int)$chart['4000'], 'amountMinor' => 10000, 'paidOn' => '2027-01-02', 'operationKey' => 'mail-payment-' . $tag], 201);
$version = (int)$t->checkModule('read the last', $a, $app, 'GET', $base . '/invoices/' . $cancelled, null, 200)['invoice']['version'];
$t->checkModule('cancel it', $a, $app, 'POST', $base . '/invoices/' . $cancelled . '/cancel', ['expectedVersion' => $version, 'reason' => 'x'], 200);
$expect('no reminder on another day', $run('2027-01-06'), 0);
$got = $run('2027-01-07');
$expect('three days before: only the two open invoices with an address', $got, 2, 'vence em 10/01/2027');
$t->record('each to its own customer', str_starts_with($got[0] ?? '', 'ana@example.test') && str_contains($got[0], 'M1-')
    && str_starts_with($got[1] ?? '', 'bruno@example.test') && str_contains($got[1], 'M2-'), json_encode($got) ?: '');
$expect('the same reminder is never sent again', $run('2027-01-07'), 0);
$expect('nor the next day', $run('2027-01-08'), 0);
$t->check('the missing address is visible', $a, 'GET', $base . '/invoices/' . $noAddress . '/mails', null, 200,
    static fn(array $r): bool => $r['mails'][0]['status'] === 'failed' && $r['mails'][0]['error'] === 'mail_no_address');
$t->check('pause a customer', $a, 'PUT', $base . '/contacts/' . $other . '/reminders', ['paused' => true], 200);
$expect('the day after the due date only the other customer', $run('2027-01-11'), 1, 'ana@example.test');
$t->check('resume the customer', $a, 'PUT', $base . '/contacts/' . $other . '/reminders', ['paused' => false], 200);
$expect('the limit of two reminders a week holds', $run('2027-01-17'), 1, 'bruno@example.test');
$t->check('and the one not sent is visible', $a, 'GET', $path . '/mails', null, 200,
    static fn(array $r): bool => $r['mails'][0]['status'] === 'skipped' && $r['mails'][0]['error'] === 'contact_limit' && $r['mails'][0]['kind'] === 'after');

// --- the state is read again after the reminder is claimed ---
$race = $invoice('M9-' . $tag, $contact('Carla', 'carla@example.test'), '2027-02-10');
$db->beginTransaction();
$q = $db->getQueryBuilder();
$q->insert('lfi_mails')->values(['space_id' => $q->createNamedParameter($id), 'contact_id' => $q->createNamedParameter($other), 'invoice_id' => $q->createNamedParameter($race),
    'kind' => $q->createNamedParameter('before'), 'send_key' => $q->createNamedParameter('reminder:' . $race . ':before:3:2027-02-10'),
    'status' => $q->createNamedParameter('sending'), 'actor_uid' => $q->createNamedParameter($a), 'created_at' => $q->createNamedParameter(1)])->executeStatement();
$db->commit();
$expect('a reminder another run has claimed is not sent', $run('2027-02-07'), 0);
$deliver = new ReflectionMethod($mails, 'deliver');
$claimed = (int)$db->executeQuery('SELECT MAX(id) FROM *PREFIX*lfi_mails')->fetchOne();
$t->check('a dispute arrives after the claim', $a, 'PUT', $base . '/invoices/' . $race . '/reminder-hold', ['reason' => 'disputed'], 200);
$session->setUser($users->get($a));
$recorder->sent = [];
$t->record('the last check stops it', $deliver->invoke($mails, $id, $claimed, $race, 'before', null, true) === 'skipped' && $recorder->sent === [], '');

// --- a change stops the reminders until a new approval, and so does the loss of access ---
$t->check('change the rules', $a, 'PUT', $settings, array_replace($values, ['expectedVersion' => 1, 'after' => [15], 'limitPerContact' => 20]), 200,
    static fn(array $r): bool => $r['enabled'] === false);
$expect('nothing goes out without a new approval', $run('2027-01-25'), 0);
$t->check('make the operator a manager', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'manager'], 200);
$t->check('who approves the new rules', $b, 'PUT', $settings . '/reminders', ['enabled' => true, 'expectedVersion' => 2], 200);
$t->check('and is demoted', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$expect('reminders stop with the access of who approved them', $run('2027-01-25'), 0);
$approve(true, 2);
$expect('and go on when somebody else approves', $run('2027-01-25'), 2);
$approve(false, 2);
$expect('until they are stopped', $run('2027-02-25'), 0);
$t->finish();
