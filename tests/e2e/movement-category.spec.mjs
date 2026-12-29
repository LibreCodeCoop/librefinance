// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace, openMovementAction } from './helpers.mjs'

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
  await save.click()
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
