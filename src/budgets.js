/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { t } from '@nextcloud/l10n'

/** Twelve text fields to lines: an empty field is a month without a budget, not a budget of zero. */
export function budgetLines(months, texts, categoryId, valueId, parse) {
  return months.map((month, i) => ({ categoryId, ...(valueId ? { valueId } : {}), month,
    amountMinor: String(texts[i] ?? '').trim() === '' ? null : parse(texts[i]) }))
}

/** The saved amounts of one category (and value) as text, empty where there is no budget. */
export function budgetTexts(months, lines, categoryId, valueId, format) {
  const saved = new Map(lines.filter(line => line.categoryId === categoryId && (line.valueId ?? 0) === (valueId || 0))
    .map(line => [line.month, line.amountMinor]))
  return months.map(month => saved.has(month) ? format(saved.get(month)) : '')
}

/** One month of the comparison, or the whole year, with the rows that have something to show. */
export function budgetPeriod(comparison, month) {
  const pick = row => month ? row.months.find(cell => cell.month === month) : row.total
  return (comparison?.rows ?? []).map(row => ({ ...row, cell: pick(row) }))
    .filter(row => row.cell.budgetMinor !== null || row.cell.actualMinor !== 0 || Boolean(row.cell.committedMinor))
}

export function budgetState(state) {
  return {
    over: t('librefinance', 'Above budget'),
    warning: t('librefinance', 'Near the limit'),
    no_budget: t('librefinance', 'No budget'),
  }[state] || ''
}

/** One sentence about a purchase that was not confirmed yet; `money` formats minor units. */
export function budgetEffectText(effect, money) {
  const month = { month: effect.month.slice(5) + '/' + effect.month.slice(0, 4), budget: effect.label }
  // Shown as text by Vue, which escapes it.
  const plain = { escape: false, sanitize: false }
  if (effect.state === 'over') {
    return t('librefinance', 'This purchase goes {amount} over the budget of its category in {month} ({budget}).',
      { ...month, amount: money(-effect.remainingMinor) }, plain)
  }
  return t('librefinance', 'After this purchase, {amount} of the budget of its category will be left in {month} ({budget}).',
    { ...month, amount: money(effect.remainingMinor) }, plain)
}

export function budgetError(code) {
  return {
    budget_draft_exists: t('librefinance', 'There is already a draft of this year. Finish or delete it first.'),
    budget_copy_empty: t('librefinance', 'There is nothing to copy from that year.'),
    budget_empty: t('librefinance', 'Plan at least one month before approving.'),
    budget_approved: t('librefinance', 'An approved budget does not change. Start a new version.'),
    budget_category_incompatible: t('librefinance', 'Choose an active category of revenue or expense without subcategories.'),
    concurrent_change: t('librefinance', 'Someone changed this budget at the same time. Open it again and review.'),
  }[code] || ''
}
