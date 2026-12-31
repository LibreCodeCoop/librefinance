<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Documents;

/**
 * HTML of a sales invoice for PdfRenderer. Pure: it receives everything that is printed and reads nothing, so
 * the same data always gives the same page. Every user text goes through DocumentText::html().
 */
final class InvoicePdfTemplate {
    private const WORDS = [
        'pt_BR' => [
            'title' => 'Fatura', 'number' => 'Número', 'issued' => 'Emissão', 'due' => 'Vencimento',
            'from' => 'Emitente', 'to' => 'Cliente', 'item' => 'Descrição', 'quantity' => 'Qtd.',
            'price' => 'Preço unitário', 'discount' => 'Desconto', 'tax' => 'Impostos', 'amount' => 'Valor',
            'items' => 'Itens', 'discounts' => 'Descontos', 'net' => 'Valor antes dos impostos',
            'taxes' => 'Impostos', 'withheld' => 'Retenções', 'total' => 'Total', 'paid' => 'Pago',
            'open' => 'Valor a pagar', 'payment' => 'Como pagar', 'pix' => 'Pix copia e cola', 'boleto' => 'Linha digitável do boleto',
            'charge' => 'Valor da cobrança', 'transfer' => 'Transferência bancária', 'holder' => 'Titular', 'bank' => 'Banco',
            'iban' => 'IBAN', 'account' => 'Conta', 'swift' => 'SWIFT/BIC', 'details' => 'Outros dados', 'notes' => 'Observações',
            'draft' => 'RASCUNHO', 'draftNote' => 'Rascunho para conferência. Este documento ainda não foi emitido.',
            'cancelled' => 'CANCELADA', 'cancelledNote' => 'Esta fatura foi cancelada. Não pague.',
            'paidNote' => 'Esta fatura está paga.', 'taxId' => 'CNPJ/CPF ou identificação fiscal',
            'municipal' => 'Inscrição municipal', 'state' => 'Inscrição estadual', 'version' => 'Versão', 'page' => 'Página {n} de {total}',
            'disclaimer' => 'Este documento não é um documento fiscal brasileiro e não substitui a nota fiscal.',
        ],
        'en' => [
            'title' => 'Invoice', 'number' => 'Number', 'issued' => 'Issue date', 'due' => 'Due date',
            'from' => 'From', 'to' => 'Bill to', 'item' => 'Description', 'quantity' => 'Qty',
            'price' => 'Unit price', 'discount' => 'Discount', 'tax' => 'Taxes', 'amount' => 'Amount',
            'items' => 'Items', 'discounts' => 'Discounts', 'net' => 'Amount before taxes',
            'taxes' => 'Taxes', 'withheld' => 'Withheld', 'total' => 'Total', 'paid' => 'Paid',
            'open' => 'Amount due', 'payment' => 'How to pay', 'pix' => 'Pix code (copy and paste)', 'boleto' => 'Boleto payment line',
            'charge' => 'Charge amount', 'transfer' => 'Bank transfer', 'holder' => 'Account holder', 'bank' => 'Bank',
            'iban' => 'IBAN', 'account' => 'Account number', 'swift' => 'SWIFT/BIC', 'details' => 'Other details', 'notes' => 'Notes',
            'draft' => 'DRAFT', 'draftNote' => 'Draft for review. This document has not been issued yet.',
            'cancelled' => 'CANCELLED', 'cancelledNote' => 'This invoice was cancelled. Do not pay it.',
            'paidNote' => 'This invoice is paid.', 'taxId' => 'Tax ID',
            'municipal' => 'Municipal registration', 'state' => 'State registration', 'version' => 'Version', 'page' => 'Page {n} of {total}',
            'disclaimer' => 'This document is not a Brazilian tax document (nota fiscal) and does not replace one.',
        ],
    ];
    /** Rows per table: very long tables are split so each part is laid out alone. */
    private const ROWS_PER_TABLE = 40;

    public static function word(string $language, string $key): string {
        return self::WORDS[$language][$key];
    }

    /**
     * @param array<string,mixed> $m printed data, see InvoicePdfService::model()
     */
    public static function html(array $m, ?string $logoDataUri): string {
        $language = (string)$m['language'];
        $w = self::WORDS[$language];
        $e = DocumentText::html(...);
        $money = static fn(int $minor): string => $e(DocumentText::money($minor, (string)$m['currency'], (int)$m['precision'], $language));
        $date = static fn(string $day): string => $e(DocumentText::date($day, $language));
        $draft = $m['status'] === 'draft';
        $cancelled = $m['status'] === 'cancelled';
        $mark = $draft ? $w['draft'] : ($cancelled ? $w['cancelled'] : null);

        $html = '<!DOCTYPE html><html lang="' . ($language === 'pt_BR' ? 'pt-BR' : 'en') . '"><head><meta charset="utf-8"><title>'
            . $e($w['title'] . ' ' . $m['number']) . '</title><style>' . self::css() . '</style></head><body>';
        if ($mark !== null) {
            $html .= '<div class="mark">' . $e($mark) . '</div>';
        }
        $html .= '<div class="foot">' . $e($w['disclaimer']) . ($m['footer'] !== null ? '<br>' . $e($m['footer']) : '') . '</div>';
        if ($mark !== null) {
            $html .= '<p class="notice"><strong>' . $e($mark) . '</strong> ' . $e($draft ? $w['draftNote'] : $w['cancelledNote']) . '</p>';
        }
        $html .= '<table class="head"><tr><td>' . ($logoDataUri !== null
            ? '<img class="logo" src="' . $e($logoDataUri) . '" alt="' . $e($m['issuer']['name']) . '">' : '')
            . '</td><td class="right"><h1>' . $e($w['title']) . ' ' . $e($m['number']) . '</h1>'
            . '<p>' . $e($w['issued']) . ': ' . $date($m['issueOn']) . '<br><strong>' . $e($w['due']) . ': ' . $date($m['dueOn']) . '</strong>'
            . ($m['version'] !== null ? '<br>' . $e($w['version']) . ': ' . (int)$m['version'] : '') . '</p></td></tr></table>';
        $html .= '<table class="parties"><tr><td><h2>' . $e($w['from']) . '</h2>' . self::party($m['issuer'], $w)
            . '</td><td><h2>' . $e($w['to']) . '</h2>' . self::party($m['customer'], $w) . '</td></tr></table>';

        $hasDiscount = array_filter($m['lines'], static fn(array $l): bool => $l['discountMinor'] !== 0) !== [];
        $hasTax = array_filter($m['lines'], static fn(array $l): bool => $l['taxes'] !== []) !== [];
        $columns = '<thead><tr><th style="width:' . (63 - ($hasDiscount ? 15 : 0) - ($hasTax ? 14 : 0)) . '%">' . $e($w['item']) . '</th><th class="num qty">' . $e($w['quantity']) . '</th><th class="num price">'
            . $e($w['price']) . '</th>' . ($hasDiscount ? '<th class="num price">' . $e($w['discount']) . '</th>' : '')
            . ($hasTax ? '<th class="tax">' . $e($w['tax']) . '</th>' : '') . '<th class="num price">' . $e($w['amount']) . '</th></tr></thead>';
        foreach (array_chunk($m['lines'], self::ROWS_PER_TABLE) as $index => $lines) {
            $html .= '<table class="lines' . ($index > 0 ? ' next' : '') . '">' . $columns . '<tbody>';
            foreach ($lines as $line) {
                $html .= '<tr><td>' . $e($line['description']) . '</td><td class="num">' . $e(DocumentText::integer($line['quantity'], $language))
                    . '</td><td class="num">' . $money($line['unitPriceMinor']) . '</td>'
                    . ($hasDiscount ? '<td class="num">' . ($line['discountMinor'] === 0 ? '' : $money(-$line['discountMinor'])) . '</td>' : '')
                    . ($hasTax ? '<td class="tax">' . implode('<br>', array_map($e, $line['taxes'])) . '</td>' : '')
                    . '<td class="num">' . $money($line['totalMinor']) . '</td></tr>';
            }
            $html .= '</tbody></table>';
        }

        $t = $m['totals'];
        $rows = [];
        if ($t['discountMinor'] !== 0) {
            $rows[] = [$w['items'], $t['grossMinor'], ''];
            $rows[] = [$w['discounts'], -$t['discountMinor'], ''];
        }
        if ($t['taxMinor'] !== 0 || $t['withheldMinor'] !== 0) {
            $rows[] = [$w['net'], $t['baseMinor'], ''];
        }
        if ($t['taxMinor'] !== 0) {
            $rows[] = [$w['taxes'], $t['taxMinor'], ''];
        }
        if ($t['withheldMinor'] !== 0) {
            $rows[] = [$w['withheld'], -$t['withheldMinor'], ''];
        }
        $rows[] = [$w['total'], $t['totalMinor'], 'strong'];
        $rows[] = [$w['paid'], $t['paidMinor'], ''];
        $rows[] = [$w['open'], $t['dueMinor'], 'strong due'];
        $html .= '<table class="totals">';
        foreach ($rows as [$label, $amount, $class]) {
            $html .= '<tr class="' . $class . '"><td>' . $e($label) . '</td><td class="num">' . $money($amount) . '</td></tr>';
        }
        $html .= '</table>';

        if (!$draft && !$cancelled && $t['dueMinor'] === 0) {
            $html .= '<p class="notice">' . $e($w['paidNote']) . '</p>';
        }
        if (!$cancelled && $t['dueMinor'] > 0) {
            $html .= self::payment($m['payment'], $w, $e, $money);
        }
        if ($m['notes'] !== null) {
            $html .= '<h2>' . $e($w['notes']) . '</h2><p>' . $e($m['notes']) . '</p>';
        }
        return $html . '</body></html>';
    }

    /** @param array<string,mixed> $party @param array<string,string> $w */
    private static function party(array $party, array $w): string {
        $e = DocumentText::html(...);
        $lines = ['<strong>' . $e($party['name']) . '</strong>'];
        if (($party['tradeName'] ?? null) !== null) {
            $lines[] = $e($party['tradeName']);
        }
        foreach (['taxId' => 'taxId', 'municipalRegistration' => 'municipal', 'stateRegistration' => 'state'] as $field => $word) {
            if (($party[$field] ?? null) !== null) {
                $lines[] = $e($w[$word]) . ': ' . $e($party[$field]);
            }
        }
        foreach ([...$party['address'], ...$party['contact']] as $line) {
            $lines[] = $e($line);
        }
        return '<p>' . implode('<br>', $lines) . '</p>';
    }

    /** @param array<string,mixed> $payment @param array<string,string> $w */
    private static function payment(array $payment, array $w, callable $e, callable $money): string {
        $html = '';
        foreach ($payment['charges'] as $charge) {
            foreach (['pixCopyPaste' => 'pix', 'boletoLine' => 'boleto'] as $field => $word) {
                if ($charge[$field] !== null) {
                    $html .= '<p><strong>' . $e($w[$word]) . '</strong> · ' . $e($w['charge']) . ': ' . $money($charge['amountMinor'])
                        . '<br><span class="code">' . $e($charge[$field]) . '</span></p>';
                }
            }
        }
        $bank = '';
        foreach (['holder', 'bank', 'iban', 'account', 'swift', 'details'] as $field) {
            if (($payment['bank'][$field] ?? null) !== null) {
                $bank .= '<br>' . $e($w[$field]) . ': ' . $e($payment['bank'][$field]);
            }
        }
        if ($bank !== '') {
            $html .= '<p><strong>' . $e($w['transfer']) . '</strong>' . $bank . '</p>';
        }
        return $html === '' ? '' : '<h2>' . $e($w['payment']) . '</h2>' . $html;
    }

    /** The same payment details as plain text. @param array<string,mixed> $payment */
    public static function paymentText(array $payment, string $language, callable $money): string {
        $w = self::WORDS[$language];
        $parts = [];
        foreach ($payment['charges'] as $charge) {
            foreach (['pixCopyPaste' => 'pix', 'boletoLine' => 'boleto'] as $field => $word) {
                if ($charge[$field] !== null) {
                    $parts[] = $w[$word] . ' (' . $money($charge['amountMinor']) . "):\n" . $charge[$field];
                }
            }
        }
        $bank = [];
        foreach (['holder', 'bank', 'iban', 'account', 'swift', 'details'] as $field) {
            if (($payment['bank'][$field] ?? null) !== null) {
                $bank[] = $w[$field] . ': ' . $payment['bank'][$field];
            }
        }
        if ($bank !== []) {
            $parts[] = $w['transfer'] . ":\n" . implode("\n", $bank);
        }
        return implode("\n\n", $parts);
    }

    public static function css(): string {
        return '@page{margin:34pt 40pt 64pt}body{font-family:"DejaVu Sans",sans-serif;font-size:8.5pt;color:#1f2328;margin:0}'
            . 'h1{font-size:15pt;margin:0 0 4pt}h2{font-size:9pt;margin:10pt 0 2pt;color:#4a4f55;page-break-after:avoid}p{margin:0 0 6pt;line-height:1.35}'
            . 'table{width:100%;border-collapse:collapse}td,th{vertical-align:top;text-align:left}.right{text-align:right}'
            . '.head td{padding-bottom:8pt}.logo{max-width:150pt;max-height:58pt}.parties td{width:50%;padding-right:12pt}'
            . '.lines{table-layout:fixed;margin-top:8pt}.lines.next{margin-top:0}.lines th{background:#eef0f2;padding:4pt;font-size:7.5pt}'
            . '.lines td{padding:4pt;border-bottom:.5pt solid #d0d4d9;word-wrap:break-word}.num{text-align:right}'
            . '.lines th.num{text-align:right}.lines .qty{width:7%}.lines .price{width:15%}.lines .tax{width:14%}'
            . '.totals{width:260pt;margin:8pt 0 8pt auto}.totals td{padding:2.5pt 4pt}.strong td{font-weight:bold;border-top:.5pt solid #9aa0a6}'
            . '.due td{font-size:10pt;background:#eef0f2}.notice{border:1pt solid #6b7280;padding:5pt;margin:0 0 8pt}'
            . '.code{font-size:7.5pt;word-wrap:break-word}.foot{position:fixed;bottom:-44pt;left:0;right:90pt;font-size:7pt;color:#4a4f55}'
            . '.mark{position:fixed;top:290pt;left:0;width:100%;text-align:center;font-size:74pt;color:#e9ebee;transform:rotate(-35deg);z-index:-1}';
    }
}
