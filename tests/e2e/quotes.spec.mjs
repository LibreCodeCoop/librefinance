// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace, goToView } from './helpers.mjs'

test('sends a quote, the customer accepts it and it becomes a draft invoice', async ({ page, browser }) => {
  test.setTimeout(180_000)
  await login(page)
  await makeSpace(page, 'organization')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const response = await page.request.post(api + '/contacts', { headers, data: { name: 'Cliente do orçamento', kind: 'customer' } })
  expect(response.status()).toBe(201)

  await page.reload()
  await goToView(page, 'Orçamentos')
  await page.getByRole('button', { name: 'Novo orçamento' }).click()
  const form = page.getByTestId('quote-form')
  await form.locator('#lf-quote-contact').click()
  await page.getByRole('option').filter({ hasText: 'Cliente do orçamento' }).first().click()
  await form.getByLabel('Descrição da linha 1').fill('Consultoria')
  await form.getByLabel('Quantidade').fill('2')
  await form.getByLabel('Preço unitário').fill('1500,50')
  await form.getByLabel('Condições mostradas ao cliente (opcional)').fill('Entrega em 10 dias.')
  await page.screenshot({ path: 'test-results/quote-form.png' })
  await form.getByRole('button', { name: 'Salvar rascunho' }).click()

  const detail = page.getByTestId('quote-detail')
  await expect(detail.getByTestId('quote-total')).toContainText('3.001,00')
  await detail.getByTestId('quote-send').click()
  await expect(detail.getByTestId('quote-state')).toHaveText('Enviado')
  await detail.getByTestId('quote-link').click()
  const url = await detail.getByLabel('Mostrado só agora').inputValue()
  await page.screenshot({ path: 'test-results/quote-detail.png' })

  // The customer has no account.
  const context = await browser.newContext({ locale: 'pt-BR' })
  const customer = await context.newPage()
  await customer.goto(url)
  await expect(customer.getByRole('heading', { name: /Orçamento ORC-0001, versão 1/ })).toBeVisible()
  await expect(customer.locator('.lf-quote__total')).toContainText('BRL 3.001,00')
  await customer.screenshot({ path: 'test-results/quote-public.png', fullPage: true })
  await customer.getByLabel('Seu nome').fill('Ana')
  const accept = customer.getByRole('button', { name: 'Aceitar' })
  await accept.scrollIntoViewIfNeeded()
  await expect(accept).toBeInViewport({ ratio: 1 })
  const [card, button] = [await customer.locator('.lf-quote').boundingBox(), await accept.boundingBox()]
  expect(button.y + button.height).toBeLessThanOrEqual(card.y + card.height)
  await customer.screenshot({ path: 'test-results/quote-public-answer.png' })
  await customer.getByRole('button', { name: 'Aceitar' }).click()
  await expect(customer.getByRole('status')).toContainText('Orçamento aceito')
  await context.close()

  await page.reload()
  await goToView(page, 'Orçamentos')
  await page.getByRole('button', { name: 'ORC-0001' }).click()
  await expect(detail).toContainText('pelo link privado')
  await detail.getByTestId('quote-convert').click()
  await detail.getByLabel('Número da fatura').fill('VENDA-ORC-1')
  await detail.getByRole('button', { name: 'Criar rascunho de fatura' }).click()
  await expect(detail.getByRole('status')).toContainText('Rascunho de fatura criado')
  await expect(detail.getByTestId('quote-convert')).toHaveCount(0)
})
