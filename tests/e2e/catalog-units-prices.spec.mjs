// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { test, expect } from '@playwright/test'
import { login, makeSpace, goToView, labIdentity } from './helpers.mjs'

// Synthetic data only. Prices are exact minor units; null means missing, 0 means free.
test('catalog items keep unit and sale/purchase prices independent of the legacy price', async ({ page, browser }) => {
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
  const token = Date.now().toString(36).toUpperCase()

  // Product, service, missing price and archived fixtures.
  const product = await request('POST', '/items', 201, { sku: 'PRD-' + token, name: 'Synthetic product',
    kind: 'product', unitPriceMinor: 1000, unitCode: 'un', unitLabel: 'Unit',
    salePriceMinor: 1500, purchasePriceMinor: 0 })
  expect(product).toMatchObject({ unit_code: 'UN', unit_label: 'Unit', unit_price_minor: 1000,
    sale_price_minor: 1500, purchase_price_minor: 0 })
  const service = await request('POST', '/items', 201, { sku: 'SRV-' + token, name: 'Synthetic service',
    kind: 'service', unitPriceMinor: 2500, unitCode: 'H', unitLabel: 'Hour', salePriceMinor: 2500 })
  expect(service.purchase_price_minor).toBeNull()
  expect(service.pricing_mapping).toBe('catalog-item-pricing.v1')
  const legacy = await request('POST', '/items', 201, { sku: 'LEG-' + token, name: 'Synthetic legacy item',
    kind: 'service', unitPriceMinor: 700 })
  expect(legacy).toMatchObject({ unit_code: null, unit_label: null,
    sale_price_minor: null, purchase_price_minor: null, unit_price_minor: 700 })
  const archived = await request('POST', '/items', 201, { sku: 'ARC-' + token, name: 'Synthetic archived item',
    kind: 'product', unitPriceMinor: 300, purchasePriceMinor: 200 })
  await request('PUT', '/items/' + archived.id, 200, { sku: 'ARC-' + token, name: 'Synthetic archived item',
    kind: 'product', unitPriceMinor: 300, active: false })

  // Validation and duplicate SKU over HTTP.
  await request('POST', '/items', 409, { sku: 'PRD-' + token, name: 'Duplicate', kind: 'product', unitPriceMinor: 1 })
  expect((await request('POST', '/items', 422, { sku: 'BAD1' + token, name: 'x', kind: 'product',
    unitPriceMinor: 1, salePriceMinor: -1 })).error).toBe('invalid_sale_price')
  expect((await request('POST', '/items', 422, { sku: 'BAD2' + token, name: 'x', kind: 'product',
    unitPriceMinor: 1, purchasePriceMinor: '10' })).error).toBe('invalid_purchase_price')
  expect((await request('POST', '/items', 422, { sku: 'BAD3' + token, name: 'x', kind: 'product',
    unitPriceMinor: 1, salePriceMinor: 10.5 })).error).toBe('invalid_sale_price')
  expect((await request('POST', '/items', 422, { sku: 'BAD4' + token, name: 'x', kind: 'product',
    unitPriceMinor: 1, unitCode: 'bad code!' })).error).toBe('invalid_unit_code')

  // An issued-style document keeps its own line values when the catalog changes.
  const contact = await request('POST', '/contacts', 201, { name: 'Synthetic supplier', kind: 'both' })
  const invoice = await request('POST', '/invoices', 201, { number: 'CAT-' + token, kind: 'bill',
    contactId: contact.id, issueOn: '2028-03-20', dueOn: '2028-12-31', country: 'BR',
    lines: [{ description: 'Synthetic product', quantity: 1, unitPriceMinor: 1500 }] })
  expect(invoice.id).toBeTruthy()
  await request('POST', '/invoices/' + invoice.id + '/issue', 200, {})
  const invoicesBefore = await request('GET', '/invoices', 200)
  const invoiceBefore = await request('GET', '/invoices/' + invoice.id, 200)
  expect(invoiceBefore.invoice.status).toBe('issued')
  expect(invoiceBefore.lines.length).toBeGreaterThan(0)
  expect(invoiceBefore.lines[0]).toMatchObject({ unit_price_minor: 1500 })

  await page.reload()
  await goToView(page, 'Produtos e serviços')
  const row = sku => page.locator('[data-item-sku="' + sku + '"]')
  await expect(row('PRD-' + token).locator('[data-col="sale"]')).toContainText('15,00')
  await expect(row('PRD-' + token).locator('[data-col="purchase"]')).toContainText('0,00')
  await expect(row('LEG-' + token).locator('[data-col="sale"]')).toHaveText('—')
  await expect(row('LEG-' + token).locator('[data-col="purchase"]')).toHaveText('—')
  await expect(row('ARC-' + token)).toContainText('Inativo')
  if (process.env.LF_CATALOG_CAPTURE === '1') {
    await page.getByTestId('item-table').screenshot({ path: 'test-results/catalog-units-prices-list.png' })
  }

  // Edit only the sale price in the native dialog; purchase price and legacy price stay.
  await row('PRD-' + token).getByRole('button', { name: /Editar|Edit/ }).click()
  const dialog = page.getByRole('dialog')
  const sale = dialog.getByRole('textbox', { name: /Sale price|Preço de venda/ })
  await expect(sale).toHaveValue(/15,00/)
  await expect(dialog.getByRole('textbox', { name: /Purchase price|Preço de compra/ })).toHaveValue(/0,00/)
  await sale.fill('18,50')
  if (process.env.LF_CATALOG_CAPTURE === '1') {
    await dialog.screenshot({ path: 'test-results/catalog-units-prices-edit.png' })
  }
  await dialog.getByRole('button', { name: 'Salvar cadastro' }).click()
  await expect(dialog).toBeHidden()
  const listed = (await request('GET', '/items', 200)).items.find(i => i.id === product.id)
  expect(listed).toMatchObject({ sale_price_minor: 1850, purchase_price_minor: 0, unit_price_minor: 1000, unit_code: 'UN' })

  // Clearing a field sends null (missing), distinct from 0 (free).
  await row('PRD-' + token).getByRole('button', { name: /Editar|Edit/ }).click()
  await dialog.getByRole('textbox', { name: /Purchase price|Preço de compra/ }).fill('')
  await dialog.getByRole('button', { name: 'Salvar cadastro' }).click()
  await expect(dialog).toBeHidden()
  const cleared = (await request('GET', '/items', 200)).items.find(i => i.id === product.id)
  expect(cleared).toMatchObject({ sale_price_minor: 1850, purchase_price_minor: null })

  // Equivalent textual price ("18,5" == 1850) is not a change: a concurrent purchase-price
  // edit made after the dialog opened is preserved, not overwritten with a stale value.
  const productBody = extra => ({ sku: 'PRD-' + token, name: 'Synthetic product', kind: 'product',
    unitPriceMinor: 1000, active: true, ...extra })
  await row('PRD-' + token).getByRole('button', { name: /Editar|Edit/ }).click()
  await expect(dialog.getByRole('textbox', { name: /Purchase price|Preço de compra/ })).toHaveValue('')
  await request('PUT', '/items/' + product.id, 200, productBody({ purchasePriceMinor: 321 }))
  await dialog.getByRole('textbox', { name: /Sale price|Preço de venda/ }).fill('18,5')
  const concurrentPut = page.waitForRequest(r => r.method() === 'PUT' && r.url().endsWith('/items/' + product.id))
  await dialog.getByRole('button', { name: 'Salvar cadastro' }).click()
  // The unchanged sale price must not be sent at all.
  expect(Object.keys((await concurrentPut).postDataJSON())).not.toContain('salePriceMinor')
  await expect(dialog).toBeHidden()
  const concurrent = (await request('GET', '/items', 200)).items.find(i => i.id === product.id)
  expect(concurrent).toMatchObject({ sale_price_minor: 1850, purchase_price_minor: 321 })
  await request('PUT', '/items/' + product.id, 200, productBody({ purchasePriceMinor: null }))

  // Unit code is compared after ASCII uppercase normalization: "un" == stored "UN" is not a
  // change, so a concurrent code change to "KG" is preserved; a genuine change is sent.
  const codeField = () => dialog.getByRole('textbox', { name: /Unit code|Código da unidade/ })
  await row('PRD-' + token).getByRole('button', { name: /Editar|Edit/ }).click()
  await expect(codeField()).toHaveValue('UN')
  await request('PUT', '/items/' + product.id, 200, productBody({ unitCode: 'KG' }))
  await codeField().fill(' un ')
  await dialog.getByRole('textbox', { name: /Sale price|Preço de venda/ }).fill('18,50')
  await dialog.getByRole('button', { name: 'Salvar cadastro' }).click()
  await expect(dialog).toBeHidden()
  expect((await request('GET', '/items', 200)).items.find(i => i.id === product.id)).toMatchObject({ unit_code: 'KG' })
  await request('PUT', '/items/' + product.id, 200, productBody({ unitCode: 'UN' }))

  // Legacy unit price accepts an explicit zero; sale price is untouched.
  await row('SRV-' + token).getByRole('button', { name: /Editar|Edit/ }).click()
  await dialog.getByRole('textbox', { name: /Unit price|Preço unitário/ }).fill('0,00')
  await dialog.getByRole('button', { name: 'Salvar cadastro' }).click()
  await expect(dialog).toBeHidden()
  const zeroLegacy = (await request('GET', '/items', 200)).items.find(i => i.id === service.id)
  expect(zeroLegacy).toMatchObject({ unit_price_minor: 0, sale_price_minor: 2500, purchase_price_minor: null })

  // The form counts supplementary-plane characters as one code point (no native maxlength):
  // 40 are saved, 41 are blocked client-side with an inline error.
  const labelField = () => dialog.getByRole('textbox', { name: /^(Unit|Unidade)$/ })
  const emoji40 = '😀'.repeat(40)
  await row('SRV-' + token).getByRole('button', { name: /Editar|Edit/ }).click()
  await labelField().fill(emoji40 + '😀')
  const itemPuts = []
  const trackPut = r => { if (r.method() === 'PUT' && /\/items\/\d+$/.test(r.url())) itemPuts.push(r) }
  page.on('request', trackPut)
  await dialog.getByRole('button', { name: 'Salvar cadastro' }).click()
  await expect(dialog.getByRole('alert')).toBeVisible()
  expect(itemPuts).toHaveLength(0)
  expect((await request('GET', '/items', 200)).items.find(i => i.id === service.id).unit_label).toBe('Hour')
  await labelField().fill(emoji40)
  const okPut = page.waitForResponse(r => r.request().method() === 'PUT' && /\/items\/\d+$/.test(r.url()))
  await dialog.getByRole('button', { name: 'Salvar cadastro' }).click()
  expect((await okPut).ok()).toBe(true)
  page.off('request', trackPut)
  expect(itemPuts).toHaveLength(1)
  await expect(dialog).toBeHidden()
  expect((await request('GET', '/items', 200)).items.find(i => i.id === service.id).unit_label).toBe(emoji40)
  await request('PUT', '/items/' + service.id, 200, { sku: 'SRV-' + token, name: 'Synthetic service',
    kind: 'service', unitPriceMinor: 0, active: true, unitLabel: 'Hour' })

  // Unit label length counts Unicode code points: 40 accepted, 41 rejected.
  const unicode40 = 'ç'.repeat(40)
  const unicodeItem = await request('POST', '/items', 201, { sku: 'UNI-' + token, name: 'Unicode unit',
    kind: 'product', unitPriceMinor: 1, unitLabel: unicode40 })
  expect(unicodeItem.unit_label).toBe(unicode40)
  expect((await request('POST', '/items', 422, { sku: 'UNJ-' + token, name: 'Unicode unit',
    kind: 'product', unitPriceMinor: 1, unitLabel: unicode40 + 'ç' })).error).toBe('invalid_unit_label')

  // Unit sorts by the displayed label, falling back to the code; missing units sort last.
  const codeOnly = await request('POST', '/items', 201, { sku: 'COD-' + token, name: 'Code only item',
    kind: 'product', unitPriceMinor: 1, unitCode: 'AA' })
  expect(codeOnly.unit_label).toBeNull()
  await page.reload()
  await goToView(page, 'Produtos e serviços')
  await page.getByRole('columnheader', { name: /(Sort loaded records by|Ordenar registros carregados por) (Unit|Unidade)$/ }).getByRole('button').click()
  const order = await page.locator('[data-item-sku]').evaluateAll(rows => rows.map(r => r.getAttribute('data-item-sku')))
  // Displayed units: code "AA", label "çççç…", "Hour", "Unit".
  expect(order.slice(0, 4)).toEqual(['COD-' + token, 'UNI-' + token, 'SRV-' + token, 'PRD-' + token])
  expect(order.slice(4).sort()).toEqual(['ARC-' + token, 'LEG-' + token].sort())

  // While a save is pending, every editable price field is disabled.
  let release
  const held = new Promise(resolve => { release = resolve })
  await page.route('**/items/' + codeOnly.id, async route => {
    if (route.request().method() === 'PUT') await held
    await route.continue()
  })
  await row('COD-' + token).getByRole('button', { name: /Editar|Edit/ }).click()
  await dialog.getByRole('textbox', { name: /Sale price|Preço de venda/ }).fill('1,00')
  await dialog.getByRole('button', { name: 'Salvar cadastro' }).click()
  for (const name of [/Unit price|Preço unitário/, /Sale price|Preço de venda/, /Purchase price|Preço de compra/]) {
    await expect(dialog.getByRole('textbox', { name })).toBeDisabled()
  }
  await expect(dialog.getByRole('button', { name: 'Salvar cadastro' })).toBeDisabled()
  release()
  await expect(dialog).toBeHidden()
  await page.unroute('**/items/' + codeOnly.id)
  expect((await request('GET', '/items', 200)).items.find(i => i.id === codeOnly.id))
    .toMatchObject({ sale_price_minor: 100 })

  // A save cancelled in the UI that later succeeds refreshes the list without unmounting the
  // view, so a new draft opened meanwhile is preserved.
  let releaseCancelled
  const heldCancelled = new Promise(resolve => { releaseCancelled = resolve })
  await page.route('**/items/' + codeOnly.id, async route => {
    if (route.request().method() === 'PUT') await heldCancelled
    await route.continue()
  })
  await row('COD-' + token).getByRole('button', { name: /Editar|Edit/ }).click()
  await dialog.getByRole('textbox', { name: /Sale price|Preço de venda/ }).fill('2,00')
  const cancelledPut = page.waitForRequest(r => r.method() === 'PUT' && r.url().endsWith('/items/' + codeOnly.id))
  await dialog.getByRole('button', { name: 'Salvar cadastro' }).click()
  await cancelledPut
  await page.keyboard.press('Escape')
  await expect(dialog).toBeHidden()
  await page.getByRole('button', { name: /Novo produto ou serviço|New product or service/ }).click()
  const draftName = dialog.getByRole('textbox', { name: /^(Name|Nome)/ }).first()
  // The cancelled save is still held: the fresh draft must not inherit its working state.
  await expect(draftName).toBeEnabled()
  await draftName.fill('Synthetic draft survives')
  releaseCancelled()
  await expect.poll(async () => (await request('GET', '/items', 200)).items
    .find(i => i.id === codeOnly.id).sale_price_minor).toBe(200)
  await expect(row('COD-' + token).locator('[data-col="sale"]')).toContainText('2,00')
  await expect(dialog).toBeVisible()
  await expect(draftName).toHaveValue('Synthetic draft survives')
  await page.keyboard.press('Escape')
  await expect(dialog).toBeHidden()
  await page.unroute('**/items/' + codeOnly.id)

  // Legacy item is unchanged by unrelated edits and by the migration (no inferred prices).
  const untouched = (await request('GET', '/items', 200)).items.find(i => i.id === legacy.id)
  expect(untouched).toMatchObject({ unit_price_minor: 700, sale_price_minor: null,
    purchase_price_minor: null, unit_code: null, unit_label: null, active: true })

  // Existing document lines are unaffected by catalog edits.
  expect(await request('GET', '/invoices', 200)).toEqual(invoicesBefore)
  expect((await request('GET', '/invoices/' + invoice.id, 200)).lines).toEqual(invoiceBefore.lines)

  // A search term with consecutive periods is encoded as %2E, so the client route guard
  // (which rejects a literal "..") does not turn it into an invalid-request error.
  await page.goto('/index.php/apps/librefinance/?spaceId=' + spaceId)
  await goToView(page, 'Produtos e serviços')
  const dotted = page.waitForResponse(r => r.request().method() === 'GET'
    && r.url().includes('/items?') && r.url().includes('search=a%2E%2Eb'))
  await page.locator('input[type=search].lf-search-field, .lf-search-field input[type=search]').first().fill('a..b')
  expect((await dotted).status()).toBe(200)
  await expect(page.getByRole('status').filter({ hasText: /Searching all records|Buscando em todos os registros/ })).toHaveCount(0)
  await expect(page.getByText(/invalid.request|requisição inválida/i)).toHaveCount(0)

  // Permission denial: a viewer reads independent prices but cannot mutate, in UI and HTTP.
  await request('POST', '/members', 200, { uid: 'lfmaintestB', role: 'viewer' })
  const context = await browser.newContext({ baseURL: new URL(page.url()).origin })
  try {
    const viewer = await context.newPage()
    await viewer.goto('/index.php/login')
    await viewer.locator('#user').fill('lfmaintestB')
    await viewer.locator('#password').fill(labIdentity().password)
    await viewer.locator('button[type=submit]').first().click()
    await viewer.waitForURL(url => !url.pathname.endsWith('/login'), { timeout: 25_000 })
    await viewer.goto('/index.php/apps/librefinance/?spaceId=' + spaceId)
    await goToView(viewer, 'Produtos e serviços')
    const viewerRow = viewer.locator('[data-item-sku="PRD-' + token + '"]')
    await expect(viewerRow.locator('[data-col="sale"]')).toContainText('18,50')
    await expect(viewerRow.locator('[data-col="purchase"]')).toHaveText('—')
    await expect(viewer.getByRole('button', { name: /Novo produto ou serviço|New product or service/ })).toHaveCount(0)
    await expect(viewerRow.getByRole('button', { name: /Editar|Edit/ })).toHaveCount(0)
    await viewerRow.getByRole('button', { name: /Visualizar |Ver |View |Detalhes|Details/ }).click()
    await expect(viewer.getByRole('dialog').getByRole('button', { name: 'Salvar cadastro' })).toHaveCount(0)
    await viewer.keyboard.press('Escape')

    const viewerHeaders = { requesttoken: await viewer.evaluate(() => OC.requestToken) }
    const denied = (method, path, data) => viewer.request.fetch(api + path, { method, headers: viewerHeaders, data })
    expect((await denied('GET', '/items')).status()).toBe(200)
    expect((await denied('POST', '/items', { sku: 'DENY-' + token, name: 'Denied', kind: 'product',
      unitPriceMinor: 1, salePriceMinor: 5, unitCode: 'UN' })).status()).toBe(403)
    expect((await denied('PUT', '/items/' + product.id, { sku: 'PRD-' + token, name: 'Denied',
      kind: 'product', unitPriceMinor: 1000, salePriceMinor: 1 })).status()).toBe(403)
    const unchanged = (await request('GET', '/items', 200)).items.find(i => i.id === product.id)
    expect(unchanged).toMatchObject({ sale_price_minor: 1850, unit_price_minor: 1000, name: 'Synthetic product' })
  } finally {
    await context.close()
  }
})
