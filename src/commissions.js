/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { t } from '@nextcloud/l10n'
import { formatMinorUnits, ledgerLocale, parseMinorUnits } from './money.js'
import { financeError } from './services/api.js'

/** Months from this one back, newest first, as choices. */
export function monthOptions(today, count = 24, locale = ledgerLocale()) {
  const format = new Intl.DateTimeFormat(locale, { month: 'long', year: 'numeric', timeZone: 'UTC' })
  const [year, month] = today.split('-').map(Number)
  return Array.from({ length: count }, (_, index) => {
    const date = new Date(Date.UTC(year, month - 1 - index, 1))
    return { value: date.toISOString().slice(0, 7), label: format.format(date) }
  })
}

/** "2,5" is 250 hundredths of one percent. Null when it is not a percentage from 0.01 to 100. */
export function parseRate(value) {
  try {
    const rate = parseMinorUnits(String(value).replace('%', '').trim(), 2)
    return rate >= 1 && rate <= 10000 ? rate : null
  } catch {
    return null
  }
}
export const formatRate = (bps, locale = ledgerLocale()) => formatMinorUnits(bps, 2, locale) + '%'

export const basisLabel = basis => basis === 'invoiced'
  ? t('librefinance', 'of the amount invoiced') : t('librefinance', 'of the amount received')

export function commissionError(cause) {
  const messages = {
    commission_field_in_use: t('librefinance', 'A month was already closed with this field, so it can no longer change.'),
    commission_month_closed: t('librefinance', 'This month is already closed. Choose a later month.'),
    commission_month_open: t('librefinance', 'The month can be closed after it ends.'),
    commission_preview_changed: t('librefinance', 'The sales changed since you opened this month. Check the amounts again.'),
    commission_person_required: t('librefinance', 'Choose first the contact that receives this commission.'),
    commission_rule_ended: t('librefinance', 'This rule already has an end.'),
    due_before_issue: t('librefinance', 'The due date cannot be before today.'),
  }
  return messages[cause?.response?.data?.error] ?? financeError(cause)
}
