// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { test, expect } from '@playwright/test'
import { login, makeSpace, goToView, openRowAction } from './helpers.mjs'

test('native duplicate review distinguishes evidence, discards stale results and preserves records', async ({ page }) => {
  test.setTimeout(240_000)
  await login(page)
  await makeSpace(page, 'organization')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const request = async (method, path, code, data) => {
    const response = await page.request.fetch(api + path, { method, headers,
      ...(data === undefined ? {} : { data }) })
    expect(response.status()).toBe(code)
    return response.json()
  }
  const contact = await request('POST', '/contacts', 201, { name: 'Synthetic supplier A', kind: 'vendor' })
  const other = await request('POST', '/contacts', 201, { name: 'Synthetic supplier B', kind: 'vendor' })
  const payload = { number: 'DUP..REF-A', kind: 'bill', contactId: contact.id,
    issueOn: '2026-11-20', dueOn: '2026-12-20', country: 'BR',
    lines: [{ description: 'Synthetic purchase', quantity: 1, unitPriceMinor: 12345 }] }
  const first = await request('POST', '/invoices', 201, payload)
  const near = await request('POST', '/invoices', 201,
    { ...payload, number: 'DUP-REF-B', issueOn: '2026-11-23' })
  const unrelated = await request('POST', '/invoices', 201,
    { ...payload, number: 'DUP-OTHER', contactId: other.id })
  const originKey = { sourceNamespace: 'erp', sourceCompany: 'COMP-1', resource: 'bill',
    sourceRecordId: 'SRC-100' }
  await request('POST', '/invoices/' + first.id + '/origin-identity', 201, originKey)
  // 50 more same-party, same-total documents dated near the evidence produce a second
  // 50-row cursor page even after the exact-origin document is excluded.
  const pageIds = [near.id]
  for (let i = 0; i < 50; i++) {
    const extra = await request('POST', '/invoices', 201,
      // Due earlier, so the reviewed document stays on the first page of the list.
      { ...payload, number: 'DUP-PAGE-' + i, issueOn: '2026-11-21', dueOn: '2026-12-10' })
    pageIds.push(extra.id)
  }
  const readInvoices = async () => {
    const all = []
    let cursor = 0
    do {
      const result = await request('GET', '/invoices?afterId=' + cursor, 200)
      all.push(...result.invoices)
      if (result.nextAfterId !== null && result.nextAfterId !== undefined) {
        expect(result.nextAfterId).toBeGreaterThan(cursor)
      }
      cursor = result.nextAfterId
    } while (cursor !== null && cursor !== undefined)
    return all
  }
  const readState = async () => ({
    invoices: await request('GET', '/invoices', 200),
    allInvoices: await readInvoices(),
    journals: await request('GET', '/journals', 200),
    accounts: await request('GET', '/accounts', 200),
    obligations: await request('GET', '/obligations', 200),
  })
  const before = await readState()
  const writes = []
  page.on('request', r => {
    if (r.method() !== 'GET' && r.url().includes('/apps/librefinance/api/')) {
      writes.push(r.method() + ' ' + r.url())
    }
  })
  // API fixtures were created after the initial shell populated its catalog.
  await page.reload()
  await goToView(page, 'Faturas')
  await page.getByRole('button', { name: 'Nova fatura', exact: true }).click()
  const dialog = page.getByRole('dialog', { name: 'Nova fatura' })
  await dialog.getByRole('button', { name: /Compra Vou pagar/ }).click()
  const panel = dialog.getByRole('region', { name: 'Possíveis documentos duplicados' })
  await panel.getByRole('button', { name: 'Verificar possíveis duplicidades' }).click()
  const find = panel.getByRole('button', { name: 'Buscar candidatos' })
  await find.click()
  await expect(panel.getByRole('status')).toContainText('Selecione uma contraparte')
  await dialog.getByRole('textbox', { name: 'Número', exact: true }).fill(payload.number)
  await dialog.locator('#lf-invoice-contact').click()
  await page.getByRole('option').filter({ hasText: 'Synthetic supplier A' }).click()
  await dialog.locator('#lf-invoice-date').fill('2026-11-20')
  const total = panel.getByRole('textbox', { name: 'Total do documento de origem (opcional)' })
  await total.fill('123,45')
  await find.click()
  const row = id => panel.locator('[data-candidate-id="' + id + '"]')
  await expect(row(first.id)).toContainText('Mesma referência')
  await expect(row(first.id)).toContainText('Mesmo valor exato')
  await expect(row(near.id)).toContainText('Data de emissão em até três dias')
  await expect(row(unrelated.id)).toHaveCount(0)
  await expect(row(first.id)).toContainText('R$ 123,45')
  // Possible duplicates carry explicit origin states; a reference is never an origin.
  await expect(row(first.id).locator('[data-origin-badge="verified"]')).toContainText('SRC-100')
  await expect(row(near.id).locator('[data-origin-badge="unknown"]')).toContainText('Origem desconhecida')
  if (process.env.LF_DUPLICATE_REVIEW_CAPTURE === '1') {
    await panel.screenshot({ path: 'test-results/invoice-duplicates-create.png' })
  }

  let arrived
  let release
  const pending = new Promise(resolve => { arrived = resolve })
  const gate = new Promise(resolve => { release = resolve })
  await page.route('**/invoice-duplicate-candidates?*', async route => {
    const response = await route.fetch()
    arrived(response.status())
    await gate
    await route.fulfill({ response })
  }, { times: 1 })
  try {
    await find.click()
    expect(await pending).toBe(200)
    await dialog.getByRole('textbox', { name: 'Número', exact: true }).fill('DISTINCT-REF')
    await total.fill('9,99')
    await expect(row(first.id)).toHaveCount(0)
    await find.click()
    await expect(panel.getByRole('status')).toContainText('Nenhum candidato encontrado')
    const delayed = page.waitForResponse(r => r.url().includes('/invoice-duplicate-candidates?')
      && new URL(r.url()).searchParams.get('reference') === payload.number)
    release()
    expect((await delayed).status()).toBe(200)
    await expect(row(first.id)).toHaveCount(0)
    await expect(panel.getByRole('status')).toContainText('Nenhum candidato encontrado')
  } finally { release() }

  // Exact verified origin match is a separate card, not a possible duplicate.
  await dialog.getByRole('textbox', { name: 'Número', exact: true }).fill(payload.number)
  await total.fill('123,45')
  await panel.getByRole('textbox', { name: 'Namespace de origem' }).fill(originKey.sourceNamespace)
  await panel.getByRole('textbox', { name: 'Empresa de origem' }).fill(originKey.sourceCompany)
  await panel.getByRole('textbox', { name: 'Recurso de origem' }).fill(originKey.resource)
  const record = panel.getByRole('textbox', { name: 'ID do registro de origem' })
  await record.fill(originKey.sourceRecordId)
  await find.click()
  const match = panel.locator('[data-origin-match]')
  await expect(match).toContainText('#' + first.id)
  await expect(match).toContainText('SRC-100')
  await expect(row(first.id)).toHaveCount(0)
  await expect(row(near.id).locator('[data-origin-badge="unknown"]')).toBeVisible()

  // Cursor pagination: 51 candidates remain once the exact-origin document is excluded.
  const items = panel.locator('[data-candidate-id]')
  const loadMore = panel.getByRole('button', { name: 'Carregar mais', exact: true })
  const candidateIds = () => items.evaluateAll(nodes => nodes.map(node => Number(node.dataset.candidateId)))
  await expect(items).toHaveCount(50)
  expect(await candidateIds()).toEqual(pageIds.slice(0, 50))
  const secondPage = page.waitForRequest(r => r.url().includes('/invoice-duplicate-candidates?')
    && new URL(r.url()).searchParams.get('afterId') === String(pageIds[49]))
  await loadMore.click()
  await secondPage
  await expect(items).toHaveCount(51)
  const allIds = await candidateIds()
  expect(allIds).toEqual(pageIds)
  expect(new Set(allIds).size).toBe(allIds.length)
  expect([...allIds].sort((a, b) => a - b)).toEqual(allIds)
  await expect(row(first.id)).toHaveCount(0)
  await expect(match).toContainText('#' + first.id)
  await expect(loadMore).toHaveCount(0)

  // A stale response is discarded after the key changes.
  let staleArrived
  let staleRelease
  const stalePending = new Promise(resolve => { staleArrived = resolve })
  const staleGate = new Promise(resolve => { staleRelease = resolve })
  await page.route('**/invoice-duplicate-candidates?*', async route => {
    const response = await route.fetch()
    staleArrived(response.status())
    await staleGate
    await route.fulfill({ response })
  }, { times: 1 })
  try {
    await find.click()
    expect(await stalePending).toBe(200)
    await record.fill('SRC-999')
    await expect(match).toHaveCount(0)
    await find.click()
    await expect(panel.locator('[data-origin-not-found]')).toBeVisible()
    // Barrier: the delayed response must be delivered (or its cancellation observed)
    // before asserting the final state; no fixed sleep.
    const staleSettled = page.waitForEvent('requestfinished', {
      predicate: r => r.url().includes('/invoice-duplicate-candidates?')
        && new URL(r.url()).searchParams.get('sourceRecordId') === originKey.sourceRecordId,
      timeout: 10000,
    }).then(() => 'finished', () => 'timeout')
    const staleFailed = page.waitForEvent('requestfailed', {
      predicate: r => r.url().includes('/invoice-duplicate-candidates?')
        && new URL(r.url()).searchParams.get('sourceRecordId') === originKey.sourceRecordId,
      timeout: 10000,
    }).then(() => 'canceled', () => 'timeout')
    staleRelease()
    expect(await Promise.race([staleSettled, staleFailed])).not.toBe('timeout')
    // Let the UI process the delivered response before the final assertions.
    await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))))
    await expect(match).toHaveCount(0)
    await expect(panel.locator('[data-origin-not-found]')).toBeVisible()
  } finally { staleRelease() }
  await dialog.getByRole('button', { name: 'Cancelar', exact: true }).click()
  await openRowAction(page.getByRole('row').filter({ hasText: payload.number }), 'Ver detalhes')
  const detail = page.getByRole('dialog', { name: 'Detalhes da fatura' })
  const review = detail.getByRole('region', { name: 'Possíveis documentos duplicados' })
  await review.getByRole('button', { name: 'Verificar possíveis duplicidades' }).click()
  await review.getByRole('button', { name: 'Buscar candidatos' }).click()
  await expect(review.locator('[data-candidate-id="' + first.id + '"]')).toHaveCount(0)
  const candidate = review.locator('[data-candidate-id="' + near.id + '"]')
  await expect(candidate).toContainText('DUP-REF-B')
  if (process.env.LF_DUPLICATE_REVIEW_CAPTURE === '1') {
    await review.screenshot({ path: 'test-results/invoice-duplicates-detail.png' })
  }

  // Denied access: a real 404 denial body (as returned to a non-member) clears
  // earlier candidates and shows only the error alert.
  await page.route('**/invoice-duplicate-candidates?*', route => route.fulfill({
    status: 404, contentType: 'application/json', body: JSON.stringify({ error: 'space_not_found' }),
  }), { times: 1 })
  await review.getByRole('button', { name: 'Buscar candidatos' }).click()
  await expect(review.getByRole('alert')).toBeVisible()
  await expect(review.locator('[data-candidate-id]')).toHaveCount(0)
  await expect(review.getByRole('button', { name: 'Carregar mais', exact: true })).toHaveCount(0)
  // Restore successful results (the denial route was single-use) for the navigation check.
  await review.getByRole('button', { name: 'Buscar candidatos' }).click()
  await expect(candidate).toContainText('DUP-REF-B')

  // Zero financial writes: no mutating API call after the setup, and records are unchanged.
  expect(writes).toEqual([])
  expect(await readState()).toEqual(before)
  await candidate.getByRole('button', { name: 'Detalhes', exact: true }).click()
  await expect(detail.getByRole('heading', { name: 'DUP-REF-B', exact: true })).toBeVisible()
  expect(await request('GET', '/invoices', 200)).toEqual(before.invoices)
  expect(await readInvoices()).toEqual(before.allInvoices)
  expect(writes).toEqual([])
  expect(await readState()).toEqual(before)
  expect(await request('GET', '/journals', 200)).toEqual(before.journals)
  expect(await request('GET', '/accounts', 200)).toEqual(before.accounts)
  expect(await request('GET', '/obligations', 200)).toEqual(before.obligations)
})
