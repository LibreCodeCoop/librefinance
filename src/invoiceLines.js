/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Quantity × unit price − discount of a form line in minor units, or null while the
 * line is incomplete. Display only: the server recalculates every amount and all taxes.
 */
export function invoiceLineAmount(line, { parsePrice, parseDiscount }) {
  try {
    const quantity = Number(line.quantity)
    if (!Number.isSafeInteger(quantity) || quantity < 1 || !String(line.price ?? '').trim()) return null
    const discount = line.components && String(line.discount ?? '').trim() ? Number(parseDiscount(line.discount)) : 0
    const amount = quantity * Number(parsePrice(line.price)) - discount
    return Number.isSafeInteger(amount) && amount >= 0 ? amount : null
  } catch { return null }
}

/** Switch a line between one tax and discount with several tax rules, keeping a single chosen rule. */
export function toggleLineComponents(line) {
  if (!line.components) {
    const rule = Number(line.taxRuleId) || 0
    return { ...line, components: true, taxRuleIds: rule > 0 ? [rule] : [], taxRuleId: 0 }
  }
  const rules = (line.taxRuleIds || []).map(Number)
  return { ...line, components: false, taxRuleId: rules.length === 1 ? rules[0] : 0,
    taxRuleIds: [], discount: '', persisted: null }
}
