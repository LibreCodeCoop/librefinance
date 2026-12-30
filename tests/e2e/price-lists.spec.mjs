// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace, goToView } from './helpers.mjs'

test('creates a price list and uses its price in an invoice', async ({ page }) => {
  test.setTimeout(180_000)
  await login(page)
  await makeSpace(page, 'organization')
  const api = '/index.php/apps/librefinance/api/spaces/' + new URL(page.url()).searchParams.get('spaceId')
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const item = await page.request.post(api + '/items', { headers, data: { sku: 'CAD-1', name: 'Cadeira', kind: 'product', unitPriceMinor: 10000, description: null } })
  expect(item.status()).toBe(201)

  await page.reload()
  await goToView(page, 'Produtos e serviços')
  await page.getByTestId('price-lists-open').click()
  const dialog = page.getByTestId('price-lists')
  await dialog.getByRole('button', { name: 'Nova lista de preços' }).click()
  const form = page.getByTestId('price-list-form')
  await form.getByLabel('Nome').fill('Atacado')
  await form.locator('#lf-price-item-0').click()
  await page.getByRole('option').filter({ hasText: 'Cadeira' }).first().click()
  await form.getByLabel('A partir da quantidade').fill('10')
  await form.getByLabel('Preço ou desconto').fill('12,5')
  await page.screenshot({ path: 'test-results/price-list-form.png' })
  await form.getByRole('button', { name: 'Salvar lista de preços' }).click()
  await expect(dialog).toContainText('Atacado')
  await dialog.getByLabel('Operador (%)').fill('5')
  await dialog.getByRole('button', { name: 'Salvar limites' }).click()
  await expect(dialog.getByRole('status')).toContainText('Limites salvos')
  await page.screenshot({ path: 'test-results/price-lists.png' })
  await page.keyboard.press('Escape')

  await goToView(page, 'Faturas')
  await page.getByRole('button', { name: 'Nova fatura' }).first().click()
  await page.getByRole('button', { name: /Venda Vou cobrar/ }).click()
  const picker = page.getByTestId('item-price')
  await picker.locator('#lf-invoice-price-item').click()
  await page.getByRole('option').filter({ hasText: 'Cadeira' }).first().click()
  await expect(picker).toContainText('Preço do catálogo')
  await picker.getByLabel('Quantidade do item').fill('10')
  await expect(picker).toContainText('Definido pela lista Atacado')
  await expect(picker).toContainText('87,50')
  await page.screenshot({ path: 'test-results/item-price.png' })
  await picker.getByRole('button', { name: 'Adicionar item' }).click()
  await expect(page.getByLabel('Descrição da linha 1')).toHaveValue('Cadeira')
  await expect(page.getByTestId('invoice-line-amount').first()).toContainText('875,00')
})
