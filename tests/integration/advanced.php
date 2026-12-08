<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

require_once __DIR__ . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;
use OCA\LibreFinance\Domain\Currency\RateQuote;
use OCA\LibreFinance\Service\FiscalPeriodService;
use OCA\LibreFinance\Service\JournalClaimService;
use OCA\LibreFinance\Service\LedgerService;
use OCA\LibreFinance\Service\WriteService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;

$t = new TestHarness();
// Bootstrap the installed server for the in-process typed journal fixtures below.
require_once dirname(__DIR__, 4) . '/lib/base.php';
\OC_App::loadApp('librefinance');
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$gid = 'lf_synth_finance_group';
$today = (new DateTimeImmutable('today'))->format('Y-m-d');
$tag = bin2hex(random_bytes(8));
$space = $t->check('create collective space', $a, 'POST', '/spaces',
    ['name' => 'Synthetic group finance ' . $tag, 'kind' => 'collective', 'currency' => 'BRL'],
    201, static fn(array $v): bool => is_int($v['id'] ?? null));
$id = (int)$space['id'];
$path = '/spaces/' . $id;
$t->check('B denied unshared collective', $b, 'GET', $path . '/accounts', null, 404,
    static fn(array $v): bool => ($v['error'] ?? null) === 'space_not_found');
$t->check('A grants viewer to Nextcloud group', $a, 'POST', $path . '/groups',
    ['gid' => $gid, 'role' => 'viewer'], 200);
$t->check('member of group B can read accounts', $b, 'GET', $path . '/accounts', null, 200,
    static fn(array $v): bool => count($v['accounts'] ?? []) === 4);
$t->check('member of group B denied writing as viewer', $b, 'POST', $path . '/journals',
    ['debitId' => 1, 'creditId' => 3, 'amountMinor' => 500, 'date' => $today,
     'memo' => 'Unauthorized synthetic entry', 'externalKey' => 'php:' . $tag . ':group-denied'],
    403, static fn(array $v): bool => ($v['error'] ?? null) === 'permission_denied');
$t->check('A revokes group', $a, 'DELETE', $path . '/groups/' . $gid, null, 200);
$t->check('B denied after group revocation', $b, 'GET', $path . '/accounts', null, 404,
    static fn(array $v): bool => ($v['error'] ?? null) === 'space_not_found');
$accounts = $t->check('owner accounts before concurrency', $a, 'GET', $path . '/accounts', null, 200);
$accountByCode = [];
foreach ($accounts['accounts'] as $account) {
    $accountByCode[$account['code']] = (int)$account['id'];
}
$payload = [
    'debitId' => $accountByCode['1000'], 'creditId' => $accountByCode['4000'],
    'amountMinor' => 33333, 'date' => $today, 'memo' => 'Parallel synthetic entry ' . $tag,
    'externalKey' => 'php:' . $tag . ':parallel',
];
$req = ['user' => $a, 'method' => 'POST', 'path' => $path . '/journals', 'data' => $payload];
[$one, $two] = $t->parallel($req, $req);
// On SQLite a transaction cannot always promote an outdated reader snapshot
// to writer while another writer commits. The endpoint may explicitly signal
// a transient 409, but retrying the SAME idempotency key must return the
// already committed entry, never a second posting.
foreach ([$one, $two] as $index => $result) {
    if ($result['code'] !== 409) {
        continue;
    }
    $t->record('transient account conflict has a retryable error contract',
        ($result['body']['error'] ?? null) === 'account_reference_busy',
        'HTTP 409', $result['body']);
    $retry = $t->request($a, 'POST', $path . '/journals', $payload);
    $t->record('retry after concurrent lock returns existing journal',
        $retry['code'] === 201 && ($retry['body']['replayed'] ?? null) === true,
        'HTTP ' . $retry['code'], $retry['body']);
    if ($index === 0) {
        $one = $retry;
    } else {
        $two = $retry;
    }
}
$statuses = [$one['code'], $two['code']];
sort($statuses);
$replayed = [$one['body']['replayed'] ?? null, $two['body']['replayed'] ?? null];
$t->record('two identical concurrent requests post only once',
    $statuses === [201, 201]
        && in_array(true, $replayed, true) && in_array(false, $replayed, true)
        && ($one['body']['id'] ?? null) === ($two['body']['id'] ?? null),
    'codes ' . implode(',', $statuses), ['one' => $one, 'two' => $two]);
$t->check('one posting balance after concurrent requests', $a, 'GET', $path . '/accounts',
    null, 200, static function (array $v): bool {
        $balances = [];
        foreach ($v['accounts'] ?? [] as $account) {
            $balances[$account['code']] = (int)$account['balance_minor'];
        }
        return ($balances['1000'] ?? null) === 33333 && ($balances['4000'] ?? null) === -33333;
    });
$t->check('single journal from race', $a, 'GET', $path . '/journals', null, 200,
    static fn(array $v): bool => count($v['journals'] ?? []) === 1
        && count($v['journals'][0]['postings'] ?? []) === 2);
$key = 'php:' . $tag . ':conflict';
$req1 = ['user' => $a, 'method' => 'POST', 'path' => $path . '/journals',
    'data' => array_replace($payload, ['externalKey' => $key, 'amountMinor' => 111])];
$req2 = ['user' => $a, 'method' => 'POST', 'path' => $path . '/journals',
    'data' => array_replace($payload, ['externalKey' => $key, 'amountMinor' => 222])];
[$one, $two] = $t->parallel($req1, $req2);
$statuses = [$one['code'], $two['code']];
sort($statuses);
$t->record('concurrent conflicting keys return 201 and 409', $statuses === [201, 409],
    'codes ' . implode(',', $statuses), ['one' => $one, 'two' => $two]);
$t->check('conflicting race produces exactly two journals', $a, 'GET',
    $path . '/journals', null, 200, static fn(array $v): bool => count($v['journals'] ?? []) === 2);
for ($iteration = 1; $iteration <= 5; ++$iteration) {
    // Stress the race where two different requests claim the same unique key.
    $raceKey = 'php:' . $tag . ':stress-' . $iteration;
    $raceA = ['user' => $a, 'method' => 'POST', 'path' => $path . '/journals',
        'data' => array_replace($payload, ['externalKey' => $raceKey, 'amountMinor' => 100 + $iteration])];
    $raceB = ['user' => $a, 'method' => 'POST', 'path' => $path . '/journals',
        'data' => array_replace($payload, ['externalKey' => $raceKey, 'amountMinor' => 200 + $iteration])];
    [$responseA, $responseB] = $t->parallel($raceA, $raceB);
    $codes = [$responseA['code'], $responseB['code']];
    sort($codes);
    $t->record('different payload race #' . $iteration . ' returns 201+409',
        $codes === [201, 409], 'codes ' . implode(',', $codes),
        ['one' => $responseA, 'two' => $responseB]);
}
$other = $t->check('B creates independent own space', $b, 'POST', '/spaces',
    ['name' => 'Synthetic independent ' . $tag, 'kind' => 'personal', 'currency' => 'BRL'], 201);
$t->check('A denied B space', $a, 'GET', '/spaces/' . $other['id'] . '/accounts', null, 404,
    static fn(array $v): bool => ($v['error'] ?? null) === 'space_not_found');

// ---------------------------------------------------------------------------
// Typed multi-line journal fixtures and cases (synthetic, reusable).
// Fixtures: units BRL(2), JPY(0), KWD(3); quotes JPY/BRL 0.0345 and KWD/BRL
// 15.80 effective 2026-01-10; balanced JPY receipt (5000 JPY = +17250/-17250)
// and KWD transfer with fee (19500 + 252 - 19505 - 247 = 0).
// ---------------------------------------------------------------------------
$fixtures = [
    'units' => ['BRL' => 2, 'JPY' => 0, 'KWD' => 3],
    'quotes' => [
        'JPY' => ['JPY', 'BRL', '0.0345', '2026-01-10', 'synthetic-jpy-' . $tag],
        'KWD' => ['KWD', 'BRL', '15.80', '2026-01-10', 'synthetic-kwd-' . $tag],
    ],
];
$db = \OC::$server->get(IDBConnection::class);
$writer = \OC::$server->get(WriteService::class);
$ledger = \OC::$server->get(LedgerService::class);
$users = \OC::$server->get(IUserManager::class);
$session = \OC::$server->get(IUserSession::class);
$session->setUser($users->get($a));

$newSpace = static function (string $label) use ($t, $a, $tag): int {
    $s = $t->check('create typed journal workspace ' . $label, $a, 'POST', '/spaces',
        ['name' => 'Synthetic typed journals ' . $label . ' ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
    return (int)$s['id'];
};
$codes = static function (int $space) use ($t, $a): array {
    $r = $t->check('typed workspace accounts ' . $space, $a, 'GET', '/spaces/' . $space . '/accounts', null, 200);
    return array_map('intval', array_column($r['accounts'], 'id', 'code'));
};
$mkAccount = static function (int $space, string $code, string $currency) use ($writer, $db): int {
    $writer->insert('lf_accounts', ['space_id' => $space, 'code' => $code, 'name' => 'Synthetic ' . $currency . ' account',
        'class' => 'asset', 'currency' => $currency, 'is_bank' => 0, 'active' => 1]);
    return (int)$db->lastInsertId('*PREFIX*lf_accounts');
};
$mkQuote = static function (int $space, array $q, ?string $effectiveOn = null) use ($writer, $db, $a): int {
    $quote = new RateQuote($space, $q[0], $q[1], $q[2], $effectiveOn ?? $q[3], 'manual', $q[4]);
    $writer->insert('lf_fx_rates', [
        'space_id' => $space, 'metadata_version' => 1, 'source_currency' => $quote->sourceCurrency,
        'target_currency' => $quote->targetCurrency, 'source_precision' => $quote->sourcePrecision,
        'target_precision' => $quote->targetPrecision, 'rate' => $quote->rate, 'effective_on' => $quote->effectiveOn,
        'source_type' => 'manual', 'source_ref' => $q[4], 'fingerprint' => $quote->fingerprint(),
        'created_by' => $a, 'created_at' => time(),
    ]);
    return (int)$db->lastInsertId('*PREFIX*lf_fx_rates');
};
$sql = static function (string $table, string $expr, array $where) use ($db): int {
    $q = $db->getQueryBuilder();
    $q->selectAlias($q->createFunction($expr), 'v')->from($table);
    foreach ($where as $column => $value) {
        $q->andWhere($q->expr()->eq($column, $q->createNamedParameter($value,
            is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR)));
    }
    return (int)($q->executeQuery()->fetchOne() ?: 0);
};
$postingsOf = static function (int $journalId) use ($db): array {
    $q = $db->getQueryBuilder();
    $q->select('*')->from('lf_postings')
        ->where($q->expr()->eq('journal_id', $q->createNamedParameter($journalId, IQueryBuilder::PARAM_INT)))
        ->orderBy('id', 'ASC');
    return $q->executeQuery()->fetchAllAssociative();
};
$denies = static function (callable $fn, string $code): bool {
    try {
        $fn();
        return false;
    } catch (DomainException $e) {
        return $e->getMessage() === $code;
    }
};

$typed = $newSpace('main');
$foreign = $newSpace('foreign quote');
$acc = $codes($typed);
$jpy = $mkAccount($typed, 'JPY-' . strtoupper($tag), 'JPY');
$kwd = $mkAccount($typed, 'KWD-' . strtoupper($tag), 'KWD');
$jpyQuote = $mkQuote($typed, $fixtures['quotes']['JPY']);
$kwdQuote = $mkQuote($typed, $fixtures['quotes']['KWD']);
$foreignQuote = $mkQuote($foreign, $fixtures['quotes']['JPY']);
$futureQuote = $mkQuote($typed, ['JPY', 'BRL', '0.0346', '2999-01-01', 'synthetic-future-' . $tag]);
$cash = $acc['1000'];
$income = $acc['4000'];
$expense = $acc['5000'];
$journalCount = static fn(int $space): int => $sql('lf_journals', 'COUNT(*)', ['space_id' => $space]);
$postingCount = static fn(int $space): int => $sql('lf_postings', 'COUNT(*)', ['space_id' => $space]);
$identity = static fn(int $account, int $minor): array => ['accountId' => $account, 'functionalMinor' => $minor, 'kind' => 'conversion'];

// Legacy two-leg compatibility through the thin adapter.
$legacy = $ledger->createJournal($typed, $cash, $income, 1234, $today, 'Synthetic legacy leg pair', 'typed:' . $tag . ':legacy');
$t->record('legacy two-leg request still posts and replays', $legacy['replayed'] === false
    && $ledger->createJournal($typed, $cash, $income, 1234, $today, 'Synthetic legacy leg pair', 'typed:' . $tag . ':legacy')['replayed'] === true,
    'adapter keeps replay contract', $legacy);
$rows = $postingsOf((int)$legacy['id']);
$t->record('legacy request stores identity functional/original facts',
    count($rows) === 2 && (int)$rows[0]['amount_minor'] === 1234 && (int)$rows[0]['original_minor'] === 1234
        && $rows[0]['original_currency'] === 'BRL' && $rows[0]['fx_rate_id'] === null && (int)$rows[1]['amount_minor'] === -1234,
    'two signed identity postings without a quote', $rows);
$t->check('legacy posting v1 read shape unchanged', $a, 'GET', '/spaces/' . $typed . '/journals', null, 200,
    static fn(array $v): bool => count($v['journals'][0]['postings']) === 2
        && array_keys($v['journals'][0]['postings'][0]) === ['accountId', 'amountMinor']);
$t->record('legacy adapter still rejects a foreign-unit account', $denies(static fn() => $ledger->createJournal(
    $typed, $jpy, $income, 100, $today, 'Foreign account via legacy path', 'typed:' . $tag . ':legacy-foreign'), 'account_not_found'),
    'account_not_found');

// Exact mixed original units: JPY receipt and KWD transfer with explicit fee and valuation leg.
$receipt = [
    ['accountId' => $jpy, 'functionalMinor' => 17250, 'kind' => 'conversion', 'originalCurrency' => 'JPY',
        'originalScale' => 0, 'originalMinor' => 5000, 'rateId' => $jpyQuote],
    $identity($income, -17250),
];
$posted = $ledger->postJournal($typed, $today, 'Synthetic JPY receipt', 'typed:' . $tag . ':jpy', $receipt);
$rows = $postingsOf((int)$posted['id']);
$t->record('JPY receipt stores exact original and functional facts and snapshot',
    $posted['replayed'] === false && count($rows) === 2
        && (int)$rows[0]['amount_minor'] === 17250 && (int)$rows[0]['original_minor'] === 5000
        && $rows[0]['original_currency'] === 'JPY' && (int)$rows[0]['original_scale'] === 0
        && (int)$rows[0]['fx_rate_id'] === $jpyQuote && $rows[0]['fx_rate'] === '0.0345'
        && (int)$rows[0]['fx_source_scale'] === 0 && (int)$rows[0]['fx_target_scale'] === 2
        && $rows[0]['fx_effective_on'] === '2026-01-10' && (int)$rows[0]['policy_version'] === LedgerService::POLICY_VERSION
        && (int)$rows[1]['amount_minor'] === -17250 && $rows[1]['fx_rate_id'] === null,
    'JPY 5000 booked as BRL 17250 minor', $rows);
$transfer = [
    $identity($cash, 19500), $identity($expense, 252),
    ['accountId' => $kwd, 'functionalMinor' => -19505, 'kind' => 'conversion', 'originalCurrency' => 'KWD',
        'originalScale' => 3, 'originalMinor' => -12345, 'rateId' => $kwdQuote],
    ['accountId' => $income, 'functionalMinor' => -247, 'kind' => 'functional_only',
        'reason' => 'realized difference', 'evidence' => 'synthetic-settlement-1'],
];
$mixed = $ledger->postJournal($typed, $today, 'Synthetic KWD transfer with fee', 'typed:' . $tag . ':kwd', $transfer);
$rows = $postingsOf((int)$mixed['id']);
$t->record('KWD transfer persists scale 3 original and functional-only legs',
    count($rows) === 4 && (int)$rows[2]['original_minor'] === -12345 && (int)$rows[2]['original_scale'] === 3
        && $rows[3]['leg_kind'] === 'functional_only' && $rows[3]['original_minor'] === null
        && $rows[3]['leg_reason'] === 'realized difference' && $rows[3]['leg_evidence'] === 'synthetic-settlement-1',
    'four typed postings', $rows);
// Independent reconciliation by direct SQL, not through the validator.
$t->record('functional sums reconcile per journal and per workspace',
    $sql('lf_postings', 'SUM(amount_minor)', ['journal_id' => (int)$posted['id']]) === 0
    && $sql('lf_postings', 'SUM(amount_minor)', ['journal_id' => (int)$mixed['id']]) === 0
    && $sql('lf_postings', 'SUM(amount_minor)', ['space_id' => $typed]) === 0,
    'every journal and the workspace sum to exactly zero');
$t->record('original units are grouped by currency, never summed across units',
    $sql('lf_postings', 'SUM(original_minor)', ['space_id' => $typed, 'original_currency' => 'JPY']) === 5000
    && $sql('lf_postings', 'SUM(original_minor)', ['space_id' => $typed, 'original_currency' => 'KWD']) === -12345,
    'JPY 5000 and KWD -12345 minor');
$balanceOf = static function (int $accountId) use ($ledger, $typed): array {
    foreach ($ledger->accounts($typed) as $row) {
        if ((int)$row['id'] === $accountId) {
            return $row;
        }
    }
    return [];
};
$jpyRow = $balanceOf($jpy);
$kwdRow = $balanceOf($kwd);
$t->record('legacy account balance stays in the account unit; functional balance is separate',
    $jpyRow['currency'] === 'JPY' && (int)$jpyRow['balance_minor'] === 5000 && (int)$jpyRow['functional_balance_minor'] === 17250
    && $kwdRow['currency'] === 'KWD' && (int)$kwdRow['balance_minor'] === -12345
    && (int)$kwdRow['functional_balance_minor'] === -19505
    && (int)$balanceOf($income)['balance_minor'] === (int)$balanceOf($income)['functional_balance_minor'],
    'JPY 5000 / BRL 17250; KWD -12345 / BRL -19505', [$jpyRow, $kwdRow]);
$t->check('typed fields are additive in the journal read', $a, 'GET', '/spaces/' . $typed . '/journals', null, 200,
    static function (array $v) use ($posted, $jpyQuote): bool {
        foreach ($v['journals'] as $journal) {
            if ((int)$journal['id'] === (int)$posted['id']) {
                foreach ($journal['postings'] as $p) {
                    if (($p['originalCurrency'] ?? null) === 'JPY') {
                        return ($p['originalMinor'] ?? null) === 5000 && ($p['fxRateId'] ?? null) === $jpyQuote
                            && $p['amountMinor'] === 17250;
                    }
                }
                return false;
            }
        }
        return false;
    });

// Replay, changed intent and order-insensitivity.
$t->record('same typed request replays the same journal', ($again = $ledger->postJournal($typed, $today,
    'Synthetic JPY receipt', 'typed:' . $tag . ':jpy', array_reverse($receipt)))['replayed'] === true
    && $again['id'] === $posted['id'], 'replayed');
$changed = $receipt;
$changed[0]['originalMinor'] = 5001;
$t->record('changed original amount on the same key is a conflict', $denies(static fn() => $ledger->postJournal(
    $typed, $today, 'Synthetic JPY receipt', 'typed:' . $tag . ':jpy', $changed), 'idempotency_conflict'),
    'idempotency_conflict');
$t->record('changed quote on the same key is a conflict', $denies(static fn() => $ledger->postJournal(
    $typed, $today, 'Synthetic JPY receipt', 'typed:' . $tag . ':jpy',
    [array_replace($receipt[0], ['rateId' => $kwdQuote]), $receipt[1]]), 'idempotency_conflict'), 'idempotency_conflict');

// Rejections leave no journal, posting, audit or custom write.
$journalsBefore = $journalCount($typed);
$postingsBefore = $postingCount($typed);
$auditBefore = $sql('lf_audit', 'COUNT(*)', ['space_id' => $typed]);
$reject = static fn(string $label, array $legs, string $code, ?string $date = null) => $t->record($label,
    $denies(static fn() => $ledger->postJournal($typed, $date ?? $today, 'Synthetic rejected', 'typed:' . $tag . ':' . md5($label), $legs), $code),
    $code);
$reject('unbalanced journal is rejected', [$identity($cash, 100), $identity($income, -99)], 'unbalanced_journal');
$reject('single leg is rejected', [$identity($cash, 100)], 'invalid_journal_legs');
$reject('amount beyond the bound is rejected', [$identity($cash, 9000000000001), $identity($income, -9000000000001)],
    'currency_amount_overflow');
$reject('foreign unit without a quote is rejected', [array_diff_key($receipt[0], ['rateId' => 1]), $receipt[1]], 'missing_rate_quote');
$reject('wrong pair quote is rejected', [array_replace($receipt[0], ['rateId' => $kwdQuote]), $receipt[1]], 'rate_pair_mismatch');
$reject('future quote for the accounting date is rejected', [array_replace($receipt[0], ['rateId' => $futureQuote]), $receipt[1]],
    'future_rate_quote');
$reject('quote effective after an earlier accounting date is rejected', $receipt, 'future_rate_quote', '2025-12-31');
$reject('quote from another workspace is rejected', [array_replace($receipt[0], ['rateId' => $foreignQuote]), $receipt[1]],
    'exchange_rate_not_found');
$reject('wrong original unit for the account is rejected',
    [array_replace($receipt[0], ['originalCurrency' => 'KWD', 'originalScale' => 3]), $receipt[1]], 'account_currency_mismatch');
$reject('account of another workspace is rejected', [$identity($cash, 100), $identity($mkAccount($foreign, 'ALT-' . strtoupper($tag), 'BRL'), -100)],
    'account_not_found');
$reject('date containing a NUL byte is rejected as invalid_date', [$identity($cash, 100), $identity($income, -100)],
    'invalid_date', "2026-01-01\0");
$t->record('rejections wrote no journal, posting or audit row',
    $journalCount($typed) === $journalsBefore && $postingCount($typed) === $postingsBefore
        && $sql('lf_audit', 'COUNT(*)', ['space_id' => $typed]) === $auditBefore,
    'journals, postings and audit unchanged');

// Viewer cannot use the boundary.
$t->check('grant viewer on typed workspace', $a, 'POST', '/spaces/' . $typed . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$session->setUser($users->get($b));
$t->record('viewer is denied the typed boundary on the server', $denies(static fn() => $ledger->postJournal(
    $typed, $today, 'Viewer attempt', 'typed:' . $tag . ':viewer', [$identity($cash, 1), $identity($income, -1)]),
    'permission_denied'), 'permission_denied');
$session->setUser($users->get($a));

// Concurrent account deletion vs posting: never both a deleted account and its posting.
$raceAccount = $t->check('create account raced by posting and deletion', $a, 'POST', '/spaces/' . $typed . '/accounts',
    ['code' => 'RACE-' . strtoupper($tag), 'name' => 'Race account', 'class' => 'asset', 'isBank' => true], 201);
$raceId = (int)$raceAccount['id'];
for ($round = 0; $round < 3; ++$round) {
    $accountId = $round === 0 ? $raceId : (int)$t->check('create account for race round ' . $round, $a, 'POST',
        '/spaces/' . $typed . '/accounts', ['code' => 'RACE' . $round . '-' . strtoupper($tag), 'name' => 'Race account',
            'class' => 'asset', 'isBank' => true], 201)['id'];
    // A lock conflict on both sides changes nothing, so the same race is retried;
    // any other outcome must be a valid winner.
    for ($attempt = 0; $attempt < 3; ++$attempt) {
        $raceAuditBefore = $sql('lf_audit', 'COUNT(*)', ['space_id' => $typed]);
        [$post, $delete] = $t->parallel(
            ['user' => $a, 'method' => 'POST', 'path' => '/spaces/' . $typed . '/journals', 'data' => [
                'debitId' => $accountId, 'creditId' => $income, 'amountMinor' => 77, 'date' => $today,
                'memo' => 'Race posting', 'externalKey' => 'typed:' . $tag . ':race:' . $round . ':' . $attempt]],
            ['user' => $a, 'method' => 'DELETE', 'path' => '/spaces/' . $typed . '/accounts/' . $accountId, 'data' => null],
        );
        // Only the documented transient lock error on both sides is retried; any other
        // response (including idempotency_conflict) ends the loop and fails the round below.
        $postBusy = $post['code'] === 409 && ($post['body']['error'] ?? null) === 'account_reference_busy';
        $deleteBusy = $delete['code'] === 409 && ($delete['body']['error'] ?? null) === 'account_reference_busy';
        if (!($postBusy && $deleteBusy)) {
            break;
        }
        // A double lock conflict must leave no partial write before the retry.
        $t->record('double-409 race attempt #' . $round . '.' . $attempt . ' left no partial write',
            $sql('lf_journals', 'COUNT(*)', ['space_id' => $typed,
                'external_key' => 'typed:' . $tag . ':race:' . $round . ':' . $attempt]) === 0
                && $sql('lf_postings', 'COUNT(*)', ['space_id' => $typed, 'account_id' => $accountId]) === 0
                && $sql('lf_audit', 'COUNT(*)', ['space_id' => $typed]) === $raceAuditBefore,
            'no journal under the key, no postings for the account and no audit row');
    }
    $exists = $sql('lf_accounts', 'COUNT(*)', ['space_id' => $typed, 'id' => $accountId]) === 1;
    $posted = $sql('lf_postings', 'COUNT(*)', ['space_id' => $typed, 'account_id' => $accountId]);
    $raceKey = 'typed:' . $tag . ':race:' . $round . ':' . $attempt;
    $deleteLost = $delete['code'] === 409
        && in_array($delete['body']['error'] ?? null, ['account_in_use', 'account_reference_busy'], true);
    $postLost = ($post['code'] === 404 && ($post['body']['error'] ?? null) === 'account_not_found')
        || ($post['code'] === 409 && ($post['body']['error'] ?? null) === 'account_reference_busy');
    $winnerLegs = $post['code'] === 201 ? $postingsOf((int)($post['body']['id'] ?? 0)) : [];
    $legsExact = count($winnerLegs) === 2;
    foreach ($winnerLegs as $leg) {
        $expected = (int)$leg['account_id'] === $accountId ? 77 : ((int)$leg['account_id'] === $income ? -77 : null);
        $legsExact = $legsExact && $expected !== null && (int)$leg['amount_minor'] === $expected;
    }
    $postWins = $post['code'] === 201 && $deleteLost && $exists && $posted === 1 && $legsExact;
    $deleteWins = $delete['code'] === 200 && $postLost && !$exists && $posted === 0
        && $sql('lf_journals', 'COUNT(*)', ['space_id' => $typed, 'external_key' => $raceKey]) === 0;
    $t->record('account deletion race #' . $round . ' has exactly one valid winner and never orphans a posting',
        $postWins xor $deleteWins,
        'post ' . $post['code'] . ', delete ' . $delete['code'], ['post' => $post, 'delete' => $delete]);
}

// ---------------------------------------------------------------------------
// Period closure at the service boundary (issue #166): denials, replay and
// claims leave journals, postings, balances and audit IDs untouched.
// ---------------------------------------------------------------------------
$periodService = \OC::$server->get(FiscalPeriodService::class);
$claimService = \OC::$server->get(JournalClaimService::class);
$cYear = $periodService->createYear($typed, 'fy-2051', 'Synthetic FY 2051', '2051-01-01', '2051-12-31')['year'];
$cYear = $periodService->createPeriod($typed, (int)$cYear['id'], 'fy-2051-p', 'Synthetic 2051',
    '2051-01-01', '2051-12-31', (int)$cYear['revision'])['year'];
$cYear = $periodService->prepareYear($typed, (int)$cYear['id'], (int)$cYear['revision'])['year'];
$cPeriod = $cYear['periods'][0];
$cPeriodId = (int)$cPeriod['id'];
$pre = $ledger->postJournal($typed, '2051-05-05', 'Synthetic pre-close entry', 'closure:' . $tag . ':pre',
    [$identity($cash, 300), $identity($income, -300)]);
$cashBalance = static fn(): int => $sql('lf_postings', 'SUM(amount_minor)', ['space_id' => $typed, 'account_id' => $cash]);
$auditMax = static fn(): int => $sql('lf_audit', 'MAX(id)', ['space_id' => $typed]);
$closedPeriod = $periodService->close($typed, $cPeriodId, (int)$cPeriod['revision'], 'Synthetic service close')['period'];
$closeAuditId = $sql('lf_audit', 'MAX(id)', ['space_id' => $typed, 'action' => 'fiscal_period.closed', 'entity_id' => $cPeriodId]);
$t->record('close wrote one event that references its audit row',
    $sql('lf_fiscal_period_events', 'COUNT(*)', ['space_id' => $typed, 'period_id' => $cPeriodId]) === 1
        && $sql('lf_fiscal_period_events', 'MAX(audit_id)', ['space_id' => $typed, 'period_id' => $cPeriodId]) === $closeAuditId
        && $closeAuditId > 0 && $closedPeriod['closedBy'] === $a && $closedPeriod['cutoff'] === '2051-12-31',
    'event audit id ' . $closeAuditId);
$closureSnapshot = static fn(): array => [$journalCount($typed), $postingCount($typed), $cashBalance(),
    $sql('lf_audit', 'COUNT(*)', ['space_id' => $typed]), $auditMax()];
$snapshotBefore = $closureSnapshot();
$t->record('direct typed posting into a closed period is denied', $denies(static fn() => $ledger->postJournal(
    $typed, '2051-05-06', 'Synthetic denied entry', 'closure:' . $tag . ':denied-typed',
    [$identity($cash, 10), $identity($income, -10)]), 'fiscal_period_closed'), 'fiscal_period_closed');
$t->record('direct two-leg posting into a closed period is denied', $denies(static fn() => $ledger->createJournal(
    $typed, $cash, $income, 10, '2051-12-31', 'Synthetic denied entry', 'closure:' . $tag . ':denied-legacy'),
    'fiscal_period_closed'), 'fiscal_period_closed');
$t->record('a new journal claim on a closed-period journal is denied', $denies(static fn() => $claimService->claim(
    $typed, (int)$pre['id'], 'librefinance_synthetic', 'closure-ref-' . $tag), 'fiscal_period_closed'), 'fiscal_period_closed');
$replay = $ledger->postJournal($typed, '2051-05-05', 'Synthetic pre-close entry', 'closure:' . $tag . ':pre',
    [$identity($cash, 300), $identity($income, -300)]);
$t->record('exact replay returns the prior journal after closure',
    $replay['replayed'] === true && (int)$replay['id'] === (int)$pre['id'], 'replayed');
$t->record('denials and replay left journals, postings, balance and audit IDs unchanged',
    $closureSnapshot() === $snapshotBefore, 'snapshot ' . json_encode($snapshotBefore));
$t->record('a date outside every definition stays open', $ledger->postJournal($typed, '2052-01-01',
    'Synthetic undefined period', 'closure:' . $tag . ':outside', [$identity($cash, 5), $identity($income, -5)])['replayed'] === false,
    'posted');
$reopenedPeriod = $periodService->reopen($typed, $cPeriodId, (int)$closedPeriod['revision'], 'Synthetic service reopen')['period'];
$t->record('reopen is audited and recorded as a second event',
    $reopenedPeriod['status'] === 'open'
        && $sql('lf_fiscal_period_events', 'COUNT(*)', ['space_id' => $typed, 'period_id' => $cPeriodId]) === 2
        && $sql('lf_audit', 'MAX(id)', ['space_id' => $typed, 'action' => 'fiscal_period.reopened', 'entity_id' => $cPeriodId]) > $closeAuditId,
    'two events');
$t->record('a new journal claim succeeds after the explicit reopen',
    $claimService->claim($typed, (int)$pre['id'], 'librefinance_synthetic', 'closure-ref-' . $tag) === null, 'claimed');
// Dimension allocations (#168): exact arithmetic at the amount ceiling and typed invariants.
$dimensionService = \OC::$server->get(\OCA\LibreFinance\Service\DimensionService::class);
$advDef = $dimensionService->createDefinition($typed, 'ADVALLOC_' . $tag, 'Synthetic allocation dimension');
$advOne = $dimensionService->createValue($typed, (int)$advDef['id'], 'ONE_' . $tag, 'Synthetic one');
$advTwo = $dimensionService->createValue($typed, (int)$advDef['id'], 'TWO_' . $tag, 'Synthetic two');
$ceiling = 9000000000000;
$alloc = static fn(int $leg, array $value, int $amount): array => ['legIndex' => $leg,
    'definitionId' => (int)$advDef['id'], 'valueId' => (int)$value['id'], 'amountMinor' => $amount];
$advLegs = static fn(int $amount): array => [$identity($cash, $amount), $identity($income, -$amount)];
$advPost = static fn(string $suffix, int $amount, array $allocations): array => $ledger->postJournal($typed,
    '2052-02-02', 'Synthetic allocated entry', 'alloc:' . $tag . ':' . $suffix, $advLegs($amount), null, [], null, $allocations);
$allocationsBefore = $sql('lf_posting_allocations', 'COUNT(*)', ['space_id' => $typed]);
$t->record('allocation over the amount ceiling is rejected', $denies(static fn() => $advPost('ceiling', $ceiling,
    [$alloc(0, $advOne, $ceiling + 1)]), 'invalid_amount'), 'invalid_amount');
$t->record('allocation gap by one minor unit is rejected', $denies(static fn() => $advPost('gap', $ceiling,
    [$alloc(0, $advOne, $ceiling - 1), $alloc(1, $advOne, -$ceiling)]), 'allocation_gap'), 'allocation_gap');
$t->record('over-allocation by one minor unit is rejected', $denies(static fn() => $advPost('over', 100,
    [$alloc(0, $advOne, 50), $alloc(0, $advTwo, 51), $alloc(1, $advOne, -100)]), 'allocation_over_allocated'),
    'allocation_over_allocated');
$t->record('allocation with the wrong sign for the credit posting is rejected', $denies(static fn() => $advPost('sign', 100,
    [$alloc(0, $advOne, 100), $alloc(1, $advOne, 100)]), 'allocation_sign_mismatch'), 'allocation_sign_mismatch');
$t->record('unknown dimension value is rejected', $denies(static fn() => $advPost('unknown', 100,
    [$alloc(0, $advOne, 100), ['legIndex' => 1, 'definitionId' => (int)$advDef['id'], 'valueId' => 999999999,
        'amountMinor' => -100]]), 'dimension_value_not_found'), 'dimension_value_not_found');
$t->record('rejected allocations left no allocation row',
    $sql('lf_posting_allocations', 'COUNT(*)', ['space_id' => $typed]) === $allocationsBefore, 'row count unchanged');
$boundary = $advPost('boundary', $ceiling, [$alloc(0, $advOne, $ceiling - 1), $alloc(0, $advTwo, 1),
    $alloc(1, $advOne, -$ceiling)]);
$boundaryRows = $dimensionService->allocationsForJournal($typed, (int)$boundary['id'])['allocations'];
$t->record('allocations at the amount ceiling reconcile exactly',
    $boundary['replayed'] === false && count($boundaryRows) === 3
        && array_sum(array_column(array_filter($boundaryRows, static fn(array $r): bool => $r['amountMinor'] > 0),
            'amountMinor')) === $ceiling, 'ceiling split');
$t->record('immutable snapshot keeps the stored value label after a relabel',
    $dimensionService->reviseValue($typed, (int)$advOne['id'], 'Synthetic one renamed', null, 1, true)['label'] === 'Synthetic one renamed'
        && array_values(array_unique(array_column(array_filter(
            $dimensionService->allocationsForJournal($typed, (int)$boundary['id'])['allocations'],
            static fn(array $r): bool => $r['valueId'] === (string)$advOne['id']), 'valueLabel'))) === ['Synthetic one'],
    'snapshot label');
// Idempotency binds each allocation to its owning leg: reordering equal legs while keeping the
// same positional allocation must conflict; identical and allocation-reordered retries replay.
$bindLegs = static fn(array $order): array => array_map(static fn(string $k): array => [
    'A' => $identity($cash, 100), 'B' => $identity($expense, 100), 'C' => $identity($income, -200)][$k], $order);
$bindPost = static fn(array $order, array $allocations): array => $ledger->postJournal($typed,
    '2052-02-03', 'Synthetic bound allocation', 'bind:' . $tag, $bindLegs($order), null, [], null, $allocations);
$bindFirst = $bindPost(['A', 'B', 'C'], [$alloc(0, $advOne, 100), $alloc(2, $advOne, -200)]);
$t->record('identical allocated retry replays',
    $bindPost(['A', 'B', 'C'], [$alloc(0, $advOne, 100), $alloc(2, $advOne, -200)])['id'] === $bindFirst['id'], 'replayed');
$t->record('allocation rows reordered in the retry still replay',
    $bindPost(['A', 'B', 'C'], [$alloc(2, $advOne, -200), $alloc(0, $advOne, 100)])['id'] === $bindFirst['id'], 'replayed');
$t->record('allocation attached to the same leg after reordering still replays',
    $bindPost(['B', 'A', 'C'], [$alloc(1, $advOne, 100), $alloc(2, $advOne, -200)])['id'] === $bindFirst['id'], 'same leg');
$t->record('reordered equal legs with a positional allocation conflict',
    $denies(static fn() => $bindPost(['B', 'A', 'C'], [$alloc(0, $advOne, 100), $alloc(2, $advOne, -200)]),
        'idempotency_conflict'), 'idempotency_conflict');
// A parent and its descendant in one split are rejected from the guarded ancestor chain.
$advChild = $dimensionService->createValue($typed, (int)$advDef['id'], 'CHILD_' . $tag, 'Synthetic child', (int)$advTwo['id']);
$t->record('ancestor and descendant in one split are ambiguous', $denies(static fn() => $advPost('ancestor', 100,
    [$alloc(0, $advTwo, 50), $alloc(0, $advChild, 50), $alloc(1, $advOne, -100)]), 'allocation_ambiguous'),
    'allocation_ambiguous');
$session->setUser(null);
$t->finish();
