// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
// Shapes of a quote between the server and the form; no browser globals.

export const emptyQuoteLine = () => ({ description: '', quantity: 1, price: '', taxRuleId: 0, components: false, discount: '', taxRuleIds: [],
  persisted: null, customFields: {} })

/** The form lines of a stored quote, ready for the editor of invoice items. */
export function quoteFormLines(lines, { amountInput, discountInput }) {
  return lines.map(line => {
    const components = Array.isArray(line.taxRuleIds) || Number.isInteger(line.discountMinor)
    return { ...emptyQuoteLine(), description: line.description, quantity: line.quantity, price: amountInput(line.unitPriceMinor),
      taxRuleId: line.taxRuleId || 0, components, taxRuleIds: [...line.taxRuleIds || []],
      discount: components ? discountInput(line.discountMinor || 0) : '' }
  })
}

/** Only what a quote keeps: item fields of modules belong to the invoice. */
export function quoteLine({ description, quantity, unitPriceMinor, ...rest }) {
  return { description, quantity, unitPriceMinor,
    ...Object.fromEntries(['taxRuleId', 'taxRuleIds', 'discountMinor'].filter(key => key in rest).map(key => [key, rest[key]])) }
}

/** The line of a registered product or service, replacing the first line while it is empty. */
export function addCatalogLine(lines, item, amountInput) {
  const line = { ...emptyQuoteLine(), description: item.name, price: amountInput(Number(item.sale_price_minor ?? item.unit_price_minor)), taxRuleId: lines.at(-1)?.taxRuleId || 0 }
  const blank = lines.length === 1 && !lines[0].description.trim() && !String(lines[0].price).trim()
  return blank ? [line] : [...lines, line]
}
