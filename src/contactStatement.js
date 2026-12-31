// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
// CSV of a statement of account; no browser globals.
import { neutralizeCsvText } from './reportCsv.js'

const cell = text => /[",\r\n]/.test(text) ? '"' + text.replace(/"/g, '""') + '"' : text

/** One row per line, each with its currency: amounts are exact minor units and currencies are never added. */
export function statementCsv(statement) {
  const rows = [['currency', 'type', 'date', 'due_on', 'number', 'description', 'amount_minor', 'balance_minor']]
  for (const account of statement.accounts) {
    for (const amount of [account.openingMinor, account.closingMinor]) {
      if (!Number.isSafeInteger(amount)) throw new Error('Invalid exact minor units')
    }
    rows.push([account.currency, 'opening', statement.from, '', '', '', '', account.openingMinor])
    for (const entry of account.entries) {
      if (!Number.isSafeInteger(entry.amountMinor) || !Number.isSafeInteger(entry.balanceMinor)) throw new Error('Invalid exact minor units')
      rows.push([account.currency, entry.type, entry.date, entry.dueOn, neutralizeCsvText(entry.number), neutralizeCsvText(entry.description),
        entry.amountMinor, entry.balanceMinor])
    }
    rows.push([account.currency, 'closing', statement.through, '', '', '', '', account.closingMinor])
    for (const open of account.open) {
      rows.push([account.currency, 'open_document', open.issuedOn, open.dueOn, neutralizeCsvText(open.number), neutralizeCsvText(open.description),
        open.amountMinor, open.openMinor])
    }
  }
  return rows.map(row => row.map(value => cell(String(value))).join(',')).join('\r\n') + '\r\n'
}
