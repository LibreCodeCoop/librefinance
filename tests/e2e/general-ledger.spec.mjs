// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { readFile } from 'node:fs/promises'
import { login, makeSpace, goToView, labIdentity } from './helpers.mjs'

test('general ledger exports every applied posting and opens the authorized reversal journal', async ({ page }) => {
  test.setTimeout(120_000)
  await login(page)
  await makeSpace(page, 'personal')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const accounts = await page.request.get(api + '/accounts', { headers })
  expect(accounts.status()).toBe(200)
  const chart = (await accounts.json()).accounts
  const bank = chart.find(a => a.code === '1000')
  const income = chart.find(a => a.code === '4000')
  const expense = chart.find(a => a.code === '5000')
  const suffix = Date.now().toString(36)
  async function post(id, date, debitId, creditId, amountMinor, memo) {
    const response = await page.request.post(api + '/journals', { headers, data: {
      debitId, creditId, amountMinor, date, memo, externalKey: 'e2e-ledger-' + suffix + '-' + id,
    } })
    expect(response.status()).toBe(201)
    return response.json()
  }
  await post('opening', '2000-12-31', bank.id, income.id, 10000, 'Synthetic opening')
  const original = await post('expense', '2001-01-01', expense.id, bank.id, 1234, 'Synthetic reversal origin')
  for (let i = 0; i < 50; i++) {
    await post('receipt-' + i, '2001-01-01', bank.id, income.id, 1, 'Synthetic receipt ' + i)
  }
  const reversal = await page.request.post(api + '/journals/' + original.id + '/reverse', { headers })
  expect(reversal.status()).toBe(200)
  const reversed = await reversal.json()
  await goToView(page, 'Relatórios')
  await page.getByRole('button', { name: /Razão contábil/ }).click()
  const view = page.getByRole('region', { name: 'Razão contábil', exact: true })
  const apply = view.getByRole('button', { name: 'Aplicar período' })
  await expect(apply).toBeDisabled()
  await view.locator('#lf-ledger-account').click()
  await page.getByRole('option').filter({ hasText: '1000 · ' + bank.name }).click()
  await view.locator('#lf-ledger-from').fill('2001-01-01')
  await view.locator('#lf-ledger-through').fill('2099-12-31')
  await apply.click()
  await expect(view.getByText('Exibindo 50 de 52 registros contabilizados.')).toBeVisible()
  await expect(view.getByText('Saldo inicial').locator('..')).toContainText('100,00')
  await expect(view.getByText('Saldo final').locator('..')).toContainText('100,50')
  const table = view.locator('.lf-data-table').first()
  await expect(table.locator('tbody tr')).toHaveCount(50)
  if (process.env.LF_GENERAL_LEDGER_CAPTURE === '1') {
    await page.screenshot({ path: 'test-results/general-ledger-applied.png', animations: 'disabled' })
    await table.locator('thead').scrollIntoViewIfNeeded()
    await page.screenshot({ path: 'test-results/general-ledger-rows.png', animations: 'disabled' })
  }
  const download = page.waitForEvent('download')
  await view.getByRole('button', { name: 'Exportar CSV', exact: true }).click()
  const file = await download
  expect(file.suggestedFilename()).toBe('librefinance-general-ledger.csv')
  const csv = await readFile(await file.path(), 'utf8')
  const lines = csv.trimEnd().split('\r\n')
  expect(lines).toHaveLength(55) // header + opening + 52 postings + closing
  expect(lines[1]).toContain(',opening,')
  expect(lines[1]).toMatch(/,10000$/)
  expect(lines[2]).toContain(',-1234,0,1234,8766')
  expect(lines[53]).toContain(',' + reversed.id + ',' + original.id + ',')
  expect(lines[53]).toContain(',1234,1234,0,10050')
  expect(lines[54]).toContain(',closing,')
  expect(lines[54]).toMatch(/,10050$/)
  await expect(table.locator('tbody tr')).toHaveCount(50)
  await view.getByRole('button', { name: 'Carregar mais', exact: true }).click()
  await expect(table.locator('tbody tr')).toHaveCount(52)
  await view.getByRole('button', { name: '#' + reversed.id, exact: true }).click()
  const dialog = page.getByRole('dialog', { name: 'Lançamento realizado' })
  await expect(dialog.getByText('Estorno: Synthetic reversal origin')).toBeVisible()
  await expect(dialog.locator('tbody tr')).toHaveCount(2)
  if (process.env.LF_GENERAL_LEDGER_CAPTURE === '1') await page.screenshot({ path: 'test-results/general-ledger-journal.png', animations: 'disabled' })
  await dialog.getByRole('button', { name: 'Estorno do lançamento #' + original.id }).click()
  await expect(dialog.getByText('Synthetic reversal origin', { exact: true })).toBeVisible()
  await expect(dialog.locator('tbody tr')).toHaveCount(2)
  await page.keyboard.press('Escape')
  await expect(dialog).toHaveCount(0)
  // Re-apply, change the ledger, and ensure stale pagination cannot mix versions.
  await apply.click()
  await expect(table.locator('tbody tr')).toHaveCount(50)
  await post('backdated', '2000-12-30', bank.id, income.id, 9, 'Synthetic later posting')
  await view.getByRole('button', { name: 'Carregar mais', exact: true }).click()
  await expect(view.getByRole('alert')).toContainText('O razão foi alterado')
  await expect(table).toHaveCount(0)
  await apply.click()
  await expect(view.getByText('Saldo inicial').locator('..')).toContainText('100,09')
})

test('member capital and reserve lists an unattributed equity posting as unresolved and exports no guessed row', async ({ page }) => {
  test.setTimeout(120_000)
  await login(page)
  await makeSpace(page, 'personal')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const chart = (await (await page.request.get(api + '/accounts', { headers })).json()).accounts
  const bank = chart.find(a => a.code === '1000')
  const equity = chart.find(a => a.code === '3000')
  const year = new Date().getFullYear()
  const posted = await page.request.post(api + '/journals', { headers, data: {
    debitId: bank.id, creditId: equity.id, amountMinor: 5000, date: year + '-01-15',
    memo: 'Synthetic equity integralization', externalKey: 'e2e-member-equity-' + Date.now().toString(36),
  } })
  expect(posted.status()).toBe(201)
  await goToView(page, 'Relatórios')
  await page.getByRole('button', { name: /Capital e reserva dos associados/ }).click()
  const view = page.getByRole('region', { name: 'Capital e reserva dos associados', exact: true })
  await view.getByRole('button', { name: 'Aplicar ano' }).click()
  // Nothing is inferred: no member total exists, and the posting is explicit and unresolved.
  await expect(view.getByText('Nenhuma movimentação atribuída a associados neste ano')).toBeVisible()
  await expect(view.getByText('1 lançamentos de patrimônio líquido não têm atribuição verificada e não entram nos totais.')).toBeVisible()
  await expect(view.getByText('Sem evidência de atribuição')).toBeVisible()
  await expect(view.getByText('Synthetic equity integralization')).toBeVisible()
  await view.getByRole('button', { name: 'Mostrar lançamentos de origem' }).click()
  // The drill-down shows only attributed postings: the unresolved one is not listed there.
  await expect(view.getByText('Synthetic equity integralization')).toHaveCount(1)
  const download = page.waitForEvent('download')
  await view.getByRole('button', { name: 'Exportar CSV', exact: true }).click()
  const file = await download
  expect(file.suggestedFilename()).toBe('librefinance-member-equity-' + year + '.csv')
  const csv = await readFile(await file.path(), 'utf8')
  expect(csv).toBe('year,month,contactId,contactName,classification,origin,postingId,journalId,date,memo,evidenceId,equityMinor,counted\r\n')
})

test('member capital and reserve exports populated synthetic attributed rows as exact CSV', async ({ page }) => {
  test.setTimeout(120_000)
  await login(page)
  await makeSpace(page, 'personal')
  const year = new Date().getFullYear()
  const row = { year: 2026, month: 3, contactId: 7, contactName: 'Ana Silva', classification: 'reserve', origin: 'production',
    postingId: 11, journalId: 5, date: '2026-03-31', memo: 'Retention', evidenceId: 'ev0001', equityMinor: '12345', counted: true }
  const items = [
    row,
    { ...row, postingId: 12, classification: 'capital', equityMinor: '-500', counted: false },
    { ...row, postingId: 13, equityMinor: null, counted: false },
    { ...row, postingId: 14, equityMinor: '9007199254740993' },
    { ...row, postingId: 15, contactName: '=HYPERLINK("x")' },
  ]
  // Only the export page is synthetic; the totals are the real (empty) report of the new space.
  await page.route(/\/member-equity\/export\?/, route => route.fulfill({
    status: 200, contentType: 'application/json',
    body: JSON.stringify({ items, nextAfterId: null, snapshot: '0'.repeat(64) }),
  }))
  await goToView(page, 'Relatórios')
  await page.getByRole('button', { name: /Capital e reserva dos associados/ }).click()
  const view = page.getByRole('region', { name: 'Capital e reserva dos associados', exact: true })
  await view.getByRole('button', { name: 'Aplicar ano' }).click()
  await expect(view.getByText('Nenhuma movimentação atribuída a associados neste ano')).toBeVisible()
  const download = page.waitForEvent('download')
  await view.getByRole('button', { name: 'Exportar CSV', exact: true }).click()
  const file = await download
  expect(file.suggestedFilename()).toBe('librefinance-member-equity-' + year + '.csv')
  const csv = await readFile(await file.path(), 'utf8')
  const lines = csv.split('\r\n')
  expect(lines[0]).toBe('year,month,contactId,contactName,classification,origin,postingId,journalId,date,memo,evidenceId,equityMinor,counted')
  expect(lines[1]).toBe('2026,3,7,Ana Silva,reserve,production,11,5,2026-03-31,Retention,ev0001,12345,true')
  expect(lines[2]).toBe('2026,3,7,Ana Silva,capital,production,12,5,2026-03-31,Retention,ev0001,-500,false')
  expect(lines[3]).toBe('2026,3,7,Ana Silva,reserve,production,13,5,2026-03-31,Retention,ev0001,,false')
  expect(lines[4]).toBe('2026,3,7,Ana Silva,reserve,production,14,5,2026-03-31,Retention,ev0001,9007199254740993,true')
  expect(lines[5]).toContain('"\'=HYPERLINK(""x"")"')
  expect(lines[5]).not.toContain(',=HYPERLINK')
  expect(lines[6]).toBe('')
  expect(lines).toHaveLength(7)
})

// Financial summaries (#402). Every expected value is hand-computed in minor units from the synthetic fixtures below.
test('financial summaries drill down, export exact CSV, deny the viewer export and discard stale responses', async ({ page, browser }) => {
  test.setTimeout(240_000)
  await login(page)
  await makeSpace(page, 'personal')
  const origin = new URL(page.url()).origin
  const appUrl = '/index.php/apps/librefinance/'
  const apiRoot = appUrl + 'api'
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const suffix = Date.now().toString(36)
  const send = async (method, path, data, status) => {
    const response = await page.request.fetch(apiRoot + path, { method, headers, data })
    expect(response.status(), method + ' ' + path).toBe(status)
    return response.json()
  }
  // Exported data cells are always quoted; the header line is not.
  const cells = line => line.slice(1, -1).split('","')
  async function open(spaceId) {
    await page.goto(appUrl + '?spaceId=' + spaceId + '&forceLanguage=pt_BR')
    await goToView(page, 'Relatórios')
    await page.getByRole('button', { name: /Resumos de receitas, despesas e impostos/ }).click()
    return page.getByRole('region', { name: 'Resumos de receitas, despesas e impostos', exact: true })
  }
  async function choose(view, id, label) {
    await view.locator(id).click()
    await page.getByRole('option').filter({ hasText: label }).first().click()
  }
  async function period(view, from, through) {
    await view.locator('#lf-summary-from').fill(from)
    await view.locator('#lf-summary-through').fill(through)
  }
  // The late response is fully received, then two animation frames let the page's own response handler
  // (promise continuations and the resulting render) run before any negative assertion; no fixed delay.
  async function settleResponse(response) {
    await response.finished()
    await response.body()
    await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))))
  }
  async function exportCsv(view, filename) {
    const download = page.waitForEvent('download')
    await view.getByRole('button', { name: 'Exportar CSV', exact: true }).click()
    const file = await download
    expect(file.suggestedFilename()).toBe(filename)
    return (await readFile(await file.path(), 'utf8')).trimEnd().split('\r\n')
  }

  // ---- Ledger fixture (BRL): income 5000 + 52 x 1, expense 1200 reversed, expense 300, one posting outside the period. ----
  const ledger = await send('POST', '/spaces', { name: 'Synthetic summary ledger ' + suffix, kind: 'organization', currency: 'BRL' }, 201)
  const lb = '/spaces/' + ledger.id
  const chart = (await send('GET', lb + '/accounts', undefined, 200)).accounts
  const bank = chart.find(a => a.code === '1000').id
  const incomeAccount = chart.find(a => a.code === '4000').id
  const expenseAccount = chart.find(a => a.code === '5000').id
  const category = await send('POST', lb + '/categories',
    { code: 'SYN' + suffix.toUpperCase().slice(-6), name: 'Synthetic income', kind: 'income', accountId: incomeAccount }, 201)
  const post = (key, date, debitId, creditId, amountMinor, memo, categoryId) => send('POST', lb + '/journals',
    { debitId, creditId, amountMinor, date, memo, externalKey: 'e2e-fs-' + suffix + '-' + key, ...(categoryId ? { categoryId } : {}) }, 201)
  await post('sale', '2026-03-05', bank, incomeAccount, 5000, 'Synthetic summary sale', category.id)
  const spent = await post('spent', '2026-03-06', expenseAccount, bank, 1200, 'Synthetic summary spent')
  await post('kept', '2026-03-07', expenseAccount, bank, 300, '=1+1')
  await post('outside', '2025-12-31', bank, incomeAccount, 777, 'Synthetic summary outside')
  for (let i = 0; i < 52; i++) await post('r' + i, '2026-03-08', bank, incomeAccount, 1, 'Synthetic receipt ' + i)
  await send('POST', lb + '/journals/' + spent.id + '/reverse', undefined, 200)

  let view = await open(ledger.id)
  const apply = view.getByRole('button', { name: 'Aplicar período', exact: true })
  const metrics = view.locator('.lf-report-metrics[data-currency="BRL"]')
  const rows = view.locator('.lf-table-scroll:not([data-breakdown] *) .lf-data-table tbody tr')
  await period(view, '2026-01-01', '2099-12-31')

  // Drill-down: the aggregate (5000 + 52 = 5052; the outside posting is excluded) and its pages (50 + 3 rows).
  await apply.click()
  await expect(metrics).toContainText('50,52')
  await expect(rows).toHaveCount(50)
  await view.getByRole('button', { name: 'Mais registros', exact: true }).click()
  await expect(rows).toHaveCount(53)
  await expect(view.getByRole('button', { name: 'Mais registros', exact: true })).toHaveCount(0)

  // Category filter keeps only the categorised sale (5000).
  const pickCategory = async name => {
    await view.locator('#lf-summary-category').click()
    await page.getByRole('option', { name, exact: true }).click()
  }
  await pickCategory('Synthetic income')
  await expect(metrics).toHaveCount(0)
  await apply.click()
  await expect(metrics).toContainText('50,00')
  await expect(rows).toHaveCount(1)
  await pickCategory('Todas')

  // Currency filter: another currency has no rows and no invented zero.
  await view.locator('#lf-summary-currency').fill('USD')
  await apply.click()
  await expect(view.getByText('Nenhum registro neste período').first()).toBeVisible()
  await expect(metrics).toHaveCount(0)
  await view.locator('#lf-summary-currency').fill('BRL')

  // Expense report: 1200 - 1200 (reversal) + 300 = 300.
  await choose(view, '#lf-summary-report', 'Resumo de despesas')
  await apply.click()
  await expect(metrics).toContainText('3,00')
  await expect(rows).toHaveCount(3)
  // Profit and loss: 5052 - 300 = 4752.
  await choose(view, '#lf-summary-report', 'Lucros e perdas')
  await apply.click()
  await expect(metrics).toContainText('47,52')
  // Cash basis counts only journals that move a bank account (all of these do).
  await choose(view, '#lf-summary-basis', 'Regime de caixa')
  await apply.click()
  await expect(metrics).toContainText('47,52')
  await expect(view.getByText('O regime de caixa conta os lançamentos que movimentam uma conta bancária.')).toBeVisible()
  await choose(view, '#lf-summary-basis', 'Regime de competência')

  // Owner export: exact integers, formula neutralization and the equivalence footer.
  await choose(view, '#lf-summary-report', 'Resumo de despesas')
  await apply.click()
  await expect(rows).toHaveCount(3)
  const lines = await exportCsv(view, 'librefinance-expense-2026-01-01-2099-12-31.csv')
  expect(lines).toHaveLength(5) // header + original + reversal + kept + footer
  const header = lines[0].split(',')
  const data = lines.slice(1, 4).map(cells)
  expect(data.map(r => r[header.indexOf('amount_minor')]).sort()).toEqual(['-1200', '1200', '300'])
  expect(data.some(r => r[header.indexOf('memo')] === "'=1+1")).toBe(true)
  expect(lines[4]).toBe('"# report=expense basis=accrual source=ledger from=2026-01-01 through=2099-12-31 equivalence=not_claimed"')

  // ---- Stale responses: a late summary or detail response is discarded after a filter change. ----
  await choose(view, '#lf-summary-report', 'Resumo de receitas')
  await view.locator('#lf-summary-currency').fill('')
  let detailRequests = 0
  page.on('request', request => { if (/\/financial-summary\/detail\?/.test(request.url())) detailRequests++ })
  const detailsBeforeSummary = detailRequests
  let release
  const gate = new Promise(resolve => { release = resolve })
  await page.route(/\/financial-summary\?/, async route => { await gate; await route.continue() })
  await apply.click()
  await expect(view.getByRole('status')).toBeVisible()
  await view.locator('#lf-summary-currency').fill('EUR')
  const late = page.waitForResponse(r => /\/financial-summary\?/.test(r.url()))
  release()
  await settleResponse(await late)
  await expect(metrics).toHaveCount(0)
  await expect(rows).toHaveCount(0)
  await expect(view.getByRole('button', { name: 'Exportar CSV', exact: true })).toHaveCount(0)
  // The discarded overview must not spend another report slot on a detail page.
  expect(detailRequests).toBe(detailsBeforeSummary)
  await page.unroute(/\/financial-summary\?/)
  await view.locator('#lf-summary-currency').fill('')

  const detailsBefore = detailRequests
  let releaseDetail
  const detailGate = new Promise(resolve => { releaseDetail = resolve })
  await page.route(/\/financial-summary\/detail\?/, async route => { await detailGate; await route.continue() })
  await apply.click()
  await expect.poll(() => detailRequests).toBe(detailsBefore + 1)
  await view.locator('#lf-summary-currency').fill('EUR')
  const lateDetail = page.waitForResponse(r => /\/financial-summary\/detail\?/.test(r.url()))
  releaseDetail()
  await settleResponse(await lateDetail)
  await expect(metrics).toHaveCount(0)
  await expect(rows).toHaveCount(0)
  await page.unroute(/\/financial-summary\/detail\?/)
  await view.locator('#lf-summary-currency').fill('')
  await apply.click()
  await expect(metrics).toContainText('50,52')

  // ---- Viewer: the view and drill-down are readable; the export is denied with no download. ----
  await send('POST', lb + '/members', { uid: 'lfmaintestB', role: 'viewer' }, 200)
  const context = await browser.newContext({ baseURL: origin })
  try {
    const viewer = await context.newPage()
    let downloads = 0
    viewer.on('download', () => { downloads++ })
    await viewer.goto('/index.php/login')
    await viewer.locator('#user').fill('lfmaintestB')
    await viewer.locator('#password').fill(labIdentity().password)
    await viewer.locator('button[type=submit]').first().click()
    await viewer.waitForURL(url => !url.pathname.endsWith('/login'), { timeout: 25_000 })
    await viewer.goto(appUrl + '?spaceId=' + ledger.id + '&forceLanguage=pt_BR')
    await goToView(viewer, 'Relatórios')
    await viewer.getByRole('button', { name: /Resumos de receitas, despesas e impostos/ }).click()
    const readOnly = viewer.getByRole('region', { name: 'Resumos de receitas, despesas e impostos', exact: true })
    await readOnly.locator('#lf-summary-from').fill('2026-01-01')
    await readOnly.locator('#lf-summary-through').fill('2099-12-31')
    await readOnly.getByRole('button', { name: 'Aplicar período', exact: true }).click()
    await expect(readOnly.locator('.lf-report-metrics[data-currency="BRL"]')).toContainText('50,52')
    await expect(readOnly.locator('.lf-table-scroll:not([data-breakdown] *) .lf-data-table tbody tr')).toHaveCount(50)
    const denied = viewer.waitForResponse(r => /\/financial-summary\/export\?/.test(r.url()))
    await readOnly.getByRole('button', { name: 'Exportar CSV', exact: true }).click()
    expect((await denied).status()).toBe(403)
    await expect(readOnly.getByRole('alert')).toBeVisible()
    expect(downloads).toBe(0)
  } finally { await context.close() }

  // ---- Invoice fixture (BRL): discount, VAT, withholding, a bill and a partial settlement. ----
  const space = await send('POST', '/spaces', { name: 'Synthetic summary invoices ' + suffix, kind: 'organization', currency: 'BRL' }, 201)
  const ib = '/spaces/' + space.id
  const invChart = Object.fromEntries((await send('GET', ib + '/accounts', undefined, 200)).accounts.map(a => [a.code, a.id]))
  const contact = await send('POST', ib + '/contacts', { name: 'Synthetic party', kind: 'both' }, 201)
  const baseTax = { code: 'VAT_' + suffix, label: 'Synthetic VAT', country: 'GB', kind: 'vat', rateBps: 2000,
    inclusive: false, validFrom: '2026-01-01', validThrough: '2026-12-31', sourceRef: 'synthetic:summary' }
  const vat = await send('POST', ib + '/tax-rules', baseTax, 201)
  const wht = await send('POST', ib + '/tax-rules', { ...baseTax, code: 'WHT_' + suffix, kind: 'withholding', rateBps: 500 }, 201)
  const doc = (number, kind, issueOn, line) => ({ number: number + '-' + suffix, kind, contactId: contact.id, issueOn,
    dueOn: '2026-12-20', country: 'GB', lines: [line] })
  // gross 10000 - discount 1000 = 9000; VAT 20% = 1800; withholding 5% = 450; total 10350.
  const sale = await send('POST', ib + '/invoices', doc('SALE', 'invoice', '2026-03-10', { description: 'Synthetic sale', quantity: 1,
    unitPriceMinor: 10000, discountMinor: 1000, taxRuleIds: [vat.id, wht.id] }), 201)
  const bill = await send('POST', ib + '/invoices', doc('BILL', 'bill', '2026-03-15', { description: 'Synthetic purchase', quantity: 1,
    unitPriceMinor: 4000, taxRuleId: null }), 201)
  for (const document of [sale, bill]) await send('POST', ib + '/invoices/' + document.id + '/issue', {}, 200)
  const receipt = await send('POST', ib + '/journals', { debitId: invChart['1000'], creditId: invChart['4000'], amountMinor: 2500,
    date: '2026-03-20', memo: 'Synthetic receipt first', externalKey: 'e2e-fsr-' + suffix }, 201)
  await send('POST', ib + '/invoices/' + sale.id + '/allocations', { journalId: receipt.id, bankAccountId: invChart['1000'],
    amountMinor: 2500, operationKey: 'e2e-fs-' + suffix + '-first' }, 201)

  view = await open(space.id)
  await period(view, '2026-03-01', '2026-03-31')
  await choose(view, '#lf-summary-source', 'Faturas e contas a pagar')
  await view.getByRole('button', { name: 'Aplicar período', exact: true }).click()
  await expect(view.locator('.lf-report-metrics[data-currency="BRL"]')).toContainText('90,00')
  await expect(view.locator('.lf-table-scroll:not([data-breakdown] *) .lf-data-table tbody tr')).toHaveCount(1)
  let invoiceLines = await exportCsv(view, 'librefinance-income-2026-03-01-2026-03-31.csv')
  let invoiceHeader = invoiceLines[0].split(',')
  let row = cells(invoiceLines[1])
  expect(row[invoiceHeader.indexOf('amount_minor')]).toBe('9000')
  expect(row[invoiceHeader.indexOf('discount_minor')]).toBe('1000')
  expect(row[invoiceHeader.indexOf('tax_minor')]).toBe('1800')
  expect(row[invoiceHeader.indexOf('withheld_minor')]).toBe('450')
  expect(row[invoiceHeader.indexOf('total_minor')]).toBe('10350')
  expect(invoiceLines.at(-1)).toContain('source=invoices')
  expect(invoiceLines.at(-1)).toContain('equivalence=not_claimed')

  // Cash basis: the partially settled document reports only the exact cash; the unavailable components stay empty.
  await choose(view, '#lf-summary-basis', 'Regime de caixa')
  await view.getByRole('button', { name: 'Aplicar período', exact: true }).click()
  await expect(view.locator('.lf-report-metrics[data-currency="BRL"]')).toContainText('25,00')
  invoiceLines = await exportCsv(view, 'librefinance-income-2026-03-01-2026-03-31.csv')
  invoiceHeader = invoiceLines[0].split(',')
  row = cells(invoiceLines[1])
  expect(row[invoiceHeader.indexOf('evidence')]).toBe('partial_settlement')
  expect(row[invoiceHeader.indexOf('settled_minor')]).toBe('2500')
  expect(row[invoiceHeader.indexOf('amount_minor')]).toBe('')
  expect(row[invoiceHeader.indexOf('tax_minor')]).toBe('')
})

test('audit of inconsistencies shows unsupported evidence, exports CSV and drills down only to readable journals', async ({ page }) => {
  test.setTimeout(120_000)
  await login(page)
  await makeSpace(page, 'personal')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const chart = (await (await page.request.get(api + '/accounts', { headers })).json()).accounts
  const bank = chart.find(a => a.code === '1000')
  const income = chart.find(a => a.code === '4000')
  const suffix = Date.now().toString(36)
  const category = await page.request.post(api + '/categories', { headers, data: {
    code: 'AUD' + suffix.toUpperCase(), name: 'Synthetic audit category', kind: 'income', accountId: income.id,
  } })
  expect(category.status()).toBe(201)
  const categoryId = (await category.json()).id
  const posted = await page.request.post(api + '/journals', { headers, data: {
    debitId: bank.id, creditId: income.id, amountMinor: 1000, date: '2026-01-01', memo: 'Synthetic audit journal',
    externalKey: 'e2e-audit-' + suffix, categoryId,
  } })
  expect(posted.status()).toBe(201)
  const journalId = (await posted.json()).id
  // Archiving the category leaves the posted journal with an inactive category link: a deterministic journal finding.
  const archived = await page.request.put(api + '/categories/' + categoryId, { headers, data: {
    name: 'Synthetic audit category', color: '#64748B', active: false,
  } })
  expect(archived.status()).toBe(200)
  await goToView(page, 'Relatórios')
  await page.getByRole('button', { name: /Auditoria de inconsistências/ }).click()
  const view = page.getByRole('region', { name: 'Auditoria de inconsistências', exact: true })
  await view.getByRole('button', { name: 'Executar auditoria' }).click()
  const checks = view.locator('[data-audit-checks] tbody tr')
  await expect(checks).toHaveCount(9)
  // Unsupported evidence is never shown as a clean result.
  for (const check of ['fiscal_tax_postings', 'bank_statement_balance', 'member_capital', 'annual_reserve']) {
    await expect(view.locator('[data-check="' + check + '"]')).toHaveAttribute('data-status', 'unsupported')
    await expect(view.locator('[data-check="' + check + '"]')).toContainText('Não verificado aqui')
  }
  const download = page.waitForEvent('download')
  await view.getByRole('button', { name: 'Exportar CSV', exact: true }).click()
  const file = await download
  expect(file.suggestedFilename()).toBe('librefinance-audit-inconsistencies.csv')
  const csv = await readFile(await file.path(), 'utf8')
  const lines = csv.trimEnd().split('\r\n')
  expect(lines[0]).toBe('kind,check,status,reason,code,severity,entityType,entityId,amounts,relatedRecords,fingerprint')
  expect(lines.filter(line => line.startsWith('check,'))).toHaveLength(9)
  expect(lines.some(line => line.startsWith('check,member_capital,unsupported,no_member_capital_source'))).toBe(true)
  // Drill-down goes through the permission-checked ledger journal route.
  const finding = view.locator('[data-audit-findings] tr[data-code="journal_category_inactive"]')
  await expect(finding).toHaveCount(1)
  await finding.getByRole('button', { name: 'Abrir lançamento' }).click()
  const detail = view.locator('[data-audit-journal]')
  await expect(detail).toBeVisible()
  await expect(detail).toContainText('Synthetic audit journal')
  await expect(detail).toContainText('#' + journalId)
  // 1000 minor units of a two-decimal currency are shown as 10.00, never as 1000.
  await expect(detail).toContainText(/10[.,]00/)
})
