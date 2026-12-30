<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

// CAMT.053 and MT940 files through the preview, the duplicate check and the import. Synthetic statements only.
$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$app = 'librefinance_banking';
$tag = bin2hex(random_bytes(5));
$space = $t->check('statement file space', $a, 'POST', '/spaces',
    ['name' => 'Statement files ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201);
$base = '/spaces/' . (int)$space['id'];
$account = static fn(string $code, array $details = []): int => (int)$t->check('bank account ' . $code, $a, 'POST',
    $base . '/accounts', ['code' => $code . '_' . $tag, 'name' => 'Synthetic ' . $code, 'class' => 'asset', 'isBank' => true]
        + ($details === [] ? [] : ['bankDetails' => $details]), 201)['id'];
$bank = $account('MAIN', ['branchNumber' => '0001', 'accountNumber' => '12345-6']);
$plain = $account('PLAIN');

/** @param list<array{0:string,1:string,2:string,3:string}> $entries day, signed amount, reference, text */
$camt = static function (string $opening, string $closing, array $entries, string $number = '0001123456',
    string $currency = 'BRL'): string {
    $amount = static fn(string $value): string => '<Amt Ccy="' . $currency . '">' . ltrim($value, '-') . '</Amt><CdtDbtInd>'
        . ($value[0] === '-' ? 'DBIT' : 'CRDT') . '</CdtDbtInd>';
    $balance = static fn(string $code, string $value): string => '<Bal><Tp><CdOrPrtry><Cd>' . $code . '</Cd></CdOrPrtry></Tp>'
        . $amount($value) . '<Dt><Dt>2026-12-01</Dt></Dt></Bal>';
    $xml = '<?xml version="1.0" encoding="ISO-8859-1"?><Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.02">'
        . '<BkToCstmrStmt><Stmt><Id>S</Id><Acct><Id><Othr><Id>' . $number . '</Id></Othr></Id></Acct>'
        . $balance('OPBD', $opening) . $balance('CLBD', $closing);
    foreach ($entries as [$day, $value, $reference, $text]) {
        $xml .= '<Ntry>' . $amount($value) . '<Sts>BOOK</Sts><BookgDt><Dt>' . $day . '</Dt></BookgDt>'
            . '<AcctSvcrRef>' . $reference . '</AcctSvcrRef><AddtlNtryInf>' . $text . '</AddtlNtryInf></Ntry>';
    }
    return mb_convert_encoding($xml . '</Stmt></BkToCstmrStmt></Document>', 'ISO-8859-1', 'UTF-8');
};
$payload = static fn(int $bankId, string $bytes, string $format = 'auto'): array =>
    ['bankAccountId' => $bankId, 'format' => $format, 'statementBase64' => base64_encode($bytes)];
$preview = static fn(string $label, array $body, ?callable $check = null, int $status = 200, string $user = 'lfmaintestA'): array =>
    $t->checkModule($label, $user, $app, 'POST', $base . '/imports/preview', $body, $status, $check);
$import = static fn(string $label, array $body, int $status = 201, ?callable $check = null, string $user = 'lfmaintestA'): array =>
    $t->checkModule($label, $user, $app, 'POST', $base . '/imports', $body, $status, $check);
$refused = static fn(string $code): callable => static fn(array $v): bool => $v['ready'] === false && $v['rows'] === []
    && $v['previewHash'] === null && $v['fileError']['code'] === $code;
$stored = static fn(int $bankId): array => $t->checkModule('read stored evidence', $a, $app, 'GET',
    $base . '/transactions?bankAccountId=' . $bankId, null, 200)['transactions'];

$first = $camt('100.00', '115.50', [
    ['2026-12-01', '25.50', 'R1', 'Recebimento São João'], ['2026-12-01', '-10.00', 'R2', 'Tarifa']]);
$review = $preview('CAMT.053 is recognized by its content', $payload($bank, $first), static fn(array $v): bool =>
    $v['ready'] && $v['format'] === 'camt053' && $v['counts'] === ['new' => 2, 'replayed' => 0, 'conflicting' => 0]
    && $v['statement'] === ['openingMinor' => 10000, 'closingMinor' => 11550, 'from' => '2026-12-01',
        'through' => '2026-12-01', 'accountChecked' => true]
    && array_column($v['rows'], 'amountMinor') === [2550, -1000] && $v['rows'][0]['description'] === 'Recebimento São João');
$t->record('the preview stores nothing', $stored($bank) === [], 'empty');

// Access: nobody outside the workspace learns anything, whatever the file is.
$preview('outsider cannot preview a file', $payload($bank, $first), null, 404, $b);
$import('outsider cannot import a file', $payload($bank, $first) + ['previewHash' => $review['previewHash']], 404, null, $b);
$preview('outsider gets the same answer for a broken file', $payload($bank, 'x'), null, 404, $b);

// Refusals, all before any write.
$preview('another account is refused', $payload($bank, $camt('0.00', '1.00', [['2026-12-01', '1.00', 'R', 'x']], '0001999999')),
    $refused('bank_import_account_mismatch'));
$preview('another currency is refused', $payload($bank, $camt('0.00', '1.00', [['2026-12-01', '1.00', 'R', 'x']], '0001123456', 'EUR')),
    $refused('bank_import_currency_mismatch'));
$preview('entries that do not reach the closing balance are refused', $payload($bank,
    $camt('0.00', '2.00', [['2026-12-01', '1.00', 'R', 'x']])), $refused('statement_balance_mismatch'));
$preview('external entities are refused', $payload($bank, str_replace('<Document',
    '<!DOCTYPE Document [<!ENTITY x SYSTEM "file:///etc/passwd">]><Document', $first)), $refused('invalid_statement_file'));
$preview('a file of the other format than the requested one is refused', $payload($bank, $first, 'mt940'),
    $refused('unsupported_bank_import_format'));
$preview('an unknown content is refused', $payload($bank, 'id,date,amount,description'), $refused('unsupported_bank_import_format'));
$preview('a file above the limit is refused', $payload($bank, $first . str_repeat(' ', 2097152)), $refused('statement_too_large'));
$preview('invalid Base64 is refused', ['bankAccountId' => $bank, 'format' => 'auto', 'statementBase64' => '***'],
    $refused('invalid_statement_file'));
$import('the import needs the reviewed preview', $payload($bank, $first), 422,
    static fn(array $v): bool => $v === ['error' => 'bank_import_preview_required']);
$import('another file cannot use the preview', $payload($bank, $camt('0.00', '1.00', [['2026-12-01', '1.00', 'R', 'x']]))
    + ['previewHash' => $review['previewHash']], 409);
$t->record('no refusal stored a row', $stored($bank) === [], 'empty');

$done = $import('the reviewed statement is imported', $payload($bank, $first) + ['previewHash' => $review['previewHash']], 201,
    static fn(array $v): bool => $v['imported'] === 2 && $v['skipped'] === 0 && $v['sourceKind'] === 'original'
        && $v['sourceSha256'] === hash('sha256', $first));
$rows = $stored($bank);
$t->record('every row names the kept original', count($rows) === 2
    && array_unique(array_column($rows, 'source_id')) === [$done['sourceId']]
    && array_unique(array_column($rows, 'source_status')) === ['preserved'], 'linked');
$sources = $t->checkModule('read the kept originals', $a, $app, 'GET', $base . '/transactions?bankAccountId=' . $bank, null, 200)['sources'];
$t->record('the source keeps the hash of the exact bytes', count($sources) === 1 && $sources[0]['format'] === 'camt053'
    && $sources[0]['sha256'] === hash('sha256', $first) && $sources[0]['rowCount'] === 2, 'kept', $sources);

$again = $preview('the same file has nothing new', $payload($bank, $first), static fn(array $v): bool =>
    $v['ready'] && $v['counts'] === ['new' => 0, 'replayed' => 2, 'conflicting' => 0]);
$import('importing it again adds nothing', $payload($bank, $first) + ['previewHash' => $again['previewHash']], 201,
    static fn(array $v): bool => $v['imported'] === 0 && $v['skipped'] === 2 && !isset($v['sourceId']));

// An overlapping statement repeats R2 and brings two equal payments of one day.
$overlap = $camt('125.50', '95.50', [['2026-12-01', '-10.00', 'R2', 'Tarifa'],
    ['2026-12-02', '-10.00', 'R3', 'Mercado'], ['2026-12-02', '-10.00', 'R4', 'Mercado']]);
$review = $preview('an overlapping statement repeats one entry', $payload($bank, $overlap), static fn(array $v): bool =>
    $v['counts'] === ['new' => 2, 'replayed' => 1, 'conflicting' => 0]);
$import('only its new entries are imported', $payload($bank, $overlap) + ['previewHash' => $review['previewHash']], 201,
    static fn(array $v): bool => $v['imported'] === 2 && $v['skipped'] === 1);

// The same days in MT940: three known movements under other references, one of them new.
$mt940 = ":20:S\r\n:25:0001/123456\r\n:28C:1/1\r\n:60F:C261130BRL125,50\r\n:61:261201D10,00NCHGNONREF//M1\r\n:86:Tarifa mensal\r\n"
    . ":61:261202D10,00NMSCNONREF//M2\r\n:61:261202D10,00NMSCNONREF//M3\r\n:61:261202D10,00NMSCNONREF//M4\r\n:86:Mercado 3\r\n"
    . ":62F:C261202BRL85,50\r\n-\r\n";
$review = $preview('MT940 after CAMT.053 only brings the third equal payment', $payload($bank, $mt940), static fn(array $v): bool =>
    $v['ready'] && $v['format'] === 'mt940' && $v['counts'] === ['new' => 1, 'replayed' => 3, 'conflicting' => 0]);
$import('it is imported once', $payload($bank, $mt940) + ['previewHash' => $review['previewHash']], 201,
    static fn(array $v): bool => $v['imported'] === 1 && $v['skipped'] === 3);

// The same days in OFX, which identifies entries in its own way.
$ofx = "OFXHEADER:100\nCHARSET:1252\n<OFX><STMTRS><CURDEF>BRL\n<BANKTRANLIST>\n"
    . "<STMTTRN><DTPOSTED>20261201\n<TRNAMT>25.50\n<FITID>F1\n<MEMO>Recebimento\n</STMTTRN>"
    . "<STMTTRN><DTPOSTED>20261202\n<TRNAMT>-10.00\n<FITID>F2\n<MEMO>Mercado\n</STMTTRN>"
    . "<STMTTRN><DTPOSTED>20261203\n<TRNAMT>-7.00\n<FITID>F3\n<MEMO>Novo\n</STMTTRN></BANKTRANLIST></STMTRS></OFX>";
$ofxBody = ['bankAccountId' => $bank, 'format' => 'ofx', 'ofx' => $ofx];
$review = $preview('OFX after the bank files only brings the new day', $ofxBody, static fn(array $v): bool =>
    $v['ready'] && $v['counts'] === ['new' => 1, 'replayed' => 2, 'conflicting' => 0] && !isset($v['statement']));
$import('and imports only that one', $ofxBody + ['previewHash' => $review['previewHash']], 201,
    static fn(array $v): bool => $v['imported'] === 1 && $v['skipped'] === 2);
$next = $camt('85.50', '78.50', [['2026-12-03', '-7.00', 'R9', 'Novo']]);
$preview('CAMT.053 after OFX finds the same movement', $payload($bank, $next), static fn(array $v): bool =>
    $v['counts'] === ['new' => 0, 'replayed' => 1, 'conflicting' => 0]);
$amounts = array_column($stored($bank), 'amount_minor');
$t->record('six movements in total, whatever the format', count($amounts) === 6 && array_sum(array_map('intval', $amounts))
    === 2550 - 1000 - 3000 - 700, json_encode($amounts));

// An account without saved bank details accepts the file, and the preview says nothing was compared.
$preview('an account with no details is not checked', $payload($plain, $first), static fn(array $v): bool =>
    $v['ready'] && $v['statement']['accountChecked'] === false && $v['counts']['new'] === 2);
$t->check('no journal was created', $a, 'GET', $base . '/journals', null, 200,
    static fn(array $v): bool => ($v['journals'] ?? null) === []);
$t->finish();
