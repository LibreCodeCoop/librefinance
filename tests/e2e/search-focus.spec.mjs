// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { test, expect } from '@playwright/test'
import { login, makeSpace } from './helpers.mjs'

// The person keeps typing while the server answers slowly: the field never
// locks nor loses the focus, the abandoned search is aborted and the list ends
// with the answer to the final text. Synthetic data only.
test('a search field keeps the focus and the typed text while the server searches', async ({ page }) => {
  test.setTimeout(150_000)
  await login(page)
  await makeSpace(page, 'organization')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const request = async (method, path, code, data) => {
    const response = await page.request.fetch(api + path, { method, headers, ...(data === undefined ? {} : { data }) })
    expect(response.status(), method + ' ' + path).toBe(code)
    return response.json()
  }
  const tag = Date.now().toString(36)
  const chart = {}
  for (const account of (await request('GET', '/accounts', 200)).accounts) chart[account.code] = account.id
  const names = ['Searchable alpha', 'Searchable beta']
  const contacts = []
  for (const name of names) contacts.push(await request('POST', '/contacts', 201, { name, kind: 'both' }))
  for (const [index, name] of names.entries()) {
    await request('POST', '/invoices', 201, { number: name.toUpperCase().replace(' ', '-'), kind: 'invoice', contactId: contacts[index].id,
      issueOn: '2026-12-10', dueOn: '2026-12-20', country: 'BR',
      lines: [{ description: name, quantity: 1, unitPriceMinor: 1000 }] })
    await request('POST', '/items', 201, { sku: 'SEARCH-' + index, name, kind: 'service', unitPriceMinor: 1000 })
  }
  await request('POST', '/imports', 201, { bankAccountId: chart['1000'], csv: 'id,date,amount,description\n'
    + names.map((name, index) => 's' + index + tag + ',2026-12-2' + index + ',-10.00,' + name + '\n').join('') })

  // Every read of a searched list takes long enough to type during it.
  await page.route(url => url.pathname.startsWith(api) && url.searchParams.get('search'), async route => {
    await new Promise(resolve => setTimeout(resolve, 900))
    await route.continue().catch(() => {})
  })

  for (const [view, field] of [
    ['finance', '#lf-activity-search'], ['documents', '#lf-invoice-search'], ['banking', '#lf-bank-search'],
    ['contacts', '#lf-contacts-search'], ['items', '.lf-search-field input'],
  ]) {
    await test.step(view, async () => {
      await page.goto('/index.php/apps/librefinance/?spaceId=' + spaceId + '&forceLanguage=pt_BR&view=' + view)
      const input = page.locator(field)
      const spinner = page.locator('.lf-search__spinner')
      const row = text => page.locator('tbody tr').filter({ hasText: new RegExp(text.replace(' ', '[ -]'), 'i') })
      await expect(row(names[0]).first()).toBeVisible()
      await expect(row(names[1]).first()).toBeVisible()
      await expect(spinner).toHaveCount(0)
      await input.click()
      await input.evaluate(element => {
        window.searchProblems = []
        element.addEventListener('blur', () => window.searchProblems.push('blur'))
        new MutationObserver(() => { if (element.disabled) window.searchProblems.push('disabled') })
          .observe(element, { attributes: true, attributeFilter: ['disabled'] })
      })
      const intact = async text => {
        await expect(input).toBeFocused()
        await expect(input).toHaveValue(text)
        expect(await page.evaluate(() => window.searchProblems)).toEqual([])
      }
      const sent = text => page.waitForRequest(r => new URL(r.url()).searchParams.get('search') === text)
      // Without results: the hardest case, the list empties and the field must stay.
      let search = sent('Searchable zzz')
      await page.keyboard.type('Searchable zzz')
      await search
      await expect(spinner).toBeVisible()
      // The previous rows wait on screen instead of blinking.
      await expect(row(names[0]).first()).toBeVisible()
      await intact('Searchable zzz')
      await expect(row(names[0])).toHaveCount(0)
      await expect(spinner).toHaveCount(0)
      await intact('Searchable zzz')

      // Typing during a search abandons it.
      for (let i = 0; i < 3; i++) await page.keyboard.press('Backspace')
      search = sent('Searchable alp')
      const abandoned = page.waitForEvent('requestfailed', r => new URL(r.url()).searchParams.get('search') === 'Searchable alp')
      await page.keyboard.type('alp')
      await search
      await page.keyboard.type('ha')
      await abandoned
      await expect(row(names[0]).first()).toBeVisible()
      await expect(row(names[1])).toHaveCount(0)
      await expect(spinner).toHaveCount(0)
      await intact('Searchable alpha')

      // Typed and undone during a search: the same text is searched again.
      search = sent('Searchable')
      for (let i = 0; i < 6; i++) await page.keyboard.press('Backspace')
      await search
      await page.keyboard.type('x')
      await page.keyboard.press('Backspace')
      await expect(row(names[1]).first()).toBeVisible()
      await expect(spinner).toHaveCount(0)
      await intact('Searchable')

      // Emptying it, by hand or with the clear button, lists everything again, still in the field.
      await page.keyboard.press('ControlOrMeta+a')
      await page.keyboard.press('Backspace')
      await expect(spinner).toHaveCount(0)
      await expect(row(names[0]).first()).toBeVisible()
      await intact('')
      await page.keyboard.type('zzz')
      await expect(row(names[0])).toHaveCount(0)
      const clear = page.getByRole('button', { name: 'Limpar busca' })
      await expect(clear.locator('svg')).toBeVisible()
      await clear.click()
      await expect(row(names[0]).first()).toBeVisible()
      await expect(input).toBeFocused()
      await expect(input).toHaveValue('')
    })
  }
})
