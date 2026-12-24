<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// Payment batches (lotes de pagamento). Required by tests/integration/domains/banking.php after the
// Pix refund checks; shares its scope ($t, $a, $b, $app, $fxDb, $fxSpace, $bcMake, $bcStubApp,
// $bcRegistry, $bcActAs, $bcExpect). The bank is the shared in-memory FakeOutboundPaymentProvider:
// no remote request is ever made and no money moves.
if (!isset($t, $fxSpace, $bcMake, $bcStubApp, $bcRegistry, $bcActAs, $bcExpect, $fxDb)) {
    if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) !== __FILE__) {
        throw new \LogicException('banking-payment-batches.php must be required by banking.php');
    }
    require __DIR__ . '/banking.php';
    exit(0);
}

use OCA\LibreFinance\Domain\Banking\PaymentBatchExecutor as PbExecutor;
use OCA\LibreFinance\Domain\Banking\PaymentBatchService as PbService;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext as PbContext;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPayment as PbPayment;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentException as PbE;
use OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentResult as PbResult;
use OCA\LibreFinance\Domain\Banking\Providers\PixKeyOwner as PbOwner;
use OCA\LibreFinance\Tests\Unit\Domain\Banking\Providers\FakeOutboundPaymentProvider as PbFake;

require_once dirname(__DIR__, 2) . '/php/Unit/Domain/Banking/Providers/FakeOutboundPaymentProvider.php';

$pbCpf = '52998224725';
$pbFake = new PbFake(keys: ['cpf:' . $pbCpf => new PbOwner('cpf', $pbCpf, 'Cooperada Sintetica', '***.982.247-**', '00000000')]);
$pbStub = new class('lfsynthpay', $bcStubApp, $pbFake) implements
    \OCA\LibreFinance\Domain\Banking\Providers\BankProviderInterface,
    \OCA\LibreFinance\Domain\Banking\Providers\OutboundPaymentProviderInterface {
    public function __construct(private string $id, public string $app, public PbFake $bank) {}
    public function appId(): string { return $this->app; }
    public function id(): string { return $this->id; }
    public function name(): string { return 'Synthetic paying bank'; }
    public function fetch(PbContext $context, \DateTimeImmutable $from, \DateTimeImmutable $through): iterable {
        throw new \LogicException('no statement read in this slice');
    }
    public function outboundCapabilities(PbContext $context): array { return $this->bank->outboundCapabilities($context); }
    public function lookupPixKey(PbContext $context, string $keyType, string $key): PbOwner { return $this->bank->lookupPixKey($context, $keyType, $key); }
    public function sendPayment(PbContext $context, PbPayment $payment): PbResult { return $this->bank->sendPayment($context, $payment); }
    /** When set (slow bank test), each status read is recorded and takes 25 s of this clock. */
    public ?object $slowClock = null;
    /** @var list<string> */
    public array $asked = [];
    public function paymentStatus(PbContext $context, string $requestKey, ?string $bankReference): PbResult {
        if ($this->slowClock !== null) {
            $this->asked[] = $requestKey;
            $this->slowClock->offset += 25;
        }
        return $this->bank->paymentStatus($context, $requestKey, $bankReference);
    }
    public function receipt(PbContext $context, string $bankReference): ?\OCA\LibreFinance\Domain\Banking\Providers\PaymentReceipt { return $this->bank->receipt($context, $bankReference); }
};
\OC::$server->get(\OCP\EventDispatcher\IEventDispatcher::class)->addListener(
    \OCA\LibreFinance\Domain\Banking\Providers\RegisterBankProvidersEvent::class,
    static function (\OCA\LibreFinance\Domain\Banking\Providers\RegisterBankProvidersEvent $event) use ($pbStub): void {
        $event->register($pbStub);
    });

[$pbId, $pbBase, $pbCodes] = $fxSpace('payment batches');
$pbBank = $pbCodes['1000'];
$pbExpense = $pbCodes['5000'];
$t->check('grant B manager for payment batches', $a, 'POST', $pbBase . '/members', ['uid' => $b, 'role' => 'manager'], 200);
$pbRegistry = $bcRegistry->withEnabledApps([$bcStubApp]);
$pbConnections = $bcMake([$bcStubApp]);
$pbTime = \OC::$server->get(\OCP\AppFramework\Utility\ITimeFactory::class);
$pbSession = \OC::$server->get(\OCP\IUserSession::class);
$pbSvc = new PbService(\OC::$server->get(\OCA\LibreFinance\PublicAPI\FinanceApi::class), $pbConnections, $pbRegistry,
    $fxDb, $pbSession, $pbTime, \OC::$server->get(\OCP\Security\ISecureRandom::class),
    \OC::$server->get(\OCP\BackgroundJob\IJobList::class));
$pbRun = new PbExecutor($pbSvc, $pbConnections, $pbRegistry,
    \OC::$server->get(\OCA\LibreFinance\Service\PaymentWorkflowService::class),
    \OC::$server->get(\OCA\LibreFinance\PublicAPI\FinanceApi::class), $fxDb, $pbSession,
    \OC::$server->get(\OCP\IUserManager::class), $pbTime, \OC::$server->get(\OCP\Security\ISecureRandom::class));
$bcActAs($a);
$pbConn = (int)$pbConnections->create($pbId, $pbBank, 'lfsynthpay', 'BRL', 'lfsynthpay/space-' . $pbId . '/account-' . $pbBank)['id'];
$pbObligations = \OC::$server->get(\OCA\LibreFinance\Domain\Obligations\ObligationService::class);
$pbToday = \OC::$server->get(\OCA\LibreFinance\Domain\Banking\BankCalendar::class)->today($pbId, 'lfsynthpay');
$pbTag = bin2hex(random_bytes(4));
$pbPayable = static fn(string $ref, int $amount): int => (int)$pbObligations->create($pbId, 'payable',
    'Producao sintetica ' . $ref, 'PB-' . $pbTag . '-' . $ref, $amount, $pbToday, $pbToday)['id'];
$pbOb1 = $pbPayable('1', 150000);
$pbKey = ['method' => 'pix_key', 'keyType' => 'cpf', 'key' => $pbCpf];
$pbTed = ['method' => 'ted', 'ispb' => '00000000', 'bankCode' => '001', 'branch' => '1234', 'account' => '567890',
    'accountDigit' => '1', 'accountType' => 'checking', 'holderName' => 'Fornecedor Sintetico', 'holderTaxId' => $pbCpf];
$pbUnknownKey = ['method' => 'pix_key', 'keyType' => 'email', 'key' => 'ninguem@example.org'];
$pbPast = $pbTime->getTime() - 60;
$pbItems = [
    ['destination' => $pbKey, 'obligationId' => $pbOb1, 'counterAccountId' => $pbExpense, 'description' => 'Producao', 'payeeTaxId' => $pbCpf],
    ['destination' => $pbTed, 'amountCents' => 2000, 'description' => 'Fornecedor'],
    ['destination' => $pbUnknownKey, 'amountCents' => 300],
];
$pbItem = static fn(array $batch, int $position): array => $batch['items'][$position];
$pbStatus = static fn(array $batch): array => array_column($batch['items'], 'status');

// --- preparation, validation and authorization ---
$bcActAs($b);
$t->record('a manager cannot set approval rules (owner only)', (static function () use ($pbSvc, $pbId): bool {
    try {
        $pbSvc->setRule($pbId, 0, 2, null, false, []);
        return false;
    } catch (\DomainException $e) {
        return $e->getMessage() === 'permission_denied';
    }
})(), 'rules');
$bcActAs($a);
$bcExpect('an empty batch is refused', static fn() => $pbSvc->create($pbId, $pbConn, 'Vazio', $pbPast, false, []), 'payment_batch_empty');
$bcExpect('more than 1000 items are refused', static fn() => $pbSvc->create($pbId, $pbConn, 'Grande', $pbPast, false,
    array_fill(0, 1001, ['destination' => $pbKey, 'amountCents' => 1])), 'payment_batch_too_large');
$bcExpect('an invalid Pix key is refused', static fn() => $pbSvc->create($pbId, $pbConn, 'Chave', $pbPast, false,
    [['destination' => ['method' => 'pix_key', 'keyType' => 'cpf', 'key' => '12345678900'], 'amountCents' => 1]]), 'invalid_pix_key');
$bcExpect('a payable needs the counter account of its settlement', static fn() => $pbSvc->create($pbId, $pbConn, 'Sem conta', $pbPast, false,
    [['destination' => $pbKey, 'obligationId' => $pbOb1]]), 'payment_counter_account_required');
$bcExpect('more than the open amount is refused', static fn() => $pbSvc->create($pbId, $pbConn, 'Demais', $pbPast, false,
    [['destination' => $pbKey, 'obligationId' => $pbOb1, 'counterAccountId' => $pbExpense, 'amountCents' => 150001]]), 'payment_amount_exceeds_payable');
$bcExpect('a payable listed twice is refused', static fn() => $pbSvc->create($pbId, $pbConn, 'Duplo', $pbPast, false,
    [['destination' => $pbKey, 'obligationId' => $pbOb1, 'counterAccountId' => $pbExpense],
     ['destination' => $pbKey, 'obligationId' => $pbOb1, 'counterAccountId' => $pbExpense]]), 'payable_duplicated');
$bcExpect('a connection without outbound payments is refused', static fn() => $pbSvc->create($pbId,
    (int)$pbConnections->create($pbId, $pbCodes['1000'], 'lfsynthbank', 'BRL', 'lfsynthbank/space-' . $pbId . '/account-' . $pbBank)['id'],
    'Sem envio', $pbPast, false, [['destination' => $pbKey, 'amountCents' => 1]]), 'payments_unsupported');

$pbBatch = $pbSvc->create($pbId, $pbConn, 'Producao dezembro', $pbPast, false, $pbItems);
$t->record('a draft batch defaults the payable amount and contact and keeps a request key per item',
    $pbBatch['status'] === 'draft' && $pbBatch['itemCount'] === 3 && $pbBatch['totalCents'] === 152300
    && $pbItem($pbBatch, 0)['amountCents'] === 150000 && $pbItem($pbBatch, 0)['destinationMasked'] === '***.982.247-**'
    && preg_match('/^LFP[A-Za-z0-9]{32}$/', $pbItem($pbBatch, 0)['requestKey']) === 1
    && count(array_unique(array_column($pbBatch['items'], 'requestKey'))) === 3
    && $pbBatch['contentHash'] === null && $pbBatch['source'] === 'manual', 'draft', $pbBatch);
$bcExpect('a payable already in another batch is refused', static fn() => $pbSvc->create($pbId, $pbConn, 'Outro', $pbPast, false,
    [['destination' => $pbKey, 'obligationId' => $pbOb1, 'counterAccountId' => $pbExpense]]), 'payable_in_other_batch');
$bcExpect('a draft cannot be approved', static fn() => $pbSvc->approve($pbId, $pbBatch['id'], str_repeat('0', 64)), 'payment_batch_state_conflict');
$bcExpect('a stale version cannot be submitted', static fn() => $pbSvc->submit($pbId, $pbBatch['id'], $pbBatch['version'] + 1), 'payment_batch_version_conflict');
$pbBatch = $pbSvc->submit($pbId, $pbBatch['id'], $pbBatch['version']);
$t->record('submitting freezes a content hash', $pbBatch['status'] === 'pending_approval'
    && preg_match('/^[0-9a-f]{64}$/', (string)$pbBatch['contentHash']) === 1 && $pbBatch['requiredApprovals'] === 1
    && $pbBatch['canApprove'] === false, 'submitted', $pbBatch);
$bcExpect('the preparer cannot approve under the default rule', static fn() => $pbSvc->approve($pbId, $pbBatch['id'], $pbBatch['contentHash']),
    'payment_preparer_cannot_approve');
$bcActAs($b);
$bcExpect('an approval of other content is refused', static fn() => $pbSvc->approve($pbId, $pbBatch['id'], str_repeat('a', 64)), 'payment_batch_changed');
$pbApproved = $pbSvc->approve($pbId, $pbBatch['id'], $pbBatch['contentHash']);
$t->record('one approver who is not the preparer approves', $pbApproved['status'] === 'approved'
    && $pbApproved['approvals'][0]['userId'] === $b, 'approved', $pbApproved);

// Any change after approval invalidates it.
$bcActAs($a);
$pbEdited = $pbSvc->update($pbId, $pbBatch['id'], $pbApproved['version'], 'Producao dezembro', $pbPast, false, $pbItems);
$t->record('editing an approved batch takes it back to draft without approvals', $pbEdited['status'] === 'draft'
    && $pbEdited['approvals'] === [] && $pbEdited['contentHash'] === null
    && $pbItem($pbEdited, 0)['requestKey'] !== $pbItem($pbApproved, 0)['requestKey'], 'edited', $pbEdited);
$pbBatch = $pbSvc->submit($pbId, $pbEdited['id'], $pbEdited['version']);
$t->record('the old approval does not count for the new submission', $pbBatch['approvals'] === []
    && $pbBatch['status'] === 'pending_approval', 'resubmitted', $pbBatch);
$bcActAs($b);
$pbBatch = $pbSvc->approve($pbId, $pbBatch['id'], $pbBatch['contentHash']);
$bcActAs($a);

// --- execution: leases, outcomes, settlement ---
$fxDb->executeStatement('UPDATE *PREFIX*lf_payment_batches SET locked_until = ? WHERE id = ?', [$pbTime->getTime() + 600, $pbBatch['id']]);
$pbHeld = $pbRun->runDue();
$t->record('a batch leased by another run is not touched', $pbFake->sendCalls === 0 && $pbHeld['batches'] === 0, 'held', $pbHeld);
$fxDb->executeStatement('UPDATE *PREFIX*lf_payment_batches SET locked_until = NULL WHERE id = ?', [$pbBatch['id']]);
$pbFirst = $pbRun->runDue();
$pbAfter = $pbSvc->show($pbId, $pbBatch['id']);
$t->record('the job sends each item once: Pix paid, TED sent, unknown key failed',
    $pbFirst['sent'] === 2 && $pbFake->sendCalls === 3 && $pbStatus($pbAfter) === ['paid', 'sent', 'failed']
    && $pbItem($pbAfter, 2)['failureCode'] === 'pix_key_not_found' && $pbAfter['status'] === 'executing'
    && $pbFake->paidCount() === 1, 'run', [$pbFirst, $pbAfter]);
$pbLastRun = (int)$fxDb->executeQuery('SELECT last_run_at FROM *PREFIX*lf_payment_batches WHERE id = ?', [$pbBatch['id']])->fetchOne();
$t->record('the run records when it last held the batch (least recently run batches go first)',
    $pbLastRun > 0 && abs($pbTime->getTime() - $pbLastRun) <= 60, 'last run', ['lastRunAt' => $pbLastRun]);
$pbSettled = $pbItem($pbAfter, 0);
$t->record('the paid payable is settled on the bank account with a receipt', $pbSettled['settledJournalId'] !== null
    && $pbSettled['settlementError'] === null && $pbSettled['receiptNumber'] !== null
    && $pbObligations->show($pbId, $pbOb1)['obligation']['status'] === 'settled', 'settled', $pbSettled);
$pbRun->runDue();
$t->record('a second run never sends again and only asks the bank', $pbFake->sendCalls === 3
    && $pbStatus($pbSvc->show($pbId, $pbBatch['id'])) === ['paid', 'sent', 'failed'], 'again');
$pbFake->settle($pbItem($pbAfter, 1)['requestKey']);
$pbDone = $pbRun->refresh($pbId, $pbBatch['id']);
$t->record('refresh takes the TED as paid and closes the batch with its failure', $pbStatus($pbDone) === ['paid', 'paid', 'failed']
    && $pbDone['status'] === 'completed_with_failures' && $pbDone['completedAt'] !== null, 'done', $pbDone);
$pbJournals = (int)$fxDb->executeQuery('SELECT COUNT(*) FROM *PREFIX*lf_journals WHERE space_id = ? AND external_key = ?',
    [$pbId, 'lfpay:' . PbExecutor::operationKey($pbSettled['requestKey'])])->fetchOne();
$t->record('settlement is idempotent: one journal per paid item', $pbJournals === 1
    && $pbItem($pbDone, 0)['settledJournalId'] === $pbSettled['settledJournalId'], 'journals ' . $pbJournals);
$bcExpect('a finished batch cannot be cancelled', static fn() => $pbSvc->cancel($pbId, $pbBatch['id'], $pbDone['version']), 'payment_batch_state_conflict');

// Unknown outcome: resolved by asking the bank, never by a second send.
$pbAuto = static function (array $items, bool $bankScheduling = false, ?int $when = null) use ($pbSvc, $pbId, $pbConn, $pbPast, $bcActAs, $a, $b): array {
    $bcActAs($a);
    $batch = $pbSvc->create($pbId, $pbConn, 'Lote sintetico', $when ?? $pbPast, $bankScheduling, $items);
    $batch = $pbSvc->submit($pbId, $batch['id'], $batch['version']);
    $bcActAs($b);
    $batch = $pbSvc->approve($pbId, $batch['id'], $batch['contentHash']);
    $bcActAs($a);
    return $batch;
};
$pbU = $pbAuto([['destination' => $pbKey, 'amountCents' => 700]]);
$pbFake->failNextSend(PbE::PAYMENT_UNKNOWN, true);
$pbCalls = $pbFake->sendCalls;
$pbRun->runDue();
$pbUAfter = $pbSvc->show($pbId, $pbU['id']);
$t->record('an unknown outcome stays unknown', $pbStatus($pbUAfter) === ['unknown'] && $pbFake->sendCalls === $pbCalls + 1, 'unknown', $pbUAfter);
$pbRun->runDue();
$t->record('the next run resolves it by status without sending again', $pbStatus($pbSvc->show($pbId, $pbU['id'])) === ['paid']
    && $pbFake->sendCalls === $pbCalls + 1, 'resolved');

// Rate limit: the run stops and the next one continues with the same keys.
$pbR = $pbAuto([['destination' => $pbKey, 'amountCents' => 101], ['destination' => $pbKey, 'amountCents' => 102]]);
$pbFake->failNextSend(PbE::PAYMENT_RATE_LIMITED);
$pbRun->runDue();
$pbRAfter = $pbSvc->show($pbId, $pbR['id']);
$t->record('a rate limit stops the run and keeps the items pending', $pbStatus($pbRAfter) === ['pending', 'pending']
    && $pbRAfter['lastError'] === 'payment_rate_limited' && $pbItem($pbRAfter, 0)['attempts'] === 1, 'limited', $pbRAfter);
$pbRun->runDue();
$pbRDone = $pbSvc->show($pbId, $pbR['id']);
$t->record('the next run pays both with their own keys', $pbStatus($pbRDone) === ['paid', 'paid'] && $pbRDone['status'] === 'completed'
    && $pbRDone['lastError'] === null && $pbItem($pbRDone, 0)['requestKey'] === $pbItem($pbRAfter, 0)['requestKey'], 'continued', $pbRDone);

// An item marked sent whose call never reached the bank (interrupted run) is resent with the same key.
$pbI = $pbAuto([['destination' => $pbKey, 'amountCents' => 103]]);
$fxDb->executeStatement('UPDATE *PREFIX*lf_payment_batches SET status = ? WHERE id = ?', ['executing', $pbI['id']]);
$fxDb->executeStatement('UPDATE *PREFIX*lf_payment_batch_items SET status = ? WHERE batch_id = ?', ['sent', $pbI['id']]);
$pbCalls = $pbFake->sendCalls;
$pbRun->runDue();
$pbIAfter = $pbSvc->show($pbId, $pbI['id']);
$t->record('an interrupted send is found missing at the bank and sent once with the same key',
    $pbStatus($pbIAfter) === ['paid'] && $pbFake->sendCalls === $pbCalls + 1
    && $pbFake->sentPayment($pbItem($pbI, 0)['requestKey']) !== null, 'recovered', $pbIAfter);

// Scheduling: a future batch waits; with bank scheduling a later day goes to the bank with its date.
$pbLater = $pbAuto([['destination' => $pbKey, 'amountCents' => 104]], false, $pbTime->getTime() + 3 * 86400);
$pbCalls = $pbFake->sendCalls;
$pbRun->runDue();
$t->record('a batch scheduled for later is not sent before its time', $pbSvc->show($pbId, $pbLater['id'])['status'] === 'approved'
    && $pbFake->sendCalls === $pbCalls, 'waiting');
$pbBankDay = $pbAuto([['destination' => $pbKey, 'amountCents' => 105]], true, $pbTime->getTime() + 3 * 86400);
$pbRun->runDue();
$pbBankAfter = $pbSvc->show($pbId, $pbBankDay['id']);
$pbSentBank = $pbFake->sentPayment($pbItem($pbBankAfter, 0)['requestKey']);
$t->record('bank scheduling hands a later day to the bank with that date', $pbStatus($pbBankAfter) === ['processing']
    && $pbSentBank !== null && $pbSentBank->scheduledFor !== null
    && $pbSentBank->scheduledFor->format('Y-m-d') === \OC::$server->get(\OCA\LibreFinance\Domain\Banking\BankCalendar::class)
        ->dateOf($pbTime->getTime() + 3 * 86400, $pbId, 'lfsynthpay'), 'bank', $pbBankAfter);

// Tampering with an approved batch is caught before anything is sent.
$fxDb->executeStatement('UPDATE *PREFIX*lf_payment_batches SET scheduled_at = ? WHERE id = ?', [$pbPast, $pbLater['id']]);
$pbRun->runDue();
$pbTampered = $pbSvc->show($pbId, $pbLater['id']);
$t->record('a changed approved batch goes back to draft and sends nothing', $pbTampered['status'] === 'draft'
    && $pbTampered['lastError'] === 'payment_batch_changed' && $pbFake->sendCalls === $pbCalls + 1, 'tampered', $pbTampered);

// Cancel: before execution everything; while executing only what was not sent.
$pbC = $pbAuto([['destination' => $pbKey, 'amountCents' => 106]], false, $pbTime->getTime() + 86400);
$pbCancelled = $pbSvc->cancel($pbId, $pbC['id'], $pbC['version']);
$t->record('cancelling an approved batch cancels every item', $pbCancelled['status'] === 'cancelled'
    && $pbStatus($pbCancelled) === ['cancelled'] && $pbCancelled['cancelledBy'] === $a, 'cancelled', $pbCancelled);
$pbE = $pbAuto([['destination' => $pbTed, 'amountCents' => 107], ['destination' => $pbKey, 'amountCents' => 108]]);
$pbFake->failNextSend(PbE::PAYMENT_RATE_LIMITED);
$pbRun->runDue();
$pbE = $pbSvc->show($pbId, $pbE['id']);
$pbFake->failNextSend(PbE::PAYMENT_NOT_SENT);
$pbRun->runDue();
$pbE = $pbSvc->show($pbId, $pbE['id']);
$t->record('an executing batch keeps going after a send that never reached the bank', $pbE['status'] === 'executing'
    && $pbStatus($pbE) === ['pending', 'paid'], 'executing', $pbE);
$pbE = $pbSvc->cancel($pbId, $pbE['id'], $pbE['version']);
$t->record('cancelling an executing batch cancels only unsent items and closes it',
    $pbStatus($pbE) === ['cancelled', 'paid'] && $pbE['status'] === 'completed_with_failures', 'partial', $pbE);

// A paused connection sends nothing; the batch waits with the reason and goes on once resumed.
$pbP = $pbAuto([['destination' => $pbKey, 'amountCents' => 110]]);
$pbPaused = $pbConnections->pause($pbId, $pbConn, 1);
$pbRun->runDue();
$pbPAfter = $pbSvc->show($pbId, $pbP['id']);
$t->record('a paused connection keeps an approved batch waiting', $pbPAfter['status'] === 'approved'
    && $pbPAfter['lastError'] === 'sync_connection_inactive' && $pbStatus($pbPAfter) === ['pending'], 'paused', $pbPAfter);
$pbConnections->resume($pbId, $pbConn, (int)$pbPaused['version']);
$pbRun->runDue();
$t->record('once resumed the batch is paid', $pbStatus($pbSvc->show($pbId, $pbP['id'])) === ['paid'], 'resumed');

// A slow bank: following a large batch honours the run deadline (the lease is never outlived) and the next
// run asks first about the items the previous one did not reach. Each status read takes 25 s of a clock
// that only this executor sees; a refresh may run 60 s.
$pbS = $pbAuto(array_map(static fn(int $n): array => ['destination' => $pbTed, 'amountCents' => 120 + $n], range(1, 5)));
$pbRun->runDue();
$pbS = $pbSvc->show($pbId, $pbS['id']);
$pbSlowClock = new class extends \OC\AppFramework\Utility\TimeFactory {
    public int $offset = 0;
    public function getTime(): int { return parent::getTime() + $this->offset; }
    public function now(): \DateTimeImmutable { return parent::now()->modify('+' . $this->offset . ' seconds'); }
};
$pbSlowRun = new PbExecutor($pbSvc, $pbConnections, $pbRegistry,
    \OC::$server->get(\OCA\LibreFinance\Service\PaymentWorkflowService::class),
    \OC::$server->get(\OCA\LibreFinance\PublicAPI\FinanceApi::class), $fxDb, $pbSession,
    \OC::$server->get(\OCP\IUserManager::class), $pbSlowClock, \OC::$server->get(\OCP\Security\ISecureRandom::class));
$pbStub->slowClock = $pbSlowClock;
$pbKeys = array_column($pbS['items'], 'requestKey');
$pbSlowRun->refresh($pbId, $pbS['id']);
$t->record('a slow bank stops the status reads at the run deadline', $pbStub->asked === array_slice($pbKeys, 0, 3)
    && $pbStatus($pbSvc->show($pbId, $pbS['id'])) === ['sent', 'sent', 'sent', 'sent', 'sent'], 'deadline', $pbStub->asked);
$pbLease = $fxDb->executeQuery('SELECT lock_token, locked_until FROM *PREFIX*lf_payment_batches WHERE id = ?', [$pbS['id']])->fetchAssociative();
$t->record('the lease is released when the deadline stops the run', $pbLease['lock_token'] === null && $pbLease['locked_until'] === null, 'released', $pbLease);
$pbStub->asked = [];
$pbSlowRun->refresh($pbId, $pbS['id']);
$t->record('the next run asks first about the items not reached', $pbStub->asked === [$pbKeys[3], $pbKeys[4], $pbKeys[0]], 'rotation', $pbStub->asked);
$pbStub->slowClock = null;
foreach ($pbKeys as $pbK) {
    $pbFake->settle($pbK);
}
$pbRun->runDue();
$t->record('a normal run then closes the slow batch', $pbSvc->show($pbId, $pbS['id'])['status'] === 'completed', 'closed');

// --- approval rules ---
$bcExpect('an exempt user must be a workspace member', static fn() => $pbSvc->setRule($pbId, 0, 1, null, false, ['lfnotamember' . $pbTag]),
    'payment_rule_exempt_not_member');
$pbGlobal = $pbSvc->setRule($pbId, 0, 1, 100000, false, [$a]);
$t->record('the owner sets the global rule with an exempt user', $pbGlobal['connectionId'] === null
    && $pbGlobal['exemptUserIds'] === [$a] && $pbGlobal['twoApprovalsFromCents'] === 100000, 'global', $pbGlobal);
$pbOwn = $pbSvc->create($pbId, $pbConn, 'Lote do isento', $pbPast, false, [['destination' => $pbKey, 'amountCents' => 500000]]);
$pbOwn = $pbSvc->submit($pbId, $pbOwn['id'], $pbOwn['version']);
$t->record('an exempt preparer may approve alone, also above the two-approver threshold', $pbOwn['canApprove'] === true
    && $pbOwn['requiredApprovals'] === 2 && $pbSvc->approve($pbId, $pbOwn['id'], $pbOwn['contentHash'])['status'] === 'approved', 'exempt');
$pbOverride = $pbSvc->setRule($pbId, $pbConn, 2, null, false, []);
$pbStrict = $pbSvc->create($pbId, $pbConn, 'Lote da conexao', $pbPast, false, [['destination' => $pbKey, 'amountCents' => 10]]);
$pbStrict = $pbSvc->submit($pbId, $pbStrict['id'], $pbStrict['version']);
$t->record('a connection rule overrides the global rule and its exemptions', $pbStrict['rule']['scope'] === 'connection'
    && $pbStrict['requiredApprovals'] === 2 && $pbStrict['canApprove'] === false, 'override', $pbStrict);
$bcActAs($b);
$pbStrict = $pbSvc->approve($pbId, $pbStrict['id'], $pbStrict['contentHash']);
$t->record('one approval of two keeps the batch waiting', $pbStrict['status'] === 'pending_approval' && count($pbStrict['approvals']) === 1, 'one of two');
$bcActAs($a);
$pbSvc->deleteRule($pbId, $pbConn);
$t->record('removing the override brings back the global rule', $pbSvc->show($pbId, $pbStrict['id'])['rule']['scope'] === 'global', 'removed');
$pbSvc->setRuleAsAdministrator($pbId, 0, 1, null, false, [], 'occ');
$t->record('the administrator path stores the rule', $pbSvc->rules($pbId)['global']['updatedBy'] === 'occ', 'occ');
$pbAudit = $fxDb->executeQuery('SELECT actor_uid, action, entity_id FROM *PREFIX*lf_audit WHERE space_id = ? AND entity = ? ORDER BY id',
    [$pbId, 'payment_approval_rule'])->fetchAllAssociative();
$pbAudit = array_map(static fn(array $r): string => $r['actor_uid'] . ' ' . $r['action'] . ' ' . (int)$r['entity_id'], $pbAudit);
$t->record('every approval rule change is audited with its actor, the occ path included', $pbAudit === [
    $a . ' payment_approval_rule.created 0', $a . ' payment_approval_rule.created ' . $pbConn,
    $a . ' payment_approval_rule.deleted ' . $pbConn, 'occ payment_approval_rule.updated 0'], 'rule audit', $pbAudit);
$pbSvc->deleteRule($pbId, $pbConn);
$t->record('removing a rule that does not exist writes no audit entry', (int)$fxDb->executeQuery(
    'SELECT COUNT(*) FROM *PREFIX*lf_audit WHERE space_id = ? AND entity = ?', [$pbId, 'payment_approval_rule'])->fetchOne() === 4, 'no-op');

// An approver who loses the right to approve before execution: back to pending approval, nothing sent.
$pbLost = $pbAuto([['destination' => $pbKey, 'amountCents' => 109]]);
$t->check('demote B to operator', $a, 'POST', $pbBase . '/members', ['uid' => $b, 'role' => 'operator'], 200);
$pbRun->runDue();
$pbLostAfter = $pbSvc->show($pbId, $pbLost['id']);
$t->record('an approval without the right to approve no longer counts', $pbLostAfter['status'] === 'pending_approval'
    && $pbLostAfter['lastError'] === 'payment_approval_insufficient' && $pbStatus($pbLostAfter) === ['pending']
    && $pbFake->sentPayment($pbItem($pbLostAfter, 0)['requestKey']) === null, 'lost', $pbLostAfter);

// HTTP surface.
$t->checkModule('the owner lists payment batches over HTTP', $a, $app, 'GET', $pbBase . '/payment-batches', null, 200,
    static fn(array $v): bool => count($v['batches']) >= 5);
$t->checkModule('a batch is shown over HTTP with its items', $a, $app, 'GET', $pbBase . '/payment-batches/' . $pbBatch['id'], null, 200,
    static fn(array $v): bool => $v['status'] === 'completed_with_failures' && count($v['items']) === 3);
$t->checkModule('an operator cannot change the rules over HTTP', $b, $app, 'PUT', $pbBase . '/payment-approval-rules',
    ['connectionId' => 0, 'requiredApprovals' => 1], 403);
// Password confirmation (#[PasswordConfirmationRequired]): a login-password request confirms the password at
// login, an app-password request cannot confirm it and is refused before the controller runs.
$t->checkModule('the owner sets a rule over HTTP with the login password (confirmed at login)', $a, $app, 'PUT',
    $pbBase . '/payment-approval-rules', ['connectionId' => 0, 'requiredApprovals' => 1, 'preparerMayApprove' => true], 200,
    static fn(array $v): bool => $v['preparerMayApprove'] === true && $v['updatedBy'] === $a);
$pbAppPassword = \OC::$server->get(\OCP\Security\ISecureRandom::class)->generate(72, \OCP\Security\ISecureRandom::CHAR_ALPHANUMERIC);
\OC::$server->get(\OC\Authentication\Token\IProvider::class)->generateToken($pbAppPassword, $a, $a, null,
    'payment batches synthetic client', \OCP\Authentication\Token\IToken::PERMANENT_TOKEN);
$pbAuditBefore = (int)$fxDb->executeQuery('SELECT COUNT(*) FROM *PREFIX*lf_audit WHERE space_id = ? AND entity = ?',
    [$pbId, 'payment_approval_rule'])->fetchOne();
$pbAppCall = static function (string $method, string $route, ?array $body) use ($a, $pbAppPassword): int {
    $h = curl_init(rtrim((string)getenv('LF_BASE_URL'), '/') . $route);
    curl_setopt_array($h, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
        CURLOPT_USERPWD => $a . ':' . $pbAppPassword, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
        CURLOPT_PROXY => '', CURLOPT_HTTPHEADER => ['OCS-APIREQUEST: true', 'Accept: application/json', 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS => $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR)]);
    curl_exec($h);
    return (int)curl_getinfo($h, CURLINFO_RESPONSE_CODE);
};
$t->record('an app password reads the rules', $pbAppCall('GET', $pbBase . '/payment-approval-rules', null) === 200, 'app read');
$t->record('an app password cannot change a rule or approve: the password cannot be confirmed',
    $pbAppCall('PUT', $pbBase . '/payment-approval-rules', ['connectionId' => 0, 'requiredApprovals' => 2]) === 403
    && $pbAppCall('DELETE', $pbBase . '/payment-approval-rules/0', null) === 403
    && $pbAppCall('POST', $pbBase . '/payment-batches/' . $pbBatch['id'] . '/approve', ['contentHash' => str_repeat('0', 64)]) === 403
    && $pbSvc->rules($pbId)['global']['requiredApprovals'] === 1
    && (int)$fxDb->executeQuery('SELECT COUNT(*) FROM *PREFIX*lf_audit WHERE space_id = ? AND entity = ?',
        [$pbId, 'payment_approval_rule'])->fetchOne() === $pbAuditBefore, 'app write');
$t->checkModule('an unknown batch is 404 over HTTP', $a, $app, 'GET', $pbBase . '/payment-batches/999999999', null, 404);
$t->check('demote B to viewer', $a, 'POST', $pbBase . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('a viewer cannot read payment batches over HTTP', $b, $app, 'GET', $pbBase . '/payment-batches', null, 403);
$t->checkModule('a viewer cannot create a batch over HTTP', $b, $app, 'POST', $pbBase . '/payment-batches',
    ['connectionId' => $pbConn, 'description' => 'x', 'scheduledAt' => $pbPast, 'items' => [['destination' => $pbKey, 'amountCents' => 1]]], 403);

// --- payment details a member sent through the portal (source portal) pay nothing before confirmation ---
$bcActAs($a);
$pbMember = (int)$t->check('a cooperative member with a CPF', $a, 'POST', $pbBase . '/contacts',
    ['name' => 'Cooperada portal ' . $pbTag, 'kind' => 'vendor', 'taxId' => '111.444.777-35'], 201)['id'];
$pbPortalRow = static function (string $key) use ($fxDb, $pbId, $pbMember, $b): int {
    $now = time();
    $q = $fxDb->getQueryBuilder();
    // As the portal stores it: the member's uid, unconfirmed and not preferred.
    $q->insert('lf_payee_destinations')->values([
        'space_id' => $q->createNamedParameter($pbId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
        'contact_id' => $q->createNamedParameter($pbMember, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
        'method' => $q->createNamedParameter('pix_key'), 'key_type' => $q->createNamedParameter('email'),
        'pix_key' => $q->createNamedParameter($key),
        'is_preferred' => $q->createNamedParameter(false, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_BOOL),
        'source' => $q->createNamedParameter('portal'), 'created_by' => $q->createNamedParameter($b),
        'created_at' => $q->createNamedParameter($now, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
        'updated_at' => $q->createNamedParameter($now, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
    ])->executeStatement();
    return $q->getLastInsertId();
};
$pbPortalKey = 'cooperada.' . $pbTag . '@example.org';
$pbPortalId = $pbPortalRow($pbPortalKey);
$pbPortalItem = static fn(int $ref): array => [['destination' => ['method' => 'pix_key', 'keyType' => 'email', 'key' => $pbPortalKey],
    'amountCents' => 1000, 'description' => 'Producao', 'contactId' => $pbMember, 'destinationRef' => $ref]];
$pbP = $pbSvc->create($pbId, $pbConn, 'Producao portal', $pbPast, false, $pbPortalItem($pbPortalId));
$bcExpect('a batch paying unconfirmed portal details cannot be submitted', static fn() => $pbSvc->submit($pbId, $pbP['id'],
    $pbP['version']), 'payee_destination_unconfirmed');
$t->record('the refused batch stays a draft', $pbSvc->show($pbId, $pbP['id'])['status'] === 'draft', 'draft');
// The stub bank provider exists only in this process, so the endpoint is called through its controller here
// (over HTTP the connection would be refused before the items are looked at).
$pbController = new \OCA\LibreFinance\Controller\PaymentBatchController('librefinance',
    \OC::$server->get(\OCP\IRequest::class), $pbSvc, $pbRun);
$pbRefusal = $pbController->submit($pbId, $pbP['id'], $pbP['version']);
$t->record('the submit endpoint answers 422 payee_destination_unconfirmed',
    $pbRefusal->getStatus() === 422 && ($pbRefusal->getData()['error'] ?? null) === 'payee_destination_unconfirmed',
    $pbRefusal->getStatus() . ' ' . json_encode($pbRefusal->getData()));
$pbDestinations = \OC::$server->get(\OCA\LibreFinance\Service\PayeeDestinationService::class);
$bcExpect('the finance team cannot prefer unconfirmed portal details', static fn() => $pbDestinations->setPreferred($pbId,
    $pbMember, $pbPortalId), 'payee_destination_unconfirmed');
$t->record('no preferred destination is offered for an unconfirmed portal one',
    $pbDestinations->preferredDestination($pbId, $pbMember) === null, 'preferred');
$pbConfirmed = $pbDestinations->confirm($pbId, $pbMember, $pbPortalId);
$t->record('confirmed portal details become the only and preferred destination', $pbConfirmed['status'] === 'confirmed'
    && $pbConfirmed['confirmedBy'] === $a && $pbConfirmed['preferred'] === true
    && ($pbDestinations->preferredDestination($pbId, $pbMember)['id'] ?? null) === $pbPortalId, 'confirmed', $pbConfirmed);
$pbP = $pbSvc->submit($pbId, $pbP['id'], $pbP['version']);
$t->record('after the confirmation the same batch is submitted', $pbP['status'] === 'pending_approval', 'submitted', $pbP);
$pbSvc->cancel($pbId, $pbP['id'], $pbP['version']);
$pbRejectedId = $pbPortalRow('outra.' . $pbTag . '@example.org');
$pbDestinations->reject($pbId, $pbMember, $pbRejectedId, 'Chave de outra pessoa');
$pbR = $pbSvc->create($pbId, $pbConn, 'Producao rejeitada', $pbPast, false, $pbPortalItem($pbRejectedId));
$bcExpect('a batch paying rejected portal details cannot be submitted', static fn() => $pbSvc->submit($pbId, $pbR['id'],
    $pbR['version']), 'payee_destination_unconfirmed');
$pbPendingId = $pbPortalRow('pendente.' . $pbTag . '@example.org');
$pbD = $pbSvc->create($pbId, $pbConn, 'Producao digitada', $pbPast, false, [['destination' => ['method' => 'pix_key',
    'keyType' => 'email', 'key' => 'pendente.' . $pbTag . '@example.org'], 'amountCents' => 1000, 'contactId' => $pbMember]]);
$pbD = $pbSvc->submit($pbId, $pbD['id'], $pbD['version']);
$t->record('details typed into an item without a reference are the preparer\'s and are submitted', $pbD['status'] === 'pending_approval',
    'typed', $pbD);
$bcExpect('an item without a contact cannot reference unconfirmed portal details either', static function ()
    use ($pbSvc, $pbId, $pbConn, $pbPast, $pbPendingId, $pbPortalKey): void {
    $batch = $pbSvc->create($pbId, $pbConn, 'Outro contato', $pbPast, false, [['destination' => ['method' => 'pix_key',
        'keyType' => 'email', 'key' => $pbPortalKey], 'amountCents' => 1000, 'destinationRef' => $pbPendingId]]);
    $pbSvc->submit($pbId, $batch['id'], $batch['version']);
}, 'payee_destination_unconfirmed');
foreach ([$pbR, $pbD] as $pbLeft) {
    $pbSvc->cancel($pbId, $pbLeft['id'], $pbSvc->show($pbId, $pbLeft['id'])['version']);
}
