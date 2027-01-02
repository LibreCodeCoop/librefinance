<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// Read-only financial API for extension modules (synthetic only): FinanceApi::cashEvents reports each
// realized receipt/payment of a window once (native allocations, imported document payments with or
// without their cash-basis journal, standalone journals; an imported payment whose journal is also
// allocated only as the allocation), never historical transfers/openings, native openings, their
// reversals or bank-to-bank moves (also when a document allocation claims them), skips and counts
// imported payments in a foreign currency, flags reversals and pages with an opaque window-bound
// cursor; documents() exposes
// the native and imported paid state (an imported paid document keeps paid_minor = 0); categoryTree()
// and contactsByIds() return classification context; customFieldValues() and contactsByTaxIds() return
// the module adjustments kept in core custom fields and their customers. Every read is space-scoped and
// capability-gated.

if (PHP_SAPI !== 'cli' || !is_string(getenv('LF_TEST_USER_PASS')) || getenv('LF_TEST_USER_PASS') === '') {
    fwrite(STDERR, "BLOCKED: requires the disposable integration lab\n");
    exit(2);
}
require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinance\Service\HistoricalCashPostingService;
use OCA\LibreFinance\Service\LedgerService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$inv = 'librefinance_invoicing';
$caller = 'librefinance_reports';
$tag = bin2hex(random_bytes(5));
$qInt = IQueryBuilder::PARAM_INT;
$db = Server::get(IDBConnection::class);
$session = Server::get(IUserSession::class);
$users = Server::get(IUserManager::class);
$api = Server::get(FinanceApi::class);

$space = (int)$t->check('create production read workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic production read ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$base = '/spaces/' . $space;
$chart = [];
foreach ($t->check('read production chart', $a, 'GET', $base . '/accounts', null, 200)['accounts'] as $acc) {
    $chart[(string)$acc['code']] = (int)$acc['id'];
}
$chart['1100'] = (int)$t->check('add second bank', $a, 'POST', $base . '/accounts',
    ['code' => '1100', 'name' => 'Synthetic second bank', 'class' => 'asset', 'isBank' => true], 201)['id'];
$chart['1900'] = (int)$t->check('add transfers-in-transit account', $a, 'POST', $base . '/accounts',
    ['code' => '1900', 'name' => 'Synthetic transit', 'class' => 'asset', 'isBank' => false], 201)['id'];
// Native opening balance of the second bank (confirmed through the product flow, key 'opening:'): an
// opening, not a realized receipt, so it is excluded even though it has a non-zero bank net.
$openingBody = ['date' => '2026-11-01', 'counterpartAccountId' => $chart['3000'],
    'balances' => [['accountId' => $chart['1100'], 'amountMinor' => 1500]]];
$openingPreview = $t->check('preview native opening balance', $a, 'POST', $base . '/opening-balances/preview',
    $openingBody, 200);
$nativeOpening = (int)$t->check('confirm native opening balance', $a, 'POST', $base . '/opening-balances/confirm',
    $openingBody + ['previewHash' => $openingPreview['previewHash'], 'confirmed' => true], 201)['journalId'];

// Category tree: an income parent with a leaf, an expense leaf ("customer costs") and an inactive leaf.
$incomeRoot = (int)$t->check('income parent category', $a, 'POST', $base . '/categories',
    ['code' => 'PRD_IN_' . $tag, 'name' => 'Synthetic production income', 'kind' => 'income',
        'accountId' => $chart['4000']], 201)['id'];
$incomeLeaf = (int)$t->check('income leaf category', $a, 'POST', $base . '/categories',
    ['code' => 'PRD_SVC_' . $tag, 'name' => 'Synthetic services', 'kind' => 'income', 'parentId' => $incomeRoot], 201)['id'];
$costLeaf = (int)$t->check('customer cost category', $a, 'POST', $base . '/categories',
    ['code' => 'PRD_CC_' . $tag, 'name' => 'Synthetic customer costs', 'kind' => 'expense',
        'accountId' => $chart['5000']], 201)['id'];
$inactive = (int)$t->check('archived category', $a, 'POST', $base . '/categories',
    ['code' => 'PRD_OLD_' . $tag, 'name' => 'Synthetic archived', 'kind' => 'income', 'parentId' => $incomeRoot], 201)['id'];
$dc = $db->getQueryBuilder();
$dc->update('lf_categories')->set('active', $dc->createNamedParameter(false, IQueryBuilder::PARAM_BOOL))
    ->where($dc->expr()->eq('id', $dc->createNamedParameter($inactive, $qInt)))->executeStatement();

$customer = (int)$t->check('customer contact with tax id', $a, 'POST', $base . '/contacts',
    ['name' => 'Synthetic customer', 'kind' => 'both', 'taxId' => 'SYN-TAX-0001'], 201)['id'];
$vendor = (int)$t->check('vendor contact', $a, 'POST', $base . '/contacts',
    ['name' => 'Synthetic vendor', 'kind' => 'vendor'], 201)['id'];

$journal = static function (string $label, string $date, int $debit, int $credit, int $minor,
    ?string $key = null, ?int $category = null) use ($t, $a, $base, $tag, $space, $session, $users): int {
    if ($key !== null && preg_match('/^(hctx|hctr|hcop):/i', $key) === 1) {
        // Historical cash-posting keys are reserved to the import's historical posting path.
        $previous = $session->getUser();
        $session->setUser($users->get($a));
        try {
            $posted = Server::get(LedgerService::class)->postHistoricalJournal($space, $date, 'Synthetic ' . $label, $key, [
                ['accountId' => $debit, 'functionalMinor' => $minor, 'kind' => 'conversion'],
                ['accountId' => $credit, 'functionalMinor' => -$minor, 'kind' => 'conversion'],
            ], $category);
        } finally {
            $session->setUser($previous);
        }
        $t->record('post historical journal ' . $label, (int)($posted['id'] ?? 0) > 0, 'journal id');
        return (int)$posted['id'];
    }
    $body = ['debitId' => $debit, 'creditId' => $credit, 'amountMinor' => $minor, 'date' => $date,
        'memo' => 'Synthetic ' . $label, 'externalKey' => $key ?? ('prd:' . $label . ':' . $tag)];
    if ($category !== null) {
        $body['categoryId'] = $category;
    }
    return (int)$t->check('post journal ' . $label, $a, 'POST', $base . '/journals', $body, 201)['id'];
};
$document = static function (string $label, string $kind, int $contact, string $due, int $minor, bool $issue = true)
    use ($t, $a, $inv, $base, $tag): int {
    $draft = $t->checkModule($label . ' draft', $a, $inv, 'POST', $base . '/invoices', [
        'number' => 'PRD-' . $label . '-' . $tag, 'kind' => $kind, 'contactId' => $contact,
        'issueOn' => '2026-10-01', 'dueOn' => $due, 'country' => 'GB',
        'lines' => [['description' => 'Synthetic line ' . $label, 'quantity' => 1,
            'unitPriceMinor' => $minor, 'taxRuleId' => null]]], 201);
    $id = (int)$draft['id'];
    if ($issue) {
        $t->checkModule($label . ' issues', $a, $inv, 'POST', $base . '/invoices/' . $id . '/issue',
            ['expectedVersion' => 0], 200);
    }
    return $id;
};
$allocate = static function (string $label, int $doc, int $journalId, int $minor) use ($t, $a, $inv, $base, $chart): void {
    $t->checkModule('allocate ' . $label, $a, $inv, 'POST', $base . '/invoices/' . $doc . '/allocations',
        ['journalId' => $journalId, 'bankAccountId' => $chart['1000'], 'amountMinor' => $minor], 201);
};
$setStatus = static function (int $doc, string $status) use ($db, $qInt): void {
    $q = $db->getQueryBuilder();
    $q->update('lfi_invoices')->set('status', $q->createNamedParameter($status))
        ->where($q->expr()->eq('id', $q->createNamedParameter($doc, $qInt)))->executeStatement();
};
$origin = static function (int $doc, string $sourceStatus, int $total, int $paid, ?string $notes = null) use ($db, $qInt, $space, $tag): void {
    $o = $db->getQueryBuilder();
    $o->insert('lfi_bill_origins')->values([
        'space_id' => $o->createNamedParameter($space, $qInt), 'invoice_id' => $o->createNamedParameter($doc, $qInt),
        'source_status' => $o->createNamedParameter($sourceStatus),
        'source_reference' => $o->createNamedParameter('synthetic:prd:' . $tag),
        'source_total_minor' => $o->createNamedParameter($total, $qInt),
        'source_paid_minor' => $o->createNamedParameter($paid, $qInt),
        'outstanding_minor' => $o->createNamedParameter($total - $paid, $qInt),
        'created_by' => $o->createNamedParameter('lfmaintestA'), 'created_at' => $o->createNamedParameter(time(), $qInt),
        'source_notes' => $o->createNamedParameter($notes),
    ])->executeStatement();
};
$system = 'synthetic';
$company = 'synthetic-company-' . $tag;
$history = static function (int $doc, string $tx, string $day, string $direction, int $minor, int $rowSpace,
    string $rowCurrency = 'BRL') use ($db, $qInt, $chart, $system, $company, $tag): int {
    $h = $db->getQueryBuilder();
    $h->insert('lfi_hist_payments')->values([
        'space_id' => $h->createNamedParameter($rowSpace, $qInt), 'invoice_id' => $h->createNamedParameter($doc, $qInt),
        'source_tx_id' => $h->createNamedParameter($tx), 'booking_date' => $h->createNamedParameter($day),
        'direction' => $h->createNamedParameter($direction), 'amount_minor' => $h->createNamedParameter($minor, $qInt),
        'currency' => $h->createNamedParameter($rowCurrency), 'scale' => $h->createNamedParameter(2, $qInt),
        'account_id' => $h->createNamedParameter($chart['1000'], $qInt),
        'source_system' => $h->createNamedParameter($system), 'source_company_id' => $h->createNamedParameter($company),
        'source_instance_id' => $h->createNamedParameter('synthetic-instance'),
        'claim_hash' => $h->createNamedParameter(hash('sha256', 'prd|' . $rowSpace . '|' . $tx . '|' . $tag)),
        'created_by' => $h->createNamedParameter('lfmaintestA'), 'created_at' => $h->createNamedParameter(time(), $qInt),
    ])->executeStatement();
    return (int)$db->lastInsertId('*PREFIX*lfi_hist_payments');
};
$hctx = static fn(string $tx): string => HistoricalCashPostingService::key(HistoricalCashPostingService::TRANSACTION,
    $system, $company, $tx);

// Native sale paid by two partial allocations in two months.
$native = $document('native-sale', 'invoice', $customer, '2026-11-30', 10000);
$dep1 = $journal('native-deposit-1', '2026-11-10', $chart['1000'], $chart['4000'], 4000);
$dep2 = $journal('native-deposit-2', '2026-12-05', $chart['1000'], $chart['4000'], 6000);
$allocate('native first part', $native, $dep1, 4000);
$allocate('native second part', $native, $dep2, 6000);
// Native bill paid once (customer cost).
$bill = $document('native-bill', 'bill', $vendor, '2026-11-15', 2500);
$billPay = $journal('native-bill-payment', '2026-11-16', $chart['5000'], $chart['1000'], 2500);
$t->checkModule('allocate native bill', $a, $inv, 'POST', $base . '/invoices/' . $bill . '/allocations',
    ['journalId' => $billPay, 'bankAccountId' => $chart['1000'], 'amountMinor' => 2500], 201);
// Imported sale, paid in the source: evidence only (paid_minor 0) with two dated source payments, one
// with its cash-basis journal and one whose journal was never posted (e.g. unmapped category).
$imported = $document('imported-paid', 'invoice', $customer, '2026-11-20', 9000);
$setStatus($imported, 'paid');
$origin($imported, 'paid', 9000, 9000, "Cooperado: Teste, CPF: 00000000191, Valor: R$ 90,00\n\tsegunda linha");
$hist1 = $history($imported, 'tx-1-' . $tag, '2026-11-21', 'in', 5000, $space);
$hist2 = $history($imported, 'tx-2-' . $tag, '2026-12-02', 'in', 4000, $space);
$histJournal = $journal('imported-payment-1', '2026-11-21', $chart['1000'], $chart['4000'], 5000, $hctx('tx-1-' . $tag));
// A stray history row stored under another space never attaches to this space's document.
$history($imported, 'tx-x-' . $tag, '2026-11-22', 'in', 777, $space + 1000000);
// A row stored under this space but pointing at another space's document never joins it
// (i.space_id = h.space_id).
$other = (int)$t->check('create a second space', $a, 'POST', '/spaces',
    ['name' => 'Synthetic other space ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$otherContact = (int)$t->check('contact of the second space', $a, 'POST', '/spaces/' . $other . '/contacts',
    ['name' => 'Synthetic other customer', 'kind' => 'both'], 201)['id'];
$otherDoc = (int)$t->checkModule('document of the second space', $a, $inv, 'POST', '/spaces/' . $other . '/invoices', [
    'number' => 'PRD-other-' . $tag, 'kind' => 'invoice', 'contactId' => $otherContact,
    'issueOn' => '2026-10-01', 'dueOn' => '2026-11-30', 'country' => 'GB',
    'lines' => [['description' => 'Synthetic other line', 'quantity' => 1, 'unitPriceMinor' => 778,
        'taxRuleId' => null]]], 201)['id'];
$history($otherDoc, 'tx-y-' . $tag, '2026-11-23', 'in', 778, $space);
// Imported archived (deleted at source), cancelled and unpaid issued documents.
$archived = $document('imported-archived', 'invoice', $customer, '2026-11-25', 1200, false);
$setStatus($archived, 'archived');
$origin($archived, 'open', 1200, 0);
$cancelled = $document('cancelled', 'invoice', $customer, '2026-11-26', 1300);
$setStatus($cancelled, 'cancelled');
$unpaid = $document('unpaid', 'invoice', $customer, '2026-12-10', 1400);
// Standalone journals: general income above 2^31 minor, an expense with category, a bank-to-bank
// transfer, a historical transfer and opening (excluded by key even with a non-zero bank net), a
// standalone imported movement (hctx without document payment) and a reversed journal.
$big = 5000000000;
$income = $journal('general-income', '2026-11-05', $chart['1000'], $chart['4000'], $big, null, $incomeLeaf);
$expense = $journal('customer-cost', '2026-11-06', $chart['5000'], $chart['1000'], 700, null, $costLeaf);
$journal('bank-transfer', '2026-11-07', $chart['1100'], $chart['1000'], 300);
$hctr = $journal('historical-transfer', '2026-11-08', $chart['1000'], $chart['1900'], 800,
    HistoricalCashPostingService::key(HistoricalCashPostingService::TRANSFER, $system, $company, 'tr-' . $tag));
$hcop = $journal('historical-opening', '2026-11-01', $chart['1000'], $chart['3000'], 900,
    HistoricalCashPostingService::key(HistoricalCashPostingService::OPENING, $system, $company, 'op-' . $tag));
$movement = $journal('imported-movement', '2026-11-09', $chart['1000'], $chart['4000'], 650, $hctx('mv-' . $tag));
$toReverse = $journal('reversed-income', '2026-11-11', $chart['1000'], $chart['4000'], 1100);
$reversal = (int)$t->check('reverse standalone income', $a, 'POST', $base . '/journals/' . $toReverse . '/reverse', null, 200)['id'];

$as = static function (string $uid, callable $fn) use ($session, $users): mixed {
    $previous = $session->getUser();
    $session->setUser($users->get($uid));
    try {
        return $fn();
    } finally {
        $session->setUser($previous);
    }
};
$code = static function (string $uid, callable $fn) use ($as): string {
    try {
        $as($uid, $fn);
        return 'ok';
    } catch (\DomainException $e) {
        return $e->getMessage();
    }
};
$walk = static function (string $from, string $through, int $limit) use ($as, $api, $a, $space, $caller): array {
    $events = [];
    $cursor = null;
    $pages = 0;
    do {
        $page = $as($a, fn() => $api->cashEvents($space, $caller, $from, $through, $cursor, $limit));
        if (count($page['events']) > $limit || ++$pages > 1000) {
            return ['events' => [], 'pages' => -1];
        }
        array_push($events, ...$page['events']);
        $cursor = $page['nextCursor'];
    } while ($cursor !== null);
    return ['events' => $events, 'pages' => $pages];
};

// Baseline of the read-only check, taken before the first module read.
$count = static function (string $table) use ($db, $space): int {
    $r = $db->executeQuery('SELECT COUNT(*) FROM `*PREFIX*' . $table . '` WHERE `space_id` = ?', [$space]);
    try { return (int)$r->fetchOne(); } finally { $r->closeCursor(); }
};
$before = [$count('lf_journals'), $count('lf_postings'), $count('lfi_allocations'), $count('lfi_invoices')];

$all = $walk('2000-01-01', '2099-12-31', 200);
$byKey = [];
foreach ($all['events'] as $e) {
    $byKey[$e['eventKey']] = $e;
}
$journalIds = array_values(array_filter(array_column($all['events'], 'journalId')));
$t->record('every economic event is reported exactly once', count($byKey) === count($all['events'])
    && count($journalIds) === count(array_unique($journalIds)) && $all['pages'] === 1,
    'unique event keys and journals', ['events' => count($all['events'])]);
$sources = array_count_values(array_column($all['events'], 'source'));
$t->record('three native allocations, two imported payments and five standalone journals',
    ($sources['allocation'] ?? 0) === 3 && ($sources['historical_payment'] ?? 0) === 2 && ($sources['journal'] ?? 0) === 5,
    'source counts', $sources);
$t->record('imported payment journal is reported once, as the document payment', isset($byKey['hist:' . $hist1])
    && $byKey['hist:' . $hist1]['journalId'] === $histJournal && $byKey['hist:' . $hist1]['documentId'] === $imported
    && !isset($byKey['journal:' . $histJournal]), 'hctx dedup');
$t->record('imported payment without a journal is still evidence of the receipt', isset($byKey['hist:' . $hist2])
    && $byKey['hist:' . $hist2]['journalId'] === null && $byKey['hist:' . $hist2]['amountMinor'] === 4000
    && $byKey['hist:' . $hist2]['direction'] === 'in' && $byKey['hist:' . $hist2]['bookedOn'] === '2026-12-02', 'evidence only');
$t->record('allocated journals are reported only as allocations', !isset($byKey['journal:' . $dep1])
    && !isset($byKey['journal:' . $dep2]) && !isset($byKey['journal:' . $billPay])
    && count(array_filter($all['events'], static fn(array $e): bool => $e['source'] === 'allocation'
        && $e['documentId'] === $native)) === 2, 'allocation dedup');
$billEvent = array_values(array_filter($all['events'], static fn(array $e): bool => $e['documentId'] === $bill))[0] ?? null;
$t->record('a bill allocation is an outflow', $billEvent !== null && $billEvent['direction'] === 'out'
    && $billEvent['amountMinor'] === 2500, 'bill payment');
$t->record('historical transfers, openings and bank-to-bank moves are excluded', !isset($byKey['journal:' . $hctr])
    && !isset($byKey['journal:' . $hcop]) && count(array_filter($all['events'],
        static fn(array $e): bool => $e['amountMinor'] === 300)) === 0, 'exclusions');
$t->record('a native opening balance is not a cash event', $nativeOpening > 0 && !isset($byKey['journal:' . $nativeOpening])
    && !in_array($nativeOpening, $journalIds, true) && count(array_filter($all['events'],
        static fn(array $e): bool => $e['amountMinor'] === 1500)) === 0, 'opening: excluded');
$t->record('a standalone imported movement stays a journal event', isset($byKey['journal:' . $movement])
    && $byKey['journal:' . $movement]['documentId'] === null, 'hctx without document payment');
$t->record('reversed journal is flagged and its reversal points back', ($byKey['journal:' . $toReverse]['reversed'] ?? null) === true
    && ($byKey['journal:' . $reversal]['reversalOfJournalId'] ?? null) === $toReverse
    && ($byKey['journal:' . $reversal]['direction'] ?? null) === 'out'
    && ($byKey['journal:' . $income]['reversed'] ?? null) === false, 'reversal flags');
$t->record('money above 2^31 minor stays an exact integer with category and bank', ($byKey['journal:' . $income]['amountMinor'] ?? null) === $big
    && is_int($byKey['journal:' . $income]['amountMinor']) && $byKey['journal:' . $income]['categoryId'] === $incomeLeaf
    && $byKey['journal:' . $income]['bankAccountId'] === $chart['1000']
    && ($byKey['journal:' . $expense]['direction'] ?? null) === 'out' && $byKey['journal:' . $expense]['categoryId'] === $costLeaf,
    'bigint round trip');
$t->record('foreign-space history rows are never reported', count(array_filter($all['events'],
    static fn(array $e): bool => $e['amountMinor'] === 777)) === 0, 'space filter');
$t->record('a history row pointing at another space\'s document is never reported', count(array_filter($all['events'],
    static fn(array $e): bool => $e['amountMinor'] === 778 || $e['documentId'] === $otherDoc)) === 0, 'document space join');

// Window: the cash-flow report of the same window equals the journal-backed events plus the excluded
// historical transfer and opening and the native opening balance (bank-to-bank moves are neutral in both).
$nov = $walk('2026-11-01', '2026-11-30', 200);
$signed = 0;
foreach ($nov['events'] as $e) {
    if ($e['journalId'] !== null) {
        $signed += $e['direction'] === 'in' ? $e['amountMinor'] : -$e['amountMinor'];
    }
}
$flow = $as($a, fn() => $api->cashFlow($space, $caller, '2026-11-01', '2026-11-30'));
$t->record('journal-backed events reconcile with cashFlow minus historical transfers and openings',
    $flow['netMinor'] === $signed + 800 + 900 + 1500, 'cash-flow parity', ['net' => $flow['netMinor'], 'events' => $signed]);
$t->record('the window excludes events booked outside it', !in_array('2026-12-05', array_column($nov['events'], 'bookedOn'), true)
    && !in_array('2026-12-02', array_column($nov['events'], 'bookedOn'), true)
    && in_array('hist:' . $hist1, array_column($nov['events'], 'eventKey'), true), 'window filter');
$first = $as($a, fn() => $api->cashEvents($space, $caller, '2000-01-01', '2099-12-31'));
$t->record('cash events carry the book currency and its precision', $first['currency'] === 'BRL'
    && $first['currencyPrecision'] === 2 && $first['nextCursor'] === null, 'BRL scale 2');

$order = array_column($all['events'], 'eventKey');
foreach ([1, 2, 3, 7] as $limit) {
    $paged = $walk('2000-01-01', '2099-12-31', $limit);
    $t->record('paging with limit ' . $limit . ' walks every event once in a stable order',
        array_column($paged['events'], 'eventKey') === $order
        && $paged['pages'] === (int)ceil(count($order) / $limit), 'paging', ['pages' => $paged['pages']]);
}
$page = $as($a, fn() => $api->cashEvents($space, $caller, '2000-01-01', '2099-12-31', null, 2));
$t->record('a cursor of another window is refused', $code($a, fn() => $api->cashEvents($space, $caller,
    '2000-01-01', '2098-12-31', $page['nextCursor'], 2)) === 'invalid_cursor', 'window-bound cursor');
$t->record('a malformed cursor is refused', $code($a, fn() => $api->cashEvents($space, $caller,
    '2000-01-01', '2099-12-31', 'eyJ2IjoyfQ', 2)) === 'invalid_cursor', 'malformed cursor');
$t->record('a reversed period is refused', $code($a, fn() => $api->cashEvents($space, $caller,
    '2026-12-01', '2026-11-01')) === 'invalid_period', 'invalid_period');
$t->record('an impossible date is refused', $code($a, fn() => $api->cashEvents($space, $caller,
    '2026-02-30', '2026-03-01')) === 'invalid_date', 'invalid_date');

// Documents.
$docs = $as($a, fn() => $api->documents($space, $caller, [$native, $bill, $imported, $archived, $cancelled, $unpaid]));
$d = [];
foreach ($docs['documents'] as $row) {
    $d[$row['id']] = $row;
}
$t->record('documents by id return all requested kinds and statuses', count($d) === 6 && $docs['nextAfterId'] === null
    && $docs['currencyPrecision'] === 2, 'by ids');
$t->record('native paid sale: paidMinor from allocations, no evidence', ($d[$native]['status'] ?? null) === 'paid'
    && $d[$native]['paidMinor'] === 10000 && $d[$native]['evidencePaidMinor'] === 0 && $d[$native]['historical'] === false
    && $d[$native]['totalMinor'] === 10000 && $d[$native]['subtotalMinor'] === 10000
    && count($d[$native]['lines']) === 1 && $d[$native]['lines'][0]['baseMinor'] === 10000
    && is_int($d[$native]['lines'][0]['id']) && $d[$native]['lines'][0]['id'] > 0
    && $d[$native]['contactId'] === $customer, 'native paid');
$t->record('imported paid sale keeps paidMinor 0 and exposes its evidence', ($d[$imported]['status'] ?? null) === 'paid'
    && $d[$imported]['paidMinor'] === 0 && $d[$imported]['evidencePaidMinor'] === 9000
    && $d[$imported]['historicalPaymentsMinor'] === 9000 && $d[$imported]['historical'] === true
    && $d[$imported]['sourceStatus'] === 'paid', 'paid_minor = 0 trap');
$t->record('documents expose the imported source notes exactly, and null without notes',
    ($d[$imported]['notes'] ?? null) === "Cooperado: Teste, CPF: 00000000191, Valor: R$ 90,00\n\tsegunda linha"
    && array_key_exists('notes', $d[$native]) && $d[$native]['notes'] === null, 'notes');
$t->record('archived document is returned and flagged', ($d[$archived]['archived'] ?? null) === true
    && $d[$archived]['status'] === 'archived' && $d[$archived]['historical'] === true
    && ($d[$cancelled]['status'] ?? null) === 'cancelled' && $d[$cancelled]['archived'] === false
    && ($d[$unpaid]['status'] ?? null) === 'issued' && $d[$unpaid]['paidMinor'] === 0, 'statuses');
$t->record('bill is an obligation document', ($d[$bill]['kind'] ?? null) === 'bill' && $d[$bill]['paidMinor'] === 2500
    && $d[$bill]['contactId'] === $vendor, 'bill');
$window = $as($a, fn() => $api->documents($space, $caller, [], 'invoice', '2026-11-20', '2026-12-31',
    ['issued', 'partially_paid', 'paid']));
$t->record('due window with statuses returns only matching sales', array_column($window['documents'], 'id') === [$native, $imported, $unpaid],
    'due window', ['ids' => array_column($window['documents'], 'id')]);
$walked = [];
$after = 0;
do {
    $p = $as($a, fn() => $api->documents($space, $caller, [], null, null, null, null, $after));
    array_push($walked, ...array_column($p['documents'], 'id'));
    $after = $p['nextAfterId'] ?? 0;
} while ($p['nextAfterId'] !== null);
$t->record('afterId walk returns every document of the space once', count($walked) === 6
    && count(array_unique($walked)) === 6, 'afterId');

// Classification context.
$tree = $as($a, fn() => $api->categoryTree($space, $caller));
$cat = [];
foreach ($tree['categories'] as $row) {
    $cat[$row['id']] = $row;
}
$t->record('category tree includes parents and inactive categories', ($cat[$incomeLeaf]['parentId'] ?? null) === $incomeRoot
    && array_key_exists($incomeRoot, $cat) && $cat[$incomeRoot]['parentId'] === null && ($cat[$inactive]['active'] ?? null) === false
    && ($cat[$costLeaf]['kind'] ?? null) === 'expense' && $tree['nextAfterId'] === null, 'category tree');
$contactList = $as($a, fn() => $api->contactsByIds($space, $caller, [$vendor, $customer, 999999999]))['contacts'];
$contacts = array_column($contactList, null, 'id');
$t->record('contacts by ids return a list of objects with tax id and kind, unknown ids absent',
    array_is_list($contactList) && array_column($contactList, 'id') === [min($customer, $vendor), max($customer, $vendor)]
    && ($contacts[$customer]['taxId'] ?? null) !== null && ($contacts[$vendor]['kind'] ?? null) === 'vendor',
    'contacts');

// Cross-space isolation: ids of another space are silently absent.
$foreignDoc = $as($a, fn() => $api->documents($other, $caller, [$native, $imported]));
$foreignContacts = $as($a, fn() => $api->contactsByIds($other, $caller, [$customer]));
$foreignEvents = $as($a, fn() => $api->cashEvents($other, $caller, '2000-01-01', '2099-12-31'));
$t->record('another space sees none of these documents, contacts or events', $foreignDoc['documents'] === []
    && $foreignContacts['contacts'] === [] && $foreignEvents['events'] === [], 'cross-space');

// Authorization and availability.
$t->record('a non-member is refused', $code($b, fn() => $api->cashEvents($space, $caller, '2026-01-01', '2026-12-31'))
    !== 'ok', 'non-member');
$t->check('grant B viewer', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->record('a viewer may read through a viewer-level module', $code($b, fn() => $api->cashEvents($space, $caller,
    '2026-01-01', '2026-12-31')) === 'ok' && $code($b, fn() => $api->documents($space, $caller, [$native])) === 'ok', 'viewer');
$t->record('a viewer is refused through a module requiring a higher role', $code($b, fn() => $api->cashEvents($space,
    'librefinance_import', '2026-01-01', '2026-12-31')) === 'permission_denied', 'module role');
$t->record('an unknown module is refused', $code($a, fn() => $api->documents($space, 'librefinance_unknown_' . $tag,
    [$native])) === 'module_not_found', 'module_not_found');
$t->check('disable the calling module in the space', $a, 'PUT', $base . '/modules/' . $caller, ['enabled' => false], 200);
$t->record('a disabled calling module is refused', $code($a, fn() => $api->cashEvents($space, $caller, '2026-01-01',
    '2026-12-31')) === 'module_disabled' && $code($a, fn() => $api->categoryTree($space, $caller)) === 'module_disabled',
    'module_disabled');
$t->check('re-enable the calling module', $a, 'PUT', $base . '/modules/' . $caller, ['enabled' => true], 200);
$t->check('revoke B', $a, 'DELETE', $base . '/members/' . $b, null, 200);

// Read-only: none of the module reads above changed the ledger or the documents.
$walk('2000-01-01', '2099-12-31', 3);
$as($a, fn() => $api->documents($space, $caller, [$native, $imported]));
$t->record('module reads never write', $before === [$count('lf_journals'), $count('lf_postings'),
    $count('lfi_allocations'), $count('lfi_invoices')], 'read-only');

// An imported payment recorded in another currency (legitimate: e.g. a USD bank account in a BRL book) is
// never mixed into book-currency events: it is skipped and counted, the book-currency rows of the same
// window are still returned, and skipped rows advance the cursor exactly once.
// The windows from here on are far in the future: the reversals above are booked on the day the suite
// runs, so a window that the calendar reaches would also hold them.
$inserted = [];
$usd = [];
$brl = [];
foreach (['USD', 'BRL', 'USD', 'BRL', 'USD'] as $i => $rowCurrency) {
    $id = $history($imported, 'tx-mixed-' . $i . '-' . $tag, '2090-01-1' . $i, 'in', 330 + $i, $space, $rowCurrency);
    $inserted[] = $id;
    if ($rowCurrency === 'USD') {
        $usd[] = 'hist:' . $id;
    } else {
        $brl[] = 'hist:' . $id;
    }
}
$jan = $as($a, fn() => $api->cashEvents($space, $caller, '2090-01-01', '2090-01-31'));
$t->record('an imported payment in another currency is skipped and counted, book-currency rows still read',
    array_column($jan['events'], 'eventKey') === $brl && $jan['skippedForeignCurrency'] === 3
    && $jan['skippedForeignCurrencyKeys'] === $usd && $jan['nextCursor'] === null
    && count(array_filter($jan['events'], static fn(array $e): bool => $e['currency'] !== 'BRL')) === 0,
    'skippedForeignCurrency', ['events' => array_column($jan['events'], 'eventKey'),
        'skipped' => $jan['skippedForeignCurrencyKeys']]);
$t->record('a window without foreign rows reports none skipped', $first['skippedForeignCurrency'] === 0
    && $first['skippedForeignCurrencyKeys'] === [], 'no skip');
$skipWalk = static function (string $from, string $through, int $limit) use ($as, $api, $a, $space, $caller): array {
    $events = [];
    $skipped = [];
    $count = 0;
    $cursor = null;
    $pages = 0;
    do {
        $page = $as($a, fn() => $api->cashEvents($space, $caller, $from, $through, $cursor, $limit));
        if (++$pages > 1000 || count($page['skippedForeignCurrencyKeys']) > FinanceApi::CASH_EVENTS_SKIPPED_KEYS_MAX) {
            return ['events' => [], 'skipped' => [], 'count' => -1, 'pages' => -1];
        }
        array_push($events, ...array_column($page['events'], 'eventKey'));
        array_push($skipped, ...$page['skippedForeignCurrencyKeys']);
        $count += $page['skippedForeignCurrency'];
        $cursor = $page['nextCursor'];
    } while ($cursor !== null);
    return ['events' => $events, 'skipped' => $skipped, 'count' => $count, 'pages' => $pages];
};
foreach ([1, 2] as $limit) {
    $paged = $skipWalk('2090-01-01', '2090-01-31', $limit);
    $t->record('paging with limit ' . $limit . ' counts every skipped row exactly once', $paged['events'] === $brl
        && $paged['skipped'] === $usd && $paged['count'] === 3 && $paged['pages'] === (int)ceil(count($brl) / $limit),
        'skip paging', $paged);
}
// A window holding only foreign rows, more than the key cap: one page, no event, never stalls.
$febUsd = [];
for ($i = 0; $i < FinanceApi::CASH_EVENTS_SKIPPED_KEYS_MAX + 5; $i++) {
    $id = $history($imported, 'tx-usd-only-' . $i . '-' . $tag, '2090-02-15', 'out', 900 + $i, $space, 'USD');
    $inserted[] = $id;
    $febUsd[] = 'hist:' . $id;
}
$feb = $as($a, fn() => $api->cashEvents($space, $caller, '2090-02-01', '2090-02-28', null, 1));
$t->record('a window of only foreign rows is walked in one page, the key list capped', $feb['events'] === []
    && $feb['nextCursor'] === null && $feb['skippedForeignCurrency'] === count($febUsd)
    && $feb['skippedForeignCurrencyKeys'] === array_slice($febUsd, 0, FinanceApi::CASH_EVENTS_SKIPPED_KEYS_MAX),
    'skip cap', ['count' => $feb['skippedForeignCurrency'], 'next' => $feb['nextCursor']]);
$both = $skipWalk('2090-01-01', '2090-02-28', 1);
$t->record('skipped rows across a page boundary are each counted once', $both['events'] === $brl
    && $both['count'] === 3 + count($febUsd) && count($both['skipped']) === count(array_unique($both['skipped'])),
    'skip across pages', ['count' => $both['count'], 'pages' => $both['pages']]);
$dh = $db->getQueryBuilder();
$dh->delete('lfi_hist_payments')->where($dh->expr()->in('id', $dh->createNamedParameter($inserted,
    IQueryBuilder::PARAM_INT_ARRAY)))->executeStatement();

// March 2090 window. An imported payment whose cash-basis 'hctx:' journal is also allocated to a native
// document is reported once, as the allocation (the imported payment is not reported again).
$dual = $document('dual-sale', 'invoice', $customer, '2090-03-31', 3000);
$dualHist = $history($dual, 'tx-dual-' . $tag, '2090-03-05', 'in', 1000, $space);
$dualJournal = $journal('dual-payment', '2090-03-05', $chart['1000'], $chart['4000'], 1000, $hctx('tx-dual-' . $tag));
$allocate('imported payment journal', $dual, $dualJournal, 1000);
// Allocations whose journal is not a realized receipt (a bank-to-bank move, a historical opening or a
// historical transfer) are not events; an ordinary document payment allocation of the same document is.
$odd = $document('odd-sale', 'invoice', $customer, '2090-03-31', 5000);
$allocatedTransfer = $journal('allocated-bank-transfer', '2090-03-06', $chart['1000'], $chart['1100'], 500);
$allocate('bank-to-bank journal', $odd, $allocatedTransfer, 500);
$allocatedHcop = $journal('allocated-historical-opening', '2090-03-07', $chart['1000'], $chart['3000'], 400,
    HistoricalCashPostingService::key(HistoricalCashPostingService::OPENING, $system, $company, 'op-alloc-' . $tag));
$allocate('historical opening journal', $odd, $allocatedHcop, 400);
$allocatedHctr = $journal('allocated-historical-transfer', '2090-03-08', $chart['1000'], $chart['1900'], 300,
    HistoricalCashPostingService::key(HistoricalCashPostingService::TRANSFER, $system, $company, 'tr-alloc-' . $tag));
$allocate('historical transfer journal', $odd, $allocatedHctr, 300);
$ordinary = $journal('ordinary-document-payment', '2090-03-09', $chart['1000'], $chart['4000'], 200);
$allocate('ordinary document payment', $odd, $ordinary, 200);
$mar = $walk('2090-03-01', '2090-03-31', 200);
$marByKey = array_column($mar['events'], null, 'eventKey');
$marJournals = array_values(array_filter(array_column($mar['events'], 'journalId')));
$dualEvents = array_values(array_filter($mar['events'], static fn(array $e): bool => $e['journalId'] === $dualJournal));
$t->record('an imported payment whose journal is also allocated is reported once, as the allocation',
    count($dualEvents) === 1 && $dualEvents[0]['source'] === 'allocation' && $dualEvents[0]['documentId'] === $dual
    && $dualEvents[0]['amountMinor'] === 1000 && !isset($marByKey['hist:' . $dualHist])
    && !isset($marByKey['journal:' . $dualJournal]), 'allocation preferred over historical_payment',
    ['events' => array_column($mar['events'], 'eventKey')]);
$oddEvents = array_values(array_filter($mar['events'], static fn(array $e): bool => $e['documentId'] === $odd));
$t->record('allocations of bank-to-bank, historical opening and transfer journals are not cash events',
    !in_array($allocatedTransfer, $marJournals, true) && !in_array($allocatedHcop, $marJournals, true)
    && !in_array($allocatedHctr, $marJournals, true) && count($oddEvents) === 1
    && $oddEvents[0]['source'] === 'allocation' && $oddEvents[0]['journalId'] === $ordinary
    && $oddEvents[0]['amountMinor'] === 200 && $oddEvents[0]['direction'] === 'in', 'allocation exclusions',
    ['events' => array_column($mar['events'], 'eventKey')]);
$t->record('the March window reports each journal once', count($marJournals) === count(array_unique($marJournals))
    && count($mar['events']) === 2, 'march uniqueness', ['events' => array_column($mar['events'], 'eventKey')]);
$marPaged = $walk('2090-03-01', '2090-03-31', 1);
$t->record('excluded allocations never end the allocation source early', array_column($marPaged['events'], 'eventKey')
    === array_column($mar['events'], 'eventKey') && $marPaged['pages'] === count($mar['events']), 'allocation paging',
    ['pages' => $marPaged['pages']]);

// Reversals of excluded journals (native opening balance, historical opening and transfer) are not cash
// events either; the reversal of a real receipt still is.
foreach (['native opening balance' => $nativeOpening, 'historical opening' => $hcop,
    'historical transfer' => $hctr] as $label => $excluded) {
    $t->check('reverse ' . $label, $a, 'POST', $base . '/journals/' . $excluded . '/reverse', null, 200);
}
$final = $walk('2000-01-01', '2099-12-31', 200);
$finalJournals = array_values(array_filter(array_column($final['events'], 'journalId')));
$finalReversals = array_values(array_filter(array_column($final['events'], 'reversalOfJournalId')));
$t->record('reversals of excluded journals are not cash events, a receipt reversal still is',
    !in_array($nativeOpening, $finalReversals, true) && !in_array($hcop, $finalReversals, true)
    && !in_array($hctr, $finalReversals, true) && in_array($toReverse, $finalReversals, true)
    && count($finalJournals) === count(array_unique($finalJournals)), 'excluded reversals',
    ['reversalOf' => $finalReversals]);

// Custom field values of documents and journals for a module (customFieldValues): keyed
// {entityId: {fieldKey: value}}, typed as stored, only active API-visible definitions of the requested
// kind, cleared values and unknown keys or ids absent, space-scoped and capability-gated.
$fieldDef = static function (string $kind, string $key, string $type, array $extra = []) use ($t, $a, $base): int {
    return (int)$t->check('custom field ' . $kind . '.' . $key, $a, 'POST', $base . '/custom-fields/' . $kind,
        ['key' => $key, 'label' => 'Synthetic ' . $key, 'type' => $type] + $extra, 201)['id'];
};
$cfMonth = $fieldDef('invoice', 'transaction_of_month', 'text');
$cfDiscount = $fieldDef('invoice', 'discount_percentage', 'number');
$cfTreatment = $fieldDef('invoice', 'production_treatment', 'select',
    ['options' => ['Synthetic automatic', 'Synthetic include', 'Synthetic ignore']]);
$cfHidden = $fieldDef('invoice', 'hidden_note', 'text', ['visible' => false, 'apiVisible' => false]);
$cfBillMonth = $fieldDef('bill', 'transaction_of_month', 'text');
$cfJournalMonth = $fieldDef('journal', 'transaction_of_month', 'text');
$cfJournalFlag = $fieldDef('journal', 'archive', 'boolean');
$cfSale = (int)$t->checkModule('sale with custom fields', $a, $inv, 'POST', $base . '/invoices', [
    'number' => 'PRD-cf-sale-' . $tag, 'kind' => 'invoice', 'contactId' => $customer,
    'issueOn' => '2026-10-01', 'dueOn' => '2026-11-30', 'country' => 'GB',
    'lines' => [['description' => 'Synthetic custom field line', 'quantity' => 1, 'unitPriceMinor' => 100,
        'taxRuleId' => null]],
    'customFields' => [(string)$cfMonth => '2026-10', (string)$cfDiscount => '12.5',
        (string)$cfTreatment => 'Synthetic include', (string)$cfHidden => 'not for modules']], 201)['id'];
$cfBill = (int)$t->checkModule('bill with custom fields', $a, $inv, 'POST', $base . '/invoices', [
    'number' => 'PRD-cf-bill-' . $tag, 'kind' => 'bill', 'contactId' => $vendor,
    'issueOn' => '2026-10-01', 'dueOn' => '2026-11-30', 'country' => 'GB',
    'lines' => [['description' => 'Synthetic custom field cost', 'quantity' => 1, 'unitPriceMinor' => 100,
        'taxRuleId' => null]],
    'customFields' => [(string)$cfBillMonth => '2026-09']], 201)['id'];
$cfJournal = (int)$t->check('journal with custom fields', $a, 'POST', $base . '/journals', [
    'debitId' => $chart['5000'], 'creditId' => $chart['1000'], 'amountMinor' => 100, 'date' => '2026-11-12',
    'memo' => 'Synthetic custom field journal', 'externalKey' => 'prd:cf-journal:' . $tag, 'categoryId' => $costLeaf,
    'customFields' => [(string)$cfJournalMonth => '2026-12', (string)$cfJournalFlag => true]], 201)['id'];
$keys = ['transaction_of_month', 'discount_percentage', 'production_treatment', 'hidden_note', 'unknown_key'];
$saleValues = $as($a, fn() => $api->customFieldValues($space, $caller, 'invoice', [$cfSale, $native, 999999999], $keys));
$t->record('custom field values of a sale are keyed by entity and field key, typed, hidden fields absent',
    $saleValues === [$cfSale => ['transaction_of_month' => '2026-10', 'discount_percentage' => '12.5',
        'production_treatment' => 'Synthetic include']], 'invoice values', ['values' => $saleValues]);
$t->record('custom field values of bills and journals are read by their own kind',
    $as($a, fn() => $api->customFieldValues($space, $caller, 'bill', [$cfBill, $cfSale], $keys))
        === [$cfBill => ['transaction_of_month' => '2026-09']]
    && $as($a, fn() => $api->customFieldValues($space, $caller, 'journal', [$cfJournal],
        ['transaction_of_month', 'archive'])) === [$cfJournal => ['transaction_of_month' => '2026-12', 'archive' => true]],
    'bill and journal values');
$t->check('deactivate the discount field', $a, 'PUT', $base . '/custom-fields/invoice/' . $cfDiscount,
    ['label' => 'Synthetic discount_percentage', 'required' => false, 'active' => false], 200);
$t->record('an inactive definition is not read', $as($a, fn() => $api->customFieldValues($space, $caller, 'invoice',
    [$cfSale], ['discount_percentage'])) === [], 'inactive');
$t->record('custom field values of another space are absent', $as($a, fn() => $api->customFieldValues($other, $caller,
    'invoice', [$cfSale], $keys)) === [], 'cross-space values');
$t->record('custom field reads refuse an unsupported kind and too many ids', $code($a, fn() => $api->customFieldValues($space,
    $caller, 'company', [1], $keys)) === 'invalid_entity_kind' && $code($a, fn() => $api->customFieldValues($space,
    $caller, 'invoice', range(1, 501), $keys)) === 'too_many_ids', 'bounded');
$t->check('disable the calling module for custom fields', $a, 'PUT', $base . '/modules/' . $caller, ['enabled' => false], 200);
$t->record('a disabled module cannot read custom field values or contacts by tax id', $code($a,
    fn() => $api->customFieldValues($space, $caller, 'invoice', [$cfSale], $keys)) === 'module_disabled'
    && $code($a, fn() => $api->contactsByTaxIds($space, $caller, ['11222333000181'])) === 'module_disabled', 'module gate');
$t->check('re-enable the calling module for custom fields', $a, 'PUT', $base . '/modules/' . $caller, ['enabled' => true], 200);

// Contacts by normalized tax id (contactsByTaxIds): punctuation and case ignored, several matches all returned,
// inactive contacts included, other spaces absent.
$taxA = (int)$t->check('contact with a formatted synthetic tax id', $a, 'POST', $base . '/contacts',
    ['name' => 'Synthetic cnpj customer', 'kind' => 'customer', 'taxId' => '11.222.333/0001-81'], 201)['id'];
$taxB = (int)$t->check('second contact with the same digits', $a, 'POST', $base . '/contacts',
    ['name' => 'Synthetic cnpj branch', 'kind' => 'customer', 'taxId' => '11222333000181'], 201)['id'];
$taxC = (int)$t->check('contact with a synthetic cpf', $a, 'POST', $base . '/contacts',
    ['name' => 'Synthetic person', 'kind' => 'customer', 'taxId' => '111.444.777-35'], 201)['id'];
$taxD = (int)$t->check('contact with a synthetic alphanumeric cnpj in lower case', $a, 'POST', $base . '/contacts',
    ['name' => 'Synthetic alphanumeric', 'kind' => 'customer', 'taxId' => '12.abc.345/01de-35'], 201)['id'];
$t->check('contact of the other space with the same digits', $a, 'POST', '/spaces/' . $other . '/contacts',
    ['name' => 'Synthetic other cnpj', 'kind' => 'customer', 'taxId' => '11.222.333/0001-81'], 201);
$byTax = $as($a, fn() => $api->contactsByTaxIds($space, $caller, ['11222333000181', '11144477735', '12ABC34501DE35', '99999999999']))['contacts'];
$t->record('contacts by tax id match the normalized id, list all matches of this space only', array_is_list($byTax)
    && array_column($byTax, 'id') === [$taxA, $taxB, $taxC, $taxD]
    && array_column($byTax, 'normalizedTaxId') === ['11222333000181', '11222333000181', '11144477735', '12ABC34501DE35']
    && $byTax[0]['taxId'] === '11.222.333/0001-81', 'tax id digits', ['contacts' => $byTax]);
$t->record('contacts by tax id refuse formatted input', $code($a, fn() => $api->contactsByTaxIds($space, $caller,
    ['11.222.333/0001-81'])) === 'invalid_tax_id', 'digits only');

// Multi-component lines (v1 taxRuleIds): documents() exposes each component from the stored snapshot, so a
// module can classify PIS/COFINS/IRRF withheld on ONE service line; single-rule lines keep taxRuleId only.
$ruleBase = ['label' => 'Synthetic withholding', 'country' => 'GB', 'kind' => 'withholding', 'inclusive' => false,
    'validFrom' => '2026-01-01', 'validThrough' => '2026-12-31', 'sourceRef' => 'synthetic:prd'];
$componentRules = [];
foreach (['PIS' => 65, 'COFINS' => 300, 'IRRF' => 150] as $c => $bps) {
    $componentRules[$c] = (int)$t->checkModule('create ' . $c . ' withholding rule', $a, $inv, 'POST', $base . '/tax-rules',
        $ruleBase + ['code' => $c . '_' . $tag, 'rateBps' => $bps], 201)['id'];
}
$vatRule = (int)$t->checkModule('create single VAT rule', $a, $inv, 'POST', $base . '/tax-rules',
    array_replace($ruleBase, ['code' => 'VAT_' . $tag, 'kind' => 'vat', 'rateBps' => 2000]), 201)['id'];
// Hand calculation: base 100000; PIS 650 + COFINS 3000 + IRRF 1500 = 5150 withheld; total 94850.
$multi = (int)$t->checkModule('multi-component sale draft', $a, $inv, 'POST', $base . '/invoices', [
    'number' => 'PRD-multi-' . $tag, 'kind' => 'invoice', 'contactId' => $customer, 'issueOn' => '2026-10-01',
    'dueOn' => '2026-12-20', 'country' => 'GB', 'lines' => [
        ['description' => 'Synthetic service', 'quantity' => 1, 'unitPriceMinor' => 100000,
            'taxRuleIds' => array_values($componentRules)],
        ['description' => 'Synthetic VAT line', 'quantity' => 1, 'unitPriceMinor' => 1000, 'taxRuleId' => $vatRule]]],
    201, static fn(array $v): bool => $v['withheldMinor'] === 5150 && $v['taxMinor'] === 200)['id'];
$multiDoc = $as($a, fn() => $api->documents($space, $caller, [$multi]))['documents'][0] ?? [];
$service = $multiDoc['lines'][0] ?? [];
$components = $service['taxComponents'] ?? null;
$t->record('a multi-component line exposes each component with its core rule, code and amounts',
    array_key_exists('taxRuleId', $service) && $service['taxRuleId'] === null && is_array($components)
    && array_column($components, 'taxRuleId') === array_values($componentRules)
    && array_column($components, 'code') === ['PIS_' . strtoupper($tag), 'COFINS_' . strtoupper($tag), 'IRRF_' . strtoupper($tag)]
    && array_column($components, 'withheldMinor') === [650, 3000, 1500]
    && array_column($components, 'taxMinor') === [0, 0, 0] && array_column($components, 'rateBps') === [65, 300, 150]
    && array_column($components, 'baseMinor') === [100000, 100000, 100000]
    && array_column($components, 'recorded') === [false, false, false]
    && $service['withheldMinor'] === 5150 && $service['discountMinor'] === 0, 'taxComponents', ['line' => $service]);
$single = $multiDoc['lines'][1] ?? [];
$t->record('a single-rule line keeps taxRuleId and has no components', ($single['taxRuleId'] ?? null) === $vatRule
    && ($single['taxComponents'] ?? null) === [] && ($single['taxMinor'] ?? null) === 200, 'single rule');
$plain = $as($a, fn() => $api->documents($space, $caller, [$native]))['documents'][0]['lines'][0] ?? [];
$t->record('an untaxed line has no components', ($plain['taxComponents'] ?? null) === []
    && array_key_exists('taxRuleId', $plain) && $plain['taxRuleId'] === null, 'untaxed');

$t->finish();
