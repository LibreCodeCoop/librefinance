/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { t } from '@nextcloud/l10n'
import { financeError } from './services/api.js'

export const expenseModule = 'librefinance_obligations'

// The server decides; these only choose what the screen offers.
export const canSubmit = role => ['viewer', 'operator', 'manager', 'owner'].includes(role)
export const canReadAll = role => ['auditor', 'manager', 'owner'].includes(role)

export function claimStatus(claim) {
  if (claim.status === 'approved' && claim.payable?.status === 'settled') return t('librefinance', 'Paid')
  return {
    draft: t('librefinance', 'Draft'), submitted: t('librefinance', 'Waiting for review'),
    approved: t('librefinance', 'Approved'), declined: t('librefinance', 'Declined'),
    cancelled: t('librefinance', 'Cancelled'), settled: t('librefinance', 'Closed'),
  }[claim.status] || claim.status
}
export const claimKind = claim => claim.kind === 'advance' ? t('librefinance', 'Advance') : t('librefinance', 'Expense')

/** What a reviewer must check on an item, as sentences. */
export function itemWarnings(item) {
  const warnings = item.duplicates.map(found => {
    const where = found.claimId ? ' (#' + found.claimId + ')' : ''
    return (found.reason === 'same_file' ? t('librefinance', 'This receipt is already in another item')
      : t('librefinance', 'Another item has the same day and amount')) + where
  })
  return item.receiptName ? warnings : [t('librefinance', 'No receipt'), ...warnings]
}

export function claimForm(claim, { today, amountInput }) {
  return {
    kind: claim?.kind || 'expense', title: claim?.title || '', notes: claim?.notes || '',
    advanceId: claim?.advanceId || 0, amount: claim?.kind === 'advance' ? amountInput(claim.totalMinor) : '',
    items: claim?.items.length ? claim.items.map(item => ({ spentOn: item.spentOn, description: item.description,
      amount: amountInput(item.amountMinor), fileId: item.fileId, receiptName: item.receiptName })) : [blankItem(today)],
  }
}
export const blankItem = today => ({ spentOn: today, description: '', amount: '', fileId: null, receiptName: null })

export function claimPayload(form, parseMoney) {
  const advance = form.kind === 'advance'
  return {
    kind: form.kind, title: form.title.trim(), notes: form.notes.trim() || null,
    advanceId: advance ? null : Number(form.advanceId) || null,
    amountMinor: advance ? parseMoney(form.amount) : 0,
    items: advance ? [] : form.items.map(item => ({ spentOn: item.spentOn, description: item.description.trim(),
      amountMinor: parseMoney(item.amount), fileId: item.fileId })),
  }
}

/** Closed vocabulary of expense codes; the response body is never echoed. */
export function expenseError(error) {
  const text = {
    expense_own_claim: t('librefinance', 'Somebody else must decide about your own claim.'),
    expense_claim_not_found: t('librefinance', 'This claim does not exist or is not visible to you.'),
    expense_status_conflict: t('librefinance', 'This claim changed meanwhile. Close it and open it again.'),
    concurrent_change: t('librefinance', 'This claim changed meanwhile. Close it and open it again.'),
    preview_changed: t('librefinance', 'The amount to pay changed. Check it again before deciding.'),
    receipt_not_found: t('librefinance', 'A receipt was not found in the files of the person who sent it.'),
    receipt_changed: t('librefinance', 'A receipt changed after it was attached. Attach it again.'),
    receipt_too_large: t('librefinance', 'A receipt can have at most 10 MB.'),
    advance_not_open: t('librefinance', 'This advance is not approved or is already closed.'),
    advance_not_paid: t('librefinance', 'This advance was not fully paid yet.'),
    advance_in_use: t('librefinance', 'An expense of this advance is waiting for review. Decide about it first.'),
    invalid_expense_date: t('librefinance', 'Check the dates: an expense cannot be in the future.'),
    invalid_expense_item: t('librefinance', 'Every expense needs a date, a description and an amount.'),
    invalid_expense_claim: t('librefinance', 'Say what the money is for, in up to 200 characters.'),
    expense_note_required: t('librefinance', 'Say why, in up to 500 characters.'),
  }[error?.response?.data?.error]
  return text || financeError(error)
}
