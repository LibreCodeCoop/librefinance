// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace, goToView } from './helpers.mjs'

test('a sale above the credit limit needs an approval', async ({ page }) => {
  test.setTimeout(180_000)
  await login(page)
  await makeSpace(page, 'organization')
  const api = '/index.php/apps/librefinance/api/spaces/' + new URL(page.url()).searchParams.get('spaceId')
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const contact = await (await page.request.post(api + '/contacts', { headers, data: { name: 'Cliente a prazo', kind: 'customer' } })).json()

  await page.reload()
  await goToView(page, 'Clientes e fornecedores')
  await page.getByRole('button', { name: 'Editar Cliente a prazo' }).click()
  const credit = page.getByTestId('customer-credit')
  await credit.getByLabel('Limite de crédito (vazio para nenhum)').fill('100,00')
  await credit.getByRole('button', { name: 'Salvar limite de crédito' }).click()
  await expect(credit.getByRole('status')).toContainText('Limite de crédito salvo')
  await credit.scrollIntoViewIfNeeded()
  await page.screenshot({ path: 'test-results/credit-limit.png' })
  const draft = await page.request.post(api + '/invoices', { headers, data: { number: 'PRAZO-1', kind: 'invoice', contactId: contact.id, issueOn: '2026-12-01', dueOn: '2099-01-01',
    country: 'BR', lines: [{ description: 'Venda', quantity: 1, unitPriceMinor: 15000, taxRuleId: null }] } })
  expect(draft.status()).toBe(201)

  await page.reload()
  await goToView(page, 'Faturas')
  await page.getByRole('link', { name: 'PRAZO-1' }).click()
  await expect(credit.getByTestId('credit-exceeded')).toContainText('Acima do limite de crédito')
  await credit.getByLabel('Motivo da exceção').fill('Pagamento combinado')
  await credit.scrollIntoViewIfNeeded()
  await page.screenshot({ path: 'test-results/credit-approval.png' })
  await credit.getByRole('button', { name: 'Aprovar exceção' }).click()
  await expect(credit.getByRole('status')).toContainText('Exceção registrada')
  await expect(credit).toContainText('Pagamento combinado')
})
