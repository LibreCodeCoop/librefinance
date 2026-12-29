// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Adds the months of a summary breakdown into one row per currency and category,
 * largest first. Amounts are exact decimal strings of minor units, so they are
 * added as BigInt; the share is null when the total is not positive.
 */
export function categoryTotals(rows, field) {
  const totals = new Map()
  const sums = new Map()
  for (const row of rows ?? []) {
    const minor = BigInt(row[field] ?? 0)
    if (minor === 0n) continue
    const key = row.currency + '|' + row.categoryId
    const entry = totals.get(key) ?? { currency: row.currency, categoryId: Number(row.categoryId), value: 0n }
    entry.value += minor
    totals.set(key, entry)
    sums.set(row.currency, (sums.get(row.currency) ?? 0n) + minor)
  }
  return [...totals.values()].filter(entry => entry.value !== 0n)
    .sort((a, b) => a.currency.localeCompare(b.currency) || (a.value < b.value ? 1 : a.value > b.value ? -1 : 0)
      || a.categoryId - b.categoryId)
    .map(({ value, ...entry }) => {
      const sum = sums.get(entry.currency)
      return { ...entry, minor: String(value),
        share: sum > 0n && value >= 0n ? Number(value * 1000n / sum) / 10 : null }
    })
}
