// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
// Period shortcuts for list filters, computed from the workspace business date
// (YYYY-MM-DD) so they never depend on the browser time zone.

import { t } from '@nextcloud/l10n'

const pad = value => String(value).padStart(2, '0')
const iso = (year, month, day) => year + '-' + pad(month) + '-' + pad(day)
const lastDay = (year, month) => new Date(Date.UTC(year, month, 0)).getUTCDate()

/** A YYYY-MM-DD date moved by whole days. */
export function shiftDate(today, days) {
  const [year, month, day] = today.split('-').map(Number)
  const date = new Date(Date.UTC(year, month - 1, day + days))
  return iso(date.getUTCFullYear(), date.getUTCMonth() + 1, date.getUTCDate())
}

/** Shortcuts shown in the period filter, each a closed date range. */
export function periodPresets(today) {
  const [year, month] = today.split('-').map(Number)
  const previousMonth = month === 1 ? 12 : month - 1
  const previousMonthYear = month === 1 ? year - 1 : year
  return [
    { id: 'thisMonth', label: t('librefinance', 'This month'),
      from: iso(year, month, 1), through: iso(year, month, lastDay(year, month)) },
    { id: 'lastMonth', label: t('librefinance', 'Last month'),
      from: iso(previousMonthYear, previousMonth, 1),
      through: iso(previousMonthYear, previousMonth, lastDay(previousMonthYear, previousMonth)) },
    { id: 'last30', label: t('librefinance', 'Last 30 days'), from: shiftDate(today, -29), through: today },
    { id: 'thisYear', label: t('librefinance', 'This year'), from: iso(year, 1, 1), through: iso(year, 12, 31) },
    { id: 'lastYear', label: t('librefinance', 'Last year'), from: iso(year - 1, 1, 1), through: iso(year - 1, 12, 31) },
  ]
}

/** The shortcut that exactly matches a range, if any. */
export function matchingPreset(presets, from, through) {
  return presets.find(preset => preset.from === from && preset.through === through) || null
}
