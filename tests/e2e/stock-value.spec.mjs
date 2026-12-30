// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace } from './helpers.mjs'

test('the stock value is turned on with its accounts, follows each movement and shows the margin', async ({ page }) => {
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
  await send('PUT', '/modules/librefinance_stock', { enabled: true })
  for (const [code, name, accountClass] of [['9101', 'Synthetic stock', 'asset'], ['9102', 'Synthetic purchases', 'expense'],
    ['9103', 'Synthetic cost', 'expense'], ['9104', 'Synthetic losses', 'expense'], ['9105', 'Synthetic opening', 'equity']]) {
    await send('POST', '/accounts', { code, name, class: accountClass })
  }
  const item = await send('POST', '/items', { sku: 'CUP', name: 'Synthetic cup', kind: 'product', unitPriceMinor: 2000 })
  await send('PUT', '/stock/items/' + item.id, { decimals: 0 })
  const shot = name => page.screenshot({ path: 'test-results/' + name + '.png', animations: 'disabled' })
  await page.goto('/index.php/apps/librefinance/?spaceId=' + id + '&forceLanguage=pt_BR&view=stock')
  await page.getByTestId('stock-value-open').click()
  const panel = page.getByTestId('stock-value')
  await expect(panel).toContainText('O valor do estoque está desligado')
  for (const [field, name] of [['inventoryAccountId', 'Synthetic stock'], ['purchasesAccountId', 'Synthetic purchases'], ['costAccountId', 'Synthetic cost'],
    ['adjustmentsAccountId', 'Synthetic losses'], ['openingAccountId', 'Synthetic opening']]) {
    await panel.locator('#lf-stock-' + field).click()
    await page.getByRole('option').filter({ hasText: name }).click()
  }
  await shot('stock-value-setup')
  await panel.getByRole('button', { name: 'Ligar o valor do estoque' }).click()
  await expect(panel.getByTestId('stock-value-total')).toBeVisible()

  await page.getByTestId('stock-products-open').click()
  const row = page.locator('[data-stock-sku="CUP"]')
  const dialog = page.getByTestId('stock-dialog')
  await row.getByRole('button', { name: 'Entrada de estoque: Synthetic cup' }).click()
  await dialog.locator('#lf-stock-kind').click()
  await page.getByRole('option', { name: 'Entrada de estoque', exact: true }).click()
  await dialog.locator('#lf-stock-quantity').fill('10')
  await expect(dialog.getByRole('button', { name: 'Registrar', exact: true })).toBeDisabled()
  await dialog.locator('#lf-stock-cost').fill('100,00')
  await dialog.locator('#lf-stock-extra-cost').fill('15,00')
  await shot('stock-value-purchase')
  await dialog.getByRole('button', { name: 'Registrar', exact: true }).click()
  await expect(row).toContainText('10')
  await row.getByRole('button', { name: 'Saída de estoque: Synthetic cup' }).click()
  await dialog.locator('#lf-stock-quantity').fill('4')
  await dialog.locator('#lf-stock-sale').fill('80,00')
  await dialog.getByRole('button', { name: 'Registrar', exact: true }).click()
  await expect(row).toContainText('6')

  await page.getByTestId('stock-value-open').click()
  await expect(panel.getByTestId('stock-value-total')).toContainText('69,00')
  await expect(panel.getByTestId('stock-margins')).toContainText('34,00')
  await shot('stock-value-report')
  expect((await send('GET', '/journals')).journals).toHaveLength(2)
})
