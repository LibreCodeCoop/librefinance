// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { readFileSync } from 'node:fs'
import { test, expect } from '@playwright/test'
import { login, makeSpace, goToView } from './helpers.mjs'

test('sales by salesperson: totals, invoices behind them and CSV', async ({ page }) => {
  test.setTimeout(120_000)
  await login(page)
  await makeSpace(page, 'organization')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const post = async (path, data, status = 201) => {
    const response = await page.request.post(api + path, { headers, data })
    expect(response.status(), path).toBe(status)
    return response.json()
  }
  const { id: fieldId } = await post('/custom-fields/invoice', { key: 'seller', label: 'Vendedor', type: 'select', options: ['Ana', 'Bia'] })
  const { id: contactId } = await post('/contacts', { name: 'Cliente sintético', kind: 'both' })
  const day = await page.evaluate(() => new Date().toLocaleDateString('sv-SE', { timeZone: 'America/Sao_Paulo' }))
  for (const [number, seller, unitPriceMinor] of [['V-1', 'Ana', 150000], ['V-2', 'Ana', 25000], ['V-3', 'Bia', 90000], ['V-4', null, 1000]]) {
    const { id } = await post('/invoices', { number, kind: 'invoice', contactId, issueOn: day, dueOn: '2099-01-31', country: 'BR',
      customFields: seller ? { [fieldId]: seller } : {}, lines: [{ description: 'Serviço', quantity: 1, unitPriceMinor, taxRuleId: null }] })
    await post('/invoices/' + id + '/issue', {}, 200)
  }
  await page.reload()
  await goToView(page, 'Relatórios')
  await page.getByRole('button', { name: /Vendas por vendedor/ }).click()
  const report = page.getByTestId('sales-by-field')
  const ana = report.getByRole('row').filter({ hasText: 'Ana' })
  await expect(ana).toContainText('1.750,00')
  await expect(report.getByRole('row').filter({ hasText: 'Sem valor' })).toContainText('10,00')
  await ana.getByRole('link', { name: 'Ana' }).click()
  const invoices = page.getByTestId('sales-by-field-invoices')
  await expect(invoices.getByRole('link', { name: 'V-1' })).toHaveAttribute('href', /search=V-1/)
  await expect(invoices.getByRole('row')).toHaveCount(3)
  await page.screenshot({ path: 'test-results/sales-by-field.png', fullPage: true })
  const [download] = await Promise.all([page.waitForEvent('download'), report.getByRole('button', { name: 'Exportar CSV' }).click()])
  expect(readFileSync(await download.path(), 'utf8').trim().split('\r\n')).toHaveLength(5)
})
