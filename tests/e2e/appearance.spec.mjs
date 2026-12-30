// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { test, expect } from '@playwright/test'
import { goToView, labIdentity, login } from './helpers.mjs'

// The user's own theme (#598), against the installed app.
const APP = '/index.php/apps/librefinance/'
const headers = () => {
  const { user, password } = labIdentity()
  return { Authorization: 'Basic ' + Buffer.from(user + ':' + password).toString('base64'), 'OCS-APIREQUEST': 'true' }
}
const save = async (request, theme) => {
  const response = await request.put(APP + 'api/appearance', { headers: headers(), data: { theme } })
  expect(response.status()).toBe(200)
}
const luminance = (page, selector) => page.locator(selector).first().evaluate(element => {
  const context = Object.assign(document.createElement('canvas'), { width: 1, height: 1 }).getContext('2d')
  context.fillStyle = getComputedStyle(element).getPropertyValue('--color-main-background')
  context.fillRect(0, 0, 1, 1)
  const [r, g, b] = context.getImageData(0, 0, 1, 1).data
  return Math.round(0.2126 * r + 0.7152 * g + 0.0722 * b)
})

// Every visible text of the app and its overlays under 4.5:1 against its solid background.
// Disabled controls are exempt (WCAG 1.4.3).
const lowContrast = page => page.evaluate(() => {
  const context = Object.assign(document.createElement('canvas'), { width: 1, height: 1 }).getContext('2d', { willReadFrequently: true })
  const paint = colors => {
    context.clearRect(0, 0, 1, 1)
    for (const color of colors) { context.fillStyle = color; context.fillRect(0, 0, 1, 1) }
    return [...context.getImageData(0, 0, 1, 1).data]
  }
  const light = ([r, g, b]) => [r, g, b].map(v => v / 255).map(v => v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4)
    .reduce((sum, v, i) => sum + v * [0.2126, 0.7152, 0.0722][i], 0)
  const found = new Set()
  const roots = document.querySelectorAll('#librefinance-app, body > .modal-mask, body > .v-popper__popper')
  for (const root of roots) {
    const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT)
    while (walker.nextNode()) {
      const element = walker.currentNode.parentElement
      if (!walker.currentNode.data.trim() || !element.checkVisibility({ opacityProperty: true, visibilityProperty: true })) continue
      if (element.closest(':disabled, [aria-disabled=true], .hidden-visually, script, style')) continue
      const layers = []
      for (let at = element; at; at = at.parentElement) {
        layers.unshift(getComputedStyle(at).backgroundColor)
        if (paint([layers[0]])[3] === 255) break
      }
      if (paint([layers[0]])[3] !== 255) continue
      const back = light(paint(layers))
      const text = light(paint([...layers, getComputedStyle(element).color]))
      const ratio = (Math.max(back, text) + 0.05) / (Math.min(back, text) + 0.05)
      if (ratio < 4.5) found.add(`${ratio.toFixed(2)} ${element.className || element.tagName}: ${walker.currentNode.data.trim().slice(0, 40)}`)
    }
  }
  return [...found]
})

// The screens need a workspace with content; another suite may have created one already.
test.beforeAll(async ({ request }) => {
  const spaces = await (await request.get(APP + 'api/spaces', { headers: headers() })).json()
  if (spaces.spaces?.length) return
  const { id } = await (await request.post(APP + 'api/spaces', { headers: headers(), data: { name: 'Aparência sintética', kind: 'organization', currency: 'BRL' } })).json()
  for (const module of ['librefinance_invoicing', 'librefinance_obligations']) {
    expect((await request.put(APP + `api/spaces/${id}/modules/${module}`, { headers: headers(), data: { enabled: true } })).status()).toBe(200)
  }
  const { accounts } = await (await request.get(APP + `api/spaces/${id}/accounts`, { headers: headers() })).json()
  const code = wanted => accounts.find(account => account.code === wanted).id
  const posted = await request.post(APP + `api/spaces/${id}/journals`, { headers: headers(), data: { debitId: code('1000'), creditId: code('4000'),
    amountMinor: 123456, date: new Date().toISOString().slice(0, 10), memo: 'Synthetic income', externalKey: 'appearance-' + Date.now() } })
  expect(posted.status()).toBe(201)
})

test.afterEach(async ({ request }) => { await save(request, 'nextcloud') })

test('a person chooses each option by keyboard and only LibreFinance changes', async ({ page, request }) => {
  await save(request, 'nextcloud')
  await page.emulateMedia({ colorScheme: 'light' })
  await login(page)
  await expect(page.locator('#librefinance-app')).not.toHaveClass(/lf-themed/)
  await goToView(page, 'Gestões financeiras')
  const panel = page.getByTestId('appearance')
  await expect(panel.getByRole('radio', { name: 'Igual ao Nextcloud' })).toBeChecked()
  await panel.getByRole('radio', { name: 'Igual ao Nextcloud' }).focus()
  await page.keyboard.press('ArrowRight')
  await expect(panel.getByRole('radio', { name: 'Claro' })).toBeChecked()
  await expect(page.locator('#librefinance-app')).toHaveAttribute('data-theme-light', 'light')
  await panel.getByRole('radio', { name: 'Claro' }).focus()
  await page.keyboard.press('ArrowRight')
  await expect(panel.getByRole('radio', { name: 'Escuro' })).toBeChecked()
  await expect(page.locator('#librefinance-app')).toHaveAttribute('data-theme-dark', 'dark')
  expect(await luminance(page, '#lf-appearance-heading')).toBeLessThan(60)
  expect(await luminance(page, '#header')).toBeGreaterThan(200)
  await expect(panel.getByRole('link', { name: /aparência e acessibilidade/ })).toHaveAttribute('href', /settings\/user\/theming$/)
  await panel.screenshot({ path: test.info().outputPath('panel-dark.png') })
})

test('the page arrives in the chosen theme before any script runs', async ({ page, request }) => {
  await save(request, 'dark')
  await login(page)
  const html = await (await page.request.get(APP)).text()
  expect(html).toMatch(/<div id="librefinance-app" class="lf-themed" data-theme-dark="dark">/)
  await save(request, 'nextcloud')
  expect(await (await page.request.get(APP)).text()).toContain('<div id="librefinance-app"></div>')
})

test('high contrast and reduced motion of the system are kept', async ({ page, request }) => {
  await save(request, 'dark')
  await page.emulateMedia({ contrast: 'more', reducedMotion: 'reduce' })
  await login(page)
  const app = page.locator('#librefinance-app')
  await expect(app).toHaveAttribute('data-theme-dark-highcontrast', 'dark-highcontrast')
  expect(await app.evaluate(e => getComputedStyle(e).getPropertyValue('--animation-quick').trim())).toBe('0')
  await page.emulateMedia({ contrast: 'no-preference', reducedMotion: 'no-preference' })
  await expect(app).not.toHaveAttribute('data-theme-dark-highcontrast')
})

for (const viewport of [{ width: 1280, height: 860 }, { width: 390, height: 844 }]) {
  for (const [theme, system] of [['light', 'dark'], ['dark', 'light'], ['nextcloud', 'dark']]) {
    test(`${theme} over a ${system} system stays readable at ${viewport.width}px`, async ({ page, request }) => {
      test.setTimeout(240_000) // loads seven screens
      await save(request, theme)
      await page.setViewportSize(viewport)
      await page.emulateMedia({ colorScheme: system })
      await login(page)
      const dark = theme === 'dark' || (theme === 'nextcloud' && system === 'dark')
      const problems = []
      for (const view of ['dashboard', 'finance', 'documents', 'payments', 'reports', 'contacts', 'spaces']) {
        await page.goto(APP + '?view=' + view)
        await expect(page.locator('.lf-product-name')).toBeAttached()
        await page.waitForLoadState('networkidle')
        await expect(page.getByRole('heading', { name: 'Visão geral', exact: true })).toHaveCount(view === 'dashboard' ? 1 : 0)
        const value = await luminance(page, '[data-testid="librefinance-workspace"]')
        expect(value < 60, view + ' is dark').toBe(dark)
        problems.push(...(await lowContrast(page)).map(text => view + ' ' + text))
        await page.screenshot({ path: test.info().outputPath(view + '.png') })
      }
      // A dialog is added outside the app and must still have the theme.
      await page.getByRole('button', { name: 'Nova gestão', exact: true }).click()
      await expect(page.getByRole('dialog')).toBeVisible()
      await page.waitForTimeout(500) // the opening animation mixes colors
      expect(await luminance(page, '[role=dialog]') < 60, 'dialog is dark').toBe(dark)
      problems.push(...(await lowContrast(page)).map(text => 'dialog ' + text))
      await page.screenshot({ path: test.info().outputPath('dialog.png') })
      expect([...new Set(problems)]).toEqual([])
    })
  }
}
