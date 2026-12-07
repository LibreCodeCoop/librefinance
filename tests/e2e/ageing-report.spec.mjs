// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { readFile } from 'node:fs/promises'
import { login, makeSpace, goToView } from './helpers.mjs'

// Synthetic, hand-calculated cutoff 2026-03-31 (receivables, BRL):
//   A 10000 due 2026-03-31 (0 days), 4000 paid on the cutoff, 6000 paid after it -> 6000 not due
//   B 20000 due 2026-03-01 (30 days)                                              -> 20000 in 1-30
//   C  5000 due 2025-12-30 (91 days)                                              -> 5000 over 90
//   D   700 cancelled                                                             -> evidence unavailable
//   E   900 issued 2026-05-01                                                     -> not effective, excluded
// Total outstanding 31000 (310,00); unavailable evidence 1 title of 700.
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
  expect(totals.outstandingMinor).toBe('31000')
  expect(totals.evidenceUnavailable).toEqual({ count: 1, originalAmountMinor: '700' })
  expect(totals.buckets.map(b => [b.key, b.count, b.outstandingMinor])).toEqual([
    ['not_due', 1, '6000'], ['days_1_30', 1, '20000'], ['days_31_60', 0, '0'],
    ['days_61_90', 0, '0'], ['over_90', 1, '5000'],
  ])
  const page1 = await (await page.request.get(api + '/ageing-report/detail?' + query + '&limit=2', { headers })).json()
  expect(page1.items).toHaveLength(2)
  const page2 = await (await page.request.get(api + '/ageing-report/detail?' + query + '&limit=2&afterId=' + page1.nextAfterId, { headers })).json()
  expect(page2.items).toHaveLength(2)
  expect(page2.nextAfterId).toBeNull()
  const exported = await (await page.request.get(api + '/ageing-report/export?' + query, { headers })).json()
  expect(exported.items.map(i => i.id)).toEqual([...page1.items, ...page2.items].map(i => i.id))
  expect(exported.items.reduce((sum, i) => sum + (i.outstandingMinor ?? 0), 0)).toBe(31000)
  expect((await page.request.get(api + '/ageing-report?direction=sideways&asOf=2026-03-31', { headers })).status()).toBe(422)
  expect((await page.request.get('/index.php/apps/librefinance/api/spaces/99999999/ageing-report?' + query, { headers })).status()).toBe(404)

  // Native UI.
  await goToView(page, 'Relatórios')
  await page.getByRole('button', { name: /Aging de contas a pagar e a receber/ }).click()
  const view = page.getByRole('region', { name: 'Aging de contas a pagar e a receber', exact: true })
  await view.locator('#lf-ageing-as-of').fill('2026-03-31')
  await view.locator('#lf-ageing-currency').fill('BRL')
  await view.getByRole('button', { name: 'Aplicar data de corte' }).click()
  await expect(view.getByText('Saldo zero comprovado: 0 títulos')).toBeVisible()
  await expect(view.locator('[data-total]')).toContainText('310,00')
  await expect(view.locator('[data-bucket="not_due"]')).toContainText('60,00')
  await expect(view.locator('[data-bucket="over_90"]')).toContainText('50,00')
  await expect(view.locator('[data-unavailable]')).toContainText('Evidência indisponível: 1 títulos')
  await expect(view.getByText('Só entram títulos emitidos até a data de corte', { exact: false })).toBeVisible()
  await expect(view.getByText('limites inclusivos', { exact: false })).toBeVisible()
  await expect(view.locator('tbody tr[data-state]')).toHaveCount(4)
  await expect(view.locator('tr[data-state="evidence_unavailable"]')).toContainText('Evidência indisponível')
  await expect(view.locator('tr[data-state="outstanding"]')).toHaveCount(3)
  await page.screenshot({ path: 'test-results/ageing-report-applied.png', animations: 'disabled' })

  const download = page.waitForEvent('download')
  await view.getByRole('button', { name: 'Exportar CSV', exact: true }).click()
  const file = await download
  expect(file.suggestedFilename()).toBe('librefinance-ageing-receivable-2026-03-31.csv')
  const lines = (await readFile(await file.path(), 'utf8')).trimEnd().split('\r\n')
  expect(lines).toHaveLength(6) // header + four titles + cutoff footer
  expect(lines[1]).toContain('"6000"')
  expect(lines.some(line => line.includes('evidence_unavailable'))).toBe(true)
  expect(lines[5]).toContain('as_of=2026-03-31')
})
