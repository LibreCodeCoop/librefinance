<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';
use LibreFinance\Tests\Integration\TestHarness;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$tag = bin2hex(random_bytes(5));
$date = '2026-11-21';
$space = $t->check('create isolated cashflow test workspace', $a, 'POST', '/spaces',
    ['name'=>'Synthetic cashflow workflow', 'kind'=>'organization', 'currency'=>'BRL'], 201);
$id = (int)$space['id'];
$base = '/spaces/' . $id;
$chart = [];
$list = $t->check('read default double entry chart', $a, 'GET', $base.'/accounts', null, 200);
foreach ($list['accounts'] as $row) $chart[$row['code']] = (int)$row['id'];
$receivable = $t->check('create explicit invoice receivable asset account', $a, 'POST',
    $base.'/accounts', ['code'=>'1110','name'=>'Contas a receber sintéticas',
        'class'=>'asset','isBank'=>false], 201);
$contact = $t->check('create synthetic payer', $a, 'POST', $base.'/contacts',
    ['name'=>'Synthetic customer', 'kind'=>'both'], 201);
$contactId = (int)$contact['id'];
$app = 'librefinance_invoicing';
$oblig = 'librefinance_obligations';
$baseDoc = [
    'contactId'=>$contactId, 'issueOn'=>$date, 'dueOn'=>'2026-12-21', 'country'=>'BR',
    'lines'=>[['description'=>'Synthetic services','quantity'=>1,
        'unitPriceMinor'=>10000,'taxRuleId'=>null]],
];
$inv = $t->checkModule('create a draft to be invoiced', $a, $app, 'POST',
    $base.'/invoices', $baseDoc+['number'=>'RCV-'.$tag,'kind'=>'invoice'], 201);
$invoiceId = (int)$inv['id'];
$path = $base.'/invoices/'.$invoiceId.'/cash-payments';
$payment = [
    'bankAccountId'=>$chart['1000'],
    'counterAccountId'=>$chart['4000'],
    'amountMinor'=>2500,'paidOn'=>$date,'operationKey'=>'workflow:invoice:'.$tag,
];
$t->checkModule('cannot pay unissued invoice; journal is rolled back', $a, $app,
    'POST', $path, $payment, 409, static fn(array $r):bool =>
        ($r['error']??null)==='invoice_not_issued');
$t->checkModule('issue invoice into exactly one linked receivable', $a, $app,
    'POST', $base.'/invoices/'.$invoiceId.'/issue', [], 200);
$t->checkModule('source company B cannot pay invoice in A', $b, $app,
    'POST', $path, $payment, 404);
$t->checkModule('missing bank account never posts', $a, $app,
    'POST', $path, array_replace($payment,['bankAccountId'=>999999]), 404);
$t->checkModule('invoice payment cannot clear unrecognized liability', $a, $app,
    'POST', $path, array_replace($payment,['counterAccountId'=>(int)$receivable['id']]), 422,
    static fn(array $r):bool=>($r['error']??null)==='invalid_payment_counterpart');
$first = $t->checkModule('record 25 percent receipt in one transaction', $a, $app,
    'POST', $path, $payment, 201,
    static fn(array $r):bool=>($r['replayed']??null)===false
        && (int)($r['journalId']??0)>0);
$t->checkModule('idempotent receipt retry is not posted twice', $a, $app,
    'POST', $path, $payment, 201,
    static fn(array $r):bool=>($r['replayed']??null)===true
        && (int)($r['journalId']??0)===(int)$first['journalId']);
// Period closure (issue #166): a new settlement into a closed period is denied
// atomically; the exact replay of the recorded receipt still succeeds.
$closeYear = $t->check('define a synthetic fiscal year for closure', $a, 'POST', $base.'/fiscal-years',
    ['key'=>'fy-2026','label'=>'Synthetic FY 2026','startsOn'=>'2026-01-01','endsOn'=>'2026-12-31'], 201)['year'];
$closeYear = $t->check('define its single period', $a, 'POST', $base.'/fiscal-years/'.$closeYear['id'].'/periods',
    ['key'=>'fy-2026-p','label'=>'Synthetic 2026','startsOn'=>'2026-01-01','endsOn'=>'2026-12-31',
        'expectedRevision'=>$closeYear['revision']], 201)['year'];
$closeYear = $t->check('prepare the year for closure', $a, 'POST', $base.'/fiscal-years/'.$closeYear['id'].'/prepare',
    ['expectedRevision'=>$closeYear['revision']], 200)['year'];
$closePeriod = $closeYear['periods'][0];
$journalCountNow = static fn(): int => count($t->check('read journals', $a, 'GET', $base.'/journals', null, 200)['journals']);
$balancesNow = static fn(): array => array_column(
    $t->check('read balances', $a, 'GET', $base.'/accounts', null, 200)['accounts'], 'balance_minor', 'code');
$journalsBeforeClose = $journalCountNow();
$balancesBeforeClose = $balancesNow();
$firstClosed = $t->check('close the period containing the payment date', $a, 'POST',
    $base.'/fiscal-periods/'.$closePeriod['id'].'/close',
    ['expectedRevision'=>$closePeriod['revision'],'reason'=>'Synthetic payment close'], 200);
$t->checkModule('a new receipt into the closed period is denied', $a, $app,
    'POST', $path, array_replace($payment,['amountMinor'=>100,'operationKey'=>'workflow:closed:'.$tag]), 409,
    static fn(array $r):bool=>($r['error']??null)==='fiscal_period_closed');
$t->checkModule('exact receipt retry replays after closure', $a, $app,
    'POST', $path, $payment, 201,
    static fn(array $r):bool=>($r['replayed']??null)===true
        && (int)($r['journalId']??0)===(int)$first['journalId']);
$t->record('denied and replayed payments changed no journal or balance',
    $journalCountNow() === $journalsBeforeClose && $balancesNow() === $balancesBeforeClose, 'unchanged');
$t->checkModule('invoice still settled by exactly the first receipt', $a, $app,
    'GET', $base.'/invoices/'.$invoiceId, null, 200,
    static fn(array $r):bool=>($r['invoice']['paid_minor']??null)===2500 && count($r['allocations']??[])===1);
$reopened = $t->check('explicitly reopen so the original workflow continues', $a, 'POST',
    $base.'/fiscal-periods/'.$closePeriod['id'].'/reopen',
    ['expectedRevision'=>$firstClosed['period']['revision'],'reason'=>'Synthetic payment reopen'], 200);
// Replay after a concurrent commit and closure (issue #166): B's caller already
// holds an open transaction and has read the document; another connection
// commits the identical payment A and then closes the period. B's exact retry
// must return A's journal and payment ids with no new posting, while a genuinely
// new payment into the closed period is still denied with no change.
$heldDoc = $t->checkModule('create a synthetic document for the held replay', $a, $app, 'POST',
    $base.'/invoices', $baseDoc+['number'=>'HLD-'.$tag,'kind'=>'invoice'], 201);
$heldId = (int)$heldDoc['id'];
$t->checkModule('issue the held-replay document', $a, $app, 'POST',
    $base.'/invoices/'.$heldId.'/issue', [], 200);
$heldPath = $base.'/invoices/'.$heldId.'/cash-payments';
$heldPayment = $payment + [];
$heldPayment['operationKey'] = 'workflow:held:'.$tag;
$heldPayment['amountMinor'] = 400;
$heldDb = \OC::$server->get(\OCP\IDBConnection::class);
$heldSession = \OC::$server->get(\OCP\IUserSession::class);
$heldSession->setUser(\OC::$server->get(\OCP\IUserManager::class)->get($a));
$heldReplay = null;
$heldError = null;
$heldBefore = null;
$heldHolding = false;
// A real held snapshot needs REPEATABLE READ (Nextcloud runs READ COMMITTED).
// SQLite cannot hold an open read transaction while HTTP writers commit, so
// there the sequence runs without the held transaction.
$heldSnapshot = $heldDb->getDatabaseProvider() !== \OCP\IDBConnection::PLATFORM_SQLITE;
$heldPg = $heldDb->getDatabaseProvider() === \OCP\IDBConnection::PLATFORM_POSTGRES;
$heldSetLevel = static function (string $level) use ($heldDb, $heldPg): void {
    $heldDb->executeStatement($heldPg
        ? 'SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL ' . $level
        : 'SET SESSION TRANSACTION ISOLATION LEVEL ' . $level);
};
$heldJournalRows = static function () use ($heldDb, $id): int {
    $q = $heldDb->getQueryBuilder();
    $q->select($q->createFunction('COUNT(*)'))->from('lf_journals')
        ->where($q->expr()->eq('space_id', $q->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
    return (int)$q->executeQuery()->fetchOne();
};
$heldPreRead = null;
$heldStale = null;
try {
    if ($heldSnapshot) {
        $heldSetLevel('REPEATABLE READ');
        $heldDb->beginTransaction();
        $heldHolding = true;
        // B pins its snapshot before payment A exists.
        $heldPreRead = $heldJournalRows();
    }
    $heldFirst = $t->checkModule('another connection commits the identical payment A', $a, $app,
        'POST', $heldPath, $heldPayment, 201,
        static fn(array $r):bool=>($r['replayed']??null)===false);
    $heldClosed = $t->check('a third connection closes the period', $a, 'POST',
        $base.'/fiscal-periods/'.$closePeriod['id'].'/close',
        ['expectedRevision'=>$reopened['period']['revision'],'reason'=>'Synthetic held close'], 200);
    $heldBefore = [$journalCountNow(), $balancesNow()];
    // The pre-read must still miss A, proving the stale-snapshot scenario.
    $heldStale = $heldHolding ? ($heldJournalRows() === $heldPreRead) : null;
    // The service recovery reads from a fresh snapshot, so the retry runs on a
    // connection with no enclosing transaction: release the held one first.
    if ($heldHolding) {
        $heldDb->rollBack();
        $heldHolding = false;
    }
    if ($heldSnapshot) {
        $heldSetLevel('READ COMMITTED');
    }
    try {
        $heldReplay = \OC::$server->get(\OCA\LibreFinance\Service\PaymentWorkflowService::class)
            ->forInvoice($id, $heldId, (int)$heldPayment['bankAccountId'],
                (int)$heldPayment['counterAccountId'], (int)$heldPayment['amountMinor'],
                (string)$heldPayment['paidOn'], (string)$heldPayment['operationKey']);
    } catch (\Throwable $e) {
        $heldError = $e instanceof \DomainException ? $e->getMessage() : get_class($e);
    }
} finally {
    if ($heldHolding) {
        $heldDb->rollBack();
    }
    if ($heldSnapshot) {
        $heldSetLevel('READ COMMITTED');
    }
    $heldSession->setUser(null);
}
if ($heldSnapshot) {
    $t->record('held snapshot still missed the committed payment before the retry',
        $heldStale === true, 'pre-read unchanged under REPEATABLE READ');
}
$t->record('B exact retry replays A journal and payment ids after A committed and the period closed',
    $heldError === null && ($heldReplay['replayed'] ?? null) === true
    && (int)($heldReplay['journalId'] ?? 0) === (int)$heldFirst['journalId']
    && (int)($heldReplay['id'] ?? 0) === (int)$heldFirst['id'],
    'replayed:true with the prior journal and payment ids',
    ['error' => $heldError, 'replay' => $heldReplay]);
$t->record('held replay changed no journal or balance',
    $heldBefore !== null && $journalCountNow() === $heldBefore[0] && $balancesNow() === $heldBefore[1], 'unchanged');
$t->checkModule('a new payment into the closed period is still denied', $a, $app,
    'POST', $heldPath, array_replace($heldPayment,['operationKey'=>'workflow:held-new:'.$tag]), 409,
    static fn(array $r):bool=>($r['error']??null)==='fiscal_period_closed');
$t->record('denied new payment changed no journal or balance',
    $heldBefore !== null && $journalCountNow() === $heldBefore[0] && $balancesNow() === $heldBefore[1], 'unchanged');
// Deterministic recovery coverage. The held-snapshot sequence above can resolve
// through the ledger's ordinary replay lookup, so it does not prove the
// post-rollback recovery. LedgerService is final and cannot be decorated; the
// recovery lookup used by pay() after fiscal_period_closed/account_reference_busy
// is therefore driven directly (read-only, no transaction). Identical retry
// replays A; a different counter account or date raises idempotency_conflict.
$recoverySession = \OC::$server->get(\OCP\IUserSession::class);
$recoverySession->setUser(\OC::$server->get(\OCP\IUserManager::class)->get($a));
$recoveryProbe = static function (string $source, int $sourceId, int $bankId, int $amount,
    string $key, array $expected) use ($id): array {
    $svc = \OC::$server->get(\OCA\LibreFinance\Service\PaymentWorkflowService::class);
    $m = new \ReflectionMethod($svc, 'committedPaymentReplay');
    try {
        return ['result' => $m->invoke($svc, $source, $id, $sourceId, $bankId, $amount, 'lfpay:' . $key, $expected),
            'error' => null];
    } catch (\DomainException $e) {
        return ['result' => null, 'error' => $e->getMessage()];
    }
};
try {
    $heldBank = (int)$heldPayment['bankAccountId'];
    $heldCounter = (int)$heldPayment['counterAccountId'];
    $heldPaidOn = (string)$heldPayment['paidOn'];
    // The invoice number is stored upper-cased by InvoiceService::create.
    $heldMemo = 'Recebimento da venda ' . strtoupper('HLD-' . $tag);
    $heldKey = (string)$heldPayment['operationKey'];
    $same = $recoveryProbe('invoice', $heldId, $heldBank, 400, $heldKey, [$heldBank, $heldCounter, $heldPaidOn, $heldMemo]);
    $t->record('recovery of an identical invoice retry returns the prior journal and payment ids',
        $same['error'] === null && ($same['result']['replayed'] ?? null) === true
        && (int)($same['result']['journalId'] ?? 0) === (int)$heldFirst['journalId']
        && (int)($same['result']['id'] ?? 0) === (int)$heldFirst['id'],
        'replayed:true with A ids', $same);
    $otherCounter = $recoveryProbe('invoice', $heldId, $heldBank, 400, $heldKey,
        [$heldBank, $heldCounter + 1000000, $heldPaidOn, $heldMemo]);
    $t->record('recovery of an invoice retry with a different counter account is an idempotency conflict',
        $otherCounter['result'] === null && $otherCounter['error'] === 'idempotency_conflict', 'idempotency_conflict', $otherCounter);
    $otherDate = $recoveryProbe('invoice', $heldId, $heldBank, 400, $heldKey,
        [$heldBank, $heldCounter, '2026-01-02' === $heldPaidOn ? '2026-01-03' : '2026-01-02', $heldMemo]);
    $t->record('recovery of an invoice retry with a different date is an idempotency conflict',
        $otherDate['result'] === null && $otherDate['error'] === 'idempotency_conflict', 'idempotency_conflict', $otherDate);
    $absent = $recoveryProbe('invoice', $heldId, $heldBank, 400, 'workflow:absent:' . $tag,
        [$heldBank, $heldCounter, $heldPaidOn, $heldMemo]);
    $t->record('recovery without a committed journal finds nothing (original error is kept)',
        $absent['result'] === null && $absent['error'] === null, 'null', $absent);
    $t->record('recovery probes changed no journal or balance',
        $heldBefore !== null && $journalCountNow() === $heldBefore[0] && $balancesNow() === $heldBefore[1], 'unchanged');
} finally {
    $recoverySession->setUser(null);
}
$heldReopened = $t->check('reopen after the held replay control', $a, 'POST',
    $base.'/fiscal-periods/'.$closePeriod['id'].'/reopen',
    ['expectedRevision'=>$heldClosed['period']['revision'],'reason'=>'Synthetic held reopen'], 200);
// End-to-end recovery through pay(): B's ledger replay lookup misses the key; a
// period-guard double (FiscalPeriodService is not final) then lets another
// connection commit the identical payment A and close the period at the exact
// point B takes its period lock. B is denied by the lock, rolls back, and the
// recovery in pay() must return A's ids with no new posting. Removing the
// recovery catch in PaymentWorkflowService makes this fail with
// fiscal_period_closed.
$raceDoc = $t->checkModule('create a synthetic document for the recovery race', $a, $app, 'POST',
    $base.'/invoices', $baseDoc+['number'=>'RAC-'.$tag,'kind'=>'invoice'], 201);
$raceId = (int)$raceDoc['id'];
$t->checkModule('issue the recovery-race document', $a, $app, 'POST', $base.'/invoices/'.$raceId.'/issue', [], 200);
$racePay = array_replace($payment, ['amountMinor'=>300,'operationKey'=>'workflow:recover:'.$tag]);
$raceState = ['a'=>null,'closed'=>null,'counts'=>null,'fired'=>0];
$raceGuard = new class(\OC::$server->get(\OCA\LibreFinance\Service\FiscalPeriodService::class))
    extends \OCA\LibreFinance\Service\FiscalPeriodService {
    public ?\Closure $hook = null;
    public function __construct(private \OCA\LibreFinance\Service\FiscalPeriodService $inner) {}
    public function assertPostingAllowed(int $spaceId, string $date): void {
        if ($this->hook !== null) {
            $hook = $this->hook;
            $this->hook = null;
            $hook();
        }
        $this->inner->assertPostingAllowed($spaceId, $date);
    }
};
$raceGuard->hook = function () use (&$raceState, $t, $a, $app, $base, $raceId, $racePay, $closePeriod, $heldReopened,
    $journalCountNow, $balancesNow): void {
    ++$raceState['fired'];
    $raceState['a'] = $t->checkModule('another connection commits the identical payment A', $a, $app,
        'POST', $base.'/invoices/'.$raceId.'/cash-payments', $racePay, 201,
        static fn(array $r):bool=>($r['replayed']??null)===false);
    $raceState['closed'] = $t->check('and closes the period before B takes its lock', $a, 'POST',
        $base.'/fiscal-periods/'.$closePeriod['id'].'/close',
        ['expectedRevision'=>$heldReopened['period']['revision'],'reason'=>'Synthetic race close'], 200);
    $raceState['counts'] = [$journalCountNow(), $balancesNow()];
};
// SQLite cannot let another process commit while this connection holds an open
// transaction (single writer, no snapshot gap), so there A commits and the
// period closes before B starts: B's ledger lookup then replays A directly.
// Every other engine runs the hook inside B's transaction (recovery path).
if (\OC::$server->get(\OCP\IDBConnection::class)->getDatabaseProvider() === \OCP\IDBConnection::PLATFORM_SQLITE) {
    $raceEarly = $raceGuard->hook;
    $raceGuard->hook = null;
    $raceEarly();
}
$raceSession = \OC::$server->get(\OCP\IUserSession::class);
$raceSession->setUser(\OC::$server->get(\OCP\IUserManager::class)->get($a));
$raceResult = null;
$raceError = null;
try {
    $raceWorkflow = new \OCA\LibreFinance\Service\PaymentWorkflowService(
        \OC::$server->get(\OCA\LibreFinance\PublicAPI\FinanceApi::class),
        new \OCA\LibreFinance\Service\LedgerService(
            \OC::$server->get(\OCP\IDBConnection::class),
            \OC::$server->get(\OCA\LibreFinance\Service\WriteService::class),
            \OC::$server->get(\OCA\LibreFinance\Service\AccessService::class),
            \OC::$server->get(\OCA\LibreFinance\Service\JournalClaimService::class),
            \OC::$server->get(\OCA\LibreFinance\Service\CategoryService::class),
            \OC::$server->get(\OCA\LibreFinance\Service\CustomFieldService::class),
            \OC::$server->get(\OCA\LibreFinance\Service\PaymentMethodService::class),
            \OC::$server->get(\OCA\LibreFinance\Service\AccountReferenceGuard::class),
            $raceGuard),
        \OC::$server->get(\OCA\LibreFinance\Domain\Invoicing\InvoiceService::class),
        \OC::$server->get(\OCA\LibreFinance\Domain\Obligations\ObligationService::class),
        \OC::$server->get(\OCP\IDBConnection::class),
        \OC::$server->get(\OCA\LibreFinance\Service\FiscalPeriodService::class),
        \OC::$server->get(\OCA\LibreFinance\Service\ReceiptNumberService::class),
        \OC::$server->get(\OCA\LibreFinance\Service\CategoryService::class),
        \OC::$server->get(\OCA\LibreFinance\Service\AccrualPostingService::class));
    try {
        $raceResult = $raceWorkflow->forInvoice($id, $raceId, (int)$racePay['bankAccountId'],
            (int)$racePay['counterAccountId'], 300, (string)$racePay['paidOn'], (string)$racePay['operationKey']);
    } catch (\Throwable $e) {
        $raceError = $e instanceof \DomainException ? $e->getMessage() : get_class($e) . ': ' . $e->getMessage();
    }
} finally {
    $raceSession->setUser(null);
}
$t->record('the race hook ran exactly once while B held its transaction', $raceState['fired'] === 1, 'fired once', ['fired' => $raceState['fired']]);
$t->record('B recovers A through pay() after the period closed: replayed with A journal and payment ids',
    $raceError === null && ($raceResult['replayed'] ?? null) === true && is_array($raceState['a'])
    && (int)($raceResult['journalId'] ?? 0) === (int)$raceState['a']['journalId']
    && (int)($raceResult['id'] ?? 0) === (int)$raceState['a']['id'],
    'replayed:true with A ids', ['error' => $raceError, 'result' => $raceResult]);
$t->record('recovered replay posted nothing new',
    $raceState['counts'] !== null && $journalCountNow() === $raceState['counts'][0]
    && $balancesNow() === $raceState['counts'][1], 'unchanged');
$raceReopened = $t->check('reopen after the recovery race', $a, 'POST',
    $base.'/fiscal-periods/'.$closePeriod['id'].'/reopen',
    ['expectedRevision'=>($raceState['closed']['period']['revision'] ?? 0),'reason'=>'Synthetic race reopen'], 200);
$t->checkModule('same key cannot post changed amount', $a, $app,
    'POST', $path, array_replace($payment,['amountMinor'=>2501]), 409,
    static fn(array $r):bool=>($r['error']??null)==='idempotency_conflict');
$t->checkModule('first receipt settles exactly a quarter', $a, $app,
    'GET', $base.'/invoices/'.$invoiceId, null, 200,
    static fn(array $r):bool=>($r['invoice']['paid_minor']??null)===2500
        && ($r['invoice']['status']??null)==='partially_paid'
        && count($r['allocations']??[])===1);
$second = $t->checkModule('finish the same receipt without a second title', $a, $app,
    'POST', $path, array_replace($payment, [
        'amountMinor'=>7500,'operationKey'=>'workflow:final:'.$tag]), 201);
$t->checkModule('completed invoice exact retry still replays previous payment', $a, $app,
    'POST', $path, array_replace($payment, [
        'amountMinor'=>7500,'operationKey'=>'workflow:final:'.$tag]), 201,
    static fn(array $r):bool=>($r['replayed']??null)===true
        && (int)$r['journalId']===(int)$second['journalId']);
$t->checkModule('overpayment is rejected without journal', $a, $app, 'POST', $path,
    array_replace($payment,['operationKey'=>'workflow:over:'.$tag]), 409);
$t->checkModule('linked title and invoice are both settled', $a, $app,
    'GET', $base.'/invoices/'.$invoiceId, null, 200,
    static fn(array $r):bool=>($r['invoice']['paid_minor']??null)===10000
        && ($r['invoice']['status']??null)==='paid'
        && count($r['allocations']??[])===2);
$t->check('posted payment cannot be silently reversed', $a, 'POST',
    $base.'/journals/'.(int)$first['journalId'].'/reverse', [], 409);

$bill = $t->checkModule('create purchase document in same company', $a, $app,
    'POST', $base.'/invoices',
    array_replace($baseDoc,['number'=>'PAY-'.$tag,'kind'=>'bill']), 201);
$billId = (int)$bill['id'];
$t->checkModule('issue purchase with linked payable', $a, $app,
    'POST', $base.'/invoices/'.$billId.'/issue', [], 200);
$t->checkModule('supplier payment posts one expense in cash basis', $a, $app,
    'POST', $base.'/invoices/'.$billId.'/cash-payments', [
        'bankAccountId'=>$chart['1000'],'counterAccountId'=>$chart['5000'],
        'amountMinor'=>10000,'paidOn'=>$date,
        'operationKey'=>'workflow:bill:'.$tag,
    ], 201);
$t->checkModule('supplier document settled without duplicate title', $a, $app,
    'GET', $base.'/invoices/'.$billId, null, 200,
    static fn(array $r):bool=>($r['invoice']['status']??null)==='paid'
        && count($r['allocations']??[])===1);

$manual = $t->checkModule('create independent utility expense obligation', $a,
    $oblig, 'POST', $base.'/obligations', [
        'kind'=>'payable','description'=>'Synthetic monthly utility',
        'reference'=>'UTILITY-'.$tag,'amountMinor'=>10000,
        'issuedOn'=>$date,'dueOn'=>'2026-12-21',
    ], 201);
$manualId = (int)$manual['id'];
$manualPath = $base.'/obligations/'.$manualId.'/cash-payments';
$manualPayment = [
    'bankAccountId'=>$chart['1000'],'counterAccountId'=>$chart['5000'],
    'amountMinor'=>4000,'paidOn'=>$date,
    'operationKey'=>'workflow:utility:'.$tag,
];
$partial = $t->checkModule('manual bill payment posts and settles atomically',
    $a, $oblig, 'POST', $manualPath, $manualPayment, 201);
$t->checkModule('manual bill duplicate is a replay', $a, $oblig, 'POST',
    $manualPath, $manualPayment, 201,
    static fn(array $r):bool=>($r['replayed']??null)===true
        && (int)($r['journalId']??0)===(int)$partial['journalId']);
$t->checkModule('standalone bill shows ledger-backed payment without mislabeling it administrative',
    $a, $oblig, 'GET', $base.'/obligations/'.$manualId, null, 200,
    static fn(array $r):bool=>
        ($r['obligation']['paid_minor']??null)===4000
        && ($r['obligation']['ledgerPaidMinor']??null)===4000
        && ($r['obligation']['administrativePaidMinor']??null)===0);
$t->checkModule('manual bill settlement stores actual bank journal', $a, $oblig,
    'GET', $base.'/obligations/'.$manualId.'/settlements', null, 200,
    static fn(array $r):bool=>
        ($r['settlements'][0]['journal_id']??null)===(int)$partial['journalId']
        && ($r['settlements'][0]['amount_minor']??null)===4000);
// Obligation recovery: same ledger-owned comparison as the invoice source.
$obRecoverySession = \OC::$server->get(\OCP\IUserSession::class);
$obRecoverySession->setUser(\OC::$server->get(\OCP\IUserManager::class)->get($a));
try {
    $obSvc = \OC::$server->get(\OCA\LibreFinance\Service\PaymentWorkflowService::class);
    $obProbe = new \ReflectionMethod($obSvc, 'committedPaymentReplay');
    // The obligation reference is stored upper-cased by ObligationService.
    $obMemo = 'Pagamento do compromisso ' . strtoupper('UTILITY-' . $tag);
    $obRun = static function (array $expected, int $bank) use ($obSvc, $obProbe, $id, $manualId, $tag): array {
        try {
            return ['result' => $obProbe->invoke($obSvc, 'obligation', $id, $manualId, $bank, 4000,
                'lfpay:workflow:utility:' . $tag, $expected), 'error' => null];
        } catch (\DomainException $e) {
            return ['result' => null, 'error' => $e->getMessage()];
        }
    };
    $obBank = (int)$chart['1000'];
    $obCounter = (int)$chart['5000'];
    $obSame = $obRun([$obCounter, $obBank, $date, $obMemo], $obBank);
    $t->record('recovery of an identical obligation retry returns the prior journal and settlement',
        $obSame['error'] === null && ($obSame['result']['replayed'] ?? null) === true
        && (int)($obSame['result']['journalId'] ?? 0) === (int)$partial['journalId'],
        'replayed:true with A ids', $obSame);
    $obOtherCounter = $obRun([$obCounter + 1000000, $obBank, $date, $obMemo], $obBank);
    $t->record('recovery of an obligation retry with a different counter account is an idempotency conflict',
        $obOtherCounter['result'] === null && $obOtherCounter['error'] === 'idempotency_conflict',
        'idempotency_conflict', $obOtherCounter);
    $obOtherDate = $obRun([$obCounter, $obBank, $date === '2026-01-02' ? '2026-01-03' : '2026-01-02', $obMemo], $obBank);
    $t->record('recovery of an obligation retry with a different date is an idempotency conflict',
        $obOtherDate['result'] === null && $obOtherDate['error'] === 'idempotency_conflict',
        'idempotency_conflict', $obOtherDate);
} finally {
    $obRecoverySession->setUser(null);
}
$t->check('journal claimed by manual bill cannot be reversed', $a, 'POST',
    $base.'/journals/'.(int)$partial['journalId'].'/reverse', [], 409);
$t->checkModule('manually paid bill cannot also receive another zero/over payment',
    $a, $oblig, 'POST', $manualPath,
    array_replace($manualPayment, ['amountMinor'=>7000,
        'operationKey'=>'workflow:utility-over:'.$tag]), 409);
$t->checkModule('manual bill remaining amount can be paid', $a, $oblig, 'POST',
    $manualPath, array_replace($manualPayment, ['amountMinor'=>6000,
        'operationKey'=>'workflow:utility-final:'.$tag]), 201);
$t->checkModule('manual title now has zero balance with two ledger-backed settlements',
    $a, $oblig, 'GET', $base.'/obligations/'.$manualId, null, 200,
    static fn(array $r):bool=>
        ($r['obligation']['paid_minor']??null)===10000
        && ($r['obligation']['status']??null)==='settled'
        && ($r['obligation']['ledgerPaidMinor']??null)===10000
        && ($r['obligation']['administrativePaidMinor']??null)===0);
$already = $t->checkModule('prepare receivable with already posted journal',
    $a, $oblig, 'POST', $base.'/obligations', [
        'kind'=>'receivable', 'description'=>'Synthetic previously received money',
        'reference'=>'POSTED-'.$tag,'amountMinor'=>5000,
        'issuedOn'=>$date,'dueOn'=>'2026-12-21',
    ], 201);
$alreadyId=(int)$already['id'];
$previous=$t->check('post bank receipt BEFORE obligation association', $a,
    'POST', $base.'/journals', [
        'debitId'=>$chart['1000'], 'creditId'=>$chart['4000'],
        'amountMinor'=>5000,'date'=>$date,'memo'=>'Synthetic preexisting receipt',
        'externalKey'=>'existing-receipt:'.$tag,
    ], 201);
$journalCountBefore=$t->check('count posted journals before linking existing receipt',
    $a, 'GET', $base.'/journals', null, 200);
$existingPath=$base.'/obligations/'.$alreadyId.'/existing-journal-payments';
$existingData=[
    'bankAccountId'=>$chart['1000'],'journalId'=>(int)$previous['id'],
    'amountMinor'=>5000, 'paidOn'=>$date,
    'operationKey'=>'workflow:existing:'.$tag,
];
// Period closure (issue #166): linking claims the journal, so a closed period
// answers 409 fiscal_period_closed and nothing is linked or posted.
$linkClosed = $t->check('close the period before linking the existing receipt', $a, 'POST',
    $base.'/fiscal-periods/'.$closePeriod['id'].'/close',
    ['expectedRevision'=>$raceReopened['period']['revision'],'reason'=>'Synthetic link close'], 200);
$t->checkModule('linking an existing movement into a closed period is denied', $a, $oblig,
    'POST', $existingPath, $existingData, 409,
    static fn(array $r):bool=>($r['error']??null)==='fiscal_period_closed');
$t->check('denied link created no journal', $a, 'GET', $base.'/journals', null, 200,
    static fn(array $r):bool=>count($r['journals']??[])===count($journalCountBefore['journals']??[]));
$t->checkModule('denied link recorded no receipt', $a, $oblig, 'GET', $base.'/obligations/'.$alreadyId, null, 200,
    static fn(array $r):bool=>($r['obligation']['ledgerPaidMinor']??null)===0
        && ($r['obligation']['paid_minor']??null)===0);
$linkReopened = $t->check('reopen so the link workflow continues', $a, 'POST',
    $base.'/fiscal-periods/'.$closePeriod['id'].'/reopen',
    ['expectedRevision'=>$linkClosed['period']['revision'],'reason'=>'Synthetic link reopen'], 200);
$t->checkModule('existing cash movement links without new posting', $a, $oblig,
    'POST', $existingPath, $existingData, 201,
    static fn(array $r):bool=>($r['journalId']??null)===(int)$previous['id']
        && ($r['replayed']??null)===false);
$t->checkModule('link existing movement is idempotent', $a, $oblig,
    'POST', $existingPath, $existingData, 201,
    static fn(array $r):bool=>($r['journalId']??null)===(int)$previous['id']
        && ($r['replayed']??null)===true);
// Replay is resolved before the period lock (#166): with the period closed and
// another writer holding that period's lock, the identical link still replays
// without a busy/closed denial, while a genuinely new link is still denied.
$replayClosed = $t->check('close the period again before the locked replay', $a, 'POST',
    $base.'/fiscal-periods/'.$closePeriod['id'].'/close',
    ['expectedRevision'=>$linkReopened['period']['revision'],'reason'=>'Synthetic replay close'], 200);
$t->checkModule('a committed link replays over HTTP while the period is closed', $a, $oblig,
    'POST', $existingPath, $existingData, 201,
    static fn(array $r):bool=>($r['journalId']??null)===(int)$previous['id']
        && ($r['replayed']??null)===true);
// Deterministic ordering proof (no HTTP timing, no lock held across requests):
// a guard double that fails on any period-lock attempt. A recorded link must
// replay without touching the lock; a new link must reach it.
\OC::$server->get(\OCP\IUserSession::class)->setUser(\OC::$server->get(\OCP\IUserManager::class)->get($a));
$lockProbe = new class(\OC::$server->get(\OCA\LibreFinance\Service\FiscalPeriodService::class))
    extends \OCA\LibreFinance\Service\FiscalPeriodService {
    public int $locks = 0;
    public function __construct(private \OCA\LibreFinance\Service\FiscalPeriodService $inner) {}
    public function lockPeriodClosed(int $spaceId, string $date): bool {
        ++$this->locks;
        return $this->inner->lockPeriodClosed($spaceId, $date);
    }
};
$probeWorkflow = new \OCA\LibreFinance\Service\PaymentWorkflowService(
    \OC::$server->get(\OCA\LibreFinance\PublicAPI\FinanceApi::class),
    \OC::$server->get(\OCA\LibreFinance\Service\LedgerService::class),
    \OC::$server->get(\OCA\LibreFinance\Domain\Invoicing\InvoiceService::class),
    \OC::$server->get(\OCA\LibreFinance\Domain\Obligations\ObligationService::class),
    \OC::$server->get(\OCP\IDBConnection::class), $lockProbe,
    \OC::$server->get(\OCA\LibreFinance\Service\ReceiptNumberService::class),
    \OC::$server->get(\OCA\LibreFinance\Service\CategoryService::class),
    \OC::$server->get(\OCA\LibreFinance\Service\AccrualPostingService::class));
$probeReplay = $probeWorkflow->linkExistingObligation($id, $alreadyId, $chart['1000'],
    (int)$previous['id'], 5000, $date, 'workflow:existing:'.$tag);
$t->record('a recorded link replays without taking the period lock',
    ($probeReplay['replayed']??null)===true && $lockProbe->locks===0,
    'replayed=true, zero period lock attempts', ['result'=>$probeReplay,'locks'=>$lockProbe->locks]);
$probeDenied = null;
try {
    $probeWorkflow->linkExistingObligation($id, $alreadyId, $chart['1000'],
        (int)$previous['id'], 5000, $date, 'workflow:existing-new:'.$tag);
} catch (\DomainException $e) {
    $probeDenied = $e->getMessage();
}
// The obligation is already settled, so a new key is refused by the domain; the
// control is that a genuinely new operation (unrecorded key) reaches the lock.
$t->record('a new link still takes the period lock and is refused without a write',
    $probeDenied!==null && $lockProbe->locks===1,
    'a refusal after one lock attempt', ['error'=>$probeDenied,'locks'=>$lockProbe->locks]);
\OC::$server->get(\OCP\IUserSession::class)->setUser(null);
$t->check('locked replay created no second accounting entry', $a, 'GET', $base.'/journals', null, 200,
    static fn(array $r):bool=>count($r['journals']??[])===count($journalCountBefore['journals']??[]));
$t->checkModule('locked replay kept the single journal-backed receipt', $a, $oblig,
    'GET', $base.'/obligations/'.$alreadyId, null, 200,
    static fn(array $r):bool=>($r['obligation']['ledgerPaidMinor']??null)===5000);
$t->check('reopen after the locked replay', $a, 'POST',
    $base.'/fiscal-periods/'.$closePeriod['id'].'/reopen',
    ['expectedRevision'=>$replayClosed['period']['revision'],'reason'=>'Synthetic replay reopen'], 200);
$t->check('link existing movement creates no second accounting entry',
    $a, 'GET', $base.'/journals', null, 200,
    static fn(array $r):bool=>count($r['journals']??[])
        ===count($journalCountBefore['journals']??[]));
$t->checkModule('link existing movement records journal-backed receipt',
    $a, $oblig, 'GET', $base.'/obligations/'.$alreadyId, null, 200,
    static fn(array $r):bool=>($r['obligation']['ledgerPaidMinor']??null)===5000
        && ($r['obligation']['administrativePaidMinor']??null)===0);
$t->check('already-linked cash journal is protected against silent reversal',
    $a, 'POST', $base.'/journals/'.(int)$previous['id'].'/reverse', [],409);

$racing = $t->checkModule('prepare independent supplier title for concurrency test',
    $a, $oblig, 'POST', $base.'/obligations', [
        'kind'=>'payable', 'description'=>'Synthetic concurrent supplier bill',
        'reference'=>'RACEPAY-'.$tag, 'amountMinor'=>3000,
        'issuedOn'=>$date,'dueOn'=>'2026-12-21',
    ], 201);
$raceId = (int)$racing['id'];
$racePayload = [
    'bankAccountId'=>$chart['1000'], 'counterAccountId'=>$chart['5000'],
    'amountMinor'=>3000, 'paidOn'=>$date, 'operationKey'=>'workflow:race:'.$tag,
];
[$raceFirst,$raceSecond] = $t->parallel(
    ['user'=>$a,'module'=>$oblig,'method'=>'POST',
        'path'=>$base.'/obligations/'.$raceId.'/cash-payments','data'=>$racePayload],
    ['user'=>$a,'module'=>$oblig,'method'=>'POST',
        'path'=>$base.'/obligations/'.$raceId.'/cash-payments','data'=>$racePayload],
);
$codes=[$raceFirst['code'],$raceSecond['code']]; sort($codes);
$t->record('simultaneous identical payments cannot post two full settlements',
    $codes===[201,201] || $codes===[201,409],
    'HTTP '.implode(',',$codes),
    ['first'=>$raceFirst,'second'=>$raceSecond]);
$t->checkModule('concurrent double-submit leaves one journal-backed settlement',
    $a, $oblig, 'GET', $base.'/obligations/'.$raceId, null, 200,
    static fn(array $r):bool=>
        ($r['obligation']['paid_minor']??null)===3000
        && ($r['obligation']['ledgerPaidMinor']??null)===3000
        && ($r['obligation']['administrativePaidMinor']??null)===0);
$t->checkModule('concurrent double-submit stores exactly one settlement',
    $a, $oblig, 'GET', $base.'/obligations/'.$raceId.'/settlements', null, 200,
    static fn(array $r):bool=>count($r['settlements']??[])===1
        && (int)($r['settlements'][0]['journal_id']??0)>0);

$t->checkModule('invoice-linked title cannot use standalone payment API',
    $a, $oblig, 'POST', $base.'/obligations/'.
        (int)$t->checkModule('read invoice linked obligation for denial', $a, $app,
            'GET', $base.'/invoices/'.$invoiceId, null, 200)['obligationId']
        .'/cash-payments', $manualPayment, 409,
    static fn(array $r):bool=>($r['error']??null)==='invoice_payment_via_allocation');

// Currency coherence: a bank account in a unit other than the document and
// ledger currency (synthetic JPY, scale 0) must be denied before any effect.
$writer = \OC::$server->get(\OCA\LibreFinance\Service\WriteService::class);
$dbc = \OC::$server->get(\OCP\IDBConnection::class);
$writer->insert('lf_accounts', ['space_id'=>$id,'code'=>'JPYB-'.strtoupper($tag),
    'name'=>'Synthetic JPY bank','class'=>'asset','currency'=>'JPY','is_bank'=>1,'active'=>1]);
$jpyBank = (int)$dbc->lastInsertId('*PREFIX*lf_accounts');
$mismatch = $t->checkModule('prepare obligation for currency mismatch negatives', $a, $oblig,
    'POST', $base.'/obligations', [
        'kind'=>'payable','description'=>'Synthetic currency coherence bill',
        'reference'=>'CCOH-'.$tag,'amountMinor'=>5000,
        'issuedOn'=>$date,'dueOn'=>'2026-12-21',
    ], 201);
$mismatchId = (int)$mismatch['id'];
$journalsBeforeMismatch = $t->check('count journals before currency mismatch', $a, 'GET',
    $base.'/journals', null, 200);
$t->checkModule('bank account in another currency cannot pay an obligation', $a, $oblig,
    'POST', $base.'/obligations/'.$mismatchId.'/cash-payments', [
        'bankAccountId'=>$jpyBank,'counterAccountId'=>$chart['5000'],
        'amountMinor'=>1000,'paidOn'=>$date,'operationKey'=>'workflow:ccoh1:'.$tag,
    ], 422, static fn(array $r):bool=>($r['error']??null)==='payment_currency_mismatch');
$t->checkModule('bank account in another currency cannot link an existing journal', $a, $oblig,
    'POST', $base.'/obligations/'.$mismatchId.'/existing-journal-payments', [
        'bankAccountId'=>$jpyBank,'journalId'=>(int)$previous['id'],
        'amountMinor'=>1000,'paidOn'=>$date,'operationKey'=>'workflow:ccoh2:'.$tag,
    ], 422, static fn(array $r):bool=>($r['error']??null)==='payment_currency_mismatch');
$t->checkModule('currency mismatch leaves the obligation unpaid', $a, $oblig,
    'GET', $base.'/obligations/'.$mismatchId, null, 200,
    static fn(array $r):bool=>($r['obligation']['paid_minor']??null)===0
        && ($r['obligation']['status']??null)==='open');
$t->check('currency mismatch posts no journal', $a, 'GET', $base.'/journals', null, 200,
    static fn(array $r):bool=>count($r['journals']??[])
        ===count($journalsBeforeMismatch['journals']??[]));
$billMismatch = $t->checkModule('create bill for currency mismatch', $a, $app, 'POST',
    $base.'/invoices', array_replace($baseDoc,['number'=>'CCB-'.$tag,'kind'=>'bill']), 201);
$t->checkModule('issue bill for currency mismatch', $a, $app, 'POST',
    $base.'/invoices/'.(int)$billMismatch['id'].'/issue', [], 200);
$t->checkModule('bank account in another currency cannot pay a bill', $a, $app, 'POST',
    $base.'/invoices/'.(int)$billMismatch['id'].'/cash-payments', [
        'bankAccountId'=>$jpyBank,'counterAccountId'=>$chart['5000'],
        'amountMinor'=>1000,'paidOn'=>$date,'operationKey'=>'workflow:ccoh3:'.$tag,
    ], 422, static fn(array $r):bool=>($r['error']??null)==='payment_currency_mismatch');

// Currency coherence negatives. They run before the documents below have any
// journal or settlement. A document/obligation whose stored currency differs
// from the ledger (set directly in the database as a synthetic fixture) and a
// counter account in another unit are denied with no journal and no balance change.
$qbInt = \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT;
$setCurrency = static function (string $table, int $rowId, string $unit) use ($dbc, $qbInt): void {
    $uq = $dbc->getQueryBuilder();
    $uq->update($table)->set('currency', $uq->createNamedParameter($unit))
        ->where($uq->expr()->eq('id', $uq->createNamedParameter($rowId, $qbInt)))
        ->executeStatement();
};
$bankBalance = static function (string $sb, int $bankId) use ($t, $a): int {
    foreach ($t->check('read bank balance', $a, 'GET', $sb.'/accounts', null, 200)['accounts'] as $row) {
        if ((int)$row['id'] === $bankId) {
            return (int)$row['balance_minor'];
        }
    }
    return PHP_INT_MIN;
};
$ledgerState = static function (string $sb, int $bankId) use ($t, $a, $bankBalance): array {
    $journals = $t->check('read journals for state', $a, 'GET', $sb.'/journals', null, 200)['journals'] ?? [];
    return ['count'=>count($journals), 'lastId'=>$journals[0]['id'] ?? null,
        'bank'=>$bankBalance($sb, $bankId)];
};
$makeIssued = static function (string $kind, string $number) use ($t, $a, $app, $base, $baseDoc): int {
    $d = $t->checkModule('create '.$number, $a, $app, 'POST', $base.'/invoices',
        array_replace($baseDoc, ['number'=>$number, 'kind'=>$kind]), 201);
    $t->checkModule('issue '.$number, $a, $app, 'POST', $base.'/invoices/'.(int)$d['id'].'/issue', [], 200);
    return (int)$d['id'];
};
$mismatchPay = ['bankAccountId'=>$chart['1000'], 'amountMinor'=>1000, 'paidOn'=>$date];
$saleCur = $makeIssued('invoice', 'CSM-'.$tag);
$billCur = $makeIssued('bill', 'CBM-'.$tag);
$setCurrency('lfi_invoices', $saleCur, 'JPY');
$setCurrency('lfi_invoices', $billCur, 'JPY');
$obCur = $t->checkModule('create obligation for stored-currency mismatch', $a, $oblig, 'POST',
    $base.'/obligations', ['kind'=>'payable','description'=>'Synthetic stored currency mismatch',
        'reference'=>'CMO-'.$tag,'amountMinor'=>5000,'issuedOn'=>$date,'dueOn'=>'2026-12-21'], 201);
$setCurrency('lfob_obligations', (int)$obCur['id'], 'JPY');
$stateBefore = $ledgerState($base, $chart['1000']);
$t->checkModule('sale whose currency differs from the ledger cannot be received', $a, $app, 'POST',
    $base.'/invoices/'.$saleCur.'/cash-payments',
    $mismatchPay+['counterAccountId'=>$chart['4000'],'operationKey'=>'scale:cur1:'.$tag], 422,
    static fn(array $r):bool=>($r['error']??null)==='payment_currency_mismatch');
$t->checkModule('bill whose currency differs from the ledger cannot be paid', $a, $app, 'POST',
    $base.'/invoices/'.$billCur.'/cash-payments',
    $mismatchPay+['counterAccountId'=>$chart['5000'],'operationKey'=>'scale:cur2:'.$tag], 422,
    static fn(array $r):bool=>($r['error']??null)==='payment_currency_mismatch');
$t->checkModule('obligation whose currency differs from the ledger cannot be paid', $a, $oblig, 'POST',
    $base.'/obligations/'.(int)$obCur['id'].'/cash-payments',
    $mismatchPay+['counterAccountId'=>$chart['5000'],'operationKey'=>'scale:cur3:'.$tag], 422,
    static fn(array $r):bool=>($r['error']??null)==='payment_currency_mismatch');
$t->record('stored-currency mismatches post no journal and leave the balance unchanged',
    $ledgerState($base, $chart['1000']) === $stateBefore, 'identical journal count, last id and bank balance',
    ['before'=>$stateBefore]);
$t->checkModule('mismatched sale remains unpaid without allocations', $a, $app, 'GET',
    $base.'/invoices/'.$saleCur, null, 200, static fn(array $r):bool=>
        (int)($r['invoice']['paid_minor']??-1)===0 && count($r['allocations']??[])===0);

$writer->insert('lf_accounts', ['space_id'=>$id,'code'=>'JPYR-'.strtoupper($tag),
    'name'=>'Synthetic JPY revenue','class'=>'revenue','currency'=>'JPY','is_bank'=>0,'active'=>1]);
$jpyRevenue = (int)$dbc->lastInsertId('*PREFIX*lf_accounts');
$writer->insert('lf_accounts', ['space_id'=>$id,'code'=>'JPYE-'.strtoupper($tag),
    'name'=>'Synthetic JPY expense','class'=>'expense','currency'=>'JPY','is_bank'=>0,'active'=>1]);
$jpyExpense = (int)$dbc->lastInsertId('*PREFIX*lf_accounts');
$saleCounter = $makeIssued('invoice', 'CSC-'.$tag);
$billCounter = $makeIssued('bill', 'CBC-'.$tag);
$stateBefore = $ledgerState($base, $chart['1000']);
$t->checkModule('sale cannot be received into a counter account in another currency', $a, $app, 'POST',
    $base.'/invoices/'.$saleCounter.'/cash-payments',
    $mismatchPay+['counterAccountId'=>$jpyRevenue,'operationKey'=>'scale:cur4:'.$tag], 404,
    static fn(array $r):bool=>($r['error']??null)==='payment_account_not_found');
$t->checkModule('bill cannot be paid from a counter account in another currency', $a, $app, 'POST',
    $base.'/invoices/'.$billCounter.'/cash-payments',
    $mismatchPay+['counterAccountId'=>$jpyExpense,'operationKey'=>'scale:cur5:'.$tag], 404,
    static fn(array $r):bool=>($r['error']??null)==='payment_account_not_found');
$t->checkModule('obligation cannot be paid with a counter account in another currency', $a, $oblig, 'POST',
    $base.'/obligations/'.$mismatchId.'/cash-payments',
    $mismatchPay+['counterAccountId'=>$jpyExpense,'operationKey'=>'scale:cur6:'.$tag], 404,
    static fn(array $r):bool=>($r['error']??null)==='payment_account_not_found');
$t->record('counter-account currency mismatches post no journal and leave the balance unchanged',
    $ledgerState($base, $chart['1000']) === $stateBefore, 'identical journal count, last id and bank balance',
    ['before'=>$stateBefore]);

// Multi-step settlement of a 3 x 333 = 999 minor-unit document. Remainders are
// hand-calculated by the caller (never derived from the service under test).
$stepSettle = static function (string $sb, string $unit, int $contactId, array $ch, string $kind,
    int $total, array $steps, array $remainders, bool $race) use ($t, $a, $app, $tag, $date, $bankBalance): void {
    $number = ($kind === 'invoice' ? 'S' : 'B').$unit.'-'.$tag;
    $doc = $t->checkModule('create '.$unit.' '.$kind, $a, $app, 'POST', $sb.'/invoices', [
        'contactId'=>$contactId,'issueOn'=>$date,'dueOn'=>'2026-12-21','country'=>'BR',
        'number'=>$number,'kind'=>$kind,
        'lines'=>[['description'=>'Synthetic goods','quantity'=>3,'unitPriceMinor'=>333,'taxRuleId'=>null]],
    ], 201);
    $docId = (int)$doc['id'];
    $t->checkModule('issue '.$unit.' '.$kind, $a, $app, 'POST', $sb.'/invoices/'.$docId.'/issue', [], 200);
    $path = $sb.'/invoices/'.$docId.'/cash-payments';
    $pay = ['bankAccountId'=>$ch['1000'],'counterAccountId'=>$ch[$kind === 'invoice' ? '4000' : '5000'],
        'amountMinor'=>0,'paidOn'=>$date,'operationKey'=>''];
    $sign = $kind === 'invoice' ? 1 : -1;
    $bankBefore = $bankBalance($sb, $ch['1000']);
    $last = count($steps) - 1;
    $paid = 0;
    foreach ($steps as $i => $amount) {
        $data = array_replace($pay, ['amountMinor'=>$amount,
            'operationKey'=>'scale:'.$kind.$i.':'.$unit.':'.$tag]);
        if ($i === $last) {
            $over = $remainders[$i - 1] + 1;
            $balanceBeforeOver = $bankBalance($sb, $ch['1000']);
            $t->checkModule($unit.' '.$kind.' overpayment by one minor unit is denied', $a, $app, 'POST',
                $path, array_replace($data, ['amountMinor'=>$over,'operationKey'=>'scale:over:'.$kind.':'.$unit.':'.$tag]),
                409, static fn(array $r):bool=>($r['error']??null)==='invoice_overpayment');
            $t->record($unit.' '.$kind.' denied overpayment leaves the bank balance unchanged',
                $bankBalance($sb, $ch['1000']) === $balanceBeforeOver, 'exact balance');
        }
        if ($i === $last && $race) {
            [$x, $y] = $t->parallel(
                ['user'=>$a,'module'=>$app,'method'=>'POST','path'=>$path,'data'=>$data],
                ['user'=>$a,'module'=>$app,'method'=>'POST','path'=>$path,'data'=>$data],
            );
            $codes = [$x['code'], $y['code']];
            sort($codes);
            $t->record($unit.' '.$kind.' concurrent identical final payment settles once',
                $codes === [201, 201] || $codes === [201, 409], 'HTTP '.implode(',', $codes),
                ['first'=>$x,'second'=>$y]);
        } else {
            $t->checkModule($unit.' '.$kind.' step '.($i + 1).' of '.count($steps), $a, $app, 'POST',
                $path, $data, 201);
        }
        $paid += $amount;
        $expectPaid = $paid;
        $expectRemainder = $remainders[$i];
        $expectStatus = $i === $last ? 'paid' : 'partially_paid';
        $t->checkModule($unit.' '.$kind.' remainder after step '.($i + 1).' is '.$expectRemainder, $a, $app,
            'GET', $sb.'/invoices/'.$docId, null, 200, static fn(array $r):bool=>
                (int)($r['invoice']['total_minor']??0)===$total
                && (int)($r['invoice']['paid_minor']??-1)===$expectPaid
                && (int)$r['invoice']['total_minor']-(int)$r['invoice']['paid_minor']===$expectRemainder
                && ($r['invoice']['status']??null)===$expectStatus
                && ($r['invoice']['currency']??null)===$unit);
    }
    $sorted = $steps;
    sort($sorted);
    $t->checkModule($unit.' '.$kind.' allocations are exactly the step amounts', $a, $app, 'GET',
        $sb.'/invoices/'.$docId, null, 200, static function (array $r) use ($sorted): bool {
            $got = array_map('intval', array_column($r['allocations']??[], 'amount_minor'));
            sort($got);
            return $got === $sorted;
        });
    $t->checkModule($unit.' '.$kind.' paid in full accepts no further minor unit', $a, $app, 'POST', $path,
        array_replace($pay, ['amountMinor'=>1,'operationKey'=>'scale:after:'.$kind.':'.$unit.':'.$tag]), 409);
    $t->record($unit.' '.$kind.' bank balance moved by exactly the total',
        $bankBalance($sb, $ch['1000']) === $bankBefore + $sign * $total, 'exact balance');
};
// A journal that nothing claims can be reversed; the original document stays unpaid.
$reversalCase = static function (string $sb, string $unit, int $contactId, array $ch)
    use ($t, $a, $app, $tag, $date, $bankBalance): void {
    $doc = $t->checkModule('create '.$unit.' document for reversal', $a, $app, 'POST', $sb.'/invoices', [
        'contactId'=>$contactId,'issueOn'=>$date,'dueOn'=>'2026-12-21','country'=>'BR',
        'number'=>'R'.$unit.'-'.$tag,'kind'=>'invoice',
        'lines'=>[['description'=>'Synthetic goods','quantity'=>3,'unitPriceMinor'=>333,'taxRuleId'=>null]],
    ], 201);
    $docId = (int)$doc['id'];
    $t->checkModule('issue '.$unit.' document for reversal', $a, $app, 'POST',
        $sb.'/invoices/'.$docId.'/issue', [], 200);
    $before = $bankBalance($sb, $ch['1000']);
    $posted = $t->check('post unlinked '.$unit.' receipt of 250 minor units', $a, 'POST', $sb.'/journals', [
        'debitId'=>$ch['1000'],'creditId'=>$ch['4000'],'amountMinor'=>250,'date'=>$date,
        'memo'=>'Synthetic unlinked receipt','externalKey'=>'scale:unlinked:'.$unit.':'.$tag], 201);
    $t->record($unit.' unlinked receipt raises the bank balance by exactly 250',
        $bankBalance($sb, $ch['1000']) === $before + 250, 'exact balance');
    $t->check($unit.' unlinked journal is really reversed', $a, 'POST',
        $sb.'/journals/'.(int)$posted['id'].'/reverse', [], 200,
        static fn(array $r):bool=>($r['replayed']??null)===false);
    $t->record($unit.' balance after reversal returns to the starting value',
        $bankBalance($sb, $ch['1000']) === $before, 'exact balance');
    $t->check($unit.' reversal retry is idempotent', $a, 'POST',
        $sb.'/journals/'.(int)$posted['id'].'/reverse', [], 200,
        static fn(array $r):bool=>($r['replayed']??null)===true);
    $t->record($unit.' retried reversal does not move the balance again',
        $bankBalance($sb, $ch['1000']) === $before, 'exact balance');
    $t->checkModule($unit.' document remaining balance is untouched by the reversal', $a, $app, 'GET',
        $sb.'/invoices/'.$docId, null, 200, static fn(array $r):bool=>
            (int)($r['invoice']['paid_minor']??-1)===0 && (int)($r['invoice']['total_minor']??0)===999
            && ($r['invoice']['status']??null)==='issued' && count($r['allocations']??[])===0);
};

// Explicit BRL (scale 2): 999 minor units are R$ 9.99. Sale: 250 -> 749 left,
// 400 -> 349 left, 349 -> 0. Bill: 100 -> 899 left, 500 -> 399 left, 399 -> 0.
$stepSettle($base, 'BRL', $contactId, $chart, 'invoice', 999, [250, 400, 349], [749, 349, 0], true);
$stepSettle($base, 'BRL', $contactId, $chart, 'bill', 999, [100, 500, 399], [899, 399, 0], false);
$reversalCase($base, 'BRL', $contactId, $chart);

// Explicit precision: synthetic qualified books at scale 0 (JPY) and scale 3
// (KWD). The space and its whole chart are retargeted directly in the
// database (activation of new workspace currencies is out of scope), then the
// ordinary HTTP workflows run with independently calculated exact amounts.
foreach (['JPY'=>0, 'KWD'=>3] as $unit=>$scale) {
    $sp = $t->check('create synthetic '.$unit.' scale-'.$scale.' book', $a, 'POST', '/spaces',
        ['name'=>'Synthetic '.$unit.' precision '.$tag,'kind'=>'organization','currency'=>'BRL'], 201);
    $sid = (int)$sp['id'];
    $sb = '/spaces/'.$sid;
    $uq = $dbc->getQueryBuilder();
    $uq->update('lf_accounts')->set('currency', $uq->createNamedParameter($unit))
        ->where($uq->expr()->eq('space_id', $uq->createNamedParameter($sid, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
        ->executeStatement();
    $uq = $dbc->getQueryBuilder();
    $uq->update('lf_spaces')->set('currency', $uq->createNamedParameter($unit))
        ->where($uq->expr()->eq('id', $uq->createNamedParameter($sid, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
        ->executeStatement();
    $ch = [];
    foreach ($t->check('read '.$unit.' chart', $a, 'GET', $sb.'/accounts', null, 200)['accounts'] as $row) {
        $ch[$row['code']] = (int)$row['id'];
    }
    // Bill: 3 x 333 minor units, no tax => exactly 999 (0.999 at scale 3).
    $ct = $t->check('create '.$unit.' supplier', $a, 'POST', $sb.'/contacts',
        ['name'=>'Synthetic supplier '.$unit,'kind'=>'both'], 201);
    $doc = ['contactId'=>(int)$ct['id'],'issueOn'=>$date,'dueOn'=>'2026-12-21','country'=>'BR',
        'lines'=>[['description'=>'Synthetic goods','quantity'=>3,'unitPriceMinor'=>333,'taxRuleId'=>null]]];
    $bl = $t->checkModule('create '.$unit.' bill', $a, $app, 'POST', $sb.'/invoices',
        $doc+['number'=>'P'.$unit.'-'.$tag,'kind'=>'bill'], 201);
    $blId = (int)$bl['id'];
    $t->checkModule('issue '.$unit.' bill', $a, $app, 'POST', $sb.'/invoices/'.$blId.'/issue', [], 200);
    $blPath = $sb.'/invoices/'.$blId.'/cash-payments';
    $blPay = ['bankAccountId'=>$ch['1000'],'counterAccountId'=>$ch['5000'],
        'amountMinor'=>400,'paidOn'=>$date,'operationKey'=>'scale:bill1:'.$unit.':'.$tag];
    $t->checkModule($unit.' bill first partial payment', $a, $app, 'POST', $blPath, $blPay, 201);
    $t->checkModule($unit.' bill partial leaves exact remainder 599', $a, $app, 'GET',
        $sb.'/invoices/'.$blId, null, 200, static fn(array $r):bool=>
            (int)($r['invoice']['total_minor']??0)===999
            && (int)($r['invoice']['paid_minor']??0)===400
            && ($r['invoice']['status']??null)==='partially_paid'
            && ($r['invoice']['currency']??null)===$unit);
    $t->checkModule($unit.' bill overpayment by one minor unit is denied', $a, $app, 'POST',
        $blPath, array_replace($blPay,['amountMinor'=>600,'operationKey'=>'scale:bill2:'.$unit.':'.$tag]), 409,
        static fn(array $r):bool=>($r['error']??null)==='invoice_overpayment');
    $t->checkModule($unit.' bill exact remainder closes at zero', $a, $app, 'POST', $blPath,
        array_replace($blPay,['amountMinor'=>599,'operationKey'=>'scale:bill3:'.$unit.':'.$tag]), 201);
    $t->checkModule($unit.' bill is paid with zero balance', $a, $app, 'GET', $sb.'/invoices/'.$blId,
        null, 200, static fn(array $r):bool=>
            (int)($r['invoice']['paid_minor']??0)===999 && ($r['invoice']['status']??null)==='paid');
    $t->checkModule($unit.' bill allocations are the two exact amounts', $a, $app, 'GET',
        $sb.'/invoices/'.$blId, null, 200, static fn(array $r):bool=>
            array_map('intval', array_column($r['allocations']??[], 'amount_minor')) === [400, 599]
            || array_map('intval', array_column($r['allocations']??[], 'amount_minor')) === [599, 400]);

    // Sale of 999 minor units (JPY 999 / KWD 0.999): 250 -> 749 left,
    // 400 -> 349 left, 349 -> 0, plus a real reversal of an unlinked journal.
    $stepSettle($sb, $unit, (int)$ct['id'], $ch, 'invoice', 999, [250, 400, 349], [749, 349, 0], false);
    $reversalCase($sb, $unit, (int)$ct['id'], $ch);

    // Standalone obligation 10000 minor, paid 4000 + 6000.
    $ob = $t->checkModule('create '.$unit.' obligation', $a, $oblig, 'POST', $sb.'/obligations', [
        'kind'=>'payable','description'=>'Synthetic precision bill','reference'=>'PREC-'.$unit.'-'.$tag,
        'amountMinor'=>10000,'issuedOn'=>$date,'dueOn'=>'2026-12-21'], 201);
    $obPath = $sb.'/obligations/'.(int)$ob['id'].'/cash-payments';
    $obPay = ['bankAccountId'=>$ch['1000'],'counterAccountId'=>$ch['5000'],
        'amountMinor'=>4000,'paidOn'=>$date,'operationKey'=>'scale:ob1:'.$unit.':'.$tag];
    $firstOb = $t->checkModule($unit.' obligation first partial payment', $a, $oblig, 'POST', $obPath, $obPay, 201);
    $t->checkModule($unit.' obligation partial payment replays idempotently', $a, $oblig, 'POST', $obPath,
        $obPay, 201, static fn(array $r):bool=>($r['replayed']??null)===true
            && (int)($r['journalId']??0)===(int)$firstOb['journalId']);
    $t->checkModule($unit.' obligation overpayment is denied', $a, $oblig, 'POST', $obPath,
        array_replace($obPay,['amountMinor'=>6001,'operationKey'=>'scale:ob2:'.$unit.':'.$tag]), 409);
    $t->check($unit.' settled journal cannot be silently reversed', $a, 'POST',
        $sb.'/journals/'.(int)$firstOb['journalId'].'/reverse', [], 409);
    $t->checkModule($unit.' denied reversal leaves the obligation remainder at 6000', $a, $oblig, 'GET',
        $sb.'/obligations/'.(int)$ob['id'], null, 200, static fn(array $r):bool=>
            ($r['obligation']['paid_minor']??null)===4000
            && ($r['obligation']['amount_minor']??null)-($r['obligation']['paid_minor']??0)===6000);
    $t->checkModule($unit.' obligation remainder settles at zero', $a, $oblig, 'POST', $obPath,
        array_replace($obPay,['amountMinor'=>6000,'operationKey'=>'scale:ob3:'.$unit.':'.$tag]), 201);
    $t->checkModule($unit.' obligation final state is exact', $a, $oblig, 'GET',
        $sb.'/obligations/'.(int)$ob['id'], null, 200, static fn(array $r):bool=>
            ($r['obligation']['paid_minor']??null)===10000
            && ($r['obligation']['status']??null)==='settled'
            && ($r['obligation']['currency']??null)===$unit);
    $t->checkModule('other user cannot pay in the '.$unit.' book', $b, $oblig, 'POST', $obPath,
        array_replace($obPay,['operationKey'=>'scale:ob4:'.$unit.':'.$tag]), 404);
}

// Ageing report (#181) over ledger-backed invoice payments. The invoice and its
// single linked receivable were issued 2026-11-21, due 2026-12-21, total 10000,
// and fully paid by two journal-backed receipts dated 2026-11-21 (2500 + 7500).
$ageingFor = static function (string $cutoff, string $direction) use ($base): string {
    return $base.'/ageing-report/detail?direction='.$direction.'&asOf='.$cutoff.'&currency=BRL&limit=50';
};
$linked = static fn(array $v, int $invoice): array => array_values(array_filter($v['items'] ?? [],
    static fn(array $i): bool => ($i['linkedInvoiceId'] ?? null) === $invoice));
$t->checkModule('ageing before issue date excludes the linked invoice title', $a, $oblig, 'GET',
    $ageingFor('2026-11-20', 'receivable'), null, 200,
    static fn(array $v): bool => $linked($v, $invoiceId) === []);
$t->checkModule('ageing on the issue date counts the linked invoice exactly once with both receipts', $a, $oblig, 'GET',
    $ageingFor('2026-11-21', 'receivable'), null, 200,
    static function (array $v) use ($linked, $invoiceId): bool {
        $rows = $linked($v, $invoiceId);
        return count($rows) === 1 && $rows[0]['amountMinor'] === 10000
            && $rows[0]['settledByCutoffMinor'] === 10000 && $rows[0]['outstandingMinor'] === 0
            && $rows[0]['state'] === 'verified_zero' && $rows[0]['bucket'] === null;
    });
$t->checkModule('ageing of the purchase document is a verified zero payable', $a, $oblig, 'GET',
    $ageingFor('2026-12-31', 'payable'), null, 200,
    static function (array $v) use ($linked, $billId): bool {
        $rows = $linked($v, $billId);
        return count($rows) === 1 && $rows[0]['state'] === 'verified_zero' && $rows[0]['outstandingMinor'] === 0;
    });
$t->checkModule('ageing summary exposes no collection or posting action', $a, $oblig, 'GET',
    $base.'/ageing-report?direction=receivable&asOf=2026-12-31&currency=BRL', null, 200,
    static fn(array $v): bool => !array_key_exists('journalId', $v) && !array_key_exists('collection', $v)
        && ($v['basis'] ?? '') === 'original_amount_less_settlements_paid_on_or_before_cutoff');
$t->checkModule('other user cannot read the ageing report of this workspace', $b, $oblig, 'GET',
    $ageingFor('2026-12-31', 'receivable'), null, 404);
// Payment receipt numbers: assigned by the server in the payment transaction, immutable, one series
// per year by default, format configurable; numbers of earlier systems are recorded explicitly.
$t->record('the first cash payment received receipt number 1 of its year',
    ($first['receiptNumber'] ?? null) === '1', 'receiptNumber 1', $first);
$receiptBase = $base.'/receipt-numbers/settings';
$t->check('receipt number settings default to {seq} restarting every year, already in use', $a, 'GET',
    $receiptBase, null, 200, static fn(array $r): bool => ($r['format'] ?? null) === '{seq}'
        && ($r['yearlyReset'] ?? null) === true && ($r['inUse'] ?? null) === true);
$t->check('the yearly reset cannot change once a number exists', $a, 'PUT', $receiptBase,
    ['format' => '{seq}', 'yearlyReset' => false], 409,
    static fn(array $r): bool => ($r['error'] ?? null) === 'receipt_series_in_use');
$t->check('a format needs exactly one {seq}', $a, 'PUT', $receiptBase,
    ['format' => '{seq}-{seq}', 'yearlyReset' => true], 422,
    static fn(array $r): bool => ($r['error'] ?? null) === 'invalid_receipt_format');
$t->check('a format cannot carry a path separator', $a, 'PUT', $receiptBase,
    ['format' => 'CP/{seq}', 'yearlyReset' => true], 422,
    static fn(array $r): bool => ($r['error'] ?? null) === 'invalid_receipt_format');
$t->check('a format whose longest number exceeds 64 characters is refused', $a, 'PUT', $receiptBase,
    ['format' => str_repeat('A', 56).'{seq:12}', 'yearlyReset' => true], 422,
    static fn(array $r): bool => ($r['error'] ?? null) === 'invalid_receipt_format');
$t->check('another user cannot configure this workspace', $b, 'PUT', $receiptBase,
    ['format' => 'X{seq}', 'yearlyReset' => true], 404);
$t->check('configure a prefixed, padded format with the year', $a, 'PUT', $receiptBase,
    ['format' => 'CP-{year}-{seq:4}', 'yearlyReset' => true], 200,
    static fn(array $r): bool => ($r['format'] ?? null) === 'CP-{year}-{seq:4}');
$t->check('an assigned number never changes with the format', $a, 'POST',
    $base.'/journals/'.(int)$first['journalId'].'/receipt-number', null, 200,
    static fn(array $r): bool => ($r['number'] ?? null) === '1' && ($r['origin'] ?? null) === 'assigned');
$receiptJournal = static function (string $day, string $suffix) use ($t, $a, $base, $chart, $tag): int {
    return (int)$t->check('post a synthetic receipt journal on '.$day, $a, 'POST', $base.'/journals', [
        'debitId' => $chart['1000'], 'creditId' => $chart['4000'], 'amountMinor' => 700, 'date' => $day,
        'memo' => 'Synthetic receipt '.$suffix, 'externalKey' => 'receipt-number:'.$suffix.':'.$tag,
    ], 201)['id'];
};
$r1 = $receiptJournal('2025-03-10', 'one');
$r2 = $receiptJournal('2025-04-01', 'two');
$r3 = $receiptJournal('2025-05-01', 'three');
$t->check('a journal of another year starts that year series', $a, 'POST',
    $base.'/journals/'.$r1.'/receipt-number', null, 200,
    static fn(array $r): bool => ($r['number'] ?? null) === 'CP-2025-0001' && ($r['period'] ?? null) === '2025'
        && ($r['seq'] ?? null) === 1);
$t->check('a migration records an earlier system number', $a, 'PUT',
    $base.'/journals/'.$r2.'/receipt-number', ['seq' => 340], 200,
    static fn(array $r): bool => ($r['number'] ?? null) === 'CP-2025-0340' && ($r['origin'] ?? null) === 'imported');
$t->check('repeating the same imported number is a replay', $a, 'PUT',
    $base.'/journals/'.$r2.'/receipt-number', ['seq' => 340], 200,
    static fn(array $r): bool => ($r['number'] ?? null) === 'CP-2025-0340');
$t->check('another number for the same journal is a conflict', $a, 'PUT',
    $base.'/journals/'.$r2.'/receipt-number', ['seq' => 341], 409,
    static fn(array $r): bool => ($r['error'] ?? null) === 'receipt_number_conflict');
$t->check('a sequence already used is a conflict', $a, 'PUT',
    $base.'/journals/'.$r3.'/receipt-number', ['seq' => 340], 409,
    static fn(array $r): bool => ($r['error'] ?? null) === 'receipt_number_conflict');
$t->check('the series continues after the imported number', $a, 'POST',
    $base.'/journals/'.$r3.'/receipt-number', null, 200,
    static fn(array $r): bool => ($r['number'] ?? null) === 'CP-2025-0341');
$t->check('assigning again returns the same number', $a, 'POST',
    $base.'/journals/'.$r1.'/receipt-number', null, 200,
    static fn(array $r): bool => ($r['number'] ?? null) === 'CP-2025-0001');
$t->check('a missing journal gets no number', $a, 'POST',
    $base.'/journals/999999999/receipt-number', null, 404);
$t->check('another user cannot number journals of this workspace', $b, 'POST',
    $base.'/journals/'.$r1.'/receipt-number', null, 404);
// File layouts (where receipts, supplier documents and NFS-e files go in Nextcloud): defaults, validation,
// preview without writing, and a root folder the configuring user can create files in.
$layouts = $base.'/file-layouts';
$t->check('file layouts default to today\'s layout for every kind', $a, 'GET', $layouts, null, 200,
    static fn(array $r): bool => array_column($r['layouts'] ?? [], 'kind') === ['receipt', 'supplier_document', 'nfse', 'portal_upload', 'sales_invoice']
        && ($r['layouts'][0]['isDefault'] ?? null) === true
        && array_key_exists('rootFileId', $r['layouts'][0]) && $r['layouts'][0]['rootFileId'] === null
        && ($r['layouts'][0]['template'] ?? null)
            === '{year}_Comprovantes de Pagamento/{month} - {month_name}/{number} - {description}_{yyyymm}_CP');
$t->check('preview renders the example without writing', $a, 'POST', $layouts.'/receipt/preview', [], 200,
    static fn(array $r): bool => ($r['segments'] ?? null)
        === ['2026_Comprovantes de Pagamento', '11 - Novembro', '343 - Exemplo_202611_CP'] && ($r['example'] ?? null) === true);
$t->check('preview with record values drops what is empty', $a, 'POST', $layouts.'/receipt/preview',
    ['template' => '{contact}/{year}/{number:4} - {document_number?sem-numero}',
        'values' => ['date' => '2026-03-02', 'number' => '7', 'contact' => 'A/B', 'document_number' => '']], 200,
    static fn(array $r): bool => ($r['path'] ?? null) === 'A B/2026/0007 - sem-numero' && ($r['example'] ?? null) === false);
foreach ([['{year}/../{number}', 'invalid_file_template'], ['{year}/{password}', 'unknown_file_placeholder'],
    ['{year}/{contact_tax_id}', 'file_name_empty']] as [$bad, $code]) {
    $t->check('a template is refused: '.$code, $a, 'PUT', $layouts.'/receipt', ['template' => $bad], 422,
        static fn(array $r): bool => ($r['error'] ?? null) === $code);
}
$t->check('an unknown kind is refused', $a, 'PUT', $layouts.'/invoice', ['template' => '{number}'], 422,
    static fn(array $r): bool => ($r['error'] ?? null) === 'invalid_file_kind');
$t->check('another user cannot configure this workspace', $b, 'PUT', $layouts.'/receipt',
    ['template' => '{number}'], 404);
$rootFolder = \OC::$server->get(\OCP\Files\IRootFolder::class);
$homeA = $rootFolder->getUserFolder($a);
$folderName = 'lf-evidence-dir-'.substr($tag, 0, 8);
// Created through WebDAV, so the web server owns it and later uploads can write inside it.
$t->record('create the synthetic root folder', $t->davMkcol($a, $folderName) === 201, 'MKCOL');
$rootId = $t->davFileIdAt($a, $folderName);
$t->check('save a template and a root folder the user owns', $a, 'PUT', $layouts.'/supplier_document',
    ['template' => 'Fornecedores/{contact}/{year}/{yyyymmdd} - {document_number?sem-numero}', 'rootFileId' => $rootId], 200,
    static fn(array $r): bool => ($r['layouts'][1]['isDefault'] ?? null) === false
        && ($r['layouts'][1]['rootFileId'] ?? null) === $rootId && ($r['layouts'][1]['rootPath'] ?? null) === '/'.$folderName);
$t->check('a template change keeps the root folder', $a, 'PUT', $layouts.'/supplier_document',
    ['template' => '{year}/{yyyymmdd} - {number}'], 200,
    static fn(array $r): bool => ($r['layouts'][1]['rootFileId'] ?? null) === $rootId
        && ($r['layouts'][1]['template'] ?? null) === '{year}/{yyyymmdd} - {number}');
$t->check('another user\'s folder cannot be the root', $a, 'PUT', $layouts.'/receipt',
    ['template' => '{number}', 'rootFileId' => $rootFolder->getUserFolder($b)->newFolder('lf-layout-b-'.$tag)->getId()],
    422, static fn(array $r): bool => ($r['error'] ?? null) === 'invalid_file_root');
$fileId = $homeA->newFile('lf-layout-file-'.$tag.'.txt', 'synthetic')->getId();
$t->check('a file cannot be the root', $a, 'PUT', $layouts.'/receipt', ['template' => '{number}', 'rootFileId' => $fileId],
    422, static fn(array $r): bool => ($r['error'] ?? null) === 'invalid_file_root');
// Uploads: a file is written as the uploader where the kind's layout says, linked to its record, and never
// overwrites another file.
$upload = static function (string $user, string $kind, array $fields, ?string $name, string $bytes) use ($t, $base): array {
    $boundary = 'lf'.bin2hex(random_bytes(8));
    $body = '';
    foreach ($fields as $field => $value) {
        $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$field\"\r\n\r\n$value\r\n";
    }
    if ($name !== null) {
        $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"file\"; filename=\"$name\"\r\n"
            ."Content-Type: application/octet-stream\r\n\r\n$bytes\r\n";
    }
    $body .= "--$boundary--\r\n";
    return $t->requestWithContentType($user, 'POST', $base.'/files/'.$kind, $body, 'multipart/form-data; boundary='.$boundary);
};
$receiptSubject = ['subjectType' => 'movement', 'subjectId' => 'journal:'.$r1];
$r = $upload($a, 'receipt', $receiptSubject, 'scan.PDF', 'synthetic receipt');
$t->record('a receipt needs a configured root folder', $r['code'] === 409
    && ($r['body']['error'] ?? null) === 'file_root_not_configured', 'HTTP '.$r['code'], $r['body']);
$t->check('configure the receipt root folder', $a, 'PUT', $layouts.'/receipt',
    ['template' => '{year}_Comprovantes de Pagamento/{month} - {month_name}/{number} - {description}_{yyyymm}_CP',
        'rootFileId' => $rootId], 200);
$expected = '/'.$folderName.'/2025_Comprovantes de Pagamento/03 - Março/CP-2025-0001 - Synthetic receipt one_202503_CP';
$r = $upload($a, 'receipt', $receiptSubject, 'scan.PDF', 'synthetic receipt');
$t->record('a receipt is saved at its layout path and linked to its journal', $r['code'] === 201
    && ($r['body']['path'] ?? null) === $expected.'.pdf'
    && ($r['body']['evidence']['subjectId'] ?? null) === 'journal:'.$r1
    && $homeA->get(ltrim($expected.'.pdf', '/'))->getContent() === 'synthetic receipt'
    && ($r['body']['evidence']['fileId'] ?? null) === $homeA->get(ltrim($expected.'.pdf', '/'))->getId(),
    'HTTP '.$r['code'], $r['body']);
$countFiles = static function () use ($rootFolder, $a, $folderName): int {
    $n = 0;
    $walk = static function (\OCP\Files\Folder $f) use (&$walk, &$n): void {
        foreach ($f->getDirectoryListing() as $node) {
            $node instanceof \OCP\Files\Folder ? $walk($node) : $n++;
        }
    };
    $walk($rootFolder->getUserFolder($a)->get($folderName));
    return $n;
};
$filesBefore = $countFiles();
$r = $upload($b, 'receipt', $receiptSubject, 'a.pdf', 'x');
$t->record('another user cannot upload to this workspace and nothing is written', $r['code'] === 404
    && $countFiles() === $filesBefore, 'HTTP '.$r['code'], $r['body']);
$r = $upload($a, 'receipt', $receiptSubject, 'scan.pdf', 'another synthetic receipt');
$t->record('a second file never overwrites the first', $r['code'] === 201
    && ($r['body']['path'] ?? null) === $expected.' (2).pdf'
    && $homeA->get(ltrim($expected.'.pdf', '/'))->getContent() === 'synthetic receipt', 'HTTP '.$r['code'], $r['body']);
$r = $upload($a, 'receipt', $receiptSubject + ['description' => 'Conta de luz'], 'scan', 'synthetic');
$t->record('the uploader may name the file without an extension', $r['code'] === 201
    && ($r['body']['path'] ?? null) === '/'.$folderName.'/2025_Comprovantes de Pagamento/03 - Março/CP-2025-0001 - Conta de luz_202503_CP',
    'HTTP '.$r['code'], $r['body']);
$unnumbered = $receiptJournal('2025-06-01', 'four');
$r = $upload($a, 'receipt', ['subjectType' => 'movement', 'subjectId' => 'journal:'.$unnumbered], 'a.pdf', 'x');
$t->record('a journal without a receipt number gets no receipt file', $r['code'] === 409
    && ($r['body']['error'] ?? null) === 'receipt_number_missing', 'HTTP '.$r['code'], $r['body']);
$r = $upload($a, 'receipt', ['subjectType' => 'movement', 'subjectId' => 'journal:999999999'], 'a.pdf', 'x');
$t->record('a missing journal gets no file', $r['code'] === 404
    && ($r['body']['error'] ?? null) === 'file_subject_not_found', 'HTTP '.$r['code'], $r['body']);
$r = $upload($a, 'receipt', $receiptSubject, null, '');
$t->record('an upload without a file is refused', $r['code'] === 422
    && ($r['body']['error'] ?? null) === 'file_required', 'HTTP '.$r['code'], $r['body']);
$r = $upload($a, 'receipt', $receiptSubject, 'a.pdf', '');
$t->record('an empty file is refused', $r['code'] === 422
    && ($r['body']['error'] ?? null) === 'file_empty', 'HTTP '.$r['code'], $r['body']);
$r = $upload($a, 'nfse', $receiptSubject, 'a.pdf', 'x');
$t->record('NFS-e files are not uploaded here', $r['code'] === 422
    && ($r['body']['error'] ?? null) === 'invalid_file_kind', 'HTTP '.$r['code'], $r['body']);
$r = $upload($a, 'supplier_document', ['subjectType' => 'document', 'subjectId' => 'invoice:'.$billId], 'nota.xml', '<nota/>');
$t->record('a supplier document is saved under its own layout', $r['code'] === 201
    && str_starts_with((string)($r['body']['path'] ?? ''), '/'.$folderName.'/'.substr($date, 0, 4).'/')
    && str_ends_with((string)($r['body']['path'] ?? ''), '.xml')
    && ($r['body']['evidence']['subjectId'] ?? null) === 'invoice:'.$billId, 'HTTP '.$r['code'], $r['body']);
$r = $upload($a, 'supplier_document', ['subjectType' => 'document', 'subjectId' => 'invoice:'.$invoiceId], 'nota.xml', '<nota/>');
$t->record('a sales document is not a supplier document', $r['code'] === 404
    && ($r['body']['error'] ?? null) === 'file_subject_not_found', 'HTTP '.$r['code'], $r['body']);
$r = $upload($a, 'supplier_document', $receiptSubject, 'nota.xml', '<nota/>');
$t->record('a supplier document needs a document subject', $r['code'] === 422
    && ($r['body']['error'] ?? null) === 'invalid_file_subject', 'HTTP '.$r['code'], $r['body']);

// Files an extension module generates (NFS-e XML and PDF): written at the nfse layout path as the signed-in
// person and linked to the module's own record (subject type = module id), never to a core record.
$fileSession = \OC::$server->get(\OCP\IUserSession::class);
$fileSession->setUser(\OC::$server->get(\OCP\IUserManager::class)->get($a));
try {
    $financeApi = \OC::$server->get(\OCA\LibreFinance\PublicAPI\FinanceApi::class);
    $tryStore = static function (array $values, string $ext = 'xml', string $content = '<nfse/>', string $kind = 'nfse')
        use ($financeApi, $id, $app): array {
        try {
            return ['ok' => $financeApi->storeModuleFile($id, $app, $kind, 'draft:1', $values, $ext, $content)];
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage()];
        }
    };
    $nfseValues = ['date' => '2025-04-10', 'nfse_number' => '2025000042', 'customer_name' => 'Cliente Sintetico',
        'cnpj' => '00000000000000'];
    $r = $tryStore($nfseValues);
    $t->record('a generated NFS-e file needs a configured root folder',
        ($r['error'] ?? null) === 'file_root_not_configured', 'file_root_not_configured', $r);
    $t->check('configure the NFS-e root folder', $a, 'PUT', $layouts.'/nfse',
        ['template' => '{year}_Comprovantes de Pagamento/{month} - {month_name}/NFSe/{nfse_number}', 'rootFileId' => $rootId], 200);
    $nfsePath = '/'.$folderName.'/2025_Comprovantes de Pagamento/04 - Abril/NFSe/2025000042';
    $r = $tryStore($nfseValues);
    $t->record('the NFS-e XML is saved at its layout path and linked to the module record',
        ($r['ok']['path'] ?? null) === $nfsePath.'.xml'
        && ($r['ok']['evidence']['subjectType'] ?? null) === $app && ($r['ok']['evidence']['subjectId'] ?? null) === 'draft:1'
        && $homeA->get(ltrim($nfsePath.'.xml', '/'))->getContent() === '<nfse/>', 'saved', $r);
    $r = $tryStore($nfseValues, 'pdf', '%PDF-synthetic');
    $t->record('the printable PDF is saved beside the XML', ($r['ok']['path'] ?? null) === $nfsePath.'.pdf', 'saved', $r);
    $filesBefore = $countFiles();
    foreach ([[['password' => 'x'] + $nfseValues, 'xml', '<nfse/>', 'nfse', 'invalid_file_values'],
        [$nfseValues, 'x/y', '<nfse/>', 'nfse', 'invalid_file_values'],
        [$nfseValues, 'html', '<nfse/>', 'nfse', 'invalid_file_values'],
        [['customer_name' => "nota\u{202E}fdp.exe"] + $nfseValues, 'xml', '<nfse/>', 'nfse', 'invalid_file_values'],
        [['customer_name' => "\xC3\x28"] + $nfseValues, 'xml', '<nfse/>', 'nfse', 'invalid_file_values'],
        [['date' => '2025-02-30'] + $nfseValues, 'xml', '<nfse/>', 'nfse', 'invalid_file_date'],
        [['customer_name' => "two\nlines"] + $nfseValues, 'xml', '<nfse/>', 'nfse', 'invalid_file_values'],
        [$nfseValues, 'xml', '', 'nfse', 'file_empty'],
        [$nfseValues, 'xml', '<nfse/>', 'receipt', 'invalid_file_kind'],
        [['nfse_number' => '1'], 'xml', '<nfse/>', 'nfse', 'file_date_required']] as [$values, $ext, $content, $kind, $code]) {
        $r = $tryStore($values, $ext, $content, $kind);
        $t->record('a generated file is refused: '.$code, ($r['error'] ?? null) === $code, $code, $r);
    }
    $fileSession->setUser(\OC::$server->get(\OCP\IUserManager::class)->get($b));
    $r = $tryStore($nfseValues);
    $t->record('another user cannot store a module file in this workspace and nothing is written',
        isset($r['error']) && $countFiles() === $filesBefore, 'refused', $r);
} finally {
    $fileSession->setUser(null);
}
// Portal: an account granted one contact sees only that contact's issued documents, and nothing else of the workspace.
$grants = $base.'/portal-grants';
$otherContact = (int)$t->check('create a second synthetic contact', $a, 'POST', $base.'/contacts',
    ['name' => 'Synthetic portal other '.$tag, 'kind' => 'both'], 201)['id'];
$t->checkModule('a document of the other contact', $a, $app, 'POST', $base.'/invoices',
    ['contactId' => $otherContact] + $baseDoc + ['number' => 'PRT-O-'.$tag, 'kind' => 'invoice'], 201);
$draftId = (int)$t->checkModule('a draft of the granted contact', $a, $app, 'POST', $base.'/invoices',
    $baseDoc + ['number' => 'PRT-D-'.$tag, 'kind' => 'invoice'], 201)['id'];
$removedId = (int)$t->checkModule('a draft of the granted contact to be removed', $a, $app, 'POST', $base.'/invoices',
    $baseDoc + ['number' => 'PRT-R-'.$tag, 'kind' => 'invoice'], 201)['id'];
$t->checkModule('remove that draft', $a, $app, 'DELETE', $base.'/invoices/'.$removedId.'?expectedVersion=0', null, 200);
$archivedId = (int)$t->checkModule('a document of the granted contact to stand for archived history', $a, $app, 'POST',
    $base.'/invoices', $baseDoc + ['number' => 'PRT-A-'.$tag, 'kind' => 'invoice'], 201)['id'];
// Archived history only comes from an import; the row is set directly to stand for one.
$aq = $dbc->getQueryBuilder();
$aq->update('lfi_invoices')->set('status', $aq->createNamedParameter('archived'))
    ->where($aq->expr()->eq('id', $aq->createNamedParameter($archivedId, $qbInt)))->executeStatement();
$issuedIds = static function () use ($dbc, $qbInt, $id, $contactId): array {
    $q = $dbc->getQueryBuilder();
    $q->select('id')->from('lfi_invoices')
        ->where($q->expr()->eq('space_id', $q->createNamedParameter($id, $qbInt)))
        ->andWhere($q->expr()->eq('contact_id', $q->createNamedParameter($contactId, $qbInt)))
        ->andWhere($q->expr()->in('status', $q->createNamedParameter(['issued', 'partially_paid', 'paid', 'cancelled'],
            \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)));
    $ids = array_map('intval', $q->executeQuery()->fetchAll(\PDO::FETCH_COLUMN));
    sort($ids);
    return $ids;
};
$portalDocs = '/portal/spaces/'.$id.'/contacts/'.$contactId.'/documents';
$notFound = static fn(string $code): \Closure => static fn(array $r): bool => ($r['error'] ?? null) === $code;
$t->check('without a grant the portal shows nothing', $b, 'GET', '/portal', null, 200,
    static fn(array $r): bool => !in_array($id, array_column($r['grants'] ?? [], 'spaceId'), true));
$t->check('without a grant the documents are not found', $b, 'GET', $portalDocs, null, 404, $notFound('portal_grant_not_found'));
$t->check('a non-member cannot grant portal access', $b, 'POST', $grants, ['uid' => $b, 'contactId' => $contactId], 404,
    $notFound('space_not_found'));
$t->check('an unknown account cannot be granted', $a, 'POST', $grants,
    ['uid' => 'lf-no-such-user-'.$tag, 'contactId' => $contactId], 404, $notFound('portal_user_not_found'));
$t->check('a contact of nowhere cannot be granted', $a, 'POST', $grants, ['uid' => $b, 'contactId' => 999999999], 404,
    $notFound('contact_not_found'));
$foreign = $t->check('create a second workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic portal foreign '.$tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$foreignContact = (int)$t->check('create a contact in the second workspace', $a, 'POST', '/spaces/'.(int)$foreign['id'].'/contacts',
    ['name' => 'Synthetic foreign contact', 'kind' => 'both'], 201)['id'];
$t->check('a contact of another workspace cannot be granted', $a, 'POST', $grants,
    ['uid' => $b, 'contactId' => $foreignContact], 404, $notFound('contact_not_found'));
$granted = $t->check('grant the second account the portal view of one contact', $a, 'POST', $grants,
    ['uid' => $b, 'contactId' => $contactId], 201,
    static fn(array $r): bool => count(array_filter($r['grants'] ?? [], static fn(array $g): bool =>
        $g['uid'] === $b && $g['contactId'] === $contactId)) === 1);
$t->check('granting again changes nothing', $a, 'POST', $grants, ['uid' => $b, 'contactId' => $contactId], 201,
    static fn(array $r): bool => ($r['grants'] ?? null) === $granted['grants']);
$grantId = 0;
foreach ($granted['grants'] as $g) {
    if ($g['uid'] === $b && $g['contactId'] === $contactId) {
        $grantId = $g['id'];
    }
}
$t->check('the account sees its portal access', $b, 'GET', '/portal', null, 200,
    static fn(array $r): bool => count(array_filter($r['grants'] ?? [], static fn(array $g): bool =>
        $g['spaceId'] === $id && $g['contactId'] === $contactId && $g['contactName'] !== '')) === 1);
$expectedDocs = $issuedIds();
$t->check('the portal lists exactly the contact\'s issued documents', $b, 'GET', $portalDocs, null, 200,
    static function (array $r) use ($expectedDocs, $draftId, $removedId, $archivedId, $invoiceId): bool {
        $ids = array_column($r['documents'] ?? [], 'id');
        sort($ids);
        return $ids === $expectedDocs && in_array($invoiceId, $ids, true)
            && array_intersect([$draftId, $removedId, $archivedId], $ids) === []
            && array_diff(array_keys($r['documents'][0]), ['id', 'kind', 'number', 'status', 'currency', 'issueOn',
                'dueOn', 'totalMinor', 'paidMinor', 'remainingMinor', 'currencyPrecision', 'pdfVersion']) === [];
    });
$t->check('another contact stays hidden from the account', $b, 'GET',
    '/portal/spaces/'.$id.'/contacts/'.$otherContact.'/documents', null, 404, $notFound('portal_grant_not_found'));
$t->check('a portal grant is not a membership', $b, 'GET', $base.'/invoices', null, 404, $notFound('space_not_found'));
$t->check('a portal account cannot list the grants', $b, 'GET', $grants, null, 404, $notFound('space_not_found'));
// Files of a granted document: listed from its evidence and read through the technical identity the
// administrator configures (app value portal_file_reader); the portal account never needs folder access.
$portalAppConfig = \OC::$server->get(\OCP\IAppConfig::class);
$portalAppConfig->deleteKey('librefinance', 'portal_file_reader');
$portalFile = 'lf-portal-file-'.$tag.'.pdf';
$portalBytes = 'synthetic portal file '.$tag;
$t->record('create a synthetic document file', $t->davPut($a, $portalFile, $portalBytes, null, true)['code'] === 201, 'PUT');
$portalEvidence = (string)$t->check('link the file to the granted invoice', $a, 'POST', '/evidence/v1/spaces/'.$id.'/evidence',
    ['fileId' => $t->davIdentity($a, $portalFile)['fileId'], 'subjectType' => 'document', 'subjectId' => 'invoice:'.$invoiceId],
    201)['evidenceId'];
$hiddenFile = 'lf-portal-hidden-'.$tag.'.pdf';
$t->record('create a file of a hidden document', $t->davPut($a, $hiddenFile, 'hidden '.$tag, null, true)['code'] === 201, 'PUT');
$hiddenEvidence = (string)$t->check('link a file to the draft', $a, 'POST', '/evidence/v1/spaces/'.$id.'/evidence',
    ['fileId' => $t->davIdentity($a, $hiddenFile)['fileId'], 'subjectType' => 'document', 'subjectId' => 'invoice:'.$draftId],
    201)['evidenceId'];
$docFiles = $portalDocs.'/'.$invoiceId.'/files';
$t->check('without a reader the files are listed but not downloadable', $b, 'GET', $docFiles, null, 200,
    static fn(array $r): bool => ($r['downloadable'] ?? null) === false
        && array_column($r['files'] ?? [], 'evidenceId') === [$portalEvidence] && $r['files'][0]['name'] === null);
$r = $t->requestImage($b, '/portal/spaces/'.$id.'/contacts/'.$contactId.'/documents/'.$invoiceId.'/files/'.$portalEvidence);
$t->record('without a reader nothing is downloaded', $r['code'] === 409
    && (json_decode($r['body'], true)['error'] ?? null) === 'portal_files_unavailable', 'HTTP '.$r['code']);
$portalAppConfig->setValueString('librefinance', 'portal_file_reader', $a);
$t->check('with a reader the files carry their names', $b, 'GET', $docFiles, null, 200,
    static fn(array $r): bool => ($r['downloadable'] ?? null) === true && ($r['files'][0]['name'] ?? null) === $portalFile
        && count($r['files']) === 1);
$r = $t->requestImage($b, '/portal/spaces/'.$id.'/contacts/'.$contactId.'/documents/'.$invoiceId.'/files/'.$portalEvidence);
$t->record('the portal account downloads the original bytes', $r['code'] === 200 && $r['body'] === $portalBytes
    && in_array('private, no-store', $r['cacheControl'], true), 'HTTP '.$r['code']);
// Files a portal account sends: written by the reader next to the month's receipts, linked to the document and
// waiting for review; the finance team accepts or rejects them.
$portalSend = static function (string $user, int $documentId, string $name, string $bytes) use ($t, $id, $contactId): array {
    $boundary = 'lf'.bin2hex(random_bytes(8));
    $body = "--$boundary\r\nContent-Disposition: form-data; name=\"file\"; filename=\"$name\"\r\n"
        ."Content-Type: application/octet-stream\r\n\r\n$bytes\r\n--$boundary--\r\n";
    return $t->requestWithContentType($user, 'POST', '/portal/spaces/'.$id.'/contacts/'.$contactId.'/documents/'
        .$documentId.'/files', $body, 'multipart/form-data; boundary='.$boundary);
};
$sent = $portalSend($b, $invoiceId, 'comprovante.PDF', 'synthetic sent receipt '.$tag);
$t->record('the portal account sends a file for its document', $sent['code'] === 201
    && ($sent['body']['upload']['status'] ?? null) === 'pending', 'HTTP '.$sent['code'], $sent['body']);
$sentId = (int)($sent['body']['upload']['id'] ?? 0);
$sentEvidence = (string)($sent['body']['upload']['evidenceId'] ?? '');
$cb = $dbc->getQueryBuilder();
$cb->select('created_by')->from('lf_evidence')->where($cb->expr()->eq('evidence_id', $cb->createNamedParameter($sentEvidence)));
$t->record('the sent file is linked in the name of the portal account', $cb->executeQuery()->fetchOne() === $b, 'created_by');
$t->check('the sent file is listed as waiting for review, next to the receipts', $b, 'GET', $docFiles, null, 200,
    static function (array $r) use ($sentEvidence): bool {
        foreach ($r['files'] ?? [] as $f) {
            if ($f['evidenceId'] === $sentEvidence) {
                return $f['review'] === 'pending' && str_ends_with((string)$f['name'], '.pdf');
            }
        }
        return false;
    });
$t->record('the sent file sits under the Portal folder of the month', count(array_filter(
    $rootFolder->getUserFolder($a)->get($folderName)->search('_'), static fn($n): bool =>
        $n instanceof \OCP\Files\File && str_contains($n->getPath(), '_Comprovantes de Pagamento/')
        && str_contains($n->getPath(), '/Portal/') && $n->getContent() === 'synthetic sent receipt '.$tag)) === 1, 'search');
$r = $portalSend($b, $invoiceId, 'programa.exe', 'x');
$t->record('a file type the portal does not accept is refused', $r['code'] === 422
    && ($r['body']['error'] ?? null) === 'invalid_file_type', 'HTTP '.$r['code'], $r['body']);
$r = $portalSend($b, $draftId, 'a.pdf', 'x');
$t->record('nothing is sent for a hidden document', $r['code'] === 404
    && ($r['body']['error'] ?? null) === 'portal_document_not_found', 'HTTP '.$r['code'], $r['body']);
$r = $portalSend($a, $invoiceId, 'a.pdf', 'x');
$t->record('a member without the grant sends nothing through the portal', $r['code'] === 404
    && ($r['body']['error'] ?? null) === 'portal_grant_not_found', 'HTTP '.$r['code'], $r['body']);
$t->check('the finance team sees the file waiting', $a, 'GET', $base.'/portal-uploads?status=pending', null, 200,
    static fn(array $r): bool => in_array($sentId, array_column($r['uploads'] ?? [], 'id'), true)
        && ($r['uploads'][0]['uid'] ?? null) === $b && ($r['uploads'][0]['documentId'] ?? null) === $invoiceId);
$t->check('a portal account cannot list sent files', $b, 'GET', $base.'/portal-uploads', null, 404,
    $notFound('space_not_found'));
$t->check('a portal account cannot review', $b, 'POST', $base.'/portal-uploads/'.$sentId.'/review', ['decision' => 'accept'],
    404, $notFound('space_not_found'));
$t->check('an unknown decision is refused', $a, 'POST', $base.'/portal-uploads/'.$sentId.'/review', ['decision' => 'maybe'],
    422, $notFound('invalid_portal_upload_decision'));
$t->check('reject the sent file', $a, 'POST', $base.'/portal-uploads/'.$sentId.'/review', ['decision' => 'reject'], 200,
    static fn(array $r): bool => count(array_filter($r['uploads'] ?? [], static fn(array $u): bool =>
        $u['id'] === $sentId && $u['status'] === 'rejected' && $u['reviewedBy'] === $a)) === 1);
$t->check('a rejected file leaves the document', $b, 'GET', $docFiles, null, 200,
    static fn(array $r): bool => !in_array($sentEvidence, array_column($r['files'] ?? [], 'evidenceId'), true));
$t->check('a decided file is not decided again', $a, 'POST', $base.'/portal-uploads/'.$sentId.'/review',
    ['decision' => 'accept'], 409, $notFound('portal_upload_decided'));
$sent2 = $portalSend($b, $invoiceId, 'comprovante.pdf', 'synthetic second receipt '.$tag);
$sent2Id = (int)($sent2['body']['upload']['id'] ?? 0);
$t->check('accept the second file', $a, 'POST', $base.'/portal-uploads/'.$sent2Id.'/review', ['decision' => 'accept'], 200);
$t->check('an accepted file stays on the document as accepted', $b, 'GET', $docFiles, null, 200,
    static fn(array $r): bool => in_array('accepted', array_column($r['files'] ?? [], 'review'), true));
$sent3 = $portalSend($b, $invoiceId, 'comprovante.pdf', 'synthetic third receipt '.$tag);
$t->check('a member revokes the link of a waiting file', $a, 'POST',
    '/evidence/v1/spaces/'.$id.'/evidence/'.(string)($sent3['body']['upload']['evidenceId'] ?? '').'/revoke', null, 200);
$t->check('a file whose link was revoked cannot be accepted', $a, 'POST',
    $base.'/portal-uploads/'.(int)($sent3['body']['upload']['id'] ?? 0).'/review', ['decision' => 'accept'], 409,
    $notFound('portal_upload_withdrawn'));
$t->check('it can still be rejected', $a, 'POST',
    $base.'/portal-uploads/'.(int)($sent3['body']['upload']['id'] ?? 0).'/review', ['decision' => 'reject'], 200);
$t->check('an unknown sent file is not found', $a, 'POST', $base.'/portal-uploads/999999999/review',
    ['decision' => 'accept'], 404, $notFound('portal_upload_not_found'));
$portalAppConfig->deleteKey('librefinance', 'portal_file_reader');
$r = $portalSend($b, $invoiceId, 'a.pdf', 'x');
$t->record('without a reader nothing is sent', $r['code'] === 409
    && ($r['body']['error'] ?? null) === 'portal_files_unavailable', 'HTTP '.$r['code'], $r['body']);
// A reader that cannot create files in the root folder (it does not see the folder, or sees it through a
// read-only share) sends nothing: a clean 409, and no file, link or review row is left behind.
$noWriteUid = 'lfportalnowrite'.$tag;
$noWrite = \OC::$server->get(\OCP\IUserManager::class)->createUser($noWriteUid, bin2hex(random_bytes(16)).'Aa1!');
$portalAppConfig->setValueString('librefinance', 'portal_file_reader', $noWriteUid);
$portalTrace = static function () use ($dbc, $id, $invoiceId, $rootFolder, $a, $folderName, $tag): array {
    $count = static function (string $table, string $column, string $value) use ($dbc, $id): int {
        $q = $dbc->getQueryBuilder();
        $q->select($q->func()->count('*'))->from($table)
            ->where($q->expr()->eq('space_id', $q->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
            ->andWhere($q->expr()->eq($column, $q->createNamedParameter($value)));
        return (int)$q->executeQuery()->fetchOne();
    };
    $files = 0;
    $walk = static function ($folder) use (&$walk, &$files, $tag): void {
        foreach ($folder->getDirectoryListing() as $node) {
            if ($node instanceof \OCP\Files\Folder) {
                $walk($node);
            } elseif ($node->getContent() === 'synthetic refused receipt '.$tag) {
                $files++;
            }
        }
    };
    $walk($rootFolder->getUserFolder($a)->get($folderName));
    return ['evidence' => $count('lf_evidence', 'subject_id', 'invoice:'.$invoiceId),
        'uploads' => $count('lf_portal_uploads', 'invoice_id', (string)$invoiceId), 'files' => $files];
};
$traceBefore = $portalTrace();
$r = $portalSend($b, $invoiceId, 'a.pdf', 'synthetic refused receipt '.$tag);
$t->record('a reader that does not see the root folder sends nothing', $r['code'] === 409
    && ($r['body']['error'] ?? null) === 'portal_files_unavailable', 'HTTP '.$r['code'], $r['body']);
$t->record('nothing is left behind when the reader does not see the folder', $portalTrace() === $traceBefore
    && $traceBefore['files'] === 0, json_encode($portalTrace()));
$noWriteShare = $t->share($a, $folderName, 0, $noWriteUid);
$t->record('share the root folder read-only with the reader', ($noWriteShare['code'] ?? 0) === 200,
    'OCS '.($noWriteShare['code'] ?? '?'));
$t->record('the read-only reader sees the root folder', $rootFolder->getUserFolder($noWriteUid)
    ->getFirstNodeById($rootId)?->isCreatable() === false, 'node');
$r = $portalSend($b, $invoiceId, 'a.pdf', 'synthetic refused receipt '.$tag);
$t->record('a reader without create permission in the root folder sends nothing', $r['code'] === 409
    && ($r['body']['error'] ?? null) === 'portal_files_unavailable', 'HTTP '.$r['code'], $r['body']);
$t->record('nothing is left behind when the reader cannot create files', $portalTrace() === $traceBefore,
    json_encode($portalTrace()));
// occ librefinance:portal:reader shows, checks, sets and clears the reader.
$readerCommand = static function (array $args): array {
    $command = \OC::$server->get(\OCA\LibreFinance\Command\PortalReader::class);
    $out = new \Symfony\Component\Console\Output\BufferedOutput();
    $code = $command->run(new \Symfony\Component\Console\Input\ArrayInput($args), $out);
    return ['code' => $code, 'out' => $out->fetch()];
};
$r = $readerCommand([]);
$t->record('the reader command shows the current reader and its read-only access', $r['code'] === 0
    && str_contains($r['out'], 'Portal file reader: '.$noWriteUid)
    && str_contains($r['out'], 'Workspace '.$id.' ')
    && str_contains($r['out'], ': root '.$rootId.': read yes, create no'), $r['out']);
$r = $readerCommand(['uid' => 'lf-no-such-user-'.$tag]);
$t->record('the reader command refuses an unknown account and changes nothing', $r['code'] === 1
    && $portalAppConfig->getValueString('librefinance', 'portal_file_reader', '') === $noWriteUid, $r['out']);
$noWrite->setEnabled(false);
$r = $readerCommand(['uid' => $noWriteUid]);
$t->record('the reader command refuses a disabled account', $r['code'] === 1
    && str_contains($r['out'], 'disabled'), $r['out']);
$r = $readerCommand([]);
$t->record('the reader command fails for a configured but disabled account', $r['code'] === 1
    && str_contains($r['out'], 'Portal file reader: '.$noWriteUid) && str_contains($r['out'], 'disabled'), $r['out']);
$t->record('remove the read-only share', $t->unshare($a, (int)($noWriteShare['id'] ?? 0)) === 200, 'OCS');
$noWrite->delete();
$r = $readerCommand(['--clear' => true]);
$t->record('the reader command clears the reader', $r['code'] === 0
    && $portalAppConfig->getValueString('librefinance', 'portal_file_reader', '') === '', $r['out']);
$r = $readerCommand([]);
$t->record('the reader command says when no reader is set', $r['code'] === 0
    && str_contains($r['out'], 'not set'), $r['out']);
$r = $readerCommand(['uid' => $a, '--clear' => true]);
$t->record('the reader command refuses an account together with --clear', $r['code'] === 2, $r['out']);
$r = $readerCommand(['uid' => $a]);
$t->record('the reader command sets a reader that can create files in the root', $r['code'] === 0
    && $portalAppConfig->getValueString('librefinance', 'portal_file_reader', '') === $a
    && str_contains($r['out'], ': root '.$rootId.': read yes, create yes'), $r['out']);
$r = $t->requestImage($b, '/portal/spaces/'.$id.'/contacts/'.$contactId.'/documents/'.$invoiceId.'/files/'.$hiddenEvidence);
$t->record('a file of another document is not served through this one', $r['code'] === 404
    && (json_decode($r['body'], true)['error'] ?? null) === 'evidence_not_found', 'HTTP '.$r['code']);
// The reader usually sees the files folder through a share (a Team folder or a shared folder): the share
// checks follow the reader, not the portal account.
$shareReaderUid = 'lfportalreader'.$tag;
$shareReader = \OC::$server->get(\OCP\IUserManager::class)->createUser($shareReaderUid, bin2hex(random_bytes(16)).'Aa1!');
$readerShare = $t->share($a, $portalFile, 0, $shareReaderUid);
$t->record('share the file with a service account', ($readerShare['code'] ?? 0) === 200, 'OCS '.($readerShare['code'] ?? '?'));
$portalAppConfig->setValueString('librefinance', 'portal_file_reader', $shareReaderUid);
$r = $t->requestImage($b, '/portal/spaces/'.$id.'/contacts/'.$contactId.'/documents/'.$invoiceId.'/files/'.$portalEvidence);
$t->record('a reader that sees the file through a share serves it', $r['code'] === 200 && $r['body'] === $portalBytes,
    'HTTP '.$r['code']);
// A disabled reader is no reader: the portal behaves as if none were configured.
$shareReader->setEnabled(false);
$r = $t->requestImage($b, '/portal/spaces/'.$id.'/contacts/'.$contactId.'/documents/'.$invoiceId.'/files/'.$portalEvidence);
$t->record('a disabled reader downloads nothing', $r['code'] === 409
    && (json_decode($r['body'], true)['error'] ?? null) === 'portal_files_unavailable', 'HTTP '.$r['code']);
$t->check('a disabled reader lists no file names', $b, 'GET', $docFiles, null, 200,
    static fn(array $r): bool => ($r['downloadable'] ?? null) === false && isset($r['files'][0])
        && array_key_exists('name', $r['files'][0]) && $r['files'][0]['name'] === null);
$r = $portalSend($b, $invoiceId, 'a.pdf', 'synthetic refused receipt '.$tag);
$t->record('a disabled reader sends nothing', $r['code'] === 409
    && ($r['body']['error'] ?? null) === 'portal_files_unavailable', 'HTTP '.$r['code'], $r['body']);
$portalAppConfig->setValueString('librefinance', 'portal_file_reader', $a);
$t->record('remove the service account share', $t->unshare($a, (int)($readerShare['id'] ?? 0)) === 200, 'OCS');
$shareReader->delete();
$t->check('a hidden document lists no files', $b, 'GET', $portalDocs.'/'.$draftId.'/files', null, 404,
    $notFound('portal_document_not_found'));
$r = $t->requestImage($b, '/portal/spaces/'.$id.'/contacts/'.$contactId.'/documents/'.$draftId.'/files/'.$hiddenEvidence);
$t->record('a file of a hidden document is not downloaded', $r['code'] === 404
    && (json_decode($r['body'], true)['error'] ?? null) === 'portal_document_not_found', 'HTTP '.$r['code']);
$t->check('a document of another contact lists no files', $b, 'GET',
    '/portal/spaces/'.$id.'/contacts/'.$otherContact.'/documents/'.$invoiceId.'/files', null, 404,
    $notFound('portal_grant_not_found'));
$t->check('a member without the grant gets no portal files', $a, 'GET', $docFiles, null, 404,
    $notFound('portal_grant_not_found'));
// A deactivated contact disappears from the portal.
$t->check('grant the other contact too', $a, 'POST', $grants, ['uid' => $b, 'contactId' => $otherContact], 201);
$t->check('deactivate the other contact', $a, 'PUT', $base.'/contacts/'.$otherContact,
    ['name' => 'Synthetic portal other '.$tag, 'kind' => 'both', 'active' => false], 200);
$t->check('a deactivated contact leaves the portal list', $b, 'GET', '/portal', null, 200,
    static fn(array $r): bool => !in_array($otherContact, array_column($r['grants'] ?? [], 'contactId'), true)
        && in_array($contactId, array_column($r['grants'] ?? [], 'contactId'), true));
$t->check('a deactivated contact shows no documents', $b, 'GET',
    '/portal/spaces/'.$id.'/contacts/'.$otherContact.'/documents', null, 404, $notFound('portal_grant_not_found'));
$t->check('a deactivated contact cannot be granted', $a, 'POST', $grants, ['uid' => $a, 'contactId' => $otherContact], 404,
    $notFound('contact_not_found'));
$t->check('revoke the portal grant', $a, 'DELETE', $grants.'/'.$grantId, null, 200,
    static fn(array $r): bool => !in_array($grantId, array_column($r['grants'] ?? [], 'id'), true));
$t->check('a revoked grant shows nothing', $b, 'GET', $portalDocs, null, 404, $notFound('portal_grant_not_found'));
$r = $t->requestImage($b, '/portal/spaces/'.$id.'/contacts/'.$contactId.'/documents/'.$invoiceId.'/files/'.$portalEvidence);
$t->record('a revoked grant downloads nothing', $r['code'] === 404 && $r['body'] !== $portalBytes, 'HTTP '.$r['code']);
$portalAppConfig->deleteKey('librefinance', 'portal_file_reader');
$t->check('a revoked grant cannot be revoked again', $a, 'DELETE', $grants.'/'.$grantId, null, 404,
    $notFound('portal_grant_not_found'));
// A deleted account takes its portal access with it.
$um = \OC::$server->get(\OCP\IUserManager::class);
$goneUid = 'lfportalgone'.$tag;
$gone = $um->createUser($goneUid, bin2hex(random_bytes(16)).'Aa1!');
$t->check('grant an account that will be deleted', $a, 'POST', $grants, ['uid' => $goneUid, 'contactId' => $contactId], 201);
$gone->delete();
$gq = $dbc->getQueryBuilder();
$gq->select($gq->func()->count('*'))->from('lf_portal_grants')
    ->where($gq->expr()->eq('uid', $gq->createNamedParameter($goneUid)));
$t->record('a deleted account loses its portal grants', (int)$gq->executeQuery()->fetchOne() === 0, 'grants of deleted account');

// Widget sets per profile: a manager arranges one set per role and one for portal accounts; a member's own
// layout wins over the set of their role, which wins over the defaults.
$profiles = $base.'/dashboard-profiles';
$t->check('every profile starts with the defaults', $a, 'GET', $profiles, null, 200,
    static fn(array $r): bool => array_column($r['profiles'] ?? [], 'profile')
        === ['viewer', 'auditor', 'operator', 'manager', 'owner', 'portal']
        && !in_array(false, array_column($r['profiles'], 'isDefault'), true));
$ownerSet = [['id' => 'recentActivity', 'width' => 2, 'visible' => true], ['id' => 'summary', 'width' => 1, 'visible' => true],
    ['id' => 'cashflow', 'width' => 1, 'visible' => false], ['id' => 'bankAccounts', 'width' => 1, 'visible' => true],
    ['id' => 'quickActions', 'width' => 1, 'visible' => true]];
$t->check('save the owner set', $a, 'PUT', $profiles.'/owner', ['widgets' => $ownerSet], 200,
    static fn(array $r): bool => ($r['profiles'][4]['widgets'] ?? null) === $ownerSet && $r['profiles'][4]['isDefault'] === false);
$t->check('the owner home follows the owner set', $a, 'GET', $base.'/dashboard-layout', null, 200,
    static fn(array $r): bool => ($r['widgets'] ?? null) === $ownerSet);
$own = array_reverse($ownerSet);
$t->check('an own layout wins over the set', $a, 'PUT', $base.'/dashboard-layout', ['widgets' => $own], 200);
$t->check('the home shows the own layout', $a, 'GET', $base.'/dashboard-layout', null, 200,
    static fn(array $r): bool => ($r['widgets'] ?? null) === $own);
$t->check('dropping the own layout falls back to the owner set', $a, 'DELETE', $base.'/dashboard-layout', null, 200,
    static fn(array $r): bool => ($r['widgets'] ?? null) === $ownerSet);
$t->check('a portal set takes only portal widgets', $a, 'PUT', $profiles.'/portal', ['widgets' => $ownerSet], 422,
    static fn(array $r): bool => ($r['error'] ?? null) === 'invalid_dashboard_layout');
$t->check('an unknown profile is refused', $a, 'PUT', $profiles.'/admin', ['widgets' => $ownerSet], 422,
    static fn(array $r): bool => ($r['error'] ?? null) === 'invalid_dashboard_profile');
$legacyPortalSet = [['id' => 'portalOpen', 'width' => 2, 'visible' => true], ['id' => 'portalSummary', 'width' => 1, 'visible' => true],
    ['id' => 'portalHistory', 'width' => 1, 'visible' => false]];
$t->check('a portal set must place every portal widget', $a, 'PUT', $profiles.'/portal', ['widgets' => $legacyPortalSet], 422,
    static fn(array $r): bool => ($r['error'] ?? null) === 'invalid_dashboard_layout');
// A set saved before the payment details widget existed keeps its arrangement and gains the new widget.
\OC::$server->get(\OCP\IAppConfig::class)->setValueString('librefinance', 'dashboard_profile_v1_'.$id.'_portal',
    json_encode($legacyPortalSet, JSON_THROW_ON_ERROR), lazy: true);
$t->check('an older portal set gains the payment details widget', $a, 'GET', $profiles, null, 200,
    static fn(array $r): bool => ($r['profiles'][5]['widgets'] ?? null)
        === [...$legacyPortalSet, ['id' => 'portalPayment', 'width' => 2, 'visible' => true]]);
$portalSet = [['id' => 'portalOpen', 'width' => 2, 'visible' => true], ['id' => 'portalSummary', 'width' => 1, 'visible' => true],
    ['id' => 'portalPayment', 'width' => 1, 'visible' => true], ['id' => 'portalHistory', 'width' => 1, 'visible' => false]];
$t->check('save the portal set', $a, 'PUT', $profiles.'/portal', ['widgets' => $portalSet], 200);
$t->check('a non-member cannot read the sets', $b, 'GET', $profiles, null, 404);
$t->check('a non-member cannot change a set', $b, 'PUT', $profiles.'/portal', ['widgets' => $portalSet], 404);
$t->check('without portal access there is no portal layout', $b, 'GET', '/portal/spaces/'.$id.'/layout', null, 404,
    static fn(array $r): bool => ($r['error'] ?? null) === 'portal_grant_not_found');
$regrant = $t->check('grant the portal again', $a, 'POST', $grants, ['uid' => $b, 'contactId' => $contactId], 201);
$t->check('the portal account reads the portal set', $b, 'GET', '/portal/spaces/'.$id.'/layout', null, 200,
    static fn(array $r): bool => ($r['widgets'] ?? null) === $portalSet);
$t->check('turn the invoicing module off', $a, 'PUT', $base.'/modules/librefinance_invoicing', ['enabled' => false], 200);
$t->check('without invoicing the portal hides the workspace', $b, 'GET', '/portal', null, 200,
    static fn(array $r): bool => !in_array($id, array_column($r['grants'] ?? [], 'spaceId'), true));
$t->check('without invoicing the portal shows no documents', $b, 'GET', $portalDocs, null, 404,
    static fn(array $r): bool => ($r['error'] ?? null) === 'portal_grant_not_found');
$t->check('without invoicing there is no portal layout', $b, 'GET', '/portal/spaces/'.$id.'/layout', null, 404,
    static fn(array $r): bool => ($r['error'] ?? null) === 'portal_grant_not_found');
$portalAppConfig->setValueString('librefinance', 'portal_file_reader', $a);
$r = $readerCommand([]);
$t->record('the reader command names a workspace without invoicing but checks no folder there', $r['code'] === 0
    && preg_match('/^Workspace '.$id.' "[^\n]*": invoicing disabled, no portal$/m', $r['out']) === 1
    && !str_contains($r['out'], ': root '.$rootId.':'), $r['out']);
$portalAppConfig->deleteKey('librefinance', 'portal_file_reader');
$t->check('turn the invoicing module back on', $a, 'PUT', $base.'/modules/librefinance_invoicing', ['enabled' => true], 200);
$t->check('reset the owner set', $a, 'DELETE', $profiles.'/owner', null, 200,
    static fn(array $r): bool => $r['profiles'][4]['isDefault'] === true && $r['profiles'][5]['isDefault'] === false);
$t->check('the owner home is back to the defaults', $a, 'GET', $base.'/dashboard-layout', null, 200,
    static fn(array $r): bool => array_column($r['widgets'] ?? [], 'id') === ['summary', 'cashflow', 'bankAccounts', 'recentActivity', 'quickActions']);
foreach ($regrant['grants'] as $g) {
    if ($g['uid'] === $b) {
        $t->check('revoke the portal again', $a, 'DELETE', $grants.'/'.$g['id'], null, 200);
    }
}

// A member who is not a manager follows the set of their role and cannot change any set.
$t->check('make the second account a viewer', $a, 'POST', $base.'/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->check('a viewer cannot read the sets', $b, 'GET', $profiles, null, 403,
    static fn(array $r): bool => ($r['error'] ?? null) === 'permission_denied');
$t->check('a viewer cannot change a set', $b, 'PUT', $profiles.'/viewer', ['widgets' => $ownerSet], 403,
    static fn(array $r): bool => ($r['error'] ?? null) === 'permission_denied');
$t->check('a viewer cannot reset a set', $b, 'DELETE', $profiles.'/portal', null, 403,
    static fn(array $r): bool => ($r['error'] ?? null) === 'permission_denied');
$viewerSet = [['id' => 'quickActions', 'width' => 2, 'visible' => true], ['id' => 'summary', 'width' => 2, 'visible' => true],
    ['id' => 'cashflow', 'width' => 1, 'visible' => false], ['id' => 'bankAccounts', 'width' => 1, 'visible' => false],
    ['id' => 'recentActivity', 'width' => 1, 'visible' => true]];
$t->check('save the viewer set', $a, 'PUT', $profiles.'/viewer', ['widgets' => $viewerSet], 200,
    static fn(array $r): bool => ($r['profiles'][0]['widgets'] ?? null) === $viewerSet);
$t->check('the viewer home follows the viewer set', $b, 'GET', $base.'/dashboard-layout', null, 200,
    static fn(array $r): bool => ($r['widgets'] ?? null) === $viewerSet);
$t->check('the owner home ignores the viewer set', $a, 'GET', $base.'/dashboard-layout', null, 200,
    static fn(array $r): bool => ($r['widgets'] ?? null) !== $viewerSet);
$t->check('saving one profile keeps the others', $a, 'GET', $profiles, null, 200,
    static fn(array $r): bool => ($r['profiles'][5]['widgets'] ?? null) === $portalSet && $r['profiles'][0]['isDefault'] === false);
$t->check('remove the viewer', $a, 'DELETE', $base.'/members/'.$b, null, 200);

// Member capital: the invoice's own category names the equity account, and only that account is accepted.
// Its own workspace keeps the receipt numbers and balances checked above untouched.
$capitalBase = '/spaces/'.(int)$t->check('create a capital workspace', $a, 'POST', '/spaces',
    ['name'=>'Synthetic capital workflow','kind'=>'organization','currency'=>'BRL'], 201)['id'];
$capitalChart = array_column($t->check('read the capital chart', $a, 'GET', $capitalBase.'/accounts', null, 200)['accounts'],
    'id', 'code');
$otherAsset = $t->check('create an unrelated asset account', $a, 'POST', $capitalBase.'/accounts',
    ['code'=>'1110','name'=>'Synthetic receivables','class'=>'asset','isBank'=>false], 201);
$capitalContact = $t->check('create a synthetic member', $a, 'POST', $capitalBase.'/contacts',
    ['name'=>'Synthetic member','kind'=>'customer'], 201);
$capitalAccount = $t->check('create a synthetic capital account', $a, 'POST', $capitalBase.'/accounts',
    ['code'=>'CAP-'.$tag,'name'=>'Synthetic member capital','class'=>'equity','isBank'=>false], 201);
$capitalCategory = $t->check('create a capital category', $a, 'POST', $capitalBase.'/categories',
    ['code'=>'CAP_'.$tag,'name'=>'Synthetic capital','kind'=>'income','accountId'=>(int)$capitalAccount['id']], 201);
$capitalDoc = $t->checkModule('create a capital invoice', $a, $app, 'POST',
    $capitalBase.'/invoices', array_replace($baseDoc,['contactId'=>(int)$capitalContact['id']])+['number'=>'CAP-'.$tag,'kind'=>'invoice'], 201);
$capitalPath = $capitalBase.'/invoices/'.(int)$capitalDoc['id'];
$t->checkModule('issue the capital invoice', $a, $app, 'POST', $capitalPath.'/issue', [], 200);
$capitalPayment = array_replace($payment,['bankAccountId'=>$capitalChart['1000'],'counterAccountId'=>(int)$capitalAccount['id'],
    'amountMinor'=>10000,'operationKey'=>'workflow:capital:'.$tag]);
$t->checkModule('without the category the equity account is refused', $a, $app, 'POST',
    $capitalPath.'/cash-payments', $capitalPayment, 422,
    static fn(array $r):bool=>($r['error']??null)==='invalid_payment_counterpart');
$capitalVersion = (int)$t->checkModule('read the capital invoice', $a, $app, 'GET', $capitalPath, null, 200)['invoice']['version'];
$t->checkModule('classify the capital invoice', $a, $app, 'PUT', $capitalPath.'/category',
    ['categoryId'=>(int)$capitalCategory['id'],'expectedVersion'=>$capitalVersion], 200);
$t->checkModule('another balance sheet account is still refused', $a, $app, 'POST',
    $capitalPath.'/cash-payments', array_replace($capitalPayment,['counterAccountId'=>(int)$otherAsset['id']]), 422);
$t->checkModule('the capital receipt posts to equity', $a, $app, 'POST',
    $capitalPath.'/cash-payments', $capitalPayment, 201);

$t->finish();
