// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace } from './helpers.mjs'

test('an entry of three lines is posted from a template only when balanced', async ({ page }) => {
  test.setTimeout(90_000)
  await login(page)
  await makeSpace(page, 'organization')
  const id = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + id
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const call = async (method, path, data) => {
    const response = await page.request.fetch(api + path, { method, headers, ...(data ? { data } : {}) })
    expect(response.ok(), method + ' ' + path).toBe(true)
    return response.json()
  }
  const withheld = (await call('POST', '/accounts', { code: '2150', name: 'Imposto retido', class: 'liability' })).id
  const chart = (await call('GET', '/accounts')).accounts
  const [bank, expense] = ['1000', '5000'].map(code => chart.find(account => account.code === code).id)
  await call('POST', '/journal-templates', { name: 'Folha', memo: 'Folha do mês', lines: [{ accountId: expense, side: 'debit', amountMinor: 100000 },
    { accountId: withheld, side: 'credit' }, { accountId: bank, side: 'credit' }] })

  await page.goto('/index.php/apps/librefinance/?forceLanguage=pt_BR&spaceId=' + id + '&view=accounts')
  await page.getByTestId('journal-entry-open').click()
  const form = page.getByTestId('journal-entry')
  await form.locator('#lf-entry-template').click()
  await page.getByRole('option').filter({ hasText: 'Folha' }).click()
  const line = form.getByTestId('entry-line')
  await expect(line).toHaveCount(3)
  await expect(form.getByRole('textbox', { name: 'Descrição' })).toHaveValue('Folha do mês')
  await line.nth(1).getByRole('textbox', { name: 'Crédito' }).fill('110,00')
  await line.nth(2).getByRole('textbox', { name: 'Crédito' }).fill('889,99')
  await expect(form.getByTestId('entry-totals')).toContainText(/Diferença: R\$\s?0,01/)
  await expect(form.getByTestId('entry-post')).toBeDisabled()
  await page.screenshot({ path: 'test-results/journal-entry.png', animations: 'disabled' })
  await line.nth(2).getByRole('textbox', { name: 'Crédito' }).fill('890,00')
  await form.getByTestId('entry-post').click()
  await expect(form).toHaveCount(0)
  const { journals } = await call('GET', '/journals')
  expect(journals).toHaveLength(1)
  expect(journals[0].postings.map(posting => Number(posting.amountMinor)).sort((x, y) => x - y)).toEqual([-89000, -11000, 100000])
})
