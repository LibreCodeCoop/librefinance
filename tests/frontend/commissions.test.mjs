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
const { formatRate, monthOptions, parseRate } = await import('../../src/commissions.js')

test('months go back from the current one, across years', () => {
  assert.deepEqual(monthOptions('2027-02-28', 4, 'pt-BR').map(month => month.value), ['2027-02', '2027-01', '2026-12', '2026-11'])
  assert.equal(monthOptions('2026-12-31', 1, 'pt-BR')[0].label, 'dezembro de 2026')
})

test('a percentage is exact, with up to two decimal places', () => {
  assert.equal(parseRate('2,5'), 250)
  assert.equal(parseRate(' 100% '), 10000)
  assert.equal(parseRate('0,01'), 1)
  for (const bad of ['', '0', '-1', '100,01', '1,234', 'dez']) assert.equal(parseRate(bad), null, bad)
  assert.equal(formatRate(250, 'pt-BR'), '2,50%')
})
