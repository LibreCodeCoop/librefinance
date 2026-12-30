<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Statements;

use DomainException;

/**
 * Running account of one contact, in each currency apart. Pure integer arithmetic.
 *
 * A document adds its total on its issue date and each payment takes its amount on its date, or on the issue date
 * when it was paid earlier. What an imported document had already paid without a date is taken on the issue date too.
 * So the closing balance is, by two independent sums, what the documents still have open on the last day.
 */
final class StatementCalculator {
    /**
     * @param list<array{id:int,number:string,description:string,currency:string,issuedOn:string,dueOn:string,amountMinor:int,paidMinor:int}> $documents
     * @param array<int,list<array{on:string,amountMinor:int}>> $payments by document id, every one known
     * @return list<array<string,mixed>> one account per currency, by currency code
     */
    public static function accounts(array $documents, array $payments, string $from, string $through): array {
        $accounts = [];
        foreach ($documents as $document) {
            if ($document['issuedOn'] > $through) {
                continue;
            }
            $account = &$accounts[$document['currency']];
            $account ??= ['openingMinor' => 0, 'entries' => [], 'open' => []];
            $dated = 0;
            $paid = 0;
            $moves = [['document', $document['issuedOn'], $document['amountMinor']]];
            foreach ($payments[$document['id']] ?? [] as $payment) {
                $dated += $payment['amountMinor'];
                $moves[] = ['payment', max($payment['on'], $document['issuedOn']), -$payment['amountMinor']];
            }
            $undated = $document['paidMinor'] - $dated;
            if ($undated < 0) {
                throw new DomainException('statement_inconsistent');
            }
            if ($undated > 0) {
                $moves[] = ['undated_payment', $document['issuedOn'], -$undated];
            }
            foreach ($moves as [$type, $on, $amount]) {
                if ($on > $through) {
                    continue;
                }
                if ($type !== 'document') {
                    $paid -= $amount;
                }
                if ($on < $from) {
                    $account['openingMinor'] += $amount;
                } else {
                    $account['entries'][] = ['type' => $type, 'date' => $on, 'documentId' => $document['id'], 'number' => $document['number'],
                        'description' => $document['description'], 'dueOn' => $document['dueOn'], 'amountMinor' => $amount];
                }
            }
            if ($document['amountMinor'] !== $paid) {
                $account['open'][] = ['documentId' => $document['id'], 'number' => $document['number'], 'description' => $document['description'],
                    'issuedOn' => $document['issuedOn'], 'dueOn' => $document['dueOn'], 'amountMinor' => $document['amountMinor'],
                    'paidMinor' => $paid, 'openMinor' => $document['amountMinor'] - $paid, 'overdue' => $document['dueOn'] < $through];
            }
            unset($account);
        }
        ksort($accounts);
        $out = [];
        foreach ($accounts as $currency => $account) {
            usort($account['entries'], static fn(array $a, array $b): int => [$a['date'], $a['type'] === 'document' ? 0 : 1, $a['documentId']]
                <=> [$b['date'], $b['type'] === 'document' ? 0 : 1, $b['documentId']]);
            usort($account['open'], static fn(array $a, array $b): int => [$a['dueOn'], $a['documentId']] <=> [$b['dueOn'], $b['documentId']]);
            $balance = $account['openingMinor'];
            $billed = 0;
            foreach ($account['entries'] as &$entry) {
                $balance += $entry['amountMinor'];
                $billed += $entry['type'] === 'document' ? $entry['amountMinor'] : 0;
                $entry['balanceMinor'] = $balance;
            }
            unset($entry);
            if ($balance !== array_sum(array_column($account['open'], 'openMinor'))) {
                throw new DomainException('statement_inconsistent');
            }
            $out[] = ['currency' => (string)$currency, 'openingMinor' => $account['openingMinor'], 'billedMinor' => $billed,
                'paidMinor' => $account['openingMinor'] + $billed - $balance, 'closingMinor' => $balance,
                'overdueMinor' => array_sum(array_column(array_filter($account['open'], static fn(array $d): bool => $d['overdue']), 'openMinor')),
                'entries' => $account['entries'], 'open' => $account['open']];
        }
        return $out;
    }
}
