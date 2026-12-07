// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { readFile } from 'node:fs/promises'
import { test, expect } from '@playwright/test'
import { login, makeSpace, goToView } from './helpers.mjs'

test('statement preview cancels, rejects stale evidence and confirms only current pending rows', async ({ page }) => {
  test.setTimeout(120_000)
  await login(page)
  await makeSpace(page, 'personal')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const get = async path => {
    const response = await page.request.get(api + path, { headers })
    expect(response.status()).toBe(200)
    return response.json()
  }
  const before = { accounts: await get('/accounts'), journals: await get('/journals'), transactions: await get('/transactions') }
  const account = before.accounts.accounts.find(row => row.is_bank && row.active)
  const csv = (id, amount, desc) => 'id,date,amount,description\n' + id + ',2026-11-20,' + amount + ',' + desc + '\n'
  const source = csv('preview-a', '-12.34', 'Synthetic source A')
  const other = csv('preview-b', '25.67', 'Synthetic source B')
  const importRequests = []
  page.on('request', request => {
    if (request.method() === 'POST' && request.url().endsWith('/imports')) importRequests.push(request.postDataJSON())
  })
  await goToView(page, 'Movimentações')
  const dialog = page.getByRole('dialog', { name: 'Importar extrato CSV' })
  const open = async () => {
    await page.locator('#lf-import-menu').click()
    await page.getByRole('menu', { name: 'Importar extrato' }).getByRole('menuitem', { name: 'Arquivo CSV' }).click()
    await expect(dialog).toBeVisible()
  }
  const select = (name, text) => dialog.locator('input[type=file]').setInputFiles({
    name, mimeType: 'text/csv', buffer: Buffer.from(text),
  })
  const preview = dialog.getByRole('button', { name: 'Pré-visualizar extrato', exact: true })
  const confirm = dialog.getByRole('button', { name: 'Confirmar importação', exact: true })
  const panel = dialog.getByRole('region', { name: 'Prévia da importação do extrato' })
  await open()
  await select('first.csv', source)
  await preview.click()
  await expect(panel).toContainText('Synthetic source A')
  await expect(panel).toContainText('Novo: 1;')
  await expect(confirm).toBeEnabled()
  if (process.env.LF_STATEMENT_PREVIEW_CAPTURE === '1') {
    await dialog.screenshot({ path: 'test-results/statement-preview-ready.png' })
  }
  expect(importRequests).toHaveLength(0)
  expect(await get('/transactions')).toEqual(before.transactions)
  await dialog.getByRole('button', { name: 'Cancelar', exact: true }).click()
  await expect(dialog).toHaveCount(0)
  expect(importRequests).toHaveLength(0)

  // A delayed preview for A may not authorize B, even after the server
  // successfully prepared A. File replacement remains available while reading.
  await open()
  await select('first.csv', source)
  let reached
  let release
  const arrived = new Promise(resolve => { reached = resolve })
  const gate = new Promise(resolve => { release = resolve })
  await page.route('**/imports/preview', async route => {
    const response = await route.fetch()
    reached(response.status())
    await gate
    await route.fulfill({ response })
  }, { times: 1 })
  try {
    await preview.click()
    expect(await arrived).toBe(200)
    await select('second.csv', other)
    await expect(confirm).toHaveCount(0)
    await preview.click()
    await expect(panel).toContainText('Synthetic source B')
    const late = page.waitForResponse(r => r.url().endsWith('/imports/preview')
      && r.request().postDataJSON().csv === source)
    release()
    expect((await late).status()).toBe(200)
    await expect(panel).not.toContainText('Synthetic source A')
    await expect(panel).toContainText('Synthetic source B')
  } finally { release() }

  // Simulate a different authorized client importing the same ID after
  // preview. The browser must not silently accept the new replay state.
  const parallel = await page.request.post(api + '/imports', { headers, data: { bankAccountId: account.id, csv: other } })
  expect(parallel.status()).toBe(201)
  const rejected = page.waitForResponse(r => r.url().endsWith('/imports') && r.status() === 409)
  await confirm.click()
  expect((await rejected).status()).toBe(409)
  await expect(dialog.getByRole('alert')).toContainText('Revise o arquivo novamente')
  await expect(confirm).toHaveCount(0)
  await preview.click()
  await expect(panel).toContainText('já importado: 1;')
  await select('conflict.csv', csv('preview-b', '25.68', 'Synthetic source B'))
  await preview.click()
  await expect(panel).toContainText('conflitos: 1')
  await expect(confirm).toHaveCount(0)
  if (process.env.LF_STATEMENT_PREVIEW_CAPTURE === '1') {
    await dialog.screenshot({ path: 'test-results/statement-preview-conflict.png' })
  }
  await select('malformed.csv', csv('bad', 'bad', 'Synthetic invalid'))
  await preview.click()
  await expect(panel.getByRole('alert')).toContainText('Linha de dados 1')
  await expect(confirm).toHaveCount(0)
  await select('first.csv', source)
  await preview.click()
  await expect(panel).toContainText('Synthetic source A')
  await confirm.click()
  await expect(dialog).toHaveCount(0)
  expect(importRequests).toHaveLength(2)
  expect(importRequests.every(request => /^[0-9a-f]{64}$/.test(request.previewHash))).toBe(true)
  const entries = (await get('/transactions')).transactions
  expect(entries).toHaveLength(2)
  expect(entries.map(row => row.external_id)).toEqual(['preview-b', 'preview-a'])
  expect(entries.map(row => row.status)).toEqual(['pending', 'pending'])
  expect(await get('/accounts')).toEqual(before.accounts)
  expect(await get('/journals')).toEqual(before.journals)
})

test('derived OFX export downloads in the browser and denies another workspace', async ({ page }) => {
  test.setTimeout(120_000)
  await login(page)
  await makeSpace(page, 'personal')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const accounts = await (await page.request.get(api + '/accounts', { headers })).json()
  const account = accounts.accounts.find(row => row.is_bank && row.active)
  const imported = await page.request.post(api + '/imports', { headers, data: {
    bankAccountId: account.id,
    csv: 'id,date,amount,description\nexp-a,2026-11-20,-12.34,Synthetic export A\nexp-b,2026-11-21,25.67,Synthetic export B\n',
  } })
  expect(imported.status()).toBe(201)
  const before = await (await page.request.get(api + '/transactions', { headers })).json()
  const query = '?bankAccountId=' + account.id + '&from=2026-11-01&through=2026-11-30'

  // Direct access: a complete scope is required and the file is derived.
  const incomplete = await page.request.get(api + '/transactions/export?bankAccountId=' + account.id, { headers })
  expect(incomplete.status()).toBe(422)
  expect((await incomplete.json()).error).toBe('export_scope_required')
  const direct = await page.request.get(api + '/transactions/export' + query, { headers })
  expect(direct.status()).toBe(200)
  expect(direct.headers()['content-type']).toContain('application/x-ofx')
  expect(direct.headers()['x-librefinance-export']).toBe('derived')
  expect(direct.headers()['x-librefinance-derived']).toBe('true')
  expect(direct.headers()['x-librefinance-source-status']).toBe('source_unpreserved')
  expect(direct.headers()['content-disposition']).toMatch(/^attachment; filename="?derived-\d+-2026-11-01-2026-11-30\.ofx"?$/)
  const text = await direct.text()
  expect(text).toContain('not issued by a bank')
  expect(text).toContain('source-status=source_unpreserved')
  // A complete, verified export is refused when no original was preserved.
  const strict = await page.request.get(api + '/transactions/export' + query + '&requireVerified=1', { headers })
  expect(strict.status()).toBe(422)
  expect(await strict.json()).toEqual({ error: 'source_unpreserved' })
  expect(text).toContain('<FITID>exp-a</FITID>')
  expect(text).toContain('<TRNAMT>-12.34</TRNAMT>')
  expect(text).toContain('<TRNAMT>25.67</TRNAMT>')
  expect(text).not.toContain('LEDGERBAL')
  expect(text).not.toContain('BANKID')

  // Another workspace cannot export this account, and nothing changed.
  await makeSpace(page, 'personal')
  const otherId = new URL(page.url()).searchParams.get('spaceId')
  expect(otherId).not.toBe(spaceId)
  const denied = await page.request.get('/index.php/apps/librefinance/api/spaces/' + otherId
    + '/transactions/export' + query, { headers })
  expect(denied.status()).toBe(404)
  expect(await denied.text()).not.toContain('exp-a')
  expect(await (await page.request.get(api + '/transactions', { headers })).json()).toEqual(before)

  // Native browser download from the banking view.
  await page.goto('/index.php/apps/librefinance/?spaceId=' + spaceId + '&view=banking&forceLanguage=en')
  await page.locator('#lf-bank-filter').click()
  await page.getByRole('button', { name: account.name }).first().click()
  await page.locator('#lf-bank-from input').fill('2026-11-01')
  await page.locator('#lf-bank-through input').fill('2026-11-30')
  await page.getByRole('button', { name: 'Apply period', exact: true }).click()
  await expect(page.getByText('It is not an original bank statement.')).toBeVisible()
  await expect(page.locator('#lf-bank-derived-notice')).toContainText('Derived export, not a bank original')
  // Imported without a preserved original: reported, never shown as verified.
  await expect(page.locator('td.lf-bank-original[data-source-status="source_unpreserved"]').first())
    .toContainText('Original not preserved')
  if (process.env.LF_STATEMENT_PREVIEW_CAPTURE === '1') {
    await page.screenshot({ path: 'test-results/derived-export-notice.png', fullPage: true })
  }
  const [download] = await Promise.all([
    page.waitForEvent('download'),
    page.locator('#lf-bank-export-ofx').click(),
  ])
  expect(download.suggestedFilename()).toMatch(/^derived-\d+-2026-11-01-2026-11-30\.ofx$/)
  const saved = await readFile(await download.path(), 'utf8')
  expect(saved).toContain('Derived by LibreFinance from imported evidence; not issued by a bank')
  expect(saved).toContain('<FITID>exp-a</FITID>')
  expect(saved).not.toContain('LEDGERBAL')
  expect(saved).not.toContain('BANKID')

  // Requiring verified originals refuses this legacy scope with only the stable code.
  await page.locator('#lf-bank-require-verified').check({ force: true })
  await page.locator('#lf-bank-export-ofx').click()
  await expect(page.locator('#lf-bank-export-error')).toHaveText('Export failed: source_unpreserved')
  if (process.env.LF_STATEMENT_PREVIEW_CAPTURE === '1') {
    await page.screenshot({ path: 'test-results/derived-export-refused.png', fullPage: true })
  }
  expect(await (await page.request.get(api + '/transactions', { headers })).json()).toEqual(before)
})

test('account statement preview invalidates on a destination account change', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'personal')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const chart = await page.request.get(api + '/accounts', { headers })
  expect(chart.status()).toBe(200)
  const first = (await chart.json()).accounts.find(row => row.is_bank && row.active)
  const created = await page.request.post(api + '/accounts', { headers, data: {
    code: '1099', name: 'Synthetic reserve account', class: 'asset', isBank: true,
  } })
  expect(created.status()).toBe(201)
  const second = await created.json()
  await page.goto('/index.php/apps/librefinance/?spaceId=' + spaceId + '&view=banking&forceLanguage=en')
  await expect(page.getByRole('heading', { name: 'Account statement', exact: true })).toBeVisible()
  await page.getByRole('button', { name: 'Import statement', exact: true }).click()
  const dialog = page.getByRole('dialog', { name: 'Import bank statement' })
  const selector = dialog.getByRole('combobox', { name: 'Destination account' })
  await selector.click()
  await page.getByRole('option').filter({ hasText: first.name }).click()
  await dialog.locator('input[type=file]').setInputFiles({
    name: 'account.csv', mimeType: 'text/csv',
    buffer: Buffer.from('id,date,amount,description\nscoped-preview,2026-11-20,1.23,Synthetic account evidence\n'),
  })
  const preview = dialog.getByRole('button', { name: 'Preview statement', exact: true })
  const confirm = dialog.getByRole('button', { name: 'Confirm import', exact: true })
  const panel = dialog.getByRole('region', { name: 'Statement import preview' })
  const requestedFirst = page.waitForResponse(r => r.url().endsWith('/imports/preview'))
  await preview.click()
  expect((await (await requestedFirst).json()).bankAccountId).toBe(first.id)
  await expect(confirm).toBeEnabled()
  await selector.click()
  await page.getByRole('option').filter({ hasText: 'Synthetic reserve account' }).click()
  await expect(panel).toHaveCount(0)
  await expect(confirm).toHaveCount(0)
  const requestedSecond = page.waitForResponse(r => r.url().endsWith('/imports/preview'))
  await preview.click()
  expect((await (await requestedSecond).json()).bankAccountId).toBe(second.id)
  await expect(confirm).toBeEnabled()
  await dialog.getByRole('button', { name: 'Cancel', exact: true }).click()
  const entries = await page.request.get(api + '/transactions', { headers })
  expect(entries.status()).toBe(200)
  expect((await entries.json()).transactions).toEqual([])
})
