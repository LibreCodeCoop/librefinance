/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { t } from '@nextcloud/l10n'

/** Counted less expected; null while nothing valid was typed. An empty field is not zero. */
export function countDifference(text, expectedMinor, parse) {
  if (String(text ?? '').trim() === '') return null
  try {
    const counted = Number(parse(String(text)))
    return Number.isSafeInteger(counted) && counted >= 0 ? counted - expectedMinor : null
  } catch {
    return null
  }
}

/** Whether closing with this count needs a word of explanation. */
export const needsExplanation = (session, difference) => Boolean(session?.openingDifferenceMinor) || Boolean(difference)

export function approvalLabel(approval) {
  return { none: t('librefinance', 'No difference'), pending: t('librefinance', 'Difference to approve'), posted: t('librefinance', 'Difference posted') }[approval] || approval
}

export function cashError(code) {
  return {
    cash_session_already_open: t('librefinance', 'This register is already open.'),
    cash_session_closed: t('librefinance', 'This session is closed and cannot be changed.'),
    cash_session_changed: t('librefinance', 'A new entry arrived. Check the expected amount again before closing.'),
    cash_explanation_required: t('librefinance', 'Explain the difference before closing.'),
    cash_difference_already_posted: t('librefinance', 'This difference was already posted.'),
    cash_account_incompatible: t('librefinance', 'This account cannot be used here.'),
    invalid_cash_amount: t('librefinance', 'Enter a valid amount.'),
  }[code] || ''
}
