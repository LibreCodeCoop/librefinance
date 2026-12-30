// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import test, { mock } from 'node:test'
import assert from 'node:assert/strict'

// The Nextcloud packages read these when they load.
globalThis.window ??= { location: { href: 'https://cloud.example.org/' }, addEventListener() {} }
globalThis.location ??= { pathname: '/index.php/apps/librefinance/', href: 'https://cloud.example.org/', origin: 'https://cloud.example.org' }
globalThis.document ??= { head: { dataset: {} }, documentElement: { dataset: {} }, getElementsByTagName: () => [], querySelector: () => null, addEventListener() {} }
const { default: axios } = await import('@nextcloud/axios')
const { readRequest, refusal, requestSignatures, signer, wasRefused } = await import('../../src/services/libresign.js')

const answer = data => ({ data: { ocs: { data } } })
const item = over => ({ id: 9, nodeId: 40, status: 1, statusText: 'Ready to sign', requested_by: { userId: 'ana' }, signers: [], ...over })
const failure = (status, message) => Object.assign(new Error('synthetic'), { response: { status, data: { ocs: { data: { message } } } } })

test('the status, the refusal and its reason are the ones of LibreSign', async t => {
  t.after(() => mock.restoreAll())
  mock.method(axios, 'get', async () => answer({ data: [item({ status: 6, statusText: 'Canceled', signers: [
    { signRequestId: 1, displayName: 'Bia', status: 3, statusText: 'Rejected', rejection: { comment: 'Wrong date' } },
    { signRequestId: 2, displayName: 'Caio', status: 3, statusText: 'Rejected', rejection: { comment: 'Secret', commentPrivate: true } }] })] }))
  const read = await readRequest({ fileId: 40, requestId: 9 })
  assert.deepEqual([read.status, read.open, read.signed], ['Canceled', false, false])
  assert.deepEqual(read.signers.map(person => [person.name, person.status, person.refused, person.comment]),
    [['Bia', 'Rejected', true, 'Wrong date'], ['Caio', 'Rejected', true, '']])
})

test('a number that is not a request of this file shows nothing', async t => {
  t.after(() => mock.restoreAll())
  mock.method(axios, 'get', async () => answer({ data: [item({ nodeId: 41 }), item({ id: 8 })] }))
  assert.equal(await readRequest({ fileId: 40, requestId: 9 }), null)
})

test('an open request of the same person is used again, and no other is', async t => {
  t.after(() => mock.restoreAll())
  let requests = [item({ id: 5 })]
  mock.method(axios, 'get', async () => answer({ data: requests }))
  const post = mock.method(axios, 'post', async () => answer({ id: 12 }))
  const wanted = { fileId: 40, name: 'Contract', signers: [signer({ uid: 'bia' }), signer({ email: 'c@example.org' })], self: 'ana' }
  assert.deepEqual(await requestSignatures(wanted), { requestId: 5, found: true })
  requests = [item({ id: 5, requested_by: { userId: 'bia' } }), item({ id: 6, status: 6 }), item({ id: 7, status: 3 })]
  assert.deepEqual(await requestSignatures(wanted), { requestId: 12, found: false })
  assert.equal(post.mock.callCount(), 1)
  assert.deepEqual(post.mock.calls[0].arguments[1], { file: { nodeId: 40 }, name: 'Contract', status: 1, signers: [
    { identifyMethods: [{ method: 'account', value: 'bia', requirement: 'required' }] },
    { identifyMethods: [{ method: 'email', value: 'c@example.org', requirement: 'required' }] }] })
})

test('only a clear answer counts as a refusal', () => {
  assert.equal(refusal(failure(422, 'Not allowed')), 'Not allowed')
  assert.equal(wasRefused(failure(422, '')), true)
  for (const error of [failure(502, 'Gateway'), new Error('network')]) {
    assert.equal(wasRefused(error), false)
    assert.equal(refusal(error), '')
  }
})
