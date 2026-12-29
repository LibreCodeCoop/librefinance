// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { goToView, login, makeSpace, openRowAction } from './helpers.mjs'

test('member capital is a category of an equity account and its receipt posts there', async ({ page }) => {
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
  await goToView(page, 'Categorias')
  await page.getByRole('button', { name: 'Nova categoria' }).click()
  const dialog = page.getByRole('dialog', { name: 'Cadastrar categoria' })
  await dialog.getByRole('textbox', { name: 'Nome da categoria' }).fill('Capital social')
  await dialog.locator('#lf-category-kind').click()
  await page.getByRole('option').filter({ hasText: 'Receita' }).click()
  await dialog.locator('#lf-category-account').click()
  // The opposite result class and bank accounts are never offered.
  await expect(page.getByRole('option').filter({ hasText: 'Receitas' })).toBeVisible()
  await expect(page.getByRole('option').filter({ hasText: /Despesas|Caixa/ })).toHaveCount(0)
  await page.getByRole('option').filter({ hasText: 'Patrimônio líquido (Patrimônio)' }).click()
  await dialog.getByRole('button', { name: 'Salvar categoria' }).click()
  await expect(page.getByRole('row', { name: /Capital social/ })).toContainText('Patrimônio líquido')

  const { accounts } = await call('get', '/accounts')
  const equity = accounts.find(account => account.code === '3000').id
  const { categories } = await call('get', '/categories')
  const capital = categories.find(category => category.name === 'Capital social')
  expect(capital.effective_account_id).toBe(equity)
  const contact = await call('post', '/contacts', { name: 'Synthetic member', kind: 'customer' })
  const number = 'CAP-' + Date.now()
  const invoice = await call('post', '/invoices', { number, kind: 'invoice', contactId: contact.id,
    issueOn: '2026-12-01', dueOn: '2026-12-20', country: 'BR',
    lines: [{ description: 'Synthetic quota', quantity: 1, unitPriceMinor: 10000, taxRuleId: null }] })
  await call('post', '/invoices/' + invoice.id + '/issue', {})
  const issued = await call('get', '/invoices/' + invoice.id)
  await call('put', '/invoices/' + invoice.id + '/category',
    { categoryId: capital.id, expectedVersion: issued.invoice.version })

  await page.goto('/index.php/apps/librefinance/?forceLanguage=pt_BR&spaceId=' + id + '&view=documents')
  await openRowAction(page.getByRole('row', { name: new RegExp(number) }), 'Ver detalhes')
  await page.getByRole('dialog', { name: 'Detalhes da fatura' })
    .getByRole('button', { name: 'Registrar recebimento', exact: true }).click()
  const payment = page.getByRole('dialog', { name: 'Registrar recebimento' })
  const paid = page.waitForRequest(request => request.method() === 'POST' && /\/cash-payments$/.test(request.url()))
  await payment.getByRole('button', { name: 'Registrar recebimento', exact: true }).click()
  // Two accounts are possible; the one of the invoice's category is already chosen.
  expect((await paid).postDataJSON().counterAccountId).toBe(equity)
  await expect.poll(async () => (await call('get', '/accounts')).accounts
    .find(account => account.id === equity).balance_minor).toBe(-10000)
})
