// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace } from './helpers.mjs'

test('administrator defines and prepares synthetic fiscal periods without affecting posting', async ({ page }) => {
  test.setTimeout(120_000)
  await login(page)
  await makeSpace(page)
  const id = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + id
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const request = async (method, path, status, data) => {
    const response = await page.request.fetch(api + path, {
      method, headers, ...(data === undefined ? {} : { data }),
    })
    expect(response.status()).toBe(status)
    return response.json()
  }
  const route = '/index.php/apps/librefinance/?spaceId=' + id + '&view=access&forceLanguage=en'
  await page.goto(route)
  const panel = page.locator('[data-testid="fiscal-periods"]')
  await expect(panel.getByRole('heading', { name: 'Fiscal periods', exact: true })).toBeVisible()
  await expect(panel.locator('[data-testid="fiscal-notice"]')).toContainText('does not block posting')
  await expect(panel.getByText('No fiscal years defined', { exact: true })).toBeVisible()

  // Create a synthetic leap-year definition through the native dialog.
  await panel.getByRole('button', { name: 'New fiscal year', exact: true }).click()
  const dialog = page.getByRole('dialog', { name: 'New fiscal year' })
  await dialog.getByRole('textbox', { name: 'Key' }).fill('fy-2028')
  await dialog.getByRole('textbox', { name: 'Label' }).fill('Synthetic FY 2028')
  await dialog.getByLabel('Starts on').fill('2028-01-01')
  await dialog.getByLabel('Ends on').fill('2028-12-31')
  const created = page.waitForResponse(r => r.url().includes('/fiscal-years') && r.request().method() === 'POST')
  await dialog.getByRole('button', { name: 'Save', exact: true }).click()
  expect((await created).status()).toBe(201)
  const year = panel.locator('[data-fiscal-year="fy-2028"]')
  await expect(year).toContainText('Synthetic FY 2028')
  await expect(year).toContainText('Draft')
  await expect(year.locator('[data-testid="fiscal-year-prepare"]')).toBeDisabled()

  // Fill the periods with the API, including the leap-day boundary, then review in the UI.
  let current = (await request('GET', '/fiscal-years', 200)).years[0]
  const months = [
    ['m01', '2028-01-01', '2028-01-31'], ['m02', '2028-02-01', '2028-02-29'],
    ['m03', '2028-03-01', '2028-12-31'],
  ]
  for (const [key, startsOn, endsOn] of months) {
    current = (await request('POST', '/fiscal-years/' + current.id + '/periods', 201,
      { key, label: 'Synthetic ' + key, startsOn, endsOn, expectedRevision: current.revision })).year
  }
  expect(current.contiguous).toBe(true)
  await page.reload()
  await expect(year.locator('[data-fiscal-period="m02"]')).toContainText('2028-02-29')
  await expect(year).toContainText('Periods cover the whole year')
  await page.screenshot({ path: 'test-results/fiscal-periods-draft.png', animations: 'disabled' })

  // A conflicting revision from another session is reported and refreshed.
  await request('PUT', '/fiscal-periods/' + current.periods[0].id, 200,
    { label: 'Changed elsewhere', startsOn: '2028-01-01', endsOn: '2028-01-31',
      expectedRevision: current.periods[0].revision })
  await year.getByRole('button', { name: 'Prepare for closure', exact: true }).click()
  await expect(panel.getByRole('alert')).toContainText('The definitions changed')
  await expect(year).toContainText('Draft')
  await expect(year.locator('[data-fiscal-period="m01"]')).toContainText('Changed elsewhere')
  await year.getByRole('button', { name: 'Prepare for closure', exact: true }).click()
  await expect(year).toContainText('Prepared for closure')
  await expect(year.getByRole('button', { name: 'Return to draft', exact: true })).toBeVisible()
  await page.screenshot({ path: 'test-results/fiscal-periods-prepared.png', animations: 'disabled' })

  // Posting is unchanged by a prepared year.
  const accounts = (await request('GET', '/accounts', 200)).accounts
  const byCode = Object.fromEntries(accounts.map(a => [a.code, a.id]))
  await request('POST', '/journals', 201, {
    debitId: byCode['1000'], creditId: byCode['4000'], amountMinor: 2900,
    date: '2028-02-29', memo: 'Synthetic leap-day posting', externalKey: 'e2e-fiscal-leap',
  })
  const lookup = await request('GET', '/fiscal-periods/lookup?date=2028-02-29', 200)
  expect(lookup.period.key).toBe('m02')
  expect(lookup.postingEnforcement).toBe('closed_periods')
  expect(lookup.period.status).toBe('open')

  // Close the leap-day period through the native dialog; the UI shows server state.
  const m02 = year.locator('[data-fiscal-period="m02"]')
  await expect(m02).toHaveAttribute('data-fiscal-status', 'open')
  await m02.locator('[data-testid="fiscal-period-close"]').click()
  const closing = page.getByRole('dialog', { name: 'Close period' })
  await expect(closing.getByRole('button', { name: 'Close period', exact: true })).toBeDisabled()
  await closing.getByRole('textbox', { name: 'Reason' }).fill('Synthetic month-end close')
  const closedResponse = page.waitForResponse(r => r.url().includes('/close') && r.request().method() === 'POST')
  await closing.getByRole('button', { name: 'Close period', exact: true }).click()
  expect((await closedResponse).status()).toBe(200)
  await expect(m02).toHaveAttribute('data-fiscal-status', 'closed')
  await expect(m02).toContainText('Synthetic month-end close')
  await expect(m02).toContainText('cutoff 2028-02-29')
  await expect(year.getByRole('button', { name: 'Return to draft', exact: true })).toBeDisabled()
  await page.screenshot({ path: 'test-results/fiscal-periods-closed.png', animations: 'disabled' })

  // A genuinely new posting is denied with HTTP 409; the exact replay returns the prior result.
  const leap = {
    debitId: byCode['1000'], creditId: byCode['4000'], amountMinor: 2900,
    date: '2028-02-29', memo: 'Synthetic leap-day posting', externalKey: 'e2e-fiscal-leap',
  }
  const denied = await request('POST', '/journals', 409,
    { ...leap, amountMinor: 100, memo: 'Synthetic denied posting', externalKey: 'e2e-fiscal-closed' })
  expect(denied.error).toBe('fiscal_period_closed')
  const replay = await request('POST', '/journals', 201, leap)
  expect(replay.replayed).toBe(true)
  const balance = (await request('GET', '/accounts', 200)).accounts.find(a => a.code === '1000').balance_minor
  expect(balance).toBe(2900)

  // Explicit, reasoned reopen; a new posting then succeeds.
  await m02.locator('[data-testid="fiscal-period-reopen"]').click()
  const reopening = page.getByRole('dialog', { name: 'Reopen period' })
  await reopening.getByRole('textbox', { name: 'Reason' }).fill('Synthetic correction window')
  const reopenedResponse = page.waitForResponse(r => r.url().includes('/reopen') && r.request().method() === 'POST')
  await reopening.getByRole('button', { name: 'Reopen period', exact: true }).click()
  expect((await reopenedResponse).status()).toBe(200)
  await expect(m02).toHaveAttribute('data-fiscal-status', 'open')
  const accepted = await request('POST', '/journals', 201,
    { ...leap, amountMinor: 100, memo: 'Synthetic posting after reopen', externalKey: 'e2e-fiscal-reopened' })
  expect(accepted.replayed).toBe(false)
  await page.screenshot({ path: 'test-results/fiscal-periods-reopened.png', animations: 'disabled' })

  await year.getByRole('button', { name: 'Return to draft', exact: true }).click()
  await page.getByRole('dialog', { name: 'Return year to draft' })
    .getByRole('button', { name: 'Return to draft', exact: true }).click()
  await expect(year).toContainText('Draft')
  await year.locator('[data-testid="fiscal-year-delete"]').click()
  const confirm = page.getByRole('dialog', { name: 'Delete definition' })
  await confirm.getByRole('button', { name: 'Delete', exact: true }).click()
  await expect(panel.getByText('No fiscal years defined', { exact: true })).toBeVisible()
})
