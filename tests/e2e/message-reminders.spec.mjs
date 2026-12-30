// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { test, expect } from '@playwright/test'
import { goToView, login, makeSpace } from './helpers.mjs'

// Reminders in a messaging app (#620). The lab does not have the gateway app: the first part is the
// real answer without it, and the second one uses synthetic answers. The server is tested in
// tests/integration/domains/message-reminders.php.
test('the panel appears only with a channel, and asks for consent and a code', async ({ page }) => {
  test.setTimeout(150_000)
  await login(page)
  await makeSpace(page, 'personal')
  await goToView(page, 'Gestões financeiras')
  await expect(page.getByTestId('due-reminders')).toBeVisible()
  const panel = page.getByTestId('message-contact')
  await expect(panel).toHaveCount(0)

  const channels = ['signal', 'whatsappbusiness']
  let contact = null
  const requests = []
  await page.route('**/apps/librefinance/api/messages/contact**', route => {
    const method = route.request().method()
    if (method !== 'GET') requests.push([method, route.request().postDataJSON()])
    if (method === 'PUT') contact = { channel: 'whatsappbusiness', address: '***********000', confirmed: false, working: true }
    if (method === 'POST') contact = { ...contact, confirmed: true }
    if (method === 'DELETE') contact = null
    return route.fulfill({ json: { channels, contact, last: contact?.confirmed ? { status: 'sent', at: 1 } : null } })
  })
  await page.reload()
  await expect(panel).toBeVisible()
  await expect(panel).toContainText('você concorda em receber lembretes')
  await page.setViewportSize({ width: 390, height: 844 })
  await panel.scrollIntoViewIfNeeded()
  await panel.screenshot({ path: test.info().outputPath('message-contact.png') })
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
  await panel.getByRole('textbox').last().fill('+55 11 90000-0000')
  await panel.getByRole('button', { name: 'Concordar e enviar código' }).click()
  await expect(panel).toContainText('***********000 por WhatsApp')
  await panel.getByLabel('Código').fill('123456')
  await panel.getByRole('button', { name: 'Confirmar' }).click()
  await expect(panel).toContainText('O recebimento não é confirmado')
  await panel.screenshot({ path: test.info().outputPath('message-confirmed.png') })
  await panel.getByRole('button', { name: 'Parar as mensagens e apagar o endereço' }).click()
  await expect(panel.getByRole('button', { name: 'Concordar e enviar código' })).toBeVisible()
  expect(requests.map(([method]) => method)).toEqual(['PUT', 'POST', 'DELETE'])
  expect(requests[0][1].address).toBe('+55 11 90000-0000')
})
