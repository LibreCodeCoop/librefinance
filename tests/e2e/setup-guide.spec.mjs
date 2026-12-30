// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { test, expect } from '@playwright/test'
import { labIdentity, login } from './helpers.mjs'

// First-setup checklist (#627), in a new workspace of the installed app.
const APP = '/index.php/apps/librefinance/'
const headers = () => {
  const { user, password } = labIdentity()
  return { Authorization: 'Basic ' + Buffer.from(user + ':' + password).toString('base64'), 'OCS-APIREQUEST': 'true' }
}

test('a new person follows, skips, hides and reopens the first steps', async ({ page, request }) => {
  test.setTimeout(120_000)
  const created = await request.post(APP + 'api/spaces', { headers: headers(),
    data: { name: 'Setup ' + Date.now().toString(36), kind: 'personal', currency: 'BRL' } })
  expect(created.status()).toBe(201)
  const { id } = await created.json()
  await login(page)
  await page.goto(`${APP}?view=dashboard&spaceId=${id}`)
  const guide = page.getByTestId('setup-guide')
  await expect(guide.locator('[data-step]')).toHaveCount(4)
  await guide.screenshot({ path: test.info().outputPath('setup-personal.png') })

  // By keyboard: another purpose, then skip a step.
  await guide.getByRole('radio', { name: 'Minha casa' }).focus()
  await page.keyboard.press('ArrowDown')
  await expect(guide.locator('[data-step]')).toHaveCount(6)
  await guide.getByRole('button', { name: 'Pular: Informar os saldos iniciais' }).focus()
  await page.keyboard.press('Enter')
  await expect(guide.getByRole('status')).toContainText('1 de 6')
  await expect(guide.getByRole('button', { name: 'Não pular: Informar os saldos iniciais' })).toBeVisible()

  // A step opens its own screen, and is done once the record exists.
  await guide.getByRole('button', { name: 'Abrir: Criar categorias' }).click()
  await expect(page).toHaveURL(/view=categories/)
  const contact = await request.post(`${APP}api/spaces/${id}/contacts`, { headers: headers(),
    data: { name: 'Fornecedor sintético', kind: 'vendor' } })
  expect(contact.status()).toBe(201)
  await page.setViewportSize({ width: 390, height: 844 })
  await page.goto(`${APP}?view=dashboard&spaceId=${id}`)
  await expect(guide.locator('[data-step=contacts]')).toHaveAttribute('data-done', 'true')
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
  await guide.scrollIntoViewIfNeeded()
  await page.screenshot({ path: test.info().outputPath('setup-mobile.png') })

  await guide.getByRole('button', { name: 'Ocultar primeiros passos' }).click()
  await expect(guide).toBeHidden()
  await page.reload()
  await page.getByRole('button', { name: 'Mostrar primeiros passos' }).click()
  await expect(guide.locator('[data-step]')).toHaveCount(6)
})
