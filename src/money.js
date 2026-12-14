// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { getLocale, t } from '@nextcloud/l10n'

const MAX_MINOR = 9000000000000

function limitsError() {
  return new Error(t('librefinance', 'Amount outside the permitted limits.'))
}

function validatePrecision(precision) {
  if (!Number.isInteger(precision) || precision < 0 || precision > 3) {
    throw limitsError()
  }
}

/** Convert a positive decimal amount to exact minor units at the given precision. */
export function toMinorUnits(value, precision = 2) {
  validatePrecision(precision)
  const match = /^(\d{1,13})(?:[.,](\d{1,3}))?$/.exec(String(value).trim())
  const [, units, fraction = ''] = match ?? []
  // Scale zero needs 13 whole digits to reach MAX_MINOR. Base-100 input keeps its 12-digit limit.
  const maxWholeDigits = precision === 0 ? 13 : 12
  if (!match || units.length > maxWholeDigits || fraction.length > precision) {
    if (precision === 2) {
      throw new Error(t('librefinance', 'Enter a valid amount with up to two decimal places.'))
    }
    throw limitsError()
  }
  // At most 15 digits, so converting the assembled integer to Number is exact.
  const amount = Number(units + fraction.padEnd(precision, '0'))
  if (amount === 0 || amount > MAX_MINOR) {
    throw limitsError()
  }
  return amount
}


/**
 * Parse a non-negative exact minor-unit amount such as a line discount.
 * Empty input and zero are an exact zero; negatives, malformed text and
 * excess fraction digits are rejected, never rounded.
 */
export function parseMinorUnits(value, precision = 2) {
  validatePrecision(precision)
  const input = String(value ?? '').trim()
  if (input === '') return 0
  const zero = /^0(?:[.,](0{1,3}))?$/.exec(input)
  if (zero && (zero[1]?.length ?? 0) <= precision) return 0
  return toMinorUnits(input, precision)
}

/** Exact editable decimal text of non-negative stored minor units; '' when not representable. */
export function formatMinorUnits(minor, precision = 2, locale = getLocale()) {
  validatePrecision(precision)
  const value = exactInteger(minor)
  if (value === null || value < 0 || value > MAX_MINOR) return ''
  const scale = 10 ** precision
  const whole = String(Math.floor(value / scale))
  if (precision === 0) return whole
  const decimal = new Intl.NumberFormat(ledgerLocale(locale), { useGrouping: false }).formatToParts(1.1)
    .find(part => part.type === 'decimal')?.value
  return whole + (decimal === ',' ? ',' : '.') + String(value % scale).padStart(precision, '0')
}

/** Nextcloud locale, independent of the selected language and stored currency. */
export function ledgerLocale(locale = getLocale()) {
  try {
    return Intl.getCanonicalLocales(locale?.replaceAll('_', '-') || 'pt-BR')[0]
  } catch {
    return 'pt-BR'
  }
}

/** Present signed minor units at the supplied precision, which defaults to base 100. */
export function formatLedgerMoney(minor, currency = 'BRL', locale = getLocale(), precision = 2) {
  validatePrecision(precision)
  const value = exactInteger(minor)
  if (value === null) throw limitsError()
  const amount = BigInt(value)
  const scale = 10n ** BigInt(precision)
  const absolute = amount < 0n ? -amount : amount
  const whole = absolute / scale
  // A safe integer can still lose minor units when divided into a Number.
  // Format the whole magnitude and localized fractional digits separately.
  const signedWhole = amount < 0n
    ? (whole === 0n ? -0 : -whole)
    : (Object.is(value, -0) ? -0 : whole)
  const formatter = new Intl.NumberFormat(ledgerLocale(locale), {
    style: 'currency',
    currency,
    minimumFractionDigits: precision,
    maximumFractionDigits: precision,
  })
  const fraction = new Intl.NumberFormat(ledgerLocale(locale), {
    minimumIntegerDigits: Math.max(1, precision),
    useGrouping: false,
    maximumFractionDigits: 0,
  }).format(absolute % scale)
  return formatter.formatToParts(signedWhole)
    .map(part => part.type === 'fraction' ? fraction : part.value).join('')
}

/**
 * Resolve the server-owned scale. A record without its own metadata may use
 * the current workspace's scale only when it belongs to that same currency.
 * Legacy BRL without either metadata field retains its existing scale.
 */
export function resolveMoneyContext(workspace, record = workspace) {
  if (!record || typeof record !== 'object') return null
  const explicit = Object.hasOwn(record, 'currencyPrecision') || Object.hasOwn(record, 'currencyMetadataVersion')
  const currency = record.currency ?? (!explicit ? workspace?.currency : null)
  if (typeof currency !== 'string' || !/^[A-Z]{3}$/.test(currency)) return null
  if (explicit) {
    const precision = record.currencyPrecision
    if (!Number.isInteger(precision) || precision < 0 || precision > 3
      || (currency === 'BRL' && precision !== 2)
      || record.currencyMetadataVersion !== 1) return null
    return { currency, precision }
  }
  if (record !== workspace && currency === workspace?.currency) return resolveMoneyContext(workspace)
  return currency === 'BRL' ? { currency, precision: 2 } : null
}

/** Existing posting flows use one functional currency, never an implicit conversion. */
export function parseContextMoney(value, workspace, records = [], { allowZero = false } = {}) {
  const context = resolveMoneyContext(workspace)
  if (!context || records.some(record => {
    if (record == null) return false
    const selected = resolveMoneyContext(workspace, record)
    return !selected || selected.currency !== context.currency || selected.precision !== context.precision
  })) throw limitsError()
  const input = String(value).trim()
  if (allowZero && /^0(?:[.,]0{1,3})?$/.test(input)
    && (input.split(/[.,]/)[1]?.length ?? 0) <= context.precision) return 0
  return toMinorUnits(input, context.precision)
}

function exactInteger(minor) {
  if (typeof minor !== 'number' && !(typeof minor === 'string' && /^-?\d+$/.test(minor))) return null
  const value = Number(minor)
  return Number.isSafeInteger(value) ? value : null
}

/** Total debits in the functional unit of a balanced journal, independent of leg order. */
export function journalDebitTotal(postings) {
  if (!Array.isArray(postings) || postings.length < 2) return null
  let debit = 0
  let credit = 0
  for (const posting of postings) {
    const amount = exactInteger(posting?.amountMinor)
    if (amount === null) return null
    if (amount > 0) debit += amount
    if (amount < 0) credit -= amount
    if (!Number.isSafeInteger(debit) || !Number.isSafeInteger(credit)) return null
  }
  return debit > 0 && debit === credit ? debit : null
}

export function formatContextMoney(minor, workspace, record = workspace, locale = getLocale()) {
  const context = resolveMoneyContext(workspace, record)
  const value = exactInteger(minor)
  return context && value !== null
    ? formatLedgerMoney(value, context.currency, locale, context.precision)
    : t('librefinance', 'Unavailable')
}

/** Rehydrate editable decimal text from exact stored minor units. */
export function formatContextInput(minor, workspace, record = workspace, locale = getLocale()) {
  const context = resolveMoneyContext(workspace, record)
  const value = exactInteger(minor)
  if (!context || value === null || Math.abs(value) > MAX_MINOR) return ''
  const magnitude = Math.abs(value)
  const scale = 10 ** context.precision
  const sign = value < 0 ? '-' : ''
  const whole = String(Math.floor(magnitude / scale))
  if (context.precision === 0) return sign + whole
  const decimal = new Intl.NumberFormat(ledgerLocale(locale), { useGrouping: false }).formatToParts(1.1)
    .find(part => part.type === 'decimal')?.value
  return sign + whole + (decimal === ',' ? ',' : '.')
    + String(magnitude % scale).padStart(context.precision, '0')
}
