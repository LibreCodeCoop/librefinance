<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// Reversal (estorno) of a recorded invoice payment: the inverse journal is posted, the allocation and its
// obligation settlement are removed, the document is open again, and a history row stays. Synthetic data only.
require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';
use LibreFinance\Tests\Integration\TestHarness;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$tag = bin2hex(random_bytes(5));
$date = '2026-11-21';
$app = 'librefinance_invoicing';
$oblig = 'librefinance_obligations';
$space = $t->check('create isolated reversal workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic payment reversals', 'kind' => 'organization', 'currency' => 'BRL'], 201);
$id = (int)$space['id'];
$base = '/spaces/' . $id;
$chart = [];
foreach ($t->check('read default chart', $a, 'GET', $base . '/accounts', null, 200)['accounts'] as $row) {
    $chart[$row['code']] = (int)$row['id'];
}
$balances = static fn(): array => array_column(
    $t->check('read balances', $a, 'GET', $base . '/accounts', null, 200)['accounts'], 'balance_minor', 'code');
$contact = $t->check('create synthetic customer', $a, 'POST', $base . '/contacts',
    ['name' => 'Synthetic reversal customer', 'kind' => 'customer'], 201);
$issued = static function (string $number, int $cents) use ($t, $a, $app, $base, $contact, $date): int {
    $doc = $t->checkModule('create invoice ' . $number, $a, $app, 'POST', $base . '/invoices',
        ['number' => $number, 'kind' => 'invoice', 'contactId' => (int)$contact['id'], 'issueOn' => $date,
            'dueOn' => '2026-12-21', 'country' => 'BR',
            'lines' => [['description' => 'Synthetic service', 'quantity' => 1, 'unitPriceMinor' => $cents, 'taxRuleId' => null]]], 201);
    $t->checkModule('issue invoice ' . $number, $a, $app, 'POST', $base . '/invoices/' . (int)$doc['id'] . '/issue', [], 200);
    return (int)$doc['id'];
};
$pay = static function (int $invoiceId, int $cents, string $key) use ($t, $a, $app, $base, $chart, $date): array {
    return $t->checkModule('record receipt ' . $key, $a, $app, 'POST', $base . '/invoices/' . $invoiceId . '/cash-payments',
        ['bankAccountId' => $chart['1000'], 'counterAccountId' => $chart['4000'], 'amountMinor' => $cents,
            'paidOn' => $date, 'operationKey' => $key], 201);
};
$detail = static fn(int $invoiceId): array => $t->checkModule('read invoice', $a, $app, 'GET',
    $base . '/invoices/' . $invoiceId, null, 200);

$invoiceId = $issued('REV-' . $tag, 10000);
$before = $balances();
$first = $pay($invoiceId, 4000, 'reversal:first:' . $tag);
$secondKey = 'reversal:second:' . $tag;
$second = $pay($invoiceId, 6000, $secondKey);
$paid = $detail($invoiceId);
$t->record('two receipts settle the invoice', $paid['invoice']['status'] === 'paid' && count($paid['allocations']) === 2
    && $paid['paymentReversals'] === [], $paid['invoice']['status']);
[$firstAlloc, $secondAlloc] = array_map(static fn(array $r): int => (int)$r['id'], $paid['allocations']);
$obligationId = (int)$paid['obligationId'];
$reverse = static fn(int $allocationId): string => $base . '/invoices/' . $invoiceId . '/allocations/' . $allocationId . '/reverse';
$key = 'reverse:second:' . $tag;

$t->checkModule('another workspace cannot reverse the payment', $b, $app, 'POST', $reverse($secondAlloc),
    ['reason' => 'Synthetic', 'operationKey' => $key], 404);
$t->checkModule('a reason is required', $a, $app, 'POST', $reverse($secondAlloc),
    ['reason' => '  ', 'operationKey' => $key], 422, static fn(array $r): bool => ($r['error'] ?? null) === 'invalid_reason');
$t->checkModule('a valid request key is required', $a, $app, 'POST', $reverse($secondAlloc),
    ['reason' => 'Synthetic', 'operationKey' => 'short'], 422,
    static fn(array $r): bool => ($r['error'] ?? null) === 'invalid_idempotency_key');
$t->checkModule('an unknown allocation is not found', $a, $app, 'POST', $reverse(999999999),
    ['reason' => 'Synthetic', 'operationKey' => $key], 404,
    static fn(array $r): bool => ($r['error'] ?? null) === 'allocation_not_found');

// A claim of another module blocks the reversal and nothing changes.
$db = \OC::$server->get(\OCP\IDBConnection::class);
\OC::$server->get(\OCP\IUserSession::class)->setUser(\OC::$server->get(\OCP\IUserManager::class)->get($a));
$claims = \OC::$server->get(\OCA\LibreFinance\Service\JournalClaimService::class);
$db->beginTransaction();
$claims->claim($id, (int)$second['journalId'], 'librefinance_obligations', 'synthetic:' . $tag);
$db->commit();
$t->checkModule('a journal another module still uses is not reversed', $a, $app, 'POST', $reverse($secondAlloc),
    ['reason' => 'Synthetic', 'operationKey' => $key], 409, static fn(array $r): bool => ($r['error'] ?? null) === 'journal_claimed');
$t->record('the refused reversal changed nothing', count($detail($invoiceId)['allocations']) === 2
    && $balances()['1000'] === $before['1000'] + 10000, 'unchanged');
$db->beginTransaction();
$claims->release($id, (int)$second['journalId'], 'librefinance_obligations', 'synthetic:' . $tag);
// A bank statement match stays on the original journal: the money did move.
$claims->claim($id, (int)$second['journalId'], 'librefinance_banking', 'bank:synthetic' . $tag);
$db->commit();

$done = $t->checkModule('reverse the second receipt', $a, $app, 'POST', $reverse($secondAlloc),
    ['reason' => 'Synthetic refund', 'operationKey' => $key], 200,
    static fn(array $r): bool => $r['replayed'] === false && $r['status'] === 'partially_paid' && $r['paidMinor'] === 4000
        && $r['amountMinor'] === 6000 && $r['journalId'] === (int)$second['journalId'] && $r['reversalJournalId'] > 0);
$t->checkModule('the same request replays', $a, $app, 'POST', $reverse($secondAlloc),
    ['reason' => 'Synthetic refund', 'operationKey' => $key], 200,
    static fn(array $r): bool => $r['replayed'] === true && $r['reversalJournalId'] === $done['reversalJournalId']);
$t->checkModule('another key for the same payment replays instead of reversing twice', $a, $app, 'POST',
    $reverse($secondAlloc), ['reason' => 'Again', 'operationKey' => $key . ':other'], 200,
    static fn(array $r): bool => $r['replayed'] === true && $r['reversalJournalId'] === $done['reversalJournalId']);
$t->checkModule('the same key for another payment is a conflict', $a, $app, 'POST', $reverse($firstAlloc),
    ['reason' => 'Synthetic', 'operationKey' => $key], 409,
    static fn(array $r): bool => ($r['error'] ?? null) === 'idempotency_conflict');
$open = $detail($invoiceId);
$t->record('the invoice is open again for the reversed amount', $open['invoice']['status'] === 'partially_paid'
    && $open['invoice']['paid_minor'] === 4000 && $open['invoice']['remaining_minor'] === 6000
    && count($open['allocations']) === 1 && (int)$open['allocations'][0]['id'] === $firstAlloc
    && count($open['paymentReversals']) === 1 && $open['paymentReversals'][0]['reason'] === 'Synthetic refund'
    && $open['paymentReversals'][0]['reversal_journal_id'] === $done['reversalJournalId'], 'open', $open);
$t->record('the bank account holds only the remaining receipt', $balances()['1000'] === $before['1000'] + 4000, 'balance');
$journals = $t->check('read journals', $a, 'GET', $base . '/journals', null, 200)['journals'];
$inverse = array_values(array_filter($journals, static fn(array $j): bool => (int)$j['id'] === $done['reversalJournalId']));
$t->record('the inverse journal reverses the payment journal', count($inverse) === 1
    && (int)$inverse[0]['reversed_journal_id'] === (int)$second['journalId'], 'inverse', $inverse);
$q = $db->getQueryBuilder();
$q->select('module_id')->from('lf_journal_claims')
    ->where($q->expr()->eq('space_id', $q->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
    ->andWhere($q->expr()->eq('journal_id', $q->createNamedParameter((int)$second['journalId'], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
$t->record('only the bank match still claims the original journal',
    $q->executeQuery()->fetchAll(\PDO::FETCH_COLUMN) === ['librefinance_banking'], 'claims');
$t->checkModule('the receivable is open again for the reversed amount', $a, $oblig, 'GET',
    $base . '/obligations/' . $obligationId, null, 200,
    static fn(array $r): bool => ($r['obligation']['paid_minor'] ?? null) === 4000 && ($r['obligation']['status'] ?? null) === 'partial');
$t->checkModule('only the remaining receipt is a settlement', $a, $oblig, 'GET',
    $base . '/obligations/' . $obligationId . '/settlements', null, 200,
    static fn(array $r): bool => count($r['settlements'] ?? []) === 1 && $r['settlements'][0]['amount_minor'] === 4000);
$t->checkModule('replaying the reversed receipt never pays the invoice again', $a, $app, 'POST',
    $base . '/invoices/' . $invoiceId . '/cash-payments',
    ['bankAccountId' => $chart['1000'], 'counterAccountId' => $chart['4000'], 'amountMinor' => 6000,
        'paidOn' => $date, 'operationKey' => $secondKey], 409,
    static fn(array $r): bool => ($r['error'] ?? null) === 'idempotency_conflict');
$t->checkModule('a reversed journal cannot be linked to a document again', $a, $app, 'POST',
    $base . '/invoices/' . $invoiceId . '/allocations',
    ['bankAccountId' => $chart['1000'], 'journalId' => (int)$second['journalId'], 'amountMinor' => 6000], 409,
    static fn(array $r): bool => ($r['error'] ?? null) === 'journal_reversed');
$t->checkModule('the invoice can be paid again with a new receipt', $a, $app, 'POST',
    $base . '/invoices/' . $invoiceId . '/cash-payments',
    ['bankAccountId' => $chart['1000'], 'counterAccountId' => $chart['4000'], 'amountMinor' => 6000,
        'paidOn' => $date, 'operationKey' => 'reversal:third:' . $tag], 201,
    static fn(array $r): bool => $r['replayed'] === false);
$repaid = $detail($invoiceId);
$t->record('the new receipt settles the invoice', $repaid['invoice']['status'] === 'paid'
    && count($repaid['allocations']) === 2, 'repaid');
$thirdAlloc = (int)end($repaid['allocations'])['id'];

foreach ([[$thirdAlloc, 'third'], [$firstAlloc, 'first']] as [$allocationId, $name]) {
    $t->checkModule('reverse the ' . $name . ' receipt', $a, $app, 'POST', $reverse($allocationId),
        ['reason' => 'Synthetic correction', 'operationKey' => 'reverse:' . $name . ':' . $tag], 200,
        static fn(array $r): bool => $r['replayed'] === false);
}
$unpaid = $detail($invoiceId);
$t->record('with every receipt reversed the invoice is issued and unpaid', $unpaid['invoice']['status'] === 'issued'
    && $unpaid['invoice']['paid_minor'] === 0 && $unpaid['allocations'] === [] && count($unpaid['paymentReversals']) === 3,
    'unpaid', $unpaid);
$t->checkModule('the receivable is open again', $a, $oblig, 'GET', $base . '/obligations/' . $obligationId, null, 200,
    static fn(array $r): bool => ($r['obligation']['paid_minor'] ?? null) === 0 && ($r['obligation']['status'] ?? null) === 'open');
$t->record('the bank account is back to where it started', $balances()['1000'] === $before['1000'], 'balance');
$t->checkModule('an issued invoice without payments can be cancelled after the reversal', $a, $app, 'POST',
    $base . '/invoices/' . $invoiceId . '/cancel',
    ['expectedVersion' => (int)$unpaid['invoice']['version'], 'reason' => 'Synthetic test invoice'], 200);

// A linked movement: the allocation's own request key stays spent after its reversal.
$linkedId = $issued('REVL-' . $tag, 2000);
$deposit = static fn(string $name): int => (int)$t->check('post synthetic deposit ' . $name, $a, 'POST', $base . '/journals',
    ['debitId' => $chart['1000'], 'creditId' => $chart['4000'], 'amountMinor' => 2000, 'date' => $date,
        'memo' => 'Synthetic linked deposit', 'externalKey' => 'revl:' . $name . ':' . $tag], 201)['id'];
$linkKey = 'reversal:link:' . $tag;
$linkedJournal = $deposit('one');
$link = $t->checkModule('link a recorded deposit to the invoice', $a, $app, 'POST', $base . '/invoices/' . $linkedId . '/allocations',
    ['bankAccountId' => $chart['1000'], 'journalId' => $linkedJournal, 'amountMinor' => 2000, 'operationKey' => $linkKey], 201);
$t->checkModule('reverse the linked deposit', $a, $app, 'POST',
    $base . '/invoices/' . $linkedId . '/allocations/' . (int)$link['id'] . '/reverse',
    ['reason' => 'Synthetic wrong link', 'operationKey' => 'reverse:link:' . $tag], 200,
    static fn(array $r): bool => $r['status'] === 'issued' && $r['journalId'] === $linkedJournal);
$t->checkModule('the reversed allocation key cannot link another movement', $a, $app, 'POST',
    $base . '/invoices/' . $linkedId . '/allocations',
    ['bankAccountId' => $chart['1000'], 'journalId' => $deposit('two'), 'amountMinor' => 2000, 'operationKey' => $linkKey], 409,
    static fn(array $r): bool => ($r['error'] ?? null) === 'allocation_reversed');

// One document paid by several recorded movements, and a movement unlinked without undoing it.
$movements = static fn(string $query): array => $t->check('read movements ' . $query, $a, 'GET',
    $base . '/activity?' . $query, null, 200)['items'];
$ofJournal = static fn(array $items, int $journalId): array => array_values(array_filter($items,
    static fn(array $i): bool => $i['source'] === 'journal' && (int)$i['sourceId'] === $journalId));
$received = static fn(string $name, int $cents): int => (int)$t->check('post synthetic receipt ' . $name, $a, 'POST', $base . '/journals',
    ['debitId' => $chart['1000'], 'creditId' => $chart['4000'], 'amountMinor' => $cents, 'date' => $date,
        'memo' => 'Synthetic part ' . $name, 'externalKey' => 'part:' . $name . ':' . $tag], 201)['id'];
$splitId = $issued('SPLIT-' . $tag, 5000);
$otherId = $issued('SPLITB-' . $tag, 3000);
$partOne = $received('one', 3000);
$partTwo = $received('two', 2000);
$start = $balances();
$free = $movements('unlinked=1&direction=in');
$t->record('both receipts are offered', count($ofJournal($free, $partOne)) === 1 && count($ofJournal($free, $partTwo)) === 1
    && $ofJournal($free, $partOne)[0]['invoiceId'] === null, 'offered');
$t->record('reversed movements, reversals and planned items are not', $ofJournal($free, $linkedJournal) === []
    && array_filter($free, static fn(array $i): bool => $i['source'] === 'obligation') === []
    && $ofJournal($movements('unlinked=1'), $done['reversalJournalId']) === [], 'not offered');
$t->record('money that left is not offered as received', $movements('unlinked=1&direction=out') === [], 'direction');
$allocate = static fn(int $invoice, int $journal, int $cents, string $name, int $status = 201): array => $t->checkModule('link ' . $name, $a, $app,
    'POST', $base . '/invoices/' . $invoice . '/allocations', ['bankAccountId' => $chart['1000'], 'journalId' => $journal,
        'amountMinor' => $cents, 'operationKey' => 'split:' . $name . ':' . $tag], $status);
$allocate($splitId, $partOne, 3000, 'first');
$t->record('the first part leaves the rest open', $detail($splitId)['invoice']['status'] === 'partially_paid'
    && $detail($splitId)['invoice']['remaining_minor'] === 2000, 'partial');
$allocate($splitId, $partTwo, 2000, 'second');
$split = $detail($splitId);
$t->record('two movements settle one invoice', $split['invoice']['status'] === 'paid' && count($split['allocations']) === 2
    && array_column($split['allocations'], 'paid_on') === [$date, $date], 'paid', $split['allocations']);
$t->record('linking moves no money', $balances() === $start, 'balances');
$t->record('linked movements are no longer offered', $ofJournal($movements('unlinked=1'), $partOne) === []
    && $ofJournal($movements('unlinked=1'), $partTwo) === [], 'claimed');
$t->record('each movement names its invoice', array_map(static fn(int $j): mixed => $ofJournal($movements('state=posted'), $j)[0]['invoiceId'] ?? null,
    [$partOne, $partTwo]) === [$splitId, $splitId], 'invoice');

$partAlloc = (int)$split['allocations'][0]['id'];
$unlink = $base . '/invoices/' . $splitId . '/allocations/' . $partAlloc . '/unlink';
$unlinkKey = 'unlink:part:' . $tag;
// Reviewed against the bank statement: the review belongs to the movement and stays.
$db->beginTransaction();
$claims->claim($id, $partOne, 'librefinance_banking', 'bank:part' . $tag);
$db->commit();
// Settled by a payment batch: the batch would still say that it paid this document.
$batchItem = $db->getQueryBuilder();
$batchItem->insert('lf_payment_batch_items')->values(array_map(static fn(mixed $v): mixed => $batchItem->createNamedParameter($v), [
    'batch_id' => 0, 'space_id' => $id, 'position' => 1, 'destination' => 'synthetic', 'method' => 'pix', 'amount_cents' => 3000,
    'request_key' => 'synthetic:' . $tag, 'status' => 'paid', 'settled_journal_id' => $partOne, 'created_at' => time(), 'updated_at' => time()]))
    ->executeStatement();
$t->checkModule('a payment made by a batch is not unlinked', $a, $app, 'POST', $unlink, ['operationKey' => $unlinkKey], 409,
    static fn(array $r): bool => ($r['error'] ?? null) === 'payment_unlink_unavailable');
$batchItem = $db->getQueryBuilder();
$batchItem->delete('lf_payment_batch_items')->where($batchItem->expr()->eq('space_id', $batchItem->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
    ->executeStatement();
$t->record('and stays linked', count($detail($splitId)['allocations']) === 2, 'linked');
$t->checkModule('another workspace member cannot unlink', $b, $app, 'POST', $unlink, ['operationKey' => $unlinkKey], 404);
$t->checkModule('unlinking needs a valid key', $a, $app, 'POST', $unlink, ['operationKey' => 'short'], 422,
    static fn(array $r): bool => ($r['error'] ?? null) === 'invalid_idempotency_key');
$t->checkModule('unlink the first part', $a, $app, 'POST', $unlink, ['operationKey' => $unlinkKey], 200,
    static fn(array $r): bool => $r['replayed'] === false && $r['status'] === 'partially_paid' && $r['paidMinor'] === 2000
        && $r['journalId'] === $partOne && $r['amountMinor'] === 3000 && !array_key_exists('reversalJournalId', $r));
$t->checkModule('the same request replays', $a, $app, 'POST', $unlink, ['operationKey' => $unlinkKey], 200,
    static fn(array $r): bool => $r['replayed'] === true && $r['journalId'] === $partOne);
$t->checkModule('an unlinked payment cannot be reversed afterwards', $a, $app, 'POST',
    $base . '/invoices/' . $splitId . '/allocations/' . $partAlloc . '/reverse',
    ['reason' => 'Synthetic', 'operationKey' => 'reverse:part:' . $tag], 404,
    static fn(array $r): bool => ($r['error'] ?? null) === 'allocation_not_found');
$t->checkModule('the unlink key cannot reverse it either', $a, $app, 'POST',
    $base . '/invoices/' . $splitId . '/allocations/' . $partAlloc . '/reverse',
    ['reason' => 'Synthetic', 'operationKey' => $unlinkKey], 409,
    static fn(array $r): bool => ($r['error'] ?? null) === 'idempotency_conflict');
$after = $detail($splitId);
$t->record('the invoice keeps the other part and the history', $after['invoice']['remaining_minor'] === 3000
    && count($after['allocations']) === 1 && count($after['paymentReversals']) === 1
    && $after['paymentReversals'][0]['reversal_journal_id'] === 0, 'history', $after['paymentReversals']);
$q = $db->getQueryBuilder();
$q->select('module_id')->from('lf_journal_claims')
    ->where($q->expr()->eq('space_id', $q->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
    ->andWhere($q->expr()->eq('journal_id', $q->createNamedParameter($partOne, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
$t->record('its bank review is kept', $q->executeQuery()->fetchAll(\PDO::FETCH_COLUMN) === ['librefinance_banking'], 'claims');
$t->record('the movement stays: no balance changes', $balances() === $start, 'balances');
$t->record('and is offered again', count($ofJournal($movements('unlinked=1'), $partOne)) === 1, 'offered');
$t->checkModule('its receivable is open for that amount', $a, $oblig, 'GET', $base . '/obligations/' . (int)$after['obligationId'], null, 200,
    static fn(array $r): bool => ($r['obligation']['paid_minor'] ?? null) === 2000);
$allocate($otherId, $partOne, 3000, 'moved');
$t->record('it can pay the right invoice', $detail($otherId)['invoice']['status'] === 'paid', 'moved');
$t->checkModule('the refused old link does not come back', $a, $app, 'POST', $base . '/invoices/' . $splitId . '/allocations',
    ['bankAccountId' => $chart['1000'], 'journalId' => $partOne, 'amountMinor' => 3000, 'operationKey' => 'split:again:' . $tag], 409);

// A payment dated in a closed period is not reversed until the period is reopened.
$closedId = $issued('REVC-' . $tag, 3000);
$pay($closedId, 3000, 'reversal:closed:' . $tag);
$closedAlloc = (int)$detail($closedId)['allocations'][0]['id'];
$year = $t->check('define a synthetic November', $a, 'POST', $base . '/fiscal-years',
    ['key' => 'fy-rev', 'label' => 'Synthetic November', 'startsOn' => '2026-11-01', 'endsOn' => '2026-11-30'], 201)['year'];
$year = $t->check('define its single period', $a, 'POST', $base . '/fiscal-years/' . $year['id'] . '/periods',
    ['key' => 'fy-rev-p', 'label' => 'Synthetic November', 'startsOn' => '2026-11-01', 'endsOn' => '2026-11-30',
        'expectedRevision' => $year['revision']], 201)['year'];
$year = $t->check('prepare it for closure', $a, 'POST', $base . '/fiscal-years/' . $year['id'] . '/prepare',
    ['expectedRevision' => $year['revision']], 200)['year'];
$period = $year['periods'][0];
$closed = $t->check('close the period of the payment', $a, 'POST', $base . '/fiscal-periods/' . $period['id'] . '/close',
    ['expectedRevision' => $period['revision'], 'reason' => 'Synthetic close'], 200);
$closedPath = $base . '/invoices/' . $closedId . '/allocations/' . $closedAlloc . '/reverse';
$closedBody = ['reason' => 'Synthetic', 'operationKey' => 'reverse:closed:' . $tag];
$t->checkModule('a payment in a closed period is not reversed', $a, $app, 'POST', $closedPath, $closedBody, 409,
    static fn(array $r): bool => ($r['error'] ?? null) === 'fiscal_period_closed');
$t->checkModule('nor unlinked', $a, $app, 'POST', $base . '/invoices/' . $closedId . '/allocations/' . $closedAlloc . '/unlink',
    ['operationKey' => 'unlink:closed:' . $tag], 409, static fn(array $r): bool => ($r['error'] ?? null) === 'fiscal_period_closed');
$t->record('the refused reversal left the payment in place', $detail($closedId)['invoice']['status'] === 'paid', 'paid');
$t->check('reopen the period', $a, 'POST', $base . '/fiscal-periods/' . $period['id'] . '/reopen',
    ['expectedRevision' => $closed['period']['revision'], 'reason' => 'Synthetic reopen'], 200);
$t->checkModule('after reopening the payment is reversed', $a, $app, 'POST', $closedPath, $closedBody, 200,
    static fn(array $r): bool => $r['replayed'] === false && $r['status'] === 'issued');

$t->finish();
