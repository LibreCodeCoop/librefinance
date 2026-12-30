// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import test from 'node:test'
import assert from 'node:assert/strict'
import { documentSettingsPayload, invoicePdfPath } from '../../src/customerDocuments.js'

test('settings send blanks as null and only known bank fields', () => {
  assert.deepEqual(documentSettingsPayload({ language: 'en', companyId: 0, bank: { iban: ' X ', holder: '', extra: 'no' },
    notes: ' a ', footer: '' }), { language: 'en', companyId: null,
    bank: { holder: null, bank: null, iban: 'X', account: null, swift: null, details: null }, notes: 'a', footer: null })
})

test('a draft opens its preview and a version its stored file', () => {
  assert.match(invoicePdfPath(3, 9, { language: 'pt_BR' }), /\/api\/spaces\/3\/invoices\/9\/pdf-preview\?language=pt_BR$/)
  assert.match(invoicePdfPath(3, 9, { version: 2 }), /\/api\/spaces\/3\/invoices\/9\/pdfs\/2$/)
  assert.throws(() => invoicePdfPath(3, 0))
})
