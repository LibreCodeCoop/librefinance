// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace } from './helpers.mjs'

test('a loan is previewed, recorded and its first installment paid', async ({ page }) => {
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
  await call('post', '/accounts', { code: '2200', name: 'Empréstimos bancários', class: 'liability' })
  const { accounts } = await call('get', '/accounts')
  await call('post', '/categories', { name: 'Juros', code: 'INT', kind: 'expense', accountId: accounts.find(account => account.class === 'expense').id })
  const bank = accounts.find(account => account.is_bank).name

  await page.goto('/index.php/apps/librefinance/?forceLanguage=pt_BR&spaceId=' + id + '&view=loans')
  await page.getByTestId('loan-new').click()
  const form = page.getByTestId('loan-form')
  const pick = async (field, name) => {
    await form.locator('#lf-loan-' + field).click()
    await page.getByRole('option').filter({ hasText: name }).first().click()
  }
  await form.getByRole('textbox', { name: 'Nome' }).fill('Capital de giro')
  await form.getByRole('textbox', { name: 'Valor emprestado' }).fill('1000,00')
  await form.getByRole('textbox', { name: 'Juros ao mês (%)' }).fill('3')
  await form.getByRole('spinbutton', { name: 'Número de parcelas' }).fill('4')
  await pick('account', 'Empréstimos bancários')
  await pick('category', 'Juros')
  await pick('bank', bank)
  await form.getByTestId('loan-save').click()
  await expect(form.getByTestId('loan-plan')).toContainText('1.076,11')
  await page.waitForTimeout(600) // the dialog fades in
  await form.getByTestId('loan-plan').scrollIntoViewIfNeeded()
  await page.screenshot({ path: test.info().outputPath('loan-form.png') })
  await form.getByTestId('loan-save').click()
  const row = page.getByTestId('loan-row').filter({ hasText: 'Capital de giro' })
  await expect(row).toContainText('1.000,00')
  await row.getByRole('button', { name: 'Capital de giro' }).click()
  const detail = page.getByTestId('loan-detail')
  await expect(detail.getByTestId('loan-installment')).toHaveCount(4)
  await detail.getByTestId('loan-pay').click()
  await expect(page.getByTestId('loan-pay-form')).toContainText('239,03 de principal')
  await page.getByTestId('loan-pay-confirm').click()
  await expect(detail).toContainText('760,97')
  await page.waitForTimeout(600) // the dialog fades in
  await page.screenshot({ path: test.info().outputPath('loan-detail.png') })
  await expect(page.getByTestId('loan-differences')).toHaveCount(0)
  const { loans } = await call('get', '/loans')
  expect(loans).toHaveLength(1)
  expect(loans[0]).toMatchObject({ outstandingMinor: 76097, openInstallments: 3 })
})
