// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { createHash } from 'node:crypto'
import { test, expect } from '@playwright/test'
import { login, makeSpace, goToView, selectFinanceSpace } from './helpers.mjs'

// Synthetic neutral bundles only. The real authorized /preview, /mapping-plan,
// /import and /coverage endpoints are used; network mocks only reshape
// responses to reach states a healthy synthetic workspace cannot produce.
function neutralBundle(tag, contacts = 1) {
  const company = 'neutral-' + tag
  return {
    format: 'librefinance.normalized.v1',
    source: { system: 'generic', companyId: company },
    company: {
      sourceId: company, legalName: 'Synthetic Neutral Ltd ' + tag, country: 'BR',
      taxId: null, tradeName: null, municipalRegistration: null, stateRegistration: null,
    },
    accounts: [],
    contacts: Array.from({ length: contacts }, (_, i) => ({
      sourceId: 'n-' + (i + 1), name: 'Synthetic neutral contact ' + (i + 1) + ' ' + tag,
      kind: 'customer', email: null, taxId: null,
    })),
    categories: [],
  }
}

const CONFIRM = 'Confirmo a empresa de destino e autorizo somente os registros'

function ui(page) {
  return {
    box: page.getByRole('textbox', { name: 'Ou cole o JSON normalizado' }),
    validate: page.getByRole('button', { name: 'Validar e pré-visualizar' }),
    apply: page.getByRole('button', { name: 'Importar lote validado' }),
    plan: page.getByRole('region', { name: 'Plano de mapeamento' }),
    done: page.getByRole('heading', { name: 'Importação concluída' }),
    confirm: () => page.getByText(CONFIRM, { exact: false }).click(),
  }
}

test('neutral migration plan shows destination, cutoff, count states, preserve-only and unsupported resources', async ({ page }) => {
  test.setTimeout(180_000)
  await login(page)
  await makeSpace(page, 'organization')
  const tag = Date.now().toString(36).toUpperCase()
  const bundle = neutralBundle(tag)
  const { box, validate, plan } = ui(page)
  await goToView(page, 'Migração de dados')

  // Reshape the real plan: preserve-only fields, an unsupported resource with
  // an unknown count and a verified-empty one; absent counts stay unknown.
  await page.route('**/mapping-plan', async route => {
    const response = await route.fetch()
    const data = await response.json()
    data.counts = { mapped: 0, create_candidate: 2 }
    if (data.records?.length) data.records[0].preserveOnly = ['balance', 'notes']
    data.unavailableResources = [
      { resource: 'documents', state: 'unsupported', reason: 'no_destination_mapper' },
      { resource: 'transfers', state: 'verified_empty', reason: 'declared', count: 0 },
      { resource: 'payments', state: 'unavailable', reason: 'not_inventoried' },
    ]
    await route.fulfill({ response, json: data })
  })
  await box.fill(JSON.stringify(bundle))
  const destination = page.locator('section:not([data-testid="lf-source-providers"]):not([data-testid="lf-source-binding"]):not([data-testid="lf-neutral-import"]):not([data-testid="lf-staged-effects"]):not([data-testid="lf-opening-balances"]) select.lf-select')
  const options = destination.locator('option')
  let destinationLabel = ''
  if (await options.count() > 1) {
    destinationLabel = ((await options.nth(1).textContent()) || '').trim()
    await destination.selectOption({ index: 1 })
  }
  await page.getByLabel('Data de corte (opcional)').fill('2026-01-31')
  await validate.click()
  await expect(plan).toBeVisible()
  await expect(plan).toContainText('Perfil de origem: generic · Empresa neutral-' + tag)
  await expect(plan).toContainText(destinationLabel
    ? 'Empresa de destino: ' + destinationLabel : 'Empresa de destino: nenhuma selecionada')
  await expect(plan).toContainText('Data de corte: 2026-01-31')
  // Verified empty, observed and unknown are three distinct states.
  await expect(plan).toContainText('Mapeados: Verificado vazio')
  await expect(plan).toContainText('A criar: Observado: 2')
  await expect(plan).toContainText('Conflitos: Desconhecido')
  await expect(plan).toContainText('Relações ausentes: Desconhecido')
  await expect(plan).not.toContainText('Conflitos: 0')
  await expect(plan).not.toContainText('Relações ausentes: 0')
  await expect(plan).toContainText('Apenas preservado, não aplicado: balance, notes')
  await expect(plan.getByText('Recursos sem suporte ou indisponíveis não são importados e não são contados como zero', { exact: false })).toBeVisible()
  await expect(plan).toContainText('documents: unsupported — no_destination_mapper')
  await expect(plan).toContainText('payments: unavailable — not_inventoried')
  await expect(plan).toContainText('transfers: verified_empty — declared (Verificado vazio)')
  await expect(plan).not.toContainText('documents: unsupported — no_destination_mapper (0)')
  await page.screenshot({ path: 'test-results/neutral-migration-plan.png', animations: 'disabled' })
  await page.unroute('**/mapping-plan')
})

test('neutral migration conflict review blocks apply and denial writes nothing', async ({ page }) => {
  test.setTimeout(180_000)
  await login(page)
  await makeSpace(page, 'organization')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const tag = Date.now().toString(36).toUpperCase()
  const bundle = neutralBundle(tag)
  const { box, validate, apply, plan, done, confirm } = ui(page)
  await goToView(page, 'Migração de dados')

  // Conflict review: apply and confirmation are hidden, the not-ready alert is shown.
  await page.route('**/mapping-plan', async route => {
    const response = await route.fetch()
    const data = await response.json()
    data.ready = false
    data.counts = { ...(data.counts || {}), conflict: 1 }
    data.records[0].state = 'conflict'
    data.records[0].reasons = ['name_collision']
    await route.fulfill({ response, json: data })
  })
  await box.fill(JSON.stringify(bundle))
  await validate.click()
  await expect(plan).toBeVisible()
  const review = page.getByRole('region', { name: 'Revisão de conflitos' })
  await expect(review).toBeVisible()
  await expect(review).toContainText('neutral-' + tag)
  await expect(review).toContainText('name_collision')
  await expect(page.getByRole('alert').filter({ hasText: 'O plano de mapeamento não está pronto' })).toBeVisible()
  await expect(apply).toHaveCount(0)
  await expect(page.getByRole('checkbox')).toHaveCount(0)
  await page.screenshot({ path: 'test-results/neutral-migration-conflict.png', animations: 'disabled' })
  await page.unroute('**/mapping-plan')

  // Denied apply (403): an error alert, no result, and nothing is written.
  await box.fill(JSON.stringify(bundle))
  await validate.click()
  await confirm()
  await page.route('**/import', route => route.request().method() === 'POST'
    ? route.fulfill({ status: 403, json: { error: 'permission_denied' } })
    : route.continue())
  await apply.click()
  await expect(page.getByRole('alert').first()).toBeVisible()
  await expect(done).toHaveCount(0)
  await page.unroute('**/import')
  const contacts = await (await page.request.get(api + '/contacts')).json()
  expect((contacts.contacts || []).filter(c => String(c.name).includes(tag))).toHaveLength(0)

  // Denied mapping plan (403): no plan, no apply control.
  await page.route('**/mapping-plan', route => route.fulfill({ status: 403, json: { error: 'permission_denied' } }))
  await box.fill(JSON.stringify(bundle))
  await validate.click()
  await expect(page.getByRole('alert').first()).toBeVisible()
  await expect(plan).toHaveCount(0)
  await expect(apply).toHaveCount(0)
  await page.unroute('**/mapping-plan')
})

test('neutral migration incomplete inventory never shows guessed zero counts', async ({ page }) => {
  test.setTimeout(120_000)
  await login(page)
  await makeSpace(page, 'organization')
  const tag = Date.now().toString(36).toUpperCase()
  const { box, validate } = ui(page)
  await goToView(page, 'Migração de dados')
  await page.getByRole('button', { name: 'Auditoria de cobertura' }).click()
  await page.route('**/inventory-preview', route => route.fulfill({ json: {
    source: { system: 'generic', companyId: 'neutral-' + tag },
    summary: {},
    resources: [
      { resource: 'documents', status: 'not_implemented' },
      { resource: 'contacts', sourceCount: 3, targetPresent: 2, missing: 1, status: 'gap' },
    ],
  } }))
  await box.fill(JSON.stringify({
    format: 'librefinance.inventory.v1',
    source: { system: 'generic', companyId: 'neutral-' + tag }, counts: {},
  }))
  await validate.click()
  const unknown = page.getByRole('row', { name: /documents/ })
  await expect(unknown).toContainText('Desconhecido')
  await expect(unknown).not.toContainText(/\b0\b/)
  const observed = page.getByRole('row', { name: /contacts/ })
  await expect(observed).toContainText('3')
  await expect(observed).toContainText('Divergência')
  await expect(page.getByText('Contagens coincidentes não demonstram igualdade', { exact: false })).toBeVisible()
  // The coverage audit is read-only: it never offers confirmation or apply.
  await expect(page.getByRole('button', { name: 'Importar lote validado' })).toHaveCount(0)
  await expect(page.getByRole('checkbox')).toHaveCount(0)
  await page.screenshot({ path: 'test-results/neutral-migration-inventory.png', animations: 'disabled' })
  await page.unroute('**/inventory-preview')
})

test('neutral migration invalidates stale confirmation on file, destination and workspace change', async ({ page }) => {
  test.setTimeout(240_000)
  await login(page)
  const firstSpace = await makeSpace(page, 'organization')
  await makeSpace(page, 'organization')
  const tag = Date.now().toString(36).toUpperCase()
  const bundle = neutralBundle(tag)
  const { box, validate, apply, plan, done, confirm } = ui(page)
  await goToView(page, 'Migração de dados')
  const boxChecked = page.getByRole('checkbox')

  // File change.
  await box.fill(JSON.stringify(bundle))
  await validate.click()
  await expect(plan).toBeVisible()
  await confirm()
  await expect(boxChecked).toBeChecked()
  await box.fill(JSON.stringify({ ...bundle, contacts: [] }))
  await expect(plan).toHaveCount(0)
  await expect(boxChecked).toHaveCount(0)
  await expect(apply).toHaveCount(0)

  // Destination change, when an authorized destination company is offered.
  await box.fill(JSON.stringify(bundle))
  await validate.click()
  await expect(plan).toBeVisible()
  const destination = page.locator('section:not([data-testid="lf-source-providers"]):not([data-testid="lf-source-binding"]):not([data-testid="lf-neutral-import"]):not([data-testid="lf-staged-effects"]):not([data-testid="lf-opening-balances"]) select.lf-select')
  if (await destination.locator('option').count() > 1) {
    await confirm()
    await destination.selectOption({ index: 1 })
    await expect(plan).toHaveCount(0)
    await expect(boxChecked).toHaveCount(0)
    await expect(apply).toHaveCount(0)
    await destination.selectOption({ index: 0 })
    await validate.click()
    await expect(plan).toBeVisible()
  }

  // Server stale (409): old results cleared, warning shown, apply unavailable
  // until a new preview.
  await confirm()
  await page.route('**/import', route => route.request().method() === 'POST'
    ? route.fulfill({ status: 409, json: { error: 'import_mapping_stale' } })
    : route.continue())
  await apply.click()
  await expect(page.getByRole('alert').filter({ hasText: 'O arquivo, o plano ou o destino mudou' })).toBeVisible()
  await expect(plan).toHaveCount(0)
  await expect(done).toHaveCount(0)
  await expect(apply).toHaveCount(0)
  await page.unroute('**/import')
  await page.getByRole('button', { name: 'Validar e pré-visualizar' }).click()
  await expect(plan).toBeVisible()
  await expect(boxChecked).not.toBeChecked()
  await expect(apply).toBeDisabled()

  // Workspace change.
  await confirm()
  await selectFinanceSpace(page, firstSpace)
  await expect(plan).toHaveCount(0)
  await expect(boxChecked).toHaveCount(0)
  await expect(apply).toHaveCount(0)
  await expect(done).toHaveCount(0)
})
test('source binding consent states provenance, irreversibility and the later-import obligation', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'organization')
  await goToView(page, 'Migração de dados')
  const section = page.locator('[data-testid="lf-source-binding"]')
  await expect(section).toContainText('sem verificar a procedência')
  await expect(section).toContainText('não pode ser reescrito')
  await expect(section).toContainText('devem vir da instância vinculada')
  const tag = Date.now().toString(36).toUpperCase()
  // Inspection reads the neutral bundle envelope: a manifest text declaring the
  // source system, instance and companies. Nothing is sent or confirmed here.
  const manifest = JSON.stringify({
    source: { system: 'generic', instanceId: 'inst-' + tag },
    workspaces: [{ id: 'neutral-' + tag }],
  })
  await section.getByRole('textbox').fill(JSON.stringify({ manifest }))
  await section.locator('[data-testid="lf-binding-inspect"]').click()
  await expect(section.locator('[data-testid="lf-binding-evidence"]')).toBeVisible()
  await expect(section).toContainText('irreversível')
  // Negative control: the retired wording is gone.
  await expect(section).not.toContainText('Confirmo que esta instância de origem é dona')
})

test('neutral migration applies, replays without duplicates, shows coverage and opens native catalog views', async ({ page }) => {
  test.setTimeout(300_000)
  await login(page)
  await makeSpace(page, 'organization')
  const tag = Date.now().toString(36).toUpperCase()
  const bundle = neutralBundle(tag)
  const { box, validate, apply, plan, done, confirm } = ui(page)
  await goToView(page, 'Migração de dados')

  async function applyBundle() {
    await box.fill(JSON.stringify(bundle))
    await validate.click()
    await expect(plan).toBeVisible()
    await expect(apply).toBeDisabled()
    await confirm()
    await expect(apply).toBeEnabled()
    await apply.click()
    await expect(done).toBeVisible()
  }

  await applyBundle()
  const results = page.getByRole('table').filter({ hasText: 'Resultado' }).last()
  await expect(results).toContainText('n-1')
  await expect(page.getByRole('status').filter({ hasText: 'Novos: ' })).toBeVisible()
  await expect(page.getByRole('heading', { name: 'Cobertura no destino' })).toBeVisible()
  await expect(page.getByText('Mapeamentos persistidos não comprovam equivalência funcional', { exact: false })).toBeVisible()
  await expect(page.getByText('não prova a equivalência do histórico financeiro', { exact: false })).toBeVisible()
  await page.screenshot({ path: 'test-results/neutral-migration-result.png', animations: 'disabled' })

  // Replay: records already applied are reported as existing, not duplicated.
  await applyBundle()
  await expect(page.getByRole('status').filter({ hasText: 'Novos: 0. Existentes: ' })).toBeVisible()
  await expect(page.getByRole('alert')).toHaveCount(0)
  await expect(page.locator('td.lf-code').filter({ hasText: /^n-1$/ })).toHaveCount(1)
  await expect(page.getByRole('heading', { name: 'Cobertura no destino' })).toBeVisible()

  // Native catalog navigation to each authorized view.
  const views = [['Empresas', 'companies'], ['Contas', 'accounts'], ['Contatos', 'contacts'], ['Categorias', 'categories']]
  for (const [label, view] of views) {
    await page.getByRole('group', { name: 'Abrir registros importados' })
      .getByRole('button', { name: label, exact: true }).click()
    await expect(page).toHaveURL(new RegExp('view=' + view + '(&|$)'))
    await expect(page.getByRole('textbox', { name: 'Ou cole o JSON normalizado' })).toHaveCount(0)
    if (view === 'contacts') {
      await expect(page.getByRole('row').filter({ hasText: 'Synthetic neutral contact 1 ' + tag })).toBeVisible()
    }
    if (view !== 'categories') {
      await goToView(page, 'Migração de dados')
      await applyBundle()
    }
  }
})

test('source providers list unavailable ones as not selectable and run a bounded read-only preview', async ({ page }) => {
  test.setTimeout(180_000)
  await login(page)
  await makeSpace(page, 'organization')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  await goToView(page, 'Migração de dados')

  // Core-only: an absent adapter cannot be selected. The real installed
  // module preview is exercised by the combined HTTP integration suite.
  const realSelect = page.getByTestId('lf-source-provider')
  await expect(realSelect.locator('option[value="akaunting"]')).toHaveCount(0)
  await expect(page.getByTestId('lf-source-preview')).toBeDisabled()
  // Inject an explicit synthetic optional-provider contract for the UI states.
  const refused = [
    ['disabled-app', 'disabled', 'app_disabled'],
    ['future-source', 'incompatible', 'contract_version_unsupported'],
    ['hidden-source', 'unauthorized', 'capability_not_authorized'],
  ].map(([id, status, reason]) => ({ id, appId: 'librefinance_synthetic', contractVersion: 1,
    formats: [{ id: 'synthetic-v1' }], capabilities: ['librefinance_import'], legacy: false,
    status, reason, selectable: false }))
  const available = { id: 'akaunting', appId: 'librefinance_akaunting', contractVersion: 1,
    formats: [{ id: 'akaunting-3.3.2-public-rest-json' }, { id: 'akaunting-alt-v2' }],
    capabilities: ['librefinance_import'], legacy: false, status: 'available', reason: 'ready', selectable: true }
  let previewRequests = 0
  let postedBundle
  await page.route('**/import-sources', async route => {
    const response = await route.fetch()
    const data = await response.json()
    expect(data.providers.some(row => row.id === 'akaunting')).toBe(false)
    data.providers = [...data.providers, available, ...refused]
    await route.fulfill({ response, json: data })
  })
  await page.route('**/import-sources/*/preview', async route => {
    ++previewRequests
    expect(route.request().method()).toBe('POST')
    expect(new URL(route.request().url()).pathname).toContain('/import-sources/akaunting/preview')
    const payload = route.request().postDataJSON()
    expect(payload.format).toBe('akaunting-3.3.2-public-rest-json')
    expect(payload.pageSize).toBe(50)
    expect(payload.maxPages).toBe(20)
    postedBundle = JSON.parse(payload.bundleJson)
    await route.fulfill({ json: {
      format: 'librefinance.discovery.v1', providerId: 'akaunting',
      sourceSystem: 'akaunting', sourceVersion: '3.3.2', cutoff: '2026-12-02T23:23:01Z',
      scope: 'accessible_workspaces_only', sourceAttested: false, complete: false, readOnly: true,
      limits: { pageSize: 50, maxPages: 20, maxRecords: 1000, timeoutSeconds: 10 },
      workspacesStatus: 'complete', workspacesObserved: 1, capabilities: { accounts: 'supported' },
      inventory: [{ workspaceId: 'synthetic-alpha:1', resources: { accounts: {
        status: 'complete', count: 1, observed: 1, reportedTotal: 1,
        unresolvedReferences: 0, unverifiedReferences: 0
      } } }]
    } })
  })
  await page.reload()
  await goToView(page, 'Migração de dados')

  const section = page.getByTestId('lf-source-providers')
  await expect(section).toBeVisible()
  const select = page.getByTestId('lf-source-provider')
  await expect(select.locator('option[value="akaunting"]')).toBeEnabled()
  for (const [id] of refused.map(row => [row.id])) {
    await expect(select.locator('option[value="' + id + '"]')).toBeDisabled()
  }
  await expect(page.getByTestId('lf-source-provider-list')).toContainText('disabled-app')
  await expect(page.getByTestId('lf-source-provider-list').locator('[data-status="incompatible"]')).toHaveCount(1)
  await expect(page.getByTestId('lf-source-provider-list').locator('[data-status="unauthorized"]')).toHaveCount(1)
  await expect(page.getByTestId('lf-source-preview')).toBeDisabled()

  await select.selectOption('akaunting')
  await expect(page.getByTestId('lf-source-format')).toHaveValue('akaunting-3.3.2-public-rest-json')
  const bundle = {
    profile: 'akaunting-3.3.2-public-rest-json', sourceVersion: '3.3.2',
    cutoff: '2026-12-02T23:23:01Z', snapshotId: 'synthetic-snapshot',
    instances: { 'synthetic-alpha:1': { collections: { accounts: { pages: [
      { cursor: null, next: null, total: 1, data: [{ id: 1, company_id: 1 }] }] } } } },
  }
  await section.getByRole('textbox', { name: 'Pacote de origem exportado (JSON)' }).fill(JSON.stringify(bundle))
  await page.getByTestId('lf-source-preview').click()
  const result = page.getByTestId('lf-source-preview-result')
  await expect(result).toContainText('akaunting 3.3.2')
  await expect(result).toContainText('synthetic-alpha:1')
  await expect(result).toContainText('Observado: 1')
  expect(postedBundle).toEqual(bundle)
  expect(previewRequests).toBe(1)
  // Read-only: no import, no journal posting is offered by this section.
  await expect(section.getByRole('button', { name: /Importar/ })).toHaveCount(0)
  // The screenshot is redacted: only synthetic identifiers are on the page, and the
  // exported bundle text area is masked.
  await page.screenshot({ path: 'test-results/neutral-migration-source-providers.png',
    animations: 'disabled', mask: [section.getByRole('textbox')] })
  // Changing the format must not leave an inventory of the previous format on screen.
  await page.getByTestId('lf-source-format').selectOption('akaunting-alt-v2')
  await expect(result).toHaveCount(0)
  expect(spaceId).toBeTruthy()
})

test('neutral migration shows unmapped bill fields and keeps contradictory paid bills in review', async ({ page }) => {
  test.setTimeout(180_000)
  await login(page)
  await makeSpace(page, 'organization')
  const tag = Date.now().toString(36).toUpperCase()
  const bundle = neutralBundle(tag)
  const { box, validate, apply, plan } = ui(page)
  await goToView(page, 'Migração de dados')

  // A bill with contradictory paid evidence is reviewed, never settled by
  // inference: it appears in the conflict review, and apply stays hidden.
  await page.route('**/mapping-plan', async route => {
    const response = await route.fetch()
    const data = await response.json()
    data.ready = false
    data.counts = { ...(data.counts || {}), unavailable: 1 }
    data.records = [...(data.records || []), {
      kind: 'bill', sourceId: 'bill-paid-' + tag, state: 'unavailable', contentHash: 'a'.repeat(64),
      destinationId: null, disposition: null, reasons: ['bill_payment_inconsistent'],
      preserveOnly: [], unmappedFields: ['attachments', 'notes'],
    }]
    await route.fulfill({ response, json: data })
  })
  await box.fill(JSON.stringify(bundle))
  await validate.click()
  await expect(plan).toBeVisible()
  const review = page.getByRole('region', { name: 'Revisão de conflitos' })
  await expect(review).toBeVisible()
  await expect(review).toContainText('Fatura de compra')
  await expect(review).toContainText('bill-paid-' + tag)
  await expect(review).toContainText('bill_payment_inconsistent')
  await expect(plan).toContainText('Campos de origem sem mapeamento, não importados: attachments, notes')
  await expect(apply).toHaveCount(0)
  await expect(page.getByRole('checkbox')).toHaveCount(0)
  await page.unroute('**/mapping-plan')
})

test('neutral migration keeps paid or inconsistent sales invoices in review', async ({ page }) => {
  test.setTimeout(180_000)
  await login(page)
  await makeSpace(page, 'organization')
  const tag = Date.now().toString(36).toUpperCase()
  const bundle = neutralBundle(tag)
  const { box, validate, apply, plan } = ui(page)
  await goToView(page, 'Migração de dados')

  // A sales invoice whose paid evidence is inconsistent is reviewed, never
  // settled by inference: it appears in the conflict review and apply stays hidden.
  await page.route('**/mapping-plan', async route => {
    const response = await route.fetch()
    const data = await response.json()
    data.ready = false
    data.counts = { ...(data.counts || {}), unavailable: 1 }
    data.records = [...(data.records || []), {
      kind: 'salesInvoice', sourceId: 'sale-paid-' + tag, state: 'unavailable', contentHash: 'b'.repeat(64),
      destinationId: null, disposition: null, reasons: ['invoice_payment_inconsistent'],
      preserveOnly: [], unmappedFields: ['paymentTransactions'],
    }]
    await route.fulfill({ response, json: data })
  })
  await box.fill(JSON.stringify(bundle))
  await validate.click()
  await expect(plan).toBeVisible()
  const review = page.getByRole('region', { name: 'Revisão de conflitos' })
  await expect(review).toBeVisible()
  await expect(review).toContainText('Fatura de venda')
  await expect(review).toContainText('sale-paid-' + tag)
  await expect(review).toContainText('invoice_payment_inconsistent')
  await expect(apply).toHaveCount(0)
  await page.unroute('**/mapping-plan')
})

// Synthetic interchange bundle (never real data): one vendor, one open purchase bill with
// one line, and an unavailable settlements collection that must stay visible.
function interchangeBundle(tag) {
  const workspace = 'neutral-' + tag
  const encode = value => JSON.stringify(value)
  const record = (id, kind, observed, money = [], references = []) => ({
    id, version: 'v1', kind, state: 'active', createdAt: null, updatedAt: null,
    money, references, artifacts: [], fields: { observed },
  })
  const chunk = (id, resource, records) => {
    const text = encode({ format: 'librefinance.interchange.chunk.v1', id, workspaceId: workspace, resource, records })
    return {
      text,
      descriptor: {
        id, workspaceId: workspace, resource, count: records.length,
        bytes: Buffer.byteLength(text), sha256: createHash('sha256').update(text).digest('hex'),
      },
    }
  }
  const brl = (role, minor) => ({ role, minor, currency: 'BRL', scale: 2 })
  const contacts = chunk('c-contacts', 'contacts', [record('vendor-1', 'master_data',
    { name: 'Synthetic vendor ' + tag, kind: 'vendor' })])
  const bills = chunk('c-bills', 'bills', [record('bill-1', 'commercial_document',
    { number: 'NB-' + tag, issue_on: '2026-01-05', due_on: '2026-02-05', status: 'open', country: 'BR' },
    [brl('total', '12345'), brl('paid', '0')],
    [{ workspaceId: workspace, resource: 'contacts', id: 'vendor-1', role: 'contact', type: 'reference' }])])
  const lines = chunk('c-lines', 'bill_lines', [record('line-1', 'commercial_document',
    { description: 'Synthetic service', quantity: 1, tax_evidence: 'none' }, [brl('unit_price', '12345'), brl('discount', '0')],
    [{ workspaceId: workspace, resource: 'bills', id: 'bill-1', role: 'bill', type: 'parent' }])])
  const manifest = encode({
    format: 'librefinance.interchange.v1',
    source: { system: 'generic', instanceId: 'inst-' + tag, version: '1' },
    snapshotId: 'snap-' + tag, cutoff: '2026-01-31T00:00:00Z',
    workspaces: [{ id: workspace, resources: [
      { resource: 'contacts', status: 'complete', count: 1 },
      { resource: 'bills', status: 'complete', count: 1 },
      { resource: 'bill_lines', status: 'complete', count: 1 },
      { resource: 'settlements', status: 'unavailable', count: null },
    ] }],
    chunks: [contacts.descriptor, bills.descriptor, lines.descriptor],
    artifacts: [],
  })
  return {
    workspace,
    json: JSON.stringify({ manifest, chunks: {
      'c-contacts': contacts.text, 'c-bills': bills.text, 'c-lines': lines.text,
    } }),
  }
}

test('neutral bundle journey: verified binding, coverage review, confirmed batches and idempotent replay', async ({ page }) => {
  test.setTimeout(300_000)
  await login(page)
  await makeSpace(page, 'organization')
  const tag = Date.now().toString(36).toUpperCase()
  const bundle = interchangeBundle(tag)
  await goToView(page, 'Migração de dados')

  // Without a verified source-instance binding the review is refused.
  const neutral = page.locator('[data-testid="lf-neutral-import"]')
  await neutral.getByRole('textbox').fill(bundle.json)
  await neutral.locator('[data-testid="lf-neutral-inspect"]').click()
  await neutral.locator('[data-testid="lf-neutral-workspace"]').selectOption(bundle.workspace)
  await neutral.locator('[data-testid="lf-neutral-review"]').click()
  await expect(neutral.getByRole('alert')).toBeVisible()
  await expect(neutral.locator('[data-testid="lf-neutral-review-result"]')).toHaveCount(0)

  // Explicit binding of the inspected instance to the selected source company.
  const binding = page.locator('[data-testid="lf-source-binding"]')
  await binding.getByRole('textbox').fill(bundle.json)
  await binding.locator('[data-testid="lf-binding-inspect"]').click()
  await binding.locator('[data-testid="lf-binding-company"]').selectOption(bundle.workspace)
  // Activate the checkbox through its visible associated label, as a user would.
  await binding.getByText('Verifiquei que todo mapeamento existente', { exact: false }).click()
  await expect(binding.getByRole('checkbox')).toBeChecked()
  await binding.locator('[data-testid="lf-binding-confirm"]').click()
  await expect(binding.locator('[data-testid="lf-binding-result"]')).toBeVisible()

  // Coverage review: every unavailable collection is listed individually, never as zero.
  await neutral.locator('[data-testid="lf-neutral-review"]').click()
  const review = neutral.locator('[data-testid="lf-neutral-review-result"]')
  await expect(review).toBeVisible()
  await expect(review).toContainText('settlements')
  await expect(review.locator('[data-testid="lf-neutral-diagnostics"]')).toContainText('unavailable_collection')
  await expect(review.locator('[data-testid="lf-neutral-batches"] li')).toHaveCount(2)

  // The batches apply only after the explicit confirmation.
  const applyButton = neutral.locator('[data-testid="lf-neutral-apply"]')
  await expect(applyButton).toBeDisabled()
  const confirmLabel = neutral.getByText('Confirmo o espaço de origem, o destino', { exact: false })
  await confirmLabel.click()
  await expect(review.getByRole('checkbox')).toBeChecked()
  await applyButton.click()
  await expect(neutral.locator('[data-testid="lf-neutral-done"]')).toBeVisible()
  await expect(review.locator('[data-testid="lf-neutral-batches"] li[data-state="applied"]')).toHaveCount(2)

  // Replay: the same bundle is recognised as already mapped and creates nothing new.
  await neutral.locator('[data-testid="lf-neutral-review"]').click()
  await confirmLabel.click()
  await expect(review.getByRole('checkbox')).toBeChecked()
  await applyButton.click()
  await expect(neutral.locator('[data-testid="lf-neutral-done"]')).toBeVisible()
  await expect(review.locator('[data-testid="lf-neutral-batches"] li[data-state="applied"]')).toHaveCount(2)
})

// Binds the synthetic instance, selects the source workspace and reviews the bundle.
async function bindAndReview(page, bundle) {
  const binding = page.locator('[data-testid="lf-source-binding"]')
  await binding.getByRole('textbox').fill(bundle.json)
  await binding.locator('[data-testid="lf-binding-inspect"]').click()
  await binding.locator('[data-testid="lf-binding-company"]').selectOption(bundle.workspace)
  await binding.getByText('Verifiquei que todo mapeamento existente', { exact: false }).click()
  await binding.locator('[data-testid="lf-binding-confirm"]').click()
  await expect(binding.locator('[data-testid="lf-binding-result"]')).toBeVisible()
  const neutral = page.locator('[data-testid="lf-neutral-import"]')
  await neutral.getByRole('textbox').fill(bundle.json)
  await neutral.locator('[data-testid="lf-neutral-inspect"]').click()
  await neutral.locator('[data-testid="lf-neutral-workspace"]').selectOption(bundle.workspace)
  await neutral.locator('[data-testid="lf-neutral-review"]').click()
  const review = neutral.locator('[data-testid="lf-neutral-review-result"]')
  await expect(review).toBeVisible()
  return { neutral, review, applyButton: neutral.locator('[data-testid="lf-neutral-apply"]') }
}

test('neutral bundle journey: stale confirmation is cleared on bundle, source workspace, destination and server change', async ({ page }) => {
  test.setTimeout(300_000)
  await login(page)
  const firstSpace = await makeSpace(page, 'organization')
  await makeSpace(page, 'organization')
  const tag = Date.now().toString(36).toUpperCase()
  const bundle = interchangeBundle(tag)
  await goToView(page, 'Migração de dados')
  const { neutral, review, applyButton } = await bindAndReview(page, bundle)
  const confirmLabel = neutral.getByText('Confirmo o espaço de origem, o destino', { exact: false })
  const workspaceSelect = neutral.locator('[data-testid="lf-neutral-workspace"]')
  const checkbox = review.getByRole('checkbox')
  const armed = async () => {
    await confirmLabel.click()
    await expect(checkbox).toBeChecked()
    await expect(applyButton).toBeEnabled()
  }
  const cleared = async () => {
    await expect(review).toHaveCount(0)
    await expect(checkbox).toHaveCount(0)
    await expect(applyButton).toHaveCount(0)
  }

  // Bundle text change.
  await armed()
  await neutral.getByRole('textbox').fill(bundle.json + ' ')
  await cleared()

  // Source workspace change (back to the empty option).
  await neutral.locator('[data-testid="lf-neutral-inspect"]').click()
  await workspaceSelect.selectOption(bundle.workspace)
  await neutral.locator('[data-testid="lf-neutral-review"]').click()
  await expect(review).toBeVisible()
  await armed()
  await workspaceSelect.selectOption('')
  await cleared()

  // Destination activity-space change.
  await workspaceSelect.selectOption(bundle.workspace)
  await neutral.locator('[data-testid="lf-neutral-review"]').click()
  await expect(review).toBeVisible()
  await armed()
  await selectFinanceSpace(page, firstSpace)
  await cleared()
  await goToView(page, 'Migração de dados')
  await expect(neutral.locator('[data-testid="lf-neutral-done"]')).toHaveCount(0)
})

test('neutral bundle journey: a server-stale apply clears the review until a new review', async ({ page }) => {
  test.setTimeout(300_000)
  await login(page)
  await makeSpace(page, 'organization')
  const tag = Date.now().toString(36).toUpperCase()
  const bundle = interchangeBundle(tag)
  await goToView(page, 'Migração de dados')
  const { neutral, review, applyButton } = await bindAndReview(page, bundle)
  await page.route('**/neutral-import/apply', route => route.fulfill({ status: 409, json: { error: 'import_mapping_stale' } }))
  await neutral.getByText('Confirmo o espaço de origem, o destino', { exact: false }).click()
  await expect(applyButton).toBeEnabled()
  await applyButton.click()
  await expect(neutral.getByRole('alert').filter({ hasText: 'O pacote, o mapeamento, o espaço de origem ou o destino mudou' })).toBeVisible()
  await expect(review).toHaveCount(0)
  await expect(applyButton).toHaveCount(0)
  await expect(neutral.locator('[data-testid="lf-neutral-done"]')).toHaveCount(0)
  await page.unroute('**/neutral-import/apply')
  await neutral.locator('[data-testid="lf-neutral-review"]').click()
  await expect(review).toBeVisible()
  await expect(applyButton).toBeDisabled()
})

test('neutral bundle journey: an interrupted run is resumed and replay creates no duplicates', async ({ page }) => {
  test.setTimeout(300_000)
  await login(page)
  await makeSpace(page, 'organization')
  const tag = Date.now().toString(36).toUpperCase()
  const bundle = interchangeBundle(tag)
  await goToView(page, 'Migração de dados')
  const { neutral, review, applyButton } = await bindAndReview(page, bundle)
  const confirmLabel = neutral.getByText('Confirmo o espaço de origem, o destino', { exact: false })
  const batches = review.locator('[data-testid="lf-neutral-batches"]')
  const done = neutral.locator('[data-testid="lf-neutral-done"]')

  let aborted = 0
  await page.route('**/neutral-import/apply', route => {
    aborted += 1
    return route.abort('failed')
  })
  await confirmLabel.click()
  await expect(applyButton).toBeEnabled()
  await applyButton.click()
  await expect(neutral.getByRole('alert')).toBeVisible()
  await expect(batches.locator('li[data-state="interrupted"]')).toHaveCount(1)
  await expect(batches.locator('li[data-state="applied"]')).toHaveCount(0)
  await expect(done).toHaveCount(0)
  expect(aborted).toBe(1)
  await page.unroute('**/neutral-import/apply')

  // Resume: the confirmation is kept after an interruption; make sure it is ticked.
  const checkbox = review.getByRole('checkbox')
  if (!(await checkbox.isChecked())) await confirmLabel.click()
  await expect(checkbox).toBeChecked()
  await applyButton.click()
  await expect(done).toBeVisible()
  await expect(batches.locator('li[data-state="applied"]')).toHaveCount(2)

  // Replay: recognised as already mapped, nothing new is created.
  await neutral.locator('[data-testid="lf-neutral-review"]').click()
  await confirmLabel.click()
  await expect(checkbox).toBeChecked()
  await applyButton.click()
  await expect(done).toBeVisible()
  await expect(batches.locator('li[data-state="applied"]')).toHaveCount(2)
})

test('neutral bundle journey: a blocked batch lists each record with its plan reason and applies nothing', async ({ page }) => {
  test.setTimeout(300_000)
  await login(page)
  await makeSpace(page, 'organization')
  const tag = Date.now().toString(36).toUpperCase()
  const bundle = interchangeBundle(tag)
  await goToView(page, 'Migração de dados')
  const binding = page.locator('[data-testid="lf-source-binding"]')
  await binding.getByRole('textbox').fill(bundle.json)
  await binding.locator('[data-testid="lf-binding-inspect"]').click()
  await binding.locator('[data-testid="lf-binding-company"]').selectOption(bundle.workspace)
  await binding.getByText('Verifiquei que todo mapeamento existente', { exact: false }).click()
  await binding.locator('[data-testid="lf-binding-confirm"]').click()
  await expect(binding.locator('[data-testid="lf-binding-result"]')).toBeVisible()

  const neutral = page.locator('[data-testid="lf-neutral-import"]')
  await neutral.getByRole('textbox').fill(bundle.json)
  await neutral.locator('[data-testid="lf-neutral-inspect"]').click()
  await neutral.locator('[data-testid="lf-neutral-workspace"]').selectOption(bundle.workspace)
  await neutral.locator('[data-testid="lf-neutral-review"]').click()
  const review = neutral.locator('[data-testid="lf-neutral-review-result"]')
  await expect(review).toBeVisible()

  // Synthetic server conflict that the bundle alone cannot show.
  let applyRequests = 0
  await page.route('**/neutral-import/apply', async route => {
    applyRequests += 1
    await route.continue()
  })
  await page.route('**/neutral-import/plan', async route => {
    const response = await route.fetch()
    const data = await response.json()
    const plan = data.ocs?.data?.plan ?? data.plan
    plan.ready = false
    plan.counts = { ...plan.counts, mapped: 0 }
    plan.records = [{ kind: 'category', sourceId: 'cat-1', state: 'conflict', reasons: ['category_code_in_use'] }]
    await route.fulfill({ response, json: data })
  })
  await neutral.getByText('Confirmo o espaço de origem, o destino', { exact: false }).click()
  await neutral.locator('[data-testid="lf-neutral-apply"]').click()
  const conflicts = review.locator('[data-testid="lf-neutral-conflicts"]')
  await expect(conflicts).toContainText('cat-1')
  await expect(conflicts).toContainText('category_code_in_use')
  await expect(review.locator('[data-testid="lf-neutral-batches"] li[data-state="blocked"]')).toHaveCount(1)
  expect(applyRequests).toBe(0)
})

// Synthetic taxed interchange bundle (never real data). Expected amounts are computed by hand,
// independently of the calculator: 2 x 10000 = 20000; 10 percent exclusive = 2000; total 22000.
// With archived=true the only rule is archived, so the line reference cannot resolve.
function taxBundle(tag, archived = false) {
  const workspace = 'neutral-tax-' + tag
  const encode = value => JSON.stringify(value)
  const record = (id, kind, observed, money = [], references = [], state = 'active') => ({
    id, version: 'v1', kind, state, createdAt: null, updatedAt: null,
    money, references, artifacts: [], fields: { observed },
  })
  const chunk = (id, resource, records) => {
    const text = encode({ format: 'librefinance.interchange.chunk.v1', id, workspaceId: workspace, resource, records })
    return {
      text,
      descriptor: {
        id, workspaceId: workspace, resource, count: records.length,
        bytes: Buffer.byteLength(text), sha256: createHash('sha256').update(text).digest('hex'),
      },
    }
  }
  const brl = (role, minor) => ({ role, minor, currency: 'BRL', scale: 2 })
  const ref = (resource, id, role, type = 'reference') => ({ workspaceId: workspace, resource, id, role, type })
  const contacts = chunk('t-contacts', 'contacts', [record('vendor-1', 'master_data',
    { name: 'Synthetic tax vendor ' + tag, kind: 'vendor' })])
  const rules = chunk('t-rules', 'tax_rules', [record('vat10', 'master_data', {
    code: 'VAT10', label: 'Synthetic vat10', country: 'BR', kind: 'vat', rate_bps: 1000,
    inclusive: false, valid_from: '2026-01-01', source_ref: 'synthetic-ref-vat10',
  }, [], [], archived ? 'archived' : 'active')])
  const bills = chunk('t-bills', 'bills', [record('tb', 'commercial_document',
    { number: 'TB-' + tag, issue_on: '2026-01-05', due_on: '2026-02-05', status: 'open', country: 'BR' },
    [brl('total', '22000'), brl('paid', '0'), brl('subtotal', '20000'), brl('tax', '2000')],
    [ref('contacts', 'vendor-1', 'contact')])])
  const lines = chunk('t-lines', 'bill_lines', [record('tl', 'commercial_document',
    { description: 'Synthetic taxed line', quantity: 2, tax_evidence: 'rules' },
    [brl('unit_price', '10000'), brl('discount', '0')],
    [ref('bills', 'tb', 'bill', 'parent'), ref('tax_rules', 'vat10', 'tax_rule')])])
  const manifest = encode({
    format: 'librefinance.interchange.v1',
    source: { system: 'generic', instanceId: 'inst-tax-' + tag, version: '1' },
    snapshotId: 'snap-tax-' + tag, cutoff: '2026-01-31T00:00:00Z',
    workspaces: [{ id: workspace, resources: [
      { resource: 'contacts', status: 'complete', count: 1 },
      { resource: 'tax_rules', status: 'complete', count: 1 },
      { resource: 'bills', status: 'complete', count: 1 },
      { resource: 'bill_lines', status: 'complete', count: 1 },
    ] }],
    chunks: [contacts.descriptor, rules.descriptor, bills.descriptor, lines.descriptor],
    artifacts: [],
  })
  return {
    workspace,
    json: JSON.stringify({ manifest, chunks: {
      't-contacts': contacts.text, 't-rules': rules.text, 't-bills': bills.text, 't-lines': lines.text,
    } }),
  }
}

test('neutral bundle journey: qualified tax rules map to independent totals, with stale and replay safety', async ({ page }) => {
  test.setTimeout(300_000)
  await login(page)
  await makeSpace(page, 'organization')
  const tag = Date.now().toString(36).toUpperCase()
  const bundle = taxBundle(tag)
  await goToView(page, 'Migração de dados')
  const { neutral, review, applyButton } = await bindAndReview(page, bundle)
  const controls = review.locator('[data-testid="lf-neutral-controls"]')
  await expect(controls).toContainText('bills_total · BRL (10^-2): 22000')
  await expect(controls).toContainText('bills_tax_total · BRL (10^-2): 2000')
  const confirmLabel = neutral.getByText('Confirmo o espaço de origem, o destino', { exact: false })
  const checkbox = review.getByRole('checkbox')
  const done = neutral.locator('[data-testid="lf-neutral-done"]')
  const batches = review.locator('[data-testid="lf-neutral-batches"]')

  // Stale confirmation: a changed bundle clears the review and the confirmation.
  await confirmLabel.click()
  await expect(checkbox).toBeChecked()
  await neutral.getByRole('textbox').fill(bundle.json + ' ')
  await expect(review).toHaveCount(0)
  await expect(checkbox).toHaveCount(0)
  await expect(applyButton).toHaveCount(0)
  await neutral.locator('[data-testid="lf-neutral-inspect"]').click()
  await neutral.locator('[data-testid="lf-neutral-workspace"]').selectOption(bundle.workspace)
  await neutral.locator('[data-testid="lf-neutral-review"]').click()
  await expect(review).toBeVisible()
  await expect(applyButton).toBeDisabled()

  // Apply, then replay: nothing is duplicated and the totals stay the same.
  await confirmLabel.click()
  await expect(checkbox).toBeChecked()
  await applyButton.click()
  await expect(done).toBeVisible()
  await expect(batches.locator('li[data-state="applied"]')).toHaveCount(2)
  await neutral.locator('[data-testid="lf-neutral-review"]').click()
  await expect(controls).toContainText('bills_total · BRL (10^-2): 22000')
  await expect(controls).toContainText('bills_tax_total · BRL (10^-2): 2000')
  await confirmLabel.click()
  await expect(checkbox).toBeChecked()
  await applyButton.click()
  await expect(done).toBeVisible()
  await expect(batches.locator('li[data-state="applied"]')).toHaveCount(2)
})

// Synthetic custom-field bundle (never real data): one contact, typed definitions and exact values.
// With unsupported=true the second definition uses a type the destination does not offer, so it is
// withheld with its own diagnostic and nothing is converted.
function customFieldBundle(tag, unsupported = false) {
  const workspace = 'neutral-cf-' + tag
  const encode = value => JSON.stringify(value)
  const base = { version: 'v1', kind: 'master_data', state: 'active', createdAt: null, updatedAt: null,
    money: [], references: [], artifacts: [] }
  const chunk = (id, resource, records) => {
    const text = encode({ format: 'librefinance.interchange.chunk.v1', id, workspaceId: workspace, resource, records })
    return {
      text,
      descriptor: {
        id, workspaceId: workspace, resource, count: records.length,
        bytes: Buffer.byteLength(text), sha256: createHash('sha256').update(text).digest('hex'),
      },
    }
  }
  const definition = (id, key, type, extra = {}) => ({ ...base, id, fields: {
    layout: 'librefinance.neutral.custom_field_definition.v1', key, label: 'Synthetic ' + key,
    field_type: type, entity_kind: 'contact', required: false, ...extra } })
  const value = (id, key, text) => ({ ...base, id, fields: {
    layout: 'librefinance.neutral.custom_field_value.v1', entity_kind: 'contact', entity_id: 'cust-1',
    definition_key: key, value: text } })
  const contacts = chunk('cf-contacts', 'contacts', [{ ...base, id: 'cust-1',
    fields: { observed: { name: 'Synthetic custom-field customer ' + tag, kind: 'customer' } } }])
  const definitions = chunk('cf-defs', 'custom_field_definitions', [
    definition('d-tier', 'tier', 'select', { options: ['gold', 'silver'] }),
    definition('d-second', 'second', unsupported ? 'currency' : 'number')])
  const values = chunk('cf-values', 'custom_field_values', [
    value('v-tier', 'tier', 'gold'), ...(unsupported ? [] : [value('v-second', 'second', '10.50')])])
  const manifest = encode({
    format: 'librefinance.interchange.v1',
    source: { system: 'generic', instanceId: 'inst-cf-' + tag, version: '1' },
    snapshotId: 'snap-cf-' + tag, cutoff: '2026-01-31T00:00:00Z',
    workspaces: [{ id: workspace, resources: [
      { resource: 'contacts', status: 'complete', count: 1 },
      { resource: 'custom_field_definitions', status: 'complete', count: 2 },
      { resource: 'custom_field_values', status: 'complete', count: values.descriptor.count },
    ] }],
    chunks: [contacts.descriptor, definitions.descriptor, values.descriptor],
    artifacts: [],
  })
  return {
    workspace,
    json: JSON.stringify({ manifest, chunks: {
      'cf-contacts': contacts.text, 'cf-defs': definitions.text, 'cf-values': values.text,
    } }),
  }
}

test('neutral bundle journey: custom-field definitions and exact values apply in three batches and replay safely', async ({ page }) => {
  test.setTimeout(300_000)
  await login(page)
  await makeSpace(page, 'organization')
  const tag = Date.now().toString(36).toUpperCase()
  const bundle = customFieldBundle(tag)
  await goToView(page, 'Migração de dados')
  const { neutral, review, applyButton } = await bindAndReview(page, bundle)
  const confirmLabel = neutral.getByText('Confirmo o espaço de origem, o destino', { exact: false })
  const checkbox = review.getByRole('checkbox')
  const done = neutral.locator('[data-testid="lf-neutral-done"]')
  const batches = review.locator('[data-testid="lf-neutral-batches"]')
  await expect(batches.locator('li')).toHaveCount(3)
  await confirmLabel.click()
  await expect(checkbox).toBeChecked()
  await applyButton.click()
  await expect(done).toBeVisible()
  await expect(batches.locator('li[data-state="applied"]')).toHaveCount(3)
  // Replay: every record keeps its durable mapping, so nothing is created twice.
  await neutral.locator('[data-testid="lf-neutral-review"]').click()
  await confirmLabel.click()
  await expect(checkbox).toBeChecked()
  await applyButton.click()
  await expect(done).toBeVisible()
  await expect(batches.locator('li[data-state="applied"]')).toHaveCount(3)
})

test('neutral bundle journey: an unsupported custom-field type is reported and never converted', async ({ page }) => {
  test.setTimeout(300_000)
  await login(page)
  await makeSpace(page, 'organization')
  const tag = Date.now().toString(36).toUpperCase()
  const bundle = customFieldBundle(tag, true)
  await goToView(page, 'Migração de dados')
  const { review } = await bindAndReview(page, bundle)
  const diagnostics = review.locator('[data-testid="lf-neutral-diagnostics"]')
  await expect(diagnostics).toContainText('custom_field_type_unsupported')
  await expect(diagnostics).toContainText('d-second')
})

test('neutral bundle journey: an unresolved tax rule reference withholds the bill and never infers tax', async ({ page }) => {
  test.setTimeout(300_000)
  await login(page)
  await makeSpace(page, 'organization')
  const tag = Date.now().toString(36).toUpperCase()
  const bundle = taxBundle(tag, true)
  await goToView(page, 'Migração de dados')
  const { review } = await bindAndReview(page, bundle)
  const diagnostics = review.locator('[data-testid="lf-neutral-diagnostics"]')
  await expect(diagnostics).toContainText('unresolved_reference')
  await expect(diagnostics).toContainText('tax_rule')
  const controls = review.locator('[data-testid="lf-neutral-controls"]')
  await expect(controls.filter({ hasText: 'bills_total' })).toHaveCount(0)
  await expect(controls.filter({ hasText: 'bills_tax_total' })).toHaveCount(0)
})

test('imported historical withholding is displayed without recalculating the recorded amount', async ({ page }) => {
  test.setTimeout(180_000)
  await login(page)
  await makeSpace(page, 'organization')
  const space = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + space
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const request = async (method, path, code, data) => {
    const response = await page.request.fetch(api + path, { method, headers,
      ...(data === undefined ? {} : { data }) })
    expect(response.status()).toBe(code)
    return response.json()
  }
  const source = { system: 'generic', companyId: 'historical-withholding-' + Date.now() }
  const apply = async (rows) => {
    const exportJson = JSON.stringify({ format: 'librefinance.normalized.v1', source, contacts: [], categories: [], ...rows })
    const preview = await request('POST', '/preview', 200, { exportJson })
    const plan = await request('POST', '/mapping-plan', 200, { exportJson })
    expect(plan.ready).toBe(true)
    expect(preview.ready).toBe(true)
    const result = await request('POST', '/import', 200, { exportJson, previewHash: preview.previewHash,
      planHash: plan.planHash, confirmed: true })
    expect(result.complete).toBe(true)
  }
  const before = await request('GET', '/journals', 200)
  await apply({ contacts: [{ sourceId: 'historical-customer', name: 'Synthetic historical customer',
    kind: 'customer', email: null, taxId: null }] })
  const recorded = [{ source_id: 'source-1', tax_id: 'tax-historical', label: '<b>Recorded source</b>',
    rate_bps: 500, amount_minor: 50 }]
  await apply({ salesInvoices: [{ sourceId: 'historical-invoice', number: 'HIST-WHT-1',
    customerSourceId: 'historical-customer', issueOn: '2026-03-10', dueOn: '2026-04-10',
    reference: null, currency: 'BRL', currencyScale: 2, status: 'open', totalMinor: 850,
    subtotalMinor: 900, taxMinor: 0, withheldMinor: 50, paidMinor: 0, country: 'BR', region: null,
    unmappedFields: [], lines: [{ sourceId: 'historical-line', description: 'Synthetic service', quantity: 1,
      unitPriceMinor: 1000, discountMinor: 100, taxRuleSourceIds: [], recordedWithholdings: recorded }] }] })
  await page.reload()
  await goToView(page, 'Faturas')
  await page.getByRole('row').filter({ hasText: 'HIST-WHT-1' }).getByRole('button', { name: 'Detalhes' }).click()
  const detail = page.getByRole('dialog', { name: 'Detalhes da fatura' })
  await expect(detail.getByTestId('component-gross')).toContainText('10,00')
  await expect(detail.getByTestId('component-discount')).toContainText('1,00')
  await expect(detail.getByTestId('component-base')).toContainText('9,00')
  const row = detail.getByTestId('recorded-withholding-row')
  await expect(row).toHaveCount(1)
  await expect(row).toContainText('source-1')
  await expect(row).toContainText('tax-historical')
  await expect(row).toContainText('<b>Recorded source</b>')
  await expect(row.locator('b')).toHaveCount(0)
  // 5 percent of the base would be 45 cents, but the historical amount is 50.
  await expect(row).toContainText('0,50')
  await expect(detail.getByRole('button', { name: 'Editar rascunho' })).toHaveCount(0)
  expect(await request('GET', '/journals', 200)).toEqual(before)
})

test('neutral attachments refuse an unverifiable request before reading any file or writing a link (#443)', async ({ page }) => {
  test.setTimeout(120_000)
  await login(page)
  await makeSpace(page, 'organization')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const base = '/index.php/apps/librefinance/api/spaces/' + spaceId + '/neutral-import'
  const token = await page.evaluate(() => OC.requestToken)
  const headers = { requesttoken: token, 'OCS-APIRequest': 'true' }
  const post = async (route, data, status) => {
    const response = await page.request.fetch(base + route, { method: 'POST', headers, data })
    expect(response.status(), route).toBe(status)
    return response.json()
  }
  // A bundle that is not a verified interchange bundle never reaches the Files observation.
  const plan = await post('/attachments-plan', { bundleJson: '{"manifest":"x","chunks":{}}', sourceWorkspaceId: 'any', mappings: [] }, 422)
  expect(plan.error).toBeTruthy()
  // The digest and workspace revision must be well formed, and the confirmation explicit.
  const unconfirmed = await post('/attachments-link', {
    bundleJson: '{"manifest":"x","chunks":{}}', sourceWorkspaceId: 'any', mappings: [],
    digest: '0'.repeat(64), workspaceRevision: 'w' + '0'.repeat(24),
  }, 422)
  expect(unconfirmed.error).toBe('import_confirmation_required')
  const malformed = await post('/attachments-link', {
    bundleJson: '{"manifest":"x","chunks":{}}', sourceWorkspaceId: 'any', mappings: [],
    digest: 'not-a-digest', workspaceRevision: 'stale', confirmed: true,
  }, 422)
  expect(malformed.error).toBe('invalid_import_plan_binding')
})

test('imported source evidence renders as escaped text and never as markup', async ({ page }) => {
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
  const customer = await request('POST', '/contacts', 201, { name: 'Synthetic customer', kind: 'customer' })
  const invoice = await request('POST', '/invoices', 201, { number: 'EVID-SALE-1', kind: 'invoice',
    contactId: customer.id, issueOn: '2026-11-20', dueOn: '2026-12-20', country: 'BR',
    lines: [{ description: 'Synthetic sale', quantity: 1, unitPriceMinor: 20000 }] })
  await request('POST', '/invoices/' + invoice.id + '/issue', 200, {})
  const markup = '<img src=x onerror="window.__evidenceXss=1"><b>bold</b> & "q"'
  // The typed read-only evidence is served by the native detail contract.
  await page.route('**/invoices/' + invoice.id, async route => {
    if (route.request().method() !== 'GET') return route.continue()
    const response = await route.fetch()
    const data = await response.json()
    data.sourceEvidence = { number: ' Orig-Nº 00042/a ', notes: markup, orderReference: 'po-9001',
      status: 'open', reference: 'SO-1' }
    await route.fulfill({ response, json: data })
  })
  await page.reload()
  await goToView(page, 'Faturas')
  await page.getByRole('row', { name: /EVID-SALE-1/ }).getByRole('button', { name: 'Detalhes' }).click()
  const dialog = page.getByRole('dialog', { name: 'Detalhes da fatura' })
  const evidence = dialog.locator('[data-testid="invoice-source-evidence"]')
  await expect(evidence).toBeVisible()
  await expect(evidence.locator('[data-testid="invoice-source-notes"]')).toHaveText(markup)
  await expect(evidence.locator('[data-testid="invoice-source-number"]')).toContainText('Orig-Nº 00042/a')
  await expect(evidence.locator('[data-testid="invoice-source-order"]')).toHaveText('po-9001')
  await expect(evidence.locator('img, b, script')).toHaveCount(0)
  expect(await page.evaluate(() => window.__evidenceXss)).toBeUndefined()
})
