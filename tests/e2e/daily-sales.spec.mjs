// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { readFileSync } from 'node:fs'
import { test, expect } from '@playwright/test'
import { login, makeSpace, goToView } from './helpers.mjs'

test('daily sales: register a store, send a file, choose accounts, post and record the deposit', async ({ page }) => {
  test.setTimeout(180_000)
  await login(page)
  await makeSpace(page, 'organization')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const accounts = (await (await page.request.get(api + '/accounts', { headers })).json()).accounts
  const id = code => Number(accounts.find(account => account.code === code).id)
  const cards = await page.request.post(api + '/accounts', { headers, data: { code: '1190', name: 'Cartões a receber', class: 'asset', isBank: false } })
  expect(cards.status()).toBe(201)
  const cardId = (await cards.json()).id
  await page.request.post(api + '/imports', { headers, data: { bankAccountId: id('1000'),
    csv: 'id,date,amount,description\nrep-1,2026-12-20,582.00,Repasse cartao\n' } })
  await page.reload()
  await goToView(page, 'Vendas do dia')

  await page.getByRole('button', { name: 'Nova loja' }).click()
  const store = page.getByTestId('sales-store')
  await store.getByLabel('Nome da loja').fill('Loja Centro')
  await store.getByLabel('Código no sistema de vendas').fill('centro')
  await store.getByRole('button', { name: 'Salvar' }).click()
  await expect(store).toHaveCount(0)

  const csv = readFileSync(new URL('../../docs/examples/daily-sales.csv', import.meta.url))
  await page.getByLabel('Arquivo de vendas do dia').setInputFiles({ name: 'dia.csv', mimeType: 'text/csv', buffer: csv })
  const closing = page.getByTestId('sales-closing')
  await expect(closing).toContainText('Escolha uma conta para')
  await expect(closing).toContainText('Crédito')
  await closing.getByRole('button', { name: 'Escolher contas' }).click()

  const pick = async (field, name) => {
    await store.locator(field).click()
    await page.getByRole('option', { name, exact: true }).first().click()
  }
  const revenue = accounts.find(account => account.code === '4000').name
  const expense = accounts.find(account => account.code === '5000').name
  const bank = accounts.find(account => account.code === '1000').name
  await pick('#lf-sales-methods-0', bank)
  await pick('#lf-sales-methods-1', 'Cartões a receber')
  await pick('#lf-sales-methods-2', bank)
  await pick('#lf-sales-categories-0', revenue)
  await pick('#lf-sales-categories-1', revenue)
  for (const role of ['discounts', 'refunds', 'paymentFees']) await pick('#lf-sales-role-' + role, expense)
  await pick('#lf-sales-role-tips', revenue)
  await page.screenshot({ path: 'test-results/sales-store.png' })
  await store.getByRole('button', { name: 'Salvar' }).click()

  await expect(closing.getByRole('row').filter({ hasText: 'Cartões a receber' })).toContainText('582,00')
  await page.screenshot({ path: 'test-results/sales-closing.png' })
  await closing.getByRole('button', { name: 'Lançar', exact: true }).click()
  await expect(closing).toContainText('Lançado')
  await page.keyboard.press('Escape')

  await page.locator('#lf-sales-show').click()
  await page.getByRole('option', { name: 'Dinheiro a chegar' }).click()
  await expect(page.getByTestId('sales-deposits')).toContainText('582,00')
  await page.getByRole('button', { name: 'Registrar um depósito do extrato' }).click()
  const payout = page.getByTestId('sales-payout')
  await payout.locator('#lf-payout-line').click()
  await page.getByRole('option').filter({ hasText: 'Repasse cartao' }).click()
  await expect(payout).toContainText('Os depósitos conferem com o lançamento do banco.')
  await page.screenshot({ path: 'test-results/sales-payout.png' })
  await payout.getByRole('button', { name: 'Lançar e conciliar' }).click()
  await expect(page.getByText('Nenhum dinheiro a chegar')).toBeVisible()
  const after = (await (await page.request.get(api + '/accounts', { headers })).json()).accounts
  expect(after.find(account => Number(account.id) === Number(cardId)).balance_minor).toBe(0)
})
