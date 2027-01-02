// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { test, expect } from '@playwright/test'
import { labIdentity } from './helpers.mjs'

test('an administrator reads the backup reports and hides paid services', async ({ page }) => {
  const adminPassword = process.env.LF_TEST_ADMIN_PASSWORD
  test.skip(!adminPassword, 'Needs the synthetic administrator of the disposable installation')
  await page.goto('/index.php/login')
  await page.locator('#user').fill('synthetictestadmin')
  await page.locator('#password').fill(adminPassword)
  await page.locator('button[type=submit]').first().click()
  await page.waitForURL(url => !url.pathname.endsWith('/login'), { timeout: 25_000 })
  await page.goto('/index.php/settings/admin/librefinance')
  const card = page.getByTestId('backup-status')
  await expect(card.locator('[data-state]')).toHaveCount(2)
  await expect(card).not.toContainText(/protegid/i)
  const paid = card.getByRole('link', { name: /Professional help|Ajuda profissional/ })
  const services = card.getByRole('switch')
  await expect(paid).toBeVisible()
  await card.screenshot({ path: test.info().outputPath('backup-status.png') })
  await services.focus()
  await page.keyboard.press('Space')
  await expect(paid).toBeHidden()
  await services.focus()
  await page.keyboard.press('Space')
  await expect(paid).toBeVisible()
})

test('a user does not reach the administrator reports', async ({ page }) => {
  const { user, password } = labIdentity()
  const response = await page.request.get('/index.php/apps/librefinance/api/backup-status', {
    headers: { Authorization: 'Basic ' + Buffer.from(user + ':' + password).toString('base64'), 'OCS-APIREQUEST': 'true' },
  })
  expect(response.status()).toBe(403)
})
