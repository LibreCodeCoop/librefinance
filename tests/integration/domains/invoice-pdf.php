<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/** Customer PDF of sales invoices (#606): content, immutable versions, language, cancellation, portal and access. */
require_once dirname(__DIR__, 5) . '/lib/base.php';
require_once dirname(__DIR__) . '/TestHarness.php';
require_once dirname(__DIR__) . '/fixtures/PdfText.php';
use LibreFinance\Tests\Integration\PdfText;
use LibreFinance\Tests\Integration\TestHarness;

$t = new TestHarness();
$a = 'lfmaintestA';
$b = 'lfmaintestB';
$app = 'librefinance_invoicing';
$tag = strtoupper(bin2hex(random_bytes(4)));
$code = static fn(string $expected): callable => static fn(array $r): bool => ($r['error'] ?? null) === $expected;
$id = (int)$t->check('create the workspace', $a, 'POST', '/spaces',
    ['name' => 'PDF ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$base = '/spaces/' . $id;
$t->check('discover the invoicing module', $a, 'GET', $base . '/modules', null, 200);
$pdf = static function (string $name, string $user, string $path, int $expected = 200) use ($t): string {
    $r = $t->requestImage($user, $path);
    $ok = $r['code'] === $expected && ($expected !== 200 || (str_starts_with($r['body'], '%PDF-')
        && str_starts_with($r['contentType'], 'application/pdf') && $r['cacheControl'] === ['private, no-store']));
    $t->record($name, $ok, 'HTTP ' . $r['code'] . ' ' . $r['contentType'], $ok ? [] : ['body' => substr($r['body'], 0, 300)]);
    return $r['body'];
};
$has = static function (string $name, string $text, array $present, array $absent = []) use ($t): void {
    $missing = array_filter($present, static fn(string $s): bool => !str_contains($text, $s));
    $extra = array_filter($absent, static fn(string $s): bool => str_contains($text, $s));
    $t->record($name, $missing === [] && $extra === [], 'missing ' . json_encode(array_values($missing), JSON_UNESCAPED_UNICODE)
        . ' unexpected ' . json_encode(array_values($extra), JSON_UNESCAPED_UNICODE));
};

$customer = (int)$t->check('a customer with accents and markup in the name', $a, 'POST', $base . '/contacts',
    ['name' => 'Açúcar & Cia <b>Ωmega</b> Жук', 'kind' => 'customer', 'email' => 'cliente@example.test',
        'profile' => ['billingAddress' => ['line1' => 'Rua das Acácias, 10', 'city' => 'São João', 'country' => 'BR']]], 201)['id'];
$other = (int)$t->check('another customer', $a, 'POST', $base . '/contacts',
    ['name' => 'Outro cliente ' . $tag, 'kind' => 'customer'], 201)['id'];
$vat = (int)$t->checkModule('a tax rule', $a, $app, 'POST', $base . '/tax-rules', ['code' => 'VAT', 'label' => 'VAT sintético 20%',
    'country' => 'BR', 'kind' => 'vat', 'rateBps' => 2000, 'inclusive' => false, 'validFrom' => '2026-01-01',
    'validThrough' => null, 'sourceRef' => 'synthetic:pdf'], 201)['id'];
$invoice = static function (string $number, int $contact, array $lines) use ($t, $a, $app, $base): int {
    return (int)$t->checkModule('draft ' . $number, $a, $app, 'POST', $base . '/invoices', ['number' => $number, 'kind' => 'invoice',
        'contactId' => $contact, 'issueOn' => '2026-12-05', 'dueOn' => '2027-01-04', 'country' => 'BR', 'lines' => $lines], 201)['id'];
};
$lines = [
    ['description' => 'Consultoria <img src="http://127.0.0.1/lf-external.png"> ação', 'quantity' => 3, 'unitPriceMinor' => 123456,
        'discountMinor' => 368, 'taxRuleIds' => [$vat]],
    ['description' => "Suporte técnico", 'quantity' => 1000, 'unitPriceMinor' => 101],
];
$first = $invoice('FAT-' . $tag, $customer, $lines);
$path = $base . '/invoices/' . $first;

// --- draft ---
$preview = $pdf('preview a draft without an issuer', $a, $path . '/pdf-preview');
// 3 x 1234.56 = 3703.68; less 3.68 = 3700.00; 20% = 740.00; plus 1010.00 = 5450.00
$has('the draft is marked and exact', PdfText::of($preview), ['RASCUNHO', 'BRL 1.234,56', 'BRL -3,68', 'BRL 740,00', 'BRL 5.450,00',
    '05/12/2026', '04/01/2027', 'não é um documento fiscal brasileiro', 'Açúcar & Cia <b>Ωmega</b> Жук', 'São João'], ['CANCELADA']);
$has('markup of users is printed, never loaded', PdfText::of($preview), ['http://127.0.0.1/lf-external.png']);
$t->record('no address and no script inside the PDF', !str_contains($preview, '/URI') && !str_contains($preview, '/JavaScript'), '');
$english = PdfText::of($pdf('preview it in English', $a, $path . '/pdf-preview?language=en'));
$has('numbers and dates follow the language', $english, ['DRAFT', 'BRL 1,234.56', 'BRL 5,450.00', '5 Dec 2026', '4 Jan 2027',
    'not a Brazilian tax document']);
$t->check('an unknown language is refused', $a, 'GET', $path . '/pdf-preview?language=xx', null, 422, $code('invalid_document_language'));
$t->check('a draft has no version', $a, 'GET', $path . '/pdfs', null, 200, static fn(array $r): bool => $r['versions'] === []
    && $r['language'] === 'pt_BR' && $r['contactLanguage'] === null);
$t->check('a draft cannot become a customer document', $a, 'POST', $path . '/pdfs', [], 409, $code('invoice_not_issued'));

// --- settings ---
$settings = $base . '/document-settings';
$t->check('default settings', $a, 'GET', $settings, null, 200, static fn(array $r): bool => $r['language'] === 'pt_BR'
    && $r['companyId'] === null && $r['notes'] === null && $r['bank']['iban'] === null);
$t->check('a wrong IBAN is refused', $a, 'PUT', $settings, ['language' => 'pt_BR', 'bank' => ['iban' => 'GB82 WEST 1234 5698 7654 33']],
    422, $code('invalid_document_iban'));
$t->check('a wrong SWIFT is refused', $a, 'PUT', $settings, ['language' => 'pt_BR', 'bank' => ['swift' => 'ABC']], 422,
    $code('invalid_document_swift'));
$t->check('an unknown company is refused', $a, 'PUT', $settings, ['language' => 'pt_BR', 'companyId' => 999999999], 404, $code('company_not_found'));
$t->check('without an issuer no version is made', $a, 'POST', $base . '/invoices/' . $first . '/issue', [], 200);
$t->check('the issuer is required', $a, 'POST', $path . '/pdfs', [], 409, $code('invoice_pdf_issuer_required'));
$company = (int)$t->check('the issuer company', $a, 'POST', $base . '/companies', ['legalName' => 'Emissora Sintética Ltda',
    'country' => 'BR', 'taxId' => '11222333000181', 'profile' => ['addressLine1' => 'Av. Central, 1', 'city' => 'Niterói', 'region' => 'RJ']], 201)['id'];
$t->check('save the settings', $a, 'PUT', $settings, ['language' => 'pt_BR', 'companyId' => $company, 'bank' => ['holder' => 'Emissora',
    'iban' => 'gb82west12345698765432', 'swift' => 'deutdeff'], 'notes' => "Obrigado!\nPrazo: 30 dias", 'footer' => 'Rodapé'], 200,
    static fn(array $r): bool => $r['bank']['iban'] === 'GB82 WEST 1234 5698 7654 32' && $r['bank']['swift'] === 'DEUTDEFF');

// --- versions ---
$made = $t->check('make the first version', $a, 'POST', $path . '/pdfs', [], 201, static fn(array $r): bool => $r['created'] === true
    && $r['version']['version'] === 1 && $r['version']['documentStatus'] === 'issued' && $r['version']['outdated'] === false && $r['warnings'] === []);
$t->check('the same data makes no other version', $a, 'POST', $path . '/pdfs', [], 201,
    static fn(array $r): bool => $r['created'] === false && $r['version']['version'] === 1);
$v1 = $pdf('download the first version', $a, $path . '/pdfs/1');
$has('the version has issuer, payment details and notes', PdfText::of($v1), ['Emissora Sintética Ltda', 'Niterói - RJ', 'GB82 WEST 1234 5698 7654 32',
    'DEUTDEFF', 'Prazo: 30 dias', 'Rodapé', 'Versão: 1', 'BRL 5.450,00', 'não é um documento fiscal brasileiro'], ['RASCUNHO', 'CANCELADA']);
$t->record('without a logo there is no image', !str_contains($v1, '/Subtype /Image'), '');
$t->check('upload its logo', $a, 'POST', $base . '/companies/' . $company . '/logo',
    ['imageBase64' => trim((string)file_get_contents(dirname(__DIR__) . '/fixtures/logo-valid.b64'))], 200);
$second = $invoice('FAT2-' . $tag, $customer, $lines);
$t->check('issue it with the issuer registered', $a, 'POST', $base . '/invoices/' . $second . '/issue', [], 200);
$t->check('rename the issuer afterwards', $a, 'PUT', $base . '/companies/' . $company, ['legalName' => 'Nome Novo SA', 'country' => 'BR',
    'taxId' => '11222333000181', 'active' => true], 200);
$t->check('rename the customer afterwards', $a, 'PUT', $base . '/contacts/' . $customer, ['name' => 'Cliente renomeado', 'kind' => 'customer', 'active' => true], 200);
$t->check('a PDF made later', $a, 'POST', $base . '/invoices/' . $second . '/pdfs', ['language' => 'en', 'notes' => '', 'footer' => ''], 201);
$withLogo = $pdf('download it', $a, $base . '/invoices/' . $second . '/pdfs/1');
$t->record('it has the logo', str_contains($withLogo, '/Subtype /Image'), '');
$has('it keeps both parties of the issue date', PdfText::of($withLogo),
    ['Emissora Sintética Ltda', 'Ωmega', 'Invoice'], ['Nome Novo SA', 'Cliente renomeado', 'Obrigado!', 'Rodapé']);
$t->check('the customer language', $a, 'PUT', $base . '/contacts/' . $customer . '/document-language', ['language' => 'en'], 200,
    static fn(array $r): bool => $r['language'] === 'en');
$t->check('it is the one a new version uses', $a, 'POST', $path . '/pdfs', [], 201, static fn(array $r): bool => $r['created'] === true
    && $r['version']['version'] === 2 && $r['version']['language'] === 'en');
$t->record('the first version did not change', $pdf('download the first version again', $a, $path . '/pdfs/1') === $v1, '');
$t->check('an unknown version', $a, 'GET', $path . '/pdfs/9', null, 404, $code('invoice_pdf_not_found'));

// --- a long invoice, a payment and a cancellation ---
$many = [];
for ($i = 1; $i <= 80; $i++) {
    $many[] = ['description' => 'Item ' . $i . ' ' . str_repeat('descrição ', 8), 'quantity' => 1, 'unitPriceMinor' => 1000 + $i];
}
$long = $invoice('LONGA-' . $tag, $other, $many);
$t->check('issue the long invoice', $a, 'POST', $base . '/invoices/' . $long . '/issue', [], 200);
$t->check('its PDF', $a, 'POST', $base . '/invoices/' . $long . '/pdfs', [], 201);
$bytes = $pdf('download it', $a, $base . '/invoices/' . $long . '/pdfs/1');
$text = PdfText::of($bytes);
$order = strpos($text, 'Item 1 ') < strpos($text, 'Item 40 ') && strpos($text, 'Item 40 ') < strpos($text, 'Item 80 ');
$t->record('all items in order over several pages', $order && preg_match_all('#/Type /Page\b(?!s)#', $bytes) > 2, '');
$has('the total closes the long invoice', $text, ['BRL 832,40', 'Item 80 ']);
$accounts = $t->check('read the chart', $a, 'GET', $base . '/accounts', null, 200)['accounts'];
$chart = array_column($accounts, 'id', 'code');
$t->checkModule('receive part of it', $a, $app, 'POST', $base . '/invoices/' . $long . '/cash-payments', ['bankAccountId' => (int)$chart['1000'],
    'counterAccountId' => (int)$chart['4000'], 'amountMinor' => 3240, 'paidOn' => '2026-12-20', 'operationKey' => 'pdf-payment-' . $tag], 201);
$t->check('the version made before the payment is outdated', $a, 'GET', $base . '/invoices/' . $long . '/pdfs', null, 200,
    static fn(array $r): bool => $r['versions'][0]['outdated'] === true);
$t->check('a new one', $a, 'POST', $base . '/invoices/' . $long . '/pdfs', [], 201, static fn(array $r): bool => $r['version']['version'] === 2);
$has('shows the paid and the open amount', PdfText::of($pdf('download the new one', $a, $base . '/invoices/' . $long . '/pdfs/2')),
    ['BRL 32,40', 'BRL 800,00']);

// --- portal ---
$portal = '/portal/spaces/' . $id . '/contacts/' . $customer . '/documents';
$t->check('no grant, no PDF', $b, 'GET', $portal . '/' . $first . '/pdf', null, 404, $code('portal_grant_not_found'));
$t->check('grant the portal', $a, 'POST', $base . '/portal-grants', ['uid' => $b, 'contactId' => $customer], 201);
$t->check('the portal lists the version', $b, 'GET', $portal, null, 200, static fn(array $r): bool =>
    (array_column($r['documents'], 'pdfVersion', 'id')[$first] ?? null) === 2);
$t->record('the customer downloads the latest version', $pdf('portal download', $b, $portal . '/' . $first . '/pdf')
    === $pdf('staff download', $a, $path . '/pdfs/2'), '');
$t->check('not the invoice of another customer', $b, 'GET', $portal . '/' . $long . '/pdf', null, 404, $code('portal_document_not_found'));
$version = (int)$t->checkModule('read the version', $a, $app, 'GET', $path, null, 200)['invoice']['version'];
$t->checkModule('cancel the first invoice', $a, $app, 'POST', $path . '/cancel', ['expectedVersion' => $version, 'reason' => 'Synthetic'], 200);
$t->check('the unmarked version leaves the portal', $b, 'GET', $portal . '/' . $first . '/pdf', null, 404, $code('invoice_pdf_not_found'));
$t->check('make the cancelled version', $a, 'POST', $path . '/pdfs', ['language' => 'pt_BR'], 201,
    static fn(array $r): bool => $r['version']['documentStatus'] === 'cancelled');
$has('it is marked and has nothing to pay', PdfText::of($pdf('portal download of it', $b, $portal . '/' . $first . '/pdf')),
    ['CANCELADA', 'Não pague', 'BRL 0,00'], ['GB82 WEST', 'Como pagar']);

// --- purchases, files and access ---
$bill = (int)$t->checkModule('a purchase', $a, $app, 'POST', $base . '/invoices', ['number' => 'B-' . $tag, 'kind' => 'bill',
    'contactId' => (int)$t->check('a supplier', $a, 'POST', $base . '/contacts', ['name' => 'Fornecedor', 'kind' => 'vendor'], 201)['id'],
    'issueOn' => '2026-12-05', 'dueOn' => '2026-12-05', 'country' => 'BR', 'lines' => [['description' => 'x', 'quantity' => 1, 'unitPriceMinor' => 1]]], 201)['id'];
$t->check('has no customer PDF', $a, 'GET', $base . '/invoices/' . $bill . '/pdfs', null, 409, $code('invoice_pdf_sales_only'));
$t->check('saving needs a folder', $a, 'POST', $path . '/pdfs/1/file', [], 422, $code('file_root_not_configured'));
$dir = 'lf-evidence-dir-' . strtolower($tag);
$t->davMkcol($a, $dir);
$root = $t->davFileIdAt($a, $dir);
$t->check('choose the folder', $a, 'PUT', $base . '/file-layouts/sales_invoice', ['template' => 'Faturas/{year}/{document_number} {number}', 'rootFileId' => $root], 200);
$t->check('save the first version there', $a, 'POST', $path . '/pdfs/1/file', [], 201,
    static fn(array $r): bool => $r['path'] === '/' . $dir . '/Faturas/2026/FAT-' . $tag . ' v1.pdf');
$t->davDeleteDir($a, $dir);

foreach ([['GET', $path . '/pdfs'], ['GET', $path . '/pdfs/1'], ['GET', $path . '/pdf-preview'], ['POST', $path . '/pdfs'],
    ['POST', $path . '/pdfs/1/file'], ['GET', $settings]] as [$method, $url]) {
    $t->check('outsider: ' . $method . ' ' . substr($url, strlen($base)), $b, $method, $url, $method === 'GET' ? null : [], 404, $code('space_not_found'));
}
$t->check('outsider cannot change the settings', $b, 'PUT', $settings, ['language' => 'en'], 404, $code('space_not_found'));
$t->check('add a viewer', $a, 'POST', $base . '/members', ['uid' => $b, 'role' => 'viewer'], 200);
$t->check('a viewer reads the versions', $b, 'GET', $path . '/pdfs', null, 200);
$t->check('a viewer makes no version', $b, 'POST', $path . '/pdfs', [], 403, $code('permission_denied'));
$t->check('a viewer changes no settings', $b, 'PUT', $settings, ['language' => 'en'], 403, $code('permission_denied'));
$t->check('a viewer changes no customer language', $b, 'PUT', $base . '/contacts/' . $customer . '/document-language', ['language' => 'en'], 403,
    $code('permission_denied'));
$foreign = (int)$t->check('another workspace', $a, 'POST', '/spaces', ['name' => 'PDF other ' . $tag, 'kind' => 'organization', 'currency' => 'BRL'], 201)['id'];
$t->check('discover its modules', $a, 'GET', '/spaces/' . $foreign . '/modules', null, 200);
$t->check('an invoice is not found through another workspace', $a, 'GET', '/spaces/' . $foreign . '/invoices/' . $first . '/pdfs/1', null, 404, $code('invoice_not_found'));
$t->finish();
