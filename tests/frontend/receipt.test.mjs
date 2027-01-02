// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { register } from 'node:module'

const stubs = {
  '@nextcloud/axios': 'export default () => { throw new Error("no request expected") }',
  '@nextcloud/router': 'export const generateUrl = path => path',
  '@nextcloud/l10n': 'export const t = (_, message) => message; export const getLocale = () => "en_US"',
}
register('data:text/javascript,' + encodeURIComponent(`
  const stubs = ${JSON.stringify(stubs)}
  export function resolve(specifier, context, nextResolve) {
    if (Object.hasOwn(stubs, specifier)) {
      return { url: 'data:text/javascript,' + encodeURIComponent(stubs[specifier]), shortCircuit: true }
    }
    return nextResolve(specifier, context)
  }
`))
const { receiptBlocks } = await import('../../src/receipt.js')

const receipt = overrides => ({
  journalId: 12, number: '0007/2027', direction: 'received', amountMinor: 123456, currency: 'BRL', paidOn: '2027-01-10',
  description: 'Synthetic sale', paymentMethod: 'Pix', documentNumber: 'INV-1', partyName: 'Synthetic customer',
  partyDocument: null, reversed: false, issuer: { name: 'Synthetic shop', taxId: null, logoCompanyId: null },
  layout: { paperMm: 58, showLogo: true, customerDocument: 'hidden', footer: 'Thank you' }, prints: 0, ...overrides,
})
const money = (minor, record) => record.currency + ' ' + minor / 100
const texts = blocks => blocks.map(block => block.text || block.label + ': ' + block.value)
const notices = blocks => blocks.filter(block => block.type === 'notice').map(block => block.text)

test('a receipt says what was paid and that it is not a fiscal document', () => {
  const blocks = receiptBlocks(receipt(), { money })
  assert.deepEqual(notices(blocks), ['NOT A FISCAL DOCUMENT'])
  assert.deepEqual(blocks.find(block => block.type === 'total'), { type: 'total', label: 'Total', value: 'BRL 1234.56' })
  assert.ok(texts(blocks).includes('Receipt number: 0007/2027'))
  assert.equal(blocks.at(-1).text, 'Thank you')
  assert.ok(!texts(blocks).some(text => text.startsWith('Customer document')))
})

test('a copy and a reversed payment are both marked before the amounts', () => {
  const blocks = receiptBlocks(receipt({ reversed: true, number: null, direction: 'paid' }), { copy: true, money })
  assert.deepEqual(notices(blocks), ['REVERSED PAYMENT - THIS RECEIPT IS NOT VALID', 'COPY', 'NOT A FISCAL DOCUMENT'])
  assert.ok(blocks.findIndex(block => block.text === 'COPY') < blocks.findIndex(block => block.type === 'total'))
  assert.ok(texts(blocks).includes('Receipt number: #12'))
  assert.ok(texts(blocks).includes('Paid to: Synthetic customer'))
})
