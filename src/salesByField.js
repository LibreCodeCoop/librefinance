/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { t } from '@nextcloud/l10n'
import { neutralizeCsvText } from './reportCsv.js'

/** Field types whose values repeat across invoices. */
const TYPES = ['select', 'contact', 'text', 'boolean']
export const groupingFields = fields => fields.filter(field => field.active && TYPES.includes(field.type))
  .map(field => ({ value: field.id, label: field.label }))

export function groupLabel(row) {
  if (row.value === null) return t('librefinance', 'Without a value')
  if (typeof row.value === 'boolean') return row.value ? t('librefinance', 'Yes') : t('librefinance', 'No')
  return row.label || '#' + row.value
}

const cell = value => {
  const text = String(value ?? '')
  return /[",\r\n]/.test(text) ? '"' + text.replace(/"/g, '""') + '"' : text
}
const text = value => cell(neutralizeCsvText(value))

/** One line per invoice, amounts in minor units, so the sums can be checked in a spreadsheet. */
export function salesByFieldCsv(fieldLabel, items) {
  const rows = [[text(fieldLabel), 'invoice', 'customer', 'issued', 'due', 'status', 'currency',
    'invoicedMinor', 'cancelledMinor', 'receivedMinor', 'openMinor', 'overdueMinor'].join(',')]
  for (const item of items) {
    const amounts = [item.invoicedMinor, item.cancelledMinor, item.receivedMinor, item.openMinor, item.overdueMinor]
    if (!amounts.every(Number.isSafeInteger)) throw new Error('Invalid exact minor units')
    rows.push([text(item.value === null ? '' : groupLabel(item)), text(item.number), text(item.contactName), item.issueOn, item.dueOn,
      item.status, item.currency, ...amounts].join(','))
  }
  return rows.join('\r\n') + '\r\n'
}
