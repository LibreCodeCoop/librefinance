// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
// Payment terms as typed in the form and as the server stores them (basis points); no browser globals.

/** "12,5" or "12.5" percent as exact basis points, or null. */
export function percentToBps(text) {
  const match = /^(\d{1,3})(?:[.,](\d{1,2}))?$/.exec(String(text ?? '').trim())
  if (!match) return null
  const bps = Number(match[1]) * 100 + Number((match[2] ?? '').padEnd(2, '0'))
  return bps <= 10000 ? bps : null
}

export function bpsToPercent(bps, separator = ',') {
  const cents = String(bps % 100).padStart(2, '0').replace(/0+$/, '')
  return Math.trunc(bps / 100) + (cents ? separator + cents : '')
}

/** Equal shares that add up to exactly 100%; the last one takes the remainder. */
export function equalShares(count) {
  const share = Math.floor(10000 / count)
  return Array.from({ length: count }, (_, index) => index === count - 1 ? 10000 - share * (count - 1) : share)
}

export function emptyTerm() {
  return { id: 0, name: '', active: true, version: 0, businessDays: 'next', rows: [{ days: '30', percent: '100' }],
    discountOn: false, discountDays: '', discountPercent: '', lateOn: false, graceDays: '0', finePercent: '', interestPercent: '' }
}

export function termForm(term) {
  return { ...emptyTerm(), id: term.id, name: term.name, active: term.active, version: term.version, businessDays: term.businessDays,
    rows: term.installments.map(row => ({ days: String(row.days), percent: bpsToPercent(row.shareBps) })),
    ...(term.discount ? { discountOn: true, discountDays: String(term.discount.withinDays), discountPercent: bpsToPercent(term.discount.bps) } : {}),
    ...(term.late ? { lateOn: true, graceDays: String(term.late.graceDays), finePercent: bpsToPercent(term.late.fineBps),
      interestPercent: bpsToPercent(term.late.monthlyInterestBps) } : {}) }
}

/** The definition to send, or null when something is missing or the shares do not add up to 100%. */
export function termDefinition(form) {
  const whole = text => /^\d{1,4}$/.test(String(text).trim()) ? Number(text) : null
  const optional = text => String(text).trim() === '' ? 0 : percentToBps(text)
  const installments = form.rows.map(row => ({ days: whole(row.days), shareBps: percentToBps(row.percent) }))
  const discount = form.discountOn ? { withinDays: whole(form.discountDays), bps: percentToBps(form.discountPercent) } : null
  const late = form.lateOn ? { graceDays: whole(form.graceDays), fineBps: optional(form.finePercent),
    monthlyInterestBps: optional(form.interestPercent) } : null
  const values = [...installments, discount, late].filter(Boolean).flatMap(Object.values)
  if (values.includes(null) || installments.reduce((sum, row) => sum + row.shareBps, 0) !== 10000
    || installments.some((row, index) => index > 0 && row.days <= installments[index - 1].days)
    || (late && late.fineBps + late.monthlyInterestBps === 0)) return null
  return { installments, businessDays: form.businessDays, discount, late }
}

/** One holiday per line: a date (YYYY-MM-DD) and an optional name. Null when a line has no valid date. */
export function parseHolidays(text) {
  const rows = String(text).split('\n').map(line => line.trim()).filter(Boolean)
    .map(line => /^(\d{4}-\d{2}-\d{2})(?:\s+(.*))?$/.exec(line))
  return rows.includes(null) ? null : rows.map(([, on, name]) => ({ on, name: name ?? '' }))
}

export function holidayText(holidays) {
  return holidays.map(holiday => (holiday.on + ' ' + holiday.name).trim()).join('\n')
}
