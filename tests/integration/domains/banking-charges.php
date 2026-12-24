<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// Bank charges (Pix/boleto) for sales invoices and their automatic settlement. Required by
// tests/integration/domains/banking.php after the Pix refunds suite; shares its scope ($t, $a, $b,
// $app, $fxDb, $bcId, $bcBase, $bcCodes, $bcBank, $bcMake, $bcStubApp, $bcRegistry, $bcActAs,
// $bcExpect). A synthetic charge provider keeps its bank state in memory: no remote request is made.
if (!isset($t, $bcMake, $bcStubApp, $bcRegistry, $bcActAs, $bcExpect, $bcId, $bcBank, $bcCodes, $fxDb)) {
    if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) !== __FILE__) {
        throw new \LogicException('banking-charges.php must be required by banking.php');
    }
    require __DIR__ . '/banking.php';
    exit(0);
}

use OCA\LibreFinance\Domain\Banking\ChargeService;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext as ChContext;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeRequest as ChRequest;
use OCA\LibreFinance\Domain\Banking\Providers\ProviderCharge as ChCharge;

$chStub = new class('lfsynthcharge', $bcStubApp) implements
    \OCA\LibreFinance\Domain\Banking\Providers\BankProviderInterface,
    \OCA\LibreFinance\Domain\Banking\Providers\ChargeProviderInterface {
    /** @var array<string,ChCharge> */
    public array $charges = [];
    /** @var array<string,ChRequest> */
    public array $requests = [];
    public int $createCalls = 0;
    public function __construct(private string $id, public string $app) {}
    public function appId(): string { return $this->app; }
    public function id(): string { return $this->id; }
    public function name(): string { return 'Synthetic charge bank'; }
    public function fetch(ChContext $context, \DateTimeImmutable $from, \DateTimeImmutable $through): iterable {
        throw new \LogicException('no statement read in this slice');
    }
    public function chargeMethods(ChContext $context): array { return [ChRequest::PIX]; }
    public function createCharge(ChContext $context, ChRequest $request): ChCharge {
        $this->createCalls++;
        if ($request->payer->name === 'Rejected payer') {
            throw new \DomainException('charge_rejected');
        }
        $this->requests[$request->chargeId] = $request;
        $this->charges[$request->chargeId] = new ChCharge(ChCharge::OPEN, $request->amountCents, null,
            '00020101021226SYNTHETIC' . $request->chargeId);
        if ($request->payer->name === 'Lost answer payer') {
            throw new \RuntimeException('timeout after the request reached the bank');
        }
        return $this->charges[$request->chargeId];
    }
    public function charge(ChContext $context, ChRequest $request, ?string $providerRef): ?ChCharge {
        return $this->charges[$request->chargeId] ?? null;
    }
    public function cancelCharge(ChContext $context, ChRequest $request, ?string $providerRef): ChCharge {
        $c = $this->charges[$request->chargeId] ?? throw new \DomainException('charge_not_found');
        return $this->charges[$request->chargeId] = new ChCharge(ChCharge::CANCELLED, $c->amountCents, null, $c->pixCopyPaste);
    }
    public function pay(string $chargeId, int $cents): void {
        $c = $this->charges[$chargeId];
        $this->charges[$chargeId] = new ChCharge(ChCharge::PAID, $c->amountCents, null, $c->pixCopyPaste, null, null,
            $cents, 1797681600, 'E00000000202612191200SYNTHPAID001');
    }
};
\OC::$server->get(\OCP\EventDispatcher\IEventDispatcher::class)->addListener(
    \OCA\LibreFinance\Domain\Banking\Providers\RegisterBankProvidersEvent::class,
    static function (\OCA\LibreFinance\Domain\Banking\Providers\RegisterBankProvidersEvent $event) use ($chStub): void {
        $event->register($chStub);
    });
$chConnections = $bcMake([$bcStubApp]);
$chRegistry = $bcRegistry->withEnabledApps([$bcStubApp]);
$chMake = static fn(\OCA\LibreFinance\Domain\Banking\BankConnectionService $connections): ChargeService => new ChargeService(
    \OC::$server->get(\OCA\LibreFinance\PublicAPI\FinanceApi::class), $connections, $chRegistry,
    \OC::$server->get(\OCA\LibreFinance\Service\PaymentWorkflowService::class), $fxDb,
    \OC::$server->get(\OCP\IUserSession::class), \OC::$server->get(\OCP\IUserManager::class),
    \OC::$server->get(\OCP\AppFramework\Utility\ITimeFactory::class), \OC::$server->get(\OCP\Security\ISecureRandom::class),
    \OC::$server->get(\Psr\Log\LoggerInterface::class),
    \OC::$server->get(\OCA\LibreFinance\Service\CategoryService::class));
$ch = $chMake($chConnections);
$bcActAs($a);
$chConn = (int)$chConnections->create($bcId, $bcBank, 'lfsynthcharge', 'BRL', 'lfsynthcharge/space-' . $bcId . '/account-' . $bcBank)['id'];
$chInv = 'librefinance_invoicing';
$chTag = bin2hex(random_bytes(4));
// The day the service itself uses: a fixed zone would differ from the workspace's for some hours of every day.
$chToday = \OC::$server->get(\OCA\LibreFinance\Domain\Banking\BankCalendar::class)->today($bcId, 'lfsynthcharge');
$chRevenue = (int)$bcCodes['4000'];
$chIssued = static function (string $payer, string $taxId, int $cents, ?int $taxRule = null) use ($t, $a, $chInv, $bcBase, $chTag, $chToday): int {
    static $n = 0;
    $n++;
    $contact = $t->check('create charge payer ' . $n, $a, 'POST', $bcBase . '/contacts',
        ['name' => $payer, 'kind' => 'customer', 'taxId' => $taxId], 201);
    $doc = $t->checkModule('create charged invoice ' . $n, $a, $chInv, 'POST', $bcBase . '/invoices',
        ['number' => 'CHG-' . $chTag . '-' . $n, 'kind' => 'invoice', 'contactId' => (int)$contact['id'],
            'issueOn' => $chToday, 'dueOn' => $chToday, 'country' => 'BR',
            'lines' => [['description' => 'Synthetic service', 'quantity' => 1, 'unitPriceMinor' => $cents, 'taxRuleId' => $taxRule]]], 201);
    $t->checkModule('issue charged invoice ' . $n, $a, $chInv, 'POST', $bcBase . '/invoices/' . (int)$doc['id'] . '/issue', [], 200);
    return (int)$doc['id'];
};
$chInvoice = $chIssued('Synthetic charge payer', '11144477735', 12345);
$chKey = 'chkey' . $chTag;

$bcActAs($b);
$bcExpect('a viewer cannot issue a charge (invoice.manage)', static fn() => $ch->create($bcId, $chInvoice, $chConn, 'pix', null, $chRevenue, $chKey), 'permission_denied');
$bcActAs($a);
$bcExpect('an unknown method is refused', static fn() => $ch->create($bcId, $chInvoice, $chConn, 'card', null, $chRevenue, $chKey), 'charge_method_invalid');
$bcExpect('a method the provider does not offer is refused', static fn() => $ch->create($bcId, $chInvoice, $chConn, 'boleto', $chToday, $chRevenue, $chKey), 'charge_method_unavailable');
$bcExpect('a boleto needs a due date', static fn() => $ch->create($bcId, $chInvoice, $chConn, 'boleto', null, $chRevenue, $chKey), 'charge_due_date_invalid');
$bcExpect('a past due date is refused', static fn() => $ch->create($bcId, $chInvoice, $chConn, 'pix', '2020-01-01', $chRevenue, $chKey), 'charge_due_date_invalid');
$bcExpect('a non-revenue counter account is refused', static fn() => $ch->create($bcId, $chInvoice, $chConn, 'pix', null, $bcBank, $chKey), 'payment_account_not_found');
$t->record('refused requests store nothing and call no bank', $chStub->createCalls === 0
    && $ch->forInvoice($bcId, $chInvoice)['charges'] === [], 'calls ' . $chStub->createCalls);

$chFirst = $ch->create($bcId, $chInvoice, $chConn, 'pix', null, $chRevenue, $chKey);
$t->record('a Pix charge is open for the whole amount with its copy-and-paste code', $chFirst['status'] === ChCharge::OPEN
    && $chFirst['amountCents'] === 12345 && $chFirst['pixCopyPaste'] !== null && $chFirst['requestedBy'] === $a
    && preg_match('/^LF[A-Za-z0-9]{30}$/', $chFirst['chargeId']) === 1 && $chFirst['settlement'] === 'none', 'first', $chFirst);
$t->record('the payer and description reach the provider', ($chStub->requests[$chFirst['chargeId']] ?? null)?->payer->taxId === '11144477735'
    && str_starts_with($chStub->requests[$chFirst['chargeId']]->description, 'Fatura CHG-'), 'request');
$t->record('the same request key replays without a second charge',
    $ch->create($bcId, $chInvoice, $chConn, 'pix', null, $chRevenue, $chKey)['id'] === $chFirst['id'] && $chStub->createCalls === 1,
    'calls ' . $chStub->createCalls);
$bcExpect('the same key with other data is a conflict', static fn() => $ch->create($bcId, $chInvoice, $chConn, 'pix', $chToday, $chRevenue, $chKey), 'idempotency_conflict');
$bcExpect('a second live charge for the invoice is refused', static fn() => $ch->create($bcId, $chInvoice, $chConn, 'pix', null, $chRevenue, $chKey . 'b'), 'charge_already_open');

$t->record('an unpaid charge stays open on refresh', $ch->refresh($bcId, $chFirst['id'])['status'] === ChCharge::OPEN, 'open');
$chStub->pay($chFirst['chargeId'], 12345);
// The webhook path: no session, the connection is schedulable, the settlement runs as the issuer.
\OC::$server->get(\OCP\IUserSession::class)->setUser(null);
$chHint = $ch->refreshConnection($bcId, $chConn);
$bcActAs($a);
$chPaid = $ch->forInvoice($bcId, $chInvoice)['charges'][0];
$t->record('a paid charge found by the unattended refresh settles the invoice', $chHint['paid'] === 1 && $chHint['settled'] === 1
    && $chPaid['status'] === ChCharge::PAID && $chPaid['settlement'] === 'settled' && $chPaid['journalId'] !== null
    && $chPaid['paidCents'] === 12345 && $chPaid['paymentRef'] === 'E00000000202612191200SYNTHPAID001', 'paid', $chPaid);
$t->checkModule('the invoice is paid through the regular payment workflow', $a, $chInv, 'GET', $bcBase . '/invoices/' . $chInvoice, null, 200,
    static fn(array $r): bool => ($r['invoice']['status'] ?? null) === 'paid' && (int)($r['invoice']['paid_minor'] ?? 0) === 12345);
$chAgain = $ch->refresh($bcId, $chFirst['id']);
$t->record('refreshing a settled charge never settles twice', $chAgain['settlement'] === 'settled' && $chAgain['journalId'] === $chPaid['journalId'], 'again');
$bcExpect('a paid invoice cannot be charged again', static fn() => $ch->create($bcId, $chInvoice, $chConn, 'pix', null, $chRevenue, $chKey . 'p'), 'invoice_not_issued');
// The payer got the money back (Pix refund): reversing the settled payment reopens the invoice and marks the
// charge reversed, so no later refresh settles it again.
$chWorkflow = \OC::$server->get(\OCA\LibreFinance\Service\PaymentWorkflowService::class);
$chAllocation = (int)\OC::$server->get(\OCA\LibreFinance\Domain\Invoicing\InvoiceService::class)
    ->show($bcId, $chInvoice)['allocations'][0]['id'];
$chReversed = $chWorkflow->reverseInvoicePayment($bcId, $chInvoice, $chAllocation, 'Pix refunded to the payer', 'chrev' . $chTag . 'xxxxxx');
$chAfter = $ch->refresh($bcId, $chFirst['id']);
$t->record('reversing a charge-settled payment reopens the invoice and marks the charge reversed',
    $chReversed['status'] === 'issued' && $chReversed['journalId'] === $chPaid['journalId']
    && $chAfter['status'] === ChCharge::PAID && $chAfter['settlement'] === ChargeService::SETTLEMENT_REVERSED
    && $chAfter['journalId'] === $chPaid['journalId'], 'reversed', $chAfter);
$t->checkModule('the reopened invoice is unpaid', $a, $chInv, 'GET', $bcBase . '/invoices/' . $chInvoice, null, 200,
    static fn(array $r): bool => ($r['invoice']['status'] ?? null) === 'issued' && (int)($r['invoice']['paid_minor'] ?? -1) === 0);

$chRejectedInv = $chIssued('Rejected payer', '11144477735', 500);
$chRejected = $ch->create($bcId, $chRejectedInv, $chConn, 'pix', null, $chRevenue, $chKey . 'r');
$t->record('a charge the bank refuses is failed and frees the invoice', $chRejected['status'] === 'failed'
    && $chRejected['failureCode'] === 'charge_rejected', 'rejected', $chRejected);

$chLostInv = $chIssued('Lost answer payer', '11144477735', 700);
$chLost = $ch->create($bcId, $chLostInv, $chConn, 'pix', null, $chRevenue, $chKey . 'l');
$t->record('an unknown outcome stays requested', $chLost['status'] === 'requested' && $chLost['failureCode'] === 'charge_unconfirmed', 'lost', $chLost);
$bcExpect('a charge not yet confirmed cannot be cancelled', static fn() => $ch->cancel($bcId, $chLost['id']), 'charge_not_confirmed');
$chCalls = $chStub->createCalls;
$chRecovered = $ch->refresh($bcId, $chLost['id']);
$t->record('refresh finds the charge at the bank instead of creating it again', $chRecovered['status'] === ChCharge::OPEN
    && $chStub->createCalls === $chCalls && $chRecovered['pixCopyPaste'] !== null, 'recovered', $chRecovered);
$chCancelled = $ch->cancel($bcId, $chLost['id']);
$t->record('an open charge can be cancelled', $chCancelled['status'] === ChCharge::CANCELLED, 'cancelled', $chCancelled);

$chResendInv = $chIssued('Synthetic resend payer', '11144477735', 900);
$chResend = $ch->create($bcId, $chResendInv, $chConn, 'pix', null, $chRevenue, $chKey . 'q');
unset($chStub->charges[$chResend['chargeId']]);
$fxDb->executeStatement('UPDATE *PREFIX*lfb_charges SET status = ? WHERE id = ?', ['requested', $chResend['id']]);
$chCalls = $chStub->createCalls;
$t->record('a requested charge that may still be in flight is not sent again',
    $ch->refresh($bcId, $chResend['id'])['status'] === 'requested' && $chStub->createCalls === $chCalls, 'in flight');
$fxDb->executeStatement('UPDATE *PREFIX*lfb_charges SET updated_at = ? WHERE id = ?', [time() - 600, $chResend['id']]);
$chResent = $ch->refresh($bcId, $chResend['id']);
$t->record('a charge that never reached the bank is sent once with the same id', $chResent['status'] === ChCharge::OPEN
    && $chResent['chargeId'] === $chResend['chargeId'] && $chStub->createCalls === $chCalls + 1, 'resent', $chResent);
$chStub->pay($chResend['chargeId'], 800);
$chShort = $ch->refresh($bcId, $chResend['id']);
$t->record('a payment of another amount is left for manual settlement', $chShort['status'] === ChCharge::PAID
    && $chShort['settlement'] === 'manual' && $chShort['settlementCode'] === 'charge_paid_amount_differs', 'short', $chShort);

$chOff = $chMake($bcMake([]));
$bcExpect('a connection whose provider app is disabled cannot charge', static fn() => $chOff->create($bcId, $chResendInv, $chConn, 'pix', null, $chRevenue, $chKey . 'o'), 'sync_connection_inactive');

$t->checkModule('a viewer cannot issue a charge over HTTP', $b, $chInv, 'POST', $bcBase . '/invoices/' . $chResendInv . '/charges',
    ['connectionId' => $chConn, 'method' => 'pix', 'counterAccountId' => $chRevenue, 'requestKey' => $chKey . 'h'], 403);
$t->checkModule('a viewer may list the charges of an invoice over HTTP', $b, $chInv, 'GET', $bcBase . '/invoices/' . $chInvoice . '/charges', null, 200,
    static fn(array $r): bool => count($r['charges'] ?? []) === 1);
$t->checkModule('an unknown charge is 404 over HTTP', $a, $chInv, 'POST', $bcBase . '/charges/999999999/refresh', [], 404);
