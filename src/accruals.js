/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { t } from '@nextcloud/l10n'

/** Accounts offered for each setting: leaves of the class, never bank accounts. */
export function accrualAccountOptions(accounts, accountClass, optionalLabel = '') {
  const options = (accounts || []).filter(account => account.active && account.kind !== 'group' && !account.is_bank
    && account.class === accountClass)
    .sort((a, b) => String(a.code).localeCompare(String(b.code)))
    .map(account => ({ value: Number(account.id), label: account.code + ' · ' + account.name }))
  return optionalLabel ? [{ value: 0, label: optionalLabel }, ...options] : options
}

/** Why a document is not in the ledger yet, in words the reader can act on. */
export function accrualReason(code) {
  const known = {
    not_posted: t('librefinance', 'Not posted yet.'),
    category_missing: t('librefinance', 'It has no category. Choose one in the document.'),
    category_account_unresolved: t('librefinance', 'Its category has no ledger account.'),
    category_not_leaf: t('librefinance', 'Its category has subcategories. Choose one of them.'),
    category_not_found: t('librefinance', 'Its category is not active anymore.'),
    category_account_incompatible: t('librefinance', 'The ledger account of its category cannot receive postings.'),
    accrual_tax_account_missing: t('librefinance', 'It has taxes, and the account for them is not set below.'),
    accrual_account_incompatible: t('librefinance', 'One of the accounts below cannot receive postings.'),
    fiscal_period_closed: t('librefinance', 'The accounting period of its date is closed.'),
    historical_payment: t('librefinance', 'Part of it was paid in the previous system. Post it by hand.'),
    accrual_payment_unclear: t('librefinance', 'Its payment has more than one classification. Post it by hand.'),
    invoice_has_credit_notes: t('librefinance', 'It has credit notes. Post it by hand.'),
    permission_denied: t('librefinance', 'Who issued or changed it may not post to the ledger.'),
  }
  return known[code] || t('librefinance', 'It could not be posted. Try again.')
}

/** Closed mapping of settings failures; anything else keeps the generic message. */
export function accrualError(code) {
  return {
    accrual_start_in_use: t('librefinance', 'Documents were already posted from this date. The start date cannot change anymore.'),
    accrual_account_incompatible: t('librefinance', 'Choose active accounts of the right class that are not bank accounts.'),
    concurrent_change: t('librefinance', 'Someone changed these settings at the same time. Close this window, open it again and review.'),
  }[code] || ''
}
