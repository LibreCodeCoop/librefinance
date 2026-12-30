<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Statements;

use OCA\LibreFinance\Domain\Documents\DocumentText;
use OCA\LibreFinance\Domain\Documents\InvoicePdfTemplate;

/** HTML of the statement PDF and text of its message, in the contact's language. Pure; every text is escaped. */
final class StatementTemplate {
    private const WORDS = [
        'pt_BR' => [
            'title' => 'Extrato de conta', 'file' => 'extrato', 'page' => 'Página {n} de {total}', 'period' => 'Período: {from} a {through}',
            'receivable' => 'Cliente', 'payable' => 'Fornecedor', 'opening' => 'Saldo anterior', 'billed' => 'Cobrado no período',
            'paid' => 'Pago no período', 'closing' => 'Saldo em {through}', 'overdue' => 'Do saldo, vencido', 'date' => 'Data',
            'entry' => 'Lançamento', 'amount' => 'Valor', 'balance' => 'Saldo', 'document' => 'Fatura ou título {number}, vence em {due}',
            'payment' => 'Pagamento de {number}', 'undated_payment' => 'Pago antes da importação de {number}, sem data',
            'open' => 'Em aberto em {through}', 'number' => 'Documento', 'due' => 'Vencimento', 'total' => 'Total', 'settled' => 'Pago',
            'left' => 'Em aberto', 'late' => 'vencido', 'none' => 'Nada em aberto.', 'empty' => 'Não há documentos neste período.',
            'disclaimer' => 'Este extrato mostra os registros desta empresa. Não é um documento fiscal nem um aviso de cobrança.',
            'subject' => 'Extrato de conta de {issuer}',
            'body' => "Olá, {contact}.\n\nSegue o extrato da sua conta de {from} a {through}.\n\n{balances}",
            'none_balance' => 'Não há saldo em aberto.',
        ],
        'en' => [
            'title' => 'Statement of account', 'file' => 'statement', 'page' => 'Page {n} of {total}', 'period' => 'Period: {from} to {through}',
            'receivable' => 'Customer', 'payable' => 'Supplier', 'opening' => 'Previous balance', 'billed' => 'Billed in the period',
            'paid' => 'Paid in the period', 'closing' => 'Balance on {through}', 'overdue' => 'Of which overdue', 'date' => 'Date',
            'entry' => 'Entry', 'amount' => 'Amount', 'balance' => 'Balance', 'document' => 'Invoice or title {number}, due on {due}',
            'payment' => 'Payment of {number}', 'undated_payment' => 'Paid before the import of {number}, no date',
            'open' => 'Open on {through}', 'number' => 'Document', 'due' => 'Due date', 'total' => 'Total', 'settled' => 'Paid',
            'left' => 'Open', 'late' => 'overdue', 'none' => 'Nothing is open.', 'empty' => 'There are no documents in this period.',
            'disclaimer' => 'This statement shows the records of this company. It is not a tax document or a collection notice.',
            'subject' => 'Statement of account from {issuer}',
            'body' => "Hello, {contact}.\n\nHere is the statement of your account from {from} to {through}.\n\n{balances}",
            'none_balance' => 'There is no open balance.',
        ],
    ];
    private const ROWS_PER_TABLE = 40;

    public static function word(string $language, string $key): string {
        return self::WORDS[$language][$key];
    }

    /** @param array<string,mixed> $s @param array<string,mixed> $issuer */
    public static function html(array $s, array $issuer, ?string $logo, string $language): string {
        $e = DocumentText::html(...);
        $day = static fn(string $date): string => DocumentText::date($date, $language);
        $say = static fn(string $key, array $values = []): string => $e(strtr(self::WORDS[$language][$key], $values));
        $dates = ['{from}' => $day($s['from']), '{through}' => $day($s['through'])];
        $html = '<html><head><meta charset="utf-8"><style>' . InvoicePdfTemplate::css() . '.lines .day{width:12%}.lines .value{width:19%}</style></head><body>'
            . '<div class="foot">' . $say('disclaimer') . '</div>'
            . '<table class="head"><tr><td>' . ($logo === null ? '' : '<img class="logo" src="' . $e($logo) . '">') . '</td><td class="right"><h1>'
            . $say('title') . '</h1><p>' . $say('period', $dates) . '</p></td></tr></table>'
            . '<table class="parties"><tr><td><p><strong>' . $e($issuer['name']) . '</strong>'
            . implode('', array_map(static fn(string $line): string => '<br>' . $e($line), [...$issuer['address'], ...$issuer['contact']]))
            . '</p></td><td><h2>' . $say($s['direction']) . '</h2><p><strong>' . $e($s['contactName']) . '</strong></p></td></tr></table>';
        if ($s['accounts'] === []) {
            $html .= '<p>' . $say('empty') . '</p>';
        }
        foreach ($s['accounts'] as $a) {
            $money = static fn(int $minor): string => $e(DocumentText::money($minor, $a['currency'], $a['currencyPrecision'], $language));
            $html .= '<h1>' . $e($a['currency']) . '</h1><table class="totals">';
            foreach (['opening', 'billed', 'paid', 'closing', 'overdue'] as $key) {
                $value = $key === 'paid' ? -$a['paidMinor'] : $a[$key . 'Minor'];
                $html .= '<tr' . ($key === 'closing' ? ' class="strong due"' : '') . '><td>' . $say($key, $dates) . '</td><td class="num">' . $money($value) . '</td></tr>';
            }
            $html .= '</table>';
            $rows = array_map(static fn(array $row): string => '<tr><td>' . $e($day($row['date'])) . '</td><td>'
                . $say($row['type'], ['{number}' => $row['number'], '{due}' => $day($row['dueOn'])]) . '</td><td class="num">' . $money($row['amountMinor'])
                . '</td><td class="num">' . $money($row['balanceMinor']) . '</td></tr>', $a['entries']);
            $html .= self::table('<th class="day">' . $say('date') . '</th><th>' . $say('entry') . '</th><th class="num value">' . $say('amount')
                . '</th><th class="num value">' . $say('balance') . '</th>', $rows);
            $html .= '<h2>' . $say('open', $dates) . '</h2>';
            $rows = array_map(static fn(array $d): string => '<tr><td>' . $e($d['number']) . '</td><td>' . $e($day($d['dueOn']))
                . ($d['overdue'] ? ' (' . $say('late') . ')' : '') . '</td><td class="num">' . $money($d['amountMinor']) . '</td><td class="num">'
                . $money($d['paidMinor']) . '</td><td class="num">' . $money($d['openMinor']) . '</td></tr>', $a['open']);
            $html .= $rows === [] ? '<p>' . $say('none') . '</p>' : self::table('<th>' . $say('number') . '</th><th>' . $say('due')
                . '</th><th class="num value">' . $say('total') . '</th><th class="num value">' . $say('settled') . '</th><th class="num value">'
                . $say('left') . '</th>', $rows);
        }
        return $html . '</body></html>';
    }

    /** @param array<string,mixed> $s @return array{subject:string,body:string} */
    public static function message(array $s, string $issuer, string $language): array {
        $w = self::WORDS[$language];
        $balances = [];
        foreach ($s['accounts'] as $a) {
            if ($a['closingMinor'] !== 0) {
                $balances[] = strtr($w['closing'], ['{through}' => DocumentText::date($s['through'], $language)]) . ': '
                    . DocumentText::money($a['closingMinor'], $a['currency'], $a['currencyPrecision'], $language);
            }
        }
        $values = ['{issuer}' => $issuer, '{contact}' => $s['contactName'], '{from}' => DocumentText::date($s['from'], $language),
            '{through}' => DocumentText::date($s['through'], $language), '{balances}' => $balances === [] ? $w['none_balance'] : implode("\n", $balances)];
        return ['subject' => mb_substr(trim((string)preg_replace('/[\p{Cc}\s]+/u', ' ', strtr($w['subject'], $values))), 0, 250),
            'body' => strtr($w['body'], $values)];
    }

    /** Long lists in tables laid out one at a time. @param list<string> $rows */
    private static function table(string $head, array $rows): string {
        $html = '';
        foreach (array_chunk($rows, self::ROWS_PER_TABLE) as $index => $chunk) {
            $html .= '<table class="lines' . ($index > 0 ? ' next' : '') . '"><thead><tr>' . $head . '</tr></thead><tbody>' . implode('', $chunk) . '</tbody></table>';
        }
        return $html;
    }
}
