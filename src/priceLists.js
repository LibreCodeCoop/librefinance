// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
// Price rules between the form and the server; no browser globals.

/** Percent typed by a person ("12,5") to basis points, or null. */
export function percentToBps(value) {
  const match = /^(\d{1,3})(?:[.,](\d{1,2}))?$/.exec(String(value ?? '').trim())
  if (!match) return null
  const bps = Number(match[1]) * 100 + Number((match[2] || '').padEnd(2, '0'))
  return bps <= 10000 ? bps : null
}

export const bpsToPercent = bps => {
  const cents = String(bps % 100).padStart(2, '0').replace(/0+$/, '')
  return Math.floor(bps / 100) + (cents ? ',' + cents : '')
}

export const emptyRule = () => ({ itemId: 0, minQuantity: '1', mode: 'percent', value: '' })

/** The rule to send, or null when something is missing or wrong. parsePrice turns an amount into minor units or throws. */
export function rulePayload(rule, parsePrice) {
  const minQuantity = /^\d{1,7}$/.test(String(rule.minQuantity).trim()) ? Number(rule.minQuantity) : 0
  let value
  try { value = rule.mode === 'percent' ? percentToBps(rule.value) : parsePrice(rule.value) } catch { value = null }
  if (!rule.itemId || minQuantity < 1 || value === null) return null
  return { itemId: Number(rule.itemId), minQuantity, mode: rule.mode, value }
}
