/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { neutralizeCsvText } from './reportCsv.js'

export const equityColumns = ['openingMinor', 'resultMinor', 'transferredMinor', 'otherMinor', 'closingMinor']

/** Accounts, the result not closed yet and the total, as lines of one table. */
export function equityLines(data, titles) {
  const amounts = item => Object.fromEntries(equityColumns.map(column => [column, item[column]]))
  return [
    ...data.accounts.map(account => ({ type: 'account', key: String(account.id), accountId: account.id, code: account.code,
      name: account.name, depth: account.depth, group: account.kind === 'group', ...amounts(account) })),
    ...['unclosedResult', 'totals'].map(key => ({ type: 'total', key, name: titles[key], ...amounts(data[key]) })),
  ]
}

/** Sheet of the statement for xlsxFile(). `texts` has the title, the headings and the period. */
export function equitySheet(lines, texts, precision) {
  const bold = text => ({ text, bold: true })
  return { name: texts.title, precision, widths: [16, 48, ...equityColumns.map(() => 20)], rows: [
    [bold(texts.title)], [texts.period], [texts.currency], [],
    [bold(texts.code), bold(texts.account), ...equityColumns.map(column => bold(texts.columns[column]))],
    ...lines.map(line => {
      const strong = line.type === 'total' || line.group
      return [line.code ?? '', { text: '  '.repeat(line.depth ?? 0) + line.name, bold: line.type === 'total' },
        ...equityColumns.map(column => ({ minor: line[column], bold: strong }))]
    }),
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
export function equityCsv(lines, { currency, currencyPrecision, from, to }) {
  const rows = [['type', 'code', 'name', 'currency', 'currencyPrecision', 'from', 'to', ...equityColumns]]
  for (const line of lines) {
    rows.push([line.type, neutralizeCsvText(line.code), neutralizeCsvText(line.name), currency, currencyPrecision, from, to,
      ...equityColumns.map(column => minor(line[column]))])
  }
  return rows.map(row => row.map(cell).join(',')).join('\r\n') + '\r\n'
}
