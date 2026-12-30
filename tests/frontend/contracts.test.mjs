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
const { approval, attentionLabel, contractError, contractForm, contractPayload, percentInput } = await import('../../src/contracts.js')

const parsePrice = value => Math.round(Number(String(value).replace(',', '.')) * 100)
const amountInput = minor => (minor / 100).toFixed(2)
const draft = {
  kind: 'supplier', number: 'F-1', contactId: 4, title: 'Hospedagem', startsOn: '2027-01-01', endsOn: null,
  responsible: null, notes: null, renewal: 'manual', noticeDays: 45,
  terms: { country: 'BR', region: null, firstIssueOn: '2027-01-10', frequency: 'monthly', interval: 1, endOfMonth: 'clamp',
    dueDays: 5, leadDays: 2, autoIssue: false, lines: [{ description: 'Servidor', quantity: 2, unitPriceMinor: 12345, taxRuleId: null }] },
}

test('a stored contract goes back to the server unchanged when nothing is edited', () => {
  const payload = contractPayload(contractForm(draft, { today: '2026-12-29', amountInput }), { parsePrice })
  assert.deepEqual(payload, draft)
})

test('a contract without billing sends no terms and a new one starts empty', () => {
  const form = contractForm(null, { today: '2026-12-29', amountInput, country: 'PT' })
  assert.equal(form.country, 'PT')
  assert.equal(form.firstIssueOn, '2026-12-29')
  form.billed = false
  assert.equal(contractPayload(form, { parsePrice }).terms, null)
})

test('percentages keep their exact text and refuse anything else', () => {
  assert.equal(percentInput(' 4,62 '), '4.62')
  assert.equal(percentInput('+10'), '10')
  assert.equal(percentInput('-3.0001'), '-3.0001')
  for (const wrong of ['', '0', '0,0', 'abc', '1.23456', '1e3', '4,6,2']) assert.equal(percentInput(wrong), '', wrong)
})

test('an approval carries the reviewed dates and amounts in order', () => {
  assert.deepEqual(approval([{ issueOn: '2027-01-10', totalMinor: 10 }, { issueOn: '2027-02-10', totalMinor: 11 }]),
    { approvedIssueOn: ['2027-01-10', '2027-02-10'], approvedTotalsMinor: [10, 11] })
})

test('the list shows an expired contract before the notice, and errors never echo the response', () => {
  assert.equal(attentionLabel({ expired: true, needsAttention: true }), 'Past its end date')
  assert.equal(attentionLabel({ needsAttention: true }), 'Notice period')
  assert.equal(attentionLabel({}), '')
  assert.doesNotMatch(contractError({ response: { data: { error: 'secret detail' } } }), /secret/)
  assert.match(contractError({ response: { data: { error: 'contract_terms_locked' } } }), /amendment/)
})
