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
const { canReadAll, canSubmit, claimForm, claimPayload, claimStatus, expenseError, itemWarnings } = await import('../../src/expenses.js')

const parseMoney = value => Math.round(Number(String(value).replace(',', '.')) * 100)
const amountInput = minor => (minor / 100).toFixed(2)

test('a stored expense goes back to the server unchanged', () => {
  const items = [{ spentOn: '2027-01-10', description: 'Taxi', amountMinor: 4210, fileId: 9 }]
  const claim = { kind: 'expense', title: 'Visit', notes: null, advanceId: 3, totalMinor: 4210,
    items: items.map(item => ({ ...item, receiptName: 'taxi.pdf', duplicates: [] })) }
  assert.deepEqual(claimPayload(claimForm(claim, { today: '2027-02-01', amountInput }), parseMoney),
    { kind: 'expense', title: 'Visit', notes: null, advanceId: 3, amountMinor: 0, items })
})

test('an advance sends an amount and never the expenses typed before', () => {
  const form = { ...claimForm(null, { today: '2027-02-01', amountInput }), kind: 'advance', title: ' Trip ', amount: '100,00', advanceId: 5 }
  assert.deepEqual(claimPayload(form, parseMoney),
    { kind: 'advance', title: 'Trip', notes: null, advanceId: null, amountMinor: 10000, items: [] })
})

test('the reviewer is told about missing and repeated receipts', () => {
  assert.deepEqual(itemWarnings({ receiptName: 'a.pdf', duplicates: [] }), [])
  assert.deepEqual(itemWarnings({ receiptName: null, duplicates: [{ reason: 'same_day_and_amount', claimId: null }] }),
    ['No receipt', 'Another item has the same day and amount'])
  assert.deepEqual(itemWarnings({ receiptName: 'a.pdf', duplicates: [{ reason: 'same_file', claimId: 7 }] }),
    ['This receipt is already in another item (#7)'])
})

test('the screen offers what each role may do, and errors never echo the response', () => {
  assert.deepEqual(['viewer', 'auditor', 'operator', 'manager', 'owner', undefined].map(role => [canSubmit(role), canReadAll(role)]),
    [[true, false], [false, true], [true, false], [true, true], [true, true], [false, false]])
  assert.equal(claimStatus({ status: 'approved', payable: { status: 'settled' } }), 'Paid')
  assert.equal(claimStatus({ status: 'approved', payable: null }), 'Approved')
  assert.match(expenseError({ response: { data: { error: 'expense_own_claim' } } }), /Somebody else/)
  assert.doesNotMatch(expenseError({ response: { data: { error: 'secret detail' } } }), /secret/)
})
