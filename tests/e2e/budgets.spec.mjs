// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace } from './helpers.mjs'

test('a budget is planned, approved and compared with what was spent', async ({ page }) => {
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
  const year = new Date().getFullYear()
  const accounts = (await call('get', '/accounts')).accounts
  const expense = accounts.find(account => account.class === 'expense').id
  const bank = accounts.find(account => account.is_bank).id
  const rent = await call('post', '/categories', { name: 'Aluguel', code: 'RENT', kind: 'expense', accountId: expense })
  await call('post', '/journals', { debitId: expense, creditId: bank, amountMinor: 90000, date: year + '-01-10', memo: 'Synthetic rent',
    externalKey: 'e2e-budget-' + Date.now(), categoryId: rent.id })

  await page.goto('/index.php/apps/librefinance/?forceLanguage=pt_BR&spaceId=' + id + '&view=reports')
  await page.getByRole('button', { name: /Orçado e realizado/ }).click()
  const report = page.getByTestId('budget-report')
  await report.getByTestId('budget-new').click()
  await report.getByRole('button', { name: 'Criar rascunho' }).click()
  await report.getByTestId('budget-plan').click()
  const form = report.getByTestId('budget-edit-form')
  await form.locator('#lf-budget-category').click()
  await page.getByRole('option').filter({ hasText: 'Aluguel' }).click()
  await form.getByRole('textbox').first().fill('1000,00')
  await form.getByRole('button', { name: 'Repetir o primeiro mês' }).click()
  await page.screenshot({ path: test.info().outputPath('budget-form.png') })
  await form.getByTestId('budget-save').click()
  const row = report.getByTestId('budget-row').filter({ hasText: 'Aluguel' })
  await expect(row).toContainText('12.000,00')
  await expect(row).toContainText('900,00')
  await report.locator('#lf-budget-month').click()
  await page.getByRole('option').filter({ hasText: /janeiro/i }).click()
  await expect(row).toContainText('Perto do limite')
  await expect(row).toContainText('90%')
  await page.screenshot({ path: test.info().outputPath('budget.png') })
  await expect(report.getByRole('columnheader', { name: 'Em aberto' })).toHaveCount(0)
  await report.locator('#lf-budget-basis').click()
  await page.getByRole('option').filter({ hasText: 'Regime de caixa' }).click()
  await expect(report.getByRole('columnheader', { name: 'Em aberto' })).toBeVisible()
  await expect(row).toContainText('100,00')
  await page.screenshot({ path: test.info().outputPath('budget-open.png') })
  await report.getByTestId('budget-approve').click()
  await expect(report.getByTestId('budget-plan')).toHaveCount(0)
  const { budgets } = await call('get', '/budgets')
  expect(budgets).toHaveLength(1)
  expect(budgets[0]).toMatchObject({ status: 'approved', version: 1, firstMonth: year + '-01' })
})
