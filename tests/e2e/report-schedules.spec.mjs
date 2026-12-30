// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { test, expect } from '@playwright/test'
import { labIdentity, login } from './helpers.mjs'

// Scheduled delivery of a saved report (#641), in the installed app.
const APP = '/index.php/apps/librefinance/'

test('a manager schedules a saved report and removes the schedule', async ({ page, request }) => {
  test.setTimeout(120_000)
  const { user, password } = labIdentity()
  const headers = { Authorization: 'Basic ' + Buffer.from(user + ':' + password).toString('base64'), 'OCS-APIREQUEST': 'true' }
  const send = async (method, path, data, status) => {
    const response = await request.fetch(APP + 'api/spaces' + path, { method, headers, data })
    expect(response.status()).toBe(status)
    return response.json()
  }
  const { id } = await send('POST', '', { name: 'Schedule ' + Date.now().toString(36), kind: 'personal', currency: 'BRL' }, 201)
  await send('PUT', `/${id}/modules/librefinance_reports`, { enabled: true }, 200)
  const report = await send('POST', `/${id}/saved-reports`,
    { name: 'Resultado sintético', kind: 'profit_loss', from: '2020-01-01', through: '2020-01-31' }, 201)

  await login(page)
  // The link of the e-mail: the saved report on the announced period.
  await page.goto(`${APP}?view=reports&spaceId=${id}&report=${report.id}&from=2026-11-01&through=2026-11-30`)
  await expect(page.getByRole('heading', { name: 'Resultado sintético' })).toBeVisible()
  await expect(page).not.toHaveURL(/report=/)
  await expect.poll(() => page.locator('input[type=date]').evaluateAll(all => all.map(field => field.value)))
    .toEqual(expect.arrayContaining(['2026-11-01', '2026-11-30']))

  const panel = page.getByTestId('report-schedules')
  await panel.getByRole('button', { name: 'Agendar entrega' }).click()
  const dialog = page.getByRole('dialog', { name: 'Agendar entrega' })
  await expect(dialog.getByRole('checkbox')).toHaveCount(1)
  await expect(dialog.getByRole('checkbox')).toBeChecked()
  await dialog.screenshot({ path: test.info().outputPath('schedule-dialog.png') })
  await dialog.getByRole('button', { name: 'Agendar', exact: true }).click()
  await expect(dialog).toBeHidden()
  await expect(panel).toContainText('Todo mês')
  await expect(panel).toContainText('E-mail para 1 pessoa')
  await page.setViewportSize({ width: 390, height: 844 })
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
  await panel.scrollIntoViewIfNeeded()
  await page.screenshot({ path: test.info().outputPath('schedule-mobile.png') })
  await panel.getByRole('button', { name: 'Remover agendamento' }).click()
  await expect(panel).not.toContainText('Todo mês')
})
