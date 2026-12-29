// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { goToView, login, makeSpace, openRowAction } from './helpers.mjs'

test('sales are recorded at the issue and their receipt settles the receivable', async ({ page }) => {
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
  const receivable = (await call('post', '/accounts', { code: '1200', name: 'Clientes a receber', class: 'asset' })).id
  const payable = (await call('post', '/accounts', { code: '2100', name: 'Fornecedores a pagar', class: 'liability' })).id
  const opening = (await call('post', '/accounts', { code: '3900', name: 'Saldos de abertura', class: 'equity' })).id
  const accounts = async () => Object.fromEntries((await call('get', '/accounts')).accounts.map(a => [a.id, a.balance_minor]))
  const revenue = (await call('get', '/accounts')).accounts.find(account => account.class === 'revenue').id
  const category = await call('post', '/categories', { name: 'Serviços', code: 'SERV', kind: 'income', accountId: revenue })
  const contact = await call('post', '/contacts', { name: 'Synthetic customer', kind: 'customer' })
  const sale = async (suffix, categoryId, issueOn = '2026-12-01') => {
    const number = 'ACR-' + suffix + '-' + tag
    const invoice = await call('post', '/invoices', { number, kind: 'invoice', contactId: contact.id,
      issueOn, dueOn: '2026-12-20', country: 'BR',
      lines: [{ description: 'Synthetic service', quantity: 1, unitPriceMinor: 10000, taxRuleId: null }] })
    await call('post', '/invoices/' + invoice.id + '/issue', {})
    if (categoryId) {
      const { invoice: issued } = await call('get', '/invoices/' + invoice.id)
      await call('put', '/invoices/' + invoice.id + '/category', { categoryId, expectedVersion: issued.version })
    }
    return { id: invoice.id, number }
  }
  const good = await sale('A', category.id)
  const loose = await sale('B', null)
  const older = await sale('C', category.id, '2026-11-10')

  // The accounts were created outside the screen.
  await page.reload()
  await goToView(page, 'Plano de contas')
  await page.getByRole('button', { name: 'Regime de competência' }).click()
  const dialog = page.getByRole('dialog', { name: 'Lançar receita e despesa na emissão' })
  await expect(dialog).toContainText('Não está em uso')
  await dialog.locator('#lf-accrual-start').fill('2026-12-01')
  const choose = async (field, name) => {
    await dialog.locator('#lf-accrual-' + field).click()
    await page.getByRole('option').filter({ hasText: name }).click()
  }
  await choose('receivableAccountId', 'Clientes a receber')
  await choose('payableAccountId', 'Fornecedores a pagar')
  await dialog.getByRole('button', { name: 'Salvar' }).click()
  await expect(dialog.getByText('Configuração salva.')).toBeVisible()
  expect(await call('get', '/accruals/settings')).toMatchObject({ enabled: true, startOn: '2026-12-01',
    receivableAccountId: receivable, payableAccountId: payable, salesTaxAccountId: null, pending: 2 })

  // Documents issued before the settings wait here; one of them still needs a category.
  await expect(dialog.getByTestId('accrual-pending-item')).toHaveCount(2)
  await dialog.getByRole('button', { name: 'Lançar agora' }).click()
  await expect(dialog.getByText('1 documento lançado.')).toBeVisible()
  await expect(dialog.getByTestId('accrual-pending-item')).toHaveCount(1)
  await expect(dialog.getByTestId('accrual-pending-item')).toContainText(loose.number)
  await expect(dialog.getByTestId('accrual-pending-item')).toContainText('Está sem categoria')
  if (process.env.LF_E2E_SHOTS) await page.screenshot({ path: process.env.LF_E2E_SHOTS + '/accrual.png' })
  expect(await accounts()).toMatchObject({ [receivable]: 10000, [revenue]: -10000 })

  // An older document that is still open enters the opening balance, without revenue.
  await choose('openingAccountId', 'Saldos de abertura')
  await dialog.getByRole('button', { name: 'Salvar' }).click()
  await expect(dialog.getByTestId('accrual-pending-item')).toHaveCount(2)
  await dialog.getByRole('button', { name: 'Lançar agora' }).click()
  await expect(dialog.getByTestId('accrual-pending-item')).toHaveCount(1)
  expect(await accounts()).toMatchObject({ [receivable]: 20000, [revenue]: -10000, [opening]: -10000 })
  if (process.env.LF_E2E_SHOTS) await page.screenshot({ path: process.env.LF_E2E_SHOTS + '/accrual-opening.png' })
  await page.keyboard.press('Escape')
  await expect(dialog).toHaveCount(0)

  await page.goto('/index.php/apps/librefinance/?forceLanguage=pt_BR&spaceId=' + id + '&view=documents')
  await openRowAction(page.getByRole('row', { name: new RegExp(loose.number) }), 'Ver detalhes')
  await expect(page.getByTestId('invoice-accrual')).toContainText('Aguardando lançamento')
  await page.keyboard.press('Escape')
  await openRowAction(page.getByRole('row', { name: new RegExp(older.number) }), 'Ver detalhes')
  await expect(page.getByTestId('invoice-accrual')).toHaveText('No saldo de abertura')
  await page.keyboard.press('Escape')
  await openRowAction(page.getByRole('row', { name: new RegExp(good.number) }), 'Ver detalhes')
  await expect(page.getByTestId('invoice-accrual')).toHaveText('Lançado na emissão')
  if (process.env.LF_E2E_SHOTS) await page.screenshot({ path: process.env.LF_E2E_SHOTS + '/accrual-detail.png' })
  await page.getByRole('dialog', { name: 'Detalhes da fatura' })
    .getByRole('button', { name: 'Registrar recebimento', exact: true }).click()
  const payment = page.getByRole('dialog', { name: 'Registrar recebimento' })
  // The revenue is already recorded, so there is nothing to classify.
  await expect(payment.locator('#lf-cash-counter')).toHaveCount(0)
  await payment.getByRole('button', { name: 'Registrar recebimento', exact: true }).click()
  await expect.poll(accounts).toMatchObject({ [receivable]: 10000, [revenue]: -10000 })
})
