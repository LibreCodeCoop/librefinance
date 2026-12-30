// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace } from './helpers.mjs'

test('a register is opened, supplied, closed with a difference and the difference approved', async ({ page }) => {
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
  await call('post', '/accounts', { code: '1090', name: 'Gaveta da loja', class: 'asset', isBank: true })
  await call('post', '/accounts', { code: '3900', name: 'Aporte dos sócios', class: 'equity' })
  await call('post', '/accounts', { code: '5900', name: 'Quebra de caixa', class: 'expense' })

  await page.goto('/index.php/apps/librefinance/?forceLanguage=pt_BR&spaceId=' + id + '&view=cashRegister')
  const view = page.getByTestId('cash-register-view')
  const form = page.getByTestId('cash-form')
  const pick = async (scope, field, name) => {
    await scope.locator('#lf-cash-' + field).click()
    await page.getByRole('option').filter({ hasText: name }).first().click()
  }
  await pick(view, 'account', 'Gaveta da loja')
  await view.getByTestId('cash-open').click()
  await form.getByRole('textbox', { name: 'Dinheiro contado na gaveta' }).fill('0')
  await expect(form.getByTestId('cash-difference')).toContainText('Confere')
  await form.getByTestId('cash-confirm').click()
  await view.getByTestId('cash-in').click()
  await form.getByRole('textbox', { name: 'Valor' }).fill('200,00')
  await pick(form, 'other', 'Aporte dos sócios')
  await form.getByTestId('cash-confirm').click()
  await expect(view.getByTestId('cash-expected')).toContainText('200,00')
  await expect(view.getByTestId('cash-entry')).toHaveCount(1)

  await view.getByTestId('cash-close').click()
  await form.getByRole('textbox', { name: 'Dinheiro contado na gaveta' }).fill('195,00')
  await expect(form.getByTestId('cash-difference')).toContainText('5,00')
  await form.getByRole('textbox', { name: 'O que explica a diferença?' }).fill('Troco errado')
  await page.screenshot({ path: test.info().outputPath('cash-close.png') })
  await form.getByTestId('cash-confirm').click()
  const row = view.getByTestId('cash-closed')
  await expect(row).toContainText('Diferença a aprovar')
  await page.screenshot({ path: test.info().outputPath('cash-closed.png') })
  await row.getByRole('button').click()
  await page.getByTestId('cash-approve').click()
  await pick(form, 'other', 'Quebra de caixa')
  await form.getByTestId('cash-confirm').click()
  await expect(page.getByTestId('cash-detail')).toContainText('Diferença lançada')
  await page.waitForTimeout(600) // the dialog fades in
  await page.screenshot({ path: test.info().outputPath('cash-detail.png') })
  const { accounts } = await call('get', '/accounts')
  expect(Number(accounts.find(account => account.code === '1090').balance_minor)).toBe(19500)
  expect(Number(accounts.find(account => account.code === '5900').balance_minor)).toBe(500)
})
