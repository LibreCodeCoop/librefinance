// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { test, expect } from '@playwright/test'
import { login, makeSpace, goToView } from './helpers.mjs'

// Synthetic fixtures only: a new workspace, built-in template codes and
// fictitious amounts. New hierarchy labels are asserted through stable test
// ids because their source strings are not part of the translated catalogs yet.
test('account hierarchy: template preview, confirmation, rollup, tree navigation and permissions', async ({ page }) => {
  test.setTimeout(150_000)
  await login(page)
  await makeSpace(page)
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const accountsOf = async () => (await (await page.request.get(api + '/accounts', { headers })).json()).accounts

  await goToView(page, 'Plano de contas')
  const row = code => page.getByTestId('account-row-' + code)
  await expect(page.getByTestId('account-templates-open')).toBeVisible()

  // Preview is read-only and apply stays disabled until explicit confirmation.
  await page.getByTestId('account-templates-open').click()
  const dialog = page.getByTestId('account-templates-dialog')
  await expect(dialog).toBeVisible()
  await dialog.getByTestId('account-template-preview').click()
  const preview = dialog.getByTestId('account-template-preview-result')
  await expect(preview).toBeVisible()
  await expect(preview.locator('li')).toHaveCount(14)
  expect((await accountsOf()).filter(a => a.code.startsWith('TPL-'))).toHaveLength(0)
  const apply = dialog.getByTestId('account-template-apply')
  await expect(apply).toBeDisabled()
  await preview.getByRole('checkbox').check({ force: true })
  await expect(apply).toBeEnabled()
  if (process.env.LF_ACCOUNT_HIERARCHY_REVIEW_CAPTURE === '1') {
    await page.screenshot({ path: 'test-results/account-template-preview.png' })
  }
  await apply.click()
  await expect(dialog.getByTestId('account-template-done')).toBeVisible()
  await dialog.getByTestId('account-templates-close').click()
  await expect(dialog).toBeHidden()

  // Group versus postable distinction and nesting.
  await expect(row('TPL-ASSETS')).toHaveAttribute('data-kind', 'group')
  await expect(row('TPL-ASSETS')).toHaveAttribute('data-depth', '0')
  await expect(row('TPL-CASH')).toHaveAttribute('data-kind', 'leaf')
  await expect(row('TPL-CASH')).toHaveAttribute('data-depth', '1')
  await expect(row('TPL-CASH').getByTestId('account-kind')).not.toHaveText(await row('TPL-ASSETS').getByTestId('account-kind').innerText())

  // A posting on leaves is rolled up once; a group never receives postings.
  const chart = await accountsOf()
  const id = code => chart.find(a => a.code === code).id
  const posted = await page.request.post(api + '/journals', { headers, data: {
    debitId: id('TPL-CASH'), creditId: id('TPL-CAPITAL'), amountMinor: 1234,
    date: new Date().toISOString().slice(0, 10), memo: 'Synthetic opening capital',
    externalKey: 'hierarchy-fixture-' + spaceId,
  } })
  expect(posted.status()).toBe(201)
  const toGroup = await page.request.post(api + '/journals', { headers, data: {
    debitId: id('TPL-ASSETS'), creditId: id('TPL-CAPITAL'), amountMinor: 100,
    date: new Date().toISOString().slice(0, 10), memo: 'Synthetic group posting',
    externalKey: 'hierarchy-group-' + spaceId,
  } })
  expect(toGroup.status()).toBe(422)
  expect((await toGroup.json()).error).toBe('account_not_postable')
  await page.reload()
  await expect(row('TPL-ASSETS')).toBeVisible()
  await expect(page.getByTestId('account-balance-TPL-CASH')).toContainText('R$ 12,34')
  await expect(page.getByTestId('account-balance-TPL-ASSETS')).toContainText('R$ 12,34')
  await expect(page.getByTestId('account-balance-TPL-ASSETS')).not.toContainText('24,68')
  await expect(page.getByTestId('account-balance-TPL-EQUITY')).toContainText('R$ 12,34')

  // Hierarchy navigation: collapse and expand a group.
  const toggle = row('TPL-ASSETS').getByTestId('account-branch-toggle')
  await expect(toggle).toHaveAttribute('aria-expanded', 'true')
  await toggle.click()
  await expect(toggle).toHaveAttribute('aria-expanded', 'false')
  await expect(row('TPL-CASH')).toHaveCount(0)
  await toggle.click()
  await expect(row('TPL-CASH')).toBeVisible()
  if (process.env.LF_ACCOUNT_HIERARCHY_REVIEW_CAPTURE === '1') {
    await page.screenshot({ path: 'test-results/account-hierarchy-tree.png' })
  }

  // Cycle and class mismatch are rejected by the server and change nothing.
  const cycle = await page.request.put(api + '/accounts/' + id('TPL-ASSETS') + '/parent',
    { headers, data: { parentId: id('TPL-CASH') } })
  expect(cycle.status()).toBe(422)
  const mismatch = await page.request.put(api + '/accounts/' + id('TPL-CASH') + '/parent',
    { headers, data: { parentId: id('TPL-EXPENSES') } })
  expect(mismatch.status()).toBe(422)
  expect((await accountsOf()).find(a => a.code === 'TPL-CASH').parent_id).toBe(id('TPL-ASSETS'))

  // Replaying the template cannot duplicate codes or change history.
  await page.getByTestId('account-templates-open').click()
  await dialog.getByTestId('account-template-preview').click()
  await expect(preview).toBeVisible()
  await expect(preview.locator('li')).toHaveCount(0)
  await expect(preview).toContainText('0')
  await dialog.getByTestId('account-templates-close').click()
  const replayed = await accountsOf()
  expect(replayed.filter(a => a.code.startsWith('TPL-'))).toHaveLength(14)
  expect(replayed.find(a => a.code === 'TPL-CASH').balance_minor).toBe(1234)

  // A read-only role sees the tree but no mutation controls.
  await page.route('**/apps/librefinance/api/spaces', async route => {
    if (route.request().method() !== 'GET') return route.continue()
    const response = await route.fetch()
    const result = await response.json()
    await route.fulfill({ response, json: { ...result,
      spaces: result.spaces.map(item => String(item.id) === String(spaceId) ? { ...item, role: 'viewer' } : item) } })
  })
  await page.goto('/index.php/apps/librefinance/?spaceId=' + spaceId + '&view=accounts')
  await expect(row('TPL-ASSETS')).toBeVisible()
  await expect(page.getByTestId('account-templates-open')).toHaveCount(0)
  await expect(page.getByRole('button', { name: /Edit|Editar/ })).toHaveCount(0)
})
