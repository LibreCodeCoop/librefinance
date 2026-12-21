<?php

/*
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Accounting;

/**
 * Built-in, synthetic starting charts. They carry no statutory meaning and
 * use prefixed codes so a replay or a pre-existing flat chart never collides
 * silently: a code that already exists is reused only when identical in
 * class, kind and bank semantics, otherwise the whole template is rejected.
 */
final class BuiltinAccountTemplates {
    public const APP_ID = 'librefinance';

    /** @return list<array{id:string,version:int,appId:string,label:?string,mappingsValidFrom:?string,accounts:list<array<string,mixed>>}> */
    public static function all(): array {
        $g = static fn (string $code, string $name, string $class): array =>
            ['code' => $code, 'name' => $name, 'class' => $class, 'kind' => 'group', 'parent' => null];
        $l = static fn (string $code, string $name, string $class, string $parent): array =>
            ['code' => $code, 'name' => $name, 'class' => $class, 'kind' => 'leaf', 'parent' => $parent];
        $t = static fn (string $id, array $accounts): array => ['id' => $id, 'version' => 1,
            'appId' => self::APP_ID, 'label' => null, 'mappingsValidFrom' => null, 'accounts' => $accounts];
        return [
            $t('starter-business', [
                $g('TPL-ASSETS', 'Assets', 'asset'),
                $l('TPL-CASH', 'Cash on hand', 'asset', 'TPL-ASSETS'),
                $l('TPL-RECEIVABLES', 'Receivables', 'asset', 'TPL-ASSETS'),
                $g('TPL-LIABILITIES', 'Liabilities', 'liability'),
                $l('TPL-PAYABLES', 'Payables', 'liability', 'TPL-LIABILITIES'),
                $g('TPL-EQUITY', 'Equity', 'equity'),
                $l('TPL-CAPITAL', 'Owner capital', 'equity', 'TPL-EQUITY'),
                $g('TPL-REVENUE', 'Revenue', 'revenue'),
                $l('TPL-SALES', 'Sales', 'revenue', 'TPL-REVENUE'),
                $l('TPL-SERVICES', 'Services', 'revenue', 'TPL-REVENUE'),
                $g('TPL-EXPENSES', 'Expenses', 'expense'),
                $l('TPL-RENT', 'Rent', 'expense', 'TPL-EXPENSES'),
                $l('TPL-UTILITIES', 'Utilities', 'expense', 'TPL-EXPENSES'),
                $l('TPL-SUPPLIES', 'Supplies', 'expense', 'TPL-EXPENSES'),
            ]),
            $t('starter-household', [
                $g('HH-ASSETS', 'Household assets', 'asset'),
                $l('HH-WALLET', 'Wallet', 'asset', 'HH-ASSETS'),
                $g('HH-INCOME', 'Household income', 'revenue'),
                $l('HH-SALARY', 'Salary', 'revenue', 'HH-INCOME'),
                $g('HH-EXPENSES', 'Household expenses', 'expense'),
                $l('HH-FOOD', 'Food', 'expense', 'HH-EXPENSES'),
                $l('HH-HOUSING', 'Housing', 'expense', 'HH-EXPENSES'),
            ]),
        ];
    }
}
