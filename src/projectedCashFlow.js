/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/** Query string of the projected cash-flow report; only known, valid options are sent. */
export function projectedCashFlowQuery({ asOf = '', months = 6, includeDrafts = true } = {}) {
  const query = new URLSearchParams()
  if (/^\d{4}-\d{2}-\d{2}$/.test(asOf)) query.set('asOf', asOf)
  const count = Number(months)
  query.set('months', String(Number.isInteger(count) && count >= 1 && count <= 24 ? count : 6))
  query.set('includeDrafts', includeDrafts ? 'true' : 'false')
  return query.toString()
}

/** "2027-01" -> "January 2027" in the page language (or the given locale). */
export function projectedMonthLabel(month, locale) {
  if (typeof month !== 'string' || !/^\d{4}-(0[1-9]|1[0-2])$/.test(month)) return String(month ?? '')
  const [year, number] = month.split('-').map(Number)
  const lang = locale ?? ((typeof document !== 'undefined' && document.documentElement?.lang) || undefined)
  return new Intl.DateTimeFormat(lang, { month: 'long', year: 'numeric', timeZone: 'UTC' })
    .format(new Date(Date.UTC(year, number - 1, 1)))
}
