// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { goToView, login, makeSpace, openRowAction } from './helpers.mjs'

test('an advance is recorded in the contact and settles a sale later', async ({ page }) => {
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
  const revenue = (await call('get', '/accounts')).accounts.find(account => account.class === 'revenue').id
  const held = (await call('post', '/accounts', { code: '2300', name: 'Adiantamentos de clientes', class: 'liability' })).id
  const category = await call('post', '/categories', { name: 'Serviços', code: 'SERV', kind: 'income', accountId: revenue })
  const name = 'Synthetic customer ' + tag
  const contact = await call('post', '/contacts', { name, kind: 'customer' })
  await page.reload()

  await goToView(page, 'Clientes e fornecedores')
  await page.getByRole('row', { name: new RegExp(name) }).getByRole('button', { name: 'Editar ' + name }).click()
  const section = page.getByTestId('invoice-credits')
  const form = page.getByTestId('invoice-credit-form')
  await section.getByTestId('credit-advance').click()
  await form.getByLabel('Valor').fill('100,00')
  await form.locator('#lf-credit-date').fill('2026-12-01')
  await form.getByLabel('Descrição').fill('Sinal do serviço')
  if (process.env.LF_E2E_SHOTS) {
    await form.scrollIntoViewIfNeeded()
    await page.screenshot({ path: process.env.LF_E2E_SHOTS + '/advance-form.png' })
  }
  await form.getByTestId('invoice-credit-confirm').click()
  await expect(section.getByTestId('invoice-credit-available')).toContainText('100,00')
  const balances = async () => Object.fromEntries((await call('get', '/accounts')).accounts.map(a => [a.id, a.balance_minor]))
  expect(await balances()).toMatchObject({ [held]: -10000, [revenue]: 0 })

  const number = 'ADV-' + tag
  const invoice = await call('post', '/invoices', { number, kind: 'invoice', contactId: contact.id, issueOn: '2026-12-02',
    dueOn: '2026-12-20', country: 'BR', lines: [{ description: 'Synthetic service', quantity: 1, unitPriceMinor: 3000, taxRuleId: null }] })
  await call('put', '/invoices/' + invoice.id + '/category', { categoryId: category.id, expectedVersion: 0 })
  await call('post', '/invoices/' + invoice.id + '/issue', {})
  await page.goto('/index.php/apps/librefinance/?forceLanguage=pt_BR&spaceId=' + id + '&view=documents')
  await openRowAction(page.getByRole('row', { name: new RegExp(number) }), 'Ver detalhes')
  await section.getByTestId('contact-credit-use').click()
  await expect(form.getByLabel('Valor')).toHaveValue(/30,00/)
  await form.getByTestId('invoice-credit-confirm').click()
  await expect(page.getByTestId('invoice-outstanding')).toContainText('0,00')
  expect(await balances()).toMatchObject({ [held]: -7000, [revenue]: -3000 })
})
