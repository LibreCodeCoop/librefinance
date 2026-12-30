// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace, openRowAction } from './helpers.mjs'

test('a paid sale is credited, and the credit settles another sale and is refunded', async ({ page }) => {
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
  const tag = String(Date.now())
  const accounts = (await call('get', '/accounts')).accounts
  const revenue = accounts.find(account => account.class === 'revenue').id
  const bank = accounts.find(account => account.is_bank).id
  const category = await call('post', '/categories', { name: 'Serviços', code: 'SERV', kind: 'income', accountId: revenue })
  const contact = await call('post', '/contacts', { name: 'Synthetic customer', kind: 'customer' })
  const sale = async (suffix, unitPriceMinor) => {
    const number = 'CRN-' + suffix + '-' + tag
    const invoice = await call('post', '/invoices', { number, kind: 'invoice', contactId: contact.id,
      issueOn: '2026-12-01', dueOn: '2026-12-20', country: 'BR',
      lines: [{ description: 'Synthetic service', quantity: 1, unitPriceMinor, taxRuleId: null }] })
    await call('put', '/invoices/' + invoice.id + '/category', { categoryId: category.id, expectedVersion: 0 })
    await call('post', '/invoices/' + invoice.id + '/issue', {})
    return { id: invoice.id, number }
  }
  const paid = await sale('A', 10000)
  const open = await sale('B', 3000)
  await call('post', '/invoices/' + paid.id + '/cash-payments', { bankAccountId: bank, counterAccountId: revenue,
    amountMinor: 10000, paidOn: '2026-12-02', operationKey: 'e2e-credit-' + tag })

  await page.goto('/index.php/apps/librefinance/?forceLanguage=pt_BR&spaceId=' + id + '&view=documents')
  await openRowAction(page.getByRole('row', { name: new RegExp(paid.number) }), 'Ver detalhes')
  const section = page.getByTestId('invoice-credits')
  const form = page.getByTestId('invoice-credit-form')
  await section.getByTestId('invoice-credit-new').click()
  await form.getByLabel('Valor').fill('50,00')
  await form.getByLabel('Motivo').fill('Devolução parcial')
  if (process.env.LF_E2E_SHOTS) {
    await form.scrollIntoViewIfNeeded()
    await page.screenshot({ path: process.env.LF_E2E_SHOTS + '/credit-form.png' })
  }
  await form.getByTestId('invoice-credit-confirm').click()
  await expect(section.getByTestId('invoice-credit-available')).toContainText('50,00')

  await section.getByTestId('invoice-credit-apply').click()
  await form.locator('#lf-credit-target').click()
  await page.getByRole('option').filter({ hasText: open.number }).click()
  await expect(form.getByLabel('Valor')).toHaveValue(/30,00/)
  await form.getByTestId('invoice-credit-confirm').click()
  await expect(section.getByTestId('invoice-credit-available')).toContainText('20,00')
  await expect(section.getByTestId('invoice-credit-use')).toContainText(open.number)
  expect((await call('get', '/invoices/' + open.id)).invoice).toMatchObject({ status: 'paid', remaining_minor: 0 })

  await section.getByTestId('invoice-credit-refund').click()
  await form.getByTestId('invoice-credit-confirm').click()
  await expect(section.getByTestId('invoice-credit-available')).toHaveCount(0)
  await expect(section.getByTestId('invoice-credit-use')).toHaveCount(2)
  if (process.env.LF_E2E_SHOTS) {
    await section.scrollIntoViewIfNeeded()
    await page.screenshot({ path: process.env.LF_E2E_SHOTS + '/credit-used.png' })
  }
  await section.getByTestId('invoice-credit-undo').last().click()
  await form.getByLabel('Motivo').fill('Reembolso não aconteceu')
  await form.getByTestId('invoice-credit-confirm').click()
  await expect(section.getByTestId('invoice-credit-available')).toContainText('20,00')
  await expect(section).toContainText('Desfeito: Reembolso não aconteceu')
})
