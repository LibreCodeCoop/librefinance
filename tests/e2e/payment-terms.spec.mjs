// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace, goToView } from './helpers.mjs'

test('defines a payment term, applies it to a draft and waives late charges', async ({ page }) => {
  test.setTimeout(180_000)
  await login(page)
  await makeSpace(page, 'organization')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const post = async (path, data) => {
    const response = await page.request.post(api + path, { headers, data })
    expect(response.status(), path).toBeLessThan(300)
    return response.json()
  }
  const contact = await post('/contacts', { name: 'Cliente a prazo', kind: 'customer' })
  await post('/invoices', { number: 'TERM-E2E-1', kind: 'invoice', contactId: contact.id, issueOn: '2026-01-05', dueOn: '2026-01-05',
    country: 'BR', lines: [{ description: 'Serviço', quantity: 1, unitPriceMinor: 10001 }] })

  await page.reload()
  await goToView(page, 'Formas de pagamento')
  const settings = page.getByTestId('payment-terms')
  await settings.getByRole('button', { name: 'Nova condição de pagamento' }).click()
  const form = page.getByTestId('payment-term-form')
  await form.getByLabel('Nome').fill('30/60/90 com multa')
  await form.getByRole('button', { name: 'Adicionar parcela' }).click()
  await form.getByRole('button', { name: 'Adicionar parcela' }).click()
  await expect(form.getByLabel('Parte (%), parcela 3')).toHaveValue('33,34')
  await form.getByText('Encargos por atraso').click()
  await form.getByRole('button', { name: 'Salvar' }).click()
  await expect(form.getByRole('alert')).toContainText('Confira a condição')
  await form.getByLabel('Multa (%)').fill('2')
  await form.screenshot({ path: 'test-results/payment-term-form.png' })
  await form.getByRole('button', { name: 'Salvar' }).click()
  await expect(settings).toContainText('33,33% em 30 dias · 33,33% em 60 dias · 33,34% em 90 dias')
  await settings.screenshot({ path: 'test-results/payment-terms.png' })

  await goToView(page, 'Faturas')
  await page.getByRole('link', { name: 'TERM-E2E-1' }).click()
  const panel = page.getByTestId('invoice-terms')
  await panel.locator('#lf-invoice-term').click()
  await page.getByRole('option', { name: '30/60/90 com multa' }).click()
  await panel.getByTestId('invoice-term-apply').click()
  await expect(panel.getByRole('listitem')).toHaveCount(3)
  await expect(panel).toContainText('33,35')
  await page.getByRole('button', { name: 'Confirmar venda' }).click()
  await expect(panel).toContainText('Nada foi cobrado ainda')
  await panel.scrollIntoViewIfNeeded()
  await page.screenshot({ path: 'test-results/invoice-terms.png' })
  await expect(panel.getByTestId('late-waive')).toBeDisabled()
  await panel.getByLabel('Motivo (obrigatório para dispensar)').fill('Combinado com o cliente')
  await panel.getByTestId('late-waive').click()
  await expect(panel).toContainText('Encargos dispensados')
})
