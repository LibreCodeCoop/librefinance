// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { createHash } from 'node:crypto'
import { test, expect } from '@playwright/test'
import { login, makeSpace, goToView } from './helpers.mjs'

test('reconciliation suggestions find unloaded journals, ignore stale results and require manual confirmation', async ({ page }) => {
  test.setTimeout(120_000)
  await login(page)
  await makeSpace(page, 'personal')
  const id = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + id
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  async function request(method, path, status, data) {
    const response = await page.request.fetch(api + path, {
      method, headers, ...(data === undefined ? {} : { data }),
    })
    expect(response.status(), method + ' ' + path).toBe(status)
    return response.json()
  }
  const chart = (await request('GET', '/accounts', 200)).accounts
  const bank = chart.find(a => a.code === '1000')
  const income = chart.find(a => a.code === '4000')
  const tag = Date.now().toString(36)
  const date = '2026-11-20'
  async function post(key, amountMinor, memo, on = date) {
    return request('POST', '/journals', 201, {
      debitId: bank.id, creditId: income.id, amountMinor, memo, date: on,
      externalKey: 'candidate-' + tag + '-' + key,
    })
  }
  const first = await post('first', 3210, 'Synthetic candidate same day')
  const second = await post('second', 3210, 'Synthetic candidate near date', '2026-11-23')
  for (let n = 0; n < 51; n++) {
    await post('distractor-' + n, 100, 'Synthetic distractor ' + n)
  }
  const loaded = await request('GET', '/journals', 200)
  expect(loaded.journals).toHaveLength(50)
  expect(loaded.journals.map(row => row.id)).not.toContain(first.id)
  expect(loaded.journals.map(row => row.id)).not.toContain(second.id)
  await request('POST', '/imports', 201, {
    bankAccountId: bank.id,
    csv: 'id,date,amount,description\n'
      + 'target-' + tag + ',' + date + ',32.10,Synthetic evidence target\n'
      + 'other-' + tag + ',' + date + ',19.00,Synthetic evidence other\n',
  })
  const beforeAccounts = await request('GET', '/accounts', 200)
  const beforeStatement = await request('GET', '/transactions', 200)
  const target = beforeStatement.transactions.find(row => row.external_id === 'target-' + tag)
  const other = beforeStatement.transactions.find(row => row.external_id === 'other-' + tag)
  const writes = []
  page.on('request', r => {
    if (r.method() !== 'GET' && new URL(r.url()).pathname.includes('/api/spaces/' + id + '/')) writes.push(r)
  })
  const url = '/index.php/apps/librefinance/?spaceId=' + id + '&forceLanguage=pt_BR&view='
  await page.goto(url + 'banking')
  const row = name => page.getByRole('row').filter({ hasText: name })
  const dialog = page.getByRole('dialog', { name: 'Conciliar movimentação', exact: true })
  const suggestions = dialog.getByRole('region', { name: 'Sugestões de conciliação', exact: true })
  const trigger = suggestions.getByRole('button', { name: 'Buscar sugestões de conciliação', exact: true })
  const confirm = dialog.getByRole('button', { name: 'Confirmar conciliação', exact: true })
  async function open(name) {
    await row(name).getByRole('button', { name: 'Conciliar movimento ' + (name.endsWith('target') ? target.id : other.id), exact: true }).click()
    await expect(dialog).toBeVisible()
    await expect(confirm).toBeDisabled()
  }
  await open('Synthetic evidence target')
  let release, reached
  const gate = new Promise(resolve => { release = resolve })
  const held = new Promise(resolve => { reached = resolve })
  const pattern = new RegExp('/transactions/' + target.id + '/reconciliation-candidates\\?')
  const handler = async route => {
    const response = await route.fetch()
    reached(response.status())
    await gate
    await route.fulfill({ response })
  }
  await page.route(pattern, handler)
  try {
    await trigger.click()
    expect(await held).toBe(200)
    await dialog.getByRole('button', { name: 'Cancelar', exact: true }).click()
    await expect(dialog).toHaveCount(0)
    await open('Synthetic evidence other')
    await trigger.click()
    await expect(suggestions.getByText(/Nenhum candidato encontrado/)).toBeVisible()
    const stale = page.waitForResponse(r => pattern.test(r.url()))
    release()
    await (await stale).finished()
    await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))))
    await expect(suggestions.locator('[data-journal-id]')).toHaveCount(0)
    await expect(suggestions.getByText(/Nenhum candidato encontrado/)).toBeVisible()
    await expect(confirm).toBeDisabled()
  } finally {
    release()
    await page.unroute(pattern, handler)
  }
  await dialog.getByRole('button', { name: 'Cancelar', exact: true }).click()
  await open('Synthetic evidence target')
  await trigger.click()
  await expect(suggestions.getByText(/Vários candidatos correspondem/)).toBeVisible()
  await expect(suggestions.locator('[data-journal-id]')).toHaveCount(2)
  await expect(suggestions.locator('[data-journal-id="' + first.id + '"]')).toContainText('Mesma data do extrato')
  await expect(suggestions.locator('[data-journal-id="' + second.id + '"]')).toContainText('Dentro do intervalo')
  await expect(confirm).toBeDisabled()
  if (process.env.LF_RECONCILIATION_CAPTURE === '1') await page.screenshot({ path: 'test-results/reconciliation-ambiguous.png', animations: 'disabled' })
  // Filter changes invalidate evidence and any selected suggestion.
  await suggestions.locator('#lf-reconciliation-window').click()
  await page.getByRole('option').filter({ hasText: 'Somente a data do extrato' }).click()
  await expect(suggestions.locator('[data-journal-id]')).toHaveCount(0)
  await suggestions.getByRole('button', { name: 'Pesquisar novamente' }).click()
  await expect(suggestions.getByText(/Um candidato encontrado/)).toBeVisible()
  await expect(suggestions.locator('[data-journal-id]')).toHaveCount(1)
  await suggestions.getByRole('button', { name: 'Selecionar este lançamento' }).click()
  await expect(confirm).toBeEnabled()
  expect(writes).toHaveLength(0)
  expect(await request('GET', '/transactions', 200)).toEqual(beforeStatement)
  expect(await request('GET', '/accounts', 200)).toEqual(beforeAccounts)
  // Cancel is still read-only, and the native movements flow uses the same component.
  await dialog.getByRole('button', { name: 'Cancelar', exact: true }).click()
  await page.goto(url + 'finance')
  const nativeRow = row('Synthetic evidence target')
  const search = page.getByRole('searchbox', { name: 'Pesquisar movimentações' })
  await expect(search).toBeVisible()
  await search.fill('Synthetic evidence target')
  await search.press('Enter')
  await expect(nativeRow).toBeVisible()
  await nativeRow.getByRole('button', { name: 'Conferir', exact: true }).click()
  const native = page.getByRole('dialog', { name: 'Conferir movimentação', exact: true })
  const nativeSuggestions = native.getByRole('region', { name: 'Sugestões de conciliação', exact: true })
  await nativeSuggestions.getByRole('button', { name: 'Buscar sugestões de conciliação' }).click()
  await expect(nativeSuggestions.getByText(/Vários candidatos correspondem/)).toBeVisible()
  await nativeSuggestions.locator('[data-journal-id="' + first.id + '"]').getByRole('button', { name: 'Selecionar este lançamento' }).click()
  const confirmNative = native.getByRole('button', { name: 'Confirmar conferência' })
  await expect(confirmNative).toBeEnabled()
  if (process.env.LF_RECONCILIATION_CAPTURE === '1') await page.screenshot({ path: 'test-results/reconciliation-selected.png', animations: 'disabled' })
  const posted = page.waitForResponse(r => r.request().method() === 'POST' && r.url().endsWith('/transactions/' + target.id + '/match'))
  await confirmNative.click()
  expect((await posted).status()).toBe(200)
  await expect(native).toHaveCount(0)
  const after = await request('GET', '/transactions', 200)
  expect(after.transactions.find(row => row.id === target.id)).toMatchObject({ status: 'matched', matched_journal_id: first.id })
  expect(after.transactions.find(row => row.id === other.id).status).toBe('pending')
  expect(await request('GET', '/accounts', 200)).toEqual(beforeAccounts)
  expect(await request('GET', '/journals', 200)).toEqual(loaded)
  expect(writes.map(r => r.method())).toEqual(['POST'])
})

test('batch review confirms unique pairs and reports row-level outcomes without posting', async ({ page }) => {
  test.setTimeout(120_000)
  await login(page)
  await makeSpace(page, 'personal')
  const id = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + id
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  async function request(method, path, status, data) {
    const response = await page.request.fetch(api + path, {
      method, headers, ...(data === undefined ? {} : { data }),
    })
    expect(response.status(), method + ' ' + path).toBe(status)
    return response.json()
  }
  const chart = (await request('GET', '/accounts', 200)).accounts
  const bank = chart.find(a => a.code === '1000')
  const income = chart.find(a => a.code === '4000')
  const tag = Date.now().toString(36)
  const date = '2026-11-20'
  const post = (key, amountMinor) => request('POST', '/journals', 201, {
    debitId: bank.id, creditId: income.id, amountMinor, memo: 'Synthetic batch journal ' + key,
    date, externalKey: 'batch-' + tag + '-' + key,
  })
  const one = await post('one', 4410)
  const two = await post('two', 4420)
  await request('POST', '/imports', 201, {
    bankAccountId: bank.id,
    csv: 'id,date,amount,description\n'
      + 'b-one-' + tag + ',' + date + ',44.10,Synthetic batch one\n'
      + 'b-two-' + tag + ',' + date + ',44.20,Synthetic batch two\n',
  })
  const statement = await request('GET', '/transactions', 200)
  const rowOne = statement.transactions.find(row => row.external_id === 'b-one-' + tag)
  const rowTwo = statement.transactions.find(row => row.external_id === 'b-two-' + tag)
  await page.goto('/index.php/apps/librefinance/?spaceId=' + id + '&forceLanguage=pt_BR&view=banking')
  const dialog = page.getByRole('dialog', { name: 'Conciliar movimentação', exact: true })
  const batch = page.getByRole('dialog', { name: 'Confirmar lote de conciliação', exact: true })
  async function queue(name, row) {
    await page.getByRole('row').filter({ hasText: name })
      .getByRole('button', { name: 'Conciliar movimento ' + row.id, exact: true }).click()
    await expect(dialog).toBeVisible()
    const suggestions = dialog.getByRole('region', { name: 'Sugestões de conciliação', exact: true })
    await suggestions.getByRole('button', { name: 'Buscar sugestões de conciliação', exact: true }).click()
    await expect(suggestions.getByText(/Um candidato encontrado/)).toBeVisible()
    await suggestions.getByRole('button', { name: 'Adicionar à revisão em lote' }).click()
    await expect(dialog).toHaveCount(0)
    await expect(batch).toBeVisible()
  }
  await queue('Synthetic batch one', rowOne)
  // Closing the review keeps the queued pair available for later confirmation.
  await batch.getByRole('button', { name: 'Cancelar', exact: true }).click()
  await page.getByRole('button', { name: 'Revisar lote (1)' }).click()
  await batch.getByRole('button', { name: 'Cancelar', exact: true }).click()
  await queue('Synthetic batch two', rowTwo)
  await expect(batch.locator('[data-transaction-id]')).toHaveCount(2)
  // A competing claim lands after review: that pair must fail while the first completes.
  const rival = await post('rival', 4420)
  await request('POST', '/transactions/' + rowTwo.id + '/match', 200, { journalId: rival.id })
  const journalsBefore = await request('GET', '/journals', 200)
  const accountsBefore = await request('GET', '/accounts', 200)
  if (process.env.LF_RECONCILIATION_CAPTURE === '1') await page.screenshot({ path: 'test-results/reconciliation-batch-review.png', animations: 'disabled' })
  const posted = page.waitForResponse(r => r.request().method() === 'POST' && r.url().endsWith('/reconciliation-matches/batch'))
  await batch.getByRole('button', { name: 'Confirmar 2 conciliações', exact: true }).click()
  expect((await posted).status()).toBe(200)
  await expect(batch.locator('[data-transaction-id="' + rowOne.id + '"] [data-outcome="matched"]')).toContainText(/Conciliad[ao]/)
  await expect(batch.locator('[data-transaction-id="' + rowTwo.id + '"] [data-outcome="competing_claim"]')).toBeVisible()
  if (process.env.LF_RECONCILIATION_CAPTURE === '1') await page.screenshot({ path: 'test-results/reconciliation-batch-results.png', animations: 'disabled' })
  await batch.getByRole('button', { name: 'Concluir', exact: true }).click()
  const after = await request('GET', '/transactions', 200)
  expect(after.transactions.find(row => row.id === rowOne.id)).toMatchObject({ status: 'matched', matched_journal_id: one.id })
  expect(after.transactions.find(row => row.id === rowTwo.id)).toMatchObject({ status: 'matched', matched_journal_id: rival.id })
  expect(two.id).not.toBe(rival.id)
  expect(await request('GET', '/journals', 200)).toEqual(journalsBefore)
  expect(await request('GET', '/accounts', 200)).toEqual(accountsBefore)
})

// Synthetic neutral interchange bundle (never real data) with the financial-effect layouts
// of librefinance.neutral.layouts.v1: one bank account, movements and a reconciliation.
function effectsBundle(tag, { journalId = null } = {}) {
  const workspace = 'neutral-' + tag
  const date = '2026-11-20'
  const brl = (minor) => [{ role: 'amount', minor: String(minor), currency: 'BRL', scale: 2 }]
  const ref = (resource, id, role) => ({ workspaceId: workspace, resource, id, role, type: 'reference' })
  const record = (id, kind, fields, money, references) => ({
    id, version: 'v1', kind, state: 'active', createdAt: null, updatedAt: null,
    money, references, artifacts: [], fields,
  })
  const chunk = (id, resource, records) => {
    const text = JSON.stringify({ format: 'librefinance.interchange.chunk.v1', id, workspaceId: workspace, resource, records })
    return {
      text,
      descriptor: {
        id, workspaceId: workspace, resource, count: records.length,
        bytes: Buffer.byteLength(text), sha256: createHash('sha256').update(text).digest('hex'),
      },
    }
  }
  const code = 'SB' + tag
  const account = chunk('c-accounts', 'accounts', [record('acct-1', 'master_data', {
    layout: 'librefinance.neutral.account.v1', code, name: 'Synthetic bank ' + tag, account_kind: 'bank',
    enabled: true, balance_as_of: date,
  }, [
    { role: 'opening_balance', minor: '0', currency: 'BRL', scale: 2 },
    { role: 'current_balance', minor: '0', currency: 'BRL', scale: 2 },
  ], [])])
  const movement = (id, direction, minor, description) => record(id, 'bank_evidence', {
    layout: 'librefinance.neutral.movement.v1', origin_id: id, date, direction,
    ...(description === null ? {} : { description }),
  }, brl(minor), [ref('accounts', 'acct-1', 'account')])
  const resources = [{ resource: 'accounts', status: 'complete', count: 1 }]
  const chunks = [account]
  let movements = null
  let reconciliations = null
  if (journalId !== null) {
    movements = chunk('c-movements', 'movements', [
      movement('mv-in', 'in', 3210, 'Synthetic qualified inflow'),
      movement('mv-out', 'out', 1500, 'Synthetic qualified outflow'),
      // No description: the layout leaves it unqualified, so it must stay unresolved.
      movement('mv-bad', 'in', 777, null),
    ])
    reconciliations = chunk('c-reconciliations', 'reconciliations', [record('rec-in', 'bank_evidence', {
      layout: 'librefinance.neutral.reconciliation.v1', origin_id: 'rec-in', date,
      posted_journal_id: journalId, evidence: 'Synthetic statement evidence ' + tag,
    }, brl(3210), [ref('movements', 'mv-in', 'movement')])])
    resources.push({ resource: 'movements', status: 'complete', count: 3 },
      { resource: 'reconciliations', status: 'complete', count: 1 })
    chunks.push(movements, reconciliations)
  }
  const manifest = JSON.stringify({
    format: 'librefinance.interchange.v1',
    source: { system: 'generic', instanceId: 'inst-' + tag, version: '1' },
    snapshotId: 'snap-' + (journalId === null ? 'a-' : 'b-') + tag, cutoff: '2026-11-30T00:00:00Z',
    workspaces: [{ id: workspace, resources }],
    chunks: chunks.map(c => c.descriptor), artifacts: [],
  })
  const texts = {}
  for (const c of chunks) texts[c.descriptor.id] = c.text
  return { workspace, code, json: JSON.stringify({ manifest, chunks: texts }) }
}

test('native historical effects: read-only plan, one movement reconciled to an existing journal, stale and unresolved never applied, replay creates nothing', async ({ page }) => {
  test.setTimeout(300_000)
  await login(page)
  await makeSpace(page, 'organization')
  const id = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + id
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  async function request(method, path, status, data) {
    const response = await page.request.fetch(api + path, {
      method, headers, ...(data === undefined ? {} : { data }),
    })
    expect(response.status(), method + ' ' + path).toBe(status)
    return response.json()
  }
  const tag = Date.now().toString(36).toUpperCase()
  const accountsBundle = effectsBundle(tag)
  const workspace = accountsBundle.workspace
  const neutral = page.locator('[data-testid="lf-neutral-import"]')
  const review = neutral.locator('[data-testid="lf-neutral-review-result"]')
  const confirmLabel = neutral.getByText('Confirmo o espaço de origem, o destino', { exact: false })

  // Stage 1: bind the synthetic instance and import only the bank account through the UI.
  await goToView(page, 'Migração de dados')
  const binding = page.locator('[data-testid="lf-source-binding"]')
  await binding.getByRole('textbox').fill(accountsBundle.json)
  await binding.locator('[data-testid="lf-binding-inspect"]').click()
  await binding.locator('[data-testid="lf-binding-company"]').selectOption(workspace)
  await binding.getByText('Verifiquei que todo mapeamento existente', { exact: false }).click()
  await binding.locator('[data-testid="lf-binding-confirm"]').click()
  await expect(binding.locator('[data-testid="lf-binding-result"]')).toBeVisible()
  await neutral.getByRole('textbox').fill(accountsBundle.json)
  await neutral.locator('[data-testid="lf-neutral-inspect"]').click()
  await neutral.locator('[data-testid="lf-neutral-workspace"]').selectOption(workspace)
  await neutral.locator('[data-testid="lf-neutral-review"]').click()
  await expect(review).toBeVisible()
  await confirmLabel.click()
  await neutral.locator('[data-testid="lf-neutral-apply"]').click()
  await expect(neutral.locator('[data-testid="lf-neutral-done"]')).toBeVisible()

  const chart = (await request('GET', '/accounts', 200)).accounts
  const bank = chart.find(a => a.code === accountsBundle.code)
  const income = chart.find(a => a.code === '4000')
  expect(bank, 'imported synthetic bank account').toBeTruthy()
  expect(income, 'income account').toBeTruthy()
  // The existing journal the historical reconciliation points at: exactly 32.10 into the bank.
  const journal = await request('POST', '/journals', 201, {
    debitId: bank.id, creditId: income.id, amountMinor: 3210, memo: 'Synthetic existing journal',
    date: '2026-11-20', externalKey: 'effects-' + tag,
  })
  const journalsBefore = await request('GET', '/journals', 200)
  const accountsBefore = await request('GET', '/accounts', 200)
  const statementBefore = await request('GET', '/transactions', 200)

  // Stage 2: the effects bundle, reviewed against the already mapped account.
  const effects = effectsBundle(tag, { journalId: journal.id })
  await page.reload()
  await goToView(page, 'Migração de dados')
  await neutral.getByRole('textbox').fill(effects.json)
  await neutral.locator('[data-testid="lf-neutral-inspect"]').click()
  await neutral.locator('[data-testid="lf-neutral-workspace"]').selectOption(workspace)
  await neutral.locator('[data-testid="lf-neutral-review"]').click()
  await expect(review).toBeVisible()
  const plan = neutral.locator('[data-testid="lf-effects-plan-result"]')
  const unresolved = plan.locator('[data-testid="lf-effects-unresolved"]')
  const applyEffects = neutral.locator('[data-testid="lf-effects-apply"]')
  const confirmEffects = plan.getByText('Confirmo estes efeitos financeiros', { exact: false })
  async function loadPlan() {
    const planned = page.waitForResponse(r => r.url().endsWith('/neutral-import/effects-plan'))
    await neutral.locator('[data-testid="lf-effects-plan"]').click()
    expect((await planned).status()).toBe(200)
    await expect(plan).toBeVisible()
  }
  await loadPlan()
  // The plan is read-only and lists the unqualified movement as unresolved.
  await expect(unresolved).toContainText('mv-bad')
  await expect(unresolved).not.toContainText('mv-in')
  await expect(applyEffects).toBeDisabled()
  expect(await request('GET', '/transactions', 200)).toEqual(statementBefore)
  expect(await request('GET', '/journals', 200)).toEqual(journalsBefore)
  expect(await request('GET', '/accounts', 200)).toEqual(accountsBefore)

  // A stale plan binding is refused by the real server and applies nothing.
  await confirmEffects.click()
  await expect(plan.getByRole('checkbox')).toBeChecked()
  await expect(applyEffects).toBeEnabled()
  const stale = async route => {
    const body = route.request().postDataJSON()
    await route.continue({ postData: JSON.stringify({ ...body, effectsHash: '0'.repeat(64) }) })
  }
  await page.route('**/neutral-import/effects-apply', stale)
  try {
    const refused = page.waitForResponse(r => r.url().endsWith('/neutral-import/effects-apply'))
    await applyEffects.click()
    expect((await refused).status()).toBe(409)
  } finally {
    await page.unroute('**/neutral-import/effects-apply', stale)
  }
  await expect(neutral.getByRole('alert')).toBeVisible()
  await expect(neutral.locator('[data-testid="lf-effects-done"]')).toHaveCount(0)
  await expect(applyEffects).toBeDisabled()
  expect(await request('GET', '/transactions', 200)).toEqual(statementBefore)
  expect(await request('GET', '/journals', 200)).toEqual(journalsBefore)
  expect(await request('GET', '/accounts', 200)).toEqual(accountsBefore)

  // Confirmed apply with the genuine plan: two qualified movements, one reconciliation.
  await confirmEffects.click()
  await expect(plan.getByRole('checkbox')).toBeChecked()
  const applied = page.waitForResponse(r => r.url().endsWith('/neutral-import/effects-apply'))
  await applyEffects.click()
  expect((await applied).status()).toBe(200)
  await expect(neutral.locator('[data-testid="lf-effects-done"]')).toBeVisible()
  const statementAfter = await request('GET', '/transactions', 200)
  expect(statementAfter.transactions).toHaveLength(statementBefore.transactions.length + 2)
  const created = statementAfter.transactions.filter(row =>
    !statementBefore.transactions.some(old => old.id === row.id))
  const inflow = created.find(row => Number(row.amount_minor) === 3210)
  const outflow = created.find(row => Number(row.amount_minor) === -1500)
  expect(inflow, 'qualified inflow').toMatchObject({
    bank_account_id: bank.id, status: 'matched', matched_journal_id: journal.id,
  })
  expect(outflow, 'qualified outflow').toMatchObject({ bank_account_id: bank.id, status: 'pending' })
  expect(created.some(row => Math.abs(Number(row.amount_minor)) === 777)).toBe(false)
  // Matching an existing journal posts nothing: ledger and balances are unchanged.
  expect(await request('GET', '/journals', 200)).toEqual(journalsBefore)
  expect(await request('GET', '/accounts', 200)).toEqual(accountsBefore)

  // Replay: planning and applying the same bundle again repeats no effect.
  await loadPlan()
  await expect(unresolved).toContainText('mv-bad')
  await confirmEffects.click()
  await expect(plan.getByRole('checkbox')).toBeChecked()
  const replayed = page.waitForResponse(r => r.url().endsWith('/neutral-import/effects-apply'))
  await applyEffects.click()
  expect((await replayed).status()).toBe(200)
  await expect(neutral.locator('[data-testid="lf-effects-done"]')).toBeVisible()
  expect(await request('GET', '/transactions', 200)).toEqual(statementAfter)
  expect(await request('GET', '/journals', 200)).toEqual(journalsBefore)
  expect(await request('GET', '/accounts', 200)).toEqual(accountsBefore)
})
