// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace, openMovementAction, goToView } from './helpers.mjs'

test('a posted movement is classified from its details', async ({ page }) => {
  test.setTimeout(90_000)
  await login(page)
  await makeSpace(page, 'organization')
  const id = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + id
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  async function request(method, path, status, data) {
    const response = await page.request.fetch(api + path, { method, headers, ...(data === undefined ? {} : { data }) })
    expect(response.status(), method + ' ' + path).toBe(status)
    return response.json()
  }
  const chart = (await request('GET', '/accounts', 200)).accounts
  const code = value => chart.find(account => account.code === value).id
  const tag = Date.now().toString(36)
  const category = (name, kind, accountId, parentId) => request('POST', '/categories', 201,
    { code: name.slice(0, 4) + tag, name, kind, accountId, ...(parentId ? { parentId } : {}) })
  const pending = await category('Unclassified payments', 'expense', code('5000'))
  const parent = await category('Members', 'expense', code('5000'))
  const production = await category('Production', 'expense', code('5000'), parent.id)
  await category('Sales', 'income', code('4000'))
  const journal = await request('POST', '/journals', 201, { categoryId: pending.id, debitId: code('5000'),
    creditId: code('1000'), amountMinor: 400000, date: '2026-12-14', memo: 'Synthetic member payment',
    externalKey: 'movement-category:' + tag })

  await page.goto('/index.php/apps/librefinance/?spaceId=' + id + '&forceLanguage=pt_BR&view=finance')
  const row = page.getByRole('row').filter({ hasText: 'Synthetic member payment' })
  await expect(row).toContainText('Unclassified payments')
  await openMovementAction(row, 'Ver detalhes')
  const form = page.getByTestId('movement-category-form')
  await expect(form).toContainText('Unclassified payments')
  const save = form.getByRole('button', { name: 'Salvar categoria' })
  await expect(save).toBeDisabled()
  await form.locator('#lf-movement-category').click()
  // Only categories of the direction of the money, and never one that groups others.
  await expect(page.getByRole('option')).toHaveText(['Sem categoria', 'Members › Production', 'Unclassified payments'])
  await page.getByRole('option').filter({ hasText: 'Production' }).click()
  // The button is also disabled while saving, so wait for the answer itself.
  const answer = page.waitForResponse(response => response.request().method() === 'PUT'
    && response.url().includes('/journals/' + journal.id + '/category'))
  await save.click()
  expect((await answer).status()).toBe(200)
  await expect(save).toBeDisabled()
  if (process.env.LF_MOVEMENT_CAPTURE) await page.screenshot({ path: process.env.LF_MOVEMENT_CAPTURE, animations: 'disabled' })
  const stored = await request('GET', '/journals/' + journal.id, 200)
  expect(stored.category_id).toBe(production.id)
  expect(stored.postings.map(posting => posting.amountMinor).sort()).toEqual([-400000, 400000])
  // The list behind the dialog is already up to date.
  await page.keyboard.press('Escape')
  await expect(row).toContainText('Production')
  await expect(row).not.toContainText('Unclassified payments')
})

test('a movement is recorded with a category and the statement is in the menu', async ({ page }) => {
  test.setTimeout(90_000)
  await login(page)
  await makeSpace(page, 'organization')
  const id = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + id
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const chart = (await (await page.request.get(api + '/accounts', { headers })).json()).accounts
  const code = value => chart.find(account => account.code === value).id
  const tag = Date.now().toString(36)
  const create = async (path, data) => {
    const response = await page.request.post(api + path, { headers, data })
    expect(response.status(), path).toBe(201)
    return response.json()
  }
  const other = await create('/accounts', { code: '5900', name: 'Synthetic other expenses', class: 'expense' })
  const supplies = await create('/categories', { code: 'SUP' + tag, name: 'Supplies', kind: 'expense', accountId: other.id })
  await create('/categories', { code: 'SAL' + tag, name: 'Sales', kind: 'income', accountId: code('4000') })

  await page.goto('/index.php/apps/librefinance/?spaceId=' + id + '&forceLanguage=pt_BR&view=finance')
  const dialog = page.getByRole('dialog', { name: 'Registrar movimentação' })
  async function fill(description) {
    await page.getByRole('button', { name: 'Registrar', exact: true }).click()
    await dialog.getByRole('button', { name: /Já aconteceu/ }).click()
    await dialog.getByRole('textbox', { name: 'Descrição' }).fill(description)
    await dialog.getByRole('textbox', { name: 'Valor' }).fill('50,00')
  }
  const save = dialog.getByRole('button', { name: 'Salvar', exact: true })
  async function saved() {
    const answer = page.waitForResponse(response => response.request().method() === 'POST'
      && response.url().includes('/api/spaces/' + id + '/journals'))
    await save.click()
    const response = await answer
    expect(response.status(), await response.text()).toBe(201)
    await expect(dialog).toHaveCount(0)
    return response.request().postDataJSON()
  }

  // The category is asked by its name and decides the ledger account by itself.
  await fill('Synthetic stationery')
  await expect(save).toBeDisabled()
  await dialog.locator('#lf-activity-category').click()
  await expect(page.getByRole('option')).toHaveText(['Supplies', 'Sem categoria'])
  await page.getByRole('option', { name: 'Supplies' }).click()
  await expect(dialog.locator('#lf-activity-counterpart')).toHaveCount(0)
  if (process.env.LF_MOVEMENT_CAPTURE) await page.screenshot({ path: process.env.LF_MOVEMENT_CAPTURE.replace('.png', '-register.png'), animations: 'disabled' })
  expect(await saved()).toMatchObject({ categoryId: supplies.id, debitId: other.id })
  await expect(page.getByRole('row').filter({ hasText: 'Synthetic stationery' })).toContainText('Supplies')

  // Without a category the account is asked, because there is more than one.
  await fill('Synthetic unclassified')
  await dialog.locator('#lf-activity-category').click()
  await page.getByRole('option', { name: 'Sem categoria' }).click()
  await expect(save).toBeDisabled()
  await dialog.locator('#lf-activity-counterpart').click()
  await page.getByRole('option').filter({ hasText: 'Synthetic' }).click()
  const plain = await saved()
  expect(plain.categoryId).toBeUndefined()
  expect(plain.debitId).toBe(other.id)

  const nav = page.getByRole('navigation', { name: 'Navegação do LibreFinance' })
  await nav.getByRole('link', { name: 'Extrato da conta', exact: true }).click()
  await expect(page.getByRole('heading', { name: 'Extrato da conta', exact: true })).toBeVisible()
})
