// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { t } from '@nextcloud/l10n'

/** What each audit finding means, in words; an unknown code is shown as it came. */
export function auditFindingLabel(code) {
  return ({
    category_parent_missing: t('librefinance', 'Category inside a category that no longer exists'),
    category_parent_cycle: t('librefinance', 'Categories that contain each other'),
    category_account_missing: t('librefinance', 'Category without a valid ledger account'),
    journal_category_missing: t('librefinance', 'Movement in a category that no longer exists'),
    journal_category_inactive: t('librefinance', 'Movement in an inactive category'),
    document_lines_missing: t('librefinance', 'Invoice without items'),
    document_total_mismatch: t('librefinance', 'Invoice total different from the sum of its items'),
    allocation_journal_missing: t('librefinance', 'Payment of an invoice without its movement'),
    allocation_journal_not_posted: t('librefinance', 'Payment of an invoice whose movement is not posted'),
    allocation_claim_missing: t('librefinance', 'Payment not reserved for its invoice'),
    allocation_amount_mismatch: t('librefinance', 'Payment amount different from its movement'),
    claim_target_missing: t('librefinance', 'Movement linked to a record that no longer exists'),
    claim_journal_missing: t('librefinance', 'Link to a movement that no longer exists'),
    journal_currency_mismatch: t('librefinance', 'Movement with more than one currency'),
    journal_unbalanced: t('librefinance', 'Movement whose debits and credits differ'),
    posting_journal_missing: t('librefinance', 'Posting without its movement'),
    journal_without_postings: t('librefinance', 'Movement without postings'),
    invoice_over_settled: t('librefinance', 'Invoice paid above its total'),
    invoice_paid_allocation_mismatch: t('librefinance', 'Paid amount of the invoice different from its payments'),
    obligation_over_settled: t('librefinance', 'Bill paid above its total'),
    obligation_paid_settlement_mismatch: t('librefinance', 'Paid amount of the bill different from its payments'),
    obligation_paid_without_settlements: t('librefinance', 'Bill marked as paid without dated payments'),
    settlement_journal_missing: t('librefinance', 'Payment of a bill without its movement'),
    settlement_claim_missing: t('librefinance', 'Payment not reserved for its bill'),
    period_range_invalid: t('librefinance', 'Fiscal period that ends before it starts'),
    period_lock_incomplete: t('librefinance', 'Closed fiscal period without who or when'),
    period_overlap: t('librefinance', 'Fiscal periods that overlap'),
    journal_posted_into_closed_period: t('librefinance', 'Movement posted in a closed period'),
    bank_line_match_state_mismatch: t('librefinance', 'Statement line with a contradictory review'),
    bank_line_journal_missing: t('librefinance', 'Reviewed statement line without its movement'),
    bank_line_claim_missing: t('librefinance', 'Reviewed statement line not reserved for its movement'),
    bank_line_amount_mismatch: t('librefinance', 'Statement line with an amount different from its movement'),
    bank_line_duplicate: t('librefinance', 'Repeated statement lines'),
    bank_lines_unmatched: t('librefinance', 'Statement lines waiting for review'),
  })[code] || code
}

/** The kind of record a finding points to. */
export function auditRecordLabel(type) {
  return ({
    category: t('librefinance', 'Category'),
    invoice: t('librefinance', 'Invoice'),
    obligation: t('librefinance', 'Bill'),
    journal: t('librefinance', 'Movement'),
    fiscal_period: t('librefinance', 'Fiscal period'),
    bank_transaction: t('librefinance', 'Statement line'),
    bank_account: t('librefinance', 'Account'),
    account: t('librefinance', 'Account'),
  })[type] || type
}

/** Named figures of a finding; anything else keeps its technical name. */
export function auditAmountLabel(name) {
  return ({
    unmatchedCount: t('librefinance', 'Lines'),
    unmatchedSum: t('librefinance', 'Sum'),
    bankAccountId: t('librefinance', 'Account'),
    total: t('librefinance', 'Total'),
    paid: t('librefinance', 'Paid amount'),
    allocated: t('librefinance', 'Payments'),
    settled: t('librefinance', 'Payments'),
    allocation: t('librefinance', 'Payment'),
    settlement: t('librefinance', 'Payment'),
    statement: t('librefinance', 'Statement line'),
    postingSum: t('librefinance', 'Movement'),
  })[name] || name
}
