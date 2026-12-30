// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace } from './helpers.mjs'

test('an invoice in dollars is created, confirmed and partly received with a gain', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'organization')
  const id = new URL(page.url()).searchParams.get('spaceId')
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const app = '/index.php/apps/librefinance/api/spaces/' + id
  const call = async (method, path, data) => {
    const response = await page.request[method](app + path, { headers, ...(data ? { data } : {}) })
    expect(response.ok(), await response.text()).toBe(true)
    return response.json()
  }
  const account = async (code, name, kind) => (await call('post', '/accounts', { code, name, class: kind })).id
  await call('put', '/foreign-invoice-settings', { gainAccountId: await account('4800', 'Ganhos de câmbio', 'revenue'),
    lossAccountId: await account('5800', 'Perdas de câmbio', 'expense'), feeAccountId: await account('5810', 'Tarifas', 'expense'), expectedVersion: 0 })
  const { accounts } = await call('get', '/accounts')
  const category = await call('post', '/categories', { name: 'Exportação', code: 'EXP', kind: 'income', accountId: accounts.find(item => item.code === '4000').id })
  await call('post', '/contacts', { name: 'Cliente no exterior', kind: 'customer' })

  await page.goto('/index.php/apps/librefinance/?forceLanguage=pt_BR&spaceId=' + id + '&view=documents')
  await page.getByRole('button', { name: 'Nova fatura' }).first().click()
  await page.getByTestId('foreign-new').click()
  const form = page.getByTestId('foreign-invoice-form')
  await form.getByRole('textbox', { name: 'Número' }).fill('EXP-001')
  await form.locator('#lf-foreign-contact').click()
  await page.getByRole('option').filter({ hasText: 'Cliente no exterior' }).first().click()
  await form.getByTestId('foreign-rate-add').click()
  const rate = form.getByTestId('foreign-rate-form')
  await rate.getByRole('textbox', { name: 'Taxa de câmbio', exact: true }).fill('5,25')
  await rate.getByRole('textbox', { name: 'Fonte, como PTAX-venda' }).fill('teste')
  await rate.getByTestId('foreign-rate-save').click()
  await expect(rate).toHaveCount(0)
  await form.getByRole('textbox', { name: 'Descrição' }).fill('Consultoria')
  await form.getByRole('textbox', { name: 'Quantidade' }).fill('10')
  await form.getByRole('textbox', { name: 'Preço unitário em USD' }).fill('100,00')
  await expect(form.getByTestId('foreign-total')).toContainText('5.250,00')
  await page.screenshot({ path: test.info().outputPath('foreign-form.png') })
  await form.getByTestId('foreign-save').click()

  const panel = page.getByTestId('foreign-invoice')
  await expect(panel).toContainText('5.25')
  const { invoices } = await call('get', '/invoices')
  await call('put', '/invoices/' + invoices[0].id + '/category', { categoryId: category.id, expectedVersion: invoices[0].version })
  await call('post', '/invoices/' + invoices[0].id + '/issue', {})
  await page.reload()
  await expect(page.getByTestId('invoice-foreign-total').first()).toContainText('1.000,00')
  await page.getByRole('link', { name: 'EXP-001' }).first().click()
  await panel.getByTestId('foreign-pay').click()
  await panel.getByRole('textbox', { name: 'Quanto da fatura foi pago, em USD' }).fill('400,00')
  await panel.getByRole('textbox', { name: 'Recebido na conta bancária, em reais' }).fill('2140,00')
  await panel.getByRole('textbox', { name: 'Tarifas bancárias já descontadas, em reais' }).fill('10,00')
  await expect(panel.getByTestId('foreign-outcome')).toContainText('ganho de câmbio')
  await page.screenshot({ path: test.info().outputPath('foreign-payment.png') })
  await panel.getByTestId('foreign-pay-confirm').click()
  await expect(panel.getByTestId('foreign-payment')).toHaveCount(1)
  await expect(panel.getByTestId('foreign-open')).toContainText('600,00')
  await page.screenshot({ path: test.info().outputPath('foreign-detail.png') })
  expect(await call('get', '/foreign-invoices/' + invoices[0].id)).toMatchObject({ openMinor: 60000, bookPaidMinor: 210000 })
})
