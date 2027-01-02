// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace } from './helpers.mjs'

test('several drafts are confirmed, one that changed is refused and then removed', async ({ page }) => {
  test.setTimeout(90_000)
  await login(page)
  await makeSpace(page, 'organization')
  const id = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + id
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const call = async (method, path, data) => {
    const response = await page.request.fetch(api + path, { method, headers, ...(data ? { data } : {}) })
    expect(response.ok(), method + ' ' + path).toBe(true)
    return response.json()
  }
  const contactId = (await call('POST', '/contacts', { name: 'Cliente de teste', kind: 'customer' })).id
  const draft = number => ({ number, kind: 'invoice', contactId, issueOn: '2026-12-01', dueOn: '2026-12-20', country: 'BR',
    lines: [{ description: 'Synthetic', quantity: 1, unitPriceMinor: 10000 }] })
  const ids = []
  for (const number of ['R-1', 'R-2', 'R-3']) ids.push((await call('POST', '/invoices', draft(number))).id)

  await page.goto('/index.php/apps/librefinance/?forceLanguage=pt_BR&spaceId=' + id + '&view=documents')
  await page.getByTestId('several-drafts-open').click()
  const dialog = page.getByTestId('several-drafts')
  await expect(dialog.getByRole('listitem')).toHaveCount(3)
  await dialog.getByRole('checkbox', { name: 'Selecionar todos' }).check({ force: true })
  // Someone else changes one of them meanwhile.
  const { number, kind, ...changed } = draft('R-2')
  await call('PUT', '/invoices/' + ids[1], { ...changed, dueOn: '2026-12-21', expectedVersion: 0 })
  await dialog.getByTestId('drafts-issue').click()
  await expect(dialog.getByText('2 rascunhos prontos.')).toBeVisible()
  await expect(dialog.getByRole('listitem')).toHaveCount(1)
  await expect(dialog.getByRole('listitem')).toContainText('Este rascunho mudou desde que a lista foi lida.')
  await page.screenshot({ path: 'test-results/several-drafts.png', animations: 'disabled' })
  await dialog.getByTestId('drafts-remove').click()
  await expect(dialog.getByText('Excluir os rascunhos selecionados?')).toBeVisible()
  await dialog.getByTestId('drafts-remove').click()
  await expect(dialog.getByText('Nenhum rascunho encontrado.')).toBeVisible()
  const { invoices } = await call('GET', '/invoices')
  expect(invoices.map(invoice => [Number(invoice.id), invoice.status]).sort((x, y) => x[0] - y[0])).toEqual([[ids[0], 'issued'], [ids[2], 'issued']])
})

test('several drafts take another due date, except one issued after it', async ({ page }) => {
  test.setTimeout(90_000)
  await login(page)
  await makeSpace(page, 'organization')
  const id = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + id
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const post = async (path, data) => {
    const response = await page.request.post(api + path, { headers, data })
    expect(response.ok(), path).toBe(true)
    return response.json()
  }
  const contactId = (await post('/contacts', { name: 'Cliente de teste', kind: 'customer' })).id
  for (const [number, issueOn] of [['V-1', '2026-12-01'], ['V-2', '2026-12-01'], ['V-3', '2026-12-20']]) {
    await post('/invoices', { number, kind: 'invoice', contactId, issueOn, dueOn: '2026-12-30', country: 'BR',
      lines: [{ description: 'Synthetic', quantity: 1, unitPriceMinor: 10000 }] })
  }
  await page.goto('/index.php/apps/librefinance/?forceLanguage=pt_BR&spaceId=' + id + '&view=documents')
  await page.getByTestId('several-drafts-open').click()
  const dialog = page.getByTestId('several-drafts')
  await expect(dialog.getByRole('listitem')).toHaveCount(3)
  await dialog.getByRole('checkbox', { name: 'Selecionar todos' }).check({ force: true })
  await dialog.getByTestId('drafts-due').click()
  await expect(dialog.getByTestId('drafts-due-save')).toBeDisabled()
  await dialog.getByLabel('Novo vencimento').fill('2026-12-10')
  await page.screenshot({ path: 'test-results/several-drafts-due.png', animations: 'disabled' })
  await dialog.getByTestId('drafts-due-save').click()
  await expect(dialog.getByText('2 rascunhos prontos.')).toBeVisible()
  const late = dialog.getByRole('listitem').filter({ hasText: 'V-3' })
  await expect(late).toContainText('O vencimento ficaria antes da emissão deste rascunho.')
  await page.screenshot({ path: 'test-results/several-drafts-due-result.png', animations: 'disabled' })
  const { invoices } = await (await page.request.get(api + '/invoices', { headers })).json()
  expect(Object.fromEntries(invoices.map(invoice => [invoice.number, invoice.due_on]))).toEqual({ 'V-1': '2026-12-10', 'V-2': '2026-12-10', 'V-3': '2026-12-30' })
})
