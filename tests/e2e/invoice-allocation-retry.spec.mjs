// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { test, expect } from '@playwright/test'
import { login, makeSpace, goToView } from './helpers.mjs'

// Issue #378: an interrupted response to a manual allocation is retried with the
// same operation key and produces exactly one allocation. Synthetic data only;
// the captured key is redacted from the evidence.
test('interrupted invoice allocation response is retried without duplicating the payment', async ({ page }) => {
  test.setTimeout(120_000)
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
  const contact = await request('POST', '/contacts', 201, { name: 'Synthetic retry customer', kind: 'both' })
  const chart = {}
  for (const account of (await request('GET', '/accounts', 200)).accounts) chart[account.code] = account.id
  const invoice = await request('POST', '/invoices', 201, { number: 'RETRY-A', kind: 'invoice',
    contactId: contact.id, issueOn: '2026-11-20', dueOn: '2026-12-20', country: 'BR',
    lines: [{ description: 'Synthetic service', quantity: 1, unitPriceMinor: 10000 }] })
  await request('POST', '/invoices/' + invoice.id + '/issue', 200, {})
  await request('POST', '/journals', 201, { debitId: chart['1000'], creditId: chart['4000'],
    amountMinor: 10000, date: '2026-11-20', memo: 'Synthetic retry deposit', externalKey: 'retry:deposit' })

  // Second synthetic document to prove that editing the request starts a new attempt.
  const second = await request('POST', '/invoices', 201, { number: 'RETRY-B', kind: 'invoice',
    contactId: contact.id, issueOn: '2026-11-20', dueOn: '2026-12-20', country: 'BR',
    lines: [{ description: 'Synthetic service', quantity: 1, unitPriceMinor: 10000 }] })
  await request('POST', '/invoices/' + second.id + '/issue', 200, {})
  await request('POST', '/journals', 201, { debitId: chart['1000'], creditId: chart['4000'],
    amountMinor: 10000, date: '2026-11-20', memo: 'Synthetic edit deposit', externalKey: 'retry:deposit-b' })
  await request('POST', '/journals', 201, { debitId: chart['1000'], creditId: chart['4000'],
    amountMinor: 6000, date: '2026-11-20', memo: 'Synthetic edited deposit', externalKey: 'retry:deposit-c' })

  const keys = []
  const keysB = []
  let interrupted = false
  let interruptedB = false
  await page.route('**/invoices/' + invoice.id + '/allocations', async route => {
    keys.push(route.request().postDataJSON().operationKey)
    if (!interrupted) {
      interrupted = true
      // The server processes the request, but the client never receives the answer.
      await route.fetch()
      await route.abort('connectionreset')
      return
    }
    await route.continue()
  })
  await page.route('**/invoices/' + second.id + '/allocations', async route => {
    keysB.push(route.request().postDataJSON().operationKey)
    if (!interruptedB) {
      interruptedB = true
      await route.fetch()
      await route.abort('connectionreset')
      return
    }
    await route.continue()
  })

  const openAllocation = async (number) => {
    await page.reload()
    await goToView(page, 'Faturas')
    await page.getByRole('row').filter({ hasText: number }).getByRole('button', { name: 'Detalhes' }).click()
    const dialog = page.getByRole('dialog', { name: 'Detalhes da fatura' })
    await dialog.getByRole('button', { name: 'Vincular movimentação já registrada' }).click()
    return dialog
  }
  const pick = async (dialog, label, index = 0) => {
    await dialog.getByRole('combobox', { name: label }).click()
    await page.getByRole('option').nth(index).click()
  }

  const detail = await openAllocation('RETRY-A')
  await pick(detail, 'Conta financeira')
  await detail.getByRole('textbox', { name: 'Valor movimentado' }).fill('100,00')
  await pick(detail, 'Lançamento contabilizado')

  const submit = detail.getByRole('button', { name: 'Associar sem duplicar movimento' })
  await submit.click()
  await expect(detail.getByRole('alert').or(page.getByRole('alert')).first()).toBeVisible()
  await expect.poll(() => keys.length).toBe(1)
  // The pending key survives the network failure: the unchanged retry reuses it.
  await submit.click()
  await expect.poll(() => keys.length).toBe(2)
  expect(keys[1]).toBe(keys[0])
  expect(keys[0]).toMatch(/^alloc:[A-Za-z0-9-]{12,}$/)

  const saved = await request('GET', '/invoices/' + invoice.id, 200)
  expect(saved.allocations).toHaveLength(1)
  expect(saved.invoice.paid_minor).toBe(10000)
  expect(saved.invoice.status).toBe('paid')

  // Editing the request after an ambiguous failure starts a new attempt (new key).
  const edited = await openAllocation('RETRY-B')
  await pick(edited, 'Conta financeira')
  await edited.getByRole('textbox', { name: 'Valor movimentado' }).fill('100,00')
  await pick(edited, 'Lançamento contabilizado')
  const submitB = edited.getByRole('button', { name: 'Associar sem duplicar movimento' })
  await submitB.click()
  await expect.poll(() => keysB.length).toBe(1)
  await edited.getByRole('textbox', { name: 'Valor movimentado' }).fill('60,00')
  await pick(edited, 'Lançamento contabilizado')
  await submitB.click()
  await expect.poll(() => keysB.length).toBe(2)
  expect(keysB[1]).not.toBe(keysB[0])
  expect(keysB[1]).toMatch(/^alloc:[A-Za-z0-9-]{12,}$/)

  // Evidence is redacted: only the shape of the key is recorded, never its value.
  console.log('allocation retry evidence', JSON.stringify({ attempts: keys.length,
    sameKey: keys[0] === keys[1], editedStartsNewKey: keysB[0] !== keysB[1], key: '[redacted]',
    allocations: saved.allocations.length, status: saved.invoice.status }))
})
