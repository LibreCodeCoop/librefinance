/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { neutralizeCsvText } from './reportCsv.js'

const lastDay = (year, month) => new Date(Date.UTC(year, month, 0)).getUTCDate()

/** The same day one year before; the last day of a month stays the last day. */
export function previousYearDate(date) {
  const [year, month, day] = date.split('-').map(Number)
  const last = lastDay(year - 1, month)
  const target = day === lastDay(year, month) ? last : Math.min(day, last)
  return String(year - 1).padStart(4, '0') + '-' + String(month).padStart(2, '0') + '-' + String(target).padStart(2, '0')
}

/**
 * Accounts of a section with the amount of each period. An account with an amount only in the
 * other period goes right after the one it followed there. `other` is null without a comparison.
 */
export function comparedAccounts(section, other = null) {
  const rows = section.accounts.map(account => ({ ...account, otherMinor: other ? 0 : null }))
  if (!other) return rows
  let previous = -1
  for (const account of other.accounts) {
    const index = rows.findIndex(row => row.id === account.id)
    if (index >= 0) {
      rows[index].otherMinor = account.amountMinor
      previous = index
    } else {
      rows.splice(++previous, 0, { ...account, amountMinor: 0, otherMinor: account.amountMinor })
    }
  }
  return rows
}

/**
 * Lines of a statement, ready for the table and the file. `titles` maps section
 * and total keys to their text. A line is a heading, an account or a total.
 */
export function statementLines(kind, data, other, titles) {
  const lines = []
  const section = (key) => {
    const rows = comparedAccounts(data.sections[key], other?.sections[key] ?? null)
    lines.push({ type: 'heading', key, name: titles[key] })
    lines.push(...rows.map(row => ({ type: 'account', key: key + '-' + row.id, accountId: row.id, section: key, code: row.code, name: row.name,
      depth: row.depth, group: row.kind === 'group', amountMinor: row.amountMinor, otherMinor: row.otherMinor })))
    return rows.length
  }
  const total = (key, read) => lines.push({ type: 'total', key, name: titles[key], amountMinor: read(data), otherMinor: other ? read(other) : null })
  if (kind === 'income_statement') {
    section('revenue')
    total('totalRevenue', item => item.sections.revenue.totalMinor)
    section('expense')
    total('totalExpense', item => item.sections.expense.totalMinor)
    total('netResult', item => item.netResultMinor)
    return lines
  }
  section('asset')
  total('totalAsset', item => item.sections.asset.totalMinor)
  section('liability')
  total('totalLiability', item => item.sections.liability.totalMinor)
  section('equity')
  total('unclosedResult', item => item.unclosedResultMinor)
  total('totalEquity', item => item.sections.equity.totalMinor + item.unclosedResultMinor)
  total('liabilitiesAndEquity', item => item.liabilitiesAndEquityMinor)
  // Kept apart: they never enter the totals above.
  for (const key of ['memorandum', 'other']) {
    if (data.sections[key].accounts.length || other?.sections[key].accounts.length) section(key)
  }
  return lines
}

/** Sheet of a statement for xlsxFile(). `texts` has the title, the account heading and the period labels. */
export function statementSheet(lines, texts, precision) {
  const compared = texts.periods.length > 1
  const amounts = (line, bold) => [line.amountMinor, ...(compared ? [line.otherMinor] : [])].map(minor => ({ minor, bold }))
  const bold = text => ({ text, bold: true })
  return { name: texts.title, precision, widths: [16, 48, ...texts.periods.map(() => 24)], rows: [
    [bold(texts.title)], [texts.currency], [],
    [bold(texts.code), bold(texts.account), ...texts.periods.map(bold)],
    ...lines.map(line => line.type === 'heading' ? [bold(line.name)]
      : line.type === 'total' ? ['', bold(line.name), ...amounts(line, true)]
        : [line.code, '  '.repeat(line.depth) + line.name, ...amounts(line, line.group)]),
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

/** CSV with exact minor units, one line per account and total; the comparison column only when there is one. */
export function statementCsv(lines, { currency, currencyPrecision, period, otherPeriod = '' }) {
  const rows = [['type', 'section', 'code', 'name', 'currency', 'currencyPrecision', 'period', 'amountMinor',
    ...(otherPeriod ? ['comparisonPeriod', 'comparisonMinor'] : [])]]
  for (const line of lines) {
    if (line.type === 'heading') continue
    rows.push([line.type, line.section ?? line.key, neutralizeCsvText(line.code), neutralizeCsvText(line.name),
      currency, currencyPrecision, period, minor(line.amountMinor),
      ...(otherPeriod ? [otherPeriod, minor(line.otherMinor)] : [])])
  }
  return rows.map(row => row.map(cell).join(',')).join('\r\n') + '\r\n'
}
