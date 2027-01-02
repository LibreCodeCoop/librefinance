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
const { accountOptions, salesError, storeForm, storePayload, suggestDeposits } = await import('../../src/dailySales.js')

const deposits = [43000, 17970, -4400, 20000].map((openMinor, index) => ({ id: index + 1, openMinor }))

test('deposits are suggested only when they explain the bank entry exactly', () => {
  assert.deepEqual(suggestDeposits(deposits, 17970), [2])
  assert.deepEqual(suggestDeposits(deposits, 56570), [1, 2, 3])
  assert.deepEqual(suggestDeposits(deposits, 56571), [])
  assert.deepEqual(suggestDeposits([], 100), [])
})

test('names a waiting closing needs appear in the form of its store', () => {
  const store = { code: 'centro', name: 'Centro', active: true, roles: { tips: 7 }, methods: { Pix: 3 }, categories: { sales: 9 } }
  const form = storeForm(store, { methods: ['Pix', 'Vale'], categories: [], roles: [] })
  assert.deepEqual(form.methods, [{ name: 'Pix', accountId: 3 }, { name: 'Vale', accountId: 0 }])
  assert.equal(form.roles.tips, 7)
  assert.equal(form.roles.discounts, 0)
  form.methods[1].accountId = 4
  form.methods.push({ name: ' ', accountId: 5 })
  assert.deepEqual(storePayload(form), { name: 'Centro', roles: { tips: 7 }, methods: { Pix: 3, Vale: 4 }, categories: { sales: 9 } })
})

test('only active leaf accounts of the right class are offered', () => {
  const accounts = [
    { id: 1, name: 'Bank', class: 'asset', kind: 'leaf', active: true }, { id: 2, name: 'Assets', class: 'asset', kind: 'group', active: true },
    { id: 3, name: 'Old', class: 'asset', kind: 'leaf', active: false }, { id: 4, name: 'Sales', class: 'revenue', kind: 'leaf', active: true },
  ]
  assert.deepEqual(accountOptions(accounts, ['asset']).map(row => row.value), [0, 1])
})

test('a refused file says why', () => {
  assert.match(salesError({ response: { data: { error: 'closing_payments_mismatch' } } }), /do not add up/)
})
