<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/*
 * Deterministic, independently authored synthetic example for the public
 * Akaunting export profile (issue #193, partial stage). Every value is invented.
 * Field names below are NEUTRAL LibreFinance vocabulary, NOT observed native
 * export column names. Public import documentation is evidence of supported
 * business fields only, not of the export layout; version, native stable ID and
 * exact raw field mapping remain unresolved until verified against an observed
 * synthetic export of a named release.
 */
return [
    'profile' => [
        'sourceSystem' => 'akaunting',
        'sourceVersion' => 'unresolved',
        'exportFormat' => 'unresolved',
        'nativeStableId' => 'unresolved',
        'rawFieldMapping' => 'unresolved',
        'discoveryIdSemantics' => 'fixture-generated opaque IDs, not native identifiers',
        'references' => [
            'export' => 'https://akaunting.com/hc/docs/import-export/exporting-data/',
            'importItems' => 'https://akaunting.com/hc/docs/import-export/importing-items/',
            'importTransactions' => 'https://akaunting.com/hc/docs/import-export/importing-transactions/',
            'api' => 'https://akaunting.com/hc/docs/developers/restful-api/',
        ],
    ],
    // status uses the MIGRATION-MAPPING-V1 vocabulary:
    // supported | preserve-only | unavailable | excluded | conflicting | denied,
    // plus 'unresolved' for resources whose mapping/availability is unverified.
    'matrix' => [
        'transactions' => [
            'evidence' => 'export docs name transactions as manually exportable; import docs list Type, Transaction number, Paid at, Currency code, Currency rate, Account name, Category name, Payment method',
            'exportVerified' => true, 'layoutVerified' => false, 'mapping' => 'unresolved',
            'destination' => 'settlements/payments (#46), reconciliations (#47)',
            'nativeOperations' => ['view', 'inspect original payment identity', 'allocate a payment (explicit user action)', 'reconcile evidence'],
            'nonActions' => ['no execution of a payment', 'no edit of posted/historical amounts or dates', 'no inferred postings'],
        ],
        'items' => [
            'evidence' => 'export docs name inventory items/groups; import docs list Name, Type, Description, Sale Price, Purchase Price, Category name, Enabled, item tax name/rate',
            'exportVerified' => true, 'layoutVerified' => false, 'mapping' => 'unresolved',
            'destination' => 'items catalog (accounting/catalog core)',
            'nativeOperations' => ['view', 'correct an authorized draft catalog entry'],
            'nonActions' => ['no price rewrite of historical documents'],
        ],
        'invoices' => [
            'evidence' => 'export docs name invoices as manually exportable; fields beyond that unverified',
            'exportVerified' => true, 'layoutVerified' => false, 'mapping' => 'unresolved',
            'destination' => 'invoices, invoice_lines (#46)',
            'nativeOperations' => ['view', 'correct an authorized draft', 'inspect/export a report'],
            'nonActions' => ['no issuance', 'no edit of issued/fiscal data', 'no fiscal transmission or cancellation'],
        ],
        'contacts' => [
            'evidence' => 'export docs name contacts as manually exportable; fields beyond that unverified',
            'exportVerified' => true, 'layoutVerified' => false, 'mapping' => 'unresolved',
            'destination' => 'contacts (accounting/catalog core)',
            'nativeOperations' => ['view', 'correct an authorized draft'],
            'nonActions' => ['no automatic counterparty creation from ambiguous references'],
        ],
        'reports' => [
            'evidence' => 'accounting reports are optional and not shown to exist in every installation',
            'exportVerified' => false, 'layoutVerified' => false, 'mapping' => 'unresolved',
            'destination' => 'reports (#48/#67), preserve-only if ever observed',
            'nativeOperations' => ['inspect/export a report (only once observed)'],
            'nonActions' => ['no claim of qualified historical calculations'],
        ],
        'extension.example' => [
            'evidence' => 'none; optional module formats are out of scope and not invented',
            'exportVerified' => false, 'layoutVerified' => false, 'mapping' => 'unresolved',
            'destination' => 'other extensions (#49/#66), preserve-only',
            'nativeOperations' => [],
            'nonActions' => ['no inferred write'],
        ],
    ],
    'remainingVerification' => [
        'source release and export format from an observed synthetic export',
        'native stable identity per resource',
        'exact column/field names, money scale and date formats',
        'lifecycle states and relations per resource',
        'availability of optional resources per installation',
        'attachments/artifacts, if any',
    ],
    // Money is an exact decimal string with scale 2; controls are in minor units.
    'companies' => [
        'company-a' => [
            'contacts' => [
                ['id' => 'a-ct-1', 'name' => 'Synthetic Customer One'],
            ],
            'items' => [
                ['id' => 'a-it-1', 'name' => 'Widget', 'salePrice' => '12.00', 'purchasePrice' => '7.25'],
                ['id' => 'a-it-2', 'name' => 'Gadget', 'salePrice' => '8.50', 'purchasePrice' => '4.00'],
            ],
            'transactions' => [
                ['id' => 'a-tx-1', 'type' => 'income', 'amount' => '100.10', 'currency' => 'USD', 'paidAt' => '2026-01-05'],
                ['id' => 'a-tx-2', 'type' => 'income', 'amount' => '250.00', 'currency' => 'USD', 'paidAt' => '2026-01-09'],
                ['id' => 'a-tx-3', 'type' => 'expense', 'amount' => '40.05', 'currency' => 'USD', 'paidAt' => '2026-01-12',
                    'x_unmapped_flag' => 'kept-a'],
            ],
            'invoices' => [
                ['id' => 'a-in-1', 'total' => '120.00', 'currency' => 'USD', 'contact' => 'a-ct-1'],
                ['id' => 'a-in-2', 'total' => '60.50', 'currency' => 'USD', 'contact' => 'a-ct-1',
                    'x_unmapped_note' => ['nested' => 'kept-b']],
            ],
        ],
        'company-b' => [
            'contacts' => [
                ['id' => 'b-ct-1', 'name' => 'Synthetic Customer Two'],
            ],
            'items' => [
                ['id' => 'b-it-1', 'name' => 'Service', 'salePrice' => '99.99', 'purchasePrice' => '0.00'],
            ],
            'transactions' => [
                ['id' => 'b-tx-1', 'type' => 'income', 'amount' => '75.50', 'currency' => 'EUR', 'paidAt' => '2026-02-01'],
                ['id' => 'b-tx-2', 'type' => 'expense', 'amount' => '20.00', 'currency' => 'EUR', 'paidAt' => '2026-02-02'],
                ['id' => 'b-tx-3', 'type' => 'expense', 'amount' => '10.25', 'currency' => 'EUR', 'paidAt' => '2026-02-03'],
            ],
            'invoices' => [
                ['id' => 'b-in-1', 'total' => '33.33', 'currency' => 'EUR', 'contact' => 'b-ct-1'],
            ],
        ],
    ],
    // Calculated by hand, in minor units, independent of the test's summation code.
    'controls' => [
        'company-a' => [
            'counts' => ['contacts' => 1, 'items' => 2, 'transactions' => 3, 'invoices' => 2],
            'incomeMinor' => 35010, 'expenseMinor' => 4005,
            'itemSaleMinor' => 2050, 'invoiceTotalMinor' => 18050,
        ],
        'company-b' => [
            'counts' => ['contacts' => 1, 'items' => 1, 'transactions' => 3, 'invoices' => 1],
            'incomeMinor' => 7550, 'expenseMinor' => 3025,
            'itemSaleMinor' => 9999, 'invoiceTotalMinor' => 3333,
        ],
    ],
];
