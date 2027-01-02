// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { readFile } from 'node:fs/promises'
import { login, makeSpace, goToView } from './helpers.mjs'

// Synthetic, hand-calculated cutoff 2026-03-31 (receivables, BRL):
//   A 10000 due 2026-03-31 (0 days), 4000 paid on the cutoff, 6000 paid after it -> 6000 not due
//   B 20000 due 2026-03-01 (30 days)                                              -> 20000 in 1-30
//   C  5000 due 2025-12-30 (91 days)                                              -> 5000 over 90
//   D   700 due 2026-03-01, cancelled natively NOW (after the cutoff)              -> still open: 1-30
//   E   900 issued 2026-05-01                                                     -> not effective, excluded
// Total outstanding 31700 (317,00); no unavailable evidence. At a cutoff on/after
// the UTC cancellation day D is a verified cancellation (no balance). An audit-less
// (imported) cancellation cannot be created over HTTP; it is covered by the
// integration and PHPUnit suites as evidence unavailable.
test('ageing report states its cutoff, drills down and exports the same scope', async ({ page }) => {
  test.setTimeout(120_000)
  await login(page)
  await makeSpace(page, 'personal')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const suffix = Date.now().toString(36).toUpperCase()
  const create = async (label, amountMinor, issuedOn, dueOn) => {
    const response = await page.request.post(api + '/obligations', { headers, data: {
      kind: 'receivable', description: 'Synthetic ageing ' + label, amountMinor, issuedOn, dueOn,
      reference: 'E2E-AGE-' + label + '-' + suffix, contactId: null,
    } })
    expect(response.status()).toBe(201)
    return (await response.json()).id
  }
  const settle = async (id, label, amountMinor, paidOn) => {
    const response = await page.request.post(api + '/obligations/' + id + '/settlements', { headers, data: {
      amountMinor, paidOn, operationKey: 'e2e:age:' + label + ':' + suffix,
    } })
    expect(response.status()).toBe(201)
  }
  const a = await create('A', 10000, '2026-01-01', '2026-03-31')
  await settle(a, 'A1', 4000, '2026-03-31')
  await settle(a, 'A2', 6000, '2026-04-01')
  await create('B', 20000, '2026-01-10', '2026-03-01')
  await create('C', 5000, '2025-12-01', '2025-12-30')
  const d = await create('D', 700, '2026-01-01', '2026-03-01')
  expect((await page.request.post(api + '/obligations/' + d + '/cancel', { headers })).status()).toBe(200)
  await create('E', 900, '2026-05-01', '2026-05-30')

  // Actual HTTP contract: exact string totals, separate currencies, bounded pages, parity.
  const query = 'direction=receivable&asOf=2026-03-31&currency=BRL'
  const summary = await page.request.get(api + '/ageing-report?' + query, { headers })
  expect(summary.status()).toBe(200)
  const totals = (await summary.json()).currencies[0]
  expect(totals.outstandingMinor).toBe('31700')
  expect(totals.evidenceUnavailable).toEqual({ count: 0, originalAmountMinor: '0' })
  expect(totals.verifiedCancelledCount).toBe(0)
  expect(totals.buckets.map(b => [b.key, b.count, b.outstandingMinor])).toEqual([
    ['not_due', 1, '6000'], ['days_1_30', 2, '20700'], ['days_31_60', 0, '0'],
    ['days_61_90', 0, '0'], ['over_90', 1, '5000'],
  ])
  const page1 = await (await page.request.get(api + '/ageing-report/detail?' + query + '&limit=2', { headers })).json()
  expect(page1.items).toHaveLength(2)
  const page2 = await (await page.request.get(api + '/ageing-report/detail?' + query + '&limit=2&afterId=' + page1.nextAfterId, { headers })).json()
  expect(page2.items).toHaveLength(2)
  expect(page2.nextAfterId).toBeNull()
  const exported = await (await page.request.get(api + '/ageing-report/export?' + query, { headers })).json()
  expect(exported.items.map(i => i.id)).toEqual([...page1.items, ...page2.items].map(i => i.id))
  expect(exported.items.reduce((sum, i) => sum + (i.outstandingMinor ?? 0), 0)).toBe(31700)

  // Cutoff on the cancellation day (UTC): D is a verified cancellation, not unavailable.
  const utcToday = new Date().toISOString().slice(0, 10)
  const later = await (await page.request.get(api + '/ageing-report?direction=receivable&asOf=' + utcToday + '&currency=BRL', { headers })).json()
  expect(later.currencies[0].verifiedCancelledCount).toBe(1)
  expect(later.currencies[0].evidenceUnavailable.count).toBe(0)
  // B 20000 + C 5000 always; A's 6000 only until its 2026-04-01 settlement; E's 900 from its 2026-05-01 issue date.
  const expectedLater = 25000 + (utcToday < '2026-04-01' ? 6000 : 0) + (utcToday >= '2026-05-01' ? 900 : 0)
  expect(later.currencies[0].outstandingMinor).toBe(String(expectedLater))
  expect((await page.request.get(api + '/ageing-report?direction=sideways&asOf=2026-03-31', { headers })).status()).toBe(422)
  expect((await page.request.get('/index.php/apps/librefinance/api/spaces/99999999/ageing-report?' + query, { headers })).status()).toBe(404)

  // Native UI.
  await goToView(page, 'Relatórios')
  await page.getByRole('button', { name: /Vencimentos de contas a pagar e a receber/ }).click()
  const view = page.getByRole('region', { name: 'Vencimentos de contas a pagar e a receber', exact: true })
  await view.locator('#lf-ageing-as-of').fill('2026-03-31')
  await view.locator('#lf-ageing-currency').fill('BRL')
  await view.getByRole('button', { name: 'Aplicar data de corte' }).click()
  await expect(view.getByText('Quitados: 0 títulos')).toBeVisible()
  await expect(view.locator('[data-verified-zero]')).toHaveAttribute('data-count', '0')
  await expect(view.locator('[data-total]')).toContainText('317,00')
  await expect(view.locator('[data-bucket="not_due"]')).toContainText('60,00')
  await expect(view.locator('[data-bucket="days_1_30"]')).toContainText('207,00')
  await expect(view.locator('[data-bucket="over_90"]')).toContainText('50,00')
  await expect(view.locator('[data-unavailable]')).toHaveCount(0)
  await expect(view.locator('[data-verified-cancelled]')).toHaveAttribute('data-count', '0')
  await view.getByText('Como este relatório é calculado?', { exact: true }).click()
  await expect(view.getByText('Só entram títulos emitidos até a data de corte', { exact: false })).toBeVisible()
  await expect(view.getByText('limites inclusivos', { exact: false })).toBeVisible()
  await expect(view.locator('tbody tr[data-state]')).toHaveCount(4)
  await expect(view.locator('tr[data-state="evidence_unavailable"]')).toHaveCount(0)
  await expect(view.locator('tr[data-state="outstanding"]')).toHaveCount(4)
  await page.screenshot({ path: 'test-results/ageing-report-applied.png', animations: 'disabled' })

  // Cutoff on/after the cancellation day: verified cancellation, counted apart.
  await view.locator('#lf-ageing-as-of').fill(utcToday)
  await view.getByRole('button', { name: 'Aplicar data de corte' }).click()
  await expect(view.locator('[data-verified-cancelled]')).toHaveAttribute('data-count', '1')
  await expect(view.locator('[data-unavailable]')).toHaveCount(0)
  // By default the list shows only what is still open; the switch brings the rest.
  await expect(view.locator('tr[data-state="verified_cancelled"]')).toHaveCount(0)
  await view.getByText('Só títulos em aberto', { exact: true }).click()
  await expect(view.locator('tr[data-state="verified_cancelled"]')).toHaveCount(1)
  await view.getByText('Só títulos em aberto', { exact: true }).click()
  await expect(view.locator('tr[data-state="verified_cancelled"]')).toHaveCount(0)
  await expect(view.locator('tr[data-state="evidence_unavailable"]')).toHaveCount(0)
  await view.locator('#lf-ageing-as-of').fill('2026-03-31')
  await view.getByRole('button', { name: 'Aplicar data de corte' }).click()
  await expect(view.locator('[data-total]')).toContainText('317,00')

  const download = page.waitForEvent('download')
  await view.getByRole('button', { name: 'Exportar CSV', exact: true }).click()
  const file = await download
  expect(file.suggestedFilename()).toBe('librefinance-ageing-receivable-2026-03-31.csv')
  const lines = (await readFile(await file.path(), 'utf8')).trimEnd().split('\r\n')
  expect(lines).toHaveLength(6) // header + four titles + cutoff footer
  expect(lines[1]).toContain('"6000"')
  expect(lines.some(line => line.includes('evidence_unavailable'))).toBe(false)
  expect(lines[5]).toContain('as_of=2026-03-31')
})

// Original regression journey, preserved: an audit-less (imported) cancellation cannot be created
// over HTTP, so the server responses below are the synthetic contract the real classifier returns
// for it (integration + PHPUnit cover the server side). Cutoff 2026-03-31, receivables, BRL:
//   A 6000 not due, B 20000 in 1-30, C 5000 over 90, D 700 cancelled without evidence -> unavailable.
// Total outstanding 31000 (310,00); unavailable evidence 1 title of 700.
test('audit-less cancellation stays evidence unavailable and out of the total', async ({ page }) => {
  test.setTimeout(120_000)
  await login(page)
  await makeSpace(page, 'personal')
  const base = { currency: 'BRL', issuedOn: '2026-01-01', partyId: null, linkedInvoiceId: null, description: '', settledByCutoffMinor: null }
  const row = (id, label, amountMinor, dueOn, outstandingMinor, daysPastDue, bucket, state, unavailableReason = null) => ({
    ...base, id, reference: 'E2E-AGE-' + label, dueOn, amountMinor, outstandingMinor, daysPastDue, bucket, state, unavailableReason,
  })
  const rows = [
    row(1, 'A', 10000, '2026-03-31', 6000, 0, 'not_due', 'outstanding'),
    row(2, 'B', 20000, '2026-03-01', 20000, 30, 'days_1_30', 'outstanding'),
    row(3, 'C', 5000, '2025-12-30', 5000, 91, 'over_90', 'outstanding'),
    row(4, 'D', 700, '2026-03-01', null, null, null, 'evidence_unavailable', 'cancelled_without_effective_date'),
  ]
  const summaryBody = { asOf: '2026-03-31', direction: 'receivable', currencies: [{
    currency: 'BRL', outstandingMinor: '31000', verifiedZeroCount: 0, verifiedCancelledCount: 0,
    evidenceUnavailable: { count: 1, originalAmountMinor: '700' },
    buckets: [
      { key: 'not_due', count: 1, outstandingMinor: '6000' }, { key: 'days_1_30', count: 1, outstandingMinor: '20000' },
      { key: 'days_31_60', count: 0, outstandingMinor: '0' }, { key: 'days_61_90', count: 0, outstandingMinor: '0' },
      { key: 'over_90', count: 1, outstandingMinor: '5000' },
    ],
  }] }
  await page.route('**/ageing-report**', async route => {
    const url = new URL(route.request().url())
    if (!url.pathname.endsWith('/detail') && !url.pathname.endsWith('/export')) {
      return route.fulfill({ json: summaryBody })
    }
    const after = Number(url.searchParams.get('afterId') || 0)
    const limit = Number(url.searchParams.get('limit') || 50)
    const rest = rows.filter(item => item.id > after)
    const items = rest.slice(0, limit)
    return route.fulfill({ json: { items, nextAfterId: rest.length > limit ? items[items.length - 1].id : null } })
  })

  const fetchJson = url => page.evaluate(async u => (await fetch(u)).json(), url)
  const api = '/index.php/apps/librefinance/api/spaces/1'
  const query = 'direction=receivable&asOf=2026-03-31&currency=BRL'
  const totals = (await fetchJson(api + '/ageing-report?' + query)).currencies[0]
  expect(totals.outstandingMinor).toBe('31000')
  expect(totals.evidenceUnavailable).toEqual({ count: 1, originalAmountMinor: '700' })
  const exported = await fetchJson(api + '/ageing-report/export?' + query)
  expect(exported.items.reduce((sum, i) => sum + (i.outstandingMinor ?? 0), 0)).toBe(31000)

  await goToView(page, 'Relatórios')
  await page.getByRole('button', { name: /Vencimentos de contas a pagar e a receber/ }).click()
  const view = page.getByRole('region', { name: 'Vencimentos de contas a pagar e a receber', exact: true })
  await view.locator('#lf-ageing-as-of').fill('2026-03-31')
  await view.locator('#lf-ageing-currency').fill('BRL')
  await view.getByRole('button', { name: 'Aplicar data de corte' }).click()
  await expect(view.locator('[data-total]')).toContainText('310,00')
  await expect(view.locator('[data-unavailable]')).toContainText('Evidência indisponível: 1 títulos')
  await expect(view.locator('tr[data-state="evidence_unavailable"]')).toContainText('Evidência indisponível')
  await expect(view.locator('tr[data-state="outstanding"]')).toHaveCount(3)
  await expect(view.locator('[data-verified-cancelled]')).toHaveAttribute('data-count', '0')

  const download = page.waitForEvent('download')
  await view.getByRole('button', { name: 'Exportar CSV', exact: true }).click()
  const file = await download
  const lines = (await readFile(await file.path(), 'utf8')).trimEnd().split('\r\n')
  expect(lines).toHaveLength(6)
  expect(lines.some(line => line.includes('evidence_unavailable'))).toBe(true)
})

// A workspace accepts few report reads at a time, so a load replaced by a newer one must not
// compete with it: the newer one would be refused as busy and the screen would show an error.
test('changing the ageing filters quickly never reads the report twice at the same time', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'personal')
  await goToView(page, 'Relatórios')
  let running = 0
  let most = 0
  const cutoffs = []
  await page.route('**/ageing-report**', async route => {
    most = Math.max(most, ++running)
    cutoffs.push(new URL(route.request().url()).searchParams.get('asOf'))
    await new Promise(resolve => setTimeout(resolve, 400))
    const response = await route.fetch()
    running--
    await route.fulfill({ response })
  })
  await page.getByRole('button', { name: /Vencimentos de contas a pagar e a receber/ }).click()
  const view = page.getByRole('region', { name: 'Vencimentos de contas a pagar e a receber', exact: true })
  for (const cutoff of ['2026-01-31', '2026-02-28', '2026-03-31']) {
    await view.locator('#lf-ageing-as-of').fill(cutoff)
    await view.getByRole('button', { name: 'Aplicar data de corte' }).click()
  }
  await expect(view.locator('time[datetime="2026-03-31"]')).toBeVisible()
  await expect(view.getByRole('alert')).toHaveCount(0)
  expect(most).toBe(1)
  // Replaced before it started: the middle cutoff is never read.
  expect(cutoffs).not.toContain('2026-02-28')
})
