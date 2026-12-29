// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { test, expect } from '@playwright/test'
import { login, makeSpace, goToView, selectFinanceSpace } from './helpers.mjs'

test('authorized currency metadata changes presentation and invalid input never posts', async ({ page }) => {
  test.setTimeout(120_000)
  await login(page)
  const firstName = await makeSpace(page)
  const first = new URL(page.url()).searchParams.get('spaceId')
  const secondName = await makeSpace(page)
  const second = new URL(page.url()).searchParams.get('spaceId')
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const api = id => '/index.php/apps/librefinance/api/spaces/' + id
  for (const id of [first, second]) {
    const response = await page.request.get(api(id) + '/accounts', { headers })
    expect(response.status()).toBe(200)
    const chart = (await response.json()).accounts
    const posting = await page.request.post(api(id) + '/journals', { headers, data: {
      debitId: chart.find(row => row.code === '1000').id,
      creditId: chart.find(row => row.code === '4000').id,
      amountMinor: 1234, date: new Date().toISOString().slice(0, 10),
      memo: 'Synthetic currency context', externalKey: 'currency-fixture-' + id,
    } })
    expect(posting.status()).toBe(201)
  }
  // Fixture-only metadata changes on the authorized read contract. No foreign
  // book is created, no mutation is forwarded with a foreign currency.
  const fixtures = new Map([
    [first, { currency: 'JPY', currencyPrecision: 0, currencyMetadataVersion: 1 }],
    [second, { currency: 'KWD', currencyPrecision: 3, currencyMetadataVersion: 1 }],
  ])
  const routeFor = (id, view) => '/index.php/apps/librefinance/?spaceId=' + id + '&view=' + view
  const spaceRoute = '**/apps/librefinance/api/spaces'
  const accountRoute = '**/apps/librefinance/api/spaces/*/accounts'
  await page.route(spaceRoute, async route => {
    if (route.request().method() !== 'GET') return route.continue()
    const response = await route.fetch()
    const result = await response.json()
    await route.fulfill({ response, json: { ...result,
      spaces: result.spaces.map(row => ({ ...row, ...fixtures.get(String(row.id)) })),
    } })
  })
  await page.route(accountRoute, async route => {
    if (route.request().method() !== 'GET') return route.continue()
    const id = new URL(route.request().url()).pathname.match(/\/spaces\/(\d+)\/accounts$/)?.[1]
    const response = await route.fetch()
    const result = await response.json()
    await route.fulfill({ response, json: { ...result,
      accounts: result.accounts.map(row => ({ ...row, ...fixtures.get(id) })),
    } })
  })
  const writes = []
  // Prevent an accidental foreign-currency submission from reaching the lab.
  await page.route('**/apps/librefinance/api/spaces/*/journals', async route => {
    if (route.request().method() === 'GET') return route.continue()
    writes.push(route.request().postDataJSON())
    await route.fulfill({ status: 422, json: { error: 'synthetic_currency_fixture' } })
  })
  await page.route('**/apps/librefinance/api/spaces/*/obligations', async route => {
    if (route.request().method() === 'GET') return route.continue()
    writes.push(route.request().postDataJSON())
    await route.fulfill({ status: 422, json: { error: 'synthetic_currency_fixture' } })
  })
  const cash = page.getByRole('row').filter({ has: page.getByText('1000', { exact: true }) })
    .locator('.lf-numeric')
  await page.goto(routeFor(first, 'accounts'))
  await expect(page.locator('.lf-context-identity')).toContainText(firstName)
  await expect(cash).toContainText(/(?:¥|JPY)\s*1[.,]234/)
  if (process.env.LF_CURRENCY_CONTEXT_REVIEW_CAPTURE === '1') await page.screenshot({ path: 'test-results/currency-context-jpy.png' })
  await goToView(page, 'Movimentações')
  await page.getByRole('button', { name: 'Registrar', exact: true }).click()
  const form = page.getByRole('dialog', { name: 'Registrar movimentação' })
  await form.getByRole('button', { name: /Vai acontecer/ }).click()
  await form.getByRole('textbox', { name: 'Descrição' }).fill('Synthetic invalid JPY')
  await form.getByRole('textbox', { name: 'Valor' }).fill('1,2')
  await form.getByRole('button', { name: 'Salvar', exact: true }).click()
  await expect(form.getByRole('alert')).toContainText('Valor fora dos limites admitidos.')
  expect(writes).toHaveLength(0)
  await page.keyboard.press('Escape')
  await selectFinanceSpace(page, secondName)
  await goToView(page, 'Plano de contas')
  await expect(page.locator('.lf-context-identity')).toContainText(secondName)
  await expect(cash).toContainText(/KWD\s*1[.,]234/)
  if (process.env.LF_CURRENCY_CONTEXT_REVIEW_CAPTURE === '1') await page.screenshot({ path: 'test-results/currency-context-kwd.png' })
  await goToView(page, 'Movimentações')
  await page.getByRole('button', { name: 'Registrar', exact: true }).click()
  await expect(form.getByRole('textbox', { name: 'Valor' })).toHaveValue('')
  await expect(form.getByRole('textbox', { name: 'Valor' })).toHaveAttribute('placeholder', '0,000')
  await page.keyboard.press('Escape')

  fixtures.set(second, { currency: 'KWD', currencyPrecision: null, currencyMetadataVersion: 1 })
  await page.goto(routeFor(second, 'accounts'))
  await expect(cash).toContainText('Indisponível')
  await goToView(page, 'Movimentações')
  await page.getByRole('button', { name: 'Registrar', exact: true }).click()
  await form.getByRole('button', { name: /Vai acontecer/ }).click()
  await form.getByRole('textbox', { name: 'Descrição' }).fill('Synthetic unknown precision')
  await form.getByRole('textbox', { name: 'Valor' }).fill('1')
  await form.getByRole('button', { name: 'Salvar', exact: true }).click()
  await expect(form.getByRole('alert')).toContainText('Valor fora dos limites admitidos.')
  expect(writes).toHaveLength(0)
  await page.unroute(spaceRoute)
  await page.unroute(accountRoute)
  await page.goto(routeFor(second, 'accounts'))
  await expect(cash).toContainText('R$ 12,34')

  // Restored BRL context: locale decimal entry still yields exact minor units.
  // The intercepted obligation route answers 422, so nothing is stored.
  await goToView(page, 'Movimentações')
  await page.getByRole('button', { name: 'Registrar', exact: true }).click()
  await form.getByRole('button', { name: /Vai acontecer/ }).click()
  await form.getByRole('textbox', { name: 'Descrição' }).fill('Synthetic BRL minor units')
  await form.getByRole('textbox', { name: 'Valor' }).fill('12,34')
  await form.getByRole('button', { name: 'Salvar', exact: true }).click()
  await expect.poll(() => writes.length).toBe(1)
  expect(writes[0].amountMinor).toBe(1234)
  expect(writes[0].description).toBe('Synthetic BRL minor units')
})

test('multi-leg journals display the full functional total and every account', async ({ page }) => {
  await login(page)
  await makeSpace(page)
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const response = await page.request.get(api + '/accounts', { headers })
  expect(response.status()).toBe(200)
  const chart = (await response.json()).accounts
  const account = code => chart.find(row => row.code === code)
  const cash = account('1000')
  const revenue = account('4000')
  const expense = account('5000')
  const date = new Date().toISOString().slice(0, 10)
  const posted = await page.request.post(api + '/journals', { headers, data: {
    debitId: cash.id, creditId: revenue.id, amountMinor: 1234, date,
    memo: 'Synthetic two-leg display control', externalKey: 'journal-display-' + spaceId,
  } })
  expect(posted.status()).toBe(201)
  const read = await page.request.get(api + '/journals', { headers })
  expect(read.status()).toBe(200)
  const ledger = await read.json()
  const control = ledger.journals.find(row => row.memo === 'Synthetic two-leg display control')
  expect(control).toBeTruthy()
  // The server's native multi-leg boundary is exercised by advanced.php.
  // Only the authorized GET presentation is substituted here; no new write API.
  const fixture = { ...control, id: control.id + 10000000, memo: 'Synthetic multi-leg display',
    postings: [{ accountId: revenue.id, amountMinor: -12000 },
      { accountId: cash.id, amountMinor: 10000 }, { accountId: expense.id, amountMinor: 2000 }] }
  const routePattern = '**/apps/librefinance/api/spaces/' + spaceId + '/journals'
  await page.route(routePattern, route => route.request().method() === 'GET'
    ? route.fulfill({ json: { ...ledger, journals: [fixture, control] } }) : route.continue())
  await page.goto('/index.php/apps/librefinance/?spaceId=' + spaceId + '&view=transactions')
  const row = page.getByRole('row').filter({ hasText: fixture.memo })
  await expect(row.locator('.lf-numeric')).toContainText('120,00')
  await expect(row.getByRole('cell').filter({ hasText: cash.name })).toContainText(expense.name)
  await expect(row.getByRole('cell', { name: revenue.name, exact: true })).toBeVisible()
  await expect(page.getByRole('row').filter({ hasText: control.memo }).locator('.lf-numeric')).toContainText('12,34')
  await page.goto('/index.php/apps/librefinance/?spaceId=' + spaceId + '&view=dashboard')
  const recent = page.locator('.lf-activity-list li').filter({ hasText: fixture.memo })
  // The overview lists money that moved, as in Movements: what entered the account, without the part kept as an expense.
  await expect(recent.locator('.lf-activity-value')).toContainText('100,00')
  await page.unrouteAll({ behavior: 'wait' })
})

// Real servers books, no response substitution: every enabled currency is
// created, posted to, displayed and reported at its own exact scale.
for (const [code, amountMinor, shown, scale] of [
  // The negative lookahead rejects any extra fraction digits, so a
  // two-decimal rendering (5.000,00 / 12.345,00) cannot satisfy the match.
  ['JPY', 5000, /(?<![\d.,])(?:¥|JPY)\s*5[.,]000(?![.,]?\d)/, 0],
  ['KWD', 12345, /(?<![\d.,])KWD\s*12[.,]345(?![.,]?\d)/, 3],
]) {
  test('a real ' + code + ' book posts, displays and reports in its own precision', async ({ page }) => {
    test.setTimeout(120_000)
    await login(page)
    const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
    const root = '/index.php/apps/librefinance/api'
    const created = await page.request.post(root + '/spaces', { headers, data: {
      name: 'Synthetic ' + code + ' smoke ' + Date.now().toString(36), kind: 'personal', currency: code,
    } })
    expect(created.status()).toBe(201)
    const spaceId = (await created.json()).id
    const chart = (await (await page.request.get(root + '/spaces/' + spaceId + '/accounts', { headers })).json()).accounts
    for (const row of chart) {
      expect(row.currency).toBe(code)
      expect(row.currencyPrecision).toBe(scale)
    }
    const cash = chart.find(row => row.code === '1000')
    const posted = await page.request.post(root + '/spaces/' + spaceId + '/journals', { headers, data: {
      debitId: cash.id, creditId: chart.find(row => row.code === '4000').id, amountMinor,
      date: new Date().toISOString().slice(0, 10), memo: 'Synthetic ' + code + ' smoke',
      externalKey: 'currency-smoke-' + code + '-' + spaceId,
    } })
    expect(posted.status()).toBe(201)
    await page.goto('/index.php/apps/librefinance/?spaceId=' + spaceId + '&view=accounts')
    await expect(page.getByRole('row').filter({ has: page.getByText('1000', { exact: true }) })
      .locator('.lf-numeric')).toContainText(shown)
    if (process.env.LF_CURRENCY_CONTEXT_REVIEW_CAPTURE === '1') {
      await page.screenshot({ path: 'test-results/currency-real-' + code.toLowerCase() + '.png' })
    }
    const ledger = await page.request.get(root + '/spaces/' + spaceId + '/general-ledger?accountId='
      + cash.id + '&from=2000-01-01&through=2099-12-31', { headers })
    expect(ledger.status()).toBe(200)
    const report = await ledger.json()
    expect(report.currency).toBe(code)
    expect(report.currencyPrecision).toBe(scale)
    expect(report.closingMinor).toBe(String(amountMinor))
  })
}
