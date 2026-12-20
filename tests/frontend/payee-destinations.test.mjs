// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import test from 'node:test'
import assert from 'node:assert/strict'
import { KNOWN_BANKS, destinationDraft, destinationPayload, emptyDestinationDraft } from '../../src/payeeDestinations.js'

test('a new destination starts as a Pix key and pre-fills the holder from the contact', () => {
  const draft = emptyDestinationDraft('Ana Souza', '529.982.247-25')
  assert.equal(draft.method, 'pix_key')
  assert.equal(draft.holderName, 'Ana Souza')
  assert.equal(draft.holderTaxId, '529.982.247-25')
  assert.equal(draft.preferred, false)
})

test('a Pix key payload sends only the key fields', () => {
  const draft = { ...emptyDestinationDraft('Ana', '1'), keyType: 'email', pixKey: '  ana@example.org ', branch: '0001' }
  assert.deepEqual(destinationPayload(draft), { method: 'pix_key', keyType: 'email', pixKey: 'ana@example.org' })
})

test('a bank account payload sends blanks as null and fills a known ISPB from the bank code', () => {
  const draft = { ...emptyDestinationDraft('Ana Souza', '52998224725'), method: 'ted',
    bankCode: '756', branch: ' 0001 ', account: '12345678', accountDigit: '', pixKey: 'ignored' }
  assert.deepEqual(destinationPayload(draft), {
    method: 'ted', bankCode: '756', ispb: KNOWN_BANKS['756'], branch: '0001', account: '12345678',
    accountDigit: null, accountType: 'checking', holderName: 'Ana Souza', holderTaxId: '52998224725',
  })
})

test('a typed ISPB wins over the known one and an unknown bank gets none', () => {
  const draft = { ...emptyDestinationDraft(), method: 'pix_account', bankCode: '999', ispb: '' }
  assert.equal(destinationPayload(draft).ispb, null)
  assert.equal(destinationPayload({ ...draft, bankCode: '756', ispb: '12345678' }).ispb, '12345678')
})

test('known banks map 3-digit codes to 8-digit ISPBs', () => {
  for (const [code, ispb] of Object.entries(KNOWN_BANKS)) {
    assert.match(code, /^[0-9]{3}$/)
    assert.match(ispb, /^[0-9]{8}$/)
  }
})

test('editing a masked destination leaves hidden values empty', () => {
  const draft = destinationDraft({ id: 4, method: 'pix_account', keyType: null, pixKey: null, bankCode: null,
    ispb: '02038232', branch: '1', account: null, accountDigit: null, accountType: 'savings',
    holderName: 'Ana', holderTaxId: null, preferred: true })
  assert.equal(draft.id, 4)
  assert.equal(draft.account, '')
  assert.equal(draft.holderTaxId, '')
  assert.equal(draft.accountType, 'savings')
  assert.equal(draft.preferred, true)
})
