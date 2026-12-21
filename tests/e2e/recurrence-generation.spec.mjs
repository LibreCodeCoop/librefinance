// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace, goToView, movementActionNames, openMovementAction } from './helpers.mjs'

test('recurrence preview, enable, pause, resume and stop never create payments or delete obligations', async ({ page }) => {
  test.setTimeout(120_000)
  await login(page)
  await makeSpace(page, 'organization')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  expect(spaceId).toBeTruthy()
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const request = async (method, path, status, data) => {
    const response = await page.request.fetch(api + path, {
      method, headers, ...(data === undefined ? {} : { data }),
    })
    expect(response.status(), method + ' ' + path).toBe(status)
    return response.json()
  }
  // Synthetic far-future dates keep every occurrence in the future; 2096 is a leap year.
  const description = 'Synthetic generated recurrence'
  const source = await request('POST', '/obligations', 201, {
    kind: 'payable', description, amountMinor: 12345,
    issuedOn: '2095-12-31', dueOn: '2095-12-31',
  })
  const snapshot = async () => ({
    obligations: await request('GET', '/obligations', 200),
    journals: await request('GET', '/journals', 200),
  })
  const before = await snapshot()
  expect(before.obligations.obligations.map(row => row.id)).toEqual([source.id])

  const row = page.getByRole('row').filter({ hasText: description })
  const dialog = page.getByRole('dialog', { name: 'Prévia de recorrência', exact: true })
  const generation = dialog.locator('#lf-recurrence-generation')
  const writeTo = (suffix, status) => page.waitForResponse(response =>
    response.request().method() === 'POST' && new URL(response.url()).pathname.endsWith(suffix)
    && response.status() === status)
  await goToView(page, 'Movimentações')
  await expect(row).toBeVisible()

  // Preview first: nothing is stored and the enabling action is offered only after the dates are shown.
  const previewed = page.waitForResponse(response => response.request().method() === 'GET'
    && new URL(response.url()).pathname.endsWith('/obligations/' + source.id + '/recurrence-preview'))
  await openMovementAction(row, 'Pré-visualizar recorrência')
  expect((await previewed).status()).toBe(200)
  await expect.poll(() => dialog.locator('table').first().locator('tbody tr').evaluateAll(rows =>
    rows.map(item => Array.from(item.querySelectorAll('time'), time => time.dateTime))))
    .toEqual([['2096-01-31', '2096-01-31'], ['2096-02-29', '2096-02-29']])
  await expect(generation).toHaveCount(0)
  await page.screenshot({ path: 'test-results/recurrence-generation-preview.png', animations: 'disabled' })
  expect(await snapshot()).toEqual(before)

  // Enabling approves the exact previewed dates and amount, and still creates no obligation.
  const approved = writeTo('/obligations/' + source.id + '/recurrence-templates', 201)
  await dialog.getByRole('button', { name: 'Aprovar e ativar geração', exact: true }).click()
  const approvedResponse = await approved
  expect(approvedResponse.request().postDataJSON()).toMatchObject({
    count: 2, stepMonths: 1, endOfMonth: 'clamp',
    approvedIssuedOn: ['2096-01-31', '2096-02-29'], approvedAmountMinor: 12345,
  })
  const created = await approvedResponse.json()
  expect(created.template).toMatchObject({ status: 'active', paused: false, version: 1,
    counts: { pending: 2, created: 0, blocked: 0, cancelled: 0 } })
  await expect(generation).toBeVisible()
  await expect(generation).toContainText('Ativo')
  await expect(generation).toContainText('Versão 1')
  await expect(generation.locator('tbody tr')).toHaveCount(2)
  await expect(generation.locator('tbody tr').first()).toContainText('Pendente')
  await expect(dialog.getByRole('button', { name: 'Aplicar como nova versão', exact: true })).toBeVisible()
  await page.screenshot({ path: 'test-results/recurrence-generation-enabled.png', animations: 'disabled' })
  expect(await snapshot()).toEqual(before)

  // Pause and resume keep the pending dates.
  const paused = writeTo('/recurrence-templates/' + created.template.id + '/pause', 200)
  await generation.getByRole('button', { name: 'Pausar geração', exact: true }).click()
  expect((await (await paused).json()).template.paused).toBe(true)
  await expect(generation).toContainText('Pausada')
  await expect(generation.getByRole('button', { name: 'Retomar geração', exact: true })).toBeVisible()
  const resumed = writeTo('/recurrence-templates/' + created.template.id + '/resume', 200)
  await generation.getByRole('button', { name: 'Retomar geração', exact: true }).click()
  expect((await (await resumed).json()).template.paused).toBe(false)
  await expect(generation).toContainText('Ativo')

  // Stop cancels only the pending dates. The existing obligation is untouched.
  const stopped = writeTo('/recurrence-templates/' + created.template.id + '/stop', 200)
  await generation.getByRole('button', { name: 'Interromper geração', exact: true }).click()
  expect((await (await stopped).json()).template).toMatchObject({
    status: 'stopped', counts: { pending: 0, created: 0, blocked: 0, cancelled: 2 } })
  await expect(generation).toContainText('Interrompida')
  await expect(generation.locator('tbody tr').first()).toContainText('Cancelada')
  await expect(generation.getByRole('button', { name: 'Interromper geração', exact: true })).toHaveCount(0)
  await page.screenshot({ path: 'test-results/recurrence-generation-stopped.png', animations: 'disabled' })
  expect(await snapshot()).toEqual(before)

  // The server remains the authority: stopped templates refuse further lifecycle changes.
  await request('POST', '/recurrence-templates/' + created.template.id + '/pause', 409, {})
})

test('a live template is managed from the active recurrences list, independent of the activity feed row', async ({ page }) => {
  test.setTimeout(120_000)
  await login(page)
  await makeSpace(page, 'organization')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  expect(spaceId).toBeTruthy()
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const request = async (method, path, status, data) => {
    const response = await page.request.fetch(api + path, {
      method, headers, ...(data === undefined ? {} : { data }),
    })
    expect(response.status(), method + ' ' + path).toBe(status)
    return response.json()
  }
  const withTemplate = await request('POST', '/obligations', 201, {
    kind: 'payable', description: 'Synthetic managed recurrence', amountMinor: 12345,
    issuedOn: '2095-12-31', dueOn: '2095-12-31',
  })
  await request('POST', '/obligations', 201, {
    kind: 'payable', description: 'Synthetic plain obligation', amountMinor: 500,
    issuedOn: '2095-12-31', dueOn: '2095-12-31',
  })
  const template = await request('POST', '/obligations/' + withTemplate.id + '/recurrence-templates', 201, {
    count: 2, stepMonths: 1, endOfMonth: 'clamp',
    approvedIssuedOn: ['2096-01-31', '2096-02-29'], approvedAmountMinor: 12345,
  })
  await goToView(page, 'Movimentações')
  const list = page.getByTestId('recurrence-live-list')
  await expect(list).toContainText('Synthetic managed recurrence')
  // Control: an obligation without a template has no management entry.
  await expect(list).not.toContainText('Synthetic plain obligation')
  expect(await movementActionNames(page.getByRole('row').filter({ hasText: 'Synthetic plain obligation' })))
    .not.toContain('Gerenciar recorrência')

  await list.getByTestId('recurrence-live-manage').click()
  const dialog = page.getByRole('dialog', { name: 'Prévia de recorrência', exact: true })
  const generation = dialog.locator('#lf-recurrence-generation')
  await expect(generation).toContainText('Ativo')
  await expect(generation.locator('tbody tr')).toHaveCount(2)
  await expect(dialog.getByRole('button', { name: 'Aprovar e ativar geração', exact: true })).toHaveCount(0)
  // The occurrences reload after Stop fails: the workspace list must still drop the stopped template.
  await page.route('**/recurrence-templates/' + template.template.id + '/occurrences*', route => route.abort())
  const stopped = page.waitForResponse(response => response.request().method() === 'POST'
    && new URL(response.url()).pathname.endsWith('/recurrence-templates/' + template.template.id + '/stop')
    && response.status() === 200)
  await generation.getByRole('button', { name: 'Interromper geração', exact: true }).click()
  expect((await (await stopped).json()).template).toMatchObject({
    status: 'stopped', counts: { pending: 0, cancelled: 2 } })
  // The dialog has a header close icon and a footer Close button; use the footer one explicitly.
  await dialog.locator('form > .lf-form-actions').getByRole('button', { name: 'Fechar', exact: true }).click()
  await expect(page.getByTestId('recurrence-live-list')).toHaveCount(0)
})

test('a blocked occurrence shows its reason and other statuses show only their label', async ({ page }) => {
  test.setTimeout(120_000)
  await login(page)
  await makeSpace(page, 'organization')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const source = await (await page.request.fetch(api + '/obligations', {
    method: 'POST', headers, data: {
      kind: 'payable', description: 'Synthetic blocked reason', amountMinor: 12345,
      issuedOn: '2095-12-31', dueOn: '2095-12-31' } })).json()
  const approved = await page.request.fetch(api + '/obligations/' + source.id + '/recurrence-templates', {
    method: 'POST', headers, data: {
      count: 2, stepMonths: 1, endOfMonth: 'clamp',
      approvedIssuedOn: ['2096-01-31', '2096-02-29'], approvedAmountMinor: 12345 } })
  expect(approved.status()).toBe(201)
  const template = (await approved.json()).template
  await page.route('**/recurrence-templates/' + template.id + '/occurrences*', route => route.fulfill({
    status: 200, contentType: 'application/json', body: JSON.stringify({ nextAfterId: null, occurrences: [
      { id: 1, templateId: template.id, templateVersion: 1, index: 1, issuedOn: '2096-01-31', dueOn: '2096-01-31',
        status: 'blocked', obligationId: null, blockedReason: 'obligation_currency_mismatch' },
      { id: 2, templateId: template.id, templateVersion: 1, index: 2, issuedOn: '2096-02-29', dueOn: '2096-02-29',
        status: 'pending', obligationId: null, blockedReason: null },
    ] }) }))
  await goToView(page, 'Movimentações')
  await page.getByTestId('recurrence-live-manage').click()
  const generation = page.getByRole('dialog', { name: 'Prévia de recorrência', exact: true })
    .locator('#lf-recurrence-generation')
  const rows = generation.locator('tbody tr')
  await expect(rows).toHaveCount(2)
  await expect(rows.first()).toContainText('Bloqueado')
  await expect(rows.first().getByTestId('recurrence-blocked-reason')).toContainText('A moeda do espaço mudou')
  await expect(rows.nth(1)).toContainText('Pendente')
  await expect(rows.nth(1).getByTestId('recurrence-blocked-reason')).toHaveCount(0)
})
