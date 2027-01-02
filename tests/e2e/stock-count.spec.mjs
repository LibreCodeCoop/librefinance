// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace } from './helpers.mjs'

test('a blind count is typed by barcode, continued later and changes stock only when approved', async ({ page }) => {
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
  for (const [sku, name, barcode] of [['CUP', 'Synthetic cup', '0078900012345'], ['PEN', 'Synthetic pen', '0078900012352']]) {
    const item = await send('POST', '/items', { sku, name, kind: 'product', unitPriceMinor: 1000, barcode })
    await send('PUT', '/stock/items/' + item.id, { decimals: 0 })
    await send('POST', '/stock/items/' + item.id + '/movements', { kind: 'opening', quantity: '10', date: '2026-01-02', reason: 'opening', requestKey: 'e2e:open:' + sku })
  }
  const stock = '/index.php/apps/librefinance/?spaceId=' + id + '&forceLanguage=pt_BR&view=stock'
  const shot = name => page.screenshot({ path: 'test-results/' + name + '.png', animations: 'disabled' })
  await page.goto(stock)
  await page.getByTestId('stock-counts-open').click()
  const panel = page.getByTestId('stock-counts')
  await panel.getByTestId('stock-count-new').click()
  await page.locator('#lf-count-name').fill('Prateleira A')
  await page.getByText('Contar todos os produtos', { exact: true }).click()
  await page.getByText('Esconder o saldo registrado durante a contagem', { exact: true }).click()
  await page.getByRole('button', { name: 'Iniciar a contagem', exact: true }).click()
  await expect(panel).toContainText('Contagem cega')

  await page.locator('#lf-count-code').fill('0078900012345')
  await page.keyboard.press('Enter')
  await page.locator('#lf-count-quantity').fill('8')
  await page.keyboard.press('Enter')
  const row = panel.locator('[data-count-sku="CUP"]')
  await expect(row).toContainText('8')
  await expect(row).not.toContainText('10')
  await shot('stock-count-blind')

  await page.goto(stock)
  await page.getByTestId('stock-counts-open').click()
  await panel.getByRole('button', { name: 'Abrir a contagem Prateleira A' }).click()
  await panel.getByTestId('stock-count-finish').click()
  await expect(row).toContainText('-2')
  await expect(panel).toContainText('1 produto não contado')
  await shot('stock-count-review')
  await panel.getByTestId('stock-count-approve').click()
  await page.locator('#lf-count-reason').fill('Quebra')
  const confirm = page.getByRole('dialog').getByRole('button', { name: 'Aprovar', exact: true })
  await expect(confirm).toBeDisabled()
  await page.getByText('Sei que 1 produto não foi contado', { exact: false }).click()
  await shot('stock-count-approve')
  await confirm.click()
  await expect(panel).toContainText('Aprovado')
  const balances = Object.fromEntries((await send('GET', '/stock')).products.map(product => [product.sku, product.balance]))
  expect(balances).toEqual({ CUP: '8', PEN: '10' })
})
