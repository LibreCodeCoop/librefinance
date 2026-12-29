// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { readFile } from 'node:fs/promises'
import { test, expect } from '@playwright/test'
import { goToView, login, makeSpace } from './helpers.mjs'

test('the journal book lists every entry in order and exports the whole period', async ({ page }) => {
  test.setTimeout(120_000)
  await login(page)
  await makeSpace(page, 'organization')
  const api = '/index.php/apps/librefinance/api/spaces/' + new URL(page.url()).searchParams.get('spaceId')
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const accounts = await (await page.request.get(api + '/accounts', { headers })).json()
  const ids = Object.fromEntries(accounts.accounts.map(account => [account.code, account.id]))
  const post = async (key, amountMinor, date) => {
    const response = await page.request.post(api + '/journals', { headers, data: { debitId: ids['1000'], creditId: ids['4000'],
      amountMinor, date, memo: 'Synthetic ' + key, externalKey: 'e2e-book-' + key } })
    expect(response.status(), await response.text()).toBe(201)
  }
  await post('last', 150000, '2020-12-31')
  await post('first', 10000, '2020-01-01')
  for (let i = 1; i <= 49; i++) await post('batch-' + i, 100, '2020-06-01')

  await goToView(page, 'Relatórios')
  await page.getByRole('button', { name: /Livro diário/ }).click()
  const report = page.getByRole('region', { name: 'Livro diário', exact: true })
  await report.locator('#lf-journal-book-from').fill('2020-01-01')
  await report.locator('#lf-journal-book-through').fill('2020-12-31')
  await report.getByRole('button', { name: 'Aplicar', exact: true }).click()
  const entries = report.locator('[data-journal-number]')
  await expect(entries).toHaveCount(50)
  await expect(entries.first()).toContainText('1 · 01/01/2020 · Synthetic first')
  await expect(entries.first()).toContainText('100,00')
  await expect(report.locator('[data-journal-book-total]')).toContainText('1.649,00')
  await page.screenshot({ path: 'test-results/journal-book.png', animations: 'disabled' })
  await report.getByRole('button', { name: 'Carregar mais' }).click()
  await expect(entries).toHaveCount(51)
  await expect(entries.last()).toContainText('51 · 31/12/2020 · Synthetic last')

  const downloading = page.waitForEvent('download')
  await report.getByRole('button', { name: 'Exportar CSV' }).click()
  const file = await downloading
  expect(file.suggestedFilename()).toBe('librefinance-journal-book-2020-01-01-2020-12-31.csv')
  const lines = (await readFile(await file.path(), 'utf8')).trimEnd().split('\r\n')
  expect(lines).toHaveLength(1 + 51 * 2)
  expect(lines.at(-1)).toMatch(/^51,\d+,2020-12-31,Synthetic last,,4000,.*,BRL,2,0,150000$/)

  const spreadsheet = page.waitForEvent('download')
  await report.getByRole('button', { name: 'Exportar XLSX' }).click()
  const workbook = await spreadsheet
  expect(workbook.suggestedFilename()).toMatch(/^librefinance-journal-book-.*\.xlsx$/)
  // Always a zip package.
  expect((await readFile(await workbook.path())).subarray(0, 2).toString()).toBe('PK')
  await workbook.saveAs('test-results/journal-book.xlsx')
})
