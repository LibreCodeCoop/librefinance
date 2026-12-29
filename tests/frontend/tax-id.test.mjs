// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import test from 'node:test'
import assert from 'node:assert/strict'
import { formatTaxId } from '../../src/taxId.js'

test('CPF and CNPJ digits get their usual punctuation', () => {
  assert.equal(formatTaxId('52998224725'), '529.982.247-25')
  assert.equal(formatTaxId('11444777000161'), '11.444.777/0001-61')
})

test('any other identifier is shown as stored', () => {
  assert.equal(formatTaxId('52998224724'), '52998224724')
  assert.equal(formatTaxId('11111111111'), '11111111111')
  assert.equal(formatTaxId('11.444.777/0001-61'), '11.444.777/0001-61')
  assert.equal(formatTaxId('GB 123 4567 89'), 'GB 123 4567 89')
  assert.equal(formatTaxId(null), '')
})
