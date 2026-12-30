/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { t } from '@nextcloud/l10n'

/** What is left of the document after the parts typed so far; null while an amount is not a number. */
export function splitRemainder(totalMinor, rows, parse) {
  let rest = Number(totalMinor)
  for (const row of rows) {
    if (String(row.amount).trim() === '') continue
    try {
      const minor = Number(parse(row.amount))
      if (!Number.isSafeInteger(minor)) return null
      rest -= minor
    } catch {
      return null
    }
  }
  return rest
}

/** The rows as the server expects them, without empty ones. */
export const splitParts = (rows, parse) => rows.filter(row => Number(row.valueId) || String(row.amount).trim() !== '')
  .map(row => ({ valueId: Number(row.valueId), amountMinor: Number(parse(row.amount)) }))

export function splitError(code) {
  return {
    document_split_unbalanced: t('librefinance', 'The amounts must add up to the total of the document.'),
    document_split_invalid: t('librefinance', 'Use each value once, with an amount above zero, and never together with one that contains it.'),
    dimension_value_not_effective: t('librefinance', 'This value is not valid on the date of the document.'),
    dimension_value_archived: t('librefinance', 'This value is archived.'),
    invoice_concurrent_change: t('librefinance', 'The document changed at the same time. Open it again and review.'),
  }[code] || ''
}
