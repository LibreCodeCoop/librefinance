// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import test from 'node:test'
import assert from 'node:assert/strict'
import { addCatalogLine, emptyQuoteLine, quoteFormLines, quoteLine } from '../../src/quotes.js'

const inputs = { amountInput: minor => String(minor), discountInput: minor => String(minor) }

test('a stored line comes back to the form with its tax or its discount', () => {
  const [single, several] = quoteFormLines([{ description: 'A', quantity: 2, unitPriceMinor: 100, taxRuleId: 7 },
    { description: 'B', quantity: 1, unitPriceMinor: 50, taxRuleIds: [1, 2], discountMinor: 5 }], inputs)
  assert.deepEqual([single.price, single.taxRuleId, single.components], ['100', 7, false])
  assert.deepEqual([several.components, several.taxRuleIds, several.discount], [true, [1, 2], '5'])
})

test('only what a quote keeps is sent', () => {
  assert.deepEqual(quoteLine({ id: 9, description: 'A', quantity: 1, unitPriceMinor: 0, taxRuleId: null, customFields: { 1: 'x' } }),
    { description: 'A', quantity: 1, unitPriceMinor: 0, taxRuleId: null })
})

test('a registered item fills the empty first line, then adds lines', () => {
  const one = addCatalogLine([emptyQuoteLine()], { name: 'Serviço', unit_price_minor: 800, sale_price_minor: 900 }, inputs.amountInput)
  assert.deepEqual([one.length, one[0].description, one[0].price], [1, 'Serviço', '900'])
  assert.equal(addCatalogLine(one, { name: 'Outro', unit_price_minor: 1 }, inputs.amountInput).length, 2)
})
