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
$app = 'librefinance_obligations';
$token = bin2hex(random_bytes(8));
$issued = '2026-11-20';
$due = '2026-12-05';
$space = $t->check('create obligations test space', $a, 'POST', '/spaces',
    ['name' => 'Synthetic payable and receivable', 'kind' => 'organization', 'currency' => 'BRL'], 201);
$spaceId = (int)$space['id'];
$base = '/spaces/' . $spaceId;
$t->check('discover independent obligations app', $a, 'GET', $base . '/modules', null, 200,
    static fn(array $v): bool => count(array_filter($v['modules'] ?? [],
        static fn(array $m): bool => $m['id'] === $app)) === 1);
$t->checkModule('initial obligations empty', $a, $app, 'GET', $base . '/obligations', null, 200,
    static fn(array $v): bool => ($v['obligations'] ?? null) === []);
$t->checkModule('B cannot see A obligations', $b, $app, 'GET', $base . '/obligations', null, 404);
$contact = $t->check('create contact for payable', $a, 'POST', $base . '/contacts',
    ['name' => 'Synthetic vendor', 'kind' => 'vendor'], 201);
$data = ['kind' => 'payable', 'description' => 'Synthetic supplier bill',
    'amountMinor' => 12345, 'issuedOn' => $issued, 'dueOn' => $due,
    'reference' => 'SYN-' . $token, 'contactId' => (int)$contact['id']];
$obligation = $t->checkModule('create payable', $a, $app, 'POST', $base . '/obligations',
    $data, 201, static fn(array $v): bool => ($v['amount_minor'] ?? null) === 12345
        && ($v['status'] ?? null) === 'open');
$obligationId = (int)$obligation['id'];
$t->checkModule('detail returns the same title and its source without duplicating it',
    $a, $app, 'GET', $base.'/obligations/'.$obligationId, null, 200,
    static fn(array $v): bool=>(int)($v['obligation']['id']??0)===$obligationId
        && array_key_exists('linkedInvoiceId', $v['obligation'])
        && $v['obligation']['linkedInvoiceId']===null);
$t->checkModule('missing title returns 404 without falling back to another workspace',
    $a, $app, 'GET', $base.'/obligations/99999999', null, 404);
$t->checkModule('reject duplicate reference', $a, $app, 'POST', $base . '/obligations',
    array_replace($data, ['amountMinor' => 1000]), 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'reference_conflict');
$t->checkModule('reject nonexistent contact id', $a, $app, 'POST', $base . '/obligations',
    array_replace($data, ['reference' => 'MISSING-' . $token, 'contactId' => 99999999]), 404);
$t->checkModule('reject invalid due date', $a, $app, 'POST', $base . '/obligations',
    array_replace($data, ['reference' => 'INVALID-' . $token, 'dueOn' => '2026-02-30']), 422);
$t->checkModule('reject negative amount', $a, $app, 'POST', $base . '/obligations',
    array_replace($data, ['reference' => 'NEG-' . $token, 'amountMinor' => -1]), 422);
$t->checkModule('B cannot create into A space', $b, $app, 'POST', $base . '/obligations',
    array_replace($data, ['reference' => 'ABUSE-' . $token]), 404);

$payment = ['amountMinor' => 2345, 'paidOn' => '2026-11-20',
    'operationKey' => 'test:pay:' . $token, 'note' => 'partial synthetic'];
$settlementRoute = $base . '/obligations/' . $obligationId . '/settlements';
$partial = $t->checkModule('record partial operational settlement', $a, $app, 'POST',
    $settlementRoute, $payment, 201, static fn(array $v): bool => ($v['status'] ?? null) === 'partial'
        && ($v['paidMinor'] ?? null) === 2345);
$t->checkModule('idempotent settlement replay', $a, $app, 'POST', $settlementRoute,
    $payment, 200, static fn(array $v): bool => ($v['replayed'] ?? null) === true
        && ($v['id'] ?? null) === $partial['id']);
$t->checkModule('same key different amount conflicts', $a, $app, 'POST', $settlementRoute,
    array_replace($payment, ['amountMinor' => 2346]), 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'idempotency_conflict');
$t->checkModule('overpayment denied', $a, $app, 'POST', $settlementRoute,
    array_replace($payment, ['amountMinor' => 12000, 'operationKey' => 'test:over:' . $token]), 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'amount_exceeds_balance');
$t->checkModule('partial settlement history', $a, $app, 'GET', $settlementRoute, null, 200,
    static fn(array $v): bool => count($v['settlements'] ?? []) === 1
        && $v['settlements'][0]['amount_minor'] === 2345);
$t->checkModule('final settlement', $a, $app, 'POST', $settlementRoute,
    array_replace($payment, ['amountMinor' => 10000, 'operationKey' => 'test:final:' . $token]), 201,
    static fn(array $v): bool => ($v['status'] ?? null) === 'settled' && $v['paidMinor'] === 12345);
$t->checkModule('cannot cancel a settled title', $a, $app, 'POST',
    $base . '/obligations/' . $obligationId . '/cancel', null, 409);
$t->checkModule('obligation report has exact remaining', $a, $app, 'GET',
    $base . '/obligations', null, 200,
    static fn(array $v): bool => count($v['obligations'] ?? []) === 1
        && $v['obligations'][0]['paid_minor'] === 12345
        && $v['obligations'][0]['status'] === 'settled');
$other = $t->checkModule('create independent receivable', $a, $app, 'POST',
    $base . '/obligations', array_replace($data, [
        'kind' => 'receivable', 'description' => 'Synthetic customer invoice',
        'contactId' => null, 'reference' => 'REC-' . $token, 'amountMinor' => 5000]), 201);
$otherId = (int)$other['id'];
$t->checkModule('payables excludes unrelated receivables before pagination',
    $a, $app, 'GET', $base . '/obligations?kind=payable', null, 200,
    static fn(array $v): bool => count($v['obligations'] ?? []) === 1
        && ($v['obligations'][0]['kind'] ?? null) === 'payable');
$t->checkModule('receivables excludes unrelated payables before pagination',
    $a, $app, 'GET', $base . '/obligations?kind=receivable', null, 200,
    static fn(array $v): bool => count($v['obligations'] ?? []) === 1
        && ($v['obligations'][0]['kind'] ?? null) === 'receivable');
$t->checkModule('invalid obligation flow kind rejected',
    $a, $app, 'GET', $base . '/obligations?kind=untrusted', null, 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_kind');

$utcToday=(new DateTimeImmutable('today',new DateTimeZone('UTC')));
$dueSoon=$utcToday->modify('+3 days')->format('Y-m-d');
$duePast=$utcToday->modify('-1 day')->format('Y-m-d');
$dueSoonId=$t->checkModule('create a payment due in the coming week',
    $a, $app, 'POST', $base.'/obligations',
    array_replace($data, ['reference'=>'SOON-'.$token,
        'contactId'=>null,'dueOn'=>$dueSoon,'amountMinor'=>700,
        'description'=>'Synthetic due in 3 days']), 201);
$t->checkModule('create an overdue payable', $a, $app, 'POST',
    $base.'/obligations', array_replace($data, ['reference'=>'LATE-'.$token,
        'contactId'=>null,'dueOn'=>$duePast,'amountMinor'=>800,
        'description'=>'Synthetic overdue bill']), 201);
$t->checkModule('filter next week before pagination', $a, $app,
    'GET',$base.'/obligations?kind=payable&dueRange=next7',null,200,
    static fn(array $v):bool=>count($v['obligations']??[])===1
        && (int)$v['obligations'][0]['id']===(int)$dueSoonId['id']);
$t->checkModule('filter overdue open titles before pagination', $a, $app,
    'GET',$base.'/obligations?kind=payable&dueRange=overdue',null,200,
    static fn(array $v):bool=>count($v['obligations']??[])===1
        && ($v['obligations'][0]['description']??null)==='Synthetic overdue bill');
$t->checkModule('invalid due window rejected by PHP', $a, $app,
    'GET',$base.'/obligations?dueRange=all%20OR%201=1',null,422,
    static fn(array $v):bool=>($v['error']??null)==='invalid_due_range');

$t->checkModule('cancel unpaid receivable', $a, $app, 'POST',
    $base . '/obligations/' . $otherId . '/cancel', null, 200,
    static fn(array $v): bool => ($v['status'] ?? null) === 'cancelled');
$t->checkModule('cannot pay cancelled title', $a, $app, 'POST',
    $base . '/obligations/' . $otherId . '/settlements',
    array_replace($payment, ['operationKey' => 'test:cancelled:' . $token]), 409);

$t->check('grant B viewer', $a, 'POST', $base . '/members',
    ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('viewer B may read obligations', $b, $app, 'GET', $base . '/obligations', null, 200);
$t->checkModule('viewer B cannot settle', $b, $app, 'POST',
    $base . '/obligations/' . $obligationId . '/settlements',
    array_replace($payment, ['operationKey' => 'test:viewer:' . $token]), 403);
$t->checkModule('viewer B cannot create', $b, $app, 'POST',
    $base . '/obligations', array_replace($data, ['reference' => 'VIEW-' . $token]), 403);
$t->check('revoke B', $a, 'DELETE', $base . '/members/' . $b, null, 200);
$t->checkModule('revoked B cannot inspect title detail', $b, $app,
    'GET', $base . '/obligations/' . $obligationId, null, 404);
$t->checkModule('revoked B cannot read obligations', $b, $app, 'GET',
    $base . '/obligations', null, 404);
    $standaloneOpen = $t->checkModule('create distinct standalone open payable', $a, $app, 'POST', $base . '/obligations',
        array_replace($data, ['reference' => 'RECUR-' . $token, 'issuedOn' => '2028-01-31', 'dueOn' => '2028-01-31', 'amountMinor' => 12345, 'contactId' => null]), 201,
        static fn(array $v): bool => ($v['status'] ?? null) === 'open');
    $standaloneOpenId = (int)$standaloneOpen['id'];

    $previewRoute = $base . '/obligations/' . $standaloneOpenId . '/recurrence-preview';
    $preview = $t->checkModule('get recurrence preview valid', $a, $app, 'GET',
        $previewRoute . '?count=2&stepMonths=1&endOfMonth=clamp', null, 200,
        static fn(array $v): bool => ($v['templateId'] ?? null) === $standaloneOpenId
            && ($v['kind'] ?? null) === 'payable'
            && ($v['amountMinor'] ?? null) === 12345
            && ($v['currency'] ?? null) === 'BRL'
            && count($v['occurrences'] ?? []) === 2
            && $v['occurrences'][0]['issuedOn'] === '2028-02-29'
            && $v['occurrences'][0]['dueOn'] === '2028-02-29'
            && $v['occurrences'][1]['issuedOn'] === '2028-03-31'
            && $v['occurrences'][1]['dueOn'] === '2028-03-31'
            && !array_key_exists('reference', $v)
            && !array_key_exists('operationKey', $v)
            && !array_key_exists('payment', $v));

    $t->checkModule('repeat preview unchanged', $a, $app, 'GET',
        $previewRoute . '?count=2&stepMonths=1&endOfMonth=clamp', null, 200,
        static fn(array $v): bool => $v === $preview);

    $t->checkModule('show unchanged open unpaid after preview', $a, $app, 'GET',
        $base . '/obligations/' . $standaloneOpenId, null, 200,
        static fn(array $v): bool => (int)($v['obligation']['paid_minor'] ?? 1) === 0
            && ($v['obligation']['status'] ?? null) === 'open');

    $t->checkModule('reject invalid policy', $a, $app, 'GET',
        $previewRoute . '?count=2&stepMonths=1&endOfMonth=invalid', null, 422,
        static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_recurrence');

    $t->checkModule('reject invalid count limit', $a, $app, 'GET',
        $previewRoute . '?count=25&stepMonths=1&endOfMonth=clamp', null, 422,
        static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_recurrence');

    $t->checkModule('reject feb day under reject policy', $a, $app, 'GET',
        $previewRoute . '?count=2&stepMonths=1&endOfMonth=reject', null, 422,
        static fn(array $v): bool => ($v['error'] ?? null) === 'recurrence_day_unavailable');

    $t->checkModule('outsider denial recurrence preview', $b, $app, 'GET',
        $previewRoute . '?count=2&stepMonths=1&endOfMonth=clamp', null, 404);

    $t->checkModule('settled obligation template rejected', $a, $app, 'GET',
        $base . '/obligations/' . $obligationId . '/recurrence-preview?count=2&stepMonths=1&endOfMonth=clamp', null, 422,
        static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_recurrence_template');

// Exact multi-step operational settlement at scale 2 (the BRL space above) and
// at synthetic scale 0 (JPY) and scale 3 (KWD) books. 12345 minor units:
// 5000 -> 7345 left, 4000 -> 3345 left, one unit too many is denied, 3345 -> 0.
$dbo = \OC::$server->get(\OCP\IDBConnection::class);
$setObligationCurrency = static function (int $rowId, string $unit) use ($dbo): void {
    $uq = $dbo->getQueryBuilder();
    $uq->update('lfob_obligations')->set('currency', $uq->createNamedParameter($unit))
        ->where($uq->expr()->eq('id', $uq->createNamedParameter($rowId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
        ->executeStatement();
};
$scaleBooks = ['BRL' => $base];
foreach (['JPY', 'KWD'] as $unit) {
    $sp = $t->check('create synthetic ' . $unit . ' obligations book', $a, 'POST', '/spaces',
        ['name' => 'Synthetic ' . $unit . ' obligations ' . $token, 'kind' => 'organization', 'currency' => 'BRL'], 201);
    $uq = $dbo->getQueryBuilder();
    $uq->update('lf_spaces')->set('currency', $uq->createNamedParameter($unit))
        ->where($uq->expr()->eq('id', $uq->createNamedParameter((int)$sp['id'], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
        ->executeStatement();
    $scaleBooks[$unit] = '/spaces/' . (int)$sp['id'];
}
foreach ($scaleBooks as $unit => $sb) {
    $ob = $t->checkModule($unit . ' payable snapshot keeps the exact amount', $a, $app, 'POST',
        $sb . '/obligations', ['kind' => 'payable', 'description' => 'Synthetic scale bill',
            'amountMinor' => 12345, 'issuedOn' => $issued, 'dueOn' => $due,
            'reference' => 'SCALE-' . $unit . '-' . $token], 201,
        static fn(array $v): bool => ($v['amount_minor'] ?? null) === 12345 && ($v['currency'] ?? null) === $unit);
    $route = $sb . '/obligations/' . (int)$ob['id'] . '/settlements';
    $pay = ['amountMinor' => 5000, 'paidOn' => '2026-11-20', 'operationKey' => 'scale:s1:' . $unit . ':' . $token];
    $t->checkModule($unit . ' first settlement leaves 7345', $a, $app, 'POST', $route, $pay, 201,
        static fn(array $v): bool => ($v['status'] ?? null) === 'partial' && ($v['paidMinor'] ?? null) === 5000);
    $t->checkModule($unit . ' second settlement leaves 3345', $a, $app, 'POST', $route,
        array_replace($pay, ['amountMinor' => 4000, 'operationKey' => 'scale:s2:' . $unit . ':' . $token]), 201,
        static fn(array $v): bool => ($v['status'] ?? null) === 'partial' && ($v['paidMinor'] ?? null) === 9000);
    $t->checkModule($unit . ' one minor unit over the remainder is denied', $a, $app, 'POST', $route,
        array_replace($pay, ['amountMinor' => 3346, 'operationKey' => 'scale:s3:' . $unit . ':' . $token]), 409,
        static fn(array $v): bool => ($v['error'] ?? null) === 'amount_exceeds_balance');
    $t->checkModule($unit . ' exact remainder settles at zero', $a, $app, 'POST', $route,
        array_replace($pay, ['amountMinor' => 3345, 'operationKey' => 'scale:s4:' . $unit . ':' . $token]), 201,
        static fn(array $v): bool => ($v['status'] ?? null) === 'settled' && ($v['paidMinor'] ?? null) === 12345);
    $t->checkModule($unit . ' settled obligation has exactly the three settlements', $a, $app, 'GET', $route, null, 200,
        static function (array $v): bool {
            $got = array_map('intval', array_column($v['settlements'] ?? [], 'amount_minor'));
            sort($got);
            return $got === [3345, 4000, 5000];
        });
    $t->checkModule('outsider cannot settle in the ' . $unit . ' book', $b, $app, 'POST', $route,
        array_replace($pay, ['operationKey' => 'scale:s5:' . $unit . ':' . $token]), 404);

    // Currency coherence: a stored currency different from the ledger is denied before any settlement.
    $bad = $t->checkModule($unit . ' payable for stored-currency mismatch', $a, $app, 'POST',
        $sb . '/obligations', ['kind' => 'payable', 'description' => 'Synthetic mismatched bill',
            'amountMinor' => 12345, 'issuedOn' => $issued, 'dueOn' => $due,
            'reference' => 'SCALEBAD-' . $unit . '-' . $token], 201);
    $setObligationCurrency((int)$bad['id'], 'USD');
    $badRoute = $sb . '/obligations/' . (int)$bad['id'] . '/settlements';
    $t->checkModule($unit . ' settlement with a mismatched currency is denied', $a, $app, 'POST', $badRoute,
        array_replace($pay, ['operationKey' => 'scale:s6:' . $unit . ':' . $token]), 422,
        static fn(array $v): bool => ($v['error'] ?? null) === 'obligation_currency_mismatch');
    $t->checkModule($unit . ' mismatched obligation stays unpaid with no settlement', $a, $app, 'GET',
        $badRoute, null, 200, static fn(array $v): bool => ($v['settlements'] ?? null) === []);
    $t->checkModule($unit . ' mismatched obligation detail remains open', $a, $app, 'GET',
        $sb . '/obligations/' . (int)$bad['id'], null, 200,
        static fn(array $v): bool => (int)($v['obligation']['paid_minor'] ?? -1) === 0
            && ($v['obligation']['status'] ?? null) === 'open');
}

// Ageing report (#181). Every expected value below is hand calculated, in
// BRL minor units, from the synthetic titles created here.
$ageSpace = $t->check('create isolated ageing space', $a, 'POST', '/spaces',
    ['name' => 'Synthetic ageing ' . $token, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$ageBase = '/spaces/' . (int)$ageSpace['id'];
$ageTitle = static function (string $label, string $kind, int $amount, string $issuedOn, string $dueOn,
    ?int $contactId = null) use ($t, $a, $app, $ageBase, $token): int {
    $row = $t->checkModule('ageing title ' . $label, $a, $app, 'POST', $ageBase . '/obligations', [
        'kind' => $kind, 'description' => 'Synthetic ageing ' . $label, 'amountMinor' => $amount,
        'issuedOn' => $issuedOn, 'dueOn' => $dueOn, 'reference' => 'AGE-' . $label . '-' . $token,
        'contactId' => $contactId], 201);
    return (int)$row['id'];
};
$agePay = static function (string $label, int $id, int $amount, string $paidOn) use ($t, $a, $app, $ageBase, $token): void {
    $t->checkModule('ageing settlement ' . $label, $a, $app, 'POST',
        $ageBase . '/obligations/' . $id . '/settlements',
        ['amountMinor' => $amount, 'paidOn' => $paidOn, 'operationKey' => 'age:' . $label . ':' . $token], 201);
};
$ageParty = $t->check('ageing party', $a, 'POST', $ageBase . '/contacts',
    ['name' => 'Synthetic ageing customer', 'kind' => 'customer'], 201);
$partyId = (int)$ageParty['id'];
// Cutoff 2026-03-31. Days past due: R1 0, R2 1, R3 30, R4 31, R5 60, R6 90, R7 91.
$r1 = $ageTitle('R1', 'receivable', 10000, '2026-01-01', '2026-03-31', $partyId);
$agePay('R1a', $r1, 4000, '2026-03-31'); // on the cutoff: counted
$agePay('R1b', $r1, 6000, '2026-04-01'); // after the cutoff: not counted
$r2 = $ageTitle('R2', 'receivable', 20000, '2026-01-10', '2026-03-30');
$r3 = $ageTitle('R3', 'receivable', 30000, '2026-01-10', '2026-03-01');
$agePay('R3a', $r3, 5000, '2026-02-15');
$r4 = $ageTitle('R4', 'receivable', 40000, '2026-01-10', '2026-02-28');
$r5 = $ageTitle('R5', 'receivable', 50000, '2025-12-01', '2026-01-30');
$r6 = $ageTitle('R6', 'receivable', 60000, '2025-12-01', '2025-12-31');
$r7 = $ageTitle('R7', 'receivable', 70000, '2025-12-01', '2025-12-30');
$r8 = $ageTitle('R8', 'receivable', 800, '2026-01-01', '2026-02-01');
$agePay('R8a', $r8, 800, '2026-02-02');
$r9 = $ageTitle('R9', 'receivable', 9000, '2026-04-01', '2026-04-30'); // issued after the cutoff
$r10 = $ageTitle('R10', 'receivable', 1000, '2026-01-01', '2026-03-01');
$t->checkModule('ageing cancel unpaid title', $a, $app, 'POST', $ageBase . '/obligations/' . $r10 . '/cancel', null, 200);
$r11 = $ageTitle('R11', 'receivable', 3000, '2026-01-01', '2026-03-01');
$uq = $dbo->getQueryBuilder();
$uq->update('lfob_obligations')
    ->set('paid_minor', $uq->createNamedParameter(300, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
    ->where($uq->expr()->eq('id', $uq->createNamedParameter($r11, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
    ->executeStatement();
$r12 = $ageTitle('R12', 'receivable', 1234, '2026-01-01', '2026-03-30');
$setObligationCurrency($r12, 'USD');
$r13 = $ageTitle('R13', 'receivable', 4500, '2026-03-31', '2026-04-15');
$lq = $dbo->getQueryBuilder();
$lq->insert('lf_invoice_obligation_links')->values([
    'space_id' => $lq->createNamedParameter((int)$ageSpace['id'], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
    'invoice_id' => $lq->createNamedParameter(987654, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
    'obligation_id' => $lq->createNamedParameter($r13, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
    'created_at' => $lq->createNamedParameter(time(), \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
])->executeStatement();
$ageTitle('P1', 'payable', 555, '2026-01-01', '2026-01-15');
// R11 was updated through SQL above only to simulate a legacy administrative
// payment without dated settlement evidence.

$bucketMap = static function (array $currency): array {
    $out = [];
    foreach ($currency['buckets'] as $b) {
        $out[$b['key']] = [$b['count'], $b['outstandingMinor']];
    }
    return $out;
};
$q31 = $ageBase . '/ageing-report?direction=receivable&asOf=2026-03-31';
$t->checkModule('ageing 2026-03-31 BRL buckets, totals and evidence are exact', $a, $app, 'GET', $q31, null, 200,
    static function (array $v) use ($bucketMap): bool {
        $brl = $v['currencies'][0] ?? [];
        return count($v['currencies']) === 2 && ($brl['currency'] ?? '') === 'BRL'
            && $bucketMap($brl) === ['not_due' => [2, '10500'], 'days_1_30' => [2, '45000'],
                'days_31_60' => [2, '90000'], 'days_61_90' => [1, '60000'], 'over_90' => [1, '70000']]
            && $brl['outstandingMinor'] === '275500' && $brl['verifiedZeroCount'] === 1
            && $brl['evidenceUnavailable'] === ['count' => 2, 'originalAmountMinor' => '4000']
            && $brl['obligationCount'] === 11
            && $v['currencies'][1]['currency'] === 'USD'
            && $bucketMap($v['currencies'][1])['days_1_30'] === [1, '1234']
            && $v['currencies'][1]['outstandingMinor'] === '1234'
            && $v['bucketBoundaries'][1] === ['key' => 'days_1_30', 'fromDays' => 1, 'toDays' => 30]
            && $v['partyId'] === null;
    });
$t->checkModule('ageing currency filter keeps currencies separate', $a, $app, 'GET', $q31 . '&currency=USD', null, 200,
    static fn(array $v): bool => count($v['currencies']) === 1 && $v['currencies'][0]['currency'] === 'USD');
$t->checkModule('ageing payables are a separate direction', $a, $app, 'GET',
    $ageBase . '/ageing-report?direction=payable&asOf=2026-03-31', null, 200,
    static fn(array $v): bool => count($v['currencies']) === 1 && $v['currencies'][0]['outstandingMinor'] === '555'
        && $bucketMap($v['currencies'][0])['days_61_90'] === [1, '555']); // 75 days past due
// Cutoff 2026-02-20: R3 payment (02-15) counts, R1 payments do not, R13 not yet issued.
$t->checkModule('ageing earlier cutoff does not use the current paid amount', $a, $app, 'GET',
    $ageBase . '/ageing-report?direction=receivable&asOf=2026-02-20&currency=BRL', null, 200,
    static function (array $v) use ($bucketMap): bool {
        $brl = $v['currencies'][0] ?? [];
        return $bucketMap($brl) === ['not_due' => [4, '95000'], 'days_1_30' => [1, '50000'],
                'days_31_60' => [2, '130000'], 'days_61_90' => [0, '0'], 'over_90' => [0, '0']]
            && $brl['outstandingMinor'] === '275000' && $brl['verifiedZeroCount'] === 1
            && $brl['evidenceUnavailable']['count'] === 2 && $brl['obligationCount'] === 10;
    });
$t->checkModule('ageing party scope reads only that party', $a, $app, 'GET',
    $q31 . '&partyId=' . $partyId, null, 200,
    static fn(array $v): bool => count($v['currencies']) === 1 && $v['currencies'][0]['outstandingMinor'] === '6000'
        && $v['partyId'] === $partyId);
$t->checkModule('ageing invalid direction, date and currency are rejected', $a, $app, 'GET',
    $ageBase . '/ageing-report?direction=sideways&asOf=2026-03-31', null, 422);
$t->checkModule('ageing impossible date is rejected', $a, $app, 'GET',
    $ageBase . '/ageing-report?direction=payable&asOf=2026-02-30', null, 422);
$t->checkModule('ageing malformed currency is rejected', $a, $app, 'GET', $q31 . '&currency=usd1', null, 422);

// Detail: stable keyset pages, linked invoice once, unavailable never zero.
$detail = $ageBase . '/ageing-report/detail?direction=receivable&asOf=2026-03-31&currency=BRL';
$pageOne = $t->checkModule('ageing detail first page', $a, $app, 'GET', $detail . '&limit=4', null, 200,
    static fn(array $v): bool => count($v['items']) === 4 && $v['nextAfterId'] === $v['items'][3]['id']);
$pageTwo = $t->checkModule('ageing detail second page continues by identifier', $a, $app, 'GET',
    $detail . '&limit=4&afterId=' . $pageOne['nextAfterId'], null, 200,
    static fn(array $v): bool => count($v['items']) === 4 && $v['items'][0]['id'] > $pageOne['nextAfterId']);
$pageThree = $t->checkModule('ageing detail last page has no cursor', $a, $app, 'GET',
    $detail . '&limit=4&afterId=' . $pageTwo['nextAfterId'], null, 200,
    static fn(array $v): bool => count($v['items']) === 3 && $v['nextAfterId'] === null);
$ids = array_column(array_merge($pageOne['items'], $pageTwo['items'], $pageThree['items']), 'id');
$t->record('ageing pages are ordered, unique and exclude the later-issued title',
    $ids === array_values(array_unique($ids)) && $ids === [$r1, $r2, $r3, $r4, $r5, $r6, $r7, $r8, $r10, $r11, $r13]
        && !in_array($r9, $ids, true), 'local assertion', ['ids' => $ids]);
$byId = array_column(array_merge($pageOne['items'], $pageTwo['items'], $pageThree['items']), null, 'id');
$t->record('ageing rows carry exact per-title state',
    $byId[$r1]['outstandingMinor'] === 6000 && $byId[$r1]['settledByCutoffMinor'] === 4000
        && $byId[$r1]['daysPastDue'] === 0 && $byId[$r1]['bucket'] === 'not_due'
        && $byId[$r3]['daysPastDue'] === 30 && $byId[$r3]['bucket'] === 'days_1_30'
        && $byId[$r4]['daysPastDue'] === 31 && $byId[$r4]['bucket'] === 'days_31_60'
        && $byId[$r5]['daysPastDue'] === 60 && $byId[$r5]['bucket'] === 'days_31_60'
        && $byId[$r6]['daysPastDue'] === 90 && $byId[$r6]['bucket'] === 'days_61_90'
        && $byId[$r7]['daysPastDue'] === 91 && $byId[$r7]['bucket'] === 'over_90'
        && $byId[$r8]['state'] === 'verified_zero' && $byId[$r8]['outstandingMinor'] === 0
        && $byId[$r10]['state'] === 'evidence_unavailable' && $byId[$r10]['outstandingMinor'] === null
        && $byId[$r10]['unavailableReason'] === 'cancelled_without_effective_date'
        && $byId[$r11]['state'] === 'evidence_unavailable'
        && $byId[$r11]['unavailableReason'] === 'settlement_history_incomplete'
        && $byId[$r13]['linkedInvoiceId'] === 987654 && $byId[$r13]['outstandingMinor'] === 4500
        && $byId[$r2]['linkedInvoiceId'] === null, 'local assertion', ['count' => count($byId)]);
$t->checkModule('ageing cutoff before settlement keeps the title outstanding', $a, $app, 'GET',
    $ageBase . '/ageing-report/detail?direction=receivable&asOf=2026-02-01&currency=BRL&limit=50', null, 200,
    static function (array $v) use ($r8): bool {
        $row = array_values(array_filter($v['items'], static fn(array $i): bool => $i['id'] === $r8))[0] ?? [];
        return ($row['state'] ?? '') === 'outstanding' && $row['outstandingMinor'] === 800
            && $row['daysPastDue'] === 0 && $row['bucket'] === 'not_due';
    });
$t->checkModule('ageing detail rejects a foreign cursor and oversized limits', $a, $app, 'GET',
    $detail . '&afterId=' . $r9, null, 422);
$t->checkModule('ageing detail rejects an oversized page', $a, $app, 'GET', $detail . '&limit=51', null, 422);

// Export shares the exact scope and cutoff of the totals and detail.
$exportAll = $t->checkModule('ageing export returns the same scope as detail', $a, $app, 'GET',
    $ageBase . '/ageing-report/export?direction=receivable&asOf=2026-03-31&currency=BRL', null, 200,
    static fn(array $v): bool => array_column($v['items'], 'id') === $ids && $v['nextAfterId'] === null
        && $v['asOf'] === '2026-03-31');
$exportSum = 0;
foreach ($exportAll['items'] as $item) {
    $exportSum += (int)($item['outstandingMinor'] ?? 0);
}
$t->record('ageing export outstanding equals the summary total',
    (string)$exportSum === '275500', 'local assertion', ['sum' => $exportSum]);

// Authorization: outsider, foreign party, viewer without export, revoked.
$foreign = $t->check('contact in another workspace', $a, 'POST', $base . '/contacts',
    ['name' => 'Synthetic foreign party', 'kind' => 'customer'], 201);
$t->checkModule('ageing foreign party id is not found in this workspace', $a, $app, 'GET',
    $q31 . '&partyId=' . (int)$foreign['id'], null, 404);
$t->checkModule('ageing summary denied to a non-member', $b, $app, 'GET', $q31, null, 404);
$t->checkModule('ageing detail denied to a non-member', $b, $app, 'GET', $detail, null, 404);
$t->checkModule('ageing export denied to a non-member', $b, $app, 'GET',
    $ageBase . '/ageing-report/export?direction=receivable&asOf=2026-03-31', null, 404);
$t->check('grant B viewer on ageing space', $a, 'POST', $ageBase . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('viewer reads the ageing summary', $b, $app, 'GET', $q31, null, 200);
$t->checkModule('viewer cannot export the ageing report', $b, $app, 'GET',
    $ageBase . '/ageing-report/export?direction=receivable&asOf=2026-03-31', null, 403);
$t->check('revoke B on ageing space', $a, 'DELETE', $ageBase . '/members/' . $b, null, 200);
$t->checkModule('revoked member cannot read the ageing drill-down', $b, $app, 'GET', $detail, null, 404);

$t->finish();
