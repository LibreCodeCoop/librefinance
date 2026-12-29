// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { readFile } from 'node:fs/promises'
import { test, expect } from '@playwright/test'
import { goToView, login, makeSpace } from './helpers.mjs'

test('the cash flow statement follows the activity chosen for an account', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'organization')
  const api = '/index.php/apps/librefinance/api/spaces/' + new URL(page.url()).searchParams.get('spaceId')
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const accounts = await (await page.request.get(api + '/accounts', { headers })).json()
  const ids = Object.fromEntries(accounts.accounts.map(account => [account.code, account.id]))
  const post = async (key, debit, credit, amountMinor, date) => {
    const response = await page.request.post(api + '/journals', { headers, data: { debitId: ids[debit], creditId: ids[credit],
      amountMinor, date, memo: 'Synthetic ' + key, externalKey: 'e2e-cash-' + key } })
    expect(response.status(), await response.text()).toBe(201)
  }
  await post('capital-2019', '1000', '3000', 100000, '2019-01-02')
  await post('capital-2020', '1000', '3000', 40000, '2020-02-01')
  await post('sale-2020', '1000', '4000', 80000, '2020-05-01')
  await post('cost-2020', '5000', '1000', 30000, '2020-06-01')

  await goToView(page, 'Relatórios')
  await page.getByRole('button', { name: /Demonstração dos fluxos de caixa/ }).click()
  const report = page.getByRole('region', { name: 'Demonstração dos fluxos de caixa (DFC)', exact: true })
  const line = key => report.locator('[data-line="' + key + '"]')
  await report.locator('#lf-cash-statement-from').fill('2020-01-01')
  await report.locator('#lf-cash-statement-to').fill('2020-12-31')
  await report.getByRole('button', { name: 'Aplicar', exact: true }).click()
  await expect(line('netResult')).toContainText('500,00')
  await expect(line('operatingTotal')).toContainText('900,00')
  await expect(line('financingTotal')).toHaveCount(0)

  await report.getByRole('button', { name: 'Atividade das contas' }).click()
  const dialog = page.getByRole('dialog', { name: 'Atividade das contas' })
  await expect(dialog.locator('[data-activity-account="1000"]')).toHaveCount(0)
  await dialog.getByRole('textbox', { name: 'Buscar conta' }).fill('3000')
  await expect(dialog.locator('[data-activity-account]')).toHaveCount(1)
  const stored = page.waitForResponse(response => response.url().endsWith('/cash-flow-activity'))
  await dialog.getByRole('combobox').click()
  await page.getByRole('option').filter({ hasText: 'Financiamento' }).click()
  expect((await stored).status()).toBe(200)
  await page.screenshot({ path: 'test-results/cash-flow-activities.png', animations: 'disabled' })
  await dialog.getByRole('button', { name: 'Fechar' }).click()

  await expect(line('operatingTotal')).toContainText('500,00')
  await expect(line('financingTotal')).toContainText('400,00')
  await expect(line('change')).toContainText('900,00')
  await expect(line('openingCash')).toContainText('1.000,00')
  await expect(line('closingCash')).toContainText('1.900,00')
  await page.screenshot({ path: 'test-results/cash-flow-statement.png', animations: 'disabled' })

  await report.locator('[data-code="3000"]').getByRole('button').click()
  await expect(page.getByRole('region', { name: 'Razão contábil', exact: true })).toContainText('Synthetic capital-2020')
  await page.getByTestId('back-to-statement').click()
  await expect(line('closingCash')).toContainText('1.900,00')

  const downloading = page.waitForEvent('download')
  await report.getByRole('button', { name: 'Exportar CSV' }).click()
  const file = await downloading
  expect(file.suggestedFilename()).toBe('librefinance-cash-flow-statement-2020-01-01-2020-12-31.csv')
  expect((await readFile(await file.path(), 'utf8')).trimEnd().split('\r\n').at(-1)).toContain(',190000')

  const spreadsheet = page.waitForEvent('download')
  await report.getByRole('button', { name: 'Exportar XLSX' }).click()
  const workbook = await spreadsheet
  expect(workbook.suggestedFilename()).toMatch(/^librefinance-cash-flow-statement-.*\.xlsx$/)
  // Always a zip package.
  expect((await readFile(await workbook.path())).subarray(0, 2).toString()).toBe('PK')
  await workbook.saveAs('test-results/cash-flow-statement.xlsx')
})
