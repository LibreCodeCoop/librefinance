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
  await expect(section.getByRole('heading', { name: 'Classification', exact: true })).toBeVisible()
  await expect(section.getByText('Not defined', { exact: true })).toBeVisible()

  const tag = Date.now().toString(36)
  // Create a synthetic dimension definition.
  await section.getByRole('button', { name: 'New field', exact: true }).click()
  let dialog = page.getByRole('dialog', { name: 'New field' })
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

  // Archive hides the value from lookup but keeps it resolvable by stable ID.
  const archived = page.waitForResponse(r => r.url().includes('/archive') && r.request().method() === 'PUT')
  await table.getByRole('row').filter({ hasText: 'CHILD_' + tag })
    .getByRole('button', { name: 'Archive', exact: true }).click()
  expect((await archived).status()).toBe(200)
  await expect(table).not.toContainText('CHILD_' + tag)
  await section.getByText('Archived', { exact: true }).click()
  await expect(table.getByRole('row').filter({ hasText: 'CHILD_' + tag })).toContainText('Archived')
  const token = await page.evaluate(() => OC.requestToken)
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
    await expect(viewerSection.getByRole('button', { name: 'New field', exact: true })).toHaveCount(0)
    await expect(viewerSection.getByRole('button', { name: 'New record', exact: true })).toHaveCount(0)
  } finally {
    await context.close()
  }
})
