// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { test, expect } from '@playwright/test'
import { login, makeSpace, goToView } from './helpers.mjs'

test('commissions: rule, sales behind the amount and monthly closing', async ({ page }) => {
  test.setTimeout(150_000)
  await login(page)
  await makeSpace(page, 'organization')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const send = async (method, path, data, status = 201) => {
    const response = await page.request.fetch(api + path, { method, headers, data })
    expect(response.status(), path).toBe(status)
    return response.json()
  }
  const { id: fieldId } = await send('POST', '/custom-fields/invoice', { key: 'seller', label: 'Vendedor', type: 'select', options: ['Ana', 'Bia'] })
  const { id: contactId } = await send('POST', '/contacts', { name: 'Ana Sintética', kind: 'both' })
  await send('PUT', '/commission-plan', { fieldId }, 200)
  await send('PUT', '/commission-plan/people', { value: '"Ana"', contactId }, 200)
  const now = new Date()
  const last = new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth() - 1, 1))
  const month = last.toISOString().slice(0, 7)

  await page.reload()
  await goToView(page, 'Relatórios')
  await page.getByRole('button', { name: /Comissões/ }).click()
  const view = page.getByTestId('commissions')
  await expect(view).toContainText('Nenhuma regra de comissão ainda')
  await view.getByRole('button', { name: 'Regras e vendedores' }).click()
  const dialog = page.getByRole('dialog', { name: 'Regras e vendedores' })
  await dialog.getByLabel('Percentual').fill('2,5')
  await dialog.locator('#lf-commission-basis').click()
  await page.getByRole('option').filter({ hasText: 'do valor faturado' }).click()
  await dialog.locator('#lf-commission-starts').click()
  await page.getByRole('option').nth(1).click()
  await dialog.getByRole('button', { name: 'Adicionar regra' }).click()
  await expect(dialog.getByTestId('commission-rules')).toContainText('2,50% do valor faturado')
  await page.screenshot({ path: 'test-results/commission-rules.png' })
  await dialog.getByRole('button', { name: 'Fechar', exact: true }).last().click()

  const { id } = await send('POST', '/invoices', { number: 'C-1', kind: 'invoice', contactId, issueOn: month + '-10', dueOn: '2099-01-31', country: 'BR',
    customFields: { [fieldId]: 'Ana' }, lines: [{ description: 'Serviço', quantity: 1, unitPriceMinor: 200000, taxRuleId: null }] })
  await send('POST', '/invoices/' + id + '/issue', {}, 200)
  await view.locator('#lf-commission-month').click()
  await page.getByRole('option').nth(1).click()
  const row = view.getByRole('row').filter({ hasText: 'Ana Sintética' })
  await expect(row).toContainText('50,00')
  await row.getByRole('link', { name: 'Ana' }).click()
  await expect(view.getByTestId('commission-lines')).toContainText('2.000,00')
  await row.getByRole('button', { name: 'Fechar mês' }).click()
  await page.getByRole('dialog', { name: 'Fechar mês' }).getByRole('button', { name: 'Fechar mês' }).click()
  await expect(row).toContainText('Encerrado')
  await page.screenshot({ path: 'test-results/commission-closed.png', fullPage: true })
})
