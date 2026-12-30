// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace } from './helpers.mjs'

test('an asset is registered, depreciated once and compared with the ledger', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'organization')
  const id = new URL(page.url()).searchParams.get('spaceId')
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const app = '/index.php/apps/librefinance/api/spaces/' + id
  const call = async (method, path, data) => {
    const response = await page.request[method](app + path, { headers, ...(data ? { data } : {}) })
    expect(response.ok(), await response.text()).toBe(true)
    return response.json()
  }
  await call('post', '/accounts', { code: '1500', name: 'Equipamentos', class: 'asset' })
  await call('post', '/accounts', { code: '1590', name: 'Depreciação acumulada', class: 'asset' })
  const expense = (await call('get', '/accounts')).accounts.find(account => account.class === 'expense').id
  await call('post', '/categories', { name: 'Desgaste', code: 'WEAR', kind: 'expense', accountId: expense })

  await page.goto('/index.php/apps/librefinance/?forceLanguage=pt_BR&spaceId=' + id + '&view=assets')
  await page.getByTestId('asset-new').click()
  const form = page.getByTestId('asset-form')
  const pick = async (field, name) => {
    await form.locator('#lf-asset-' + field).click()
    await page.getByRole('option').filter({ hasText: name }).first().click()
  }
  await form.getByRole('textbox', { name: 'Nome' }).fill('Computador')
  await form.getByRole('textbox', { name: 'Custo', exact: true }).fill('3000,00')
  await form.getByRole('spinbutton', { name: 'Vida útil em meses' }).fill('36')
  await form.getByRole('textbox', { name: 'Local' }).fill('Sala 1')
  await pick('account', 'Equipamentos')
  await pick('accumulated', 'Depreciação acumulada')
  await pick('category', 'Desgaste')
  await pick('funding', '1000')
  if (process.env.LF_E2E_SHOTS) await page.screenshot({ path: process.env.LF_E2E_SHOTS + '/asset-form.png' })
  await form.getByTestId('asset-save').click()
  const row = page.getByTestId('asset-row').filter({ hasText: 'Computador' })
  await expect(row).toContainText('3.000,00')

  await page.getByTestId('asset-depreciation').click()
  const plan = page.getByTestId('asset-plan')
  await expect(plan).toContainText('83,33')
  if (process.env.LF_E2E_SHOTS) await page.screenshot({ path: process.env.LF_E2E_SHOTS + '/asset-depreciation.png' })
  await plan.getByTestId('asset-approve').click()
  await expect(plan).toHaveCount(0)
  await expect(row).toContainText('2.916,67')
  await expect(page.getByTestId('asset-differences')).toHaveCount(0)
  const { assets } = await call('get', '/assets')
  expect(assets).toHaveLength(1)
  expect(assets[0]).toMatchObject({ accumulatedMinor: 8333, bookMinor: 291667, depreciatedMonths: 1 })
  await row.getByRole('button', { name: 'Computador' }).click()
  await expect(page.getByTestId('asset-detail')).toContainText('1 de 36 meses')
  if (process.env.LF_E2E_SHOTS) await page.screenshot({ path: process.env.LF_E2E_SHOTS + '/asset-detail.png' })
})
