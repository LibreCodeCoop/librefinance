// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { readFile } from 'node:fs/promises'
import { test, expect } from '@playwright/test'
import { goToView, login, makeSpace } from './helpers.mjs'

test('the changes in equity follow a period, open the ledger and are exported', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'organization')
  const api = '/index.php/apps/librefinance/api/spaces/' + new URL(page.url()).searchParams.get('spaceId')
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const accounts = await (await page.request.get(api + '/accounts', { headers })).json()
  const ids = Object.fromEntries(accounts.accounts.map(account => [account.code, account.id]))
  const post = async (key, debit, credit, amountMinor, date) => {
    const response = await page.request.post(api + '/journals', { headers, data: { debitId: ids[debit], creditId: ids[credit],
      amountMinor, date, memo: 'Synthetic ' + key, externalKey: 'e2e-equity-' + key } })
    expect(response.status(), await response.text()).toBe(201)
  }
  await post('capital-2019', '1000', '3000', 100000, '2019-01-02')
  await post('sale-2019', '1000', '4000', 20000, '2019-05-01')
  await post('capital-2020', '1000', '3000', 40000, '2020-02-01')
  await post('sale-2020', '1000', '4000', 80000, '2020-05-01')
  await post('cost-2020', '5000', '1000', 30000, '2020-06-01')

  await goToView(page, 'Relatórios')
  await page.getByRole('button', { name: /Mutações do patrimônio líquido/ }).click()
  const report = page.getByRole('region', { name: 'Mutações do patrimônio líquido (DMPL)', exact: true })
  const cells = key => report.locator('[data-line="' + key + '"] td')
  await report.locator('#lf-equity-from').fill('2020-01-01')
  await report.locator('#lf-equity-to').fill('2020-12-31')
  await report.getByRole('button', { name: 'Aplicar', exact: true }).click()
  // Opening balance, result, year-end closing, other movements and closing balance.
  await expect(cells('3000')).toContainText(['3000', '1.000,00', '0,00', '0,00', '400,00', '1.400,00'])
  await expect(cells('unclosedResult')).toContainText(['Resultado', '200,00', '500,00', '0,00', '0,00', '700,00'])
  await expect(cells('totals')).toContainText(['Total', '1.200,00', '500,00', '0,00', '400,00', '2.100,00'])
  await page.screenshot({ path: 'test-results/equity-changes.png', animations: 'disabled' })

  await report.locator('[data-line="3000"]').getByRole('button').click()
  const ledger = page.getByRole('region', { name: 'Razão contábil', exact: true })
  await expect(ledger).toContainText('Synthetic capital-2020')
  await expect(ledger).not.toContainText('Synthetic capital-2019')
  await page.getByTestId('back-to-statement').click()
  await expect(cells('totals')).toContainText(['Total', '1.200,00', '500,00', '0,00', '400,00', '2.100,00'])

  const downloading = page.waitForEvent('download')
  await report.getByRole('button', { name: 'Exportar CSV' }).click()
  const file = await downloading
  expect(file.suggestedFilename()).toBe('librefinance-equity-changes-2020-01-01-2020-12-31.csv')
  const rows = (await readFile(await file.path(), 'utf8')).trimEnd().split('\r\n')
  expect(rows).toHaveLength(4)
  expect(rows[3]).toContain(',120000,50000,0,40000,210000')

  const spreadsheet = page.waitForEvent('download')
  await report.getByRole('button', { name: 'Exportar XLSX' }).click()
  const workbook = await spreadsheet
  expect(workbook.suggestedFilename()).toMatch(/^librefinance-equity-changes-.*\.xlsx$/)
  // Always a zip package.
  expect((await readFile(await workbook.path())).subarray(0, 2).toString()).toBe('PK')
  await workbook.saveAs('test-results/equity-changes.xlsx')
})
