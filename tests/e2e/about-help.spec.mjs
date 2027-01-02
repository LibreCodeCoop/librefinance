// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { test, expect } from '@playwright/test'
import { labIdentity, login } from './helpers.mjs'

/** Hosts asked for while the test runs: the page must not load anything from outside. */
function recordHosts(page) {
  const hosts = new Set()
  page.on('request', request => {
    const url = new URL(request.url())
    if (url.protocol.startsWith('http')) hosts.add(url.host)
  })
  return hosts
}

test('anyone opens the help page by keyboard, reads the details and copies them', async ({ page, context }) => {
  const hosts = recordHosts(page)
  await context.grantPermissions(['clipboard-read', 'clipboard-write'])
  await login(page)
  const link = page.getByRole('link', { name: 'Sobre e ajuda', exact: true })
  await link.focus()
  await page.keyboard.press('Enter')
  const about = page.getByTestId('about')
  await expect(about.getByRole('heading', { name: 'Sobre e ajuda' })).toBeVisible()
  await expect(about.getByText('As issues são públicas.')).toBeVisible()
  await expect(about.locator('[data-help="security"] a')).toHaveAttribute('href', /SECURITY\.md$/)

  const shown = await about.getByLabel('Detalhes para relatar um problema').inputValue()
  expect(shown).toMatch(/^LibreFinance: \d+\.\d+\.\d+/)
  expect(shown).not.toContain(labIdentity().user)
  await about.getByRole('button', { name: 'Copiar detalhes técnicos' }).click()
  await expect(about.getByText('Detalhes técnicos copiados.')).toBeVisible()
  expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(shown)
  await page.screenshot({ path: test.info().outputPath('about.png'), fullPage: true })

  // The address opens the page again, also on a phone.
  await page.setViewportSize({ width: 390, height: 844 })
  await page.reload()
  await expect(about.getByRole('heading', { name: 'Obter ajuda' })).toBeVisible()
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
  await page.screenshot({ path: test.info().outputPath('about-mobile.png') })
  expect([...hosts]).toEqual([new URL(page.url()).host])
})

test('a person without any workspace also reaches the help page', async ({ page }) => {
  await page.goto('/index.php/login')
  await page.locator('#user').fill('lfmaintestB')
  await page.locator('#password').fill(labIdentity().password)
  await page.locator('button[type=submit]').first().click()
  await page.waitForURL(url => !url.pathname.endsWith('/login'))
  await page.goto('/index.php/apps/librefinance/')
  await page.getByRole('link', { name: 'Sobre e ajuda', exact: true }).click()
  await expect(page.getByTestId('about').getByRole('heading', { name: 'Obter ajuda' })).toBeVisible()
})
