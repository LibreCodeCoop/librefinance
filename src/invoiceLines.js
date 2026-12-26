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

const lineRule = line => Number(line.taxRuleId) || 0

/**
 * The tax of the whole invoice, read from its lines: the most used one, and whether some
 * line differs from it. Lines with a discount or several taxes keep their own choice.
 */
export function invoiceTaxOf(lines) {
  const counts = new Map()
  for (const line of lines) if (!line.components) counts.set(lineRule(line), (counts.get(lineRule(line)) || 0) + 1)
  const [rule = 0] = [...counts].sort((a, b) => b[1] - a[1])[0] || []
  return { rule, perLine: counts.size > 1 }
}

/** Give the invoice tax to the lines that follow it; `previous` limits it to lines still using that tax. */
export function applyInvoiceTax(lines, rule, previous = null) {
  for (const line of lines) {
    if (!line.components && (previous === null || lineRule(line) === previous)) line.taxRuleId = rule
  }
}

/** Whether some line is attributed to a customer of its own instead of the document's. */
export function hasLineAttribution(lines) {
  return lines.some(line => Number(line.attributedContactId) > 0)
}

/**
 * The attributed customer a new document sends: only the one the user chose, or the one copied from a
 * duplicated document. Otherwise nothing, so the server applies the supplier's default customer to a new
 * bill (the value prefilled in the form is only a hint of that default).
 */
export function newDocumentAttribution(form) {
  if (!form.attributedContactTouched) return {}
  return { attributedContactId: Number(form.attributedContactId) || null }
}

/** Lines inherit the document's attributed customer again (the advanced mode is turned off). */
export function clearLineAttribution(lines) {
  for (const line of lines) line.attributedContactId = 0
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
