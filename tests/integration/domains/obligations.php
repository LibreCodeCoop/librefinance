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
// R10 simulates a legacy/imported cancellation: its native audit evidence is
// removed so it stays unverified (native cancellations are covered further below).
$dq = $dbo->getQueryBuilder();
$dq->delete('lfob_audit')
    ->where($dq->expr()->eq('obligation_id', $dq->createNamedParameter($r10, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
    ->andWhere($dq->expr()->eq('action', $dq->createNamedParameter('obligation.cancelled')))
    ->executeStatement();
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

// Imported documents have no settlements: their dated source payments are the payment history.
$srcSpace = $t->check('create isolated imported ageing space', $a, 'POST', '/spaces',
    ['name' => 'Synthetic imported ageing ' . $token, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$srcId = (int)$srcSpace['id'];
$srcBase = '/spaces/' . $srcId;
$int = \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT;
$srcTitle = static function (string $label, int $invoiceId, int $amount, string $dueOn, int $paid, array $payments)
    use ($t, $a, $app, $srcBase, $srcId, $token, $dbo, $int): int {
    $row = $t->checkModule('imported ageing title ' . $label, $a, $app, 'POST', $srcBase . '/obligations', [
        'kind' => 'receivable', 'description' => 'Synthetic imported ageing ' . $label, 'amountMinor' => $amount,
        'issuedOn' => '2026-01-01', 'dueOn' => $dueOn, 'reference' => 'SRC-' . $label . '-' . $token,
        'contactId' => null], 201);
    $id = (int)$row['id'];
    $u = $dbo->getQueryBuilder();
    $u->update('lfob_obligations')->set('paid_minor', $u->createNamedParameter($paid, $int))
        ->set('status', $u->createNamedParameter($paid === $amount ? 'settled' : 'partial'))
        ->where($u->expr()->eq('id', $u->createNamedParameter($id, $int)))->executeStatement();
    $l = $dbo->getQueryBuilder();
    $l->insert('lf_invoice_obligation_links')->values([
        'space_id' => $l->createNamedParameter($srcId, $int),
        'invoice_id' => $l->createNamedParameter($invoiceId, $int),
        'obligation_id' => $l->createNamedParameter($id, $int),
        'created_at' => $l->createNamedParameter(time(), $int)])->executeStatement();
    foreach ($payments as $n => [$minor, $on]) {
        $p = $dbo->getQueryBuilder();
        $source = 'age-' . $label . '-' . $n . '-' . $token;
        $p->insert('lfi_hist_payments')->values([
            'space_id' => $p->createNamedParameter($srcId, $int),
            'invoice_id' => $p->createNamedParameter($invoiceId, $int),
            'source_tx_id' => $p->createNamedParameter($source), 'booking_date' => $p->createNamedParameter($on),
            'direction' => $p->createNamedParameter('in'), 'amount_minor' => $p->createNamedParameter($minor, $int),
            'currency' => $p->createNamedParameter('BRL'), 'scale' => $p->createNamedParameter(2, $int),
            'account_id' => $p->createNamedParameter(1, $int), 'source_system' => $p->createNamedParameter('synthetic'),
            'source_company_id' => $p->createNamedParameter('1'), 'source_instance_id' => $p->createNamedParameter('age'),
            'claim_hash' => $p->createNamedParameter(hash('sha256', $source)),
            'created_by' => $p->createNamedParameter($a), 'created_at' => $p->createNamedParameter(time(), $int),
        ])->executeStatement();
    }
    return $id;
};
// S1 paid before the cutoff; S2 short by 100 after a payment on each side of it; S3 has a payment missing.
$s1 = $srcTitle('S1', 987701, 5000, '2026-02-10', 5000, [[5000, '2026-02-10']]);
$s2 = $srcTitle('S2', 987702, 3000, '2026-02-28', 2900, [[1900, '2026-02-12'], [1000, '2026-04-05']]);
$s3 = $srcTitle('S3', 987703, 700, '2026-03-01', 700, [[600, '2026-03-01']]);
$srcQuery = '?direction=receivable&currency=BRL&asOf=';
$srcTotals = static fn(string $outstanding, int $zero): \Closure => static fn(array $v): bool =>
    $v['currencies'][0]['outstandingMinor'] === $outstanding && $v['currencies'][0]['verifiedZeroCount'] === $zero
        && $v['currencies'][0]['evidenceUnavailable'] === ['count' => 1, 'originalAmountMinor' => '700'];
$t->checkModule('imported payments up to the cutoff settle their document', $a, $app, 'GET',
    $srcBase . '/ageing-report' . $srcQuery . '2026-03-31', null, 200, $srcTotals('1100', 1));
$t->checkModule('imported payments after the cutoff count only later', $a, $app, 'GET',
    $srcBase . '/ageing-report' . $srcQuery . '2026-04-05', null, 200, $srcTotals('100', 1));
$t->checkModule('imported payments never settle a document before their date', $a, $app, 'GET',
    $srcBase . '/ageing-report' . $srcQuery . '2026-02-01', null, 200, $srcTotals('8000', 0));
$srcDetail = $srcBase . '/ageing-report/detail' . $srcQuery . '2026-03-31';
$t->checkModule('ageing detail still lists every title by default', $a, $app, 'GET', $srcDetail, null, 200,
    static fn(array $v): bool => array_column($v['items'], 'id') === [$s1, $s2, $s3]);
$t->checkModule('open titles leave out what is settled and keep what is unproven', $a, $app, 'GET',
    $srcDetail . '&openOnly=1', null, 200, static fn(array $v): bool => $v['nextAfterId'] === null
        && array_column($v['items'], 'id') === [$s2, $s3]
        && array_column($v['items'], 'state') === ['outstanding', 'evidence_unavailable']);
$t->checkModule('open titles page without skipping or repeating', $a, $app, 'GET',
    $srcDetail . '&openOnly=1&limit=1', null, 200, static fn(array $v): bool => $v['nextAfterId'] === $s2
        && array_column($v['items'], 'id') === [$s2]);
$t->checkModule('open titles continue after the cursor', $a, $app, 'GET',
    $srcDetail . '&openOnly=1&limit=1&afterId=' . $s2, null, 200, static fn(array $v): bool => $v['nextAfterId'] === null
        && array_column($v['items'], 'id') === [$s3]);

// Migration control totals (#371). Every expected value is hand calculated
// from the synthetic titles below; the comparator receives independently typed
// source totals, never the values read back from the destination.
$reportApp = 'librefinance_reports';
// The cutoff is the comparator's UTC timestamp, restricted to midnight (day inclusive).
$ctlPath = static fn(string $spaceBase, string $cutoff): string => $spaceBase . '/migration-control-totals?cutoff=' . $cutoff . 'T00:00:00Z';
$ts331 = '2026-03-31T00:00:00Z';
$brlScope = static fn(array $v): array => array_values(array_filter($v['scopes'],
    static fn(array $s): bool => $s['currency'] === 'BRL'))[0] ?? [];
$t->checkModule('control totals reject a non-midnight cutoff', $a, $reportApp, 'GET',
    $ageBase . '/migration-control-totals?cutoff=2026-03-31T12:00:00Z', null, 422);
$t->checkModule('control totals reject a date-only cutoff', $a, $reportApp, 'GET',
    $ageBase . '/migration-control-totals?cutoff=2026-03-31', null, 422);
$t->checkModule('control totals expose the unverified BRL receivable of the ageing space as a diagnostic, never zero',
    $a, $reportApp, 'GET', $ctlPath($ageBase, '2026-03-31'), null, 200,
    static function (array $v) use ($r10, $r11, $ageBase): bool {
        $byCurrency = [];
        foreach ($v['scopes'] as $s) {
            $byCurrency[$s['currency']] = $s;
        }
        return $v['cutoff'] === '2026-03-31T00:00:00Z' && array_keys($byCurrency) === ['BRL', 'USD']
            && $byCurrency['BRL']['scale'] === 2 && $byCurrency['USD']['scale'] === 2
            && $byCurrency['BRL']['workspaceId'] === basename($ageBase)
            // BRL receivable has a cancelled title and a title without dated
            // payment evidence: omitted. The BRL payable (555) is verified.
            && $byCurrency['BRL']['controls'] === [['name' => 'payable_outstanding', 'minor' => '555']]
            && $byCurrency['USD']['controls'] === [
                ['name' => 'receivable_outstanding', 'minor' => '1234'],
                ['name' => 'payable_outstanding', 'minor' => '0']]
            && $v['diagnosticsTruncated'] === false
            && $v['diagnostics'] === [
                ['code' => 'unverified_control', 'control' => 'receivable_outstanding', 'currency' => 'BRL',
                    'scale' => 2, 'reason' => 'cancelled_without_effective_date', 'count' => 1,
                    'obligationIds' => [$r10, $r11]],
                ['code' => 'unverified_control', 'control' => 'receivable_outstanding', 'currency' => 'BRL',
                    'scale' => 2, 'reason' => 'settlement_history_incomplete', 'count' => 1,
                    'obligationIds' => [$r10, $r11]]];
    });

$ctlSpace = $t->check('create isolated control totals space', $a, 'POST', '/spaces',
    ['name' => 'Synthetic controls ' . $token, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$ctlBase = '/spaces/' . (int)$ctlSpace['id'];
$ctlTitle = static function (string $label, string $kind, int $amount, string $issuedOn, string $unit = 'BRL')
    use ($t, $a, $app, $ctlBase, $token, $setObligationCurrency): int {
    $row = $t->checkModule('control title ' . $label, $a, $app, 'POST', $ctlBase . '/obligations', [
        'kind' => $kind, 'description' => 'Synthetic control ' . $label, 'amountMinor' => $amount,
        'issuedOn' => $issuedOn, 'dueOn' => '2026-12-31', 'reference' => 'CTL-' . $label . '-' . $token], 201);
    if ($unit !== 'BRL') {
        $setObligationCurrency((int)$row['id'], $unit);
    }
    return (int)$row['id'];
};
$ctlPay = static function (string $label, int $id, int $amount, string $paidOn)
    use ($t, $a, $app, $ctlBase, $token): void {
    $t->checkModule('control settlement ' . $label, $a, $app, 'POST',
        $ctlBase . '/obligations/' . $id . '/settlements',
        ['amountMinor' => $amount, 'paidOn' => $paidOn, 'operationKey' => 'ctl:' . $label . ':' . $token], 201);
};
$ctlTitle('open', 'receivable', 10000, '2026-01-01');
$partial = $ctlTitle('partial', 'receivable', 20000, '2026-01-01');
$ctlPay('partial', $partial, 5000, '2026-02-15');
$paid = $ctlTitle('paid', 'receivable', 30000, '2026-01-01');
$ctlPay('paid', $paid, 30000, '2026-03-01');
$ctlTitle('late', 'receivable', 999, '2026-04-01');
$ctlTitle('payable', 'payable', 7000, '2026-01-01');
$ctlTitle('usd', 'receivable', 1234, '2026-01-01', 'USD');
$ctlTitle('jpy', 'receivable', 500, '2026-01-01', 'JPY');
$ctlTitle('kwd', 'payable', 1500, '2026-01-01', 'KWD');

$ctlSource = static fn(string $cutoff, array $scopes): array => ['cutoff' => $cutoff, 'scopes' => $scopes];
$ctlWorkspace = (string)(int)$ctlSpace['id'];
$ctlPlan = [];
foreach ([['BRL', 2, ['receivable_outstanding', 'payable_outstanding']],
    ['USD', 2, ['receivable_outstanding', 'payable_outstanding']],
    ['JPY', 0, ['receivable_outstanding', 'payable_outstanding']],
    ['KWD', 3, ['receivable_outstanding', 'payable_outstanding']]] as [$unit, $scale, $names]) {
    $ctlPlan[] = ['sourceWorkspaceId' => 'src', 'destinationWorkspaceId' => $ctlWorkspace,
        'currency' => $unit, 'scale' => $scale, 'requiredControls' => $names];
}
$ctlRow = static fn(string $unit, int $scale, string $receivable, string $payable, string $ws): array => [
    'workspaceId' => $ws, 'currency' => $unit, 'scale' => $scale, 'controls' => [
        ['name' => 'payable_outstanding', 'minor' => $payable],
        ['name' => 'receivable_outstanding', 'minor' => $receivable]]];
// Cutoff 2026-03-31: BRL receivable 10000 + (20000-5000) + (30000-30000) = 25000;
// the title issued 2026-04-01 is excluded. Payables are never netted against it.
$expected331 = [$ctlRow('BRL', 2, '25000', '7000', 'src'), $ctlRow('USD', 2, '1234', '0', 'src'),
    $ctlRow('JPY', 0, '500', '0', 'src'), $ctlRow('KWD', 3, '0', '1500', 'src')];
$comparator = new \OCA\LibreFinance\Import\Interchange\ControlTotalComparator();
$ctl331 = $t->checkModule('control totals at 2026-03-31 are exact per currency and scale, never netted',
    $a, $reportApp, 'GET', $ctlPath($ctlBase, '2026-03-31'), null, 200,
    static function (array $v) use ($ctlWorkspace): bool {
        $rows = [];
        foreach ($v['scopes'] as $s) {
            $rows[$s['currency'] . '/' . $s['scale']] = $s;
        }
        ksort($rows);
        return $v['diagnostics'] === [] && count($rows) === 4
            && $rows['BRL/2']['controls'] === [['name' => 'receivable_outstanding', 'minor' => '25000'],
                ['name' => 'payable_outstanding', 'minor' => '7000']]
            && $rows['JPY/0']['workspaceId'] === $ctlWorkspace
            && $rows['KWD/3']['controls'][1] === ['name' => 'payable_outstanding', 'minor' => '1500'];
    });
$t->record('comparator matches independently calculated source totals',
    $comparator->compare($ts331, $ctlPlan, $ctlSource($ts331, $expected331), $ctlSource($ts331, $ctl331['scopes']))
        === ['status' => 'matched', 'diagnostics' => []], 'destination controls equal the hand-calculated source');
$off = $expected331;
$off[0]['controls'][1]['minor'] = '25001';
$different = $comparator->compare($ts331, $ctlPlan, $ctlSource($ts331, $off), $ctlSource($ts331, $ctl331['scopes']));
$t->record('a one-minor-unit source discrepancy is different',
    $different['status'] === 'different' && count($different['diagnostics']) === 1
        && $different['diagnostics'][0]['code'] === 'changed_control'
        && $different['diagnostics'][0]['control'] === 'receivable_outstanding',
    'only the changed receivable control is reported');
$ctl201 = $t->checkModule('earlier cutoff counts only settlements on or before it',
    $a, $reportApp, 'GET', $ctlPath($ctlBase, '2026-02-01'), null, 200,
    static fn(array $v): bool => $brlScope($v)['controls'] === [
        ['name' => 'receivable_outstanding', 'minor' => '60000'],
        ['name' => 'payable_outstanding', 'minor' => '7000']]);
$t->record('later cutoff includes the title issued after 2026-03-31',
    $brlScope($t->checkModule('later cutoff', $a, $reportApp, 'GET', $ctlPath($ctlBase, '2026-04-30'), null, 200))
        ['controls'][0] === ['name' => 'receivable_outstanding', 'minor' => '25999'],
    '25000 plus the 999 title issued on 2026-04-01');
$ageingDestination = $t->checkModule('ageing space totals for the missing-evidence comparison',
    $a, $reportApp, 'GET', $ctlPath($ageBase, '2026-03-31'), null, 200);
$ageingDestination['scopes'] = array_values(array_filter($ageingDestination['scopes'],
    static fn(array $s): bool => $s['currency'] === 'BRL'));
$ageingDestination['scopes'][0]['workspaceId'] = $ctlWorkspace;
$missingEvidence = $comparator->compare($ts331, [$ctlPlan[0]],
    $ctlSource($ts331, [$expected331[0]]), $ctlSource($ts331, $ageingDestination['scopes']));
$t->record('unverified evidence makes the comparison unverified, not different or matched',
    $missingEvidence['status'] === 'unverified'
        && $missingEvidence['diagnostics'][0]['code'] === 'missing_control'
        && $missingEvidence['diagnostics'][0]['control'] === 'receivable_outstanding',
    'the omitted destination control is a missing_control diagnostic');
$t->checkModule('control totals reject an invalid cutoff', $a, $reportApp, 'GET',
    $ctlPath($ctlBase, '2026-02-30'), null, 422);
$t->checkModule('control totals denied to a non-member', $b, $reportApp, 'GET',
    $ctlPath($ctlBase, '2026-03-31'), null, 404);
$t->check('grant B viewer on control totals space', $a, 'POST', $ctlBase . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('viewer with read capabilities reads control totals', $b, $reportApp, 'GET',
    $ctlPath($ctlBase, '2026-03-31'), null, 200);
$t->checkModule('viewer cannot read the unshared ageing space control totals', $b, $reportApp, 'GET',
    $ctlPath($ageBase, '2026-03-31'), null, 404);
$t->check('revoke B on control totals space', $a, 'DELETE', $ctlBase . '/members/' . $b, null, 200);
$t->checkModule('revoked member is denied control totals', $b, $reportApp, 'GET',
    $ctlPath($ctlBase, '2026-03-31'), null, 404);

// Native cancellation evidence for the migration controls (#371). A native
// cancel writes one 'obligation.cancelled' audit row; the fixture then pins its
// occurred_at (UTC) so the cancellation day is deterministic against the cutoffs.
$canSpace = $t->check('create isolated cancellation controls space', $a, 'POST', '/spaces',
    ['name' => 'Synthetic cancellations ' . $token, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$canBase = '/spaces/' . (int)$canSpace['id'];
$canWorkspace = (string)(int)$canSpace['id'];
$canTitle = static function (string $label, string $kind, int $amount)
    use ($t, $a, $app, $canBase, $token): int {
    $row = $t->checkModule('cancellation control title ' . $label, $a, $app, 'POST', $canBase . '/obligations', [
        'kind' => $kind, 'description' => 'Synthetic cancellation ' . $label, 'amountMinor' => $amount,
        'issuedOn' => '2026-01-01', 'dueOn' => '2026-12-31', 'reference' => 'CAN-' . $label . '-' . $token], 201);
    return (int)$row['id'];
};
$canCancel = static function (string $label, int $id, string $utcAt)
    use ($t, $a, $app, $canBase, $dbo): void {
    $t->checkModule('native cancel ' . $label, $a, $app, 'POST', $canBase . '/obligations/' . $id . '/cancel', null, 200);
    $uq2 = $dbo->getQueryBuilder();
    $uq2->update('lfob_audit')
        ->set('occurred_at', $uq2->createNamedParameter(
            (int)(new \DateTimeImmutable($utcAt, new \DateTimeZone('UTC')))->format('U'),
            \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
        ->where($uq2->expr()->eq('obligation_id', $uq2->createNamedParameter($id, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
        ->andWhere($uq2->expr()->eq('action', $uq2->createNamedParameter('obligation.cancelled')))
        ->executeStatement();
};
$c1 = $canTitle('C1', 'receivable', 1000);
$canCancel('C1 before the cutoff', $c1, '2026-02-10 12:00:00');
$c2 = $canTitle('C2', 'receivable', 2000);
$canCancel('C2 after the cutoff', $c2, '2026-04-10 09:00:00');
$c3 = $canTitle('C3', 'receivable', 400);
$canCancel('C3 on the last second of the cutoff day', $c3, '2026-03-31 23:59:59');
$c4 = $canTitle('C4', 'payable', 700);
$canCancel('C4 payable after the cutoff', $c4, '2026-04-10 09:00:00');
$canTitle('C5', 'receivable', 50);
$canPlan = [['sourceWorkspaceId' => 'src', 'destinationWorkspaceId' => $canWorkspace, 'currency' => 'BRL',
    'scale' => 2, 'requiredControls' => ['receivable_outstanding', 'payable_outstanding']]];
// 2026-03-31: C1 (cancelled 02-10) and C3 (cancelled 03-31, day inclusive) are zero;
// C2 and C4 were still open (2000 receivable, 700 payable); C5 is open (50).
$can331 = $t->checkModule('native cancellations are excluded or open exactly by the UTC cancellation day',
    $a, $reportApp, 'GET', $ctlPath($canBase, '2026-03-31'), null, 200,
    static fn(array $v): bool => $v['diagnostics'] === [] && count($v['scopes']) === 1
        && $v['scopes'][0]['controls'] === [['name' => 'receivable_outstanding', 'minor' => '2050'],
            ['name' => 'payable_outstanding', 'minor' => '700']]);
$t->record('comparator matches the hand-calculated totals with native cancellations',
    $comparator->compare($ts331, $canPlan, $ctlSource($ts331, [$ctlRow('BRL', 2, '2050', '700', 'src')]),
        $ctlSource($ts331, $can331['scopes'])) === ['status' => 'matched', 'diagnostics' => []],
    'verified cancellations are not open balances');
$canOff = $comparator->compare($ts331, $canPlan, $ctlSource($ts331, [$ctlRow('BRL', 2, '2051', '700', 'src')]),
    $ctlSource($ts331, $can331['scopes']));
$t->record('a one-minor-unit discrepancy against native cancellation totals is different',
    $canOff['status'] === 'different' && count($canOff['diagnostics']) === 1,
    'only the receivable control differs');
$t->checkModule('before every cancellation all titles are open', $a, $reportApp, 'GET',
    $ctlPath($canBase, '2026-02-01'), null, 200,
    static fn(array $v): bool => $v['scopes'][0]['controls'] === [
        ['name' => 'receivable_outstanding', 'minor' => '3450'], ['name' => 'payable_outstanding', 'minor' => '700']]);
$t->checkModule('after every cancellation only the open title remains', $a, $reportApp, 'GET',
    $ctlPath($canBase, '2026-04-30'), null, 200,
    static fn(array $v): bool => $v['diagnostics'] === [] && $v['scopes'][0]['controls'] === [
        ['name' => 'receivable_outstanding', 'minor' => '50'], ['name' => 'payable_outstanding', 'minor' => '0']]);
$t->checkModule('ageing summary counts the verified cancellations separately', $a, $app, 'GET',
    $canBase . '/ageing-report?direction=receivable&asOf=2026-03-31', null, 200,
    static fn(array $v): bool => $v['currencies'][0]['verifiedCancelledCount'] === 2
        && $v['currencies'][0]['verifiedZeroCount'] === 0 && $v['currencies'][0]['outstandingMinor'] === '2050'
        && $v['currencies'][0]['evidenceUnavailable']['count'] === 0);

// Imported / audit-less cancellation: no evidence, so unverified and never zero.
$c6 = $canTitle('C6', 'receivable', 300);
$cq = $dbo->getQueryBuilder();
$cq->update('lfob_obligations')->set('status', $cq->createNamedParameter('cancelled'))
    ->where($cq->expr()->eq('id', $cq->createNamedParameter($c6, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
    ->executeStatement();
$can331b = $t->checkModule('audit-less cancelled title makes the receivable control unverified',
    $a, $reportApp, 'GET', $ctlPath($canBase, '2026-03-31'), null, 200,
    static fn(array $v): bool => $v['scopes'][0]['controls'] === [['name' => 'payable_outstanding', 'minor' => '700']]
        && $v['diagnostics'] === [['code' => 'unverified_control', 'control' => 'receivable_outstanding',
            'currency' => 'BRL', 'scale' => 2, 'reason' => 'cancelled_without_effective_date', 'count' => 1,
            'obligationIds' => [$c6]]]);
$canMissing = $comparator->compare($ts331, $canPlan, $ctlSource($ts331, [$ctlRow('BRL', 2, '2050', '700', 'src')]),
    $ctlSource($ts331, $can331b['scopes']));
$t->record('missing cancellation evidence makes the comparison unverified',
    $canMissing['status'] === 'unverified' && $canMissing['diagnostics'][0]['code'] === 'missing_control'
        && $canMissing['diagnostics'][0]['control'] === 'receivable_outstanding',
    'the omitted receivable control is reported as missing');

// Duplicate native audit rows are contradictory evidence: unverified.
$c7 = $canTitle('C7', 'receivable', 100);
$canCancel('C7 with later duplicate evidence', $c7, '2026-02-10 12:00:00');
$dupq = $dbo->getQueryBuilder();
$dupq->insert('lfob_audit')->values([
    'space_id' => $dupq->createNamedParameter((int)$canSpace['id'], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
    'obligation_id' => $dupq->createNamedParameter($c7, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
    'actor_uid' => $dupq->createNamedParameter($a), 'action' => $dupq->createNamedParameter('obligation.cancelled'),
    'occurred_at' => $dupq->createNamedParameter(1770000000, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
])->executeStatement();
$t->checkModule('duplicate cancellation evidence is unverified', $a, $reportApp, 'GET',
    $ctlPath($canBase, '2026-03-31'), null, 200,
    static fn(array $v): bool => $v['diagnostics'] === [
        ['code' => 'unverified_control', 'control' => 'receivable_outstanding', 'currency' => 'BRL',
            'scale' => 2, 'reason' => 'cancelled_without_effective_date', 'count' => 1, 'obligationIds' => [$c6, $c7]],
        ['code' => 'unverified_control', 'control' => 'receivable_outstanding', 'currency' => 'BRL',
            'scale' => 2, 'reason' => 'cancelled_without_verified_evidence', 'count' => 1, 'obligationIds' => [$c6, $c7]]]);

// Recurrence generation lifecycle (#176). Synthetic far-future dates keep every occurrence
// "future" for the real clock; the job entry point receives an explicit date so a missed run
// and catch-up can be driven deterministically. Nothing here settles, posts or touches a bank.
$recSpace = $t->check('create isolated recurrence space', $a, 'POST', '/spaces',
    ['name' => 'Synthetic recurrence ' . $token, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$recBase = '/spaces/' . (int)$recSpace['id'];
$recSpaceId = (int)$recSpace['id'];
$obligations = \OC::$server->get(\OCA\LibreFinance\Domain\Obligations\ObligationService::class);
$recSource = static function (string $label, string $date, int $amount = 12345) use ($t, $a, $app, $recBase, $token): int {
    $row = $t->checkModule('recurrence source ' . $label, $a, $app, 'POST', $recBase . '/obligations', [
        'kind' => 'payable', 'description' => 'Synthetic recurring ' . $label, 'amountMinor' => $amount,
        'issuedOn' => $date, 'dueOn' => $date, 'reference' => 'RSRC-' . $label . '-' . $token], 201);
    return (int)$row['id'];
};
$recApprove = static function (string $label, int $sourceId, int $count, int $step, string $policy,
    array $dates, int $amount, string $user, int $status, ?callable $check = null) use ($t, $app, $recBase): array {
    return $t->checkModule($label, $user, $app, 'POST', $recBase . '/obligations/' . $sourceId . '/recurrence-templates',
        ['count' => $count, 'stepMonths' => $step, 'endOfMonth' => $policy,
            'approvedIssuedOn' => $dates, 'approvedAmountMinor' => $amount], $status, $check);
};
$recOccurrences = static function (int $templateId) use ($t, $a, $app, $recBase): array {
    $page = $t->checkModule('list occurrences of template ' . $templateId, $a, $app, 'GET',
        $recBase . '/recurrence-templates/' . $templateId . '/occurrences', null, 200);
    return $page['occurrences'];
};
$recTitles = static function (int $templateId) use ($t, $a, $app, $recBase): array {
    $page = $t->checkModule('list generated titles of template ' . $templateId, $a, $app, 'GET',
        $recBase . '/obligations?search=' . rawurlencode('LF-REC-' . $templateId . '-'), null, 200);
    return $page['obligations'];
};
$recStatuses = static fn(array $occurrences): array => array_map(
    static fn(array $o): string => $o['status'], $occurrences);

// Leap year: 2096 is a leap year, so the clamped February date is the 29th.
$leapSource = $recSource('LEAP', '2095-12-31');
$leapDates = ['2096-01-31', '2096-02-29', '2096-03-31'];
$t->checkModule('stale amount approval is refused', $a, $app, 'POST',
    $recBase . '/obligations/' . $leapSource . '/recurrence-templates',
    ['count' => 3, 'stepMonths' => 1, 'endOfMonth' => 'clamp', 'approvedIssuedOn' => $leapDates,
        'approvedAmountMinor' => 12344], 409, static fn(array $v): bool => ($v['error'] ?? null) === 'preview_changed');
$recApprove('stale date approval is refused', $leapSource, 3, 1, 'clamp',
    ['2096-01-31', '2096-02-28', '2096-03-31'], 12345, $a, 409,
    static fn(array $v): bool => ($v['error'] ?? null) === 'preview_changed');
$recApprove('invalid recurrence is refused before anything is stored', $leapSource, 25, 1, 'clamp',
    $leapDates, 12345, $a, 422, static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_recurrence');
$t->checkModule('nothing is stored by refused approvals', $a, $app, 'GET', $recBase . '/recurrence-templates', null, 200,
    static fn(array $v): bool => ($v['templates'] ?? null) === []);
$leap = $recApprove('approve leap-year schedule', $leapSource, 3, 1, 'clamp', $leapDates, 12345, $a, 201,
    static fn(array $v): bool => ($v['template']['status'] ?? null) === 'active'
        && ($v['template']['paused'] ?? null) === false && ($v['template']['version'] ?? null) === 1
        && ($v['template']['effectiveStart'] ?? null) === '2096-01-31'
        && ($v['template']['counts'] ?? null) === ['pending' => 3, 'created' => 0, 'blocked' => 0, 'cancelled' => 0]
        && !array_key_exists('operationKey', $v['template']) && !array_key_exists('journalId', $v['template']));
$leapId = (int)$leap['template']['id'];
$recApprove('a second live template for the same source is refused', $leapSource, 3, 1, 'clamp',
    $leapDates, 12345, $a, 409, static fn(array $v): bool => ($v['error'] ?? null) === 'recurrence_already_enabled');
$t->record('approval creates no obligation before the job runs', $recTitles($leapId) === [], 'local assertion', []);
$t->checkModule('outsider cannot approve', $b, $app, 'POST',
    $recBase . '/obligations/' . $leapSource . '/recurrence-templates',
    ['count' => 3, 'stepMonths' => 1, 'endOfMonth' => 'clamp', 'approvedIssuedOn' => $leapDates,
        'approvedAmountMinor' => 12345], 404);
$t->checkModule('outsider cannot list templates', $b, $app, 'GET', $recBase . '/recurrence-templates', null, 404);
$t->checkModule('outsider cannot list occurrences', $b, $app, 'GET',
    $recBase . '/recurrence-templates/' . $leapId . '/occurrences', null, 404);
$t->check('grant B viewer on recurrence space', $a, 'POST', $recBase . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('viewer may list templates', $b, $app, 'GET', $recBase . '/recurrence-templates', null, 200);
foreach (['pause', 'resume', 'stop'] as $action) {
    $t->checkModule('viewer cannot ' . $action, $b, $app, 'POST',
        $recBase . '/recurrence-templates/' . $leapId . '/' . $action, [], 403);
}
$t->check('revoke viewer B on recurrence space', $a, 'DELETE', $recBase . '/members/' . $b, null, 200);

$early = $obligations->generateDue('2096-01-30', 50);
$t->record('nothing is generated before the first issue date', $early['processed'] === 0 && $recTitles($leapId) === [],
    'local assertion', $early);
// Missed run: the first execution happens on 2096-02-29, so January AND February are caught up.
$dbo2 = \OC::$server->get(\OCP\IDBConnection::class);
$staleQuery = $dbo2->getQueryBuilder();
$stale = $staleQuery->select('id', 'space_id', 'template_id', 'template_version', 'occurrence_index', 'issued_on', 'due_on')
    ->from('lfob_rec_occurrences')
    ->where($staleQuery->expr()->eq('template_id', $staleQuery->createNamedParameter($leapId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
    ->andWhere($staleQuery->expr()->eq('occurrence_index', $staleQuery->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
    ->executeQuery()->fetchAssociative();
$caughtUp = $obligations->generateDue('2096-02-29', 50);
$t->record('missed run catches up every elapsed occurrence', $caughtUp['processed'] === 2
    && $caughtUp['created'] === 2 && $caughtUp['blocked'] === 0, 'local assertion', $caughtUp);
$titles = $recTitles($leapId);
$t->record('leap-year occurrences are exact standalone obligations', count($titles) === 2
    && array_column($titles, 'due_on') === ['2096-01-31', '2096-02-29']
    && array_column($titles, 'issued_on') === ['2096-01-31', '2096-02-29']
    && array_unique(array_column($titles, 'amount_minor')) === [12345]
    && array_unique(array_column($titles, 'status')) === ['open']
    && array_unique(array_column($titles, 'paid_minor')) === [0]
    && array_column($titles, 'reference') === ['LF-REC-' . $leapId . '-V1-1', 'LF-REC-' . $leapId . '-V1-2']
    && array_unique(array_column($titles, 'linkedInvoiceId')) === [null]
    && array_unique(array_column($titles, 'ledgerPaidMinor')) === [0],
    'local assertion', ['titles' => $titles]);
$t->record('occurrence list shows created and pending', $recStatuses($recOccurrences($leapId)) === ['created', 'created', 'pending'],
    'local assertion', []);
// Repeated job and a worker holding a stale candidate list never duplicate.
$again = $obligations->generateDue('2096-02-29', 50);
$method = new \ReflectionMethod($obligations, 'generateOccurrence');
$staleOutcome = $method->invoke($obligations, $stale);
$t->record('repeated job and stale concurrent worker create no duplicate',
    $again['processed'] === 0 && $staleOutcome === 'skipped' && count($recTitles($leapId)) === 2,
    'local assertion', ['again' => $again, 'stale' => $staleOutcome]);
$duplicateRejected = false;
try {
    $dup = $dbo2->getQueryBuilder();
    $dup->insert('lfob_rec_occurrences')->values([
        'space_id' => $dup->createNamedParameter($recSpaceId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
        'template_id' => $dup->createNamedParameter($leapId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
        'template_version' => $dup->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
        'occurrence_index' => $dup->createNamedParameter(2, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
        'issued_on' => $dup->createNamedParameter('2096-02-29'), 'due_on' => $dup->createNamedParameter('2096-02-29'),
        'status' => $dup->createNamedParameter('pending'), 'attempts' => $dup->createNamedParameter(0, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
        'created_at' => $dup->createNamedParameter(time(), \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
        'updated_at' => $dup->createNamedParameter(time(), \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT),
    ])->executeStatement();
} catch (\OCP\DB\Exception $e) {
    $duplicateRejected = $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION;
}
$t->record('database unique key rejects a duplicate occurrence identity', $duplicateRejected, 'local assertion', []);
// Pause keeps pending dates and creates nothing; resume continues; no existing obligation is touched.
$t->checkModule('pause template', $a, $app, 'POST', $recBase . '/recurrence-templates/' . $leapId . '/pause', [], 200,
    static fn(array $v): bool => ($v['template']['paused'] ?? null) === true && $v['template']['counts']['pending'] === 1);
$paused = $obligations->generateDue('2096-03-31', 50);
$t->record('a paused template generates nothing', $paused['processed'] === 0 && count($recTitles($leapId)) === 2,
    'local assertion', $paused);
$t->checkModule('resume template', $a, $app, 'POST', $recBase . '/recurrence-templates/' . $leapId . '/resume', [], 200,
    static fn(array $v): bool => ($v['template']['paused'] ?? null) === false);
$resumed = $obligations->generateDue('2096-03-31', 50);
$t->record('resumed template generates the remaining date', $resumed['created'] === 1
    && array_column($recTitles($leapId), 'due_on') === ['2096-01-31', '2096-02-29', '2096-03-31'],
    'local assertion', $resumed);

// Nonleap year, bounded batches and a changed template version.
$nonleapSource = $recSource('NONLEAP', '2096-12-31');
$nonleap = $recApprove('approve nonleap-year schedule', $nonleapSource, 3, 1, 'clamp',
    ['2097-01-31', '2097-02-28', '2097-03-31'], 12345, $a, 201);
$nonleapId = (int)$nonleap['template']['id'];
$batch = $obligations->generateDue('2097-03-31', 1);
$t->record('a batch of one creates exactly one obligation in date order', $batch['processed'] === 1
    && $batch['created'] === 1 && array_column($recTitles($nonleapId), 'due_on') === ['2097-01-31'],
    'local assertion', $batch);
$t->checkModule('template progress is durable', $a, $app, 'GET', $recBase . '/recurrence-templates', null, 200,
    static function (array $v) use ($nonleapId): bool {
        foreach ($v['templates'] as $row) {
            if ($row['id'] === $nonleapId) {
                return $row['lastRunAt'] !== null && $row['lastRunCreated'] === 1
                    && $row['counts']['created'] === 1 && $row['counts']['pending'] === 2;
            }
        }
        return false;
    });
$batchRefused = false;
try {
    $obligations->generateDue('2097-03-31', 101);
} catch (\DomainException $e) {
    $batchRefused = $e->getMessage() === 'invalid_batch';
}
$t->record('batch size above the bound is refused', $batchRefused, 'local assertion', []);
$t->checkModule('stale revision approval is refused', $a, $app, 'POST',
    $recBase . '/recurrence-templates/' . $nonleapId . '/revisions',
    ['count' => 2, 'stepMonths' => 2, 'endOfMonth' => 'clamp', 'approvedIssuedOn' => ['2097-02-28', '2097-04-30'],
        'approvedAmountMinor' => 1], 409, static fn(array $v): bool => ($v['error'] ?? null) === 'preview_changed');
$t->checkModule('revise the template to every second month', $a, $app, 'POST',
    $recBase . '/recurrence-templates/' . $nonleapId . '/revisions',
    ['count' => 2, 'stepMonths' => 2, 'endOfMonth' => 'clamp', 'approvedIssuedOn' => ['2097-02-28', '2097-04-30'],
        'approvedAmountMinor' => 12345], 200,
    static fn(array $v): bool => $v['template']['version'] === 2 && $v['template']['counts']['created'] === 1
        && $v['template']['counts']['cancelled'] === 2 && $v['template']['counts']['pending'] === 2);
$afterRevision = $obligations->generateDue('2097-12-31', 50);
$nonleapTitles = $recTitles($nonleapId);
$t->record('only pending occurrences follow the new version; the created title is untouched',
    $afterRevision['created'] === 2 && array_column($nonleapTitles, 'due_on') === ['2097-01-31', '2097-02-28', '2097-04-30']
    && array_column($nonleapTitles, 'reference') === ['LF-REC-' . $nonleapId . '-V1-1',
        'LF-REC-' . $nonleapId . '-V2-1', 'LF-REC-' . $nonleapId . '-V2-2'],
    'local assertion', ['run' => $afterRevision, 'titles' => $nonleapTitles]);

// Cancellation: stop keeps every created obligation and cancels only the pending dates.
$stopSource = $recSource('STOP', '2098-12-31');
$stopTemplate = $recApprove('approve schedule to stop', $stopSource, 3, 1, 'clamp',
    ['2099-01-31', '2099-02-28', '2099-03-31'], 12345, $a, 201);
$stopId = (int)$stopTemplate['template']['id'];
$obligations->generateDue('2099-01-31', 50);
$createdBeforeStop = $recTitles($stopId);
$t->checkModule('stop template', $a, $app, 'POST', $recBase . '/recurrence-templates/' . $stopId . '/stop', [], 200,
    static fn(array $v): bool => $v['template']['status'] === 'stopped' && $v['template']['stopOn'] !== null
        && $v['template']['counts']['created'] === 1 && $v['template']['counts']['cancelled'] === 2
        && $v['template']['counts']['pending'] === 0);
$afterStop = $obligations->generateDue('2099-12-31', 50);
$t->record('a stopped template creates nothing and deletes nothing', $afterStop['processed'] === 0
    && $recTitles($stopId) === $createdBeforeStop && count($createdBeforeStop) === 1, 'local assertion', $afterStop);
$t->checkModule('stopped template is repeatable', $a, $app, 'POST',
    $recBase . '/recurrence-templates/' . $stopId . '/stop', [], 200,
    static fn(array $v): bool => $v['template']['status'] === 'stopped');
foreach (['pause', 'resume'] as $action) {
    $t->checkModule('stopped template cannot ' . $action, $a, $app, 'POST',
        $recBase . '/recurrence-templates/' . $stopId . '/' . $action, [], 409,
        static fn(array $v): bool => ($v['error'] ?? null) === 'recurrence_stopped');
}
$pauseAuditQuery = \OC::$server->get(\OCP\IDBConnection::class)->getQueryBuilder();
$pauseAuditQuery->select($pauseAuditQuery->func()->count('*'))->from('lfob_audit')
    ->where($pauseAuditQuery->expr()->eq('obligation_id', $pauseAuditQuery->createNamedParameter($stopSource, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
    ->andWhere($pauseAuditQuery->expr()->eq('action', $pauseAuditQuery->createNamedParameter('obligation.recurrence_paused')));
$t->record('pausing a stopped template writes no pause audit row',
    (int)$pauseAuditQuery->executeQuery()->fetchOne() === 0, 'local assertion', []);
$jobList = \OC::$server->get(\OCP\BackgroundJob\IJobList::class);
$t->record('approving a template registers the generation job exactly once',
    $jobList->has(\OCA\LibreFinance\BackgroundJob\GenerateRecurringObligationsJob::class, null), 'local assertion', []);

// Repetition rules: frequency, every N, end by date or never, lead days. Far-future dates again.
$recTemplateRow = static function (int $templateId) use ($t, $a, $app, $recBase): array {
    $page = $t->checkModule('list templates for ' . $templateId, $a, $app, 'GET', $recBase . '/recurrence-templates', null, 200);
    return array_values(array_filter($page['templates'], static fn(array $r): bool => (int)$r['id'] === $templateId))[0] ?? [];
};
$weeklySource = $recSource('WEEKLY', '2097-06-10');
$weeklyRule = ['frequency' => 'weekly', 'interval' => 2, 'limitBy' => 'never', 'leadDays' => 3, 'endOfMonth' => 'clamp'];
$weeklyPreview = $t->checkModule('preview a fortnightly open-ended rule', $a, $app, 'GET',
    $recBase . '/obligations/' . $weeklySource . '/recurrence-preview?' . http_build_query($weeklyRule), null, 200,
    static fn(array $v): bool => ($v['rule']['rrule'] ?? null) === 'FREQ=WEEKLY;INTERVAL=2'
        && ($v['complete'] ?? null) === false
        && $v['occurrences'][0]['index'] === 1 && $v['occurrences'][0]['issuedOn'] === '2097-06-24'
        && $v['occurrences'][0]['generateOn'] === '2097-06-21'
        && $v['occurrences'][1]['issuedOn'] === '2097-07-08' && count($v['occurrences']) > 50);
$weekly = $t->checkModule('approve the open-ended rule', $a, $app, 'POST',
    $recBase . '/obligations/' . $weeklySource . '/recurrence-templates', $weeklyRule + [
        'approvedIssuedOn' => array_column($weeklyPreview['occurrences'], 'issuedOn'),
        'approvedAmountMinor' => 12345], 201,
    static fn(array $v): bool => ($v['template']['rule']['limitBy'] ?? null) === 'never'
        && $v['template']['rule']['frequency'] === 'weekly' && $v['template']['rule']['leadDays'] === 3
        && $v['template']['scheduledThrough'] !== null
        && $v['template']['counts']['pending'] === count($weeklyPreview['occurrences']));
$weeklyId = (int)$weekly['template']['id'];
$weeklyEarly = $obligations->generateDue('2097-06-20', 50);
$t->record('lead days: nothing is created before the creation date', $recTitles($weeklyId) === [],
    'local assertion', $weeklyEarly);
$obligations->generateDue('2097-06-21', 50);
$weeklyTitles = $recTitles($weeklyId);
$t->record('lead days: the title is created three days before its issue date', count($weeklyTitles) === 1
    && (string)$weeklyTitles[0]['issued_on'] === '2097-06-24', 'local assertion', $weeklyTitles);
$weeklyBefore = (string)$recTemplateRow($weeklyId)['scheduledThrough'];
$obligations->generateDue('2099-09-01', 1);
$weeklyAfter = $recTemplateRow($weeklyId);
$t->record('an open-ended rule stores the next dates as time goes by',
    (string)$weeklyAfter['scheduledThrough'] > $weeklyBefore && $weeklyAfter['counts']['pending'] > 0,
    'local assertion', ['before' => $weeklyBefore, 'after' => $weeklyAfter['scheduledThrough'] ?? null]);
$weeklyOccurrences = $recOccurrences($weeklyId);
$t->record('stored occurrences keep their index and fortnightly dates',
    $weeklyOccurrences[0]['index'] === 1 && $weeklyOccurrences[1]['issuedOn'] === '2097-07-08'
    && $weeklyOccurrences[1]['generateOn'] === '2097-07-05', 'local assertion', array_slice($weeklyOccurrences, 0, 2));
$t->checkModule('stop the open-ended rule', $a, $app, 'POST', $recBase . '/recurrence-templates/' . $weeklyId . '/stop', [], 200,
    static fn(array $v): bool => $v['template']['status'] === 'stopped' && $v['template']['counts']['pending'] === 0);
$untilSource = $recSource('UNTIL', '2097-09-01');
$t->checkModule('a daily rule until a date lists exactly its dates', $a, $app, 'GET',
    $recBase . '/obligations/' . $untilSource . '/recurrence-preview?' . http_build_query(['frequency' => 'daily',
        'limitBy' => 'until', 'untilOn' => '2097-09-04']), null, 200,
    static fn(array $v): bool => array_column($v['occurrences'], 'issuedOn') === ['2097-09-02', '2097-09-03', '2097-09-04']
        && $v['complete'] === true && $v['rule']['rrule'] === 'FREQ=DAILY;INTERVAL=1;UNTIL=20970904');
$t->checkModule('a count above the legacy 24 is accepted with an explicit rule', $a, $app, 'GET',
    $recBase . '/obligations/' . $untilSource . '/recurrence-preview?' . http_build_query(['frequency' => 'weekly',
        'limitBy' => 'count', 'count' => 30]), null, 200,
    static fn(array $v): bool => count($v['occurrences']) === 30 && $v['complete'] === true);
$t->checkModule('a long count stops at the horizon and continues later', $a, $app, 'GET',
    $recBase . '/obligations/' . $untilSource . '/recurrence-preview?' . http_build_query(['frequency' => 'monthly',
        'limitBy' => 'count', 'count' => 60]), null, 200,
    static fn(array $v): bool => count($v['occurrences']) < 60 && $v['complete'] === false);
$t->checkModule('an unknown frequency is refused', $a, $app, 'GET',
    $recBase . '/obligations/' . $untilSource . '/recurrence-preview?' . http_build_query(['frequency' => 'hourly',
        'limitBy' => 'never']), null, 422, static fn(array $v): bool => ($v['error'] ?? null) === 'invalid_recurrence');
$eomSource = $recSource('EOM', '2097-01-31');
$t->checkModule('a day that does not exist beyond the window is refused at preview (legacy form)', $a, $app, 'GET',
    $recBase . '/obligations/' . $eomSource . '/recurrence-preview?' . http_build_query(['count' => 24,
        'stepMonths' => 7, 'endOfMonth' => 'reject']), null, 422,
    static fn(array $v): bool => ($v['error'] ?? null) === 'recurrence_day_unavailable');
$t->checkModule('generated obligation survives the stop', $a, $app, 'GET',
    $recBase . '/obligations/' . (int)$createdBeforeStop[0]['id'], null, 200,
    static fn(array $v): bool => $v['obligation']['status'] === 'open');
$t->checkModule('unknown template is not found', $a, $app, 'POST',
    $recBase . '/recurrence-templates/99999999/stop', [], 404);

// Revoked access: the occurrence is blocked with a reason, never created, and a later
// authorized resume retries it as the resuming actor.
$revokedSource = $recSource('REVOKED', '2100-12-31');
$t->check('grant B manager on recurrence space', $a, 'POST', $recBase . '/members', ['uid' => $b, 'role' => 'manager'], 200);
$revoked = $recApprove('manager B approves a schedule', $revokedSource, 2, 1, 'clamp',
    ['2101-01-31', '2101-02-28'], 12345, $b, 201);
$revokedId = (int)$revoked['template']['id'];
$t->check('revoke manager B', $a, 'DELETE', $recBase . '/members/' . $b, null, 200);
$blocked = $obligations->generateDue('2101-02-28', 50);
$blockedRows = $recOccurrences($revokedId);
$t->record('revoked approver blocks the occurrences without creating obligations',
    $blocked['blocked'] === 2 && $blocked['created'] === 0 && $recTitles($revokedId) === []
    && $recStatuses($blockedRows) === ['blocked', 'blocked']
    && in_array($blockedRows[0]['blockedReason'], ['space_not_found', 'permission_denied'], true),
    'local assertion', ['run' => $blocked, 'rows' => $blockedRows]);
$t->checkModule('authorized owner resumes and retries blocked dates', $a, $app, 'POST',
    $recBase . '/recurrence-templates/' . $revokedId . '/resume', [], 200,
    static fn(array $v): bool => $v['template']['counts']['pending'] === 2 && $v['template']['counts']['blocked'] === 0
        && $v['template']['updatedBy'] === 'lfmaintestA');
$retried = $obligations->generateDue('2101-02-28', 50);
$t->record('the retry creates each title once', $retried['created'] === 2
    && array_column($recTitles($revokedId), 'due_on') === ['2101-01-31', '2101-02-28'], 'local assertion', $retried);

// A currency or eligibility change after approval blocks instead of creating a wrong title.
$currencySource = $recSource('CURRENCY', '2102-12-31');
$currencyTemplate = $recApprove('approve schedule for a currency change', $currencySource, 1, 1, 'clamp',
    ['2103-01-31'], 12345, $a, 201);
$currencyId = (int)$currencyTemplate['template']['id'];
$cq = $dbo2->getQueryBuilder();
$cq->update('lf_spaces')->set('currency', $cq->createNamedParameter('USD'))
    ->where($cq->expr()->eq('id', $cq->createNamedParameter($recSpaceId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
    ->executeStatement();
$currencyRun = $obligations->generateDue('2103-01-31', 50);
$currencyRows = $recOccurrences($currencyId);
$t->record('a changed workspace currency blocks the occurrence', $currencyRun['blocked'] === 1
    && $currencyRows[0]['status'] === 'blocked' && $currencyRows[0]['blockedReason'] === 'obligation_currency_mismatch'
    && $recTitles($currencyId) === [], 'local assertion', ['run' => $currencyRun, 'rows' => $currencyRows]);
$cq = $dbo2->getQueryBuilder();
$cq->update('lf_spaces')->set('currency', $cq->createNamedParameter('BRL'))
    ->where($cq->expr()->eq('id', $cq->createNamedParameter($recSpaceId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
    ->executeStatement();

// More than 50 templates in one workspace: the oldest live template stays reachable by its
// source obligation, the list is cursor-paged, and the capability is still enforced.
$oldSource = $recSource('OLDEST', '2104-12-31');
$oldTemplate = $recApprove('approve the oldest of many templates', $oldSource, 1, 1, 'clamp',
    ['2105-01-31'], 12345, $a, 201);
$oldTemplateId = (int)$oldTemplate['template']['id'];
$newestSource = 0;
for ($i = 1; $i <= 51; $i++) {
    $newestSource = $recSource('MANY' . $i, '2104-12-31');
    $recApprove('approve template ' . $i . ' of many', $newestSource, 1, 1, 'clamp', ['2105-01-31'], 12345, $a, 201);
}
$firstPage = $t->checkModule('template list is paged', $a, $app, 'GET', $recBase . '/recurrence-templates', null, 200,
    static fn(array $v): bool => count($v['templates']) === 50 && is_int($v['nextBeforeId'] ?? null));
$t->record('the newest page omits the oldest live template',
    !in_array($oldTemplateId, array_column($firstPage['templates'], 'id'), true), 'local assertion', []);
$t->checkModule('the oldest template is found by its source obligation', $a, $app, 'GET',
    $recBase . '/recurrence-templates?sourceObligationId=' . $oldSource, null, 200,
    static fn(array $v): bool => count($v['templates']) === 1 && (int)$v['templates'][0]['id'] === $oldTemplateId
        && $v['templates'][0]['status'] === 'active' && $v['nextBeforeId'] === null);
$t->checkModule('a newer template still resolves by source', $a, $app, 'GET',
    $recBase . '/recurrence-templates?sourceObligationId=' . $newestSource, null, 200,
    static fn(array $v): bool => count($v['templates']) === 1);
$t->checkModule('the oldest template remains manageable', $a, $app, 'POST',
    $recBase . '/recurrence-templates/' . $oldTemplateId . '/stop', [], 200,
    static fn(array $v): bool => $v['template']['status'] === 'stopped');
$t->checkModule('a user without access cannot look up by source', $b, $app, 'GET',
    $recBase . '/recurrence-templates?sourceObligationId=' . $oldSource, null, 404);

// Generation never settles, posts or instructs a bank.
$t->checkModule('generated titles have no settlement', $a, $app, 'GET',
    $recBase . '/obligations/' . (int)$recTitles($leapId)[0]['id'] . '/settlements', null, 200,
    static fn(array $v): bool => ($v['settlements'] ?? null) === []);

// Commercial cancellation (issue #374): the linked obligation is excluded from open
// balances and ageing only when the cancellation is verified; no allocation or
// settlement can reach it; a standalone cancellation keeps its existing behavior.
$cxSpace = $t->check('create commercial cancellation space', $a, 'POST', '/spaces',
    ['name' => 'Synthetic commercial cancellation', 'kind' => 'organization', 'currency' => 'BRL'], 201);
$cxBase = '/spaces/' . (int)$cxSpace['id'];
$cxContact = $t->check('create commercial cancellation contact', $a, 'POST', $cxBase . '/contacts',
    ['name' => 'Synthetic cancellation client', 'kind' => 'both'], 201);
$cxIssue = static function (string $suffix, string $kind, int $minor) use ($t, $a, $cxBase, $cxContact, $token): int {
    $draft = $t->checkModule('create cancellable ' . $suffix, $a, 'librefinance_invoicing', 'POST',
        $cxBase . '/invoices', ['number' => 'OB-CX-' . $suffix . '-' . $token, 'kind' => $kind,
            'contactId' => (int)$cxContact['id'], 'issueOn' => '2026-11-20', 'dueOn' => '2026-12-20',
            'country' => 'GB', 'lines' => [['description' => 'Synthetic line', 'quantity' => 1,
                'unitPriceMinor' => $minor, 'taxRuleId' => null]]], 201);
    $t->checkModule('issue cancellable ' . $suffix, $a, 'librefinance_invoicing', 'POST',
        $cxBase . '/invoices/' . (int)$draft['id'] . '/issue', ['expectedVersion' => 0], 200);
    return (int)$draft['id'];
};
$cxKeep = $cxIssue('KEEP', 'invoice', 2500);
$cxDrop = $cxIssue('DROP', 'invoice', 9000);
$cxBill = $cxIssue('BILL', 'bill', 1100);
// Cancellations are audited at the real current time, so the exclusion checks use a cutoff
// that is never before that moment (the fixed 2026-11-25 cutoff below stays historical).
$cxCutoff = max('2026-12-31', gmdate('Y-m-d'));
$cxAgeing = $cxBase . '/ageing-report/detail?direction=receivable&asOf=' . $cxCutoff . '&currency=BRL&limit=50';
$t->checkModule('ageing lists both open receivables before cancellation', $a, $app, 'GET', $cxAgeing, null, 200,
    static fn(array $v): bool => count($v['items']) === 2
        && array_sum(array_column($v['items'], 'outstandingMinor')) === 11500);
$t->checkModule('operator cancels the unpaid receivable document', $a, 'librefinance_invoicing', 'POST',
    $cxBase . '/invoices/' . $cxDrop . '/cancel', ['expectedVersion' => 1, 'reason' => 'Duplicate order'], 200,
    static fn(array $v): bool => ($v['status'] ?? null) === 'cancelled' && ($v['obligationStatus'] ?? null) === 'cancelled');
$t->checkModule('ageing detail excludes the verified cancelled receivable', $a, $app, 'GET', $cxAgeing, null, 200,
    static fn(array $v): bool => count($v['items']) === 1 && $v['items'][0]['linkedInvoiceId'] === $cxKeep
        && $v['items'][0]['outstandingMinor'] === 2500);
$t->checkModule('ageing summary excludes it from open balances and counts', $a, $app, 'GET',
    $cxBase . '/ageing-report?direction=receivable&asOf=' . $cxCutoff . '&currency=BRL', null, 200,
    static fn(array $v): bool => count($v['currencies']) === 1 && $v['currencies'][0]['obligationCount'] === 1
        && $v['currencies'][0]['outstandingMinor'] === '2500'
        && $v['currencies'][0]['evidenceUnavailable']['count'] === 0);
// A cutoff before the audited cancellation keeps the title outstanding (history is not rewritten).
$t->checkModule('ageing detail before the cancellation date still lists the cancelled receivable', $a, $app, 'GET',
    $cxBase . '/ageing-report/detail?direction=receivable&asOf=2026-11-25&currency=BRL&limit=50', null, 200,
    static fn(array $v): bool => count($v['items']) === 2
        && count(array_filter($v['items'], static fn(array $i): bool =>
            $i['linkedInvoiceId'] === $cxDrop && $i['outstandingMinor'] === 9000 && $i['state'] === 'outstanding')) === 1);
$t->checkModule('ageing summary before the cancellation date keeps the cancelled receivable outstanding', $a, $app, 'GET',
    $cxBase . '/ageing-report?direction=receivable&asOf=2026-11-25&currency=BRL', null, 200,
    static fn(array $v): bool => count($v['currencies']) === 1 && $v['currencies'][0]['obligationCount'] === 2
        && $v['currencies'][0]['outstandingMinor'] === '11500'
        && $v['currencies'][0]['evidenceUnavailable']['count'] === 0);
$t->checkModule('operator cancels the unpaid payable document', $a, 'librefinance_invoicing', 'POST',
    $cxBase . '/invoices/' . $cxBill . '/cancel', ['expectedVersion' => 1, 'reason' => 'Supplier error'], 200);
$t->checkModule('ageing payables exclude the cancelled bill obligation', $a, $app, 'GET',
    $cxBase . '/ageing-report?direction=payable&asOf=' . $cxCutoff . '&currency=BRL', null, 200,
    static fn(array $v): bool => ($v['currencies'] ?? []) === []
        || ($v['currencies'][0]['obligationCount'] === 0 && $v['currencies'][0]['outstandingMinor'] === '0'));
$t->checkModule('cancelled obligations remain visible in the cancelled worklist with their document', $a, $app,
    'GET', $cxBase . '/obligations?status=cancelled', null, 200,
    static fn(array $v): bool => count($v['obligations']) === 2
        && count(array_filter($v['obligations'], static fn(array $row): bool =>
            $row['status'] === 'cancelled' && $row['paid_minor'] === 0 && is_int($row['linkedInvoiceId']))) === 2);
$t->checkModule('open worklist keeps only the uncancelled receivable', $a, $app, 'GET',
    $cxBase . '/obligations?status=open', null, 200,
    static fn(array $v): bool => count($v['obligations']) === 1
        && $v['obligations'][0]['linkedInvoiceId'] === $cxKeep);
$cxDropObligation = 0;
foreach ($t->requestModule($a, $app, 'GET', $cxBase . '/obligations?status=cancelled', null)['body']['obligations'] as $row) {
    if ($row['linkedInvoiceId'] === $cxDrop) {
        $cxDropObligation = (int)$row['id'];
    }
}
$t->checkModule('a cancelled document obligation cannot be settled administratively', $a, $app, 'POST',
    $cxBase . '/obligations/' . $cxDropObligation . '/settlements',
    ['amountMinor' => 9000, 'paidOn' => '2026-11-21', 'operationKey' => 'cx-ob-' . $token . '-01'], 409);
$t->checkModule('a cancelled document obligation cannot be cancelled again through the standalone route', $a, $app,
    'POST', $cxBase . '/obligations/' . $cxDropObligation . '/cancel', [], 409);
$cxStandalone = $t->checkModule('standalone obligation is still cancellable', $a, $app, 'POST', $cxBase . '/obligations',
    ['kind' => 'receivable', 'description' => 'Synthetic standalone', 'reference' => 'CX-SA-' . $token,
        'amountMinor' => 700, 'issuedOn' => '2026-11-20', 'dueOn' => '2026-12-20'], 201);
$t->checkModule('standalone cancellation keeps its unchanged behavior', $a, $app, 'POST',
    $cxBase . '/obligations/' . (int)$cxStandalone['id'] . '/cancel', [], 200,
    static fn(array $v): bool => ($v['status'] ?? null) === 'cancelled');
// A native standalone cancel writes one audit event today (UTC), on or before the cutoff:
// it is a verified cancellation with zero outstanding (#371), not unavailable evidence.
$t->checkModule('a standalone native cancelled title is a verified cancellation with zero outstanding', $a, $app,
    'GET', $cxAgeing, null, 200,
    static fn(array $v): bool => count(array_filter($v['items'], static fn(array $i): bool =>
        $i['id'] === (int)$cxStandalone['id'] && $i['state'] === 'verified_cancelled'
        && $i['outstandingMinor'] === 0 && $i['bucket'] === null && $i['unavailableReason'] === null)) === 1);

// Migration controls: a currency whose only titles are verified cancellations keeps its
// scope with a verifiable zero outstanding (issue #374); other cases are controls.
$cmSpace = $t->check('create cancelled-only control space', $a, 'POST', '/spaces',
    ['name' => 'Synthetic cancelled-only controls', 'kind' => 'organization', 'currency' => 'BRL'], 201);
$cmBase = '/spaces/' . (int)$cmSpace['id'];
$cmContact = $t->check('create cancelled-only control contact', $a, 'POST', $cmBase . '/contacts',
    ['name' => 'Synthetic control client', 'kind' => 'both'], 201);
$cmDraft = $t->checkModule('create control invoice', $a, 'librefinance_invoicing', 'POST', $cmBase . '/invoices',
    ['number' => 'OB-CM-' . $token, 'kind' => 'invoice', 'contactId' => (int)$cmContact['id'],
        'issueOn' => '2026-11-20', 'dueOn' => '2026-12-20', 'country' => 'GB',
        'lines' => [['description' => 'Synthetic line', 'quantity' => 1, 'unitPriceMinor' => 2500, 'taxRuleId' => null]]], 201);
$t->checkModule('issue control invoice', $a, 'librefinance_invoicing', 'POST',
    $cmBase . '/invoices/' . (int)$cmDraft['id'] . '/issue', ['expectedVersion' => 0], 200);
$cmToday = max('2026-12-31', gmdate('Y-m-d'));
$t->checkModule('control totals keep the uncancelled receivable outstanding', $a, $reportApp, 'GET',
    $ctlPath($cmBase, $cmToday), null, 200,
    static fn(array $v): bool => ($brlScope($v)['controls'][0] ?? null) === ['name' => 'receivable_outstanding', 'minor' => '2500']);
$t->checkModule('cancel the only control invoice', $a, 'librefinance_invoicing', 'POST',
    $cmBase . '/invoices/' . (int)$cmDraft['id'] . '/cancel', ['expectedVersion' => 1, 'reason' => 'Control case'], 200);
$t->checkModule('control totals before the cancellation still show the outstanding amount', $a, $reportApp, 'GET',
    $ctlPath($cmBase, '2026-11-25'), null, 200,
    static fn(array $v): bool => ($brlScope($v)['controls'][0] ?? null) === ['name' => 'receivable_outstanding', 'minor' => '2500']);
$t->checkModule('control totals keep a BRL scope with zero after a verified cancellation', $a, $reportApp, 'GET',
    $ctlPath($cmBase, $cmToday), null, 200,
    static fn(array $v): bool => $brlScope($v) !== []
        && ($brlScope($v)['controls'][0] ?? null) === ['name' => 'receivable_outstanding', 'minor' => '0']
        && $v['diagnostics'] === []);

// Several payments at once: each bill is recorded or refused alone (issue #46).
$sev = $t->check('create a space for several payments', $a, 'POST', '/spaces',
    ['name' => 'Synthetic several payments', 'kind' => 'organization', 'currency' => 'BRL'], 201);
$sevBase = '/spaces/' . (int)$sev['id'];
$sevChart = array_column($t->check('read its chart', $a, 'GET', $sevBase . '/accounts', null, 200)['accounts'], 'id', 'code');
$sevBill = static fn(string $name, int $amount, string $in = ''): int => (int)$t->checkModule('open bill ' . $name, $a, $app, 'POST',
    ($in ?: $sevBase) . '/obligations', ['kind' => 'payable', 'description' => 'Synthetic ' . $name, 'amountMinor' => $amount,
        'issuedOn' => '2026-11-01', 'dueOn' => '2026-12-10'], 201)['id'];
$sevFull = $sevBill('full', 5000);
$sevPart = $sevBill('part', 9000);
$sevOver = $sevBill('over', 1000);
$sevForeign = $sevBill('of another space', 3000, $base);
$sevVendor = $t->check('create a supplier', $a, 'POST', $sevBase . '/contacts', ['name' => 'Synthetic several vendor', 'kind' => 'vendor'], 201);
$sevDoc = $t->checkModule('create a purchase document', $a, 'librefinance_invoicing', 'POST', $sevBase . '/invoices',
    ['number' => 'SEV-' . $token, 'kind' => 'bill', 'contactId' => (int)$sevVendor['id'], 'issueOn' => '2026-11-01', 'dueOn' => '2026-12-10',
        'country' => 'BR', 'lines' => [['description' => 'Synthetic line', 'quantity' => 1, 'unitPriceMinor' => 2500]]], 201);
$t->checkModule('issue it', $a, 'librefinance_invoicing', 'POST', $sevBase . '/invoices/' . (int)$sevDoc['id'] . '/issue', [], 200);
$sevLinked = (int)$t->checkModule('read its payable', $a, 'librefinance_invoicing', 'GET', $sevBase . '/invoices/' . (int)$sevDoc['id'], null, 200)['obligationId'];
$sevRow = static fn(int $bill, int $amount, string $key = ''): array => ['obligationId' => $bill, 'amountMinor' => $amount,
    'counterAccountId' => (int)$sevChart['5000'], 'operationKey' => 'several:' . $token . ':' . ($key ?: $bill)];
$sevBody = static fn(array $rows, array $changes = []): array => $changes + ['bankAccountId' => (int)$sevChart['1000'],
    'paidOn' => '2026-12-05', 'payments' => $rows];
$sevPath = $sevBase . '/obligations/cash-payments';
$sevJournals = static fn(): int => count($t->check('count entries', $a, 'GET', $sevBase . '/journals', null, 200)['journals']);
$sevError = static fn(string $code): callable => static fn(array $v): bool => ($v['error'] ?? null) === $code;
$t->checkModule('a stranger cannot record payments', $b, $app, 'POST', $sevPath, $sevBody([$sevRow($sevFull, 5000)]), 404);
$t->check('let B read', $a, 'POST', $sevBase . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->checkModule('a reader cannot record payments', $b, $app, 'POST', $sevPath, $sevBody([$sevRow($sevFull, 5000)]), 403);
$t->checkModule('an empty list is refused', $a, $app, 'POST', $sevPath, $sevBody([]), 422, $sevError('invalid_payment_list'));
$t->checkModule('a bill twice is refused', $a, $app, 'POST', $sevPath,
    $sevBody([$sevRow($sevFull, 2500), $sevRow($sevFull, 2500, 'again')]), 422, $sevError('invalid_payment_list'));
$t->checkModule('an invalid date is refused', $a, $app, 'POST', $sevPath,
    $sevBody([$sevRow($sevFull, 5000)], ['paidOn' => '2026-02-30']), 422, $sevError('invalid_date'));
$t->checkModule('an account that is not a bank is refused', $a, $app, 'POST', $sevPath,
    $sevBody([$sevRow($sevFull, 5000)], ['bankAccountId' => (int)$sevChart['5000']]), 404, $sevError('bank_account_not_found'));
$t->record('refused lists record nothing', $sevJournals() === 0, 'no entry');
$sevRows = [$sevRow($sevFull, 5000), $sevRow($sevOver, 1001), $sevRow($sevForeign, 3000), $sevRow($sevLinked, 2500), $sevRow($sevPart, 4000)];
$sevFirst = $t->checkModule('good bills are recorded and the others say why not', $a, $app, 'POST', $sevPath, $sevBody($sevRows), 200,
    static fn(array $v): bool => $v['recorded'] === 3 && $v['refused'] === 2
        && array_column($v['results'], 'obligationId') === array_column($sevRows, 'obligationId')
        && array_column($v['results'], 'error') === [null, 'amount_exceeds_balance', 'obligation_not_found', null, null]
        && array_column($v['results'], 'replayed') === [false, false, false, false, false]);
$sevState = static fn(int $bill): array => array_intersect_key($t->checkModule('read the bill', $a, $app, 'GET',
    $sevBase . '/obligations/' . $bill, null, 200)['obligation'], ['status' => 1, 'paid_minor' => 1]);
$sevExpected = [['paid_minor' => 5000, 'status' => 'settled'], ['paid_minor' => 0, 'status' => 'open'],
    ['paid_minor' => 2500, 'status' => 'settled'], ['paid_minor' => 4000, 'status' => 'partial']];
$sevStates = static fn(): array => array_map(static function (int $bill) use ($sevState): array {
    $state = $sevState($bill);
    ksort($state);
    return $state;
}, [$sevFull, $sevOver, $sevLinked, $sevPart]);
$sevFound = $sevStates();
$t->record('each bill shows exactly its own payment', $sevFound == $sevExpected, json_encode($sevFound));
$t->record('one entry per recorded bill', $sevJournals() === 3, 'three entries');
$t->checkModule('the bill of another space stays open', $a, $app, 'GET', $base . '/obligations/' . $sevForeign, null, 200,
    static fn(array $v): bool => $v['obligation']['paid_minor'] === 0);
$sevAgain = $sevRows;
$sevAgain[1] = $sevRow($sevOver, 1000, 'corrected');
$t->checkModule('sending again records only what was missing', $a, $app, 'POST', $sevPath, $sevBody($sevAgain), 200,
    static fn(array $v): bool => $v['recorded'] === 4 && $v['refused'] === 1
        && array_column($v['results'], 'replayed') === [true, false, false, true, true]
        && $v['results'][0]['journalId'] === $sevFirst['results'][0]['journalId']);
$t->record('no payment was repeated', $sevJournals() === 4, 'four entries');
$sevBalances = array_column($t->check('read balances', $a, 'GET', $sevBase . '/accounts', null, 200)['accounts'], 'balance_minor', 'code');
$t->record('the bank lost exactly what was paid', $sevBalances['1000'] === -12500 && $sevBalances['5000'] === 12500, json_encode($sevBalances));
$sevYear = $t->check('define a fiscal year', $a, 'POST', $sevBase . '/fiscal-years',
    ['key' => 'sev-2026', 'label' => 'Synthetic 2026', 'startsOn' => '2026-01-01', 'endsOn' => '2026-12-31'], 201)['year'];
$sevYear = $t->check('with one period', $a, 'POST', $sevBase . '/fiscal-years/' . $sevYear['id'] . '/periods',
    ['key' => 'sev-p', 'label' => 'Synthetic 2026', 'startsOn' => '2026-01-01', 'endsOn' => '2026-12-31', 'expectedRevision' => $sevYear['revision']], 201)['year'];
$sevYear = $t->check('ready', $a, 'POST', $sevBase . '/fiscal-years/' . $sevYear['id'] . '/prepare', ['expectedRevision' => $sevYear['revision']], 200)['year'];
$t->check('close the period', $a, 'POST', $sevBase . '/fiscal-periods/' . $sevYear['periods'][0]['id'] . '/close',
    ['expectedRevision' => $sevYear['periods'][0]['revision'], 'reason' => 'Synthetic close'], 200);
$t->checkModule('a closed period refuses new payments and still answers for the recorded ones', $a, $app, 'POST', $sevPath,
    $sevBody([$sevRow($sevFull, 5000), $sevRow($sevPart, 100, 'late')]), 200,
    static fn(array $v): bool => array_column($v['results'], 'error') === [null, 'fiscal_period_closed'] && $v['results'][0]['replayed'] === true);
$t->record('the closed period did not change', $sevJournals() === 4, 'four entries');

$t->finish();
