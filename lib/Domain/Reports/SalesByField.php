<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Reports;

/**
 * Totals of sales invoices grouped by the value of one field. Every total is the sum of the rows
 * of its group, so the report and its detail can never disagree.
 */
final class SalesByField {
    /**
     * What one invoice adds to the period.
     *
     * @param array{id:int,number:string,contactId:?int,currency:string,status:string,issueOn:string,dueOn:string,totalMinor:int,paidMinor:int,value:string|int|bool|null} $invoice
     * @return array<string,mixed>
     */
    public static function row(array $invoice, int $receivedMinor, string $from, string $through, string $today): array {
        $inPeriod = $invoice['issueOn'] >= $from && $invoice['issueOn'] <= $through;
        $cancelled = $invoice['status'] === 'cancelled';
        $open = $inPeriod && !$cancelled ? $invoice['totalMinor'] - $invoice['paidMinor'] : 0;
        return ['invoiceId' => $invoice['id'], 'number' => $invoice['number'], 'contactId' => $invoice['contactId'],
            'currency' => $invoice['currency'], 'status' => $invoice['status'], 'issueOn' => $invoice['issueOn'],
            'dueOn' => $invoice['dueOn'], 'value' => $invoice['value'],
            'invoicedMinor' => $inPeriod && !$cancelled ? $invoice['totalMinor'] : 0,
            'cancelledMinor' => $inPeriod && $cancelled ? $invoice['totalMinor'] : 0,
            'receivedMinor' => $receivedMinor, 'openMinor' => $open,
            'overdueMinor' => $invoice['dueOn'] < $today ? $open : 0];
    }

    /**
     * One group per value and currency; invoices without a value come last.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    public static function groups(array $rows): array {
        $groups = [];
        foreach ($rows as $row) {
            $key = json_encode([$row['value'], $row['currency']], JSON_THROW_ON_ERROR);
            $groups[$key] ??= ['value' => $row['value'], 'currency' => $row['currency'], 'invoiceCount' => 0, 'invoicedMinor' => 0,
                'cancelledMinor' => 0, 'receivedMinor' => 0, 'openMinor' => 0, 'overdueMinor' => 0];
            $groups[$key]['invoiceCount'] += $row['invoicedMinor'] !== 0 ? 1 : 0;
            foreach (['invoicedMinor', 'cancelledMinor', 'receivedMinor', 'openMinor', 'overdueMinor'] as $column) {
                $sum = $groups[$key][$column] + $row[$column];
                if (!is_int($sum)) {
                    throw new \OverflowException('money_overflow');
                }
                $groups[$key][$column] = $sum;
            }
        }
        usort($groups, static fn(array $a, array $b): int => [$a['value'] === null, $a['currency'], -$a['invoicedMinor'], -$a['receivedMinor']]
            <=> [$b['value'] === null, $b['currency'], -$b['invoicedMinor'], -$b['receivedMinor']]);
        return $groups;
    }
}
