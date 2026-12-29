/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { neutralizeCsvText } from './reportCsv.js'

const minor = value => {
  if (typeof value !== 'string' || !/^(?:0|[1-9]\d*)$/.test(value)) throw new Error('Invalid exact minor units')
  return BigInt(value)
}
const cell = value => {
  const text = String(value ?? '')
  return /[",\r\n]/.test(text) ? '"' + text.replaceAll('"', '""') + '"' : text
}

/** File of a journal book, one line per debit or credit. It is finished only when the pages add up to the whole book. */
export function createJournalBookExport(book) {
  const entries = []
  const lines = ['number,journalId,date,memo,reversedJournalId,accountCode,accountName,currency,currencyPrecision,debitMinor,creditMinor']
  let count = 0
  let debit = 0n
  let credit = 0n
  return {
    append(page) {
      if (page.snapshot !== book.snapshot) throw new Error('Journal book changed')
      for (const journal of page.journals) {
        if (journal.number !== ++count) throw new Error('Journal book is incomplete')
        for (const posting of journal.postings) {
          debit += minor(posting.debitMinor)
          credit += minor(posting.creditMinor)
          entries.push([{ text: String(journal.number) }, { date: journal.date }, journal.memo, posting.code, posting.name,
            ...[posting.debitMinor, posting.creditMinor].map(value => value === '0' ? '' : { minor: value })])
          lines.push([journal.number, journal.id, journal.date, neutralizeCsvText(journal.memo), journal.reversedJournalId,
            neutralizeCsvText(posting.code), neutralizeCsvText(posting.name), book.currency, book.currencyPrecision,
            posting.debitMinor, posting.creditMinor].map(cell).join(','))
        }
      }
    },
    /** Sheet for xlsxFile(), checked like the CSV. `texts` has the title, the headings and the period. */
    sheet(texts) {
      this.finish()
      const bold = text => ({ text, bold: true })
      return { name: texts.title, precision: book.currencyPrecision, widths: [10, 12, 48, 16, 40, 20, 20], rows: [
        [bold(texts.title)], [texts.period], [texts.currency], [], texts.columns.map(bold), ...entries,
        ['', '', '', '', bold(texts.total), { minor: book.debitMinor, bold: true }, { minor: book.creditMinor, bold: true }],
      ] }
    },
    finish() {
      if (count !== book.journalCount || debit !== minor(book.debitMinor) || credit !== minor(book.creditMinor)) {
        throw new Error('Journal book is incomplete')
      }
      return lines.join('\r\n') + '\r\n'
    },
  }
}
