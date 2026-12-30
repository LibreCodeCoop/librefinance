// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { createRequire } from 'node:module'
import { login, makeSpace } from './helpers.mjs'

// Automatic part of the audit in docs/ACCESSIBILITY.md: WCAG 2.2 A and AA rules of axe-core on every screen.
const axePath = createRequire(import.meta.url).resolve('axe-core/axe.min.js')
const tags = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']
// Documented in docs/ACCESSIBILITY.md, "Known limitations". Each one is a part of Nextcloud, not of this app.
const exceptions = [
  '#header', '#skip-actions', // the Nextcloud top bar
  '.avatardiv__initials', // initials of the Nextcloud avatar: contrast in the dark theme
]
const views = ['dashboard', 'finance', 'documents', 'payments', 'banking', 'bankAccounts', 'reports', 'spaces', 'companies',
  'contacts', 'items', 'categories', 'accounts', 'transactions', 'taxes', 'exchangeRates', 'paymentMethods', 'access',
  'fields', 'fileSettings', 'portalSettings', 'modules', 'data', 'ai']

async function seed(page) {
  await login(page)
  await makeSpace(page, 'organization')
  const id = new URL(page.url()).searchParams.get('spaceId')
  const headers = { requesttoken: await page.evaluate(() => globalThis.OC.requestToken) }
  const send = async (path, data) => {
    const response = await page.request.post('/index.php/apps/librefinance/api/spaces/' + id + path, { headers, data })
    expect(response.status(), path).toBe(201)
    return response.json()
  }
  const chart = await (await page.request.get('/index.php/apps/librefinance/api/spaces/' + id + '/accounts', { headers })).json()
  const account = code => chart.accounts.find(row => row.code === code).id
  const category = await send('/categories', { code: 'A11Y', kind: 'expense', name: 'Aluguel', accountId: account('5000') })
  const contact = await send('/contacts', { kind: 'both', name: 'Fornecedor sintético' })
  await send('/items', { sku: 'A11Y', kind: 'service', unitPriceMinor: 5000, name: 'Suporte' })
  await send('/invoices', { number: 'A11Y-1', kind: 'bill', contactId: contact.id, issueOn: '2026-12-01', dueOn: '2026-12-20',
    country: 'BR', lines: [{ description: 'Plano', quantity: 1, unitPriceMinor: 5000 }] })
  await send('/journals', { debitId: account('5000'), creditId: account('1000'), amountMinor: 5000, date: '2026-12-10',
    externalKey: 'a11y:synthetic:' + id, categoryId: category.id, memo: 'Aluguel' })
  return id
}

async function openView(page, id, view) {
  await page.goto('/index.php/apps/librefinance/?forceLanguage=pt_BR&spaceId=' + id + '&view=' + view)
  await expect(page.getByTestId('librefinance-workspace')).toHaveAttribute('data-modules-loaded', 'true')
  await expect(page.locator('#librefinance-app h1').first()).toBeVisible()
  await page.waitForLoadState('networkidle')
}

/** Serious and critical violations of what is on the page now, one line each. */
async function violations(page, where) {
  await page.addScriptTag({ path: axePath })
  const found = await page.evaluate(([exclude, values]) => globalThis.axe.run({ exclude: exclude.map(selector => [selector]) },
    { runOnly: values, resultTypes: ['violations'] }), [exceptions, tags])
  return found.violations.filter(rule => ['serious', 'critical'].includes(rule.impact))
    .flatMap(rule => rule.nodes.map(node => `${where}: ${rule.id} ${node.target.join(' ')} ${node.html.slice(0, 160)}`))
}

test('no screen has a serious or critical violation, and each one fits a width of 320 pixels', async ({ page }) => {
  test.setTimeout(480_000)
  const id = await seed(page)
  const problems = []
  for (const view of views) {
    await page.setViewportSize({ width: 1280, height: 860 })
    await openView(page, id, view)
    problems.push(...await violations(page, view))
    await page.setViewportSize({ width: 320, height: 700 })
    // The breadcrumbs measure themselves again after the change.
    const width = () => page.evaluate(() => Math.max(document.documentElement.scrollWidth, document.querySelector('.app-content').scrollWidth))
    try {
      await expect.poll(width, { timeout: 3_000 }).toBeLessThanOrEqual(320)
    } catch {
      const wide = await page.evaluate(() => [...document.querySelectorAll('.app-content *')]
        .filter(element => element.getBoundingClientRect().right > innerWidth + 0.5).slice(0, 5)
        .map(element => `${element.tagName.toLowerCase()}.${element.getAttribute('class')} ends at ${Math.round(element.getBoundingClientRect().right)}`))
      problems.push(`${view}: content is ${await width()} pixels wide; ${wide.join(', ')}`)
    }
  }
  await page.setViewportSize({ width: 1280, height: 860 })
  await page.emulateMedia({ colorScheme: 'dark' })
  for (const view of ['dashboard', 'finance', 'documents', 'reports', 'companies']) {
    await openView(page, id, view)
    problems.push(...await violations(page, view + ' (dark)'))
  }
  expect(problems).toEqual([])
})

test('dialogs have no serious violation, take the focus and give it back', async ({ page }) => {
  test.setTimeout(180_000)
  const id = await seed(page)
  const problems = []
  for (const view of ['finance', 'documents', 'contacts', 'items', 'categories', 'accounts', 'bankAccounts', 'spaces']) {
    await openView(page, id, view)
    const trigger = page.locator('.lf-view .button-vue--primary:visible').first()
    await trigger.focus()
    await page.keyboard.press('Enter')
    const dialog = page.getByRole('dialog').first()
    await expect(dialog, view).toBeVisible()
    await expect.poll(() => dialog.evaluate(node => node.contains(document.activeElement)), view).toBe(true)
    // The opening animation blends colors.
    await expect.poll(() => dialog.evaluate(node => node.getAnimations({ subtree: true }).length), view).toBe(0)
    problems.push(...await violations(page, view + ' dialog'))
    await dialog.getByRole('button', { name: 'Fechar', exact: true }).first().focus()
    await page.keyboard.press('Enter')
    await expect(dialog, view).toBeHidden()
    await expect(trigger, view).toBeFocused()
  }
  expect(problems).toEqual([])
})

test('the menu is used with the keyboard only, and the focus is visible', async ({ page }) => {
  const id = await seed(page)
  await openView(page, id, 'dashboard')
  const search = page.getByRole('searchbox', { name: 'Buscar no menu' })
  await search.focus()
  await page.keyboard.press('Shift+Tab')
  await page.keyboard.press('Tab')
  await expect(search).toBeFocused()
  await expect(page.locator('.lf-menu-search')).toHaveCSS('outline-style', 'solid')
  await page.keyboard.type('faturas')
  await page.keyboard.press('Tab')
  await expect(page.getByRole('link', { name: 'Faturas' }).first()).toBeFocused()
  await page.keyboard.press('Enter')
  await expect(page.getByRole('heading', { level: 1, name: 'Faturas' })).toBeVisible()
})
