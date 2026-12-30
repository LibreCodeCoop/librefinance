// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace } from './helpers.mjs'

test('stock is turned on, counted, corrected and never posts to the ledger', async ({ page }) => {
  test.setTimeout(240_000)
  await login(page)
  await makeSpace(page, 'organization')
  const id = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + id
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const url = view => '/index.php/apps/librefinance/?spaceId=' + id + '&forceLanguage=pt_BR&view=' + view
  const shot = async name => {
    if (process.env.LF_STOCK_CAPTURE === '1') await page.screenshot({ path: 'test-results/' + name + '.png', animations: 'disabled' })
  }
  expect((await page.request.post(api + '/items', { headers, data: { sku: 'RICE', name: 'Synthetic rice', kind: 'product',
    unitPriceMinor: 1000, unitLabel: 'kg', barcode: '0078900012345' } })).status()).toBe(201)

  // Off by default: the menu does not have it until a manager activates the feature.
  await expect(page.getByRole('link', { name: 'Estoque', exact: true })).toHaveCount(0)
  await page.goto(url('modules'))
  await page.locator('[data-module-id="librefinance_stock"]').getByRole('button', { name: 'Ativar' }).click()
  await expect(page.locator('[data-module-id="librefinance_stock"]').getByRole('button', { name: 'Desativar' })).toBeVisible()

  await page.goto(url('stock'))
  const view = page.getByTestId('stock-view')
  await expect(view).toContainText('Nenhum produto controla estoque ainda')
  await page.getByTestId('stock-choose').click()
  const dialog = page.getByTestId('stock-dialog')
  await dialog.getByRole('searchbox').fill('0078900012345')
  await dialog.getByRole('button', { name: 'Controlar Synthetic rice' }).click()
  await dialog.locator('#lf-stock-decimals').click()
  await page.getByRole('option', { name: '3', exact: true }).click()
  await dialog.locator('#lf-stock-minimum').fill('2,5')
  await dialog.getByRole('button', { name: 'Salvar' }).click()
  const row = page.locator('[data-stock-sku="RICE"]')
  await expect(row).toContainText('Abaixo do mínimo')

  await row.getByRole('button', { name: 'Entrada de estoque: Synthetic rice' }).click()
  await dialog.locator('#lf-stock-quantity').fill('10,25')
  await expect(dialog).toContainText('Não cria lançamento contábil')
  await shot('stock-movement')
  await dialog.getByRole('button', { name: 'Registrar', exact: true }).click()
  await expect(row).toContainText('10,25 kg')
  await row.getByRole('button', { name: 'Saída de estoque: Synthetic rice' }).click()
  await dialog.locator('#lf-stock-quantity').fill('20')
  await dialog.getByRole('button', { name: 'Registrar', exact: true }).click()
  await expect(dialog.getByRole('alert')).toContainText('Não há estoque suficiente')
  await dialog.locator('#lf-stock-quantity').fill('1')
  await dialog.getByRole('button', { name: 'Registrar', exact: true }).click()
  await expect(row).toContainText('9,25 kg')
  await shot('stock-list')

  await row.getByRole('button', { name: 'Histórico de Synthetic rice' }).click()
  await dialog.getByTestId('stock-history').getByRole('button', { name: 'Corrigir' }).first().click()
  await dialog.locator('#lf-stock-note').fill('Digitado por engano')
  await dialog.getByRole('button', { name: 'Corrigir', exact: true }).click()
  await expect(row).toContainText('10,25 kg')
  await row.getByRole('button', { name: 'Histórico de Synthetic rice' }).click()
  await expect(dialog.getByTestId('stock-history').locator('li')).toHaveCount(3)
  await expect(dialog.getByTestId('stock-history')).toContainText('Corrigida')
  await shot('stock-history')
  expect((await (await page.request.get(api + '/journals', { headers })).json()).journals).toHaveLength(0)
})
