// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { test, expect } from '@playwright/test'
import { goToView, login, makeSpace } from './helpers.mjs'

test('due date reminders are off by default and keep what the person chooses', async ({ page }) => {
  test.setTimeout(120_000)
  await login(page)
  const name = await makeSpace(page, 'personal')
  const open = async () => {
    await goToView(page, 'Gestões financeiras')
    const group = page.getByTestId('due-reminders').getByRole('group', { name, exact: true })
    await group.scrollIntoViewIfNeeded()
    return group
  }
  // The native switch is a hidden input: toggle it from the keyboard, as a keyboard user does.
  const toggle = async control => {
    await control.focus()
    await page.keyboard.press('Space')
  }
  let group = await open()
  const notify = () => group.getByRole('switch', { name: 'Avisar sobre vencimentos' })
  const alarms = () => group.getByRole('switch', { name: 'Adicionar alarmes aos vencimentos nas minhas agendas' })
  const details = () => group.getByRole('switch', { name: /Mostrar nomes e valores na notificação/ })
  await expect(notify()).not.toBeChecked()
  await expect(alarms()).not.toBeChecked()
  await expect(details()).toHaveCount(0)

  await toggle(notify())
  await expect(page.getByText('Lembretes de ' + name + ' atualizados.')).toBeVisible()
  await expect(notify()).toBeChecked()
  await expect(details()).not.toBeChecked()
  await toggle(alarms())
  await expect(group.getByText('Com os dois ligados, você recebe dois lembretes')).toBeVisible()
  await page.screenshot({ path: test.info().outputPath('due-reminders.png') })

  await page.reload()
  group = await open()
  await expect(notify()).toBeChecked()
  await expect(alarms()).toBeChecked()
  await toggle(notify())
  await expect(notify()).not.toBeChecked()
})
