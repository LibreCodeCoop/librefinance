// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { readFile } from 'node:fs/promises'
import { test, expect } from '@playwright/test'
import { login, makeSpace, goToView, openListFilter } from './helpers.mjs'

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
  expect(entries.map(row => row.external_id)).toEqual(['preview-a', 'preview-b'])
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
  await (await openListFilter(page, 'lf-bank', 'account', 'Account'))
    .getByRole('button', { name: account.name }).first().click()
  const period = await openListFilter(page, 'lf-bank', 'period', 'Period')
  await page.locator('#lf-bank-period-from').fill('2026-11-01')
  await page.locator('#lf-bank-period-through').fill('2026-11-30')
  await period.getByRole('button', { name: 'Apply period', exact: true }).click()
  await expect(page.getByText('It is not an original bank statement.')).toBeVisible()
  await expect(page.locator('#lf-bank-derived-notice')).toContainText('Derived export, not a bank original')
  // Imported without a preserved original: no movement claims to have one.
  await expect(page.locator('td.lf-bank-original')).toHaveCount(0)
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

test('account review compares an explicit statement balance read-only and never certifies', async ({ page }) => {
  test.setTimeout(120_000)
  await login(page)
  await makeSpace(page, 'personal')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const chart = (await (await page.request.get(api + '/accounts', { headers })).json()).accounts
  const account = chart.find(row => row.is_bank && row.active)
  const income = chart.find(row => row.code === '4000')
  // Hand-calculated: ledger 10000 on 2026-11-20 is matched to the statement
  // row; the statement also holds a pending fee of -1500, so closing 8500.
  const journal = await page.request.post(api + '/journals', { headers, data: {
    debitId: account.id, creditId: income.id, amountMinor: 10000, date: '2026-11-20',
    memo: 'Synthetic review income', externalKey: 'review:income',
  } })
  expect(journal.status()).toBe(201)
  const journalId = (await journal.json()).id
  const imported = await page.request.post(api + '/imports', { headers, data: {
    bankAccountId: account.id,
    csv: 'id,date,amount,description\nreview-in,2026-11-20,100.00,Synthetic income\n'
      + 'review-fee,2026-11-29,-15.00,Synthetic fee\n',
  } })
  expect(imported.status()).toBe(201)
  const rows = (await (await page.request.get(api + '/transactions', { headers })).json()).transactions
  const matched = await page.request.post(api + '/transactions/' + rows.find(r => r.external_id === 'review-in').id
    + '/match', { headers, data: { journalId } })
  expect(matched.status()).toBe(200)
  const snapshot = async () => ({
    accounts: await (await page.request.get(api + '/accounts', { headers })).json(),
    journals: await (await page.request.get(api + '/journals', { headers })).json(),
    transactions: await (await page.request.get(api + '/transactions', { headers })).json(),
  })
  const before = await snapshot()

  await page.goto('/index.php/apps/librefinance/?spaceId=' + spaceId + '&view=banking&forceLanguage=en')
  await (await openListFilter(page, 'lf-bank', 'account', 'Account'))
    .getByRole('button', { name: account.name }).first().click()
  // The filters float over the panel until they are closed.
  await page.locator('#lf-bank-account').click()
  await page.locator('#lf-bank-toggle').click()
  const review = page.locator('#lf-bank-review')
  await expect(review).toBeVisible()
  await review.locator('summary').first().click()
  await review.locator('#lf-bank-review-cutoff').fill('2026-11-30')

  // No statement evidence: unknown, never zero.
  await review.getByRole('button', { name: 'Review balance', exact: true }).click()
  await expect(page.locator('#lf-bank-review-status')).toHaveText('Unknown')
  await expect(page.locator('#lf-bank-review-statement')).toHaveText('Unknown')
  await expect(page.locator('#lf-bank-review-unresolved')).toHaveText('Unknown')
  await expect(page.locator('#lf-bank-review-result')).toContainText('Not certified')
  // The missing-evidence reason is specific, not a generic coverage message.
  await expect(page.locator('#lf-bank-review-reasons [data-reason="missing_statement_balance"]'))
    .toHaveText('No statement balance evidence was supplied.')

  // Explicit complete evidence explains the difference exactly.
  await review.locator('#lf-bank-review-balance').fill('85.00')
  await review.locator('#lf-bank-review-date').fill('2026-11-30')
  await review.locator('#lf-bank-review-from').fill('2026-11-01')
  await review.locator('#lf-bank-review-through').fill('2026-11-30')
  await review.getByRole('button', { name: 'Review balance', exact: true }).click()
  await expect(page.locator('#lf-bank-review-status')).toHaveText('Matched')
  await expect(page.locator('#lf-bank-review-unresolved')).not.toHaveText('Unknown')
  await expect(page.locator('#lf-bank-review-result')).toContainText('Not certified')
  await expect(page.locator('#lf-bank-review-result')).toContainText('Pending evidence (1)')
  // Exact amounts from the integer JSON payload render: 8500 and 10000 minor units.
  await expect(page.locator('#lf-bank-review-statement')).toHaveText(/85[.,]00/)
  await expect(page.locator('#lf-bank-review-ledger')).toHaveText(/100[.,]00/)
  // Anchored: only an exact zero passes; 10,00 / 100,00 / -50,00 must not.
  const exactZero = /^\s*(?:[^\d\s-]*\s*)?0[.,]00(?:\s*[^\d\s-]*)?\s*$/
  await expect(page.locator('#lf-bank-review-unresolved')).toHaveText(exactZero)
  for (const nonzero of ['10,00', '100.00', 'R$ 100,00', '-50,00', '0,01', '10.000,00']) {
    expect(exactZero.test(nonzero)).toBe(false)
  }
  for (const zero of ['0,00', '0.00', 'R$ 0,00', '0,00 BRL']) {
    expect(exactZero.test(zero)).toBe(true)
  }
  if (process.env.LF_STATEMENT_PREVIEW_CAPTURE === '1') {
    await page.screenshot({ path: 'test-results/statement-balance-review.png', fullPage: true })
  }

  // A mismatched statement date is unknown, and nothing was written.
  await review.locator('#lf-bank-review-date').fill('2026-11-29')
  await review.getByRole('button', { name: 'Review balance', exact: true }).click()
  await expect(page.locator('#lf-bank-review-status')).toHaveText('Unknown')
  await expect(page.locator('#lf-bank-review-reasons [data-reason="statement_date_mismatch"]'))
    .toHaveText('The statement balance date differs from the cutoff.')
  await expect(page.locator('#lf-bank-review-reasons [data-reason="incomplete_statement_coverage"]')).toHaveCount(0)

  // OFX evidence replaces the explicit fields; the same closing balance is matched.
  const ofx = '<OFX><STMTRS><CURDEF>BRL</CURDEF><BANKTRANLIST><DTSTART>20261101</DTSTART><DTEND>20261130</DTEND>'
    + '<STMTTRN><DTPOSTED>20261120</DTPOSTED><TRNAMT>100.00</TRNAMT><FITID>review-in</FITID><NAME>Synthetic income</NAME></STMTTRN>'
    + '<STMTTRN><DTPOSTED>20261129</DTPOSTED><TRNAMT>-15.00</TRNAMT><FITID>review-fee</FITID><NAME>Synthetic fee</NAME></STMTTRN>'
    + '</BANKTRANLIST><LEDGERBAL><BALAMT>85.00</BALAMT><DTASOF>20261130</DTASOF></LEDGERBAL></STMTRS></OFX>'
  await review.locator('input[type=file]').setInputFiles({ name: 'review.ofx', mimeType: 'application/x-ofx', buffer: Buffer.from(ofx) })
  await expect(review.locator('#lf-bank-review-balance')).toHaveCount(0)
  await review.getByRole('button', { name: 'Review balance', exact: true }).click()
  await expect(page.locator('#lf-bank-review-status')).toHaveText('Matched')
  await expect(page.locator('#lf-bank-review-result')).toContainText('Not certified')
  expect(await snapshot()).toEqual(before)
})

test('account review is reachable without movements, drops stale evidence and ignores late file reads', async ({ page }) => {
  test.setTimeout(120_000)
  await login(page)
  await makeSpace(page, 'personal')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  await page.goto('/index.php/apps/librefinance/?spaceId=' + spaceId + '&view=banking&forceLanguage=en')
  // A registered bank account with no imported movement can still be chosen.
  const picker = page.locator('#lf-bank-review-accounts')
  await expect(picker).toBeVisible()
  await picker.getByRole('button').first().click()
  const review = page.locator('#lf-bank-review')
  await expect(review).toBeVisible()
  await review.locator('#lf-bank-review-cutoff').fill('2026-11-30')
  await review.getByRole('button', { name: 'Review balance', exact: true }).click()
  await expect(page.locator('#lf-bank-review-status')).toHaveText('Unknown')
  await expect(page.locator('#lf-bank-review-statement')).toHaveText('Unknown')

  // Editing any evidence field hides the result that no longer applies.
  await review.locator('#lf-bank-review-balance').fill('1.00')
  await expect(page.locator('#lf-bank-review-result')).toHaveCount(0)

  // File reads are controlled deferred promises: one per File.text() call.
  await page.evaluate(() => {
    const original = File.prototype.text
    window.__reads = []
    File.prototype.text = function () {
      const file = this
      return new Promise(resolve => {
        window.__reads.push({ name: file.name, release: async () => {
          resolve(await original.call(file))
          // A macrotask runs after the app's continuation of this read.
          await new Promise(done => setTimeout(done, 0))
        } })
      })
    }
  })
  const input = review.locator('input[type=file]')
  const ofxFile = name => ({ name, mimeType: 'application/x-ofx', buffer: Buffer.from('<OFX></OFX>') })

  // A read superseded by a newer pick must not attach, even when it settles last.
  await input.setInputFiles(ofxFile('late.ofx'))
  await input.setInputFiles(ofxFile('second.ofx'))
  await expect.poll(() => page.evaluate(() => window.__reads.length)).toBe(2)
  await page.evaluate(() => window.__reads[1].release())
  await expect(review.getByText('second.ofx')).toBeVisible()
  await page.evaluate(() => window.__reads[0].release())
  await expect(review.getByText('second.ofx')).toBeVisible()
  await expect(review.getByText('late.ofx')).toHaveCount(0)

  // An invalid pick between a valid pick and its read also discards that read.
  await review.getByRole('button', { name: /remove|clear/i }).first().click().catch(() => {})
  await page.evaluate(() => { window.__reads.length = 0 })
  await input.setInputFiles(ofxFile('pending.ofx'))
  await expect.poll(() => page.evaluate(() => window.__reads.length)).toBe(1)
  await input.setInputFiles({ name: 'notes.txt', mimeType: 'text/plain', buffer: Buffer.from('x') })
  await page.evaluate(() => window.__reads[0].release())
  await expect(review.getByText('pending.ofx')).toHaveCount(0)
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

test('a CAMT.053 or MT940 file is recognized, shows its balances and is kept', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'personal')
  const mt940 = ':20:S\r\n:25:0001/123456\r\n:60F:C261130BRL100,00\r\n:61:261201C25,50NTRFNONREF//M1\r\n'
    + ':86:Synthetic MT940 receipt\r\n:62F:C261201BRL125,50\r\n-\r\n'
  await goToView(page, 'Movimentações')
  await page.locator('#lf-import-menu').click()
  await page.getByRole('menu', { name: 'Importar extrato' })
    .getByRole('menuitem', { name: 'Arquivo CAMT.053 ou MT940' }).click()
  const dialog = page.getByRole('dialog', { name: 'Importar extrato CAMT.053 ou MT940' })
  await expect(dialog).toContainText('LibreFinance/Statements')
  const select = text => dialog.locator('input[type=file]').setInputFiles({
    name: 'statement.sta', mimeType: 'text/plain', buffer: Buffer.from(text),
  })
  const preview = dialog.getByRole('button', { name: 'Pré-visualizar extrato', exact: true })
  const panel = dialog.getByRole('region', { name: 'Prévia da importação do extrato' })
  const confirm = dialog.getByRole('button', { name: 'Confirmar importação', exact: true })

  await select(mt940.replace('125,50', '125,51'))
  await preview.click()
  await expect(panel).toContainText('não bate com o saldo final')
  await expect(confirm).toHaveCount(0)

  await select(mt940)
  await preview.click()
  await expect(panel).toContainText('Novo: 1;')
  await expect(panel).toContainText('Synthetic MT940 receipt')
  await expect(panel.getByTestId('lf-statement-balances')).toContainText('125,50')
  await expect(panel).toContainText('A conta do arquivo não foi conferida')
  if (process.env.LF_STATEMENT_PREVIEW_CAPTURE === '1') {
    await dialog.screenshot({ path: 'test-results/statement-file-preview.png' })
  }
  await confirm.click()
  await expect(dialog).toHaveCount(0)
  await expect(page.getByText('Movimentações importadas: 1; já existentes: 0.', { exact: false }).first()).toBeVisible()
})
