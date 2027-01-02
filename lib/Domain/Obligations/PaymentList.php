<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Obligations;

use DomainException;

/** The bills of one request to record several payments: every row is checked before any is recorded. */
final class PaymentList {
    public const MAX_ROWS = 50;

    /**
     * @param array<array-key,mixed> $rows
     * @return list<array{obligationId:int,amountMinor:int,counterAccountId:int,operationKey:string}>
     */
    public static function parse(array $rows): array {
        if ($rows === [] || !array_is_list($rows) || count($rows) > self::MAX_ROWS) {
            throw new DomainException('invalid_payment_list');
        }
        $parsed = [];
        $bills = [];
        $keys = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new DomainException('invalid_payment_list');
            }
            foreach (['obligationId', 'amountMinor', 'counterAccountId'] as $field) {
                if (!is_int($row[$field] ?? null) || $row[$field] < 1) {
                    throw new DomainException('invalid_payment_list');
                }
            }
            $key = $row['operationKey'] ?? null;
            if (!is_string($key) || preg_match('/^[A-Za-z0-9_.:-]{12,55}$/D', $key) !== 1) {
                throw new DomainException('invalid_idempotency_key');
            }
            // The same bill or key twice would hide which row was recorded.
            if (isset($bills[$row['obligationId']]) || isset($keys[$key])) {
                throw new DomainException('invalid_payment_list');
            }
            $bills[$row['obligationId']] = true;
            $keys[$key] = true;
            $parsed[] = ['obligationId' => $row['obligationId'], 'amountMinor' => $row['amountMinor'],
                'counterAccountId' => $row['counterAccountId'], 'operationKey' => $key];
        }
        return $parsed;
    }
}
