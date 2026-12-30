/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { n, t } from '@nextcloud/l10n'

const DAYS = [0, 1, 2, 3, 5, 7, 15, 30]

/** Days before the due date as select options, with the saved one even if it is not a usual choice. */
export function daysBeforeOptions(current) {
  return [...new Set([...DAYS, Number(current)])].filter(Number.isInteger).sort((a, b) => a - b).map(days => ({
    value: days,
    label: days === 0 ? t('librefinance', 'Only on the due date')
      : n('librefinance', '%n day before and on the due date', '%n days before and on the due date', days),
  }))
}

export const reminderKindOptions = () => [
  { value: 'both', label: t('librefinance', 'Payables and receivables') },
  { value: 'payable', label: t('librefinance', 'Only payables') },
  { value: 'receivable', label: t('librefinance', 'Only receivables') },
]

/** The request that saves one workspace's reminders, with one change applied. */
export function dueReminderPayload(reminder, change = {}) {
  const { notifications, kinds, daysBefore, showDetails, calendarAlarms } = { ...reminder, ...change }
  return { notifications, kinds, daysBefore, showDetails, calendarAlarms }
}
