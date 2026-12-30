// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace } from './helpers.mjs'

test('a purchase order is approved, received in part and turned into a draft bill', async ({ page }) => {
  test.setTimeout(240_000)
  await login(page)
  await makeSpace(page, 'organization')
  const id = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + id
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const send = async (method, path, data) => {
    const response = await page.request.fetch(api + path, { method, headers, data })
    expect(response.ok(), path).toBe(true)
    return response.json()
  }
  await send('POST', '/contacts', { name: 'Synthetic supplier', kind: 'vendor' })
  await send('POST', '/items', { sku: 'PAPER', name: 'Synthetic paper', kind: 'product', unitPriceMinor: 4000, purchasePriceMinor: 2500 })
  const shot = name => page.screenshot({ path: 'test-results/' + name + '.png', animations: 'disabled' })
  await page.goto('/index.php/apps/librefinance/?spaceId=' + id + '&forceLanguage=pt_BR&view=purchaseOrders')
  const view = page.getByTestId('purchase-orders')
  const dialog = page.getByTestId('purchase-dialog')
  await expect(view).toContainText('Nenhum pedido de compra')
  await page.getByTestId('purchase-new').click()
  await dialog.locator('#lf-purchase-contact').click()
  await page.getByRole('option').filter({ hasText: 'Synthetic supplier' }).click()
  await dialog.getByRole('searchbox').fill('paper')
  await dialog.getByRole('button', { name: 'Adicionar Synthetic paper' }).click()
  await expect(dialog.locator('#lf-purchase-price-0')).toHaveValue('25,00')
  await dialog.locator('#lf-purchase-quantity-0').fill('10')
  await expect(dialog).toContainText('250,00')
  await shot('purchase-order-form')
  await dialog.getByRole('button', { name: 'Salvar', exact: true }).click()
  await view.getByRole('button', { name: 'Pedir aprovação' }).click()
  await expect(view).toContainText('Aguardando aprovação')
  await view.getByRole('button', { name: 'Aprovar', exact: true }).click()
  await dialog.getByRole('button', { name: 'Aprovar', exact: true }).click()

  await view.getByRole('button', { name: 'Registrar o que chegou' }).click()
  await expect(dialog.locator('#lf-purchase-take-0')).toHaveValue('10')
  await dialog.locator('#lf-purchase-take-0').fill('11')
  await expect(dialog).toContainText('Isto passa do pedido e eu aceito')
  await expect(dialog.getByRole('button', { name: 'Registrar', exact: true })).toBeDisabled()
  await dialog.locator('#lf-purchase-take-0').fill('6')
  await dialog.getByRole('button', { name: 'Registrar', exact: true }).click()
  await expect(view).toContainText('Recebimento registrado')
  await view.getByRole('button', { name: 'Criar rascunho da conta' }).click()
  await expect(dialog.locator('#lf-purchase-take-0')).toHaveValue('6')
  await dialog.locator('#lf-purchase-number').fill('NF-123')
  await shot('purchase-order-bill')
  await dialog.getByRole('button', { name: 'Criar rascunho da conta' }).click()
  await expect(page.getByTestId('purchase-bills')).toContainText('150,00')
  await page.getByTestId('purchase-history').locator('summary').click()
  await expect(page.getByTestId('purchase-history')).toContainText('Pedido aprovado')
  await shot('purchase-order')
  expect((await send('GET', '/journals')).journals).toHaveLength(0)
  expect((await send('GET', '/obligations')).obligations).toHaveLength(0)
})
