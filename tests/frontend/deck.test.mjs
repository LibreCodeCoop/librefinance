// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import test, { mock } from 'node:test'
import assert from 'node:assert/strict'

// The Nextcloud packages read these when they load.
globalThis.window ??= { location: { href: 'https://cloud.example.org/' }, addEventListener() {} }
globalThis.location ??= { pathname: '/index.php/apps/librefinance/', href: 'https://cloud.example.org/', origin: 'https://cloud.example.org' }
globalThis.document ??= { head: { dataset: {} }, documentElement: { dataset: {} }, getElementsByTagName: () => [], querySelector: () => null, addEventListener() {} }
const { default: axios } = await import('@nextcloud/axios')
const { boards, cardFromUrl, createCard, hasRecordUrl, readCard } = await import('../../src/services/deck.js')

const url = 'https://cloud.example.org/apps/librefinance/?view=documents&spaceId=5&record=invoice-1'
const failure = status => Object.assign(new Error('synthetic'), { response: { status } })

test('the address of a card is read, and nothing else', () => {
  assert.deepEqual(cardFromUrl('https://cloud.example.org/index.php/apps/deck/board/3/card/44'), { boardId: 3, cardId: 44 })
  assert.deepEqual(cardFromUrl('https://cloud.example.org/apps/deck/#/board/3/card/44/details'), { boardId: 3, cardId: 44 })
  for (const value of ['', 'https://cloud.example.org/apps/deck/board/3', 'https://cloud.example.org/apps/deck/board/3/card/4x']) assert.equal(cardFromUrl(value), null)
})

test('a record is not confused with another whose number starts the same', () => {
  assert.equal(hasRecordUrl({ description: 'See ' + url }, url), true)
  assert.equal(hasRecordUrl({ description: url + '2' }, url), false)
  assert.equal(hasRecordUrl({ description: url + '2 and ' + url + '.' }, url), true)
  assert.equal(hasRecordUrl({}, url), false)
})

test('a card of a lost answer is used again, and a card already linked is not', async t => {
  t.after(() => mock.restoreAll())
  mock.method(axios, 'get', async () => ({ data: [{ id: 7, title: 'To do', cards: [{ id: 70, description: url }, { id: 71, description: url }] }] }))
  const post = mock.method(axios, 'post', async () => ({ data: { id: 99 } }))
  const put = mock.method(axios, 'put', async () => { throw failure(400) })
  const wanted = { boardId: 3, stackId: 8, title: 'Follow up', dueOn: '', assignTo: 'ana', url }
  assert.deepEqual(await createCard({ ...wanted, linkedCardIds: [70] }), { boardId: 3, stackId: 7, cardId: 71, found: true })
  assert.equal(post.mock.callCount(), 0)
  assert.deepEqual(await createCard({ ...wanted, linkedCardIds: [70, 71] }), { boardId: 3, stackId: 8, cardId: 99, found: false, assigned: false })
  assert.equal(put.mock.callCount(), 1)
  assert.deepEqual(post.mock.calls[0].arguments[1], { title: 'Follow up', type: 'plain', order: 999, description: url, duedate: null })
})

test('a card that the person cannot open is hidden, and a broken Deck is an error', async t => {
  t.after(() => mock.restoreAll())
  const link = { boardId: 3, stackId: 7, cardId: 70 }
  for (const status of [403, 404]) {
    mock.method(axios, 'get', async () => { throw failure(status) })
    assert.equal(await readCard(link), null)
  }
  mock.method(axios, 'get', async () => { throw failure(500) })
  await assert.rejects(readCard(link))
})

test('only boards where the person can create cards are offered', async t => {
  t.after(() => mock.restoreAll())
  mock.method(axios, 'get', async () => ({ data: [
    { id: 1, title: 'Edit', permissions: { PERMISSION_EDIT: true } }, { id: 2, title: 'Read', permissions: { PERMISSION_EDIT: false } },
    { id: 3, title: 'Old', archived: true, permissions: { PERMISSION_EDIT: true } }, { id: 4, title: 'Gone', deletedAt: 9, permissions: { PERMISSION_EDIT: true } }] }))
  assert.deepEqual(await boards(), [{ id: 1, title: 'Edit' }])
})
