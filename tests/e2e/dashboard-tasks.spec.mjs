// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { test, expect } from '@playwright/test'
import { goToView, login, makeSpace } from './helpers.mjs'

test('the chosen workspace feeds the Nextcloud dashboard widget', async ({ page }) => {
  test.setTimeout(120_000)
  await login(page)
  const name = await makeSpace(page, 'personal')
  const spaceId = Number(new URL(page.url()).searchParams.get('spaceId'))
  const requesttoken = await page.evaluate(() => OC.requestToken)
  const late = new Date(Date.now() - 3 * 86_400_000).toISOString().slice(0, 10)
  const created = await page.request.post('/index.php/apps/librefinance/api/spaces/' + spaceId + '/obligations', {
    headers: { requesttoken },
    data: { kind: 'payable', description: 'Conta sintética ' + name, amountMinor: 98765, issuedOn: late, dueOn: late,
      reference: 'E2E-' + name.replaceAll(' ', '-') },
  })
  expect(created.status()).toBe(201)

  await goToView(page, 'Gestões financeiras')
  const panel = page.getByTestId('dashboard-tasks')
  await panel.scrollIntoViewIfNeeded()
  const choice = panel.getByRole('switch', { name })
  await expect(choice).not.toBeChecked()
  await expect(panel.getByRole('switch', { name: 'Mostrar valores no painel' })).not.toBeChecked()
  // The native switch is a hidden input: toggle it from the keyboard, as a keyboard user does.
  await choice.focus()
  await page.keyboard.press('Space')
  await expect(panel.getByText('Widget do painel atualizado.')).toBeVisible()
  await expect(choice).toBeChecked()

  const layout = await page.request.post('/ocs/v2.php/apps/dashboard/api/v3/layout', {
    headers: { requesttoken, 'OCS-APIREQUEST': 'true' }, data: { layout: ['librefinance-tasks'] },
  })
  expect(layout.status()).toBe(200)
  await page.goto('/index.php/apps/dashboard/')
  await expect(page.getByRole('heading', { name: 'Tarefas financeiras' })).toBeVisible()
  const item = page.getByRole('link', { name: 'Conta sintética ' + name })
  await expect(item).toBeVisible()
  await expect(item).toContainText('A pagar, vencida desde')
  await expect(item).not.toContainText('987')
  await page.screenshot({ path: test.info().outputPath('dashboard-widget.png') })

  await page.goto(await item.getAttribute('href'))
  await expect(page.locator('.lf-context-identity')).toContainText(name)
  await expect(page.getByText('Conta sintética ' + name).first()).toBeVisible()
  expect(new URL(page.url()).searchParams.get('view')).toBe('finance')
})
