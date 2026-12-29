// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { test, expect } from '@playwright/test'
import { login, makeSpace, goToView, openRowAction, closeDialog, movementActionNames } from './helpers.mjs'

test('native draft correction, stale recovery, confirmed removal and issued denial', async ({ page }) => {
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
  const contact = await request('POST', '/contacts', 201, { name: 'Synthetic customer', kind: 'both' })
  const payload = { number: 'EDIT-A', kind: 'invoice', contactId: contact.id,
    issueOn: '2026-11-20', dueOn: '2026-12-20', country: 'BR',
    lines: [{ description: 'Synthetic service', quantity: 1, unitPriceMinor: 10000 }] }
  const edited = await request('POST', '/invoices', 201, payload)
  const removable = await request('POST', '/invoices', 201, { ...payload, number: 'EDIT-REMOVE' })
  const issued = await request('POST', '/invoices', 201, { ...payload, number: 'EDIT-ISSUED' })
  await request('POST', '/invoices/' + issued.id + '/issue', 200, {})
  const lines = [{ description: 'Corrected service', quantity: 2, unitPriceMinor: 12345 }]
  const body = (version, extra = {}) => ({ expectedVersion: version, contactId: contact.id,
    issueOn: '2026-11-20', dueOn: '2026-12-21', country: 'BR', lines, ...extra })
  const ledgerBefore = await request('GET', '/journals', 200)

  // Server-side denials: stale revision, issued document, unknown evidence-free removal of issued.
  await request('PUT', '/invoices/' + issued.id, 409, body(1))
  await request('DELETE', '/invoices/' + issued.id + '?expectedVersion=1', 409)

  await page.reload()
  await goToView(page, 'Faturas')
  const row = number => page.getByRole('row').filter({ hasText: number })
  await openRowAction(row('EDIT-A'), 'Ver detalhes')
  const detail = page.getByRole('dialog', { name: 'Detalhes da fatura' })
  await detail.getByRole('button', { name: 'Editar rascunho' }).click()
  const edit = page.getByRole('dialog', { name: 'Editar rascunho' })
  await edit.getByRole('textbox', { name: 'Descrição da linha 1' }).fill('Corrected service')
  await edit.getByRole('textbox', { name: 'Preço unitário' }).fill('123,45')

  // Another operator revises the draft after this form was opened.
  await request('PUT', '/invoices/' + edited.id, 200, body(0))
  await edit.getByRole('button', { name: 'Salvar alterações' }).click()
  await expect(edit.getByRole('alert')).toContainText('foi alterado desde que você o abriu')
  await edit.getByRole('button', { name: 'Recarregar a versão mais recente' }).click()
  await expect(edit.getByRole('alert')).toHaveCount(0)
  await expect(edit.getByRole('button', { name: 'Salvar alterações' })).toBeEnabled()
  await edit.getByRole('textbox', { name: 'Preço unitário' }).fill('150,00')
  await edit.getByRole('button', { name: 'Salvar alterações' }).click()
  await expect(page.getByRole('status').filter({ hasText: 'Rascunho atualizado.' })).toBeVisible()
  const saved = await request('GET', '/invoices/' + edited.id, 200)
  expect(saved.invoice.version).toBe(2)
  expect(saved.invoice.total_minor).toBe(30000)
  expect(saved.invoice.number).toBe('EDIT-A')
  if (process.env.LF_DRAFT_EDIT_CAPTURE === '1') {
    await page.screenshot({ path: 'test-results/invoice-draft-edit.png' })
  }

  // Confirmed removal leaves an audited tombstone with a stable identity.
  await closeDialog(page.getByRole('dialog', { name: 'Detalhes da fatura' }))
  await openRowAction(row('EDIT-REMOVE'), 'Ver detalhes')
  await page.getByRole('dialog', { name: 'Detalhes da fatura' })
    .getByRole('button', { name: 'Remover rascunho' }).click()
  const confirm = page.getByRole('dialog', { name: 'Remover rascunho' })
  await expect(confirm).toContainText('EDIT-REMOVE')
  await confirm.getByRole('button', { name: 'Manter rascunho' }).click()
  await expect(row('EDIT-REMOVE')).toHaveCount(1)
  await openRowAction(row('EDIT-REMOVE'), 'Ver detalhes')
  await page.getByRole('dialog', { name: 'Detalhes da fatura' })
    .getByRole('button', { name: 'Remover rascunho' }).click()
  await page.getByRole('dialog', { name: 'Remover rascunho' })
    .getByRole('button', { name: 'Remover rascunho' }).click()
  await expect(page.getByRole('status').filter({ hasText: 'Rascunho removido' })).toBeVisible()
  await expect(row('EDIT-REMOVE')).toHaveCount(0)
  const tombstone = await request('GET', '/invoices/' + removable.id, 200)
  expect(tombstone.invoice.status).toBe('removed')
  expect(tombstone.invoice.number).toBe('EDIT-REMOVE')
  await request('POST', '/invoices/' + removable.id + '/issue', 409, {})
  await request('PUT', '/invoices/' + removable.id, 409, body(tombstone.invoice.version))

  // An issued document offers no edit or removal.
  await openRowAction(row('EDIT-ISSUED'), 'Ver detalhes')
  const issuedDetail = page.getByRole('dialog', { name: 'Detalhes da fatura' })
  await expect(issuedDetail).toContainText('EDIT-ISSUED')
  await expect(issuedDetail.getByRole('button', { name: 'Editar rascunho' })).toHaveCount(0)
  await expect(issuedDetail.getByRole('button', { name: 'Remover rascunho' })).toHaveCount(0)

  // The issue-time party identity is immutable and separate from the live contact.
  const partyPanel = issuedDetail.locator('[data-party-snapshot]')
  // It is one click away: most readings of an invoice do not need it.
  await expect(partyPanel.locator('[data-snapshot-name]')).toBeHidden()
  await issuedDetail.getByText('Dados do cliente na data de emissão', { exact: true }).click()
  await expect(partyPanel).toBeVisible()
  await expect(partyPanel.locator('[data-snapshot-name]')).toHaveText('Synthetic customer')
  await request('PUT', '/contacts/' + contact.id, 200,
    { name: 'Renamed customer', kind: 'both', active: false })
  const snapshot = await request('GET', '/invoices/' + issued.id + '/party-snapshot', 200)
  expect(snapshot.status).toBe('verified')
  expect(snapshot.snapshot.contactId).toBe(contact.id)
  expect(snapshot.snapshot.name).toBe('Synthetic customer')
  await closeDialog(issuedDetail)
  await page.reload()
  await goToView(page, 'Faturas')
  await openRowAction(row('EDIT-ISSUED'), 'Ver detalhes')
  const reopened = page.getByRole('dialog', { name: 'Detalhes da fatura' })
  await expect(reopened.locator('[data-snapshot-name]')).toHaveText('Synthetic customer')
  await expect(reopened.locator('[data-party-snapshot]')).not.toContainText('Renamed customer')
  expect(await request('GET', '/journals', 200)).toEqual(ledgerBefore)
})

test('draft editor round-trips line discounts and several tax components with server amounts', async ({ page }) => {
  test.setTimeout(180_000)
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
  const contact = await request('POST', '/contacts', 201, { name: 'Synthetic customer', kind: 'both' })
  const baseTax = { code: 'VAT_CMP', label: 'Synthetic VAT', country: 'GB', kind: 'vat', rateBps: 2000,
    inclusive: false, validFrom: '2026-01-01', validThrough: '2026-12-31', sourceRef: 'synthetic:components' }
  const vat = await request('POST', '/tax-rules', 201, baseTax)
  const wht = await request('POST', '/tax-rules', 201, { ...baseTax, code: 'WHT_CMP',
    label: 'Synthetic withholding', kind: 'withholding', rateBps: 500 })
  await request('POST', '/tax-rules', 201, { ...baseTax, code: 'VAT_FR', label: 'Synthetic foreign VAT', country: 'FR' })
  const draft = (number, line) => ({ number, kind: 'invoice', contactId: contact.id,
    issueOn: '2026-11-20', dueOn: '2026-12-20', country: 'GB',
    lines: [{ description: 'Synthetic service', quantity: 1, unitPriceMinor: 10000, ...line }] })
  const legacy = await request('POST', '/invoices', 201, draft('CMP-LEGACY', { taxRuleId: vat.id }))
  // gross 10000 - discount 1000 = base 9000; VAT 20% = 1800; withholding 5% = 450; total 10350.
  const multi = await request('POST', '/invoices', 201,
    draft('CMP-MULTI', { discountMinor: 1000, taxRuleIds: [vat.id, wht.id] }))

  await page.reload()
  await goToView(page, 'Faturas')
  const row = number => page.getByRole('row').filter({ hasText: number })
  const detail = page.getByRole('dialog', { name: 'Detalhes da fatura' })
  const edit = page.getByRole('dialog', { name: 'Editar rascunho' })
  const toggle = { name: 'Usar desconto e vários componentes de imposto' }
  const closeDetail = () => closeDialog(detail)

  // A legacy single-rule draft keeps the single-rule control and its payload.
  await openRowAction(row('CMP-LEGACY'), 'Ver detalhes')
  await detail.getByRole('button', { name: 'Editar rascunho' }).click()
  await expect(edit.getByRole('button', toggle)).toHaveAttribute('aria-pressed', 'false')
  await expect(edit.getByRole('textbox', { name: 'Desconto da linha 1' })).toHaveCount(0)
  await edit.getByRole('button', { name: 'Salvar alterações' }).click()
  await expect(page.getByRole('status').filter({ hasText: 'Rascunho atualizado.' })).toBeVisible()
  const legacySaved = await request('GET', '/invoices/' + legacy.id, 200)
  expect(legacySaved.lines[0].tax_rule_id).toBe(vat.id)
  expect(legacySaved.lines[0].tax_snapshot.components).toBeUndefined()
  expect(legacySaved.invoice.total_minor).toBe(12000)
  await closeDetail()

  // A component draft shows the persisted server amounts without client arithmetic.
  await openRowAction(row('CMP-MULTI'), 'Ver detalhes')
  await expect(detail.getByTestId('component-gross')).toContainText('100,00')
  await expect(detail.getByTestId('component-discount')).toContainText('10,00')
  await expect(detail.getByTestId('component-base')).toContainText('90,00')
  await expect(detail.getByTestId('component-row')).toHaveCount(2)
  await expect(detail.getByTestId('component-row').nth(0)).toContainText('VAT_CMP')
  await expect(detail.getByTestId('component-row').nth(0)).toContainText('18,00')
  await expect(detail.getByTestId('component-row').nth(1)).toContainText('WHT_CMP')
  await expect(detail.getByTestId('component-row').nth(1)).toContainText('4,50')

  // Editing reloads every rule and the discount without loss.
  await detail.getByRole('button', { name: 'Editar rascunho' }).click()
  await expect(edit.getByRole('button', toggle)).toHaveAttribute('aria-pressed', 'true')
  await expect(edit.getByRole('textbox', { name: 'Desconto da linha 1' })).toHaveValue('10,00')
  const vatBox = edit.getByRole('checkbox', { name: /Synthetic VAT/ })
  const whtBox = edit.getByRole('checkbox', { name: /Synthetic withholding/ })
  const foreignBox = edit.getByRole('checkbox', { name: /Synthetic foreign VAT/ })
  await expect(vatBox).toBeChecked()
  await expect(whtBox).toBeChecked()
  await expect(foreignBox).not.toBeChecked()

  // Validation errors are mapped by financeError and nothing is written.
  const before = await request('GET', '/invoices/' + multi.id, 200)
  await edit.getByRole('textbox', { name: 'Desconto da linha 1' }).fill('999,99')
  await edit.getByRole('button', { name: 'Salvar alterações' }).click()
  await expect(edit.getByRole('alert')).toContainText('O desconto deve ser zero ou mais')
  await edit.getByRole('textbox', { name: 'Desconto da linha 1' }).fill('20,00')
  await foreignBox.check({ force: true })
  await edit.getByRole('button', { name: 'Salvar alterações' }).click()
  await expect(edit.getByRole('alert')).toContainText('Revise as regras de imposto e retenção')
  await foreignBox.uncheck({ force: true })
  const unchanged = await request('GET', '/invoices/' + multi.id, 200)
  expect(unchanged.invoice.version).toBe(before.invoice.version)
  expect(unchanged.invoice.total_minor).toBe(10350)

  // An authorization error is shown without echoing the response and keeps the form open.
  await page.route('**/invoices/' + multi.id, route => route.request().method() === 'PUT'
    ? route.fulfill({ status: 403, contentType: 'application/json', body: JSON.stringify({ error: 'forbidden' }) })
    : route.fallback())
  await edit.getByRole('button', { name: 'Salvar alterações' }).click()
  await expect(edit.getByRole('alert')).toContainText('indisponíveis ou você não tem mais acesso')
  await page.unroute('**/invoices/' + multi.id)

  // A valid save persists server-calculated amounts for the new discount.
  await edit.getByRole('button', { name: 'Salvar alterações' }).click()
  await expect(page.getByRole('status').filter({ hasText: 'Rascunho atualizado.' })).toBeVisible()
  // gross 10000 - 2000 = base 8000; VAT 1600; withholding 400; total 9200.
  const saved = await request('GET', '/invoices/' + multi.id, 200)
  const line = saved.lines[0]
  expect(line.tax_rule_id).toBeNull()
  expect(line.base_minor).toBe(8000)
  expect(line.tax_minor).toBe(1600)
  expect(line.withheld_minor).toBe(400)
  expect(line.total_minor).toBe(9200)
  expect(line.tax_snapshot.discountMinor).toBe(2000)
  expect(line.tax_snapshot.components.map(item => item.ruleId)).toEqual([vat.id, wht.id])
  expect(saved.invoice.total_minor).toBe(9200)
  await expect(detail.getByTestId('component-discount')).toContainText('20,00')
  await expect(detail.getByTestId('component-base')).toContainText('80,00')

  // Reloading the page keeps the persisted amounts.
  await page.reload()
  await goToView(page, 'Faturas')
  await openRowAction(row('CMP-MULTI'), 'Ver detalhes')
  await expect(detail.getByTestId('component-base')).toContainText('80,00')
  await expect(detail.getByTestId('component-row')).toHaveCount(2)

  // A read-only role sees the persisted server amounts but no draft editing control
  // (server-side denial is covered by the integration suite).
  await page.route('**/apps/librefinance/api/spaces', async route => {
    if (route.request().method() !== 'GET') return route.continue()
    const response = await route.fetch()
    const body = await response.json()
    await route.fulfill({ response, json: { ...body,
      spaces: body.spaces.map(item => String(item.id) === String(spaceId) ? { ...item, role: 'viewer' } : item) } })
  })
  await page.reload()
  await goToView(page, 'Faturas')
  await openRowAction(row('CMP-MULTI'), 'Ver detalhes')
  await expect(detail.getByTestId('component-base')).toContainText('80,00')
  await expect(detail.getByRole('button', { name: 'Editar rascunho' })).toHaveCount(0)
  await expect(detail.getByRole('button', { name: 'Remover rascunho' })).toHaveCount(0)
})

test('draft editor saves a component draft with a zero-priced line unchanged', async ({ page }) => {
  test.setTimeout(180_000)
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
  const contact = await request('POST', '/contacts', 201, { name: 'Synthetic customer', kind: 'both' })
  const created = await request('POST', '/invoices', 201, { number: 'CMP-ZERO', kind: 'invoice',
    contactId: contact.id, issueOn: '2026-11-20', dueOn: '2026-12-20', country: 'GB',
    lines: [
      { description: 'Synthetic free item', quantity: 1, unitPriceMinor: 0, discountMinor: 0, taxRuleIds: [] },
      { description: 'Synthetic paid item', quantity: 1, unitPriceMinor: 10000, discountMinor: 0, taxRuleIds: [] },
    ] })

  await page.reload()
  await goToView(page, 'Faturas')
  await openRowAction(page.getByRole('row').filter({ hasText: 'CMP-ZERO' }), 'Ver detalhes')
  const detail = page.getByRole('dialog', { name: 'Detalhes da fatura' })
  await detail.getByRole('button', { name: 'Editar rascunho' }).click()
  const edit = page.getByRole('dialog', { name: 'Editar rascunho' })
  const put = page.waitForRequest(item => item.method() === 'PUT' && item.url().endsWith('/invoices/' + created.id))
  await edit.getByRole('button', { name: 'Salvar alterações' }).click()
  const body = (await put).postDataJSON()
  expect(body.lines.map(item => item.unitPriceMinor)).toEqual([0, 10000])
  await expect(page.getByRole('status').filter({ hasText: 'Rascunho atualizado.' })).toBeVisible()
  const saved = await request('GET', '/invoices/' + created.id, 200)
  expect(saved.lines.map(item => item.unit_price_minor)).toEqual([0, 10000])
  expect(saved.invoice.total_minor).toBe(10000)
})

test('invoice row menu edits a draft and duplicates a document into a new draft', async ({ page }) => {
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
  const contact = await request('POST', '/contacts', 201, { name: 'Synthetic menu customer', kind: 'both' })
  const payload = { number: 'ROW-DRAFT', kind: 'invoice', contactId: contact.id,
    issueOn: '2026-11-01', dueOn: '2026-11-11', country: 'BR',
    lines: [{ description: 'Synthetic monthly service', quantity: 3, unitPriceMinor: 2500 }] }
  await request('POST', '/invoices', 201, payload)
  const issued = await request('POST', '/invoices', 201, { ...payload, number: 'ROW-ISSUED' })
  await request('POST', '/invoices/' + issued.id + '/issue', 200, {})

  await page.reload()
  await goToView(page, 'Faturas')
  const row = number => page.getByRole('row').filter({ hasText: number })
  expect(await movementActionNames(row('ROW-DRAFT'))).toEqual(['Ver detalhes', 'Editar', 'Associar movimentações', 'Duplicar', 'Remover rascunho'])
  expect(await movementActionNames(row('ROW-ISSUED'))).toEqual(['Ver detalhes', 'Receber', 'Associar movimentações', 'Duplicar'])

  // Edit opens the draft form directly, without a detour through the details.
  await openRowAction(row('ROW-DRAFT'), 'Editar')
  const edit = page.getByRole('dialog', { name: 'Editar rascunho' })
  await expect(edit.getByRole('textbox', { name: 'Descrição da linha 1' })).toHaveValue('Synthetic monthly service')
  await edit.getByRole('button', { name: 'Cancelar', exact: true }).click()
  await expect(edit).toHaveCount(0)

  // Duplicate prefills a new draft from the issued document, without its number.
  await openRowAction(row('ROW-ISSUED'), 'Duplicar')
  const copy = page.getByRole('dialog', { name: 'Nova fatura' })
  await expect(copy.getByTestId('invoice-duplicate-note')).toContainText('ROW-ISSUED')
  await expect(copy.getByRole('textbox', { name: 'Número' })).toHaveValue('')
  await expect(copy.getByRole('textbox', { name: 'Descrição da linha 1' })).toHaveValue('Synthetic monthly service')
  await expect(copy.getByRole('textbox', { name: 'Quantidade' })).toHaveValue('3')
  await copy.getByRole('textbox', { name: 'Número' }).fill('ROW-COPY')
  await copy.getByRole('button', { name: 'Salvar rascunho' }).click()
  await expect(copy).toHaveCount(0)
  const list = await request('GET', '/invoices?kind=invoice', 200)
  const created = (list.invoices || []).find(item => item.number === 'ROW-COPY')
  expect(created).toMatchObject({ status: 'draft', contact_id: contact.id, total_minor: 7500, paid_minor: 0 })
  // New dates, same payment term as the original (10 days).
  expect(Date.parse(created.due_on) - Date.parse(created.issue_on)).toBe(10 * 86400000)
})

test('one tax is chosen for the whole invoice, with an exception in one item', async ({ page }) => {
  test.setTimeout(120_000)
  await login(page)
  await makeSpace(page, 'organization')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const post = async (path, data) => {
    const response = await page.request.post(api + path, { headers, data })
    expect(response.status()).toBe(201)
    return response.json()
  }
  await post('/contacts', { name: 'Synthetic taxed customer', kind: 'both' })
  const rule = { code: 'ISS_ALL', label: 'Synthetic ISS', country: 'BR', kind: 'sales', rateBps: 500,
    inclusive: false, validFrom: '2020-01-01', validThrough: '2030-12-31', sourceRef: 'synthetic:invoice-tax' }
  const iss = await post('/tax-rules', rule)
  const other = await post('/tax-rules', { ...rule, code: 'ISS_ITEM', label: 'Synthetic exception', rateBps: 200 })
  await page.reload()
  await goToView(page, 'Faturas')
  const choose = async (field, name) => {
    await field.click()
    await page.getByRole('option').filter({ hasText: name }).first().click()
  }
  const ruleIds = request => request.postDataJSON().lines.map(line => line.taxRuleId)
  const sent = method => page.waitForRequest(request => request.method() === method
    && /\/invoices(\/\d+)?$/.test(new URL(request.url()).pathname))

  await page.getByRole('button', { name: 'Nova fatura' }).click()
  const create = page.getByRole('dialog', { name: 'Nova fatura' })
  await create.getByRole('button', { name: /Venda Vou cobrar/ }).click()
  await create.getByRole('textbox', { name: 'Número' }).fill('TAX-WHOLE')
  await create.getByRole('textbox', { name: 'País (ISO 2, obrigatório)' }).fill('BR')
  await choose(create.locator('#lf-invoice-contact'), 'Synthetic taxed customer')
  await choose(create.locator('#lf-invoice-tax'), 'Synthetic ISS')
  const fill = async (index, description, price) => {
    await create.getByRole('textbox', { name: 'Descrição da linha ' + (index + 1) }).fill(description)
    await create.getByRole('textbox', { name: 'Preço unitário' }).nth(index).fill(price)
  }
  await fill(0, 'Synthetic service A', '100,00')
  await create.getByRole('button', { name: 'Adicionar linha' }).click()
  await fill(1, 'Synthetic service B', '200,00')
  // No tax is asked per item until the user wants an exception.
  await expect(create.locator('#lf-invoice-tax-0')).toHaveCount(0)
  const created = sent('POST')
  await create.getByRole('button', { name: 'Salvar rascunho' }).click()
  expect(ruleIds(await created)).toEqual([iss.id, iss.id])
  const row = page.getByRole('row').filter({ hasText: 'TAX-WHOLE' })
  await expect(row).toContainText('315,00')

  const edit = page.getByRole('dialog', { name: 'Editar rascunho' })
  const exception = edit.getByRole('switch', { name: 'Imposto diferente em alguns itens' })
    .or(edit.getByRole('checkbox', { name: 'Imposto diferente em alguns itens' }))
  await openRowAction(row, 'Editar')
  await expect(exception).not.toBeChecked()
  await exception.check({ force: true })
  await choose(edit.locator('#lf-edit-tax-1'), 'Synthetic exception')
  const updated = sent('PUT')
  await edit.getByRole('button', { name: 'Salvar alterações' }).click()
  expect(ruleIds(await updated)).toEqual([iss.id, other.id])
  await expect(edit).toHaveCount(0)
  await closeDialog(page.getByRole('dialog', { name: 'Detalhes da fatura' }))
  await expect(row).toContainText('309,00')

  // The exception is kept on reload and the invoice tax only changes the other items.
  await openRowAction(row, 'Editar')
  await expect(exception).toBeChecked()
  await choose(edit.locator('#lf-edit-tax'), 'Sem imposto')
  const changed = sent('PUT')
  await edit.getByRole('button', { name: 'Salvar alterações' }).click()
  expect(ruleIds(await changed).map(id => id || null)).toEqual([null, other.id])
  await expect(edit).toHaveCount(0)
  await expect(row).toContainText('304,00')
})
