// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace } from './helpers.mjs'

test('a purchase over the approved budget is announced before it is confirmed, and can be confirmed', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'organization')
  const id = new URL(page.url()).searchParams.get('spaceId')
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const call = async (method, path, data) => {
    const response = await page.request.fetch('/index.php/apps/librefinance/api/spaces/' + id + path, { method, headers, ...(data ? { data } : {}) })
    expect(response.ok(), method + ' ' + path).toBe(true)
    return response.json()
  }
  const year = new Date().getFullYear() + 1
  const expense = (await call('GET', '/accounts')).accounts.find(account => account.class === 'expense').id
  const categoryId = (await call('POST', '/categories', { name: 'Materiais', code: 'MAT', kind: 'expense', accountId: expense })).id
  const budget = await call('POST', '/budgets', { firstMonth: year + '-01', label: 'Plano' })
  const planned = await call('PUT', '/budgets/' + budget.id, { expectedRevision: budget.revision, label: 'Plano', warnPercent: 80,
    lines: [{ categoryId, month: year + '-03', amountMinor: 10000 }] })
  await call('POST', '/budgets/' + budget.id + '/approve', { expectedRevision: planned.revision })
  const contactId = (await call('POST', '/contacts', { name: 'Fornecedor de teste', kind: 'vendor' })).id
  const purchase = async (number, amount) => {
    const bill = await call('POST', '/invoices', { number, kind: 'bill', contactId, issueOn: '2026-01-02', dueOn: year + '-03-10', country: 'BR',
      lines: [{ description: 'Synthetic', quantity: 1, unitPriceMinor: amount }] })
    await call('PUT', '/invoices/' + bill.id + '/category', { categoryId, expectedVersion: 0 })
  }
  await purchase('C-1', 4000)
  await purchase('C-2', 12500)

  await page.goto('/index.php/apps/librefinance/?forceLanguage=pt_BR&spaceId=' + id + '&view=documents')
  const note = page.getByTestId('invoice-budget')
  await page.getByRole('link', { name: 'C-1', exact: true }).click()
  await expect(note).toContainText(/sobram R\$\s60,00 do orçamento da categoria em 03\/\d{4} \(Plano\)/)
  await page.keyboard.press('Escape')
  await page.getByRole('link', { name: 'C-2', exact: true }).click()
  await expect(note).toContainText(/passa R\$\s25,00 do orçamento/)
  await note.scrollIntoViewIfNeeded()
  await page.screenshot({ path: 'test-results/budget-warning.png', animations: 'disabled' })
  await page.getByRole('button', { name: 'Confirmar compra' }).click()
  await expect(note).toHaveCount(0)
  const { invoices } = await call('GET', '/invoices')
  expect(invoices.find(invoice => invoice.number === 'C-2').status).toBe('issued')
})
