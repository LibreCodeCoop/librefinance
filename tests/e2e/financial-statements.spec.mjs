// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { readFile } from 'node:fs/promises'
import { test, expect } from '@playwright/test'
import { goToView, login, makeSpace } from './helpers.mjs'

test('the balance sheet and the income statement are read, compared and exported', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'organization')
  const api = '/index.php/apps/librefinance/api/spaces/' + new URL(page.url()).searchParams.get('spaceId')
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const accounts = await (await page.request.get(api + '/accounts', { headers })).json()
  const ids = Object.fromEntries(accounts.accounts.map(account => [account.code, account.id]))
  const post = async (key, debit, credit, amountMinor, date) => {
    const response = await page.request.post(api + '/journals', { headers, data: { debitId: ids[debit], creditId: ids[credit],
      amountMinor, date, memo: 'Synthetic ' + key, externalKey: 'e2e-statement-' + key } })
    expect(response.status(), await response.text()).toBe(201)
  }
  await post('capital', '1000', '3000', 100000, '2019-01-02')
  await post('sale-2019', '1000', '4000', 20000, '2019-05-01')
  await post('sale-2020', '1000', '4000', 80000, '2020-05-01')
  await post('cost-2020', '5000', '1000', 30000, '2020-06-01')

  await goToView(page, 'Relatórios')
  await page.getByRole('button', { name: /Demonstração do resultado/ }).click()
  const report = page.getByTestId('financial-statement')
  const line = key => report.locator('[data-line="' + key + '"]')
  await report.locator('#lf-statement-from').fill('2020-01-01')
  await report.locator('#lf-statement-to').fill('2020-12-31')
  await report.getByText('Comparar com o ano anterior').click()
  await report.getByRole('button', { name: 'Aplicar', exact: true }).click()
  await expect(line('netResult')).toContainText('500,00')
  await expect(line('netResult')).toContainText('200,00')
  await expect(line('4000')).toContainText('800,00')
  // The expense exists only in 2020.
  await expect(line('5000').locator('td').nth(2)).toContainText('0,00')
  await page.screenshot({ path: 'test-results/income-statement.png', animations: 'disabled' })

  await page.getByRole('button', { name: /Balanço patrimonial/ }).click()
  await report.locator('#lf-statement-to').fill('2020-12-31')
  await report.getByRole('button', { name: 'Aplicar', exact: true }).click()
  await expect(line('totalAsset')).toContainText('1.700,00')
  await expect(line('unclosedResult')).toContainText('700,00')
  await expect(line('liabilitiesAndEquity')).toContainText('1.700,00')
  await expect(line('liabilitiesAndEquity').locator('td').nth(2)).toContainText('1.200,00')
  await page.screenshot({ path: 'test-results/balance-sheet.png', animations: 'disabled' })

  // The entries behind an amount, and back to the same date and comparison.
  await line('1000').getByRole('button').click()
  const ledger = page.getByRole('region', { name: 'Razão contábil', exact: true })
  await expect(ledger).toContainText('Synthetic sale-2020')
  await expect(ledger).toContainText('Synthetic cost-2020')
  await expect(ledger).not.toContainText('Synthetic sale-2019')
  await page.getByTestId('back-to-statement').click()
  await expect(line('liabilitiesAndEquity').locator('td').nth(2)).toContainText('1.200,00')

  const downloading = page.waitForEvent('download')
  await report.getByRole('button', { name: 'Exportar CSV' }).click()
  const file = await downloading
  expect(file.suggestedFilename()).toBe('librefinance-balance-sheet-2020-12-31.csv')
  const csv = await readFile(await file.path(), 'utf8')
  expect(csv).toContain('BRL,2,2020-12-31,170000,2019-12-31,120000')

  const spreadsheet = page.waitForEvent('download')
  await report.getByRole('button', { name: 'Exportar XLSX' }).click()
  const workbook = await spreadsheet
  expect(workbook.suggestedFilename()).toMatch(/^librefinance-balance-sheet-.*\.xlsx$/)
  // Always a zip package.
  expect((await readFile(await workbook.path())).subarray(0, 2).toString()).toBe('PK')
  await workbook.saveAs('test-results/balance-sheet.xlsx')
})
