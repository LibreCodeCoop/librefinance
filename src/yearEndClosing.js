/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { t } from '@nextcloud/l10n'
import { accrualReason } from './accruals.js'

const FULL = 10000

/** Exact basis points of a percentage above 0 and up to 100 with two decimals; null when it is not one. */
export function percentToBasisPoints(value) {
  const match = /^(\d{1,3})(?:[.,](\d{1,2}))?$/.exec(String(value ?? '').trim())
  if (!match) return null
  const points = Number(match[1]) * 100 + Number((match[2] || '').padEnd(2, '0'))
  return points > 0 && points <= FULL ? points : null
}

/** The rules as the API takes them, or null while a row is incomplete, repeated or above 100% in total. */
export function closingRules(rows, remainderAccountId) {
  const seen = new Set([Number(remainderAccountId)])
  const rules = []
  let total = 0
  for (const row of rows) {
    const accountId = Number(row.accountId)
    const basisPoints = percentToBasisPoints(row.percent)
    if (!(accountId > 0) || seen.has(accountId) || basisPoints === null) return null
    seen.add(accountId)
    total += basisPoints
    rules.push({ accountId, basisPoints })
  }
  return total <= FULL ? rules : null
}

/** What to solve before closing, in words the reader can act on. */
export function closingBlockerReason({ kind, reason }) {
  if (kind === 'year') return t('librefinance', 'Revenue and expenses of earlier years are still open. Close those years first.')
  if (kind === 'journal') return t('librefinance', 'The debits and credits of this entry do not match.')
  // The accrual window words these two about its own fields.
  return {
    accrual_tax_account_missing: t('librefinance', 'It has taxes, and the account for them is not set in the accrual settings.'),
    accrual_account_incompatible: t('librefinance', 'An account in the accrual settings cannot receive postings.'),
  }[reason] || accrualReason(reason)
}

/** Closed mapping of closing failures; anything else keeps the generic message. */
export function closingError(code) {
  return {
    preview_stale: t('librefinance', 'The entries changed since the review. Review it again.'),
    closing_blocked: t('librefinance', 'There are pending items in this year. Review it again to see them.'),
    closing_empty: t('librefinance', 'There is no result left to close in this year.'),
    closing_unresolved: t('librefinance', 'Some result accounts are in another currency and cannot be closed.'),
    invalid_closing_rule: t('librefinance', 'Use each account once, with percentages that add up to at most 100%.'),
    invalid_closing_account: t('librefinance', 'Choose active equity accounts in the workspace currency.'),
    fiscal_year_not_prepared: t('librefinance', 'The year is not prepared.'),
    fiscal_period_closed: t('librefinance', 'The last period of the year is closed. Reopen it before closing the result.'),
  }[code] || ''
}
