// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { test, expect } from '@playwright/test'
import { login, makeSpace, goToView, useWholeImage } from './helpers.mjs'

// Synthetic fixtures only: a new workspace, built-in template codes and
// fictitious amounts. Assert both stable row identities and translated labels.
test('account hierarchy: template preview, confirmation, rollup, tree navigation and permissions', async ({ page }) => {
  test.setTimeout(150_000)
  await login(page)
  await makeSpace(page)
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const accountsOf = async () => (await (await page.request.get(api + '/accounts', { headers })).json()).accounts

  await goToView(page, 'Plano de contas')
  const row = code => page.getByTestId('account-row-' + code)
  await expect(page.getByTestId('account-templates-open')).toBeVisible()

  // Preview is read-only and apply stays disabled until explicit confirmation.
  await page.getByTestId('account-templates-open').click()
  const dialog = page.getByTestId('account-templates-dialog')
  await expect(dialog).toBeVisible()
  await dialog.getByTestId('account-template-preview').click()
  const preview = dialog.getByTestId('account-template-preview-result')
  await expect(preview).toBeVisible()
  await expect(preview.locator('li')).toHaveCount(14)
  expect((await accountsOf()).filter(a => a.code.startsWith('TPL-'))).toHaveLength(0)
  const apply = dialog.getByTestId('account-template-apply')
  await expect(apply).toBeDisabled()
  await preview.getByRole('checkbox').check({ force: true })
  await expect(apply).toBeEnabled()
  if (process.env.LF_ACCOUNT_HIERARCHY_REVIEW_CAPTURE === '1') {
    await page.screenshot({ path: 'test-results/account-template-preview.png' })
  }
  await apply.click()
  await expect(dialog.getByTestId('account-template-done')).toBeVisible()
  await dialog.getByTestId('account-templates-close').click()
  await expect(dialog).toBeHidden()

  // Group versus postable distinction and nesting.
  await expect(row('TPL-ASSETS')).toHaveAttribute('data-kind', 'group')
  await expect(row('TPL-ASSETS')).toHaveAttribute('data-depth', '0')
  await expect(row('TPL-CASH')).toHaveAttribute('data-kind', 'leaf')
  await expect(row('TPL-CASH')).toHaveAttribute('data-depth', '1')
  // Screen-reader users get the parent group of a nested row; a root group has none.
  await expect(row('TPL-CASH').getByTestId('account-parent-label')).toHaveText(/Dentro do grupo .+/)
  await expect(row('TPL-ASSETS').getByTestId('account-parent-label')).toHaveCount(0)
  await expect(row('TPL-CASH').getByTestId('account-kind')).toHaveText('Conta que recebe lançamentos')
  await expect(row('TPL-ASSETS').getByTestId('account-kind')).toHaveText('Grupo (não recebe lançamentos)')
  const accountColumn = page.getByRole('columnheader', { name: /Conta/ }).first()
  await accountColumn.getByRole('button').click()
  await expect(accountColumn).toHaveAttribute('aria-sort', 'other')
  await expect(accountColumn.getByTestId('account-tree-sort-state')).toHaveText('Em ordem crescente dentro de cada grupo')

  // A posting on leaves is rolled up once; a group never receives postings.
  const chart = await accountsOf()
  const id = code => chart.find(a => a.code === code).id
  const posted = await page.request.post(api + '/journals', { headers, data: {
    debitId: id('TPL-CASH'), creditId: id('TPL-CAPITAL'), amountMinor: 1234,
    date: new Date().toISOString().slice(0, 10), memo: 'Synthetic opening capital',
    externalKey: 'hierarchy-fixture-' + spaceId,
  } })
  expect(posted.status()).toBe(201)
  const toGroup = await page.request.post(api + '/journals', { headers, data: {
    debitId: id('TPL-ASSETS'), creditId: id('TPL-CAPITAL'), amountMinor: 100,
    date: new Date().toISOString().slice(0, 10), memo: 'Synthetic group posting',
    externalKey: 'hierarchy-group-' + spaceId,
  } })
  expect(toGroup.status()).toBe(422)
  expect((await toGroup.json()).error).toBe('account_not_postable')
  await page.reload()
  await expect(row('TPL-ASSETS')).toBeVisible()
  await expect(page.getByTestId('account-balance-TPL-CASH')).toContainText('R$ 12,34')
  await expect(page.getByTestId('account-balance-TPL-ASSETS')).toContainText('R$ 12,34')
  await expect(page.getByTestId('account-balance-TPL-ASSETS')).not.toContainText('24,68')
  // A reversed sign would still contain the amount; the asset rollup must be positive.
  await expect(page.getByTestId('account-balance-TPL-ASSETS')).not.toContainText(/[-−]/)
  await expect(page.getByTestId('account-balance-TPL-EQUITY')).toContainText('R$ 12,34')
  // A reversed sign would render "-R$ 12,34" (or with a Unicode minus), which still contains the amount.
  await expect(page.getByTestId('account-balance-TPL-EQUITY')).not.toContainText(/[-−]/)

  // Hierarchy navigation: collapse and expand a group.
  const toggle = row('TPL-ASSETS').getByTestId('account-branch-toggle')
  await expect(toggle).toHaveAttribute('aria-expanded', 'true')
  await toggle.click()
  await expect(toggle).toHaveAttribute('aria-expanded', 'false')
  await expect(row('TPL-CASH')).toHaveCount(0)
  await toggle.click()
  await expect(row('TPL-CASH')).toBeVisible()
  if (process.env.LF_ACCOUNT_HIERARCHY_REVIEW_CAPTURE === '1') {
    await page.screenshot({ path: 'test-results/account-hierarchy-tree.png' })
  }

  // Cycle and class mismatch are rejected by the server and change nothing.
  // The cycle uses a real descendant group, so only cycle detection can reject it
  // (a leaf parent would be refused for a different reason).
  const makeGroup = async (code, parentId) => page.request.post(api + '/accounts', { headers, data: {
    code, name: 'Synthetic ' + code, class: 'asset', kind: 'group', parentId,
  } })
  // Codes avoid the TPL- prefix so the template replay count below stays exact.
  const subgroup = await makeGroup('SYN-ASSETS-SUB', id('TPL-ASSETS'))
  expect(subgroup.status()).toBe(201)
  const other = await makeGroup('SYN-ASSETS-OTHER', null)
  expect(other.status()).toBe(201)
  const withNew = await accountsOf()
  const newId = code => withNew.find(a => a.code === code).id
  const cycle = await page.request.put(api + '/accounts/' + id('TPL-ASSETS') + '/parent',
    { headers, data: { parentId: newId('SYN-ASSETS-SUB') } })
  expect(cycle.status()).toBe(422)
  expect((await cycle.json()).error).toBe('hierarchy_cycle')
  expect((await accountsOf()).find(a => a.code === 'TPL-ASSETS').parent_id ?? null).toBeNull()
  // Control: a nested but unrelated group is a valid target, so only a real cycle is
  // rejected (not every nested parent). The code avoids the TPL- prefix.
  const nestedOther = await makeGroup('SYN-ASSETS-OTHER-SUB', newId('SYN-ASSETS-OTHER'))
  expect(nestedOther.status()).toBe(201)
  const withNested = await accountsOf()
  const nestedId = withNested.find(a => a.code === 'SYN-ASSETS-OTHER-SUB').id
  const valid = await page.request.put(api + '/accounts/' + id('TPL-ASSETS') + '/parent',
    { headers, data: { parentId: nestedId } })
  expect(valid.ok()).toBe(true)
  expect((await accountsOf()).find(a => a.code === 'TPL-ASSETS').parent_id).toBe(nestedId)
  const restore = await page.request.put(api + '/accounts/' + id('TPL-ASSETS') + '/parent',
    { headers, data: { parentId: null } })
  expect(restore.ok()).toBe(true)

  // A JSON token that only rounds to an integer must not be accepted as that parent.
  const rawHeaders = { ...headers, 'content-type': 'application/json' }
  const assetsId = id('TPL-ASSETS')
  const rawCreate = (code, token) => page.request.post(api + '/accounts', { headers: rawHeaders,
    data: `{"code":"${code}","name":"Synthetic ${code}","class":"asset","parentId":${token}}` })
  const roundedCreate = await rawCreate('SYN-RAW-BAD', assetsId + '.0000000000000001')
  expect(roundedCreate.status()).toBe(422)
  expect((await roundedCreate.json()).error).toBe('invalid_parent')
  expect((await accountsOf()).some(a => a.code === 'SYN-RAW-BAD')).toBe(false)
  expect((await rawCreate('SYN-RAW-OK', assetsId + '.0')).status()).toBe(201)
  const rawMove = (accountId, token) => page.request.put(api + '/accounts/' + accountId + '/parent', {
    headers: rawHeaders, data: `{"parentId":${token}}` })
  const rawOk = (await accountsOf()).find(a => a.code === 'SYN-RAW-OK')
  const rawOkId = rawOk.id
  // The integer-valued token must really set the parent, not just return 201.
  expect(rawOk.parent_id).toBe(assetsId)
  const rawToRoot = await rawMove(rawOkId, 'null')
  expect(rawToRoot.ok()).toBe(true)
  expect((await accountsOf()).find(a => a.code === 'SYN-RAW-OK').parent_id).toBeNull()
  const roundedMove = await rawMove(rawOkId, assetsId + '.0000000000000001')
  expect(roundedMove.status()).toBe(422)
  expect((await accountsOf()).find(a => a.code === 'SYN-RAW-OK').parent_id).toBeNull()
  expect((await rawMove(rawOkId, assetsId + '.000')).ok()).toBe(true)
  expect((await accountsOf()).find(a => a.code === 'SYN-RAW-OK').parent_id).toBe(assetsId)
  expect((await rawMove(rawOkId, assetsId + '.9')).status()).toBe(422)
  expect((await accountsOf()).find(a => a.code === 'SYN-RAW-OK').parent_id).toBe(assetsId)
  expect((await rawMove(rawOkId, '"2abc"')).status()).toBe(422)
  expect((await accountsOf()).find(a => a.code === 'SYN-RAW-OK').parent_id).toBe(assetsId)
  // Control: leave the target parent first, so the exponent-form move must really change it.
  expect((await rawMove(rawOkId, 'null')).ok()).toBe(true)
  expect((await accountsOf()).find(a => a.code === 'SYN-RAW-OK').parent_id).toBeNull()
  expect((await rawMove(rawOkId, String(assetsId) + '0'.repeat(401) + 'e-401')).status()).toBe(200)
  expect((await accountsOf()).find(a => a.code === 'SYN-RAW-OK').parent_id).toBe(assetsId)
  expect((await rawMove(rawOkId, 'null')).ok()).toBe(true)
  // A body without parentId is rejected and leaves the parent unchanged.
  await rawMove(rawOkId, assetsId)
  const missingParent = await page.request.put(api + '/accounts/' + rawOkId + '/parent',
    { headers: rawHeaders, data: '{}' })
  expect(missingParent.status()).toBe(422)
  expect((await missingParent.json()).error).toBe('invalid_parent')
  expect((await accountsOf()).find(a => a.code === 'SYN-RAW-OK').parent_id).toBe(assetsId)
  // An explicit null moves to the root.
  expect((await rawMove(rawOkId, 'null')).status()).toBe(200)
  expect((await accountsOf()).find(a => a.code === 'SYN-RAW-OK').parent_id).toBeNull()
  const mismatch = await page.request.put(api + '/accounts/' + id('TPL-CASH') + '/parent',
    { headers, data: { parentId: id('TPL-EXPENSES') } })
  expect(mismatch.status()).toBe(422)
  expect((await accountsOf()).find(a => a.code === 'TPL-CASH').parent_id).toBe(id('TPL-ASSETS'))

  // A status-only edit must preserve a name and bank fields saved by another manager.
  const metaResponse = await page.request.post(api + '/accounts', { headers, data: {
    code: 'SYN-META', name: 'Synthetic metadata', class: 'asset', isBank: true,
    parentId: assetsId, bankDetails: { institutionName: 'Synthetic bank', branchNumber: '111' },
  } })
  expect(metaResponse.status()).toBe(201)
  const metaId = (await metaResponse.json()).id
  const metaPath = api + '/accounts/' + metaId
  expect((await rawMove(metaId, 'null')).status()).toBe(200)
  expect((await page.request.put(metaPath, { headers, data: {
    name: 'Concurrent metadata', bankDetails: { branchNumber: '222' },
  } })).status()).toBe(200)
  expect((await page.request.put(metaPath, { headers, data: { active: false } })).status()).toBe(200)
  let metadata = (await accountsOf()).find(a => a.id === metaId)
  expect(metadata).toMatchObject({ name: 'Concurrent metadata', institution_name: 'Synthetic bank',
    branch_number: '222', active: false })
  expect((await page.request.put(metaPath, { headers, data: {
    active: true, bankDetails: { institutionName: 'Updated bank' },
  } })).status()).toBe(200)
  metadata = (await accountsOf()).find(a => a.id === metaId)
  expect(metadata).toMatchObject({ name: 'Concurrent metadata', institution_name: 'Updated bank',
    branch_number: '222', active: true })

  // Replaying the template cannot duplicate codes or change history.
  await page.getByTestId('account-templates-open').click()
  await dialog.getByTestId('account-template-preview').click()
  await expect(preview).toBeVisible()
  await expect(preview.locator('li')).toHaveCount(0)
  await expect(preview).toContainText('0')
  // Apply the fresh (empty) preview: it must create zero accounts.
  await preview.getByRole('checkbox').check({ force: true })
  await expect(apply).toBeEnabled()
  await apply.click()
  await expect(dialog.getByTestId('account-template-done')).toBeVisible()
  await expect(dialog.getByTestId('account-template-done')).toContainText('0')
  await dialog.getByTestId('account-templates-close').click()
  const replayed = await accountsOf()
  expect(replayed.filter(a => a.code.startsWith('TPL-'))).toHaveLength(14)
  expect(replayed.find(a => a.code === 'TPL-CASH').balance_minor).toBe(1234)

  // Journal selectors must offer postable leaves, never their non-postable groups.
  await goToView(page, 'Lançamentos contábeis')
  await page.getByRole('button', { name: 'Registrar entrada ou saída', exact: true }).click()
  const journal = page.getByRole('dialog', { name: 'Registrar entrada ou saída' })
  await journal.getByRole('button', { name: /Despesa Dinheiro saiu/ }).click()
  await journal.locator('#lf-journal-counterpart').click()
  await expect(page.getByRole('option').filter({ hasText: 'TPL-RENT' })).toBeVisible()
  await expect(page.getByRole('option').filter({ hasText: 'TPL-EXPENSES' })).toHaveCount(0)
  await page.keyboard.press('Escape')
  await journal.getByRole('button', { name: /Receita Dinheiro entrou/ }).click()
  await journal.locator('#lf-journal-counterpart').click()
  await expect(page.getByRole('option').filter({ hasText: 'TPL-SALES' })).toBeVisible()
  await expect(page.getByRole('option').filter({ hasText: 'TPL-REVENUE' })).toHaveCount(0)
  await page.keyboard.press('Escape')

  // A read-only role sees the tree but no mutation controls.
  await page.route('**/apps/librefinance/api/spaces', async route => {
    if (route.request().method() !== 'GET') return route.continue()
    const response = await route.fetch()
    const result = await response.json()
    await route.fulfill({ response, json: { ...result,
      spaces: result.spaces.map(item => String(item.id) === String(spaceId) ? { ...item, role: 'viewer' } : item) } })
  })
  await page.goto('/index.php/apps/librefinance/?spaceId=' + spaceId + '&view=accounts')
  await expect(row('TPL-ASSETS')).toBeVisible()
  await expect(page.getByTestId('account-templates-open')).toHaveCount(0)
  await expect(page.getByRole('button', { name: /Edit|Editar/ })).toHaveCount(0)
  // Visible controls only (server authorization is covered by the integration suite).
  await expect(page.getByRole('button', { name: /Criar conta|Create account/ })).toHaveCount(0)
})

// A create whose response is lost must not duplicate the group: the draft keeps its
// idempotency token, so Save again returns the stored account. Synthetic codes only.
test('account hierarchy: lost create response is retried without a duplicate group', async ({ page }) => {
  test.setTimeout(90_000)
  await login(page)
  await makeSpace(page)
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const accountsOf = async () => (await (await page.request.get(api + '/accounts', { headers })).json()).accounts
  await goToView(page, 'Plano de contas')

  const creates = []
  let dropped = false
  let firstUpstream = null
  let retryUpstream = null
  await page.route('**/api/spaces/' + spaceId + '/accounts', async route => {
    const request = route.request()
    if (request.method() !== 'POST') return route.continue()
    creates.push(request.postDataJSON())
    const upstream = await route.fetch() // The server commits the attempt ...
    const body = await upstream.json().catch(() => null)
    if (!dropped) {
      dropped = true
      firstUpstream = { status: upstream.status(), id: body?.id }
      return route.abort('failed') // ... but the browser never sees the first response.
    }
    retryUpstream = { status: upstream.status(), id: body?.id }
    return route.fulfill({ response: upstream, json: body })
  })

  await page.getByRole('button', { name: /Criar conta|Create account/ }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByLabel(/Nome da conta|Account name/).fill('Synthetic retry group')
  await dialog.getByLabel(/Código contábil|Accounting code/).fill('SYN-RETRY-GROUP')
  // The test id may land on the input itself, so the switch is located by its role and label.
  await dialog.getByRole('checkbox', { name: /Este é um grupo|This is a group/ }).check({ force: true })
  const save = dialog.getByRole('button', { name: /Salvar conta|Save account/ })
  await save.click()
  await expect.poll(() => dropped).toBe(true)
  await expect(dialog).toBeVisible()
  await save.click()
  await expect(dialog).toBeHidden()

  // Exactly one group row with one stable id, and both attempts carried the same token.
  const rows = (await accountsOf()).filter(a => a.code === 'SYN-RETRY-GROUP')
  expect(rows).toHaveLength(1)
  expect(rows[0].kind).toBe('group')
  expect(creates).toHaveLength(2)
  expect(creates[0].clientRequestId).toBeTruthy()
  expect(creates[1].clientRequestId).toBe(creates[0].clientRequestId)
  // The first attempt really committed (201 with an id) and the retry returned that same account.
  expect(firstUpstream.status).toBe(201)
  expect(firstUpstream.id).toBeTruthy()
  expect(retryUpstream.status).toBe(201)
  expect(retryUpstream.id).toBe(firstUpstream.id)
  expect(rows[0].id).toBe(firstUpstream.id)

  // Control: the server still refuses a different token for the same code, and adopts nothing.
  const other = await page.request.post(api + '/accounts', { headers, data: {
    code: 'SYN-RETRY-GROUP', name: 'Synthetic other', class: 'asset', kind: 'group',
    clientRequestId: 'other-token-' + spaceId } })
  expect(other.status()).toBe(409)
  expect((await other.json()).error).toBe('account_code_conflict')
  expect((await accountsOf()).filter(a => a.code === 'SYN-RETRY-GROUP')).toHaveLength(1)
})

// A lost create response followed by a draft edit: the retry resends the exact original payload
// with its token (the server would reject a changed fingerprint), and the edit is saved by PUT.
test('account hierarchy: retry after a lost create resends the original payload and saves the edit by PUT', async ({ page }) => {
  test.setTimeout(90_000)
  await login(page)
  await makeSpace(page)
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const accountsOf = async () => (await (await page.request.get(api + '/accounts', { headers })).json()).accounts
  await goToView(page, 'Plano de contas')

  const creates = []
  const updates = []
  let dropped = false
  let firstUpstream = null
  let retryUpstream = null
  await page.route('**/api/spaces/' + spaceId + '/accounts', async route => {
    if (route.request().method() !== 'POST') return route.continue()
    creates.push(route.request().postDataJSON())
    const upstream = await route.fetch() // The server commits the attempt ...
    const body = await upstream.json().catch(() => null)
    if (!dropped) {
      dropped = true
      firstUpstream = { status: upstream.status(), id: body?.id }
      return route.abort('failed') // ... but the browser never sees the first response.
    }
    retryUpstream = { status: upstream.status(), id: body?.id }
    return route.fulfill({ response: upstream, json: body })
  })
  await page.route('**/api/spaces/' + spaceId + '/accounts/*', async route => {
    if (route.request().method() === 'PUT') updates.push(route.request().postDataJSON())
    return route.fallback()
  })

  await page.getByRole('button', { name: /Criar conta|Create account/ }).click()
  const dialog = page.getByRole('dialog')
  const nameField = dialog.getByLabel(/Nome da conta|Account name/)
  await nameField.fill('Synthetic original name')
  await dialog.getByLabel(/Código contábil|Accounting code/).fill('SYN-RETRY-EDIT')
  const save = dialog.getByRole('button', { name: /Salvar conta|Save account/ })
  await save.click()
  await expect.poll(() => dropped).toBe(true)
  await expect(dialog).toBeVisible()
  // The first attempt really committed, so the retry exercises replay and not a later create.
  expect(firstUpstream.status).toBe(201)
  expect(firstUpstream.id).toBeTruthy()

  // The pending code and nature are shown and locked until the outcome is confirmed.
  await expect(dialog.getByTestId('account-pending-create')).toContainText('SYN-RETRY-EDIT')
  await expect(dialog.getByLabel(/Código contábil|Accounting code/)).toBeDisabled()
  await expect(dialog.getByTestId('account-pending-create')).toContainText(/Ativo|Asset/)

  // Edit while the outcome is unknown, then retry.
  await nameField.fill('Synthetic edited name')
  await save.click()
  await expect.poll(() => creates.length).toBe(2)
  await expect.poll(() => retryUpstream).not.toBeNull()
  expect(retryUpstream.status).toBe(201)
  expect(retryUpstream.id).toBe(firstUpstream.id)
  expect(creates[1]).toEqual(creates[0])
  expect(creates[1].name).toBe('Synthetic original name')
  await expect.poll(async () => (await accountsOf()).filter(a => a.code === 'SYN-RETRY-EDIT').length).toBe(1)
  // The edit is still pending in the open dialog, not lost and not sent with the used token.
  await expect(dialog).toBeVisible()
  await expect(nameField).toHaveValue('Synthetic edited name')
  expect((await accountsOf()).find(a => a.code === 'SYN-RETRY-EDIT').name).toBe('Synthetic original name')

  await save.click()
  await expect(dialog).toBeHidden()
  expect(creates).toHaveLength(2)
  expect(updates.at(-1)).toEqual({ name: 'Synthetic edited name' })
  const stored = (await accountsOf()).filter(a => a.code === 'SYN-RETRY-EDIT')
  expect(stored).toHaveLength(1)
  expect(stored[0].name).toBe('Synthetic edited name')
})

// A replay that reports a disabled account, re-enabled before the refresh: the untouched draft
// follows the fresh server status, so the follow-up PUT never resends active=false.
test('account hierarchy: a replayed disabled create follows a concurrent re-enable', async ({ page }) => {
  test.setTimeout(90_000)
  await login(page)
  await makeSpace(page)
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const accountsOf = async () => (await (await page.request.get(api + '/accounts', { headers })).json()).accounts
  await goToView(page, 'Plano de contas')

  const updates = []
  let creates = 0
  let accountId = null
  let reenabled = false
  await page.route('**/api/spaces/' + spaceId + '/accounts', async route => {
    const method = route.request().method()
    if (method === 'GET' && creates === 2 && !reenabled) {
      reenabled = true
      const res = await page.request.put(api + '/accounts/' + accountId, { headers, data: { active: true } })
      expect(res.ok()).toBe(true)
      return route.continue()
    }
    if (method !== 'POST') return route.continue()
    creates++
    const upstream = await route.fetch()
    if (creates === 1) {
      const body = await upstream.json()
      accountId = body.id
      // Disabled on the server while the response is lost, so the replay reports active=false.
      const res = await page.request.put(api + '/accounts/' + accountId, { headers, data: { active: false } })
      expect(res.ok()).toBe(true)
      return route.abort('failed')
    }
    return route.fulfill({ response: upstream, json: await upstream.json() })
  })
  await page.route('**/api/spaces/' + spaceId + '/accounts/*', async route => {
    if (route.request().method() === 'PUT') updates.push(route.request().postDataJSON())
    return route.fallback()
  })

  await page.getByRole('button', { name: /Criar conta|Create account/ }).click()
  const dialog = page.getByRole('dialog')
  const nameField = dialog.getByLabel(/Nome da conta|Account name/)
  await nameField.fill('Synthetic replay status')
  await dialog.getByLabel(/Código contábil|Accounting code/).fill('SYN-REPLAY-STATUS')
  const save = dialog.getByRole('button', { name: /Salvar conta|Save account/ })
  await save.click()
  await expect.poll(() => creates).toBe(1)
  await expect(dialog).toBeVisible()

  await nameField.fill('Synthetic replay status edited')
  const before = updates.length
  await save.click()
  await expect.poll(() => reenabled).toBe(true)
  await expect(nameField).toHaveValue('Synthetic replay status edited')
  await save.click()
  await expect(dialog).toBeHidden()
  const sent = updates.slice(before).filter(p => 'name' in p)
  expect(sent.length).toBeGreaterThan(0)
  for (const payload of sent) expect(payload).not.toHaveProperty('active')
  const stored = (await accountsOf()).find(a => a.code === 'SYN-REPLAY-STATUS')
  expect(stored.active).toBe(true)
  expect(stored.name).toBe('Synthetic replay status edited')
})

// A retry rejected with account_code_conflict stored nothing: the locked payload is released and a
// corrected code can be sent.
test('account hierarchy: a code conflict on a retried create unlocks the code field', async ({ page }) => {
  test.setTimeout(90_000)
  await login(page)
  await makeSpace(page)
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const accountsOf = async () => (await (await page.request.get(api + '/accounts', { headers })).json()).accounts
  await goToView(page, 'Plano de contas')

  const creates = []
  await page.route('**/api/spaces/' + spaceId + '/accounts', async route => {
    if (route.request().method() !== 'POST') return route.continue()
    const attempt = creates.push(route.request().postDataJSON())
    // The first attempt never reaches the server; another account then takes the code.
    if (attempt === 1) {
      const taken = await page.request.post(api + '/accounts', { headers, data: {
        code: 'SYN-CONFLICT', name: 'Synthetic taken', class: 'asset' } })
      expect(taken.status()).toBe(201)
      return route.abort('failed')
    }
    return route.continue()
  })

  await page.getByRole('button', { name: /Criar conta|Create account/ }).click()
  const dialog = page.getByRole('dialog')
  const code = dialog.getByLabel(/Código contábil|Accounting code/)
  await dialog.getByLabel(/Nome da conta|Account name/).fill('Synthetic conflict')
  await code.fill('SYN-CONFLICT')
  const save = dialog.getByRole('button', { name: /Salvar conta|Save account/ })
  await save.click()
  await expect(dialog.getByTestId('account-pending-create')).toBeVisible()
  await expect(code).toBeDisabled()

  await save.click() // The retry is rejected definitively.
  await expect.poll(() => creates.length).toBe(2)
  await expect(dialog.getByTestId('account-pending-create')).toBeHidden()
  await expect(code).toBeEnabled()

  await code.fill('SYN-CONFLICT-FIXED')
  await save.click()
  await expect(dialog).toBeHidden()
  expect(creates.at(-1).code).toBe('SYN-CONFLICT-FIXED')
  expect((await accountsOf()).filter(a => a.code === 'SYN-CONFLICT-FIXED')).toHaveLength(1)
})

// A consumed token is terminal: its account was deleted after a lost response. Save never resends
// it; an explicit action starts a new request with a fresh token and keeps the fields.
test('account hierarchy: a consumed create token needs an explicit new request', async ({ page }) => {
  test.setTimeout(90_000)
  await login(page)
  await makeSpace(page)
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const accountsOf = async () => (await (await page.request.get(api + '/accounts', { headers })).json()).accounts
  await goToView(page, 'Plano de contas')

  const creates = []
  let dropped = false
  let firstUpstream = null
  let retryUpstream = null
  await page.route('**/api/spaces/' + spaceId + '/accounts', async route => {
    if (route.request().method() !== 'POST') return route.continue()
    const attempt = creates.push(route.request().postDataJSON())
    const upstream = await route.fetch()
    const body = await upstream.json().catch(() => null)
    // Stored apart from the first attempt, and only for the retry (second request).
    if (attempt === 2) retryUpstream = { status: upstream.status(), body }
    if (!dropped) {
      dropped = true
      firstUpstream = { status: upstream.status(), id: body?.id }
      return route.abort('failed')
    }
    return route.fulfill({ response: upstream, json: body })
  })

  await page.getByRole('button', { name: /Criar conta|Create account/ }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByLabel(/Nome da conta|Account name/).fill('Synthetic consumed token')
  await dialog.getByLabel(/Código contábil|Accounting code/).fill('SYN-CONSUMED')
  const save = dialog.getByRole('button', { name: /Salvar conta|Save account/ })
  await save.click()
  await expect.poll(() => dropped).toBe(true)
  expect(firstUpstream.status).toBe(201)
  // The account that the lost response created is deleted before the retry.
  expect((await page.request.delete(api + '/accounts/' + firstUpstream.id, { headers })).status()).toBe(200)

  await save.click()
  // Wait for the retry's own upstream response, not merely for the request to have started.
  await expect.poll(() => retryUpstream).not.toBeNull()
  expect(creates).toHaveLength(2)
  expect(creates[1].clientRequestId).toBe(creates[0].clientRequestId)
  expect(retryUpstream.status).toBe(409)
  expect(retryUpstream.body.error).toBe('account_create_request_consumed')
  await expect(dialog.getByText(/foi excluída|was deleted/)).toBeVisible()
  await expect(dialog.getByLabel(/Nome da conta|Account name/)).toHaveValue('Synthetic consumed token')
  await expect(dialog.getByLabel(/Código contábil|Accounting code/)).toHaveValue('SYN-CONSUMED')

  // Save alone never resends the consumed token.
  await save.click()
  await expect(dialog.getByText(/foi excluída|was deleted/)).toBeVisible()
  expect(creates).toHaveLength(2)
  expect((await accountsOf()).filter(a => a.code === 'SYN-CONSUMED')).toHaveLength(0)

  // The explicit action issues a new token and creates the account once.
  await dialog.getByTestId('account-new-request').click()
  await save.click()
  await expect(dialog).toBeHidden()
  expect(creates).toHaveLength(3)
  expect(creates[2].clientRequestId).toBeTruthy()
  expect(creates[2].clientRequestId).not.toBe(creates[0].clientRequestId)
  expect(creates[2].code).toBe('SYN-CONSUMED')
  expect((await accountsOf()).filter(a => a.code === 'SYN-CONSUMED')).toHaveLength(1)
})

// Removing the saved logo must not discard the user's pending or newer selection unless the
// DELETE succeeds, and never a selection made after the click. Synthetic image fixture only.
test('account hierarchy: bank logo removal keeps or discards the staged selection correctly', async ({ page }) => {
  test.setTimeout(120_000)
  // Reads of the selected file can be held open to make "a read still pending" deterministic.
  await page.addInitScript(() => {
    const original = FileReader.prototype.readAsDataURL
    FileReader.prototype.readAsDataURL = function (file) {
      if (window.__holdNextRead) {
        window.__holdNextRead = false
        window.__readDone = false
        const reader = this
        new Promise(resolve => { window.__releaseRead = resolve }).then(() => {
          // Registered before the read starts, so it records that this exact read completed.
          reader.addEventListener('loadend', () => { window.__readDone = true }, { once: true })
          original.call(reader, file)
        })
        return
      }
      original.call(this, file)
    }
  })
  await login(page)
  await makeSpace(page)
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const fixture = 'tests/e2e/fixtures/logo.png'
  const imageBase64 = (await import('node:fs')).readFileSync(fixture).toString('base64')
  const created = await page.request.post(api + '/accounts', { headers, data: {
    code: 'SYN-LOGO', name: 'Synthetic logo account', class: 'asset', isBank: true } })
  expect(created.status()).toBe(201)
  const accountId = (await created.json()).id
  const upload = await page.request.post(api + '/accounts/' + accountId + '/logo', { headers, data: { imageBase64 } })
  expect(upload.status()).toBe(200)

  const selected = () => page.getByText('Imagem selecionada para salvar.')
  const openEditor = async () => {
    await goToView(page, 'Plano de contas')
    await page.getByRole('button', { name: 'Editar Synthetic logo account' }).click()
    const dialog = page.getByRole('dialog')
    await expect(dialog.getByRole('button', { name: 'Remover imagem' })).toBeVisible()
    return dialog
  }
  const logoRoute = '**/api/spaces/*/accounts/*/logo'

  // The account was created through the API after the chart loaded, so load it fresh first.
  await page.reload()
  // DELETE fails: the saved logo stays and the held read still applies when it completes.
  let dialog = await openEditor()
  await page.route(logoRoute, route => route.request().method() === 'DELETE'
    ? route.fulfill({ status: 500, contentType: 'application/json', body: JSON.stringify({ error: 'server_error' }) })
    : route.fallback())
  await page.evaluate(() => { window.__holdNextRead = true })
  await dialog.locator('input[type="file"]').setInputFiles(fixture)
  await useWholeImage(page)
  await expect(dialog.getByRole('button', { name: 'Salvar conta' })).toBeDisabled()
  await dialog.getByRole('button', { name: 'Remover imagem' }).click()
  await expect(dialog.getByRole('button', { name: 'Remover imagem' })).toBeEnabled()
  await page.evaluate(() => window.__releaseRead())
  await expect(selected()).toBeVisible()
  await expect(dialog.getByRole('button', { name: 'Salvar conta' })).toBeEnabled()
  await page.unroute(logoRoute)

  // DELETE succeeds: a read pending at click time is discarded and cannot restore the selection.
  await page.reload()
  dialog = await openEditor()
  await page.evaluate(() => { window.__holdNextRead = true })
  await dialog.locator('input[type="file"]').setInputFiles(fixture)
  await useWholeImage(page)
  await dialog.getByRole('button', { name: 'Remover imagem' }).click()
  await expect(dialog.getByRole('button', { name: 'Remover imagem' })).toHaveCount(0)
  await page.evaluate(() => window.__releaseRead())
  // Wait for the held read to finish and the UI to render before asserting it was ignored.
  await page.waitForFunction(() => window.__readDone === true)
  await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))))
  await expect(selected()).toHaveCount(0)
  await expect(dialog.getByRole('button', { name: 'Salvar conta' })).toBeEnabled()
  expect((await (await page.request.get(api + '/accounts', { headers })).json()).accounts
    .find(a => a.id === accountId).logo_version ?? null).toBeNull()

  // A file selected after the click survives a successful DELETE.
  const restored = await page.request.post(api + '/accounts/' + accountId + '/logo', { headers, data: { imageBase64 } })
  expect(restored.status()).toBe(200)
  await page.reload()
  dialog = await openEditor()
  let releaseDelete
  const gate = new Promise(resolve => { releaseDelete = resolve })
  await page.route(logoRoute, async route => {
    if (route.request().method() !== 'DELETE') return route.fallback()
    await gate
    return route.continue()
  })
  await dialog.getByRole('button', { name: 'Remover imagem' }).click()
  await dialog.locator('input[type="file"]').setInputFiles(fixture)
  await useWholeImage(page)
  await expect(selected()).toBeVisible()
  releaseDelete()
  await expect(dialog.getByRole('button', { name: 'Remover imagem' })).toHaveCount(0)
  // Save stays disabled while the delete refresh is busy; wait for it before the final check.
  await expect(dialog.getByRole('button', { name: 'Salvar conta' })).toBeEnabled()
  await expect(selected()).toBeVisible()
})

// An account with no prior logo: a lagging refresh that still reports a null version is not
// confirmation of the upload; only a stored version proves the new image. Synthetic data only.
test('a lagging null logo version after an upload is not treated as confirmation', async ({ page }) => {
  await login(page)
  await makeSpace(page)
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const fixture = 'tests/e2e/fixtures/logo.png'
  const created = await page.request.post(api + '/accounts', { headers, data: {
    code: 'SYN-LAG', name: 'Synthetic lagging logo account', class: 'asset', isBank: true } })
  expect(created.status()).toBe(201)
  const accountId = (await created.json()).id
  await page.reload()

  // 'passthrough' returns the real chart; 'null' simulates a lagging read without a version.
  let mode = 'null'
  await page.route(/\/api\/spaces\/[^/]+\/accounts(\?.*)?$/, async route => {
    if (route.request().method() !== 'GET' || mode === 'passthrough') return route.fallback()
    const response = await route.fetch()
    const body = await response.json()
    for (const item of body.accounts ?? []) {
      if (Number(item.id) === Number(accountId)) item.logo_version = null
    }
    return route.fulfill({ response, body: JSON.stringify(body) })
  })

  await goToView(page, 'Plano de contas')
  await page.getByRole('button', { name: 'Editar Synthetic lagging logo account' }).click()
  const dialog = page.getByRole('dialog')
  await dialog.locator('input[type="file"]').setInputFiles(fixture)
  await useWholeImage(page)
  await expect(page.getByText('Imagem selecionada para salvar.')).toBeVisible()
  await dialog.getByRole('button', { name: 'Salvar conta' }).click()

  // Negative: the stale null read keeps the dialog open with the refresh error.
  await expect(dialog.getByText('Conta salva, mas não foi possível atualizar a imagem salva.')).toBeVisible()
  await expect(dialog).toBeVisible()

  // Positive control: the real chart carries the uploaded version and confirms the refresh.
  mode = 'passthrough'
  await dialog.getByRole('button', { name: 'Salvar conta' }).click()
  await expect(page.getByRole('dialog')).toHaveCount(0)
  const stored = (await (await page.request.get(api + '/accounts', { headers })).json()).accounts
    .find(a => a.id === accountId)
  expect(stored.logo_version ?? null).not.toBeNull()
})

// A second Save uploads a newer image while the first upload is still unconfirmed: a lagging
// read that still reports the first upload's version is not confirmation of the latest image.
test('a lagging read with the earlier upload version is not confirmation of a later upload', async ({ page }) => {
  await login(page)
  await makeSpace(page)
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const fixture = 'tests/e2e/fixtures/logo.png'
  const imageBase64 = (await import('node:fs')).readFileSync(fixture).toString('base64')
  const created = await page.request.post(api + '/accounts', { headers, data: {
    code: 'SYN-LAG2', name: 'Synthetic second upload account', class: 'asset', isBank: true } })
  expect(created.status()).toBe(201)
  const accountId = (await created.json()).id
  // The account already stores a logo (the pre-upload version): a read still reporting it is stale.
  const seeded = await page.request.post(api + '/accounts/' + accountId + '/logo', { headers, data: { imageBase64 } })
  expect(seeded.ok()).toBeTruthy()
  const preUploadVersion = (await (await page.request.get(api + '/accounts', { headers })).json()).accounts
    .find(a => a.id === accountId).logo_version
  expect(preUploadVersion ?? null).not.toBeNull()
  await page.reload()

  // 'stale' reports the pre-upload version; then real data.
  let mode = 'stale'
  let staleVersion = preUploadVersion
  await page.route(/\/api\/spaces\/[^/]+\/accounts(\?.*)?$/, async route => {
    if (route.request().method() !== 'GET' || mode === 'passthrough') return route.fallback()
    const response = await route.fetch()
    const body = await response.json()
    for (const item of body.accounts ?? []) {
      if (Number(item.id) === Number(accountId)) item.logo_version = staleVersion
    }
    return route.fulfill({ response, body: JSON.stringify(body) })
  })

  await goToView(page, 'Plano de contas')
  await page.getByRole('button', { name: 'Editar Synthetic second upload account' }).click()
  const dialog = page.getByRole('dialog')
  await dialog.locator('input[type="file"]').setInputFiles(fixture)
  await useWholeImage(page)
  await dialog.getByRole('button', { name: 'Salvar conta' }).click()
  await expect(dialog.getByText('Conta salva, mas não foi possível atualizar a imagem salva.')).toBeVisible()

  // Version stored by the first upload (page.request bypasses the route).
  const firstVersion = (await (await page.request.get(api + '/accounts', { headers })).json()).accounts
    .find(a => a.id === accountId).logo_version
  expect(firstVersion ?? null).not.toBeNull()

  // Second upload: the lagging read reports the intermediate (first upload) version, which
  // precedes the latest upload, so the refresh error stays.
  staleVersion = firstVersion
  await dialog.locator('input[type="file"]').setInputFiles(fixture)
  await useWholeImage(page)
  // Wait for the second upload and the intercepted stale refresh before asserting, so the
  // earlier error text cannot satisfy the assertion and the mode switch cannot race the read.
  const secondUpload = page.waitForResponse(r => r.request().method() === 'POST'
    && /\/accounts\/\d+\/logo$/.test(new URL(r.url()).pathname))
  const staleRefresh = page.waitForResponse(r => r.request().method() === 'GET'
    && /\/api\/spaces\/[^/]+\/accounts$/.test(new URL(r.url()).pathname))
  await dialog.getByRole('button', { name: 'Salvar conta' }).click()
  await secondUpload
  await staleRefresh
  await expect(dialog.getByText('Conta salva, mas não foi possível atualizar a imagem salva.')).toBeVisible()
  await expect(dialog).toBeVisible()

  // Positive control: the real chart carries the latest uploaded version.
  mode = 'passthrough'
  await dialog.getByRole('button', { name: 'Salvar conta' }).click()
  await expect(page.getByRole('dialog')).toHaveCount(0)
  const stored = (await (await page.request.get(api + '/accounts', { headers })).json()).accounts
    .find(a => a.id === accountId)
  expect(stored.logo_version ?? null).not.toBeNull()
})

// A fresh read whose version differs from the pre-upload one comes from a later change by
// another manager (a newer upload or a removal) and confirms the save instead of blocking it.
for (const scenario of ['later upload', 'later removal']) {
  test('a fresh read changed by another manager is accepted: ' + scenario, async ({ page }) => {
    await login(page)
    await makeSpace(page)
    const spaceId = new URL(page.url()).searchParams.get('spaceId')
    const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
    const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
    const fixture = 'tests/e2e/fixtures/logo.png'
    const imageBase64 = (await import('node:fs')).readFileSync(fixture).toString('base64')
    const created = await page.request.post(api + '/accounts', { headers, data: {
      code: 'SYN-LATER', name: 'Synthetic later change account', class: 'asset', isBank: true } })
    expect(created.status()).toBe(201)
    const accountId = (await created.json()).id
    const seeded = await page.request.post(api + '/accounts/' + accountId + '/logo', { headers, data: { imageBase64 } })
    expect(seeded.ok()).toBeTruthy()
    const preUploadVersion = (await (await page.request.get(api + '/accounts', { headers })).json()).accounts
      .find(a => a.id === accountId).logo_version
    expect(preUploadVersion ?? null).not.toBeNull()
    await page.reload()

    // Open the editor with the seeded logo first, so the editor's own account read is real.
    await goToView(page, 'Plano de contas')
    await page.getByRole('button', { name: 'Editar Synthetic later change account' }).click()
    const dialog = page.getByRole('dialog')
    await expect(dialog.getByRole('button', { name: 'Remover imagem' })).toBeVisible()

    // Synthetic fresh read after the editor loaded: a changed version, or null.
    const laterVersion = scenario === 'later removal' ? null : Number(preUploadVersion) + 1000
    await page.route(/\/api\/spaces\/[^/]+\/accounts(\?.*)?$/, async route => {
      if (route.request().method() !== 'GET') return route.fallback()
      const response = await route.fetch()
      const body = await response.json()
      for (const item of body.accounts ?? []) {
        if (Number(item.id) === Number(accountId)) item.logo_version = laterVersion
      }
      return route.fulfill({ response, body: JSON.stringify(body) })
    })

    await dialog.locator('input[type="file"]').setInputFiles(fixture)
    await useWholeImage(page)
    await dialog.getByRole('button', { name: 'Salvar conta' }).click()
    await expect(page.getByRole('dialog')).toHaveCount(0)
  })
}

// Removing a logo whose upload refresh was never confirmed discards that expectation.
test('removing an unconfirmed logo does not block a later save, and a newer image still uploads', async ({ page }) => {
  await login(page)
  await makeSpace(page)
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const fixture = 'tests/e2e/fixtures/logo.png'
  const created = await page.request.post(api + '/accounts', { headers, data: {
    code: 'SYN-RMLOGO', name: 'Synthetic removed logo account', class: 'asset', isBank: true } })
  expect(created.status()).toBe(201)
  const accountId = (await created.json()).id
  // Store an existing logo first so the editor loads it and the removal control is reachable.
  const imageBase64 = (await import('node:fs')).readFileSync(fixture).toString('base64')
  const seeded = await page.request.post(api + '/accounts/' + accountId + '/logo', { headers, data: { imageBase64 } })
  expect(seeded.status()).toBe(200)
  await page.reload()

  // Start with real reads so the editor loads the existing logo; force null refreshes afterwards.
  // The seeded version is returned (stale) until DELETE succeeds, keeping the upload unconfirmed.
  const seededVersion = (await (await page.request.get(api + '/accounts', { headers })).json()).accounts
    .find(a => a.id === accountId).logo_version
  expect(seededVersion ?? null).not.toBeNull()
  let mode = 'passthrough'
  await page.route(/\/api\/spaces\/[^/]+\/accounts(\?.*)?$/, async route => {
    if (route.request().method() !== 'GET' || mode === 'passthrough') return route.fallback()
    const response = await route.fetch()
    const body = await response.json()
    for (const item of body.accounts ?? []) {
      if (Number(item.id) === Number(accountId)) item.logo_version = seededVersion
    }
    return route.fulfill({ response, body: JSON.stringify(body) })
  })
  let uploads = 0
  page.on('request', r => {
    if (r.method() === 'POST' && /\/accounts\/\d+\/logo$/.test(new URL(r.url()).pathname)) uploads++
  })

  await goToView(page, 'Plano de contas')
  await page.getByRole('button', { name: 'Editar Synthetic removed logo account' }).click()
  const dialog = page.getByRole('dialog')
  await expect(dialog.getByRole('button', { name: 'Remover imagem' })).toBeVisible()
  mode = 'null'
  await dialog.locator('input[type="file"]').setInputFiles(fixture)
  await useWholeImage(page)
  await dialog.getByRole('button', { name: 'Salvar conta' }).click()
  await expect(dialog.getByText('Conta salva, mas não foi possível atualizar a imagem salva.')).toBeVisible()
  expect(uploads).toBe(1)

  // Remove the unconfirmed upload, then save an unrelated edit: the dialog must close.
  // Real reads resume so the refresh after DELETE reports the removed logo.
  mode = 'passthrough'
  await dialog.getByRole('button', { name: 'Remover imagem' }).click()
  // Save stays disabled while the delete refresh is busy; wait for it to finish.
  await expect(dialog.getByRole('button', { name: 'Salvar conta' })).toBeEnabled()
  await dialog.getByLabel('Nome').first().fill('Synthetic removed logo renamed')
  await dialog.getByRole('button', { name: 'Salvar conta' }).click()
  await expect(page.getByRole('dialog')).toHaveCount(0)
  expect(uploads).toBe(1)

  // Control: a newer image selected after removal still uploads.
  mode = 'passthrough'
  await page.getByRole('button', { name: 'Editar Synthetic removed logo renamed' }).click()
  const again = page.getByRole('dialog')
  await again.locator('input[type="file"]').setInputFiles(fixture)
  await useWholeImage(page)
  await again.getByRole('button', { name: 'Salvar conta' }).click()
  await expect(page.getByRole('dialog')).toHaveCount(0)
  expect(uploads).toBe(2)
})

// One atomic edit through the existing update contract: all requested fields commit
// together or none do. Synthetic workspace and codes only.
test('account hierarchy: combined edit is atomic and failures leave the original account', async ({ page }) => {
  test.setTimeout(90_000)
  await login(page)
  await makeSpace(page)
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const accountsOf = async () => (await (await page.request.get(api + '/accounts', { headers })).json()).accounts
  const create = async data => {
    const response = await page.request.post(api + '/accounts', { headers, data: { class: 'expense', ...data } })
    expect(response.status()).toBe(201)
    return (await response.json())
  }
  const groupA = await create({ code: 'ATM-GROUP-A', name: 'Atomic group A', kind: 'group' })
  const groupB = await create({ code: 'ATM-GROUP-B', name: 'Atomic group B', kind: 'group' })
  const leaf = await create({ code: 'ATM-LEAF', name: 'Atomic leaf', parentId: groupA.id })
  const put = (id, data) => page.request.put(api + '/accounts/' + id, { headers, data })
  const stored = async code => (await accountsOf()).find(a => a.code === code)

  const combined = await put(leaf.id, { name: 'Atomic leaf renamed', parentId: groupB.id })
  expect(combined.status()).toBe(200)
  expect(await stored('ATM-LEAF')).toMatchObject({ name: 'Atomic leaf renamed', parent_id: groupB.id, kind: 'leaf', active: true })

  // A valid rename followed by an invalid parent changes nothing.
  const badParent = await put(leaf.id, { name: 'Must not persist', parentId: 999999999 })
  expect(badParent.status()).toBe(422)
  expect((await badParent.json()).error).toBe('invalid_parent')
  expect(await stored('ATM-LEAF')).toMatchObject({ name: 'Atomic leaf renamed', parent_id: groupB.id, active: true })

  // A rename followed by a blocked deactivation (active child) changes nothing.
  const blocked = await put(groupB.id, { name: 'Must not persist', active: false })
  expect(blocked.status()).toBe(409)
  expect((await blocked.json()).error).toBe('account_has_children')
  expect(await stored('ATM-GROUP-B')).toMatchObject({ name: 'Atomic group B', active: true, kind: 'group' })

  // The kind change is applied before the move is validated: a rejected move must roll it back.
  const spare = await create({ code: 'ATM-SPARE', name: 'Atomic spare', parentId: groupA.id })
  const kindThenBadParent = await put(spare.id, { kind: 'group', parentId: 999999999 })
  expect(kindThenBadParent.status()).toBe(422)
  expect((await kindThenBadParent.json()).error).toBe('invalid_parent')
  expect(await stored('ATM-SPARE')).toMatchObject({ kind: 'leaf', parent_id: groupA.id, active: true })
  // Control: the same kind change with a valid parent commits.
  expect((await put(spare.id, { kind: 'group', parentId: groupA.id })).status()).toBe(200)
  expect(await stored('ATM-SPARE')).toMatchObject({ kind: 'group', parent_id: groupA.id })

  // Restating the stored (root) parent is not a move: an inactive root account stays editable,
  // whereas an actual move of an inactive account is still refused.
  const dormant = await create({ code: 'ATM-DORMANT', name: 'Atomic dormant' })
  expect((await put(dormant.id, { active: false })).status()).toBe(200)
  const dormantRename = await put(dormant.id, { name: 'Atomic dormant renamed', active: false, parentId: null })
  expect(dormantRename.status()).toBe(200)
  expect(await stored('ATM-DORMANT')).toMatchObject({ name: 'Atomic dormant renamed', active: false })
  const dormantMove = await put(dormant.id, { parentId: groupA.id })
  expect(dormantMove.status()).toBe(404)
  expect((await dormantMove.json()).error).toBe('account_not_found')

  // Omitted parentId keeps the parent; an explicit null moves to the root.
  expect((await put(leaf.id, { name: 'Atomic keep' })).status()).toBe(200)
  expect((await stored('ATM-LEAF')).parent_id).toBe(groupB.id)
  expect((await put(leaf.id, { parentId: null })).status()).toBe(200)
  expect((await stored('ATM-LEAF')).parent_id ?? null).toBeNull()
})

test('a bank account icon can be uploaded and is shown wherever the account appears', async ({ page }) => {
  test.setTimeout(120_000)
  await login(page)
  await makeSpace(page)
  const fixture = 'tests/e2e/fixtures/logo.png'
  const loaded = image => image.evaluate(element => element.complete && element.naturalWidth > 0)

  await goToView(page, 'Contas e bancos')
  await page.getByRole('button', { name: 'Nova conta bancária ou caixa' }).first().click()
  const dialog = page.getByRole('dialog')
  await dialog.getByLabel('Nome da conta').fill('Synthetic icon account')
  await expect(dialog.getByRole('button', { name: 'Remover imagem' })).toHaveCount(0)
  // The button opens the file picker; the chosen image is previewed before saving.
  const chooser = page.waitForEvent('filechooser')
  await dialog.getByRole('button', { name: 'Enviar imagem' }).click()
  await (await chooser).setFiles(fixture)
  await useWholeImage(page)
  const preview = dialog.getByRole('img', { name: 'Imagem selecionada' })
  await expect(preview).toBeVisible()
  await expect.poll(() => loaded(preview)).toBe(true)
  await dialog.getByRole('button', { name: 'Salvar conta' }).click()
  await expect(dialog).toHaveCount(0)

  const icon = page.locator('tr', { hasText: 'Synthetic icon account' }).locator('img.lf-record-logo')
  await expect(icon).toBeVisible()
  await expect.poll(() => loaded(icon)).toBe(true)
  await goToView(page, 'Visão geral')
  const widgetIcon = page.locator('.lf-account-preview li', { hasText: 'Synthetic icon account' }).locator('img.lf-record-logo')
  await expect(widgetIcon).toBeVisible()
  await expect.poll(() => loaded(widgetIcon)).toBe(true)
})
