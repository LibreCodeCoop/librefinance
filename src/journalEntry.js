/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { t } from '@nextcloud/l10n'

export const emptyLine = () => ({ accountId: 0, debit: '', credit: '' })

/** Typed lines in minor units; an amount that cannot be read makes the line incomplete, never zero. */
export function entryLines(lines, parse) {
  return lines.map(line => {
    const side = text => String(text ?? '').trim() === '' ? 0 : parse(text)
    try {
      const [debitMinor, creditMinor] = [side(line.debit), side(line.credit)]
      const valid = Number(line.accountId) > 0 && debitMinor >= 0 && creditMinor >= 0 && (debitMinor > 0) !== (creditMinor > 0)
      return { accountId: Number(line.accountId), debitMinor, creditMinor, valid }
    } catch {
      return { accountId: Number(line.accountId), debitMinor: 0, creditMinor: 0, valid: false }
    }
  })
}

/** Lines nobody touched are left out. */
export const usedLines = lines => lines.filter(line => Number(line.accountId) || String(line.debit).trim() || String(line.credit).trim())

export function entryTotals(parsed) {
  const debitMinor = parsed.reduce((sum, line) => sum + line.debitMinor, 0)
  const creditMinor = parsed.reduce((sum, line) => sum + line.creditMinor, 0)
  return { debitMinor, creditMinor, differenceMinor: debitMinor - creditMinor,
    ready: parsed.length >= 2 && parsed.every(line => line.valid) && debitMinor === creditMinor }
}

/** A saved template as typed lines; zero shows the side of an amount to be typed. An account that is no longer usable has to be chosen again. */
export function fromTemplate(template, usable, format) {
  return template.lines.map(line => ({ ...emptyLine(), accountId: usable.has(line.accountId) ? line.accountId : 0,
    [line.side]: format(line.amountMinor) }))
}

/**
 * Lines to save: the side is where the amount is. A line without one keeps its account on the side the
 * user marks by typing zero; without any mark it is a debit.
 */
export function toTemplate(lines, parsed) {
  return lines.map((line, i) => {
    const credit = String(line.credit ?? '').trim() !== ''
    return { accountId: Number(line.accountId), side: credit ? 'credit' : 'debit', amountMinor: parsed[i].debitMinor + parsed[i].creditMinor }
  })
}

export function entryError(code) {
  return {
    entry_not_balanced: t('librefinance', 'Debits and credits must be equal.'),
    invalid_entry_line: t('librefinance', 'Each line needs an account and a debit or a credit.'),
    invalid_entry_lines: t('librefinance', 'An entry needs at least two lines, and at most 50.'),
    account_not_found: t('librefinance', 'An account of this entry is no longer available. Choose another one.'),
    account_not_postable: t('librefinance', 'A group of accounts receives no entries. Choose an account inside it.'),
    entry_template_limit: t('librefinance', 'This workspace already has 200 templates. Delete one first.'),
    fiscal_period_closed: t('librefinance', 'The accounting period of this date is closed. Reopen it to record this movement.'),
    concurrent_change: t('librefinance', 'Someone changed this at the same time. Open it again and review.'),
    invalid_memo: t('librefinance', 'Enter a description.'),
  }[code] || ''
}
