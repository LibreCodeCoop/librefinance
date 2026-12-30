<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
require_once __DIR__ . '/TestHarness.php';

use LibreFinance\Tests\Integration\TestHarness;

// Contacts and items from a CSV sheet: nothing before the confirmation, never twice, never over data without a choice.
$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$tag = bin2hex(random_bytes(4));
$space = static fn(string $label): string => '/spaces/' . (int)$t->check('create space ' . $label, $a, 'POST', '/spaces',
    ['name' => 'Sheet ' . $label . ' ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$base = $space('one');
$other = $space('two');
$error = static fn(string $code): callable => static fn(array $v): bool => $v === ['error' => $code];
$body = static fn(string $kind, string $csv, array $more = []): array =>
    ['kind' => $kind, 'fileBase64' => base64_encode($csv), 'sha256' => hash('sha256', $csv), ...$more];
$preview = static fn(string $name, string $kind, string $csv, callable $check, array $more = [], ?string $in = null): array =>
    $t->check($name, $a, 'POST', ($in ?? $base) . '/record-imports/preview', $body($kind, $csv, $more), 200, $check);
$apply = static fn(string $name, string $kind, string $csv, array $decisions, callable $check, array $more = []): array =>
    $t->check($name, $a, 'POST', $base . '/record-imports', $body($kind, $csv, ['decisions' => $decisions, ...$more]), 200, $check);
$outcomes = static fn(array $v): array => array_column($v['results'], 'result', 'row');
$status = static fn(array $v): array => array_column($v['rows'], 'status', 'row');
$contacts = static fn(): array => $t->check('contacts now', $a, 'GET', $base . '/contacts', null, 200)['contacts'];
$items = static fn(): array => $t->check('items now', $a, 'GET', $base . '/items', null, 200)['items'];

$since = (int)$t->check('a date custom field', $a, 'POST', $base . '/custom-fields/contact',
    ['key' => 'since', 'label' => 'Cliente desde', 'type' => 'date'], 201)['id'];
$ana = (int)$t->check('an existing contact', $a, 'POST', $base . '/contacts',
    ['name' => 'Ana Conceição', 'kind' => 'customer', 'email' => 'ana@example.org', 'taxId' => '123.456.789-00'], 201)['id'];

// Windows-1252 with semicolons, as a spreadsheet in Portuguese saves it.
$csv = mb_convert_encoding("Nome;Tipo;E-mail;CPF/CNPJ;Telefone;Cidade;Cliente desde\r\n"
    . "João Álvares;Fornecedor;joao@example.org;00123456000109;+55 21 0000-0000;São Paulo;03/04/2026\r\n"
    . "ANA CONCEICAO;;nova@example.org;12345678900;;Niterói;\r\n"
    . "Ana Conceição;;outra@example.org;999.999.999-99;;;\r\n"
    . "Bad;Amigo;not-an-email;1,23457E+13;;;31/02/2026\r\n"
    . "Joao Alvares;;;;;;\r\n", 'Windows-1252', 'UTF-8');
$seen = $preview('preview reads accents, zeros, dates and look-alikes', 'contacts', $csv, static fn(array $v): bool =>
    $status($v) === [2 => 'new', 3 => 'duplicate', 4 => 'new', 5 => 'invalid', 6 => 'duplicate']
    && $v['mapping'] === ['name' => 0, 'kind' => 1, 'email' => 2, 'taxId' => 3, 'phone' => 4, 'billing.city' => 5, 'custom_' . $since => 6]
    && $v['decimal'] === ',' && $v['totals'] === ['new' => 2, 'duplicate' => 2, 'imported' => 0, 'invalid' => 1]);
$t->record('nothing was saved by the preview', count($contacts()) === 1, 'one contact');
[, $match, , $bad, $twin] = $seen['rows'];
$t->record('the same document in another format is the same person', $match['matches'][0]['id'] === $ana
    && $match['matches'][0]['by'] === 'taxId'
    && array_column($match['matches'][0]['changes'], 'to', 'field') === ['name' => 'ANA CONCEICAO', 'email' => 'nova@example.org', 'taxId' => '12345678900', 'billing.city' => 'Niterói'], 'match');
$t->record('another document is another person, even with the same name', $seen['rows'][2]['matches'] === [], 'no match');
$t->record('a row above in the file is named', $twin['sameAsRow'] === 2 && $twin['matches'] === [], 'row 2');
$t->record('every problem of a row is listed', array_column($bad['errors'], 'code', 'field')
    === ['kind' => 'invalid_contact_kind', 'email' => 'invalid_email', 'taxId' => 'number_lost_digits', 'custom_' . $since => 'invalid_custom_field_value'], json_encode($bad['errors']));

$plan = [['row' => 2, 'action' => 'create'], ['row' => 3, 'action' => 'skip'], ['row' => 4, 'action' => 'create'],
    ['row' => 5, 'action' => 'create'], ['row' => 6, 'action' => 'create', 'seen' => []]];
$apply('each row does what was decided', 'contacts', $csv, $plan, static fn(array $v): bool =>
    $outcomes($v) === [2 => 'created', 3 => 'skipped', 4 => 'created', 5 => 'rejected', 6 => 'created']);
$now = $contacts();
$joao = array_values(array_filter($now, static fn(array $c): bool => $c['name'] === 'João Álvares'))[0] ?? [];
$t->record('values arrive exact', count($now) === 4 && $joao['tax_id'] === '00123456000109' && $joao['kind'] === 'vendor'
    && $joao['profile']['phone'] === '+55 21 0000-0000' && $joao['profile']['billingAddress']['city'] === 'São Paulo'
    && $joao['custom_fields'][$since] === '2026-04-03', json_encode($joao));
$t->record('a skipped look-alike is untouched', array_values(array_filter($now, static fn(array $c): bool => $c['id'] === $ana))[0]['email'] === 'ana@example.org', 'email');

// The same file again, and the first rows of an interrupted import.
$preview('the same file shows what is done', 'contacts', $csv, static fn(array $v): bool =>
    $status($v) === [2 => 'imported', 3 => 'duplicate', 4 => 'imported', 5 => 'invalid', 6 => 'imported']);
$apply('sending the same decisions again creates nothing', 'contacts', $csv, $plan, static fn(array $v): bool =>
    $outcomes($v) === [2 => 'skipped', 3 => 'skipped', 4 => 'skipped', 5 => 'rejected', 6 => 'skipped']);
$t->record('still four contacts', count($contacts()) === 4, 'count');
$race = "name,email\nRace One,race@example.org\n";
$payload = $body('contacts', $race, ['decisions' => [['row' => 2, 'action' => 'create', 'seen' => []]]]);
$t->parallel(['user' => $a, 'method' => 'POST', 'path' => $base . '/record-imports', 'data' => $payload],
    ['user' => $a, 'method' => 'POST', 'path' => $base . '/record-imports', 'data' => $payload]);
$t->record('two simultaneous confirmations create one contact',
    count(array_filter($contacts(), static fn(array $c): bool => $c['name'] === 'Race One')) <= 1, 'at most one');
$apply('and a repeat finishes it', 'contacts', $race, $payload['decisions'], static fn(array $v): bool =>
    in_array($v['results'][0]['result'], ['created', 'skipped'], true));
$t->record('exactly one', count(array_filter($contacts(), static fn(array $c): bool => $c['name'] === 'Race One')) === 1, 'one');

// Update only by choice, only what the sheet has, only the record that was shown.
$update = ['row' => 3, 'action' => 'update', 'id' => $ana, 'fingerprint' => $match['matches'][0]['fingerprint']];
$apply('an update needs a record that matches', 'contacts', $csv, [['id' => (int)$joao['id'], ...array_diff_key($update, ['id' => 0])]],
    static fn(array $v): bool => $v['results'][0]['error'] === 'record_not_matched');
$t->check('someone changes the contact', $a, 'PUT', $base . '/contacts/' . $ana, ['name' => 'Ana Conceição', 'kind' => 'both',
    'email' => 'ana@example.org', 'taxId' => '123.456.789-00', 'profile' => ['phone' => '1234']], 200);
$apply('a stale preview replaces nothing', 'contacts', $csv, [$update], static fn(array $v): bool => $v['results'][0]['error'] === 'record_changed');
$fresh = $preview('a new preview', 'contacts', $csv, static fn(array $v): bool => true)['rows'][1]['matches'][0];
$apply('the chosen update is saved', 'contacts', $csv, [['fingerprint' => $fresh['fingerprint']] + $update],
    static fn(array $v): bool => $v['results'][0]['result'] === 'updated');
$saved = array_values(array_filter($contacts(), static fn(array $c): bool => $c['id'] === $ana))[0];
$t->record('empty cells erase nothing', $saved['email'] === 'nova@example.org' && $saved['kind'] === 'both'
    && $saved['profile']['phone'] === '1234' && $saved['profile']['billingAddress']['city'] === 'Niterói', json_encode($saved));
$t->check('a look-alike appears after the preview', $a, 'POST', $base . '/contacts', ['name' => 'Late Twin', 'kind' => 'customer'], 201);
$apply('the row is not created over it', 'contacts', "name\nLate Twin\n", [['row' => 2, 'action' => 'create', 'seen' => []]],
    static fn(array $v): bool => $v['results'][0]['error'] === 'record_appeared');

// Items: prices with decimal comma, the code is the identity.
$sheet = "Código;Produto;Tipo;Preço;Preço de venda;Unidade;Ativo\n0007;Café;Produto;1.234,50;0;kg;Sim\nSRV;Conserto;Serviço;10.50;;;\n"
    . "0007;Outro;Produto;1,00;;;\nOLD;Antigo;Produto;5;;;Não\nNOP;Sem preço;;;;;\n";
$preview('items preview', 'items', $sheet, static fn(array $v): bool =>
    $status($v) === [2 => 'new', 3 => 'invalid', 4 => 'duplicate', 5 => 'new', 6 => 'invalid']
    && $v['rows'][1]['errors'] === [['field' => 'unitPrice', 'code' => 'invalid_unit_price']]
    && $v['rows'][4]['errors'] === [['field' => 'unitPrice', 'code' => 'required']]);
$apply('items are created', 'items', $sheet, [['row' => 2, 'action' => 'create'], ['row' => 4, 'action' => 'create'], ['row' => 5, 'action' => 'create']],
    static fn(array $v): bool => $outcomes($v) === [2 => 'created', 4 => 'rejected', 5 => 'created'] && $v['results'][1]['error'] === 'sku_conflict');
$byCode = array_column($items(), null, 'sku');
$t->record('prices are exact and the archived one is inactive', $byCode['0007']['unit_price_minor'] === 123450
    && $byCode['0007']['sale_price_minor'] === 0 && $byCode['0007']['purchase_price_minor'] === null
    && $byCode['0007']['unit_label'] === 'kg' && $byCode['OLD']['active'] === false && count($byCode) === 2, json_encode($byCode));
$again = "Código;Produto;Preço de compra\n0007;Café;800,00\n";
$found = $preview('an update may leave the price out', 'items', $again, static fn(array $v): bool => $status($v) === [2 => 'duplicate']
    && array_column($v['rows'][0]['matches'][0]['changes'], 'field') === ['purchasePrice'])['rows'][0]['matches'][0];
$apply('only the purchase price changes', 'items', $again, [['row' => 2, 'action' => 'update', 'id' => $found['id'], 'fingerprint' => $found['fingerprint']]],
    static fn(array $v): bool => $outcomes($v) === [2 => 'updated']);
$cafe = array_column($items(), null, 'sku')['0007'];
$t->record('the other prices stay', $cafe['purchase_price_minor'] === 80000 && $cafe['unit_price_minor'] === 123450 && $cafe['sale_price_minor'] === 0, json_encode($cafe));

// Export: the same format, safe to open, and importing it back changes nothing.
$t->check('a name a spreadsheet would run', $a, 'POST', $base . '/contacts', ['name' => '=HYPERLINK("http://example.org")', 'kind' => 'customer'], 201);
foreach (['contacts', 'items'] as $kind) {
    $file = $t->requestImage($a, $base . '/record-exports/' . $kind);
    $t->record('export ' . $kind, $file['code'] === 200 && str_starts_with($file['body'], "\u{FEFF}"), 'status ' . $file['code']);
    $t->record('no cell starts a formula in ' . $kind, preg_match('/(?:^|;|,)"\s*[=+@-]/m', $file['body']) === 0, 'neutralized');
    $preview('the exported ' . $kind . ' match themselves', $kind, $file['body'], static fn(array $v): bool => $v['rows'] !== []
        && array_filter($v['rows'], static fn(array $row): bool => $row['errors'] !== [] || $row['matches'] === []
            || !in_array([], array_column($row['matches'], 'changes'), true)) === []);
    $empty = $t->requestImage($a, $base . '/record-exports/' . $kind . '?template=1');
    $t->record('template of ' . $kind . ' has only headings', $empty['code'] === 200 && substr_count($empty['body'], "\r\n") === 1, 'one line');
}

// Limits and bad requests.
$refuse = static fn(string $name, array $data, string $code, string $path = '/record-imports/preview'): array =>
    $t->check($name, $a, 'POST', $base . $path, $data, 422, $error($code));
$refuse('more than 2000 rows', $body('contacts', "name\n" . str_repeat("A\n", 2001)), 'sheet_too_many_rows');
$refuse('more than 1 MiB', $body('contacts', str_repeat('a', 1048577)), 'sheet_too_large');
$refuse('an XLSX file', $body('contacts', "PK\x03\x04"), 'sheet_not_csv');
$refuse('an unknown kind', $body('invoices', $race), 'invalid_record_kind');
$refuse('an unknown column', $body('contacts', $race, ['mapping' => ['name' => 9]]), 'invalid_sheet_mapping');
$refuse('another file than the preview', ['sha256' => str_repeat('0', 64)] + $payload, 'sheet_changed', '/record-imports');
$refuse('a decision for a row that does not exist', ['decisions' => [['row' => 99, 'action' => 'create']]] + $payload, 'invalid_sheet_decisions', '/record-imports');

// Roles and workspaces.
$preview('another workspace does not see these contacts', 'contacts', $csv, static fn(array $v): bool =>
    array_merge(...array_column($v['rows'], 'matches')) === [] && !str_contains(json_encode($v['fields']), 'Cliente desde'), [], $other);
foreach (['/record-imports/preview', '/record-imports'] as $path) {
    $t->check('outsider: ' . $path, $b, 'POST', $base . $path, $payload, 404, $error('space_not_found'));
}
$t->check('outsider: export', $b, 'GET', $base . '/record-exports/contacts', null, 404, $error('space_not_found'));
$t->check('add a viewer', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 201);
foreach (['/record-imports/preview', '/record-imports'] as $path) {
    $t->check('viewer cannot import: ' . $path, $b, 'POST', $base . $path, $payload, 403, $error('permission_denied'));
}
$t->record('a viewer exports what a viewer reads', $t->requestImage($b, $base . '/record-exports/items')['code'] === 200, '200');
$t->check('unknown export', $a, 'GET', $base . '/record-exports/invoices', null, 422, $error('invalid_record_kind'));
$t->finish();
