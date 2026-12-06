<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

require_once dirname(__DIR__, 4) . '/lib/base.php';
require_once __DIR__ . '/TestHarness.php';
use LibreFinance\Tests\Integration\TestHarness;
use OCP\DB\QueryBuilder\IQueryBuilder;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$token = bin2hex(random_bytes(6));
$space = $t->check('create owner-managed financial space', $a, 'POST', '/spaces',
    ['name'=>'Synthetic finance '.$token,'kind'=>'organization','currency'=>'BRL',
        'color'=>'#1A2B3C'], 201,
    static fn(array $v):bool=>($v['accent_color']??null)==='#1A2B3C');
$id = (int)$space['id'];
$base = '/spaces/'.$id;
$t->check('legacy creation rejects a currency that is not server-qualified', $a, 'POST', '/spaces',
    ['name'=>'Unsupported book '.$token,'kind'=>'organization','currency'=>'USD'],422,
    static fn(array $v):bool=>($v['error']??null)==='invalid_currency');
$t->check('workspace list advertises exactly the server-qualified currencies', $a, 'GET', '/spaces', null, 200,
    static fn(array $v):bool=>($v['creatableCurrencies']??null)===[
        ['code'=>'BRL','precision'=>2],['code'=>'JPY','precision'=>0],['code'=>'KWD','precision'=>3]]);
$countBooks = static fn():int=>count($t->check('count owner books', $a, 'GET', '/spaces', null, 200)['spaces']??[]);
$booksBeforeRejects = $countBooks();
foreach (['USD','EUR','XYZ','XXX'] as $badCode) {
    $t->check('direct creation rejects '.$badCode, $a, 'POST', '/spaces',
        ['name'=>'Rejected '.$badCode.' '.$token,'kind'=>'personal','currency'=>$badCode],422,
        static fn(array $v):bool=>($v['error']??null)==='invalid_currency' && !isset($v['id']));
}
$t->record('rejected currencies created no book', $countBooks()===$booksBeforeRejects, 'book count unchanged');
foreach (['JPY'=>0,'KWD'=>3] as $code=>$scale) {
    $foreign = $t->check('create independent '.$code.' book', $a, 'POST', '/spaces',
        ['name'=>'Synthetic '.$code.' '.$token,'kind'=>'personal','currency'=>strtolower($code)],201,
        static fn(array $v):bool=>($v['currency']??null)===$code);
    $foreignBase = '/spaces/'.(int)$foreign['id'];
    $t->check($code.' default accounts use the book currency and precision', $a, 'GET', $foreignBase.'/accounts', null, 200,
        static fn(array $v):bool=>count($v['accounts']??[])===4
            && count(array_filter($v['accounts'],static fn(array $row):bool=>
                $row['currency']===$code && ($row['currencyPrecision']??null)===$scale))===4);
    $t->check($code.' book is listed with its exact precision', $a, 'GET', '/spaces', null, 200,
        static fn(array $v):bool=>count(array_filter($v['spaces']??[],static fn(array $row):bool=>
            (int)$row['id']===(int)$foreign['id'] && $row['currency']===$code
            && ($row['currencyPrecision']??null)===$scale))===1);
}
$t->check('creating foreign books did not alter the BRL book', $a, 'GET', $base.'/accounts', null, 200,
    static fn(array $v):bool=>count(array_filter($v['accounts']??[],static fn(array $row):bool=>
        $row['currency']==='BRL' && ($row['currencyPrecision']??null)===2))===4);
$t->check('authorized legacy listing exposes exact currency metadata', $a, 'GET', '/spaces', null, 200,
    static fn(array $v):bool=>count(array_filter($v['spaces']??[],static fn(array $row):bool=>
        (int)$row['id']===$id && $row['currency']==='BRL'
        && ($row['currencyPrecision']??null)===2 && ($row['currencyMetadataVersion']??null)===1))===1);
$t->check('foreign listing cannot expose the workspace metadata', $b, 'GET', '/spaces', null, 200,
    static fn(array $v):bool=>!in_array($id,array_column($v['spaces']??[],'id'),true));
$t->check('foreign account metadata denied', $b, 'GET',$base.'/accounts',null,404);
$t->check('foreign user cannot rename a workspace', $b, 'PUT', $base,
    ['name'=>'Unauthorised rename'], 404);
$t->check('foreign user cannot archive a workspace', $b, 'POST',
    $base.'/archive', [], 404);
$t->check('invalid workspace name rejected', $a, 'PUT', $base,
    ['name'=>str_repeat('Z',151)], 422);
$t->check('invalid color rejected by backend', $a, 'PUT', $base,
    ['name'=>'Invalid accent', 'color'=>'red;url(unsafe)'], 422);
$t->check('foreign user cannot update color', $b, 'PUT', $base,
    ['name'=>'Unauthorised color', 'color'=>'#123456'], 404);
$t->check('owner can rename a workspace', $a, 'PUT', $base,
    ['name'=>'Renamed synthetic finance '.$token], 200,
    static fn(array $v): bool => ($v['name']??null)==='Renamed synthetic finance '.$token);
$t->check('owner can edit workspace color without changing ledger', $a, 'PUT',
    $base, ['name'=>'Renamed synthetic finance '.$token,'color'=>'#ABCDEF'], 200,
    static fn(array $v):bool=>($v['accent_color']??null)==='#ABCDEF');
$t->request($a, 'PUT', $base, ['name'=>'Renamed synthetic finance '.$token,'color'=>'#ABCDEF','currency'=>'JPY']);
$t->check('an existing book keeps its currency after a PUT that tries to change it', $a, 'GET', '/spaces', null, 200,
    static fn(array $v):bool=>count(array_filter($v['spaces']??[],static fn(array $row):bool=>
        (int)$row['id']===$id && $row['currency']==='BRL' && ($row['currencyPrecision']??null)===2))===1);
$t->check('repeating the same workspace name is a safe no-op', $a, 'PUT', $base,
    ['name'=>'Renamed synthetic finance '.$token], 200,
    static fn(array $v): bool=>($v['name']??null)==='Renamed synthetic finance '.$token);
$t->check('renaming is reflected in authorized workspace listing', $a, 'GET',
    '/spaces', null, 200,
    static fn(array $v): bool =>
        count(array_filter($v['spaces']??[],static fn(array $row):bool=>
            (int)$row['id']===$id && $row['name']==='Renamed synthetic finance '.$token
            && ($row['accent_color']??null)==='#ABCDEF'))===1);
$accountResult = $t->check('owner obtains default cash and revenue accounts', $a,
    'GET',$base.'/accounts',null,200,
    static fn(array $v):bool=>count($v['accounts']??[])===4
        && count(array_filter($v['accounts'],static fn(array $row):bool=>
            $row['currency']==='BRL' && ($row['currencyPrecision']??null)===2
            && ($row['currencyMetadataVersion']??null)===1 && $row['balance_minor']===0))===4);
$accounts = [];
foreach ($accountResult['accounts'] as $row) {
    $accounts[$row['code']] = (int)$row['id'];
}
$journal = $t->check('post a synthetic entry before archiving', $a, 'POST',
    $base.'/journals', [
        'debitId'=>$accounts['1000'],'creditId'=>$accounts['4000'],
        'amountMinor'=>1800,'date'=>'2026-11-22',
        'memo'=>'Before archiving','externalKey'=>'spaces:test:'.$token,
    ], 201);
// Upgrade-style regression: an existing posted BRL book must stay byte-identical
// while new qualified books are created beside it, and books never mix units.
$snapshotBrl = static function() use ($t, $a, $base, $accounts): string {
    $acc = $t->check('snapshot BRL accounts', $a, 'GET', $base.'/accounts', null, 200);
    $jr = $t->check('snapshot BRL journals', $a, 'GET', $base.'/journals', null, 200);
    $gl = $t->checkModule('snapshot BRL general ledger', $a, 'librefinance_reports', 'GET',
        $base.'/general-ledger?accountId='.(int)$accounts['1000'].'&from=2026-01-01&through=2099-12-31', null, 200);
    unset($gl['snapshot']);
    return json_encode([$acc, $jr, $gl], JSON_THROW_ON_ERROR);
};
$brlBefore = $snapshotBrl();
$brlGl = json_decode($brlBefore, true)[2];
$t->record('BRL book snapshot has exact currency, precision and balanced posted total',
    $brlGl['currency'] === 'BRL' && $brlGl['currencyPrecision'] === 2 && $brlGl['closingMinor'] === '1800'
    && $brlGl['rowCount'] === 1, 'BRL baseline', $brlGl);
$fxBooks = [];
foreach (['JPY'=>[0,700],'KWD'=>[3,4321]] as $code=>[$scale,$amount]) {
    $created = $t->check('upgrade regression creates '.$code.' through the legacy path', $a, 'POST', '/spaces',
        ['name'=>'Upgrade '.$code.' '.$token,'kind'=>'personal','currency'=>$code],201,
        static fn(array $v):bool=>($v['currency']??null)===$code);
    $chart = $t->check('upgrade regression reads '.$code.' accounts', $a, 'GET', '/spaces/'.(int)$created['id'].'/accounts', null, 200);
    $fxBooks[$code] = ['base'=>'/spaces/'.(int)$created['id'],'ids'=>array_column($chart['accounts'],'id','code'),
        'scale'=>$scale,'amount'=>$amount];
}
$t->record('BRL book is byte-identical after creating JPY and KWD books', $snapshotBrl() === $brlBefore, 'BRL snapshot compared');
$glOf = static fn(string $code): array => $t->checkModule($code.' ledger read', $a, 'librefinance_reports', 'GET',
    $fxBooks[$code]['base'].'/general-ledger?accountId='.(int)$fxBooks[$code]['ids']['1000'].'&from=2026-01-01&through=2099-12-31', null, 200);
foreach ($fxBooks as $code=>$book) {
    $t->check($code.' posting in its own unit', $a, 'POST', $book['base'].'/journals',
        ['debitId'=>(int)$book['ids']['1000'],'creditId'=>(int)$book['ids']['4000'],'amountMinor'=>$book['amount'],
            'date'=>'2026-11-22','memo'=>'Upgrade '.$code,'externalKey'=>'spaces:upgrade:'.$code.':'.$token], 201);
    $gl = $glOf($code);
    $t->record($code.' ledger carries its own currency, precision and exact total',
        $gl['currency']===$code && $gl['currencyPrecision']===$book['scale']
        && $gl['closingMinor']===(string)$book['amount'] && $gl['rowCount']===1, 'ledger', $gl);
}
$t->record('posting in one new book left BRL and the other foreign book unchanged',
    $snapshotBrl() === $brlBefore
    && $glOf('JPY')['closingMinor']==='700' && $glOf('KWD')['closingMinor']==='4321', 'independent ledgers');
foreach ([['JPY','KWD'],['JPY','BRL'],['KWD','BRL']] as [$target,$other]) {
    $foreignAccount = $other === 'BRL' ? (int)$accounts['4000'] : (int)$fxBooks[$other]['ids']['4000'];
    $t->check('mixed-currency posting of a '.$other.' account into the '.$target.' book is rejected', $a, 'POST',
        $fxBooks[$target]['base'].'/journals',
        ['debitId'=>(int)$fxBooks[$target]['ids']['1000'],'creditId'=>$foreignAccount,'amountMinor'=>5,
            'date'=>'2026-11-22','memo'=>'Rejected mix','externalKey'=>'spaces:mix:'.$target.$other.':'.$token],404,
        static fn(array $v):bool=>($v['error']??null)==='account_not_found');
}
$t->record('rejected mixed postings changed no ledger',
    $snapshotBrl() === $brlBefore && $glOf('JPY')['rowCount']===1 && $glOf('KWD')['rowCount']===1, 'no rows added');
// Real pre-feature fixture: a BRL book written exactly as the earlier app version wrote it
// (no typed posting columns, default accent, request hash of the original journal contract).
// Rows are seeded directly, then read back through the current services; nothing is migrated.
$db = \OC::$server->get(\OCP\IDBConnection::class);
$insertRow = static function (string $table, array $values) use ($db): int {
    $q = $db->getQueryBuilder();
    $q->insert($table);
    foreach ($values as $column => $value) {
        $type = is_bool($value) ? IQueryBuilder::PARAM_BOOL : (is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR);
        $q->setValue($column, $q->createNamedParameter($value, $type));
    }
    $q->executeStatement();
    return (int)$db->lastInsertId('*PREFIX*' . $table);
};
$rawRows = static function (string $table, string $column, int $value) use ($db): array {
    $q = $db->getQueryBuilder();
    $q->select('*')->from($table)
        ->where($q->expr()->eq($column, $q->createNamedParameter($value, IQueryBuilder::PARAM_INT)))
        ->orderBy('id');
    return $q->executeQuery()->fetchAllAssociative();
};
$legacyCreatedAt = 1764000000;
$legacyId = $insertRow('lf_spaces', ['name' => 'Legacy BRL book ' . $token, 'kind' => 'organization',
    'currency' => 'BRL', 'owner_uid' => $a, 'created_at' => $legacyCreatedAt, 'archived' => false]);
$insertRow('lf_members', ['space_id' => $legacyId, 'uid' => $a, 'role' => 'owner']);
$legacyAccounts = [];
foreach ([['1000', 'Caixa', 'asset', true], ['3000', 'Patrimônio líquido', 'equity', false],
    ['4000', 'Receitas', 'revenue', false], ['5000', 'Despesas', 'expense', false]] as [$code, $label, $class, $bank]) {
    $legacyAccounts[$code] = $insertRow('lf_accounts', ['space_id' => $legacyId, 'code' => $code, 'name' => $label,
        'class' => $class, 'currency' => 'BRL', 'is_bank' => $bank, 'active' => true]);
}
$legacyKey = 'legacy:brl:' . $token;
$legacyJournal = $insertRow('lf_journals', ['space_id' => $legacyId, 'effective_on' => '2026-10-05',
    'memo' => 'Legacy posted sale', 'external_key' => $legacyKey,
    'request_hash' => hash('sha256', json_encode([$legacyAccounts['1000'], $legacyAccounts['4000'], 2500,
        '2026-10-05', 'Legacy posted sale', 'BRL'], JSON_THROW_ON_ERROR)),
    'status' => 'posted', 'created_by' => $a, 'created_at' => $legacyCreatedAt]);
foreach ([[$legacyAccounts['1000'], 2500], [$legacyAccounts['4000'], -2500]] as [$accountId, $minor]) {
    $insertRow('lf_postings', ['space_id' => $legacyId, 'journal_id' => $legacyJournal,
        'account_id' => $accountId, 'amount_minor' => $minor, 'currency' => 'BRL']);
}
$legacyDb = static fn(): string => json_encode([
    $rawRows('lf_spaces', 'id', $legacyId), $rawRows('lf_members', 'space_id', $legacyId),
    $rawRows('lf_accounts', 'space_id', $legacyId), $rawRows('lf_journals', 'space_id', $legacyId),
    $rawRows('lf_postings', 'space_id', $legacyId), $rawRows('lf_audit', 'space_id', $legacyId),
], JSON_THROW_ON_ERROR);
$legacyBase = '/spaces/' . $legacyId;
$legacyReads = static function () use ($t, $a, $legacyBase, $legacyAccounts, $legacyId): string {
    $list = $t->check('legacy book listing', $a, 'GET', '/spaces', null, 200);
    $row = array_values(array_filter($list['spaces'] ?? [], static fn(array $r): bool => (int)$r['id'] === $legacyId));
    $acc = $t->check('legacy book accounts', $a, 'GET', $legacyBase . '/accounts', null, 200);
    $jr = $t->check('legacy book journals', $a, 'GET', $legacyBase . '/journals', null, 200);
    $gl = $t->checkModule('legacy book general ledger', $a, 'librefinance_reports', 'GET',
        $legacyBase . '/general-ledger?accountId=' . $legacyAccounts['1000'] . '&from=2026-01-01&through=2099-12-31', null, 200);
    unset($gl['snapshot']);
    return json_encode([$row, $acc, $jr, $gl], JSON_THROW_ON_ERROR);
};
$legacyDbBefore = $legacyDb();
$legacyReadBefore = $legacyReads();
[$legacyRow, $legacyAcc, $legacyJr, $legacyGl] = json_decode($legacyReadBefore, true);
$t->record('pre-feature BRL fixture is read back with exact currency metadata',
    count($legacyRow) === 1 && $legacyRow[0]['currency'] === 'BRL' && $legacyRow[0]['currencyPrecision'] === 2
    && $legacyRow[0]['currencyMetadataVersion'] === 1 && $legacyRow[0]['role'] === 'owner', 'legacy listing', $legacyRow);
$legacyBalances = array_column($legacyAcc['accounts'] ?? [], 'balance_minor', 'code');
$t->record('pre-feature BRL fixture balances and ledger are exact',
    count($legacyAcc['accounts'] ?? []) === 4 && $legacyBalances['1000'] === 2500 && $legacyBalances['3000'] === 0
    && $legacyGl['currency'] === 'BRL' && $legacyGl['currencyPrecision'] === 2
    && $legacyGl['closingMinor'] === '2500' && $legacyGl['rowCount'] === 1
    && count($legacyJr['journals'] ?? []) === 1, 'legacy balances', $legacyGl);
$t->record('pre-feature fixture rows were not modified by reading them',
    $legacyDb() === $legacyDbBefore && $legacyReads() === $legacyReadBefore, 'raw rows and reads identical');
$legacyPostingRows = json_decode($legacyDbBefore, true)[4];
$t->record('pre-feature postings keep legacy NULL typed columns',
    count($legacyPostingRows) === 2 && count(array_filter($legacyPostingRows, static fn(array $r): bool =>
        ($r['functional_currency'] ?? null) === null && ($r['leg_kind'] ?? null) === null
        && ($r['original_minor'] ?? null) === null && ($r['policy_version'] ?? null) === null)) === 2, 'typed columns null');
$upgradeBooks = [];
foreach (['JPY', 'KWD'] as $code) {
    $upgradeBooks[$code] = $t->check('legacy fixture: create ' . $code . ' beside the pre-feature book', $a, 'POST', '/spaces',
        ['name' => 'Beside legacy ' . $code . ' ' . $token, 'kind' => 'personal', 'currency' => $code], 201,
        static fn(array $v): bool => ($v['currency'] ?? null) === $code);
}
$t->record('pre-feature BRL book is unchanged after JPY and KWD creation',
    $legacyDb() === $legacyDbBefore && $legacyReads() === $legacyReadBefore, 'raw rows and reads identical');
foreach ($upgradeBooks as $code => $book) {
    $bookRows = static fn(string $table): array => $rawRows($table, 'space_id', (int)$book['id']);
    $t->record('new ' . $code . ' book is independent of the pre-feature book',
        (int)$book['id'] !== $legacyId && count($bookRows('lf_postings')) === 0
        && count(array_filter($bookRows('lf_accounts'), static fn(array $r): bool => $r['currency'] === $code)) === 4
        && !array_intersect(array_column($bookRows('lf_accounts'), 'id'), array_values($legacyAccounts)), 'independent rows');
}
$t->record('upgrade completion: pre-feature BRL book upgrades without modification and new books stay independent',
    $legacyDb() === $legacyDbBefore, 'legacy rows byte-identical');
$t->record('creation completion: legacy path creates BRL, JPY and KWD books with their own precision',
    count($upgradeBooks) === 2 && $upgradeBooks['JPY']['currency'] === 'JPY' && $upgradeBooks['KWD']['currency'] === 'KWD'
    && $fxBooks['JPY']['scale'] === 0 && $fxBooks['KWD']['scale'] === 3 && ($space['id'] ?? 0) > 0, 'creation paths');
$t->record('rejection completion: USD, EUR, XYZ and XXX are rejected by the server and create no book',
    // After the rejections: JPY+KWD (creation), JPY+KWD (upgrade regression), JPY+KWD (beside legacy) and the seeded legacy book.
    $countBooks() === $booksBeforeRejects + 7, 'only qualified books were created');
$t->check('share archived candidate before suspending access', $a, 'POST',
    $base.'/members', ['uid'=>$b,'role'=>'viewer'], 200);
$t->check('viewer cannot rename an owned-by-another workspace', $b,
    'PUT',$base,['name'=>'Attacker rename'],404);
$t->check('viewer cannot archive a shared workspace', $b,
    'POST',$base.'/archive', [],404);
$t->check('archive workspace without deleting ledger', $a,'POST',$base.'/archive',
    [],200,static fn(array $v):bool=>($v['archived']??null)===true);
$t->check('archived workspace hidden from ordinary listing', $a,'GET','/spaces',
    null,200,static fn(array $v):bool=>
        count(array_filter($v['spaces']??[],static fn(array $row):bool=>
            (int)$row['id']===$id))===0);
$t->check('archived workspace denies ledger access to owner', $a,'GET',
    $base.'/journals',null,404);
$t->check('archived workspace denies access to former viewer', $b,'GET',
    $base.'/accounts',null,404);
$t->check('archived workspace cannot be silently renamed', $a,'PUT',
    $base,['name'=>'No edit while archived'],409);
$t->check('archiving twice is rejected', $a,'POST',$base.'/archive',[],409);
$t->check('only owner can see archived workspace', $a, 'GET',
    '/spaces/archived',null,200,
    static fn(array $v):bool=>
        count(array_filter($v['spaces']??[],static fn(array $row):bool=>
            (int)$row['id']===$id && ($row['role']??null)==='owner'
            && $row['currency']==='BRL' && ($row['currencyPrecision']??null)===2
            && ($row['currencyMetadataVersion']??null)===1))===1);
$t->check('another user cannot enumerate owner archived workspaces', $b,
    'GET','/spaces/archived',null,200,
    static fn(array $v):bool=>
        count(array_filter($v['spaces']??[],static fn(array $row):bool=>
            (int)$row['id']===$id))===0);
$t->check('another user cannot restore an archived workspace', $b,
    'POST',$base.'/restore',[],404);
$t->check('owner can restore full financial workspace', $a,
    'POST',$base.'/restore',[],200,
    static fn(array $v):bool=>($v['archived']??null)===false);
$t->check('restoring twice is rejected', $a, 'POST',$base.'/restore',[],409);
$t->check('original financial journal preserved after restoration', $a,'GET',
    $base.'/journals',null,200,
    static fn(array $v):bool=>
        count(array_filter($v['journals']??[], static fn(array $r):bool=>
            (int)$r['id']===(int)$journal['id']))===1);
$t->check('previously granted viewer returns after restoration', $b,'GET',
    $base.'/accounts',null,200);
$t->finish();
