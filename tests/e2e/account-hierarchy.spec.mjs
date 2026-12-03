// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { test, expect } from '@playwright/test'
import { login, makeSpace, goToView } from './helpers.mjs'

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

  // Omitted parentId keeps the parent; an explicit null moves to the root.
  expect((await put(leaf.id, { name: 'Atomic keep' })).status()).toBe(200)
  expect((await stored('ATM-LEAF')).parent_id).toBe(groupB.id)
  expect((await put(leaf.id, { parentId: null })).status()).toBe(200)
  expect((await stored('ATM-LEAF')).parent_id ?? null).toBeNull()
})
