// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { test, expect } from '@playwright/test'
import { login, makeSpace } from './helpers.mjs'

// Synthetic fixtures only: a new workspace and fictitious accounts and amounts.
test('opening balances: preview, explicit confirmation, replay conflict and read-only role', async ({ page }) => {
  test.setTimeout(150_000)
  await login(page)
  await makeSpace(page)
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const accountsOf = async () => (await (await page.request.get(api + '/accounts', { headers })).json()).accounts
  const journalsOf = async () => (await (await page.request.get(api + '/journals', { headers })).json()).journals
  const trialBalance = async () => {
    const response = await page.request.get(api + '/trial-balance?through=2026-12-31', { headers })
    expect(response.status()).toBe(200)
    return Object.fromEntries((await response.json()).accounts.map(a => [a.code, a.balanceMinor]))
  }

  // (1) Synthetic asset, liability and equity accounts through the accounts API.
  const fixtures = [
    ['OB-ASSET-CASH', 'asset'], ['OB-ASSET-ADJ', 'asset'], ['OB-ASSET-ZERO', 'asset'],
    ['OB-LIAB-LOAN', 'liability'], ['OB-EQ-CTR', 'equity'], ['OB-EQ-LISTED', 'equity'],
  ]
  for (const [code, accountClass] of fixtures) {
    const created = await page.request.post(api + '/accounts', { headers,
      data: { code, name: 'Synthetic ' + code, class: accountClass } })
    expect(created.status()).toBe(201)
  }
  const chart = await accountsOf()
  const id = code => chart.find(a => a.code === code).id

  // (2) Open the native dialog.
  await page.goto('/index.php/apps/librefinance/?spaceId=' + spaceId + '&view=accounts&forceLanguage=en')
  await page.getByTestId('opening-balances-open').click()
  const dialog = page.getByTestId('opening-balances-dialog')
  await expect(dialog).toBeVisible()
  const amount = code => dialog.locator(
    `input[data-testid="opening-amount-${code}"], [data-testid="opening-amount-${code}"] input`)
  const previewButton = dialog.getByTestId('opening-balances-preview')
  const apply = dialog.getByTestId('opening-balances-apply')

  // (3) Cut-off date and counterpart chosen; with every amount blank nothing is previewed.
  await dialog.getByLabel('Cut-off date (YYYY-MM-DD)').fill('2026-01-01')
  await dialog.locator('#lf-opening-counterpart').click()
  await page.getByRole('option').filter({ hasText: 'OB-EQ-CTR' }).click()
  await previewButton.click()
  await expect(dialog.getByRole('alert')).toContainText('Enter between 1 and 200 account amounts')
  await expect(dialog.getByTestId('opening-balances-preview-result')).toHaveCount(0)
  await expect(apply).toBeDisabled()

  // A blank amount is never guessed: the dialog omits it, and a listed account without an
  // amount is unresolved on the server, which refuses to confirm it.
  const unresolvedBody = { date: '2026-01-01', counterpartAccountId: id('OB-EQ-CTR'),
    balances: [{ accountId: id('OB-ASSET-CASH'), amountMinor: 100000 }, { accountId: id('OB-ASSET-ZERO') }] }
  const unresolved = await page.request.post(api + '/opening-balances/preview', { headers, data: unresolvedBody })
  expect(unresolved.status()).toBe(200)
  const unresolvedPreview = await unresolved.json()
  expect(unresolvedPreview.unresolvedCount).toBe(1)
  expect(unresolvedPreview.canConfirm).toBe(false)
  expect(unresolvedPreview.lines.find(l => l.accountId === id('OB-ASSET-ZERO')).status).toBe('unresolved')
  const refused = await page.request.post(api + '/opening-balances/confirm', { headers,
    data: { ...unresolvedBody, previewHash: unresolvedPreview.previewHash, confirmed: true } })
  expect(refused.status()).toBe(422)
  expect((await refused.json()).error).toBe('opening_unresolved')
  expect(await journalsOf()).toHaveLength(0)

  // Leaving one account blank in the dialog keeps it out of the previewed journal.
  await amount('OB-ASSET-CASH').fill('1000.00')
  await previewButton.click()
  const result = dialog.getByTestId('opening-balances-preview-result')
  await expect(result).toBeVisible()
  await expect(result).not.toContainText('OB-ASSET-ZERO')
  await expect(dialog.getByTestId('opening-balances-confirm')).toBeVisible()
  await expect(apply).toBeDisabled()

  // (4) Fill every amount, including a negative (abnormal) and an explicit zero control.
  await amount('OB-ASSET-ADJ').fill('-50.00')
  await amount('OB-ASSET-ZERO').fill('0')
  await amount('OB-LIAB-LOAN').fill('300.00')
  await amount('OB-EQ-LISTED').fill('200.00')
  await previewButton.click()
  await expect(result).toBeVisible()
  await expect(result).toContainText('Cut-off 2026-01-01 in BRL')
  await expect(result).toContainText('OB-EQ-CTR')
  for (const code of ['OB-ASSET-CASH', 'OB-ASSET-ADJ', 'OB-ASSET-ZERO', 'OB-LIAB-LOAN', 'OB-EQ-LISTED']) {
    await expect(result).toContainText(code)
  }
  await expect(dialog.getByText(/amounts are unresolved/)).toHaveCount(0)
  await expect(apply).toBeDisabled()
  await dialog.getByTestId('opening-balances-confirm').and(dialog.getByRole('checkbox')).check({ force: true })
  await expect(apply).toBeEnabled()
  await page.screenshot({ path: 'test-results/opening-balances.png' })
  await apply.click()

  // (5) Result with journal id and audit reference; balances and trial balance match.
  const done = dialog.getByTestId('opening-balances-done')
  await expect(done).toBeVisible()
  const journals = await journalsOf()
  expect(journals).toHaveLength(1)
  await expect(done).toContainText('Opening journal ' + journals[0].id + ' recorded')
  await expect(done).toContainText(/Audit reference: \S+ #\d+/)
  const balances = await trialBalance()
  expect(balances['OB-ASSET-CASH']).toBe(100000)
  expect(balances['OB-ASSET-ADJ']).toBe(-5000)
  expect(balances['OB-ASSET-ZERO']).toBe(0)
  expect(Math.abs(balances['OB-LIAB-LOAN'])).toBe(30000)
  expect(Math.abs(balances['OB-EQ-LISTED'])).toBe(20000)
  // Balancing counterpart: 100000 - 5000 - 30000 - 20000.
  expect(Math.abs(balances['OB-EQ-CTR'])).toBe(45000)
  expect(balances['OB-ASSET-CASH'] + balances['OB-ASSET-ADJ'])
    .toBe(Math.abs(balances['OB-LIAB-LOAN']) + Math.abs(balances['OB-EQ-LISTED']) + Math.abs(balances['OB-EQ-CTR']))

  // (6) A changed amount or cut-off conflicts and never creates a second journal.
  await amount('OB-ASSET-CASH').fill('1000.01')
  await previewButton.click()
  await expect(dialog.getByRole('alert')).toContainText('already has posted history')
  await expect(dialog.getByTestId('opening-balances-preview-result')).toHaveCount(0)
  await expect(apply).toBeDisabled()
  const changed = await page.request.post(api + '/opening-balances/confirm', { headers, data: {
    date: '2026-01-02', counterpartAccountId: id('OB-EQ-CTR'), confirmed: true,
    previewHash: unresolvedPreview.previewHash,
    balances: [{ accountId: id('OB-ASSET-CASH'), amountMinor: 100000 }] } })
  expect(changed.ok()).toBe(false)
  expect(await journalsOf()).toHaveLength(1)
  expect(await trialBalance()).toEqual(balances)

  // (8) A read-only role sees no opening-balances control (server checks are in the integration suite).
  await page.route('**/apps/librefinance/api/spaces', async route => {
    if (route.request().method() !== 'GET') return route.continue()
    const response = await route.fetch()
    const body = await response.json()
    await route.fulfill({ response, json: { ...body,
      spaces: body.spaces.map(item => String(item.id) === String(spaceId) ? { ...item, role: 'viewer' } : item) } })
  })
  await page.goto('/index.php/apps/librefinance/?spaceId=' + spaceId + '&view=accounts&forceLanguage=en')
  await expect(page.getByTestId('account-row-OB-ASSET-CASH')).toBeVisible()
  await expect(page.getByTestId('opening-balances-open')).toHaveCount(0)
})
