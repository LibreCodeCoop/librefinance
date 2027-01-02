<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// Refunds and disputes of paid charges. Required by tests/integration/domains/banking.php after the
// charges suite; shares its scope. The synthetic provider keeps its state in memory: no remote request.
if (!isset($t, $ch, $chConn, $chFirst, $chIssued, $chRevenue, $chTag, $chWorkflow, $bcRegistry)) {
    if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) !== __FILE__) {
        throw new \LogicException('banking-charge-refunds.php must be required by banking.php');
    }
    require __DIR__ . '/banking.php';
    exit(0);
}

use OCA\LibreFinance\Domain\Banking\ChargeRefundService as CrService;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext as CrContext;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeRefund as CrRefund;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeRequest as CrRequest;
use OCA\LibreFinance\Domain\Banking\Providers\ChargeReversals as CrReversals;
use OCA\LibreFinance\Domain\Banking\Providers\ProviderCharge as CrCharge;

$crStub = new class('lfsynthgateway', $bcStubApp) implements
    \OCA\LibreFinance\Domain\Banking\Providers\BankProviderInterface,
    \OCA\LibreFinance\Domain\Banking\Providers\ChargeProviderInterface,
    \OCA\LibreFinance\Domain\Banking\Providers\ChargeRefundProviderInterface {
    /** @var array<string,list<CrRefund>> */
    public array $refunds = [];
    /** @var array<string,array{0:string,1:int}> */
    public array $disputes = [];
    /** What the next refundCharge() does: '', 'lose' (done, answer lost), 'drop' (never arrives) or a code. */
    public string $next = '';
    public int $refundCalls = 0;
    public bool $down = false;
    public ?\Closure $onRead = null;
    public function __construct(private string $id, public string $app) {}
    public function appId(): string { return $this->app; }
    public function id(): string { return $this->id; }
    public function name(): string { return 'Synthetic gateway'; }
    public function fetch(CrContext $context, \DateTimeImmutable $from, \DateTimeImmutable $through): iterable {
        throw new \LogicException('no statement read in this slice');
    }
    public function chargeMethods(CrContext $context): array { return [CrRequest::PIX]; }
    public function createCharge(CrContext $context, CrRequest $request): CrCharge {
        return $this->charge($context, $request, null);
    }
    // Every charge is born paid: this suite starts where the payer has already paid.
    public function charge(CrContext $context, CrRequest $request, ?string $providerRef): CrCharge {
        return new CrCharge(CrCharge::PAID, $request->amountCents, 'GW' . $request->reference, null, null, null,
            $request->amountCents, time() - 3600);
    }
    public function cancelCharge(CrContext $context, CrRequest $request, ?string $providerRef): CrCharge {
        throw new \DomainException('charge_rejected');
    }
    public function refundableMethods(CrContext $context): array { return [CrRequest::PIX]; }
    public function refundCharge(CrContext $context, CrRequest $request, ?string $providerRef, string $refundId, int $amountCents): CrRefund {
        $this->refundCalls++;
        [$next, $this->next] = [$this->next, ''];
        if ($next !== '' && $next !== 'lose') {
            throw $next === 'drop' ? new \RuntimeException('timeout') : new \DomainException($next);
        }
        $refund = new CrRefund($refundId, $amountCents, CrRefund::REFUNDED, 'RF' . $this->refundCalls);
        $this->refunds[$request->chargeId][] = $refund;
        if ($next === 'lose') {
            throw new \RuntimeException('timeout after the refund was made');
        }
        return $refund;
    }
    public function chargeReversals(CrContext $context, CrRequest $request, ?string $providerRef): CrReversals {
        if ($this->down) {
            throw new \RuntimeException('provider down');
        }
        $state = new CrReversals($this->refunds[$request->chargeId] ?? [], ...($this->disputes[$request->chargeId] ?? []));
        [$hook, $this->onRead] = [$this->onRead, null];
        $hook === null || $hook();
        return $state;
    }
};
\OC::$server->get(\OCP\EventDispatcher\IEventDispatcher::class)->addListener(
    \OCA\LibreFinance\Domain\Banking\Providers\RegisterBankProvidersEvent::class,
    static function (\OCA\LibreFinance\Domain\Banking\Providers\RegisterBankProvidersEvent $event) use ($crStub): void {
        $event->register($crStub);
    });
$chRegistry = $bcRegistry->withEnabledApps([$bcStubApp]);
$crConnections = $bcMake([$bcStubApp]);
$crCharges = $chMake($crConnections);
$cr = new CrService(\OC::$server->get(\OCA\LibreFinance\PublicAPI\FinanceApi::class), $crConnections, $crCharges, $fxDb,
    \OC::$server->get(\OCP\IUserSession::class), \OC::$server->get(\OCP\AppFramework\Utility\ITimeFactory::class),
    \OC::$server->get(\OCP\Security\ISecureRandom::class), \OC::$server->get(\Psr\Log\LoggerInterface::class));
$bcActAs($a);
$crBank = (int)$t->check('create gateway account', $a, 'POST', $bcBase . '/accounts',
    ['code' => '19' . random_int(1000, 9999), 'name' => 'Synthetic gateway account', 'class' => 'asset', 'currency' => 'BRL', 'isBank' => true], 201)['id'];
$crConn = (int)$crConnections->create($bcId, $crBank, 'lfsynthgateway', 'BRL', 'lfsynthgateway/space-' . $bcId . '/account-' . $crBank)['id'];
$crPaid = static function (int $cents) use ($chIssued, $crCharges, $bcId, $crConn, $chRevenue, $chTag): array {
    static $n = 0;
    $n++;
    $invoice = $chIssued('Synthetic refund payer', '11144477735', $cents);
    $charge = $crCharges->create($bcId, $invoice, $crConn, 'pix', null, $chRevenue, 'crcharge' . $chTag . $n);
    return $crCharges->refresh($bcId, $charge['id']);
};
$crJournals = static fn(): int => (int)$fxDb->executeQuery('SELECT COUNT(*) FROM *PREFIX*lf_journals WHERE space_id = ?', [$bcId])->fetchOne();
$crKey = 'crkey' . $chTag;

// ---- authorization and validation --------------------------------------------
$crOne = $crPaid(10000);
$t->record('the charge starts paid and settled, with nothing to review', $crOne['settlement'] === 'settled'
    && $crOne['refundedCents'] === 0 && $crOne['dispute'] === null && $crOne['needsReview'] === false, 'paid', $crOne);
$crBefore = $crJournals();
$bcActAs($b);
$bcExpect('a viewer cannot refund a charge (bank.manage)', static fn() => $cr->refund($bcId, $crOne['id'], 100, 'Returned', $crKey), 'permission_denied');
$t->record('a viewer may list the refunds (bank.read)', $cr->refunds($bcId, $crOne['id'])['refunds'] === [], 'viewer');
$bcActAs($a);
$bcExpect('a refund of nothing is refused', static fn() => $cr->refund($bcId, $crOne['id'], 0, 'Returned', $crKey), 'charge_refund_amount_invalid');
$bcExpect('a refund needs a reason', static fn() => $cr->refund($bcId, $crOne['id'], 100, ' ', $crKey), 'charge_refund_reason_invalid');
$bcExpect('a refund needs a valid key', static fn() => $cr->refund($bcId, $crOne['id'], 100, 'Returned', 'x'), 'charge_request_key_invalid');
$bcExpect('more than was paid is refused', static fn() => $cr->refund($bcId, $crOne['id'], 10001, 'Returned', $crKey), 'charge_refund_amount_exceeded');
$bcExpect('a charge that was not paid cannot be refunded', static fn() => $cr->refund($bcId, $chRejected['id'], 100, 'Returned', $crKey), 'charge_not_paid');
$bcExpect('a provider without refunds is refused', static fn() => $cr->refund($bcId, $chFirst['id'], 100, 'Returned', $crKey), 'charge_refund_unsupported');
$crOther = (int)$t->check('create another space', $a, 'POST', '/spaces', ['name' => 'Refund other ' . $chTag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$bcExpect('a charge of another workspace is not found', static fn() => $cr->refund($crOther, $crOne['id'], 100, 'Returned', $crKey), 'charge_not_found');
$t->record('refused requests store nothing and never reach the provider', $crStub->refundCalls === 0
    && $cr->refunds($bcId, $crOne['id'])['refunds'] === [], 'calls ' . $crStub->refundCalls);
$t->record('a provider with charges only still answers a refresh', $cr->refreshCharge($bcId, $chFirst['id'])['status'] === CrCharge::PAID, 'plain');

// ---- refunds -------------------------------------------------------------------
$crFirst = $cr->refund($bcId, $crOne['id'], 3000, 'Returned item', $crKey);
$t->record('a partial refund is recorded with who asked and why', $crFirst['status'] === CrRefund::REFUNDED && $crFirst['amountCents'] === 3000
    && $crFirst['requestedBy'] === $a && $crFirst['reason'] === 'Returned item' && $crFirst['providerRef'] !== null, 'first', $crFirst);
$t->record('the same key replays without refunding twice', $cr->refund($bcId, $crOne['id'], 3000, 'Returned item', $crKey)['id'] === $crFirst['id']
    && $crStub->refundCalls === 1, 'calls ' . $crStub->refundCalls);
$bcExpect('the same key with another amount is a conflict', static fn() => $cr->refund($bcId, $crOne['id'], 3001, 'Returned item', $crKey), 'idempotency_conflict');
$bcExpect('only what is left can be refunded', static fn() => $cr->refund($bcId, $crOne['id'], 7001, 'Returned', $crKey . 'x'), 'charge_refund_amount_exceeded');
$crSeen = $cr->refreshCharge($bcId, $crOne['id']);
$t->record('the charge shows what was returned and asks for review', $crSeen['refundedCents'] === 3000 && $crSeen['needsReview'] === true
    && $crSeen['status'] === CrCharge::PAID, 'seen', $crSeen);

$crStub->next = 'charge_refund_rejected';
$crRefused = $cr->refund($bcId, $crOne['id'], 7000, 'Returned', $crKey . 'r');
$t->record('a refund the provider refuses is failed', $crRefused['status'] === CrRefund::FAILED && $crRefused['failureCode'] === 'charge_refund_rejected', 'refused', $crRefused);

$crStub->next = 'lose';
$crLost = $cr->refund($bcId, $crOne['id'], 2000, 'Returned', $crKey . 'l');
$crCalls = $crStub->refundCalls;
$t->record('a lost answer stays processing', $crLost['status'] === CrRefund::PROCESSING && $crLost['failureCode'] === 'charge_refund_unconfirmed', 'lost', $crLost);
$fxDb->executeStatement('UPDATE *PREFIX*lfb_charge_refunds SET updated_at = ? WHERE id = ?', [time() - 600, $crLost['id']]);
$crFound = $cr->refresh($bcId, $crOne['id'], $crLost['id']);
$t->record('checking finds the refund instead of making it again', $crFound['status'] === CrRefund::REFUNDED && $crFound['failureCode'] === null
    && $crStub->refundCalls === $crCalls, 'found', $crFound);

$crStub->next = 'drop';
$crDropped = $cr->refund($bcId, $crOne['id'], 4000, 'Returned', $crKey . 'd');
$bcExpect('a refund without an answer holds its amount back', static fn() => $cr->refund($bcId, $crOne['id'], 1001, 'Returned', $crKey . 'e'), 'charge_refund_amount_exceeded');
$crCalls = $crStub->refundCalls;
$t->record('a refund that may be on its way is not sent again', $cr->refresh($bcId, $crOne['id'], $crDropped['id'])['status'] === CrRefund::PROCESSING
    && $crStub->refundCalls === $crCalls, 'in flight');
$crAge = static fn() => $fxDb->executeStatement('UPDATE *PREFIX*lfb_charge_refunds SET updated_at = ? WHERE id = ?', [time() - 600, $crDropped['id']]);
$crAge();
$crStub->next = 'charge_rate_limited';
$bcExpect('a throttled resend is reported', static fn() => $cr->refresh($bcId, $crOne['id'], $crDropped['id']), 'charge_rate_limited');
$t->record('a throttled resend keeps the refund pending', $cr->refunds($bcId, $crOne['id'])['refunds'][0]['status'] === CrRefund::PROCESSING, 'pending');
$crResent = $cr->refresh($bcId, $crOne['id'], $crDropped['id']);
$t->record('a refund that never arrived is sent once with the same id', $crResent['status'] === CrRefund::REFUNDED
    && $crResent['refundId'] === $crDropped['refundId'] && end($crStub->refunds[$crOne['chargeId']])->refundId === $crDropped['refundId'], 'resent', $crResent);
$crCalls = $crStub->refundCalls;
$t->record('a final refund is never sent again', $cr->refresh($bcId, $crOne['id'], $crDropped['id'])['status'] === CrRefund::REFUNDED
    && $crStub->refundCalls === $crCalls, 'final');

// Two people refund the whole charge: the second request is recorded between the read and the write of the first.
$crTwo = $crPaid(5000);
$crInner = null;
$crStub->onRead = static function () use ($cr, $bcId, $crTwo, $crKey, &$crInner): void {
    $crInner = $cr->refund($bcId, $crTwo['id'], 5000, 'Second person', $crKey . 'two');
};
$bcExpect('concurrent refunds never pass the amount paid', static fn() => $cr->refund($bcId, $crTwo['id'], 5000, 'First person', $crKey . 'one'), 'charge_refund_amount_exceeded');
$t->record('exactly one of the concurrent refunds was made', $crInner['status'] === CrRefund::REFUNDED && count($crStub->refunds[$crTwo['chargeId']]) === 1, 'one');

// ---- what happened at the provider ------------------------------------------------
$crThree = $crPaid(8000);
$crStub->refunds[$crThree['chargeId']] = [new CrRefund(null, 8000, CrRefund::REFUNDED, 'PANEL1')];
$crFour = $crPaid(6000);
$crStub->disputes[$crFour['chargeId']] = [CrReversals::DISPUTE_OPEN, 6000];
$crState = static fn(array $c): array => current(array_filter($crCharges->forInvoice($bcId, $c['invoiceId'])['charges'], static fn(array $r): bool => $r['id'] === $c['id']));
$crMark = $crJournals();
\OC::$server->get(\OCP\IUserSession::class)->setUser(null);
$crChecked = $cr->checkDue($bcId, $crConn);
$crRepeat = $cr->checkDue($bcId, $crConn);
$bcActAs($a);
$t->record('the unattended check sees a refund made in the provider panel', $crChecked >= 2 && $crState($crThree)['refundedCents'] === 8000
    && $crState($crThree)['needsReview'] === true, 'panel', $crState($crThree));
$t->record('the unattended check sees an open dispute', $crState($crFour)['dispute'] === 'open' && $crState($crFour)['disputedCents'] === 6000
    && $crState($crFour)['needsReview'] === true, 'dispute', $crState($crFour));
$t->record('a charge just checked waits for the next day', $crRepeat === 0, 'repeat ' . $crRepeat);
$bcExpect('a disputed charge cannot also be refunded', static fn() => $cr->refund($bcId, $crFour['id'], 100, 'Returned', $crKey . 'q'), 'charge_disputed');
$crStub->disputes[$crFour['chargeId']] = [CrReversals::DISPUTE_WON, 6000];
$t->record('a dispute that was won needs no review', $cr->refreshCharge($bcId, $crFour['id'])['needsReview'] === false, 'won');
$crStub->disputes[$crFour['chargeId']] = [CrReversals::DISPUTE_LOST, 6000];
$t->record('a dispute that was lost needs review', $cr->refreshCharge($bcId, $crFour['id'])['needsReview'] === true, 'lost');

$crStub->down = true;
$bcExpect('a provider that is down is reported', static fn() => $cr->refreshCharge($bcId, $crFour['id']), 'charge_provider_unavailable');
$t->record('a provider that is down is tried again the next day, keeping what is known', $cr->checkDue($bcId, $crConn, 0) === 0
    && $cr->checkDue($bcId, $crConn) === 0 && $crState($crFour)['dispute'] === 'lost', 'down');
$crStub->down = false;
$crStub->refunds[$crFour['chargeId']] = [new CrRefund(null, 6001, CrRefund::REFUNDED, 'PANEL2')];
$bcExpect('a provider that reports more than was paid is not trusted', static fn() => $cr->refreshCharge($bcId, $crFour['id']), 'charge_provider_unavailable');
$t->record('refunds and disputes never post to the ledger by themselves', $crJournals() === $crMark, 'journals ' . $crMark);

// A person reverses the receipt: the books agree with the provider again.
$crAllocation = (int)\OC::$server->get(\OCA\LibreFinance\Domain\Invoicing\InvoiceService::class)->show($bcId, $crThree['invoiceId'])['allocations'][0]['id'];
$chWorkflow->reverseInvoicePayment($bcId, $crThree['invoiceId'], $crAllocation, 'Refunded at the provider', 'crrev' . $chTag . 'xxxxxx');
$t->record('reversing the receipt ends the review', $crState($crThree)['needsReview'] === false && $crState($crThree)['refundedCents'] === 8000, 'reviewed', $crState($crThree));

// ---- HTTP ------------------------------------------------------------------------
$crUrl = $bcBase . '/charges/' . $crOne['id'] . '/refunds';
$t->checkModule('a viewer cannot refund over HTTP', $b, $chInv, 'POST', $crUrl, ['amountCents' => 100, 'reason' => 'x', 'requestKey' => $crKey . 'h'], 403);
$t->checkModule('a viewer may list refunds over HTTP', $b, $chInv, 'GET', $crUrl, null, 200, static fn(array $r): bool => count($r['refunds'] ?? []) === 4);
$t->checkModule('an unknown charge is 404 over HTTP when refunding', $a, $chInv, 'POST', $bcBase . '/charges/999999999/refunds',
    ['amountCents' => 100, 'reason' => 'x', 'requestKey' => $crKey . 'h'], 404);
$t->checkModule('an unknown refund is 404 over HTTP', $a, $chInv, 'POST', $crUrl . '/999999999/refresh', [], 404);
