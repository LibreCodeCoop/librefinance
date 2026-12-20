<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// Received Pix and Pix refunds. Required by tests/integration/domains/banking.php after the
// provider staging checks; shares its scope ($t, $a, $b, $app, $fxDb, $bcId, $bcBase, $bcBank,
// $bcMake, $bcStubApp, $bcRegistry, $bcActAs, $bcExpect). A synthetic Pix
// provider keeps its bank state in memory: no remote request is ever made.
if (!isset($t, $bcMake, $bcStubApp, $bcRegistry, $bcActAs, $bcExpect, $bcId, $bcBank, $fxDb)) {
    if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) !== __FILE__) {
        throw new \LogicException('banking-pix-refunds.php must be required by banking.php');
    }
    require __DIR__ . '/banking.php';
    exit(0);
}

use OCA\LibreFinance\Domain\Banking\PixRefundService;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext as PxContext;
use OCA\LibreFinance\Domain\Banking\Providers\PixRefund as PxRefund;
use OCA\LibreFinance\Domain\Banking\Providers\ReceivedPix as PxReceived;

$pxE2e = 'E00000000' . gmdate('YmdHi') . 'SYNTH' . strtoupper(bin2hex(random_bytes(3)));
$pxStub = new class('lfsynthpix', $bcStubApp, $pxE2e) implements
    \OCA\LibreFinance\Domain\Banking\Providers\BankProviderInterface,
    \OCA\LibreFinance\Domain\Banking\Providers\PixProviderInterface,
    \OCA\LibreFinance\Domain\Banking\Providers\BalanceProviderInterface {
    /** @var array<string,PxRefund> */
    public array $refunds = [];
    public int $refundCalls = 0;
    /** @var list<PxReceived> more received Pix, for the live list */
    public array $live = [];
    public function __construct(private string $id, public string $app, public string $e2e) {}
    public function appId(): string { return $this->app; }
    public function id(): string { return $this->id; }
    public function name(): string { return 'Synthetic Pix bank'; }
    public function fetch(PxContext $context, \DateTimeImmutable $from, \DateTimeImmutable $through): iterable {
        throw new \LogicException('no statement read in this slice');
    }
    private function pix(): PxReceived {
        return new PxReceived($this->e2e, 1000, 1797681600, null, 'Synthetic payer', array_values($this->refunds));
    }
    public function receivedPix(PxContext $context, \DateTimeImmutable $from, \DateTimeImmutable $through): array {
        return [$this->pix(), ...$this->live];
    }
    public function receivedPixById(PxContext $context, string $endToEndId): ?PxReceived {
        return $endToEndId === $this->e2e ? $this->pix() : null;
    }
    public function refundPix(PxContext $context, string $endToEndId, string $refundId, int $amountCents, string $description): PxRefund {
        $this->refundCalls++;
        if ($description === 'reject me') {
            throw new \DomainException('pix_refund_rejected');
        }
        $status = $description === 'lose the answer' ? PxRefund::PROCESSING : PxRefund::REFUNDED;
        $this->refunds[$refundId] = new PxRefund($refundId, $amountCents, $status, 'D' . substr($refundId, 0, 31));
        if ($status === PxRefund::PROCESSING) {
            throw new \RuntimeException('timeout after the request reached the bank');
        }
        return $this->refunds[$refundId];
    }
    public function currentBalance(PxContext $context): \OCA\LibreFinance\Domain\Banking\Providers\ProviderBalance {
        return new \OCA\LibreFinance\Domain\Banking\Providers\ProviderBalance(123456, time(), 700, 50000);
    }
    public function pixRefund(PxContext $context, string $endToEndId, string $refundId): PxRefund {
        $r = $this->refunds[$refundId] ?? throw new \DomainException('pix_not_found');
        return $this->refunds[$refundId] = new PxRefund($r->refundId, $r->amountCents, PxRefund::REFUNDED, $r->returnId);
    }
};
\OC::$server->get(\OCP\EventDispatcher\IEventDispatcher::class)->addListener(
    \OCA\LibreFinance\Domain\Banking\Providers\RegisterBankProvidersEvent::class,
    static function (\OCA\LibreFinance\Domain\Banking\Providers\RegisterBankProvidersEvent $event) use ($pxStub): void {
        $event->register($pxStub);
    });
$pxConnections = $bcMake([$bcStubApp]);
$pxMake = static fn(\OCA\LibreFinance\Domain\Banking\BankConnectionService $connections): PixRefundService => new PixRefundService(
    \OC::$server->get(\OCA\LibreFinance\PublicAPI\FinanceApi::class), $connections,
    $bcRegistry->withEnabledApps([$bcStubApp]), $fxDb, \OC::$server->get(\OCP\IUserSession::class),
    \OC::$server->get(\OCP\AppFramework\Utility\ITimeFactory::class), \OC::$server->get(\OCP\Security\ISecureRandom::class));
$px = $pxMake($pxConnections);
$bcActAs($a);
$pxConn = (int)$pxConnections->create($bcId, $bcBank, 'lfsynthpix', 'BRL', 'lfsynthpix/space-' . $bcId . '/account-' . $bcBank)['id'];
// A provider without Pix: the account's statement-only connection left by the suites above
// (resumed when the staging suite paused it), or a new one when none is live.
$pxPlainRow = $fxDb->executeQuery('SELECT id, status, version FROM *PREFIX*lfb_connections WHERE space_id = ? '
    . 'AND bank_account_id = ? AND provider_id = ? AND active_key IS NOT NULL', [$bcId, $bcBank, 'lfsynthbank'])->fetchAssociative();
if ($pxPlainRow === false) {
    $pxPlain = (int)$pxConnections->create($bcId, $bcBank, 'lfsynthbank', 'BRL', 'lfsynthbank/space-' . $bcId . '/account-' . $bcBank)['id'];
} else {
    $pxPlain = (int)$pxPlainRow['id'];
    if ($pxPlainRow['status'] === 'paused') {
        $pxConnections->resume($bcId, $pxPlain, (int)$pxPlainRow['version']);
    }
}
$pxToday = (new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo')))->format('Y-m-d');
$pxKey = 'pxkey' . bin2hex(random_bytes(6));

$pxList = $px->received($bcId, $pxConn, $pxToday, $pxToday);
$t->record('received Pix are listed with the whole amount refundable', count($pxList['items']) === 1
    && $pxList['items'][0]['endToEndId'] === $pxE2e && $pxList['items'][0]['refundableCents'] === 1000
    && $pxList['items'][0]['payerName'] === 'Synthetic payer', 'list', $pxList);
$bcExpect('a window of more than 7 days is rejected', static fn() => $px->received($bcId, $pxConn, '2026-12-01', '2026-12-08'), 'pix_window_invalid');
$bcExpect('a window in the future is rejected', static fn() => $px->received($bcId, $pxConn, $pxToday, '2999-01-01'), 'pix_window_invalid');
$bcExpect('a provider without Pix support is refused', static fn() => $px->received($bcId, $pxPlain, $pxToday, $pxToday), 'pix_unsupported');

$bcActAs($b);
$t->record('a viewer may list received Pix (bank.read)', count($px->received($bcId, $pxConn, $pxToday, $pxToday)['items']) === 1, 'viewer list');
$bcExpect('a viewer cannot refund (bank.manage)', static fn() => $px->refund($bcId, $pxConn, $pxE2e, 100, 'viewer', $pxKey), 'permission_denied');
$t->record('nothing reached the bank for the denied refund', $pxStub->refundCalls === 0, 'calls ' . $pxStub->refundCalls);
$bcActAs($a);

$bcExpect('refunding more than received is refused', static fn() => $px->refund($bcId, $pxConn, $pxE2e, 1001, 'too much', $pxKey), 'pix_refund_amount_exceeded');
$bcExpect('an unknown Pix is refused', static fn() => $px->refund($bcId, $pxConn, 'E00000000202612190000UNKNOWNPIX0', 100, 'x', $pxKey . 'u'), 'pix_not_found');
$bcExpect('a malformed end-to-end id is refused', static fn() => $px->refund($bcId, $pxConn, 'nope', 100, 'x', $pxKey), 'pix_end_to_end_invalid');
$bcExpect('an empty reason is refused', static fn() => $px->refund($bcId, $pxConn, $pxE2e, 100, '  ', $pxKey), 'pix_refund_description_invalid');
$bcExpect('a malformed request key is refused', static fn() => $px->refund($bcId, $pxConn, $pxE2e, 100, 'x', 'k'), 'pix_refund_request_key_invalid');
$t->record('refused requests store nothing and call no bank', $pxStub->refundCalls === 0
    && $px->refunds($bcId, $pxConn)['refunds'] === [], 'calls ' . $pxStub->refundCalls);

$pxFirst = $px->refund($bcId, $pxConn, $pxE2e, 300, 'Pagamento em duplicidade', $pxKey);
$t->record('a partial refund is recorded with the bank answer and who asked', $pxFirst['status'] === PxRefund::REFUNDED
    && $pxFirst['amountCents'] === 300 && $pxFirst['requestedBy'] === $a && $pxFirst['returnId'] !== null
    && preg_match('/^LF[A-Za-z0-9]{30}$/', $pxFirst['refundId']) === 1, 'first', $pxFirst);
$pxReplay = $px->refund($bcId, $pxConn, $pxE2e, 300, 'Pagamento em duplicidade', $pxKey);
$t->record('the same request key replays without refunding twice', $pxReplay['id'] === $pxFirst['id'] && $pxStub->refundCalls === 1,
    'calls ' . $pxStub->refundCalls);
$bcExpect('the same key with other data is a conflict', static fn() => $px->refund($bcId, $pxConn, $pxE2e, 301, 'Pagamento em duplicidade', $pxKey), 'idempotency_conflict');
$t->record('the refundable amount drops by the refund', $px->received($bcId, $pxConn, $pxToday, $pxToday)['items'][0]['refundableCents'] === 700, 'refundable');
$bcExpect('the remaining amount bounds the next refund', static fn() => $px->refund($bcId, $pxConn, $pxE2e, 701, 'again', $pxKey . 'b'), 'pix_refund_amount_exceeded');

$pxRejected = $px->refund($bcId, $pxConn, $pxE2e, 100, 'reject me', $pxKey . 'r');
$t->record('a refund the bank refuses is failed and keeps the amount refundable', $pxRejected['status'] === PxRefund::FAILED
    && $pxRejected['failureCode'] === 'pix_refund_rejected'
    && $px->received($bcId, $pxConn, $pxToday, $pxToday)['items'][0]['refundableCents'] === 700, 'rejected', $pxRejected);

$pxLost = $px->refund($bcId, $pxConn, $pxE2e, 200, 'lose the answer', $pxKey . 'l');
$t->record('an unknown outcome stays processing and holds the amount back', $pxLost['status'] === PxRefund::PROCESSING
    && $pxLost['failureCode'] === 'pix_refund_unconfirmed'
    && $px->received($bcId, $pxConn, $pxToday, $pxToday)['items'][0]['refundableCents'] === 500, 'lost', $pxLost);
$bcActAs($b);
$bcExpect('a viewer cannot re-check a refund', static fn() => $px->refresh($bcId, $pxConn, $pxLost['id']), 'permission_denied');
$bcActAs($a);
$pxChecked = $px->refresh($bcId, $pxConn, $pxLost['id']);
$t->record('re-checking takes the bank state', $pxChecked['status'] === PxRefund::REFUNDED && $pxChecked['failureCode'] === null, 'checked', $pxChecked);
$bcExpect('a refund of another connection is not found', static fn() => $px->refresh($bcId, $pxPlain, $pxLost['id']), 'pix_refund_not_found');

$pxAll = $px->refunds($bcId, $pxConn)['refunds'];
$t->record('every request is kept, newest first', count($pxAll) === 3 && $pxAll[0]['id'] === $pxLost['id']
    && array_column($pxAll, 'status') === [PxRefund::REFUNDED, PxRefund::FAILED, PxRefund::REFUNDED], 'all', $pxAll);

// A request interrupted after it was recorded and before it reached the bank stays `requested`:
// re-checking sends it with the same bank refund id, and an identical retry replays it.
$pxResend = $px->refund($bcId, $pxConn, $pxE2e, 100, 'resend', $pxKey . 'q');
unset($pxStub->refunds[$pxResend['refundId']]);
$fxDb->executeStatement('UPDATE *PREFIX*lfb_pix_refunds SET status = ? WHERE id = ?', ['requested', $pxResend['id']]);
$pxCalls = $pxStub->refundCalls;
$t->record('an identical retry of an interrupted request replays it without a bank call',
    $px->refund($bcId, $pxConn, $pxE2e, 100, 'resend', $pxKey . 'q')['status'] === 'requested' && $pxStub->refundCalls === $pxCalls, 'replay requested');
$pxResent = $px->refresh($bcId, $pxConn, $pxResend['id']);
$t->record('re-checking an interrupted request sends it once with the same refund id', $pxResent['status'] === PxRefund::REFUNDED
    && $pxResent['refundId'] === $pxResend['refundId'] && $pxStub->refundCalls === $pxCalls + 1
    && isset($pxStub->refunds[$pxResend['refundId']]), 'resent', $pxResent);
$t->record('a final refund is never re-sent', $px->refresh($bcId, $pxConn, $pxResend['id'])['status'] === PxRefund::REFUNDED
    && $pxStub->refundCalls === $pxCalls + 1, 'final');

$pxOff = $pxMake($bcMake([]));
$bcExpect('a connection whose provider app is disabled cannot refund', static fn() => $pxOff->refund($bcId, $pxConn, $pxE2e, 100, 'off', $pxKey . 'o'), 'sync_connection_inactive');

$t->checkModule('a viewer cannot refund over HTTP', $b, $app, 'POST', $bcBase . '/connections/' . $pxConn . '/pix/' . $pxE2e . '/refunds',
    ['amountCents' => 100, 'description' => 'http', 'requestKey' => $pxKey . 'h'], 403);
$t->checkModule('refunds of an unknown connection are 404 over HTTP', $a, $app, 'GET', $bcBase . '/connections/999999999/pix-refunds', null, 404);

// Received Pix seen live (PixLiveService): provisional rows, then tied to statement lines.
$pxLiveMake = static fn(\OCA\LibreFinance\Domain\Banking\BankConnectionService $connections): \OCA\LibreFinance\Domain\Banking\PixLiveService
    => new \OCA\LibreFinance\Domain\Banking\PixLiveService($connections, $bcRegistry->withEnabledApps([$bcStubApp]), $fxDb,
        \OC::$server->get(\OCP\AppFramework\Utility\ITimeFactory::class),
        \OC::$server->get(\OCA\LibreFinance\Domain\Banking\ChargeService::class), \OC::$server->get(\Psr\Log\LoggerInterface::class));
$pxLive = $pxLiveMake($pxConnections);
$pxNow = time();
$pxLiveA = 'E00000000' . gmdate('YmdHi') . 'LIVEA' . strtoupper(bin2hex(random_bytes(3)));
$pxLiveB = 'E00000000' . gmdate('YmdHi') . 'LIVEB' . strtoupper(bin2hex(random_bytes(3)));
// Both receipts on the same Brasília date, whatever the time of day.
$pxAtB = $pxNow - 300;
if (\OCA\LibreFinance\Domain\Banking\PixLiveService::localDate($pxAtB - 1) !== \OCA\LibreFinance\Domain\Banking\PixLiveService::localDate($pxAtB)) {
    $pxAtB++;
}
$pxStub->live = [new PxReceived($pxLiveA, 4321, $pxAtB - 1, null, 'Live payer A'),
    new PxReceived($pxLiveB, 4321, $pxAtB, 'LF' . bin2hex(random_bytes(4)), 'Live payer B')];
$pxLiveDate = \OCA\LibreFinance\Domain\Banking\PixLiveService::localDate($pxAtB);
$pxView = $pxLive->pollNow($bcId, $pxConn);
$pxPendingIds = array_column($pxView['pending'], 'endToEndId');
$t->record('polling records every received Pix as provisional', in_array($pxLiveA, $pxPendingIds, true)
    && in_array($pxLiveB, $pxPendingIds, true) && in_array($pxE2e, $pxPendingIds, true)
    && $pxView['pendingTotalCents'] === 1000 + 2 * 4321 && $pxView['lastSuccessAt'] !== null
    && $pxView['pending'][0]['endToEndId'] === $pxLiveB && $pxView['pending'][0]['payerName'] === 'Live payer B', 'poll', $pxView);
$pxView = $pxLive->pollNow($bcId, $pxConn);
$t->record('polling again records nothing twice', count($pxView['pending']) === 3, 'repoll', $pxView);
$bcExpect('a provider without Pix support cannot be polled', static fn() => $pxLive->pollNow($bcId, $pxPlain), 'pix_unsupported');
$bcActAs($b);
$t->record('a viewer may see provisional Pix (bank.read)', count($pxLive->live($bcId, $pxConn)['pending']) === 3, 'viewer live');
$bcActAs($a);

$pxLine = static function (string $date, int $amount, string $description) use ($fxDb, $bcId, $bcBank): int {
    $fxDb->executeStatement('INSERT INTO *PREFIX*lfb_transactions (space_id, bank_account_id, external_id, booking_date, amount_minor, '
        . 'description, status, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$bcId, $bcBank, 'lfm:pxlive' . bin2hex(random_bytes(12)), $date, $amount, $description, 'pending', 'librefinance:bank-provider', time()]);
    return (int)$fxDb->lastInsertId('*PREFIX*lfb_transactions');
};
$pxLines = [$pxLine($pxLiveDate, 4321, 'TED RECEBIDA'), $pxLine($pxLiveDate, 4321, 'PIX RECEBIDO - OUTRA IF')];
$pxLive->link($bcId, $bcBank);
$pxView = $pxLive->live($bcId, $pxConn);
$t->record('two Pix of the same amount and one Pix line stay provisional (ambiguous)',
    count(array_intersect([$pxLiveA, $pxLiveB], array_column($pxView['pending'], 'endToEndId'))) === 2, 'ambiguous', $pxView);
$pxLines[] = $pxLine($pxLiveDate, 4321, 'PIX RECEBIDO - OUTRA IF');
$t->record('as many Pix lines as Pix on the date are paired in order', $pxLive->link($bcId, $bcBank) >= 2, 'paired');
$pxView = $pxLive->live($bcId, $pxConn);
$pxLinked = array_column($pxView['linked'], 'transactionId', 'endToEndId');
$t->record('the earlier Pix takes the earlier line and the other line is left alone',
    ($pxLinked[$pxLiveA] ?? null) === $pxLines[1] && ($pxLinked[$pxLiveB] ?? null) === $pxLines[2]
    && array_intersect([$pxLiveA, $pxLiveB], array_column($pxView['pending'], 'endToEndId')) === [], 'linked', $pxView);
$pxRows = \OC::$server->get(\OCA\LibreFinance\Domain\Banking\BankingService::class)->list($bcId, $bcBank, 'all', $pxLines[0] - 1)['transactions'];
$pxByLine = array_column($pxRows, null, 'id');
$t->record('the statement list shows who paid next to a linked line', ($pxByLine[$pxLines[1]]['pix']['payerName'] ?? null) === 'Live payer A'
    && ($pxByLine[$pxLines[2]]['pix']['endToEndId'] ?? null) === $pxLiveB && array_key_exists('pix', $pxByLine[$pxLines[0]] ?? []) && $pxByLine[$pxLines[0]]['pix'] === null, 'list', $pxRows);
$t->record('linking again changes nothing', $pxLive->link($bcId, $bcBank) === 0, 'relink');
$pxAll = $pxLive->pollAll();
$t->record('the scheduled pass runs without failures', $pxAll['failed'] === 0, 'pollAll', $pxAll);
$t->checkModule('provisional Pix over HTTP', $b, $app, 'GET', $bcBase . '/connections/' . $pxConn . '/pix-live', null, 200);
$t->checkModule('provisional Pix of an unknown connection are 404 over HTTP', $a, $app, 'GET', $bcBase . '/connections/999999999/pix-live', null, 404);
$fxDb->executeStatement('DELETE FROM *PREFIX*lfb_pix_received WHERE connection_id = ?', [$pxConn]);
foreach ($pxLines as $pxLineId) {
    $fxDb->executeStatement('DELETE FROM *PREFIX*lfb_transactions WHERE id = ?', [$pxLineId]);
}
$pxStub->live = [];

// Current bank balance (read-only, never posted).
$pxBalances = new \OCA\LibreFinance\Domain\Banking\BankBalanceService($pxConnections, $bcRegistry->withEnabledApps([$bcStubApp]), $fxDb);
$pxBalance = $pxBalances->current($bcId, $pxConn);
$t->record('the bank balance is read live with its blocked amount, limit and Brasília date', $pxBalance['balanceMinor'] === 123456
    && $pxBalance['blockedMinor'] === 700 && $pxBalance['limitMinor'] === 50000 && $pxBalance['bankAccountId'] === $bcBank
    && $pxBalance['date'] === \OCA\LibreFinance\Domain\Banking\PixLiveService::localDate($pxBalance['asOf'])
    && $pxBalance['pixNotInStatementMinor'] === 0, 'balance', $pxBalance);
$bcExpect('a provider without balance support is refused', static fn() => $pxBalances->current($bcId, $pxPlain), 'balance_unsupported');
$bcActAs($b);
$t->record('a viewer may read the bank balance (bank.read)', $pxBalances->current($bcId, $pxConn)['balanceMinor'] === 123456, 'viewer balance');
$bcActAs($a);
$t->checkModule('the bank balance of an unknown connection is 404 over HTTP', $b, $app, 'GET', $bcBase . '/connections/999999999/bank-balance', null, 404);
