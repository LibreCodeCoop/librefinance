/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { documentCounterparts } from './categories.js'

// Choices offered to give a bank statement line its entry in the ledger.

/** How far (in percent) an open bill may be from the statement amount and still be suggested. */
export const NEAR_PERCENT = 10
export const MAX_SUGGESTIONS = 5

/** Inclusive bounds, in minor units, of the open bills suggested for a statement amount. */
export function nearAmountRange(amountMinor) {
  const amount = Math.abs(Number(amountMinor))
  return { min: Math.max(1, Math.ceil(amount * (100 - NEAR_PERCENT) / 100)),
    max: Math.floor(amount * (100 + NEAR_PERCENT) / 100) || 1 }
}

/**
 * Open payables or receivables, the closest amount first and then the closest due date.
 * `leftMinor` is what stays open after this money; a negative value means the statement
 * has more money than the bill, so it cannot settle it.
 */
export function openBillChoices(items, amountMinor, date, limit = MAX_SUGGESTIONS) {
  const amount = Math.abs(Number(amountMinor))
  const direction = Number(amountMinor) > 0 ? 'in' : 'out'
  const days = item => Math.abs(Date.parse(item.date) - Date.parse(date)) || 0
  return (items || [])
    .filter(item => item.source === 'obligation' && item.state === 'planned' && item.kind === direction)
    .map(item => ({ ...item, leftMinor: Math.abs(Number(item.amountMinor)) - amount }))
    .sort((a, b) => Math.abs(a.leftMinor) - Math.abs(b.leftMinor) || days(a) - days(b)
      || a.obligationId - b.obligationId)
    .slice(0, limit)
}

/** How many bills one statement line may settle; the server has the same limit. */
export const MAX_GROUP = 50
/** Ledger code of the own account the payments of a group pass through. */
export const PASSAGE_CODE = 'GROUPED'

/** Open payables or receivables that may be part of one statement line, the first due first. */
export function groupBillChoices(items, amountMinor) {
  const direction = Number(amountMinor) > 0 ? 'in' : 'out'
  return (items || [])
    .filter(item => item.source === 'obligation' && item.state === 'planned' && item.kind === direction)
    .sort((a, b) => String(a.date).localeCompare(String(b.date)) || a.obligationId - b.obligationId)
}

/** The ledger account told by the category of a bill, or 0 when the user has to choose one. */
export function groupCounterpart(bill, accounts, records, direction) {
  const category = bill.categoryId ? (records || []).find(c => Number(c.id) === Number(bill.categoryId)) : null
  const id = Number(category?.effective_account_id) || 0
  return documentCounterparts(accounts, records, direction, bill.categoryId ?? null)
    .some(account => Number(account.id) === id) ? id : 0
}

/** The passage account of the workspace, never the account of the statement itself. */
export function passageAccount(accounts, statementAccountId) {
  return (accounts || []).find(account => account.code === PASSAGE_CODE && account.is_bank && account.active
    && Number(account.id) !== Number(statementAccountId)) ?? null
}

/** Loaded entries that moved exactly this money in this account. */
export function loadedEntries(journals, accountId, amountMinor) {
  return (journals || []).filter(journal => journal.postings?.some(posting =>
    Number(posting.accountId) === Number(accountId) && Number(posting.amountMinor) === Number(amountMinor)))
    .map(journal => ({ journalId: Number(journal.id), effectiveOn: journal.effective_on, description: journal.memo || '' }))
}

/** Active categories without subcategories, of the direction, that lead to a ledger account. */
export function recordableCategory(records, amountMinor) {
  const parents = new Set((records || []).filter(c => c.parent_id !== null).map(c => Number(c.parent_id)))
  const kind = Number(amountMinor) > 0 ? 'income' : 'expense'
  return category => category.kind === kind && Boolean(category.active)
    && Boolean(category.effective_account_id) && !parents.has(Number(category.id))
}
