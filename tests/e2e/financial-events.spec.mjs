// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { test, expect } from '@playwright/test'
import { labIdentity, login } from './helpers.mjs'

// Events for Nextcloud Flow and webhooks (#615): the choice of the workspace, and the Flow conditions.
const APP = '/index.php/apps/librefinance/'

test('a manager chooses the events and Flow knows the financial record', async ({ page, request }) => {
  test.setTimeout(150_000)
  const { user, password } = labIdentity()
  const headers = { Authorization: 'Basic ' + Buffer.from(user + ':' + password).toString('base64'), 'OCS-APIREQUEST': 'true' }
  const created = await request.post(APP + 'api/spaces', { headers, data: { name: 'Events ' + Date.now().toString(36), kind: 'personal', currency: 'BRL' } })
  const { id } = await created.json()

  await login(page)
  await page.goto(`${APP}?view=modules&spaceId=${id}`)
  const panel = page.getByTestId('financial-events')
  await expect(panel).toContainText(`número de espaço ${id}`)
  const issued = panel.getByRole('switch', { name: 'Fatura emitida' }).or(panel.getByRole('checkbox', { name: 'Fatura emitida' }))
  await expect(issued).not.toBeChecked()
  await panel.getByText('Fatura emitida').click()
  await expect(issued).toBeChecked()
  await page.reload()
  await expect(issued).toBeChecked()
  await panel.scrollIntoViewIfNeeded()
  await page.screenshot({ path: test.info().outputPath('events-panel.png') })
  await page.setViewportSize({ width: 390, height: 844 })
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)

  // The personal Flow settings of Nextcloud, where the entity and the conditions are registered.
  await page.setViewportSize({ width: 1280, height: 900 })
  await page.goto('/index.php/settings/user/workflow')
  const flow = await page.evaluate(() => performance.getEntriesByType('resource').some(item => item.name.includes('/librefinance/js/flow.js')))
  expect(flow).toBe(true)
  await page.screenshot({ path: test.info().outputPath('flow-settings.png') })
})
