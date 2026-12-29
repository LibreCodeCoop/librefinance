/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { neutralizeCsvText } from './reportCsv.js'

export const cashFlowActivities = ['operating', 'investing', 'financing']

/** Lines of the statement for the table and the file. `titles` maps keys to their text. */
export function cashFlowLines(data, titles) {
  const total = (key, amountMinor) => ({ type: 'total', key, name: titles[key], amountMinor })
  const lines = []
  for (const activity of cashFlowActivities) {
    const section = data.sections[activity]
    if (activity !== 'operating' && !section.lines.length) continue
    lines.push({ type: 'heading', key: activity, name: titles[activity] })
    if (activity === 'operating') lines.push(total('netResult', data.netResultMinor))
    lines.push(...section.lines.map(line => ({ type: 'account', key: activity + '-' + line.accountId, activity,
      accountId: line.accountId, code: line.code, name: line.name, reclassified: line.type === 'reclassified', amountMinor: line.amountMinor })))
    lines.push(total(activity + 'Total', section.totalMinor))
  }
  if (!data.balanced) lines.push(total('difference', data.differenceMinor))
  return [...lines, total('change', data.changeMinor), total('openingCash', data.openingCashMinor), total('closingCash', data.closingCashMinor)]
}

/** Accounts that have an activity: they receive entries, are not cash and enter the statement. */
export const classifiableAccounts = accounts => (accounts ?? []).filter(account => account.kind !== 'group' && !account.is_bank
  && !['memorandum', 'other'].includes(account.nature))

/** Sheet of the statement for xlsxFile(). `texts` has the title, the headings and the period. */
export function cashFlowSheet(lines, texts, precision) {
  const bold = text => ({ text, bold: true })
  return { name: texts.title, precision, widths: [16, 60, 20], rows: [
    [bold(texts.title)], [texts.period], [texts.currency], [],
    [bold(texts.code), bold(texts.account), bold(texts.amount)],
    ...lines.map(line => line.type === 'heading' ? [bold(line.name)]
      : line.type === 'total' ? ['', bold(line.name), { minor: line.amountMinor, bold: true }]
        : [line.code, line.reclassified ? texts.moved(line.name) : line.name, { minor: line.amountMinor }]),
  ] }
}

const cell = value => {
  const text = String(value ?? '')
  return /[",\r\n]/.test(text) ? '"' + text.replaceAll('"', '""') + '"' : text
}
const minor = value => {
  if (!Number.isSafeInteger(value)) throw new Error('Invalid exact minor units')
  return String(value)
}

/** CSV with exact minor units, one line per account and total. */
export function cashFlowCsv(lines, { currency, currencyPrecision, from, to }) {
  const rows = [['type', 'activity', 'code', 'name', 'currency', 'currencyPrecision', 'from', 'to', 'amountMinor']]
  for (const line of lines) {
    if (line.type === 'heading') continue
    rows.push([line.reclassified ? 'reclassified' : line.type, line.activity ?? line.key, neutralizeCsvText(line.code), neutralizeCsvText(line.name),
      currency, currencyPrecision, from, to, minor(line.amountMinor)])
  }
  return rows.map(row => row.map(cell).join(',')).join('\r\n') + '\r\n'
}
