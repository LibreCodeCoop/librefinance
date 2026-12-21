<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Import\Interchange;

/**
 * Versioned, source-independent record layouts that a neutral interchange record
 * must satisfy before a later bridge may offer it to the normalized importer
 * (`librefinance.normalized.v1`, see ImportService). Pure data: no I/O, no
 * vendor knowledge, no mapping and no apply authority.
 *
 * Every layout is derived from the strict row contracts of ImportService
 * (normalizeItems, normalizeTaxRules, normalizeBills, accounts, contacts and
 * categories). A record opts in with `fields.layout` equal to the layout ID.
 * Canonical forms are required as-is (upper-case codes, lower-case status): the
 * layout never trims, case-folds, converts or infers a value.
 *
 * Field spec keys: type (text|enum|bool|int|date|decimal), required, max,
 * pattern, values, min. Money spec keys: required, signed (non-negative when
 * false). Money is always a {role, minor, currency, scale} row; all rows of one
 * record share one currency and scale.
 */
final class NeutralRecordLayout {
    public const VERSION = 'librefinance.neutral.layouts.v1';
    public const MAX_AMOUNT = 9000000000000;
    public const MAX_SCALE = 8;
    /** Transport bound; equals the runtime evidence service bound (EvidenceService::MAX_BYTES), asserted in unit tests. */
    public const MAX_ATTACHMENT_BYTES = 16777216;
    public const FIELD_LAYOUT = 'layout';
    /** Technical ceiling against malformed or abusive payloads, not a business rule (equals InvoiceService::MAX_LINES). */
    public const MAX_BILL_LINES = 1000;
    public const MAX_SOURCE_ID = 80;
    public const RELATIONSHIPS = ['attachments'];
    /** Read-only staged bank history layouts, kept out of resources() so its established order is unchanged. */
    public const HISTORY_EVIDENCE = ['statement_closings', 'member_capital_positions'];
    public const HISTORICAL_PAYMENT_LAYOUT = 'librefinance.neutral.historical_payment.v1';

    /**
     * Resources the normalized importer or the bill workflow cannot accept as a
     * layout. Records in them (and in any resource without a layout) are never
     * qualified. Listed explicitly so the gap is visible, not silent.
     */
    public const UNSUPPORTED = ['taxes', 'transfers',
        'journal_entries', 'journal_lines',
        'bank_statements', 'bank_statement_lines', 'obligations', 'fiscal_authorizations',
        'documents', 'workforce', 'companies'];

    /** @return array<string,array<string,mixed>> Layouts keyed by neutral resource name. */
    public static function all(): array {
        $text = static fn(bool $required, int $max, ?string $pattern = null): array =>
            ['type' => 'text', 'required' => $required, 'max' => $max, 'pattern' => $pattern];
        $date = static fn(bool $required): array => ['type' => 'date', 'required' => $required];
        $enum = static fn(array $values): array => ['type' => 'enum', 'required' => true, 'values' => $values];
        $amount = static fn(bool $required, bool $signed = false, bool $positive = false): array =>
            $positive ? ['required' => $required, 'signed' => $signed, 'positive' => true]
                : ['required' => $required, 'signed' => $signed];
        // Posting contract of the financial-effect layouts: the origin ID must equal the record ID.
        $origin = $text(true, self::MAX_SOURCE_ID, '/^[A-Za-z0-9_.:-]{1,80}$/D');
        $ref = static fn(string|array $resource, string $type, int $min, int $max): array =>
            ['resource' => $resource, 'type' => $type, 'min' => $min, 'max' => $max];
        return [
            'accounts' => [
                'id' => 'librefinance.neutral.account.v1', 'kind' => 'master_data',
                'destination' => 'normalized accounts[]', 'states' => ['active', 'archived'],
                'fields' => [
                    'code' => $text(true, 32, '/^[A-Z0-9_-]{1,32}$/D'),
                    'name' => $text(true, 150),
                    'account_kind' => $enum(['bank', 'cash']),
                    'enabled' => ['type' => 'bool', 'required' => true],
                    'balance_as_of' => $date(true),
                    'bank_name' => $text(false, 150),
                    'number' => $text(false, 80, '/^[A-Za-z0-9 ._\/-]{1,80}$/D'),
                ],
                'money' => ['opening_balance' => $amount(true, true), 'current_balance' => $amount(true, true)],
                'references' => [],
            ],
            'contacts' => [
                'id' => 'librefinance.neutral.contact.v1', 'kind' => 'master_data',
                'destination' => 'normalized contacts[]', 'states' => ['active', 'archived'],
                'fields' => [
                    'name' => $text(true, 150),
                    'contact_kind' => $enum(['customer', 'vendor', 'both', 'payee']),
                    'email' => $text(false, 190, 'email'),
                    'tax_id' => $text(false, 40, '~^[A-Za-z0-9./-]+$~D'),
                    // Optional contact profile; validated again by ContactProfile::patch at import.
                    'contact_person' => $text(false, 160, 'no_control'),
                    'phone' => $text(false, 60, 'no_control'),
                    'website' => $text(false, 255, 'no_control'),
                    'billing_line1' => $text(false, 255, 'no_control'),
                    'billing_line2' => $text(false, 255, 'no_control'),
                    'billing_city' => $text(false, 120, 'no_control'),
                    'billing_region' => $text(false, 120, 'no_control'),
                    'billing_postal_code' => $text(false, 32, 'no_control'),
                    'billing_country' => $text(false, 2, '/^[A-Z]{2}$/D'),
                    'shipping_line1' => $text(false, 255, 'no_control'),
                    'shipping_line2' => $text(false, 255, 'no_control'),
                    'shipping_city' => $text(false, 120, 'no_control'),
                    'shipping_region' => $text(false, 120, 'no_control'),
                    'shipping_postal_code' => $text(false, 32, 'no_control'),
                    'shipping_country' => $text(false, 2, '/^[A-Z]{2}$/D'),
                ],
                'money' => [], 'references' => [],
            ],
            'categories' => [
                'id' => 'librefinance.neutral.category.v1', 'kind' => 'master_data',
                'destination' => 'normalized categories[]', 'states' => ['active', 'archived'],
                'fields' => [
                    'code' => $text(true, 40, '/^[A-Z0-9_-]{2,40}$/D'),
                    'name' => $text(true, 150),
                    'category_kind' => $enum(['income', 'expense']),
                    'account_code' => $text(false, 32, '/^[A-Z0-9._-]{1,32}$/D'),
                    'color' => $text(false, 7, '/^#[0-9A-Fa-f]{6}$/D'),
                ],
                'money' => [],
                'references' => ['parent_category' => $ref('categories', 'reference', 0, 1)],
            ],
            'items' => [
                'id' => 'librefinance.neutral.item.v1', 'kind' => 'master_data',
                'destination' => 'normalized items[]', 'states' => ['active', 'archived'],
                'fields' => [
                    'sku' => $text(true, 48, '/^[A-Z0-9._-]{1,48}$/D'),
                    'name' => $text(true, 160),
                    'item_kind' => $enum(['product', 'service']),
                    'enabled' => ['type' => 'bool', 'required' => true],
                    'description' => $text(false, 4000),
                    'unit_code' => $text(false, 16, '/^[A-Z0-9._-]{1,16}$/D'),
                    'unit_label' => $text(false, 40, 'no_control'),
                ],
                'money' => ['unit_price' => $amount(true), 'sale_price' => $amount(false),
                    'purchase_price' => $amount(false)],
                'references' => [],
            ],
            'tax_rules' => [
                'id' => 'librefinance.neutral.tax_rule.v1', 'kind' => 'master_data',
                'destination' => 'normalized taxRules[]', 'states' => ['active', 'archived'],
                'fields' => [
                    'code' => $text(true, 40, '/^[A-Z0-9_.-]{2,40}$/D'),
                    'label' => $text(true, 150),
                    'country' => $text(true, 2, '/^[A-Z]{2}$/D'),
                    'region' => $text(false, 32, '/^[A-Z0-9-]{1,32}$/D'),
                    'tax_kind' => $enum(['vat', 'sales', 'withholding', 'other']),
                    'rate_bps' => ['type' => 'int', 'required' => true, 'min' => 0, 'max' => 100000],
                    'inclusive' => ['type' => 'bool', 'required' => true],
                    'valid_from' => $date(true),
                    'valid_through' => $date(false),
                    'source_ref' => $text(true, 255),
                ],
                'money' => [], 'references' => [],
            ],
            'bills' => [
                'id' => 'librefinance.neutral.bill.v1', 'kind' => 'commercial_document',
                'destination' => 'normalized bills[]', 'states' => ['active', 'archived'],
                'fields' => [
                    'number' => $text(true, 80, '~^[A-Z0-9_./: -]{2,80}$~D'),
                    'issue_on' => $date(true),
                    'due_on' => $date(true),
                    'status' => $text(true, 32, '/^[a-z0-9_ -]{1,32}$/D'),
                    'country' => $text(true, 2, '/^[A-Z]{2}$/D'),
                    'region' => $text(false, 32, '/^[A-Z0-9-]{1,32}$/D'),
                    'reference' => $text(false, 80),
                    // Original document evidence: exact text, never rewritten into `number`.
                    'source_number' => $text(false, 80, 'exact_no_control'),
                    // Free-text notes of the source document, kept exactly (several lines allowed).
                    'notes' => $text(false, 10000, 'multiline_no_control'),
                    'order_reference' => $text(false, 80, 'no_control'),
                    'order_reference_verified' => ['type' => 'bool', 'required' => false],
                    // A source rounding residue of one minor unit between its line subtotal and its recorded
                    // total, carried as an explicit sourceless line with this description (subtotal includes it).
                    'rounding_adjustment_minor' => ['type' => 'int', 'required' => false, 'min' => -1, 'max' => 1],
                    'rounding_adjustment_description' => $text(false, 255, 'no_control'),
                    // Archived history only: the UTC instant the document was deleted in the source system.
                    'source_deleted_at' => $text(false, 20, '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D'),
                ],
                'money' => ['total' => $amount(true), 'subtotal' => $amount(true),
                    'tax' => $amount(true), 'paid' => $amount(true), 'withheld' => $amount(false)],
                'references' => ['supplier' => $ref('contacts', 'reference', 1, 1),
                    // Optional classification: an expense category the bill is filed under.
                    'category' => $ref('categories', 'reference', 0, 1)],
            ],
            'bill_lines' => [
                'id' => 'librefinance.neutral.bill_line.v1', 'kind' => 'commercial_document',
                'destination' => 'normalized bills[].lines[]', 'states' => ['active', 'archived'],
                'fields' => [
                    'description' => $text(true, 255),
                    'quantity' => ['type' => 'decimal', 'required' => true],
                    'tax_evidence' => $enum(['none', 'rules', 'recorded_withholding']),
                    'recorded_withholdings' => ['type' => 'recorded_withholdings', 'required' => false],
                ],
                'money' => ['unit_price' => $amount(true), 'discount' => $amount(true)],
                'references' => [
                    'bill' => $ref('bills', 'parent', 1, 1),
                    'tax_rule' => $ref('tax_rules', 'reference', 0, 10),
                ],
            ],
            // Sales side: same evidence contract as the bill, with the customer in place of the
            // supplier; `paid` is the evidenced settled amount (outstanding = total - paid), never inferred.
            'invoices' => [
                'id' => 'librefinance.neutral.invoice.v1', 'kind' => 'commercial_document',
                'destination' => 'normalized salesInvoices[]', 'states' => ['active', 'archived'],
                'fields' => [
                    'number' => $text(true, 80, '~^[A-Z0-9_./: -]{2,80}$~D'),
                    'issue_on' => $date(true),
                    'due_on' => $date(true),
                    'status' => $text(true, 32, '/^[a-z0-9_ -]{1,32}$/D'),
                    'country' => $text(true, 2, '/^[A-Z]{2}$/D'),
                    'region' => $text(false, 32, '/^[A-Z0-9-]{1,32}$/D'),
                    'reference' => $text(false, 80),
                    // Original document evidence: exact text, never rewritten into `number`.
                    'source_number' => $text(false, 80, 'exact_no_control'),
                    // Free-text notes of the source document, kept exactly (several lines allowed).
                    'notes' => $text(false, 10000, 'multiline_no_control'),
                    'order_reference' => $text(false, 80, 'no_control'),
                    'order_reference_verified' => ['type' => 'bool', 'required' => false],
                    // A source rounding residue of one minor unit between its line subtotal and its recorded
                    // total, carried as an explicit sourceless line with this description (subtotal includes it).
                    'rounding_adjustment_minor' => ['type' => 'int', 'required' => false, 'min' => -1, 'max' => 1],
                    'rounding_adjustment_description' => $text(false, 255, 'no_control'),
                    // Archived history only: the UTC instant the document was deleted in the source system.
                    'source_deleted_at' => $text(false, 20, '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D'),
                ],
                'money' => ['total' => $amount(true), 'subtotal' => $amount(true),
                    'tax' => $amount(true), 'paid' => $amount(true), 'withheld' => $amount(false)],
                'references' => ['customer' => $ref('contacts', 'reference', 1, 1),
                    // Optional classification: an income category the invoice is filed under.
                    'category' => $ref('categories', 'reference', 0, 1)],
            ],
            'invoice_lines' => [
                'id' => 'librefinance.neutral.invoice_line.v1', 'kind' => 'commercial_document',
                'destination' => 'normalized salesInvoices[].lines[]', 'states' => ['active', 'archived'],
                'fields' => [
                    'description' => $text(true, 255),
                    'quantity' => ['type' => 'decimal', 'required' => true],
                    'tax_evidence' => $enum(['none', 'rules', 'recorded_withholding']),
                    'recorded_withholdings' => ['type' => 'recorded_withholdings', 'required' => false],
                ],
                'money' => ['unit_price' => $amount(true), 'discount' => $amount(true)],
                'references' => [
                    'invoice' => $ref('invoices', 'parent', 1, 1),
                    'tax_rule' => $ref('tax_rules', 'reference', 0, 10),
                ],
            ],
            'movements' => [
                'id' => 'librefinance.neutral.movement.v1', 'kind' => 'bank_evidence',
                'destination' => 'librefinance.transactions.v1 transactions[]', 'states' => ['active'],
                'fields' => [
                    'origin_id' => $origin, 'date' => $date(true),
                    'direction' => $enum(['in', 'out']),
                    'description' => $text(true, 255, 'no_control'),
                    // Optional cash-basis counter ledger account (by code) for a source transaction whose
                    // category is neither revenue nor expense (a one-sided transfer, a member advance): like
                    // the category, it only decides the ledger posting, never whether the evidence is imported.
                    'counter_account_code' => $text(false, 32, '/^[A-Z0-9._-]{1,32}$/D'),
                ],
                'money' => ['amount' => $amount(true, false, true)],
                // Optional cash-basis category of the source transaction. It never decides whether the
                // movement is imported: the effects mapper detaches it before qualification and the ledger
                // posting resolves it (an unmapped category leaves the journal unposted, the evidence kept).
                'references' => ['account' => $ref('accounts', 'reference', 1, 1),
                    'category' => $ref('categories', 'reference', 0, 1)],
            ],
            'transfer_legs' => [
                'id' => 'librefinance.neutral.transfer_leg.v1', 'kind' => 'bank_evidence',
                'destination' => 'librefinance.transfers.v1 transfers[]', 'states' => ['active'],
                'fields' => [
                    'origin_id' => $origin, 'date' => $date(true),
                    'direction' => $enum(['in', 'out']),
                    'description' => $text(true, 255, 'no_control'),
                ],
                'money' => ['amount' => $amount(true, false, true)],
                'references' => [
                    'account' => $ref('accounts', 'reference', 1, 1),
                    'counterpart' => $ref('transfer_legs', 'reference', 1, 1),
                ],
            ],
            'settlements' => [
                'id' => 'librefinance.neutral.settlement.v1', 'kind' => 'settlement',
                'destination' => 'InvoiceService::allocate', 'states' => ['active'],
                'fields' => ['origin_id' => $origin, 'date' => $date(true)],
                'money' => ['amount' => $amount(true, false, true)],
                'references' => [
                    'document' => $ref('bills', 'reference', 1, 1),
                    'payment' => $ref('payments', 'reference', 1, 1),
                ],
            ],
            'payments' => [
                'id' => 'librefinance.neutral.payment.v1', 'kind' => 'settlement',
                'destination' => 'posted journal reference', 'states' => ['active'],
                'fields' => [
                    'origin_id' => $origin, 'date' => $date(true),
                    // Explicit counteraccount code, never inferred. A destination journal ID is
                    // optional: a source-only payment is posted (or resolved) at confirmed apply.
                    'counteraccount' => $text(true, 32, '/^[A-Z0-9._-]{1,32}$/D'),
                    'posted_journal_id' => ['type' => 'int', 'required' => false, 'min' => 1, 'max' => 2147483647],
                ],
                'money' => ['amount' => $amount(true, false, true)],
                'references' => ['account' => $ref('accounts', 'reference', 1, 1)],
            ],
            // Derived, read-only source payment history of an imported document. Never a live
            // posting: it is not a settlement or payment and must not be applied as one. Exactly
            // one of the `bill` / `invoice` references is required (explicit group check in the
            // validator); the direction must be out for a bill and in for a sales invoice.
            'historical_payments' => [
                'id' => self::HISTORICAL_PAYMENT_LAYOUT, 'kind' => 'settlement',
                'destination' => 'read-only document payment history', 'states' => ['active'],
                'fields' => ['origin_id' => $origin, 'date' => $date(true), 'direction' => $enum(['in', 'out'])],
                'money' => ['amount' => $amount(true, false, true)],
                'references' => [
                    'account' => $ref('accounts', 'reference', 1, 1),
                    'bill' => $ref('bills', 'reference', 0, 1),
                    'invoice' => $ref('invoices', 'reference', 0, 1),
                    // Optional cash-basis category of the payment transaction (see movements).
                    'category' => $ref('categories', 'reference', 0, 1),
                ],
            ],
            'reconciliations' => [
                'id' => 'librefinance.neutral.reconciliation.v1', 'kind' => 'bank_evidence',
                'destination' => 'BankingService::match', 'states' => ['active'],
                'fields' => [
                    'origin_id' => $origin, 'date' => $date(true),
                    'posted_journal_id' => ['type' => 'int', 'required' => false, 'min' => 1, 'max' => 2147483647],
                    'evidence' => $text(true, 255, 'no_control'),
                ],
                'money' => ['amount' => $amount(true, false, true)],
                'references' => [
                    'movement' => $ref('movements', 'reference', 1, 1),
                    'payment' => $ref('payments', 'reference', 0, 1),
                ],
            ],
            // Optional custom-field metadata (appended: earlier layout positions never move). The
            // definition is keyed by its native key and entity kind; the native type is carried
            // verbatim (an unsupported one is diagnosed by the mapping, never converted). No new
            // native field type exists.
            'custom_field_definitions' => [
                'id' => 'librefinance.neutral.custom_field_definition.v1', 'kind' => 'master_data',
                'destination' => 'normalized customFieldDefinitions[]', 'states' => ['active'],
                'fields' => [
                    'key' => $text(true, 40, '/^[a-z][a-z0-9_]{1,39}$/D'),
                    'label' => $text(true, 100, 'no_control'),
                    'field_type' => $text(true, 32, '/^[a-z_]{1,32}$/D'),
                    'entity_kind' => $text(true, 32, '/^[a-z_]{1,32}$/D'),
                    'required' => ['type' => 'bool', 'required' => true],
                    'options' => ['type' => 'list', 'required' => false, 'max' => 15, 'item_max' => 80],
                ],
                'money' => [], 'references' => [],
            ],
            // The typed value is an exact string (a number or integer stays a decimal string; a
            // boolean is exactly "true" or "false"). It is never coerced, rounded or trimmed.
            'custom_field_values' => [
                'id' => 'librefinance.neutral.custom_field_value.v1', 'kind' => 'master_data',
                'destination' => 'normalized customFieldValues[]', 'states' => ['active'],
                'fields' => [
                    'entity_kind' => $text(true, 32, '/^[a-z_]{1,32}$/D'),
                    'entity_id' => $text(true, self::MAX_SOURCE_ID, '/^[A-Za-z0-9_.:-]{1,80}$/D'),
                    'definition_key' => $text(true, 40, '/^[a-z][a-z0-9_]{1,39}$/D'),
                    'value' => $text(true, 2000),
                ],
                'money' => [], 'references' => [],
            ],
            // Neutral relationship between a source attachment and its subject document: durable
            // source identity (origin_id = record ID), role, exact size and SHA-256. It carries no
            // bytes, name or path and no financial effect; the linking of a verified Files version
            // is a separate confirmed step (EvidenceService::confirm).
            'attachments' => [
                'id' => 'librefinance.neutral.attachment.v1', 'kind' => 'source_only',
                'destination' => 'EvidenceService::link (confirmed)', 'states' => ['active'],
                'fields' => [
                    'origin_id' => $origin,
                    'subject_type' => $enum(['bill', 'invoice']),
                    'role' => $enum(['original', 'derivative']),
                    'size' => ['type' => 'int', 'required' => true, 'min' => 0,
                        'max' => self::MAX_ATTACHMENT_BYTES],
                    'sha256' => $text(true, 64, '/^[0-9a-f]{64}$/D'),
                ],
                'money' => [],
                'references' => ['subject' => $ref(['bills', 'invoices'], 'reference', 1, 1)],
            ],
            // Source bank reconciliation closing (a statement checkpoint): the period it covers, its closing
            // balance and whether the source marked it reconciled. Read-only history of the account: it posts and
            // matches nothing (every imported movement is matched to its own journal). A closing deleted at the
            // source is archived history and carries source_deleted_at.
            'statement_closings' => [
                'id' => 'librefinance.neutral.statement_closing.v1', 'kind' => 'bank_evidence',
                'destination' => 'StatementClosingService::importHistorical', 'states' => ['active', 'archived'],
                'fields' => [
                    'origin_id' => $origin, 'period_from' => $date(false), 'period_through' => $date(true),
                    'reconciled' => ['type' => 'bool', 'required' => true],
                    'source_deleted_at' => $text(false, 20, '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D'),
                ],
                'money' => ['closing' => $amount(true, true)],
                'references' => ['account' => $ref('accounts', 'reference', 1, 1)],
            ],
            // Source member capital position (cota parte) on a date: what the member subscribed and paid in up to
            // it. Applied as ONE historical journal (unpaid contra-equity against subscribed capital, paid in
            // against the counter account, all named by code) attributed to the member contact.
            'member_capital_positions' => [
                'id' => 'librefinance.neutral.member_capital_position.v1', 'kind' => 'accounting_entry',
                'destination' => 'MemberCapitalPositionService::importHistorical', 'states' => ['active'],
                'fields' => [
                    'origin_id' => $origin, 'as_of' => $date(true),
                    'subscribed_account_code' => $text(true, 32, '/^[A-Z0-9._-]{1,32}$/D'),
                    'unpaid_account_code' => $text(true, 32, '/^[A-Z0-9._-]{1,32}$/D'),
                    'counter_account_code' => $text(true, 32, '/^[A-Z0-9._-]{1,32}$/D'),
                ],
                'money' => ['subscribed' => $amount(true, false, true), 'paid_in' => $amount(true)],
                'references' => ['member' => $ref('contacts', 'reference', 1, 1)],
            ],
        ];
    }

    /** @return ?array<string,mixed> */
    public static function forResource(string $resource): ?array {
        return self::all()[$resource] ?? null;
    }

    /** Optional custom-field layouts (#442), listed apart so the core resource order stays fixed. */
    public const CUSTOM_FIELD_RESOURCES = ['custom_field_definitions', 'custom_field_values'];

    /** @return list<string> Core layouts; the optional custom-field layouts are in CUSTOM_FIELD_RESOURCES. */
    public static function resources(): array {
        return array_values(array_diff(array_keys(self::all()),
            self::CUSTOM_FIELD_RESOURCES, self::RELATIONSHIPS, self::HISTORY_EVIDENCE));
    }

    /** @return list<string> Every record layout, core first, then the optional custom-field layouts (relationships excluded). */
    public static function allResources(): array {
        return array_values(array_diff(array_keys(self::all()), self::RELATIONSHIPS, self::HISTORY_EVIDENCE));
    }

    /**
     * Relationship layouts (issue #443): qualified by the validator like any layout, but kept out of
     * resources(), the ordered list of record layouts, so its established order is unchanged.
     *
     * @return list<string>
     */
    public static function relationships(): array {
        return self::RELATIONSHIPS;
    }
}
