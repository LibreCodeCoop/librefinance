/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { t } from '@nextcloud/l10n'
import { financeError } from './services/api.js'

/** Account classes each part of a closing may use, as the server checks them. */
export const roleClasses = Object.freeze({
  discounts: ['revenue', 'expense'], cancellations: ['revenue', 'expense'], refunds: ['revenue', 'expense'],
  taxes: ['liability', 'revenue'], tips: ['liability', 'revenue'], shipping: ['revenue', 'liability'],
  paymentFees: ['expense'], platformFees: ['expense'], customerBalances: ['liability'], cashDifferences: ['expense', 'revenue'],
})
export const roleName = role => ({
  discounts: t('librefinance', 'Discounts'), cancellations: t('librefinance', 'Cancellations'),
  refunds: t('librefinance', 'Refunds'), taxes: t('librefinance', 'Taxes charged'), tips: t('librefinance', 'Tips'),
  shipping: t('librefinance', 'Shipping charged'), paymentFees: t('librefinance', 'Card and payment fees'),
  platformFees: t('librefinance', 'Platform fees'), customerBalances: t('librefinance', 'Balances owed to customers'),
  cashDifferences: t('librefinance', 'Cash differences'),
}[role] || role)
export const categoryName = name => name === 'sales' ? t('librefinance', 'All sales') : name
export const closingStatus = status => ({
  received: t('librefinance', 'To check'), posted: t('librefinance', 'Posted'),
  superseded: t('librefinance', 'Replaced'), discarded: t('librefinance', 'Discarded'),
}[status] || status)

export function accountOptions(accounts, classes) {
  return [{ value: 0, label: t('librefinance', 'Not chosen yet') },
    ...accounts.filter(row => row.active && row.kind !== 'group' && classes.includes(row.class))
      .map(row => ({ value: Number(row.id), label: row.name, account: row }))]
}

/** Editable copy of a store; `missing` are names a waiting closing needs. */
export function storeForm(store, missing = null) {
  const rows = (map, names) => [...new Set([...Object.keys(map || {}), ...names])]
    .map(name => ({ name, accountId: Number(map?.[name] || 0) }))
  return {
    code: store?.code || '', name: store?.name || '', active: store?.active ?? true,
    roles: Object.fromEntries(Object.keys(roleClasses).map(role => [role, Number(store?.roles?.[role] || 0)])),
    methods: rows(store?.methods, missing?.methods || []),
    categories: rows(store?.categories, missing?.categories || (store ? [] : ['sales'])),
  }
}
export function storePayload(form) {
  const map = rows => Object.fromEntries(rows.filter(row => row.name.trim() && Number(row.accountId))
    .map(row => [row.name.trim(), Number(row.accountId)]))
  return {
    name: form.name.trim(),
    roles: Object.fromEntries(Object.entries(form.roles).filter(([, id]) => Number(id)).map(([role, id]) => [role, Number(id)])),
    methods: map(form.methods), categories: map(form.categories),
  }
}

/**
 * Deposits that explain a bank entry exactly: one of them, or the first ones in the order they are
 * expected. Nothing when no such group exists, so a person chooses.
 */
export function suggestDeposits(deposits, amountMinor) {
  const single = deposits.find(row => row.openMinor === amountMinor)
  if (single) return [single.id]
  let sum = 0
  for (let index = 0; index < deposits.length; index++) {
    sum += deposits[index].openMinor
    if (sum === amountMinor) return deposits.slice(0, index + 1).map(row => row.id)
  }
  return []
}

/** Closed vocabulary of codes; the response body is never echoed. */
export function salesError(error) {
  const text = {
    closing_invalid_file: t('librefinance', 'This is not a daily sales file. Compare it with the example in the documentation.'),
    closing_unknown_format: t('librefinance', 'The file says another format or version.'),
    closing_unknown_field: t('librefinance', 'The file has a field the format does not know. Customer data is never accepted.'),
    closing_sensitive_data: t('librefinance', 'The file seems to have a card number. Remove it.'),
    invalid_closing: t('librefinance', 'A name, code or quantity in the file is missing or not valid.'),
    invalid_closing_amount: t('librefinance', 'An amount in the file is not valid. Use a decimal point and no thousands separator.'),
    invalid_closing_date: t('librefinance', 'Check the date: it is not valid for this closing.'),
    closing_payments_mismatch: t('librefinance', 'The payments do not add up to the sales minus discounts, cancellations and refunds, plus taxes, tips and shipping.'),
    closing_categories_mismatch: t('librefinance', 'The categories do not add up to the gross sales.'),
    closing_currency_mismatch: t('librefinance', 'The file is in another currency.'),
    closing_revision_conflict: t('librefinance', 'This closing was already received with other values. Send the correction with the next revision number.'),
    closing_outdated: t('librefinance', 'A later revision of this closing was already received.'),
    closing_date_changed: t('librefinance', 'A correction cannot change the day of the sales.'),
    closing_mapping_incomplete: t('librefinance', 'Choose the accounts that are missing first.'),
    closing_status_conflict: t('librefinance', 'This closing changed meanwhile. Close it and open it again.'),
    closing_preview_changed: t('librefinance', 'The entry changed. Check it again before posting.'),
    concurrent_change: t('librefinance', 'This changed meanwhile. Close it and open it again.'),
    sales_store_not_found: t('librefinance', 'The store of this file is not registered or is inactive.'),
    sales_store_code_conflict: t('librefinance', 'Another store already uses this code.'),
    invalid_sales_store: t('librefinance', 'Give the store a name, and a code with letters, digits, dots, hyphens or underscores.'),
    invalid_sales_mapping: t('librefinance', 'Every name can appear only once and needs an account.'),
    sales_account_incompatible: t('librefinance', 'An account does not fit its use, or is inactive.'),
    sales_token_limit: t('librefinance', 'This store already has 10 credentials. Revoke one first.'),
    sales_payout_mismatch: t('librefinance', 'The chosen deposits minus the fee must equal the bank entry.'),
    sales_deposit_exceeded: t('librefinance', 'A deposit cannot receive more than what is open.'),
    bank_transaction_matched: t('librefinance', 'This bank entry was already used.'),
    fiscal_period_closed: t('librefinance', 'The accounting period of this date is closed.'),
  }[error?.response?.data?.error]
  return text || financeError(error)
}
