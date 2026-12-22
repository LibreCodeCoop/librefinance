// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
// Comparison operators of the list filters, as in Akaunting: equal, different,
// greater than, less than and between. The server only knows inclusive ranges
// (amountMin/amountMax, from/through) and `exclude`, which inverts a filter;
// these helpers turn what the user typed into that and back again.

import { shiftDate } from './filterPresets.js'

export const AMOUNT_OPERATORS = Object.freeze(['between', 'eq', 'neq', 'gt', 'lt'])
// "Different from a date" is not offered: no list needs everything but one day.
export const PERIOD_OPERATORS = Object.freeze(['between', 'eq', 'gt', 'lt'])

/** Amounts are integer minor units, so "greater than 10,00" is "at least 10,01". */
export function amountFromInput(op, first, second = null) {
  const value = Number(first ?? 0)
  if (op === 'between') {
    const max = Number(second ?? 0)
    if (value < 0 || max < 0 || (value && max && value > max)) return null
    return { op, min: value, max }
  }
  if (!Number.isSafeInteger(value)) return null
  if (op === 'eq' || op === 'neq') return value > 0 ? { op, min: value, max: value } : null
  if (op === 'gt') return value >= 0 ? { op, min: value + 1, max: 0 } : null
  if (op === 'lt') return value > 1 ? { op, min: 0, max: value - 1 } : null
  return null
}

/** The operator and the typed amounts of an applied amount filter. */
export function amountInput(value) {
  const op = AMOUNT_OPERATORS.includes(value?.op) ? value.op : 'between'
  const min = value?.min || 0
  const max = value?.max || 0
  if (op === 'gt') return { op, first: min - 1, second: 0 }
  if (op === 'lt') return { op, first: max + 1, second: 0 }
  if (op === 'eq' || op === 'neq') return { op, first: min, second: 0 }
  return { op, first: min, second: max }
}

/** Dates are whole days, so "after 10/01" starts on 11/01. */
export function periodFromInput(op, first, second = '') {
  if (op === 'between') {
    if (first && second && first > second) return null
    return { op, from: first || '', through: second || '' }
  }
  if (!first) return null
  if (op === 'eq') return { op, from: first, through: first }
  if (op === 'gt') return { op, from: shiftDate(first, 1), through: '' }
  if (op === 'lt') return { op, from: '', through: shiftDate(first, -1) }
  return null
}

/** The operator and the typed dates of an applied period filter. */
export function periodInput(value) {
  const op = PERIOD_OPERATORS.includes(value?.op) ? value.op : 'between'
  if (op === 'eq') return { op, first: value.from, second: '' }
  if (op === 'gt') return { op, first: value.from ? shiftDate(value.from, -1) : '', second: '' }
  if (op === 'lt') return { op, first: value.through ? shiftDate(value.through, 1) : '', second: '' }
  return { op, first: value?.from || '', second: value?.through || '' }
}

/**
 * The server's `exclude` parameter: the inverted choice filters ("is not")
 * whose value is set, plus the amount when it must be different.
 */
export function exclusionParam(negated = {}, applied = {}, amount = null) {
  const names = Object.keys(negated).filter(name => negated[name] && applied[name])
  if (amount?.op === 'neq' && amount.min) names.push('amount')
  return names.join(',')
}

/** URL parser for the inverted filters of a screen (a closed list). */
export function exclusionList(allowed) {
  return raw => {
    const names = [...new Set(String(raw).split(',').filter(Boolean))]
    return names.length && names.every(name => allowed.includes(name)) ? names.join(',') : undefined
  }
}

/** The inverted filters of a URL value, as { name: true }. */
export function negatedFromList(list, allowed) {
  const names = String(list || '').split(',')
  return Object.fromEntries(allowed.map(name => [name, names.includes(name)]))
}
