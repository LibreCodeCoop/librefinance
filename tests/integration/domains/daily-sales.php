<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/**
 * Daily sales of external systems (#614): receiving by file and by the credential of a store,
 * mapping, posting once, corrections, the example files, deposits and payouts, and access.
 */
require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';
use LibreFinance\Tests\Integration\TestHarness;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$bankModule = 'librefinance_banking';
$tag = bin2hex(random_bytes(4));
$error = static fn(string $code): callable => static fn(array $v): bool => ($v['error'] ?? null) === $code;
$examples = dirname(__DIR__, 3) . '/docs/examples/';

$space = $t->check('create sales workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic sales ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$base = '/spaces/' . (int)$space['id'];
$other = $t->check('create another workspace', $a, 'POST', '/spaces',
    ['name' => 'Synthetic other sales ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$otherBase = '/spaces/' . (int)$other['id'];
$chart = [];
foreach ($t->check('read the chart', $a, 'GET', $base . '/accounts', null, 200)['accounts'] as $row) {
    $chart[$row['code']] = (int)$row['id'];
}
$account = static fn(string $code, string $class, bool $bank = false): int => (int)$t->check('create account ' . $code, $a, 'POST',
    $base . '/accounts', ['code' => $code, 'name' => 'Synthetic ' . $code, 'class' => $class, 'isBank' => $bank], 201)['id'];
$drawer = $account('1090', 'asset', true);
$cards = $account('1190', 'asset');
$market = $account('1191', 'asset');
$tips = $account('2190', 'liability');
$drinks = $account('4110', 'revenue');
$meals = $account('4120', 'revenue');
$online = $account('4130', 'revenue');
$shipping = $account('4140', 'revenue');
$discounts = $account('5110', 'expense');
$refunds = $account('5120', 'expense');
$cardFees = $account('5130', 'expense');
$marketFees = $account('5140', 'expense');
$balance = static function (int $id) use ($t, $a, $base): int {
    $rows = array_column($t->request($a, 'GET', $base . '/accounts')['body']['accounts'], null, 'id');
    return (int)$rows[$id]['balance_minor'];
};
$journalCount = static fn(): int => count($t->request($a, 'GET', $base . '/journals')['body']['journals']);

// Stores and mapping.
$roles = ['discounts' => $discounts, 'refunds' => $refunds, 'paymentFees' => $cardFees];
$shop = $t->check('register the shop', $a, 'POST', $base . '/sales-stores', ['code' => 'centro', 'name' => 'Loja Centro',
    'roles' => $roles, 'methods' => ['Dinheiro' => $drawer, 'Crédito' => $cards], 'categories' => ['Bebidas' => $drinks, 'Refeições' => $meals]],
    201, static fn(array $v): bool => $v['version'] === 1 && $v['tokens'] === []);
$shopUrl = $base . '/sales-stores/' . (int)$shop['id'];
$t->check('the store code is unique', $a, 'POST', $base . '/sales-stores', ['code' => 'centro', 'name' => 'Again'], 409, $error('sales_store_code_conflict'));
$t->check('sales do not go to an expense account', $a, 'POST', $base . '/sales-stores',
    ['code' => 'x1', 'name' => 'X', 'categories' => ['sales' => $discounts]], 422, $error('sales_account_incompatible'));
$t->check('an account of another workspace is refused', $a, 'POST', $otherBase . '/sales-stores',
    ['code' => 'x1', 'name' => 'X', 'categories' => ['sales' => $drinks]], 422, $error('sales_account_incompatible'));
$t->check('an unknown total is refused', $a, 'POST', $base . '/sales-stores',
    ['code' => 'x1', 'name' => 'X', 'roles' => ['profit' => $drinks]], 422, $error('invalid_sales_mapping'));

// The CSV example, with a method and a total nobody mapped yet.
$csv = (string)file_get_contents($examples . 'daily-sales.csv');
$file = static fn(string $content): array => ['content' => $content];
$before = $journalCount();
$day = $t->check('receive the example file', $a, 'POST', $base . '/sales-closings', $file($csv), 200, static fn(array $v): bool =>
    $v['status'] === 'received' && $v['replayed'] === false && $v['grossSalesMinor'] === 100000 && $v['receivedMinor'] === 96000
    && $v['entry']['missing'] === ['roles' => ['tips'], 'methods' => ['Pix'], 'categories' => []] && $v['entry']['lines'] === []);
$dayUrl = $base . '/sales-closings/' . (int)$day['id'];
$t->check('the same file is the same closing', $a, 'POST', $base . '/sales-closings', $file($csv), 200,
    static fn(array $v): bool => $v['id'] === $day['id'] && $v['replayed'] === true);
$t->check('an unmapped method waits', $a, 'POST', $dayUrl . '/post', ['previewHash' => ''], 422, $error('closing_mapping_incomplete'));
$shop = $t->check('map what is missing', $a, 'PUT', $shopUrl, ['expectedVersion' => 1, 'name' => 'Loja Centro', 'active' => true,
    'roles' => $roles + ['tips' => $tips], 'methods' => ['Dinheiro' => $drawer, 'Crédito' => $cards, 'Pix' => $chart['1000']],
    'categories' => ['Bebidas' => $drinks, 'Refeições' => $meals]], 200, static fn(array $v): bool => $v['version'] === 2);
$t->check('an outdated mapping is refused', $a, 'PUT', $shopUrl, ['expectedVersion' => 1, 'name' => 'Loja', 'active' => true], 409, $error('concurrent_change'));
$preview = $t->check('preview the entry', $a, 'GET', $dayUrl, null, 200, static fn(array $v): bool =>
    array_sum(array_column($v['entry']['lines'], 'amountMinor')) === 0 && count($v['entry']['lines']) === 9
    && $v['entry']['deposits'] === [['method' => 'Crédito', 'expectedOn' => '2026-12-20', 'accountId' => $cards, 'amountMinor' => 58200]]);
$t->record('receiving and previewing posted nothing', $journalCount() === $before, 'journals');
$t->check('another preview is refused', $a, 'POST', $dayUrl . '/post', ['previewHash' => str_repeat('0', 64)], 409, $error('closing_preview_changed'));
$race = $t->parallel(...array_fill(0, 2, ['user' => $a, 'method' => 'POST', 'path' => $dayUrl . '/post',
    'data' => ['previewHash' => $preview['entry']['previewHash']]]));
$codes = array_column($race, 'code');
sort($codes);
$t->record('two people posting at once post it once', $codes === [200, 409] && $journalCount() === $before + 1, json_encode($codes));
$posted = $t->check('the closing is posted', $a, 'GET', $dayUrl, null, 200,
    static fn(array $v): bool => $v['status'] === 'posted' && $v['entry'] === null && $v['journalId'] > 0);
$t->record('balances match the file to the cent', [$balance($drawer), $balance($cards), $balance($drinks), $balance($meals), $balance($cardFees),
    $balance($discounts), $balance($refunds), $balance($tips)] === [16000, 58200, -30000, -70000, 1800, 5000, 2000, -3000], 'balances');
$t->check('sending it again changes nothing', $a, 'POST', $base . '/sales-closings', $file($csv), 200,
    static fn(array $v): bool => $v['status'] === 'posted' && $v['replayed'] === true);
$t->check('its entry is not reversed by hand', $a, 'POST', $base . '/journals/' . (int)$posted['journalId'] . '/reverse', null, 409, $error('journal_claimed'));

// Corrections.
$t->check('another content with the same revision', $a, 'POST', $base . '/sales-closings',
    $file(str_replace('total,tips,30.00', 'total,tips,20.00', str_replace('Dinheiro,160.00', 'Dinheiro,150.00', $csv))), 409, $error('closing_revision_conflict'));
$t->check('totals that do not add up', $a, 'POST', $base . '/sales-closings',
    $file(str_replace('Dinheiro,160.00', 'Dinheiro,159.99', $csv)), 422, $error('closing_payments_mismatch'));
$second = str_replace(['revision,1', 'Crédito,600.00,18.00', 'Dinheiro,160.00'], ['revision,2', 'Crédito,590.00,17.70', 'Dinheiro,170.00'], $csv);
$fix = $t->check('receive a corrected closing', $a, 'POST', $base . '/sales-closings', $file($second), 200, static function (array $v) use ($drawer, $cards, $cardFees): bool {
    $lines = array_column($v['entry']['lines'], 'amountMinor', 'accountId');
    ksort($lines);
    return $v['entry']['adjusts'] === 1 && $lines === [$drawer => 1000, $cards => -970, $cardFees => -30];
});
$t->check('post the adjustment', $a, 'POST', $base . '/sales-closings/' . (int)$fix['id'] . '/post',
    ['previewHash' => $fix['entry']['previewHash']], 200, static fn(array $v): bool => $v['journalId'] !== $posted['journalId']);
$t->check('the first closing keeps its entry', $a, 'GET', $dayUrl, null, 200,
    static fn(array $v): bool => $v['status'] === 'posted' && $v['journalId'] === $posted['journalId']);
$t->record('the adjustment left the corrected totals', [$balance($drawer), $balance($cards), $balance($cardFees)] === [17000, 57230, 1770], 'balances');
$t->check('an older revision is refused', $a, 'POST', $base . '/sales-closings', $file(str_replace('revision,2', 'revision,1', $second)), 409);
$third = $t->check('receive a third revision', $a, 'POST', $base . '/sales-closings', $file(str_replace('revision,2', 'revision,3', $second)), 200,
    static fn(array $v): bool => $v['entry']['lines'] === []);
$t->check('a fourth takes its place', $a, 'POST', $base . '/sales-closings', $file(str_replace('revision,2', 'revision,4', $second)), 200);
$t->check('the third waits no more', $a, 'POST', $base . '/sales-closings/' . (int)$third['id'] . '/post',
    ['previewHash' => $third['entry']['previewHash']], 409, $error('closing_status_conflict'));

// The credential of the online store.
$web = $t->check('register the online store', $a, 'POST', $base . '/sales-stores', ['code' => 'loja-online', 'name' => 'Loja online',
    'roles' => $roles + ['shipping' => $shipping, 'platformFees' => $marketFees],
    'methods' => ['Marketplace' => $market], 'categories' => ['sales' => $online]], 201);
$webUrl = $base . '/sales-stores/' . (int)$web['id'];
$token = $t->check('create a credential', $a, 'POST', $webUrl . '/tokens', ['name' => 'Conector'], 201);
$t->check('the secret is not shown again', $a, 'GET', $base . '/sales-stores', null, 200,
    static fn(array $v): bool => !str_contains(json_encode($v), $token['token']) && str_contains(json_encode($v), 'Conector'));
$send = static function (string $secret, array $closing): array {
    $curl = curl_init(rtrim((string)getenv('LF_BASE_URL'), '/') . '/sales/closings');
    curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_PROXY => '',
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', 'X-LibreFinance-Sales-Token: ' . $secret],
        CURLOPT_POSTFIELDS => json_encode(['closing' => $closing], JSON_THROW_ON_ERROR)]);
    $body = json_decode((string)curl_exec($curl), true);
    return ['code' => (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'body' => is_array($body) ? $body : []];
};
$expect = static function (string $name, array $answer, int $code, ?string $reason = null) use ($t): array {
    $t->record($name, $answer['code'] === $code && ($reason === null || ($answer['body']['error'] ?? null) === $reason), json_encode($answer));
    return $answer['body'];
};
$sale = json_decode((string)file_get_contents($examples . 'daily-sales-online-store.json'), true);
$answer = $expect('the store sends its day', $send($token['token'], $sale), 200);
$t->record('the answer says nothing about the books', $answer === ['closingId' => '2026-11-20', 'revision' => 1, 'status' => 'received', 'replayed' => false], json_encode($answer));
$t->record('a retry is the same closing', $send($token['token'], $sale)['body']['replayed'] === true, 'replayed');
$expect('it cannot send for another store', $send($token['token'], ['store' => 'centro'] + $sale), 422, 'closing_wrong_store');
$expect('a customer name is refused', $send($token['token'], ['closingId' => 'P', 'customerName' => 'Synthetic person'] + $sale), 422, 'closing_unknown_field');
$expect('an unknown credential is refused', $send('lfsales_' . str_repeat('a', 48), $sale), 401, 'sales_token_invalid');
$expect('no credential is refused', $send('', $sale), 401, 'sales_token_invalid');
$read = curl_init(rtrim((string)getenv('LF_BASE_URL'), '/') . $base . '/sales-closings');
curl_setopt_array($read, [CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 30,
    CURLOPT_HTTPHEADER => ['Accept: application/json', 'OCS-APIREQUEST: true', 'X-LibreFinance-Sales-Token: ' . $token['token']]]);
curl_exec($read);
$t->record('the credential reads nothing', curl_getinfo($read, CURLINFO_RESPONSE_CODE) === 401, 'read');

$postAll = static function () use ($t, $a, $base): void {
    foreach (array_reverse($t->request($a, 'GET', $base . '/sales-closings?status=received')['body']['closings']) as $row) {
        $url = $base . '/sales-closings/' . $row['id'];
        $entry = $t->request($a, 'GET', $url)['body']['entry'];
        $t->check('post ' . $row['storeName'] . ' ' . $row['businessDate'], $a, 'POST', $url . '/post', ['previewHash' => $entry['previewHash']], 200);
    }
};
// A second day, and a refund five days after the sale that also gives back a part of the fee.
$expect('a second day', $send($token['token'], ['closingId' => '2026-11-21', 'businessDate' => '2026-11-21', 'grossSalesMinor' => 20000,
    'discountsMinor' => 0, 'shippingMinor' => 1000, 'payments' => [['method' => 'Marketplace', 'amountMinor' => 21000,
        'feeMinor' => 630, 'platformFeeMinor' => 2400, 'depositOn' => '2026-12-04']]] + $sale), 200);
$expect('a refund days later', $send($token['token'], ['closingId' => '2026-11-25', 'businessDate' => '2026-11-25', 'grossSalesMinor' => 0,
    'discountsMinor' => 0, 'shippingMinor' => 0, 'refundsMinor' => 5000, 'products' => [], 'payments' => [['method' => 'Marketplace',
        'amountMinor' => -5000, 'platformFeeMinor' => -600, 'depositOn' => '2026-12-04']]] + $sale), 200);
$postAll();
// 430.00 + 179.70 - 44.00 = 565.70 to receive.
$open = $t->check('the store expects its net payout', $a, 'GET', $base . '/sales-deposits?storeId=' . (int)$web['id'], null, 200,
    static fn(array $v): bool => array_column($v['deposits'], 'openMinor') === [43000, 17970, -4400] && $v['totalOpenMinor'] === 56570);
$t->record('the marketplace owes exactly that', $balance($market) === 56570, (string)$balance($market));

// Payouts: a grouped one, a partial one and an extra fee.
$t->checkModule('import the statement', $a, $bankModule, 'POST', $base . '/imports', ['bankAccountId' => $chart['1000'],
    'csv' => "id,date,amount,description\ngroup-$tag,2026-12-04,565.70,Repasse marketplace\npart-$tag,2026-12-20,300.00,Repasse cartao\n"
        . "rest-$tag,2026-12-21,270.00,Repasse cartao resto\n"], 201);
$bank = array_column($t->checkModule('read the statement', $a, $bankModule, 'GET', $base . '/transactions', null, 200)['transactions'], 'id', 'external_id');
$payout = static function (string $line, array $items, int $fee = 0) use (&$bank, $tag): array {
    return ['transactionId' => (int)$bank[$line . '-' . $tag],
        'items' => array_map(static fn(array $i): array => ['depositId' => $i[0], 'amountMinor' => $i[1]], $items), 'feeMinor' => $fee];
};
$ids = array_column($open['deposits'], 'id');
$revenue = [$balance($online), $balance($drinks), $balance($meals)];
$t->check('a payout must match the bank to the cent', $a, 'POST', $base . '/sales-payouts',
    $payout('group', [[$ids[0], 43000], [$ids[1], 17970], [$ids[2], -4399]]), 422, $error('sales_payout_mismatch'));
$grouped = $t->check('one bank entry pays several days and the refund', $a, 'POST', $base . '/sales-payouts',
    $payout('group', [[$ids[0], 43000], [$ids[1], 17970], [$ids[2], -4400]]), 201);
$t->check('the bank entry is used once', $a, 'POST', $base . '/sales-payouts',
    $payout('group', [[$ids[0], 43000], [$ids[1], 17970], [$ids[2], -4400]]), 409, $error('bank_transaction_matched'));
$t->check('nothing is left to arrive', $a, 'GET', $base . '/sales-deposits?storeId=' . (int)$web['id'], null, 200,
    static fn(array $v): bool => $v === ['deposits' => [], 'totalOpenMinor' => 0]);
$card = $t->check('the shop expects its cards', $a, 'GET', $base . '/sales-deposits?storeId=' . (int)$shop['id'], null, 200,
    static fn(array $v): bool => $v['totalOpenMinor'] === 57230);
$cardIds = array_column($card['deposits'], 'openMinor', 'id');
$main = (int)array_search(max($cardIds), $cardIds, true);
$t->check('a deposit is not paid beyond what is open', $a, 'POST', $base . '/sales-payouts',
    $payout('part', [[$main, 58201]], 28201), 422, $error('sales_deposit_exceeded'));
$t->check('a partial payout', $a, 'POST', $base . '/sales-payouts', $payout('part', [[$main, 30000]]), 201);
$rest = array_map(static fn(array $d): array => [$d['id'], $d['openMinor']],
    $t->request($a, 'GET', $base . '/sales-deposits?storeId=' . (int)$shop['id'])['body']['deposits']);
$t->check('the rest with an extra fee', $a, 'POST', $base . '/sales-payouts', $payout('rest', $rest, 230), 201);
$t->record('clearing accounts are zero and the bank has the money', [$balance($market), $balance($cards), $balance($chart['1000'])]
    === [0, 0, 20000 + 56570 + 57000], json_encode([$balance($market), $balance($cards), $balance($chart['1000'])]));
$t->record('a payout is not a sale', [$balance($online), $balance($drinks), $balance($meals)] === $revenue && $balance($cardFees) === 1770 + 230 + 1500 + 630, 'revenue');

// A cashless event (#618): the file tools/cashless-closing.mjs makes of the synthetic event.
$eventCash = $account('1192', 'asset');
$eventCards = $account('1193', 'asset');
$owed = $account('2191', 'liability');
$stall = $account('4150', 'revenue');
$t->check('balances of customers are never revenue', $a, 'POST', $base . '/sales-stores',
    ['code' => 'x2', 'name' => 'X', 'roles' => ['customerBalances' => $stall]], 422, $error('sales_account_incompatible'));
$t->check('register the event', $a, 'POST', $base . '/sales-stores', ['code' => 'festival', 'name' => 'Festival',
    'roles' => ['customerBalances' => $owed, 'cancellations' => $stall, 'cashDifferences' => $discounts, 'paymentFees' => $cardFees],
    'methods' => ['Dinheiro' => $eventCash, 'Cartão' => $eventCards], 'categories' => ['Barraca 1' => $stall]], 201);
$eventFile = (string)file_get_contents($examples . 'cashless-closing.json');
$event = $t->check('receive the event', $a, 'POST', $base . '/sales-closings', $file($eventFile), 200,
    static fn(array $v): bool => $v['entry']['missing'] === ['roles' => [], 'methods' => [], 'categories' => []] && count($v['entry']['lines']) === 4);
$t->check('post the event', $a, 'POST', $base . '/sales-closings/' . (int)$event['id'] . '/post', ['previewHash' => $event['entry']['previewHash']], 200);
$eventBalances = static fn(): array => [$balance($eventCash), $balance($eventCards), $balance($owed), $balance($stall)];
$t->record('a top-up is owed until it is spent or returned', $eventBalances() === [21800, 10000, -3000, -28800], json_encode($eventBalances()));
$count = $journalCount();
$t->check('the same event again', $a, 'POST', $base . '/sales-closings', $file($eventFile), 200, static fn(array $v): bool => $v['replayed'] === true);
$t->record('posts nothing', $journalCount() === $count, 'journals');
// R$ 5.00 less in the drawer, and a sale of R$ 3.00 cancelled after the event.
$corrected = ['revision' => 2, 'cashDifferenceMinor' => -500, 'cancellationsMinor' => 1500, 'paidWithBalanceMinor' => 28500,
    'payments' => [['method' => 'Dinheiro', 'amountMinor' => 21300], ['method' => 'Cartão', 'amountMinor' => 10000]]] + json_decode($eventFile, true);
$correction = $t->check('a correction of the event', $a, 'POST', $base . '/sales-closings', $file(json_encode($corrected, JSON_THROW_ON_ERROR)), 200,
    static function (array $v) use ($eventCash, $owed, $stall, $discounts): bool {
        $lines = array_column($v['entry']['lines'], 'amountMinor', 'accountId');
        ksort($lines);
        $wanted = [$eventCash => -500, $owed => -300, $stall => 300, $discounts => 500];
        ksort($wanted);
        return $v['entry']['adjusts'] === 1 && $lines === $wanted;
    });
$t->check('post the correction', $a, 'POST', $base . '/sales-closings/' . (int)$correction['id'] . '/post',
    ['previewHash' => $correction['entry']['previewHash']], 200);
$t->record('the correction is an entry of its own', $journalCount() === $count + 1 && $eventBalances() === [21300, 10000, -3300, -28500], json_encode($eventBalances()));
$t->checkModule('import the deposits of the event', $a, $bankModule, 'POST', $base . '/imports', ['bankAccountId' => $chart['1000'],
    'csv' => "id,date,amount,description\nevcash-$tag,2026-12-14,213.00,Deposito do evento\nevcard-$tag,2026-12-15,97.50,Cartoes do evento\n"], 201);
$bank = array_column($t->checkModule('read the event statement', $a, $bankModule, 'GET', $base . '/transactions', null, 200)['transactions'], 'id', 'external_id');
$eventDeposits = $t->check('the event expects its money', $a, 'GET', $base . '/sales-deposits?storeId=' . (int)$event['storeId'], null, 200,
    static fn(array $v): bool => $v['totalOpenMinor'] === 31300)['deposits'];
$of = static fn(string $method): array => array_values(array_map(static fn(array $d): array => [$d['id'], $d['openMinor']],
    array_filter($eventDeposits, static fn(array $d): bool => $d['method'] === $method)));
$t->check('the cash reached the bank', $a, 'POST', $base . '/sales-payouts', $payout('evcash', $of('Dinheiro')), 201);
$t->check('the cards came without the fee, known only now', $a, 'POST', $base . '/sales-payouts', $payout('evcard', $of('Cartão'), 250), 201);
$t->record('only what is owed to participants is left', $eventBalances() === [0, 0, -3300, -28500], json_encode($eventBalances()));

// Double counting is shown, not guessed.
$t->check('an invoice receipt reaches the same account', $a, 'POST', $base . '/journals', ['debitId' => $drawer, 'creditId' => $online,
    'amountMinor' => 700, 'date' => '2026-11-26', 'memo' => 'Synthetic other sale', 'externalKey' => 'sales:other:' . $tag], 201);
$expect('a day with another record', $send($token['token'], ['closingId' => 'other-name', 'businessDate' => '2026-11-26'] + $sale), 200);
$expect('and with another closing', $send($token['token'], ['closingId' => 'other-name-2', 'businessDate' => '2026-11-26'] + $sale), 200);
$twin = $t->request($a, 'GET', $base . '/sales-closings?status=received')['body']['closings'][0];
$t->check('the preview shows both', $a, 'GET', $base . '/sales-closings/' . $twin['id'], null, 200, static fn(array $v): bool =>
    $v['entry']['otherClosings'] === ['other-name'] && $v['entry']['salesAlreadyPostedMinor'] === 700);
$t->check('discard one', $a, 'POST', $base . '/sales-closings/' . $twin['id'] . '/discard', [], 200, static fn(array $v): bool => $v['status'] === 'discarded');
$t->check('a discarded closing is not posted', $a, 'POST', $base . '/sales-closings/' . $twin['id'] . '/post', ['previewHash' => 'x'], 409, $error('closing_status_conflict'));

// Closed period: a new day is refused; a correction may go to an open date.
$year = $t->check('define a year', $a, 'POST', $base . '/fiscal-years', ['key' => 'sales-' . $tag, 'label' => 'Synthetic year',
    'startsOn' => '2026-01-01', 'endsOn' => '2026-12-31'], 201)['year'];
foreach ([['2026-01-01', '2026-11-30'], ['2026-12-01', '2026-12-31']] as $i => [$from, $to]) {
    $year = $t->check('define period ' . $i, $a, 'POST', $base . '/fiscal-years/' . $year['id'] . '/periods', ['key' => 'p' . $i . $tag,
        'label' => 'Period ' . $i, 'startsOn' => $from, 'endsOn' => $to, 'expectedRevision' => $year['revision']], 201)['year'];
}
$year = $t->check('prepare the year', $a, 'POST', $base . '/fiscal-years/' . $year['id'] . '/prepare', ['expectedRevision' => $year['revision']], 200)['year'];
$t->check('close November', $a, 'POST', $base . '/fiscal-periods/' . $year['periods'][0]['id'] . '/close',
    ['expectedRevision' => $year['periods'][0]['revision'], 'reason' => 'Synthetic close'], 200);
$waiting = array_values(array_filter($t->request($a, 'GET', $base . '/sales-closings?status=received')['body']['closings'],
    static fn(array $c): bool => $c['closingId'] === 'other-name'))[0];
$waitingUrl = $base . '/sales-closings/' . $waiting['id'];
$hash = $t->request($a, 'GET', $waitingUrl)['body']['entry']['previewHash'];
$t->check('a closed period refuses the day', $a, 'POST', $waitingUrl . '/post', ['previewHash' => $hash], 409, $error('fiscal_period_closed'));
$t->check('a first closing does not move to another date', $a, 'POST', $waitingUrl . '/post',
    ['previewHash' => $hash, 'postOn' => '2026-12-01'], 422, $error('invalid_closing_date'));
$late = $t->check('a late correction', $a, 'POST', $base . '/sales-closings', $file(str_replace(['revision,2', 'Dinheiro,170.00', 'total,tips,30.00'],
    ['revision,5', 'Dinheiro,171.00', 'total,tips,31.00'], $second)), 200);
$t->check('is refused in the closed month', $a, 'POST', $base . '/sales-closings/' . (int)$late['id'] . '/post',
    ['previewHash' => $late['entry']['previewHash']], 409, $error('fiscal_period_closed'));
$t->check('and accepted in an open one', $a, 'POST', $base . '/sales-closings/' . (int)$late['id'] . '/post',
    ['previewHash' => $late['entry']['previewHash'], 'postOn' => '2026-12-01'], 200, static fn(array $v): bool => $v['status'] === 'posted');

// Access.
foreach ([['GET', '/sales-stores', null], ['GET', '/sales-closings', null], ['GET', '/sales-closings/' . (int)$day['id'], null],
    ['GET', '/sales-deposits', null], ['POST', '/sales-closings', $file($csv)], ['POST', '/sales-payouts', $payout('group', [[$ids[0], 1]])]] as [$method, $path, $data]) {
    $t->check('an outsider gets nothing from ' . $method . ' ' . $path, $b, $method, $base . $path, $data, 404, $error('space_not_found'));
}
$t->check('another workspace does not know the closing', $a, 'GET', $otherBase . '/sales-closings/' . (int)$day['id'], null, 404, $error('sales_closing_not_found'));
$t->check('nor posts it', $a, 'POST', $otherBase . '/sales-closings/' . (int)$waiting['id'] . '/post', ['previewHash' => $hash], 404, $error('sales_closing_not_found'));
$t->check('nor its store', $a, 'POST', $otherBase . '/sales-stores/' . (int)$web['id'] . '/tokens', ['name' => 'X'], 404, $error('sales_store_not_found'));
$t->check('nor its bank entry', $a, 'POST', $otherBase . '/sales-payouts', $payout('group', [[$ids[0], 1]]), 404);
$t->check('grant viewer', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->check('a viewer reads', $b, 'GET', $base . '/sales-closings', null, 200);
$t->check('a viewer sends no file', $b, 'POST', $base . '/sales-closings', $file($csv), 403, $error('permission_denied'));
$t->check('a viewer posts nothing', $b, 'POST', $waitingUrl . '/post', ['previewHash' => $hash], 403, $error('permission_denied'));
$t->check('a viewer creates no credential', $b, 'POST', $webUrl . '/tokens', ['name' => 'X'], 403, $error('permission_denied'));
$t->check('grant operator', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'operator'], 200);
$t->check('an operator changes no mapping', $b, 'PUT', $shopUrl, ['expectedVersion' => 2, 'name' => 'X', 'active' => true], 403, $error('permission_denied'));
$t->check('revoke the credential', $a, 'DELETE', $webUrl . '/tokens/' . (int)$token['id'], null, 200);
$expect('a revoked credential stops at once', $send($token['token'], $sale), 401, 'sales_token_invalid');
$t->finish();
