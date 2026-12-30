/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { t } from '@nextcloud/l10n'

/** The currencies the server accepts for an invoice of a workspace in reais; both have two decimal places. */
export const FOREIGN_CURRENCIES = ['USD', 'EUR']

/** "5,25" or "5.25" as typed to the exact decimal text of a rate, or null. Never rounded. */
export function rateText(text) {
  const value = String(text ?? '').trim().replace(',', '.')
  return /^(0|[1-9]\d{0,11})(\.\d{1,12})?$/.test(value) && /[1-9]/.test(value) ? value : null
}

/** Total of the items in minor units, or null while an item is incomplete. */
export function foreignTotal(lines, parse) {
  let total = 0n
  for (const line of lines) {
    if (!/^[1-9]\d{0,9}$/.test(String(line.quantity ?? '').trim())) return null
    try {
      const price = BigInt(parse(String(line.price ?? '')))
      if (price < 0n) return null
      total += BigInt(String(line.quantity).trim()) * price
    } catch {
      return null
    }
  }
  return total > 0n && total <= 9000000000000n ? Number(total) : null
}

/** What the person will see happen: received plus fee less the share of the invoice at the rate of the issue. */
export function exchangeDifference(invoice, foreignMinor, receivedMinor, feeMinor) {
  const open = invoice.openMinor
  if (!(foreignMinor >= 1) || foreignMinor > open || !(receivedMinor >= 1) || !(feeMinor >= 0)) return null
  const book = BigInt(invoice.bookTotalMinor - invoice.bookPaidMinor)
  const settled = Number((2n * book * BigInt(foreignMinor) + BigInt(open)) / (2n * BigInt(open)))
  return { settledMinor: settled, differenceMinor: receivedMinor + feeMinor - settled }
}

export function foreignError(code) {
  return {
    exchange_rate_missing: t('librefinance', 'Choose a recorded exchange rate. LibreFinance never assumes one.'),
    exchange_rate_after_issue: t('librefinance', 'The exchange rate is newer than the invoice. Choose one up to the date of issue.'),
    foreign_accounts_missing: t('librefinance', 'A manager must choose the accounts of exchange gains, losses and bank fees first.'),
    foreign_account_incompatible: t('librefinance', 'Choose a revenue account for gains and expense accounts for losses and fees.'),
    category_missing: t('librefinance', 'Give the invoice an income category first.'),
    invoice_accrual_pending: t('librefinance', 'This invoice is not in the ledger yet. Post it in the accrual settings first.'),
    invoice_overpayment: t('librefinance', 'The amount is higher than what is still open.'),
    invoice_number_conflict: t('librefinance', 'This number is already in use.'),
    invoice_concurrent_change: t('librefinance', 'Someone changed this at the same time. Open it again and review.'),
    concurrent_change: t('librefinance', 'Someone changed this at the same time. Open it again and review.'),
    invalid_payment: t('librefinance', 'Check the amounts of the payment.'),
    invalid_invoice_lines: t('librefinance', 'Each item needs a description, a quantity and a price.'),
    invalid_invoice_total: t('librefinance', 'The total of the invoice must be higher than zero.'),
  }[code] || ''
}
