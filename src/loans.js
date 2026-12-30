/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { t } from '@nextcloud/l10n'

/** "1,5" or "1.5" as typed to the decimal text the server reads, or null. */
export function monthlyRate(text) {
  const value = String(text ?? '').trim().replace(',', '.')
  return /^\d{1,2}(\.\d{1,6})?$/.test(value) ? value : null
}

/** The first open installment, the only one that can be paid. */
export const nextInstallment = loan => loan?.installments?.find(item => item.status === 'open') ?? null

/** The newest payment that is still in force, or the release when nothing was paid. */
export const newestEvent = loan => loan?.events?.find(event => !event.undoneOn) ?? null

export function loanStatus(status) {
  return { active: t('librefinance', 'Being paid'), settled: t('librefinance', 'Paid off'), removed: t('librefinance', 'Removed') }[status] || status
}

export function loanEvent(kind) {
  return { release: t('librefinance', 'Money received'), payment: t('librefinance', 'Installment paid'), early: t('librefinance', 'Early payment') }[kind] || kind
}

export function loanError(code) {
  return {
    invalid_loan: t('librefinance', 'Check the amount, number of installments, fees and dates.'),
    invalid_loan_rate: t('librefinance', 'Enter the interest a month in percent, such as 1.5.'),
    loan_account_incompatible: t('librefinance', 'Choose a liability account for the loan, an expense account for the fees and a bank account for the money.'),
    loan_category_incompatible: t('librefinance', 'Choose an expense category that posts to an expense account.'),
    loan_installment_not_next: t('librefinance', 'Installments are paid in order. Open the loan again and pay the next one.'),
    loan_installment_overdue: t('librefinance', 'Pay the overdue installment before paying early.'),
    loan_payment_out_of_order: t('librefinance', 'This date comes before another payment of the loan.'),
    early_payment_exceeds_balance: t('librefinance', 'The amount is higher than what is still owed.'),
    loan_event_not_newest: t('librefinance', 'Only the newest payment can be undone.'),
    concurrent_change: t('librefinance', 'Someone changed this at the same time. Open it again and review.'),
  }[code] || ''
}
