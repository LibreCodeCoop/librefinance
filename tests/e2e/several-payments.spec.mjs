// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace } from './helpers.mjs'

test('several bills are marked as paid and a refused one stays with its reason', async ({ page }) => {
  test.setTimeout(90_000)
  await login(page)
  await makeSpace(page, 'organization')
  const id = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + id
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  async function request(method, path, data) {
    const response = await page.request.fetch(api + path, { method, headers, ...(data === undefined ? {} : { data }) })
    expect(response.ok(), method + ' ' + path).toBe(true)
    return response.json()
  }
  const bill = (kind, description, amountMinor) => request('POST', '/obligations',
    { kind, description, amountMinor, issuedOn: '2026-12-01', dueOn: '2026-12-22' })
  const light = await bill('payable', 'Synthetic light', 10000)
  const water = await bill('payable', 'Synthetic water', 20000)
  await bill('receivable', 'Synthetic sale', 30000)
  await page.goto('/index.php/apps/librefinance/?spaceId=' + id + '&forceLanguage=pt_BR&view=finance')
  await page.getByRole('button', { name: 'Marcar várias como pagas' }).click()
  const dialog = page.getByRole('dialog', { name: 'Marcar várias como pagas' })
  const row = name => dialog.getByRole('listitem').filter({ hasText: name })
  const save = dialog.getByRole('button', { name: 'Registrar pagamentos' })
  await expect(dialog.getByRole('listitem')).toHaveCount(2)
  await expect(save).toBeDisabled()
  for (const name of ['Synthetic light', 'Synthetic water']) await row(name).getByRole('checkbox').check({ force: true })
  await expect(dialog.getByText(/^2 contas selecionadas: R\$\s?300,00$/)).toBeVisible()

  // Someone else pays part of one bill meanwhile: only that one is refused.
  const chart = (await request('GET', '/accounts')).accounts
  const account = code => chart.find(item => item.code === code).id
  await request('POST', '/obligations/' + water.id + '/cash-payments', { bankAccountId: account('1000'), counterAccountId: account('5000'),
    amountMinor: 5000, paidOn: '2026-12-20', operationKey: 'synthetic-other-' + id })
  await save.click()
  await expect(dialog.getByText('1 conta registrada.')).toBeVisible()
  await expect(row('Synthetic water')).toContainText('O valor é maior que o saldo em aberto desta conta.')
  await expect(row('Synthetic light')).toHaveCount(0)
  expect((await request('GET', '/obligations/' + light.id)).obligation.status).toBe('settled')
  await page.screenshot({ path: 'test-results/several-payments.png', animations: 'disabled' })

  await row('Synthetic water').getByRole('textbox').fill('150,00')
  await save.click()
  await expect(dialog).toHaveCount(0)
  await expect(page.getByText('1 conta registrada.')).toBeVisible()
  const paid = (await request('GET', '/obligations/' + water.id)).obligation
  expect([paid.status, paid.paid_minor]).toEqual(['settled', 20000])
})
