// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace, goToView } from './helpers.mjs'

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
  await row.getByRole('button', { name: 'Pré-visualizar recorrência', exact: true }).click()
  expect((await previewed).status()).toBe(200)
  const previewDates = await dialog.locator('table').first().locator('tbody tr').evaluateAll(rows =>
    rows.map(item => Array.from(item.querySelectorAll('time'), time => time.dateTime)))
  expect(previewDates).toEqual([['2096-01-31', '2096-01-31'], ['2096-02-29', '2096-02-29']])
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
