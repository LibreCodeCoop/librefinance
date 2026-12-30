// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace, goToView } from './helpers.mjs'

test('creates an order, delivers a part of it and invoices another', async ({ page }) => {
  test.setTimeout(180_000)
  await login(page)
  await makeSpace(page, 'organization')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const response = await page.request.post('/index.php/apps/librefinance/api/spaces/' + spaceId + '/contacts', { headers, data: { name: 'Cliente do pedido', kind: 'customer' } })
  expect(response.status()).toBe(201)

  await page.reload()
  await goToView(page, 'Pedidos')
  await page.getByRole('button', { name: 'Novo pedido' }).click()
  const form = page.getByTestId('order-form')
  await form.locator('#lf-order-contact').click()
  await page.getByRole('option').filter({ hasText: 'Cliente do pedido' }).first().click()
  await form.getByLabel('Descrição da linha 1').fill('Cadeira')
  await form.getByLabel('Quantidade').fill('3')
  await form.getByLabel('Preço unitário').fill('100,00')
  await form.getByRole('button', { name: 'Salvar pedido' }).click()

  const detail = page.getByTestId('order-detail')
  await detail.getByTestId('order-deliver').click()
  await detail.getByLabel('Cadeira: quantidade, faltam 3').fill('2')
  await detail.getByRole('button', { name: 'Confirmar' }).click()
  await expect(detail).toContainText('2 × Cadeira')

  await detail.getByTestId('order-invoice').click()
  await detail.getByLabel('Cadeira: quantidade, faltam 3').fill('4')
  await expect(detail.getByLabel('Motivo para faturar mais do que o pedido')).toBeVisible()
  await page.screenshot({ path: 'test-results/order-invoice.png' })
  await detail.getByLabel('Cadeira: quantidade, faltam 3').fill('1')
  await detail.getByLabel('Número da fatura').fill('PEDIDO-1')
  await detail.getByRole('button', { name: 'Criar rascunho de fatura' }).click()
  await expect(detail.getByRole('status')).toContainText('Rascunho de fatura criado')
  await expect(detail.getByTestId('order-lines')).toContainText(/Cadeira\s*3\s*2\s*1/)
  await page.screenshot({ path: 'test-results/order-detail.png' })
})
