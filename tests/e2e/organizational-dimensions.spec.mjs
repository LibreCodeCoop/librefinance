// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace, labIdentity } from './helpers.mjs'

test('organizational dimensions: create, look up, relabel and archive synthetic values', async ({ page, browser }, testInfo) => {
  await login(page)
  await makeSpace(page)
  const id = new URL(page.url()).searchParams.get('spaceId')
  const route = '/index.php/apps/librefinance/?spaceId=' + id + '&view=categories&forceLanguage=en'
  await page.goto(route)
  const section = page.locator('[data-testid="lf-dimensions"]')
  await expect(section.getByRole('heading', { name: 'Other classifications', exact: true })).toBeVisible()
  await expect(section.getByText('Optional.', { exact: false })).toBeVisible()

  const tag = Date.now().toString(36)
  // Create a synthetic dimension definition.
  await section.getByRole('button', { name: 'New classification', exact: true }).click()
  let dialog = page.getByRole('dialog', { name: 'New classification' })
  await dialog.getByRole('textbox', { name: 'Code', exact: true }).fill('PROJECT_' + tag)
  await dialog.getByRole('textbox', { name: 'Name', exact: true }).fill('Synthetic projects')
  let created = page.waitForResponse(r => r.url().includes('/dimensions') && r.request().method() === 'POST')
  await dialog.getByRole('button', { name: 'Save', exact: true }).click()
  const definition = await (await created).json()
  expect(typeof definition.id).toBe('string')
  await expect(page.locator('#lf-dimension-definition')).toBeVisible()

  // Create a root and a child value.
  const addValue = async (code, label, parentLabel) => {
    await section.getByRole('button', { name: 'New record', exact: true }).click()
    dialog = page.getByRole('dialog', { name: 'New record' })
    await dialog.getByRole('textbox', { name: 'Code', exact: true }).fill(code)
    await dialog.getByRole('textbox', { name: 'Name', exact: true }).fill(label)
    if (parentLabel) {
      await dialog.locator('#lf-dimension-value-parent').click()
      await page.getByRole('option').filter({ hasText: parentLabel }).click()
    }
    const response = page.waitForResponse(r => r.url().includes('/values') && r.request().method() === 'POST')
    await dialog.getByRole('button', { name: 'Save', exact: true }).click()
    const result = await response
    expect(result.status()).toBe(201)
    return result.json()
  }
  const root = await addValue('ROOT_' + tag, 'Synthetic programme')
  const child = await addValue('CHILD_' + tag, 'Synthetic initiative', 'Synthetic programme')
  expect(child.parentId).toBe(root.id)
  const table = section.locator('[data-testid="lf-dimension-values"]')
  await expect(table).toContainText('Synthetic initiative')
  await expect(table.getByRole('row').filter({ hasText: 'CHILD_' + tag })).toContainText('Synthetic programme')

  // A duplicate stable code is rejected and shown to the user.
  await section.getByRole('button', { name: 'New record', exact: true }).click()
  dialog = page.getByRole('dialog', { name: 'New record' })
  await dialog.getByRole('textbox', { name: 'Code', exact: true }).fill('root_' + tag)
  await dialog.getByRole('textbox', { name: 'Name', exact: true }).fill('Duplicate')
  await dialog.getByRole('button', { name: 'Save', exact: true }).click()
  await expect(dialog.getByRole('alert')).toContainText('This code is already in use')
  await dialog.getByRole('button', { name: 'Cancel', exact: true }).click()

  // Relabel keeps the stable ID and code.
  await table.getByRole('row').filter({ hasText: 'CHILD_' + tag })
    .getByRole('button', { name: 'Edit Synthetic initiative' }).click()
  dialog = page.getByRole('dialog', { name: 'Edit record' })
  await dialog.getByRole('textbox', { name: 'Name', exact: true }).fill('Renamed initiative')
  const revised = page.waitForResponse(r => r.url().includes('/dimension-values/') && r.request().method() === 'PUT')
  await dialog.getByRole('button', { name: 'Save changes', exact: true }).click()
  const revisedBody = await (await revised).json()
  expect(revisedBody.id).toBe(child.id)
  expect(revisedBody.code).toBe('CHILD_' + tag)
  expect(revisedBody.parentId).toBe(root.id)
  expect(revisedBody.revision).toBe(2)
  await expect(table).toContainText('Renamed initiative')

  // A stale retry from another relabel dialog cannot alter the next draft.
  const stalePath = '/api/spaces/' + id + '/dimension-values/' + child.id
  const lookupPath = '/api/spaces/' + id + '/dimensions/' + definition.id + '/values/' + child.id
  const staleUpdate = url => url.pathname.endsWith(stalePath)
  const lookupTarget = url => url.pathname.endsWith(lookupPath)
  let lookupCount = 0
  let releaseLookup
  const blockedLookup = new Promise(resolve => { releaseLookup = resolve })
  await page.route(staleUpdate, async route => {
    if (route.request().method() === 'PUT') return route.fulfill({ status: 409, json: { error: 'dimension_stale_revision' } })
    return route.continue()
  })
  await page.route(lookupTarget, async route => {
    if (++lookupCount === 1) return route.fulfill({ status: 503, json: { error: 'temporary_failure' } })
    await blockedLookup
    return route.fulfill({ json: { ...revisedBody, label: 'Previous dialog result', revision: 99 } })
  })
  try {
    await table.getByRole('row').filter({ hasText: 'CHILD_' + tag })
      .getByRole('button', { name: 'Edit Renamed initiative' }).click()
    dialog = page.getByRole('dialog', { name: 'Edit record' })
    await dialog.getByRole('button', { name: 'Save changes', exact: true }).click()
    const retry = dialog.locator('#lf-dimension-lookup-retry')
    await expect(retry).toBeEnabled()
    await retry.click()
    await expect.poll(() => lookupCount).toBe(2)
    await dialog.getByRole('button', { name: 'Cancel', exact: true }).click()
    await table.getByRole('row').filter({ hasText: 'ROOT_' + tag })
      .getByRole('button', { name: 'Edit Synthetic programme' }).click()
    const late = page.waitForResponse(response => new URL(response.url()).pathname.endsWith(lookupPath))
    releaseLookup()
    await (await late).finished()
    await expect(dialog.getByRole('textbox', { name: 'Name', exact: true })).toHaveValue(root.label)
    const nextSave = page.waitForResponse(response => response.url().endsWith('/dimension-values/' + root.id)
      && response.request().method() === 'PUT')
    await dialog.getByRole('button', { name: 'Save changes', exact: true }).click()
    const savedRoot = await nextSave
    expect(savedRoot.request().postDataJSON()).toEqual({ label: root.label, expectedRevision: root.revision })
    expect(savedRoot.status()).toBe(200)
    expect((await savedRoot.json()).parentId).toBeNull()
  } finally {
    releaseLookup()
    await page.unroute(staleUpdate)
    await page.unroute(lookupTarget)
  }

  // Archive hides the value from lookup but keeps it resolvable by stable ID.
  const archived = page.waitForResponse(r => r.url().includes('/archive') && r.request().method() === 'PUT')
  await table.getByRole('row').filter({ hasText: 'CHILD_' + tag })
    .getByRole('button', { name: 'Archive', exact: true }).click()
  expect((await archived).status()).toBe(200)
  await expect(table).not.toContainText('CHILD_' + tag)
  await section.getByText('Archived', { exact: true }).click()
  await expect(table.getByRole('row').filter({ hasText: 'CHILD_' + tag })).toContainText('Archived')
  const token = await page.evaluate(() => OC.requestToken)
  const dimensionApi = '/index.php/apps/librefinance/api/spaces/' + id + '/dimensions/' + definition.id
  for (const [data, error] of [
    [{ label: 'Missing code' }, 'dimension_invalid_code'],
    [{ code: 'MISSING_LABEL_' + tag }, 'dimension_invalid_label'],
  ]) {
    const invalid = await page.request.post(dimensionApi + '/values', { headers: { requesttoken: token }, data })
    expect(invalid.status()).toBe(422)
    expect((await invalid.json()).error).toBe(error)
  }
  const invalidRevision = await page.request.put('/index.php/apps/librefinance/api/spaces/' + id
    + '/dimension-values/' + root.id, { headers: { requesttoken: token }, data: { expectedRevision: root.revision } })
  expect(invalidRevision.status()).toBe(422)
  expect((await invalidRevision.json()).error).toBe('dimension_invalid_label')
  const base = '/index.php/apps/librefinance/api/spaces/' + id + '/dimensions/' + definition.id + '/values/' + child.id
  const historical = await page.request.get(base, { headers: { requesttoken: token } })
  expect(historical.status()).toBe(200)
  expect((await historical.json()).label).toBe('Renamed initiative')
  const forNew = await page.request.get(base + '?forNewFact=1', { headers: { requesttoken: token } })
  expect(forNew.status()).toBe(422)
  expect((await forNew.json()).error).toBe('dimension_value_archived')
  await testInfo.attach('synthetic-dimensions', {
    body: await page.screenshot({ fullPage: true }), contentType: 'image/png' })

  // Archiving the definition keeps historical values resolvable but blocks new facts and new values.
  const definitionBase = '/index.php/apps/librefinance/api/spaces/' + id + '/dimensions/' + definition.id
  const archiveDefinition = page.waitForResponse(r => r.url().endsWith('/dimensions/' + definition.id + '/archive')
    && r.request().method() === 'PUT')
  await section.locator('#lf-dimension-archive-definition').click()
  expect((await archiveDefinition).status()).toBe(200)
  await expect(section.getByRole('button', { name: 'New record', exact: true })).toHaveCount(0)
  const rootRow = table.getByRole('row').filter({ hasText: 'ROOT_' + tag })
  await expect(rootRow.getByRole('button', { name: 'Edit Synthetic programme' })).toBeDisabled()
  await expect(rootRow.getByRole('button', { name: 'Archive', exact: true })).toBeDisabled()
  const rootBase = definitionBase + '/values/' + root.id
  const rootHistorical = await page.request.get(rootBase, { headers: { requesttoken: token } })
  expect(rootHistorical.status()).toBe(200)
  const rootForNew = await page.request.get(rootBase + '?forNewFact=1', { headers: { requesttoken: token } })
  expect(rootForNew.status()).toBe(409)
  expect((await rootForNew.json()).error).toBe('dimension_definition_archived')
  const restoreDefinition = page.waitForResponse(r => r.url().endsWith('/dimensions/' + definition.id + '/archive')
    && r.request().method() === 'PUT')
  await section.locator('#lf-dimension-archive-definition').click()
  expect((await restoreDefinition).status()).toBe(200)
  await expect(section.getByRole('button', { name: 'New record', exact: true })).toBeVisible()

  // A viewer can look up values but cannot manage them.
  const member = await page.request.post('/index.php/apps/librefinance/api/spaces/' + id + '/members', {
    data: { uid: 'lfmaintestB', role: 'viewer' }, headers: { requesttoken: token },
  })
  expect(member.status()).toBe(200)
  const context = await browser.newContext({ baseURL: new URL(page.url()).origin })
  try {
    const viewer = await context.newPage()
    await viewer.goto('/index.php/login')
    await viewer.locator('#user').fill('lfmaintestB')
    await viewer.locator('#password').fill(labIdentity().password)
    await viewer.locator('button[type=submit]').first().click()
    await viewer.waitForURL(url => !url.pathname.endsWith('/login'), { timeout: 25000 })
    await viewer.goto(route)
    const viewerSection = viewer.locator('[data-testid="lf-dimensions"]')
    await expect(viewerSection.locator('[data-testid="lf-dimension-values"]')).toContainText('Synthetic programme')
    await expect(viewerSection.getByRole('button', { name: 'New classification', exact: true })).toHaveCount(0)
    await expect(viewerSection.getByRole('button', { name: 'New record', exact: true })).toHaveCount(0)
  } finally {
    await context.close()
  }

  // Exercise the UI with a synthetic, contract-shaped paginated API response.
  // An off-page selection must stay available after a write without walking
  // intervening keyset pages or advancing the normal continuation cursor.
  const selectedId = '1001'
  const fakeDefinitions = Array.from({ length: 50 }, (_, i) => ({
    id: String(i + 1), code: 'PAGE_' + (i + 1), label: 'Synthetic page ' + (i + 1),
    status: 'active', revision: 1,
  }))
  let offPage = { id: selectedId, code: 'OFF_PAGE', label: 'Synthetic off-page field', status: 'active', revision: 1 }
  let afterWrite = false
  const refreshCursors = []
  const definitionsPath = '/api/spaces/' + id + '/dimensions'
  await page.route(url => url.pathname.includes(definitionsPath), async intercepted => {
    const url = new URL(intercepted.request().url())
    if (url.pathname.endsWith(definitionsPath) && intercepted.request().method() === 'GET') {
      const cursor = url.searchParams.get('afterId') || '0'
      if (afterWrite) refreshCursors.push(cursor)
      const definitions = [...fakeDefinitions, offPage].filter(d => BigInt(d.id) > BigInt(cursor))
      return intercepted.fulfill({ json: {
        definitions: definitions.slice(0, 50),
        nextAfterId: definitions.length > 50 ? Number(definitions[49].id) : null,
      } })
    }
    if (url.pathname.includes(definitionsPath + '/') && url.pathname.endsWith('/values')) {
      return intercepted.fulfill({ json: { values: [], nextAfterId: null } })
    }
    if (url.pathname.endsWith(definitionsPath + '/' + selectedId + '/archive')
      && intercepted.request().method() === 'PUT') {
      const body = intercepted.request().postDataJSON()
      expect(body.expectedRevision).toBe(offPage.revision)
      offPage = { ...offPage, status: body.archived ? 'archived' : 'active', revision: offPage.revision + 1 }
      afterWrite = true
      return intercepted.fulfill({ json: offPage })
    }
    return intercepted.continue()
  })
  await page.reload()
  await expect(section.locator('#lf-dimension-more-definitions')).toBeEnabled()
  await section.locator('#lf-dimension-more-definitions').click()
  await expect(section.locator('#lf-dimension-more-definitions')).toHaveCount(0)
  await section.locator('#lf-dimension-definition').click()
  await page.getByRole('option').filter({ hasText: 'Synthetic off-page field' }).click()
  await expect(section.locator('#lf-dimension-archive-definition')).toBeEnabled()
  await section.locator('#lf-dimension-archive-definition').click()
  await expect(section.locator('#lf-dimension-archive-definition')).toHaveText('Restore')
  await expect(section.locator('#lf-dimension-archive-definition')).toBeEnabled()
  await expect(section.getByRole('button', { name: 'New record', exact: true })).toHaveCount(0)
  expect(refreshCursors).toEqual(['0', '1000'])
  await expect(section.locator('#lf-dimension-more-definitions')).toBeEnabled()
  // The continuation cursor is the ordinary page's (50), never the pinned lookup's (1000).
  await section.locator('#lf-dimension-more-definitions').click()
  await expect(section.locator('#lf-dimension-more-definitions')).toHaveCount(0)
  expect(refreshCursors).toEqual(['0', '1000', '50'])
  await expect(section.locator('#lf-dimension-archive-definition')).toHaveText('Restore')
  // Restoration uses the newly read revision, not the stale pre-archive metadata.
  await section.locator('#lf-dimension-archive-definition').click()
  await expect(section.getByRole('button', { name: 'New record', exact: true })).toBeEnabled()
})
