// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import assert from 'node:assert/strict'
import { register } from 'node:module'
import test from 'node:test'

const stubs = {
  '@nextcloud/axios': 'export default config => globalThis.financeRequestStub(config)',
  '@nextcloud/router': 'export const generateUrl = path => "/index.php" + path',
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
const { bindFinanceSelection, financeApi, requestFinancialWorkspace } = await import('../../src/services/api.js')

test('financial requests capture the selected context and reject stale work across navigation', async (t) => {
  const requests = []
  const envA = 'ad0d4e8b-78f9-49e5-bf58-d34b0cbb4d33'
  const envB = 'c40a79aa-4b75-446e-97eb-92052e66ceef'
  let selection = { spaceId: 10, context: envA }
  const unbind = bindFinanceSelection(() => selection)
  t.after(unbind)
  t.after(() => { delete globalThis.financeRequestStub })
  let release
  let rejectResponse
  let respond = () => new Promise(resolve => { release = resolve })
  globalThis.financeRequestStub = config => {
    requests.push(config)
    return respond()
  }

  const pending = requestFinancialWorkspace(10, '/index.php/apps/librefinance/api/spaces/10/accounts', 'GET')
  const rejected = assert.rejects(pending, /Invalid financial request/)
  assert.equal(requests[0].headers['X-LibreFinance-Context'], envA)
  selection = { spaceId: 20, context: envB }
  await assert.rejects(financeApi('librefinance', 10, '/accounts'), /Invalid financial request/)
  assert.equal(requests.length, 1)
  respond = () => Promise.resolve({ data: { ok: true } })
  assert.deepEqual(await financeApi('librefinance_nfse', 20, '/drafts'), { ok: true })
  assert.equal(requests[1].url, '/index.php/apps/librefinance_nfse/api/spaces/20/drafts')
  assert.equal(requests[1].headers['X-LibreFinance-Context'], envB)

  selection = { spaceId: 10, context: envA }
  release({ data: { accounts: [] } })
  await rejected
  assert.equal(requests[0].headers['X-LibreFinance-Context'], envA)

  for (const context of ['external', 'legacy']) {
    selection = { spaceId: 10, context }
    await financeApi('librefinance', 10, '/journals')
    assert.equal(requests.at(-1).headers['X-LibreFinance-Context'], context)
  }
  selection = { spaceId: 10, context: '' }
  await assert.rejects(financeApi('librefinance', 10, '/journals'), /Invalid financial request/)
  unbind()
  await assert.rejects(financeApi('librefinance', 10, '/journals'), /Invalid financial request/)
  assert.equal(requests.length, 4)

  selection = { spaceId: 10, context: envA }
  const releaseNewBinding = bindFinanceSelection(() => selection)
  t.after(releaseNewBinding)
  const conflict = new Error('revision_conflict')
  respond = () => Promise.reject(conflict)
  await assert.rejects(financeApi('librefinance', 10, '/members'), error => error === conflict)

  respond = () => new Promise((_, reject) => { rejectResponse = reject })
  const lateConflict = assert.rejects(financeApi('librefinance', 10, '/members'), /Invalid financial request/)
  selection = { spaceId: 20, context: envB }
  rejectResponse(conflict)
  await lateConflict
})


// Exercise the real composable, not only its HTTP wrapper. This proves that
// an old action cannot publish an error or clear a newer action's busy state.
test('workspace actions and pagination cannot update a later selection', async (t) => {
  const { createRenderer, nextTick } = await import('vue')
  const { useFinanceWorkspace } = await import('../../src/state/useFinanceWorkspace.js')
  const envA = 'ad0d4e8b-78f9-49e5-bf58-d34b0cbb4d33'
  const envB = 'c40a79aa-4b75-446e-97eb-92052e66ceef'
  const spaces = [
    { id: 10, name: 'A', role: 'owner', currency: 'BRL', saasManaged: true, financialEnvironment: { id: envA } },
    { id: 20, name: 'B', role: 'owner', currency: 'BRL', saasManaged: true, financialEnvironment: { id: envB } },
  ]
  const pendingWrites = new Map()
  let oldPage
  let listReply = () => Promise.resolve({ data: { spaces } })
  const windowDescriptor = Object.getOwnPropertyDescriptor(globalThis, 'window')
  Object.defineProperty(globalThis, 'window', { configurable: true, value: { location: { search: '' } } })
  t.after(() => {
    if (windowDescriptor) Object.defineProperty(globalThis, 'window', windowDescriptor)
    else delete globalThis.window
    delete globalThis.financeRequestStub
  })
  globalThis.financeRequestStub = config => {
    const path = config.url
    if (path.endsWith('/api/spaces')) return listReply()
    const match = path.match(/\/spaces\/(\d+)\/([^/?]+)/)
    assert.ok(match, path)
    const [, rawId, endpoint] = match
    const id = Number(rawId)
    if (config.method === 'POST' && endpoint === 'accounts') {
      return new Promise(resolve => pendingWrites.set(id, resolve))
    }
    if (id === 10 && endpoint === 'journals' && path.includes('?beforeId=')) {
      return new Promise((resolve, reject) => { oldPage = { resolve, reject } })
    }
    const data = { [endpoint === 'company-fields' ? 'fields' : endpoint]: [], nextAfterId: null, nextBeforeId: null }
    if (endpoint === 'journals') {
      data.journals = [{ id: id * 100 }]
      data.nextBeforeId = id === 10 ? 1000 : null
    }
    return Promise.resolve({ data })
  }
  const renderer = createRenderer({
    createElement: () => ({}), createText: () => ({}), createComment: () => ({}),
    insert() {}, remove() {}, setText() {}, setElementText() {}, patchProp() {},
    parentNode: () => null, nextSibling: () => null,
  })
  let workspace
  const app = renderer.createApp({ setup() { workspace = useFinanceWorkspace(); return () => null } })
  app.mount({})
  t.after(() => app.unmount())
  await workspace.refreshSpaces()
  const select = async id => {
    workspace.activeId.value = id
    await nextTick()
    await workspace.refreshCurrent()
  }

  await select(10)
  workspace.accountName.value = 'A account'
  workspace.accountCode.value = '1010'
  const oldWrite = workspace.createAccount()
  assert.equal(typeof pendingWrites.get(10), 'function')
  await select(20)
  workspace.accountName.value = 'B account'
  workspace.accountCode.value = '1020'
  const newWrite = workspace.createAccount()
  assert.equal(typeof pendingWrites.get(20), 'function')
  pendingWrites.get(10)({ data: { id: 1 } })
  await oldWrite
  assert.equal(workspace.error.value, '', 'late successful A write must not display an error in B')
  assert.equal(workspace.message.value, '', 'late A write must not display a success in B')
  assert.equal(workspace.busy.value, true, 'A completion must not clear the pending B write')
  assert.equal(workspace.accountName.value, 'B account')
  pendingWrites.get(20)({ data: { id: 2 } })
  await newWrite
  assert.equal(workspace.error.value, '')
  assert.equal(workspace.busy.value, false)
  assert.equal(workspace.accountName.value, '')
  assert.ok(workspace.message.value, 'the current write still reports success')

  await select(10)
  const page = workspace.loadMore()
  assert.ok(oldPage)
  await select(20)
  oldPage.reject(new Error('old page failed'))
  await page
  assert.equal(workspace.error.value, '', 'a late pagination error is not the current workspace error')
  assert.deepEqual(workspace.journals.value, [{ id: 2000 }])

  // A refresh started before a new grant can finish after a newer listing.
  // The newer list and its selected financial environment must survive.
  let deliverOldList
  listReply = () => new Promise(resolve => { deliverOldList = resolve })
  const oldList = workspace.refreshSpaces()
  assert.equal(typeof deliverOldList, 'function')
  listReply = () => Promise.resolve({ data: { spaces } })
  await workspace.refreshSpaces()
  await select(20)
  deliverOldList({ data: { spaces: [spaces[0]] } })
  await oldList
  await nextTick()
  assert.deepEqual(workspace.spaces.value.map(book => book.id), [10, 20], 'an older list must not overwrite a newer authorized listing')
  assert.equal(Number(workspace.activeId.value), 20, 'an older list must not replace the current workspace selection')
  assert.deepEqual(workspace.journals.value, [{ id: 2000 }])

  let rejectOldList
  listReply = () => new Promise((resolve, reject) => { rejectOldList = reject })
  const failedOldList = workspace.refreshSpaces()
  listReply = () => Promise.resolve({ data: { spaces } })
  await workspace.refreshSpaces()
  rejectOldList(new Error('obsolete listing failed'))
  await failedOldList
  assert.equal(Number(workspace.activeId.value), 20)

  // Current failures and fresh authorization changes must still be observed.
  listReply = () => Promise.reject(new Error('current listing failed'))
  await assert.rejects(workspace.refreshSpaces(), /current listing failed/)
  listReply = () => Promise.resolve({ data: { spaces: [spaces[0]] } })
  await workspace.refreshSpaces()
  await nextTick()
  assert.deepEqual(workspace.spaces.value.map(book => book.id), [10])
  assert.notEqual(Number(workspace.activeId.value), 20, 'a current revocation invalidates the selected workspace')
})

test('encoded query spaces do not broaden the permitted financial route path', async (t) => {
  const selection = { spaceId: 10, context: 'legacy' }
  t.after(bindFinanceSelection(() => selection))
  t.after(() => { delete globalThis.financeRequestStub })
  const requests = []
  globalThis.financeRequestStub = config => {
    requests.push(config)
    return Promise.resolve({ data: { ok: true } })
  }
  const query = new URLSearchParams({ search: 'Synthetic evidence target', state: 'pending' })
  assert.deepEqual(await financeApi('librefinance', 10, '/activity?' + query), { ok: true })
  assert.equal(requests[0].url, '/index.php/apps/librefinance/api/spaces/10/activity?search=Synthetic+evidence+target&state=pending')
  for (const route of ['/activity+other', '/activity/../accounts', 'https://example.invalid', '/activity?search=x#outside', '/activity\\other']) {
    await assert.rejects(financeApi('librefinance', 10, route), /Invalid financial request/, route)
  }
  assert.equal(requests.length, 1)
})

test('invoice allocation keeps its key after an ambiguous failure and renews it on any edit', async (t) => {
  const { createAllocationAttempts } = await import('../../src/services/api.js')
  const selection = { spaceId: 10, context: 'legacy' }
  t.after(bindFinanceSelection(() => selection))
  t.after(() => { delete globalThis.financeRequestStub })
  const bodies = []
  let outcome = () => Promise.reject(new Error('Network Error'))
  globalThis.financeRequestStub = config => {
    bodies.push(config)
    return outcome()
  }
  let n = 0
  const attempts = createAllocationAttempts(() => 'alloc:test-key-' + (++n))
  const payload = { bankAccountId: 3, journalId: 9, amountMinor: 1500 }

  await assert.rejects(attempts.submit('librefinance', 10, 7, payload), /Network Error/)
  await assert.rejects(attempts.submit('librefinance', 10, 7, { ...payload }), /Network Error/)
  assert.equal(bodies[0].url, '/index.php/apps/librefinance/api/spaces/10/invoices/7/allocations')
  assert.equal(bodies[0].data.operationKey, 'alloc:test-key-1')
  assert.equal(bodies[1].data.operationKey, 'alloc:test-key-1', 'unchanged retry reuses the key')

  await assert.rejects(attempts.submit('librefinance', 10, 7, { ...payload, amountMinor: 1600 }), /Network Error/)
  assert.equal(bodies[2].data.operationKey, 'alloc:test-key-2', 'an edited amount starts a new attempt')
  await assert.rejects(attempts.submit('librefinance', 10, 8, { ...payload, amountMinor: 1600 }), /Network Error/)
  assert.equal(bodies[3].data.operationKey, 'alloc:test-key-3', 'another document starts a new attempt')

  outcome = () => Promise.resolve({ data: { id: 1, replayed: true } })
  assert.deepEqual(await attempts.submit('librefinance', 10, 8, { ...payload, amountMinor: 1600 }),
    { id: 1, replayed: true })
  assert.equal(bodies[4].data.operationKey, 'alloc:test-key-3')
  outcome = () => Promise.reject(Object.assign(new Error('conflict'), { response: { status: 409 } }))
  await assert.rejects(attempts.submit('librefinance', 10, 8, { ...payload, amountMinor: 1600 }), /conflict/)
  assert.equal(bodies[5].data.operationKey, 'alloc:test-key-4', 'a confirmed success renews the key')
  await assert.rejects(attempts.submit('librefinance', 10, 8, { ...payload, amountMinor: 1600 }), /conflict/)
  assert.equal(bodies[6].data.operationKey, 'alloc:test-key-5', 'a definitive rejection renews the key')
})

test('invoice allocation keeps its key through a busy 409 but renews it on definitive conflicts', async (t) => {
  const { createAllocationAttempts } = await import('../../src/services/api.js')
  const selection = { spaceId: 10, context: 'legacy' }
  t.after(bindFinanceSelection(() => selection))
  t.after(() => { delete globalThis.financeRequestStub })
  const bodies = []
  const fail = (status, error) => () => Promise.reject(Object.assign(new Error('failed'),
    status === undefined ? {} : { response: { status, data: { error } } }))
  let outcome = fail()
  globalThis.financeRequestStub = config => { bodies.push(config); return outcome() }
  let n = 0
  const attempts = createAllocationAttempts(() => 'alloc:busy-' + (++n))
  const payload = { bankAccountId: 3, journalId: 9, amountMinor: 1500 }

  await assert.rejects(attempts.submit('librefinance', 10, 7, payload), /failed/)
  outcome = fail(409, 'account_reference_busy')
  await assert.rejects(attempts.submit('librefinance', 10, 7, payload), /failed/)
  outcome = fail(429, 'rate_limited')
  await assert.rejects(attempts.submit('librefinance', 10, 7, payload), /failed/)
  assert.deepEqual(bodies.map(b => b.data.operationKey), ['alloc:busy-1', 'alloc:busy-1', 'alloc:busy-1'])

  for (const code of ['journal_already_claimed', 'idempotency_conflict']) {
    outcome = fail(409, code)
    await assert.rejects(attempts.submit('librefinance', 10, 7, payload), /failed/)
    await assert.rejects(attempts.submit('librefinance', 10, 7, payload), /failed/)
  }
  const keys = bodies.slice(3).map(b => b.data.operationKey)
  assert.equal(new Set(keys).size, 4, 'definitive conflicts renew the key every time')
})
