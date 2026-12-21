// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import assert from 'node:assert/strict'
import { register } from 'node:module'
import test from 'node:test'

const stubs = {
  '@nextcloud/axios': 'export default config => globalThis.paymentRequestStub(config)',
  '@nextcloud/router': 'export const generateUrl = path => "/index.php" + path',
  '@nextcloud/l10n': 'export const t = (_, message, vars) => vars ? message.replace(/\\{(\\w+)\\}/g, (_, k) => vars[k]) : message; export const getLocale = () => "en_US"',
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
const { bindFinanceSelection } = await import('../../src/services/api.js')
const {
  approvePaymentBatch, buildDestination, buildItem, changePaymentBatch, createPaymentBatch, deletePaymentApprovalRule,
  destinationForm, itemCounts, listPaymentBatches, normalizePixKey, paymentError, refreshPaymentBatch,
  savePaymentApprovalRule, scheduleParts, scheduleSeconds, updatePaymentBatch,
} = await import('../../src/services/paymentBatches.js')

const context = '5f0b8e3a-2b7c-4c1e-9d0e-6a1f2b3c4d5e'

function capture(t) {
  const requests = []
  const selection = { spaceId: 7, context }
  const unbind = bindFinanceSelection(() => selection)
  t.after(unbind)
  t.after(() => { delete globalThis.paymentRequestStub })
  globalThis.paymentRequestStub = config => {
    requests.push(config)
    return Promise.resolve({ data: { ok: true } })
  }
  return requests
}

test('batch requests go to the banking routes of the selected workspace', async (t) => {
  const requests = capture(t)
  await listPaymentBatches(7)
  await listPaymentBatches(7, { status: 'pending_approval', afterId: 40 })
  await createPaymentBatch(7, { connectionId: '3', description: 'Production', scheduledAt: 1800000000, items: [] })
  await updatePaymentBatch(7, 9, { expectedVersion: 2, description: 'Production', scheduledAt: 1800000000, items: [], bankScheduling: true })
  await changePaymentBatch(7, 9, 'submit', 3)
  await approvePaymentBatch(7, 9, 'a'.repeat(64))
  await refreshPaymentBatch(7, 9)
  await savePaymentApprovalRule(7, { connectionId: 0, requiredApprovals: 1, twoApprovalsFromCents: 0,
    preparerMayApprove: false, exemptUserIds: ['ana', 'ana', 'bia'] })
  await deletePaymentApprovalRule(7, 3)
  const base = '/index.php/apps/librefinance/api/spaces/7'
  assert.deepEqual(requests.map(r => [r.method, r.url.slice(base.length), r.data]), [
    ['GET', '/payment-batches', undefined],
    ['GET', '/payment-batches?status=pending_approval&afterId=40', undefined],
    ['POST', '/payment-batches', { connectionId: 3, description: 'Production', scheduledAt: 1800000000, items: [], bankScheduling: false }],
    ['PUT', '/payment-batches/9', { expectedVersion: 2, description: 'Production', scheduledAt: 1800000000, items: [], bankScheduling: true }],
    ['POST', '/payment-batches/9/submit', { expectedVersion: 3 }],
    ['POST', '/payment-batches/9/approve', { contentHash: 'a'.repeat(64) }],
    ['POST', '/payment-batches/9/refresh', {}],
    ['PUT', '/payment-approval-rules', { connectionId: 0, requiredApprovals: 1, twoApprovalsFromCents: null,
      preparerMayApprove: false, exemptUserIds: ['ana', 'bia'] }],
    ['DELETE', '/payment-approval-rules/3', undefined],
  ])
  assert.ok(requests.every(r => r.headers['X-LibreFinance-Context'] === context))
  assert.throws(() => changePaymentBatch(7, 9, 'approve', 3))
})

test('Pix keys are sent in the canonical DICT form', () => {
  assert.equal(normalizePixKey('cpf', '529.982.247-25'), '52998224725')
  assert.equal(normalizePixKey('cnpj', '11.222.333/0001-81'), '11222333000181')
  assert.equal(normalizePixKey('email', ' Pessoa@Example.ORG '), 'pessoa@example.org')
  assert.equal(normalizePixKey('phone', '(11) 98765-4321'), '+5511987654321')
  assert.equal(normalizePixKey('phone', '+55 11 98765-4321'), '+5511987654321')
  assert.equal(normalizePixKey('evp', 'ABCDEF01-2345-6789-ABCD-EF0123456789'), 'abcdef01-2345-6789-abcd-ef0123456789')
})

test('destinations carry only the fields of their method', () => {
  const pix = destinationForm()
  Object.assign(pix, { keyType: 'cpf', key: '529.982.247-25', branch: '1', account: '2' })
  assert.deepEqual(buildDestination(pix), { method: 'pix_key', keyType: 'cpf', key: '52998224725' })
  const ted = destinationForm({ method: 'ted', ispb: '12345678', bankCode: '001', branch: '1234', account: '5678',
    accountDigit: '9', accountType: 'checking', holderName: ' Ana ', holderTaxId: '529.982.247-25' })
  assert.deepEqual(buildDestination(ted), { method: 'ted', ispb: '12345678', bankCode: '001', branch: '1234',
    account: '5678', accountDigit: '9', accountType: 'checking', holderName: 'Ana', holderTaxId: '52998224725' })
})

test('items pay the open amount of a payable unless an amount is typed', () => {
  const destination = { ...destinationForm(), keyType: 'cpf', key: '52998224725' }
  assert.deepEqual(buildItem({ destination, obligationId: 5, contactId: 2, payeeTaxId: '529.982.247-25',
    description: ' March ', amountCents: 0 }, 41), {
    destination: { method: 'pix_key', keyType: 'cpf', key: '52998224725' }, description: 'March',
    payeeTaxId: '52998224725', contactId: 2, obligationId: 5, counterAccountId: 41,
  })
  assert.deepEqual(buildItem({ destination, amountCents: 1234 }, 41), {
    destination: { method: 'pix_key', keyType: 'cpf', key: '52998224725' }, amountCents: 1234,
  })
})

test('schedules are typed and shown in the workspace calendar (Brasília here)', () => {
  const zone = 'America/Sao_Paulo'
  const seconds = scheduleSeconds('2027-01-15', '09:30', zone)
  assert.equal(seconds, Date.UTC(2027, 0, 15, 12, 30) / 1000)
  assert.deepEqual(scheduleParts(seconds, zone), { date: '2027-01-15', time: '09:30' })
  assert.equal(scheduleSeconds('2027-01-15', '', zone), 0)
  assert.equal(scheduleSeconds('15/01/2027', '09:30', zone), 0)
  // Another workspace calendar, with summer time: the same wall clock is another instant.
  assert.equal(scheduleSeconds('2027-07-15', '09:30', 'Europe/Lisbon'), Date.UTC(2027, 6, 15, 8, 30) / 1000)
  assert.deepEqual(scheduleParts(Date.UTC(2027, 6, 15, 8, 30) / 1000, 'Europe/Lisbon'), { date: '2027-07-15', time: '09:30' })
})

test('item counts and known error codes', () => {
  assert.deepEqual(itemCounts([{ status: 'paid' }, { status: 'failed' }, { status: 'sent' }, { status: 'pending' }]),
    { paid: 1, failed: 1, cancelled: 0, open: 2 })
  const answer = (status, error) => ({ response: { status, data: { error } } })
  assert.equal(paymentError(answer(422, 'payment_amount_exceeds_payable')), 'The amount is more than what is still open.')
  assert.equal(paymentError(answer(403, 'payment_preparer_cannot_approve')), 'Whoever prepared the batch cannot approve it.')
  assert.equal(paymentError(answer(422, 'something_else <b>')), 'Financial operation failed')
})
