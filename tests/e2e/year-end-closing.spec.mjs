// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace } from './helpers.mjs'

test('the result of a prepared year is reviewed, closed and reopened on the screen', async ({ page }) => {
  test.setTimeout(120_000)
  await login(page)
  await makeSpace(page, 'organization')
  const id = new URL(page.url()).searchParams.get('spaceId')
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const call = async (method, path, data) => {
    const response = await page.request.fetch('/index.php/apps/librefinance/api/spaces/' + id + path,
      { method, headers, ...(data ? { data } : {}) })
    expect(response.ok(), await response.text()).toBe(true)
    return response.json()
  }
  const accounts = async () => Object.fromEntries((await call('GET', '/accounts')).accounts.map(a => [a.code, a]))
  for (const [code, name, type] of [['3100', 'Synthetic reserve', 'equity'], ['3900', 'Synthetic surplus', 'equity'],
    ['1200', 'Synthetic receivables', 'asset'], ['2100', 'Synthetic payables', 'liability']]) {
    await call('POST', '/accounts', { code, name, class: type })
  }
  const start = await accounts()
  const post = (key, debit, credit, amountMinor) => call('POST', '/journals', { debitId: start[debit].id,
    creditId: start[credit].id, amountMinor, date: '2020-05-01', memo: 'Synthetic ' + key, externalKey: 'e2e-closing-' + key })
  await post('revenue', '1000', '4000', 80000)
  await post('expense', '5000', '1000', 30000)
  let { year } = await call('POST', '/fiscal-years', { key: 'fy-2020', label: 'Synthetic FY 2020', startsOn: '2020-01-01', endsOn: '2020-12-31' })
  ;({ year } = await call('POST', '/fiscal-years/' + year.id + '/periods',
    { key: 'all', label: 'Whole year', startsOn: '2020-01-01', endsOn: '2020-12-31', expectedRevision: year.revision }))
  await call('POST', '/fiscal-years/' + year.id + '/prepare', { expectedRevision: year.revision })

  // A document without a category waits for its accrual and blocks the closing.
  await call('PUT', '/accruals/settings', { startOn: '2020-01-01', receivableAccountId: start['1200'].id,
    payableAccountId: start['2100'].id, expectedVersion: 0 })
  const contact = await call('POST', '/contacts', { name: 'Synthetic customer', kind: 'customer' })
  const category = await call('POST', '/categories', { name: 'Synthetic sales', code: 'YEC', kind: 'income', accountId: start['4000'].id })
  const number = 'YEC-' + Date.now()
  const invoice = await call('POST', '/invoices', { number, kind: 'invoice', contactId: contact.id, issueOn: '2020-12-31',
    dueOn: '2020-12-31', country: 'BR', lines: [{ description: 'Synthetic service', quantity: 1, unitPriceMinor: 10000, taxRuleId: null }] })
  await call('POST', '/invoices/' + invoice.id + '/issue', {})

  await page.goto('/index.php/apps/librefinance/?spaceId=' + id + '&view=access&forceLanguage=en')
  const row = page.locator('[data-fiscal-year="fy-2020"]')
  await row.getByTestId('fiscal-year-close-result').click()
  const dialog = page.getByRole('dialog', { name: 'Close the result of the year' })
  const choose = async (field, name) => {
    await field.click()
    await page.getByRole('option').filter({ hasText: name }).click()
  }
  await expect(dialog.getByTestId('closing-review')).toBeDisabled()
  await choose(dialog.locator('#lf-closing-remainder'), 'Synthetic surplus')
  await dialog.getByTestId('closing-add-rule').click()
  await expect(dialog.getByTestId('closing-review')).toBeDisabled()
  const rule = dialog.getByTestId('closing-rule')
  await choose(rule.getByRole('combobox'), 'Synthetic reserve')
  await rule.getByLabel('Percentage').fill('10')
  await dialog.getByTestId('closing-review').click()
  await expect(dialog.getByTestId('closing-blockers')).toContainText(number)
  await expect(dialog.getByTestId('closing-blockers')).toContainText('It has no category')
  await expect(dialog.getByTestId('closing-confirm')).toHaveCount(0)
  await page.screenshot({ path: 'test-results/year-end-closing-blocked.png', animations: 'disabled' })

  // Once it is classified, the result of 600.00 is split and posted.
  const { invoice: issued } = await call('GET', '/invoices/' + invoice.id)
  await call('PUT', '/invoices/' + invoice.id + '/category', { categoryId: category.id, expectedVersion: issued.version })
  await dialog.getByTestId('closing-review').click()
  await expect(dialog.getByTestId('closing-blockers')).toHaveCount(0)
  const destinations = dialog.getByTestId('closing-destinations')
  await expect(destinations.getByRole('row').filter({ hasText: 'Synthetic reserve' })).toContainText('60,00')
  await expect(destinations.getByRole('row').filter({ hasText: 'Synthetic surplus' })).toContainText('540,00')
  await page.screenshot({ path: 'test-results/year-end-closing-review.png', animations: 'disabled' })
  await dialog.getByTestId('closing-confirm').click()
  await expect(dialog.getByRole('status')).toContainText('The result was closed')
  const closed = await accounts()
  expect([closed['4000'].balance_minor, closed['5000'].balance_minor, closed['3100'].balance_minor, closed['3900'].balance_minor])
    .toEqual([0, 0, -6000, -54000])
  await dialog.getByTestId('closing-review').click()
  await expect(dialog.getByTestId('closing-preview')).toContainText('no result left to close')
  await dialog.locator('.lf-form-actions').getByRole('button', { name: 'Close', exact: true }).click()

  // The next year waits while a result of this one is open.
  const late = await call('POST', '/journals', { debitId: start['1000'].id, creditId: start['4000'].id, amountMinor: 100,
    date: '2020-06-01', memo: 'Synthetic late revenue', externalKey: 'e2e-closing-late-revenue' })
  let { year: next } = await call('POST', '/fiscal-years', { key: 'fy-2021', label: 'Synthetic FY 2021', startsOn: '2021-01-01', endsOn: '2021-12-31' })
  ;({ year: next } = await call('POST', '/fiscal-years/' + next.id + '/periods',
    { key: 'all-2021', label: 'Whole year', startsOn: '2021-01-01', endsOn: '2021-12-31', expectedRevision: next.revision }))
  await call('POST', '/fiscal-years/' + next.id + '/prepare', { expectedRevision: next.revision })
  await page.reload()
  await page.locator('[data-fiscal-year="fy-2021"]').getByTestId('fiscal-year-close-result').click()
  await choose(dialog.locator('#lf-closing-remainder'), 'Synthetic surplus')
  await dialog.getByTestId('closing-review').click()
  await expect(dialog.getByTestId('closing-blockers')).toContainText('Close those years first')
  await expect(dialog.getByTestId('closing-confirm')).toHaveCount(0)
  await dialog.locator('.lf-form-actions').getByRole('button', { name: 'Close', exact: true }).click()
  await call('POST', '/journals/' + late.id + '/reverse')

  // Returning the year to draft asks first, and reverses the closing.
  await row.getByRole('button', { name: 'Return to draft', exact: true }).click()
  const reopen = page.getByRole('dialog', { name: 'Return year to draft' })
  await expect(reopen).toContainText('that closing is reversed')
  await reopen.getByTestId('fiscal-year-reopen-confirm').click()
  await expect(row).toContainText('Draft')
  const reopened = await accounts()
  expect([reopened['4000'].balance_minor, reopened['5000'].balance_minor, reopened['3100'].balance_minor, reopened['3900'].balance_minor])
    .toEqual([-90000, 30000, 0, 0])
})
