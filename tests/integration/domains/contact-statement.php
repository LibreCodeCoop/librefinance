<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/** Statement of account of a contact (#635): exact balance, currencies apart, isolation, roles and e-mail. */
require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';
require_once dirname(__DIR__) . '/fixtures/PdfText.php';
require_once dirname(__DIR__) . '/fixtures/RecordingMailer.php';
use LibreFinance\Tests\Integration\PdfText;
use LibreFinance\Tests\Integration\RecordingMailer;
use LibreFinance\Tests\Integration\TestHarness;
use OCA\LibreFinance\Domain\Statements\ContactStatementService;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;

$recorder = RecordingMailer::install();
$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$app = 'librefinance_invoicing';
$tag = strtoupper(bin2hex(random_bytes(4)));
$code = static fn(string $expected): callable => static fn(array $r): bool => ($r['error'] ?? null) === $expected;
$id = (int)$t->check('create the workspace', $a, 'POST', '/spaces', ['name' => 'Statement ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$base = '/spaces/' . $id;
$t->check('discover the modules', $a, 'GET', $base . '/modules', null, 200);
$chart = array_column($t->check('the chart', $a, 'GET', $base . '/accounts', null, 200)['accounts'], 'id', 'code');
$contact = static fn(string $name, string $kind): int => (int)$t->check('contact ' . $name, $a, 'POST', $base . '/contacts',
    ['name' => $name, 'kind' => $kind, 'email' => strtolower($name) . '@example.test'], 201)['id'];
$ana = $contact('Ana', 'both');
$bruno = $contact('Bruno', 'customer');
$document = static function (string $number, int $contactId, string $on, int $minor, string $kind = 'invoice', bool $issue = true) use ($t, $a, $app, $base): int {
    $new = (int)$t->checkModule($kind . ' ' . $number, $a, $app, 'POST', $base . '/invoices', ['number' => $number, 'kind' => $kind, 'contactId' => $contactId,
        'issueOn' => $on, 'dueOn' => $on, 'country' => 'BR', 'lines' => [['description' => 'x', 'quantity' => 1, 'unitPriceMinor' => $minor]]], 201)['id'];
    if ($issue) {
        $t->check('issue ' . $number, $a, 'POST', $base . '/invoices/' . $new . '/issue', [], 200);
    }
    return $new;
};
$pay = static fn(int $invoice, string $on, int $minor, string $counter = '4000'): array => $t->checkModule('pay ' . $minor . ' on ' . $on, $a, $app, 'POST',
    $base . '/invoices/' . $invoice . '/cash-payments', ['bankAccountId' => (int)$chart['1000'], 'counterAccountId' => (int)$chart[$counter],
        'amountMinor' => $minor, 'paidOn' => $on, 'operationKey' => 'statement-' . $invoice . '-' . $minor . '-' . $tag], 201);
$december = $document('DEZ-' . $tag, $ana, '2026-12-10', 100000);
$january = $document('JAN-' . $tag, $ana, '2027-01-05', 50000);
$document('RASCUNHO-' . $tag, $ana, '2027-01-06', 777, 'invoice', false);
$cancelled = $document('CANC-' . $tag, $ana, '2027-01-07', 888);
$version = (int)$t->checkModule('read it', $a, $app, 'GET', $base . '/invoices/' . $cancelled, null, 200)['invoice']['version'];
$t->checkModule('cancel it', $a, $app, 'POST', $base . '/invoices/' . $cancelled . '/cancel', ['expectedVersion' => $version, 'reason' => 'x'], 200);
$document('BILL-' . $tag, $ana, '2027-01-08', 4000, 'bill');
$document('BRUNO-' . $tag, $bruno, '2027-01-05', 99900);
$pay($december, '2026-12-20', 30000);
$pay($december, '2027-01-15', 20000);
$pay($january, '2027-02-01', 50000);
$loan = $t->check('a title without invoice', $a, 'POST', $base . '/obligations', ['kind' => 'receivable', 'description' => 'Acordo', 'reference' => 'ACORDO-' . $tag,
    'amountMinor' => 1234, 'issuedOn' => '2027-01-20', 'dueOn' => '2027-03-01', 'contactId' => $ana], 201);

$path = $base . '/contacts/' . $ana . '/statement';
$period = '?from=2027-01-01&through=2027-01-31';
$statement = $t->check('the January statement', $a, 'GET', $path . $period, null, 200, static function (array $r) use ($tag): bool {
    $x = $r['accounts'][0] ?? [];
    return count($r['accounts']) === 1 && [$x['currency'], $x['openingMinor'], $x['billedMinor'], $x['paidMinor'], $x['closingMinor'], $x['overdueMinor']]
        === ['BRL', 70000, 51234, 20000, 101234, 100000]
        && array_column($x['open'], 'openMinor') === [50000, 50000, 1234] && array_sum(array_column($x['open'], 'openMinor')) === $x['closingMinor']
        && array_column($x['entries'], 'balanceMinor') === [120000, 100000, 101234];
});
$text = json_encode($statement) ?: '';
$t->record('no draft, cancelled document, purchase or other customer', !str_contains($text, 'RASCUNHO') && !str_contains($text, 'CANC-')
    && !str_contains($text, 'BILL-') && !str_contains($text, 'BRUNO-'), '');
$t->check('February starts where January ended', $a, 'GET', $path . '?from=2027-02-01&through=2027-02-28', null, 200,
    static fn(array $r): bool => $r['accounts'][0]['openingMinor'] === 101234 && $r['accounts'][0]['closingMinor'] === 51234);
$ageing = $t->check('the ageing report of the same day', $a, 'GET', $base . '/ageing-report?asOf=2027-01-31&direction=receivable&partyId=' . $ana, null, 200);
$t->record('agrees with the balance', str_contains(json_encode($ageing) ?: '', '101234'), substr(json_encode($ageing) ?: '', 0, 300));
$t->check('as a supplier', $a, 'GET', $path . $period . '&direction=payable', null, 200, static fn(array $r): bool => $r['accounts'][0]['closingMinor'] === 4000);
$t->check('an inverted period is refused', $a, 'GET', $path . '?from=2027-02-01&through=2027-01-31', null, 422, $code('invalid_period'));
$t->check('an impossible day is refused', $a, 'GET', $path . '?from=2027-02-01&through=2027-02-30', null, 422, $code('invalid_date'));
$t->check('an unknown direction is refused', $a, 'GET', $path . $period . '&direction=both', null, 422, $code('invalid_kind'));

$file = $t->requestImage($a, $path . '/pdf' . $period);
$text = PdfText::of($file['body']);
$t->record('the PDF', $file['code'] === 200 && $file['cacheControl'] === ['private, no-store'] && str_contains($text, 'BRL 1.012,34')
    && str_contains($text, 'DEZ-' . $tag) && !str_contains($text, 'BRUNO'), 'HTTP ' . $file['code']);

// --- access ---
foreach (['', '/pdf'] as $suffix) {
    $t->check('an outsider reads nothing' . $suffix, $b, 'GET', $path . $suffix . $period, null, 404, $code('space_not_found'));
}
$send = ['from' => '2027-01-01', 'through' => '2027-01-31', 'requestKey' => 'statement-key-' . $tag];
$t->check('an outsider sends nothing', $b, 'POST', $path . '/mails', $send, 404, $code('space_not_found'));
$t->check('a viewer', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->check('reads', $b, 'GET', $path . $period, null, 200);
$t->check('but does not export', $b, 'GET', $path . '/pdf' . $period, null, 403, $code('permission_denied'));
$t->check('nor send', $b, 'POST', $path . '/mails', $send, 403, $code('permission_denied'));
$foreign = (int)$t->check('another workspace', $a, 'POST', '/spaces', ['name' => 'Other ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$t->check('its modules', $a, 'GET', '/spaces/' . $foreign . '/modules', null, 200);
$t->check('does not know the contact', $a, 'GET', '/spaces/' . $foreign . '/contacts/' . $ana . '/statement' . $period, null, 404, $code('contact_not_found'));

// --- e-mail, in this process because of the replaced mailer ---
Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get($a));
$service = \OC::$server->getRegisteredAppContainer('librefinance')->get(ContactStatementService::class);
$mail = $service->send($id, $ana, 'receivable', '2027-01-01', '2027-01-31', 'en', $send['requestKey']);
$again = $service->send($id, $ana, 'receivable', '2027-01-01', '2027-01-31', 'en', $send['requestKey']);
$message = $recorder->sent[0] ?? null;
$t->record('sent once, to the registered address, with the PDF', $mail['status'] === 'sent' && $again['id'] === $mail['id'] && count($recorder->sent) === 1
    && str_contains(json_encode($message->getTo()) ?: '', 'ana@example.test') && str_starts_with($mail['attachment'], 'statement-Ana-'), json_encode($mail) ?: '');
$t->record('the message names the balance', str_contains($mail['body'], 'BRL 1,012.34'), $mail['body']);
$recorder->refuse = true;
$failed = $service->send($id, $ana, 'receivable', '2027-01-01', '2027-01-31', null, 'statement-refused-' . $tag);
$t->record('a refusal is visible', $failed['status'] === 'failed' && $failed['error'] === 'mail_not_accepted', '');
$t->check('both are in the history', $a, 'GET', $path . '/mails', null, 200, static fn(array $r): bool => array_column($r['mails'], 'status') === ['failed', 'sent']);
$t->check('and not in the one of the other customer', $a, 'GET', $base . '/contacts/' . $bruno . '/statement/mails', null, 200,
    static fn(array $r): bool => $r['mails'] === []);
$t->finish();
