// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { cpSync, existsSync, mkdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { createHash } from 'node:crypto'
import { spawnSync } from 'node:child_process'
import { dirname, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { login, makeSpace } from './helpers.mjs'

test('native language selection localizes shell without changing workspace or route identities', async ({ page }) => {
  await login(page)
  const name = await makeSpace(page)
  const id = new URL(page.url()).searchParams.get('spaceId')
  expect(id).toMatch(/^\d+$/)
  const route = '/index.php/apps/librefinance/?spaceId=' + id
  await page.goto(route + '&view=dashboard&forceLanguage=pt_BR')
  const pt = page.getByRole('navigation', { name: 'Navegação do LibreFinance' })
  await expect(pt).toBeVisible()
  await expect(pt.getByRole('link', { name: 'Visão geral', exact: true })).toBeVisible()
  await expect(page.locator('.lf-context-identity')).toContainText(name)

  await page.goto(route + '&view=dashboard&forceLanguage=en')
  const en = page.getByRole('navigation', { name: 'LibreFinance navigation' })
  await expect(en).toBeVisible()
  await expect(en.getByRole('link', { name: 'Overview', exact: true })).toBeVisible()
  await expect(page.locator('.lf-context-identity')).toContainText(name)
  const search = en.getByRole('searchbox', { name: 'Search the menu' })
  await search.fill('Accounts and banks')
  await expect(en.getByRole('link', { name: 'Accounts and banks', exact: true })).toBeVisible()
  await search.press('Enter')
  await expect.poll(() => new URL(page.url()).searchParams.get('view')).toBe('bankAccounts')
  await expect.poll(() => new URL(page.url()).searchParams.get('spaceId')).toBe(id)
  await expect(page.locator('.lf-context-identity')).toContainText(name)
  await page.goto(route + '&view=bankAccounts&forceLanguage=pt_BR')
  await expect(page.getByRole('navigation', { name: 'Navegação do LibreFinance' })).toBeVisible()
  await expect(page.locator('.lf-context-identity')).toContainText(name)

  // The same authorized report and exact financial result must survive the
  // language change, including the regenerated export action label.
  const api = '/index.php/apps/librefinance/api/spaces/' + id
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const chartResponse = await page.request.get(api + '/accounts', { headers })
  expect(chartResponse.status()).toBe(200)
  const chart = (await chartResponse.json()).accounts
  const year = (await page.evaluate(() => new Date().toLocaleDateString('sv-SE'))).slice(0, 4)
  const entry = await page.request.post(api + '/journals', { headers, data: {
    debitId: chart.find(row => row.code === '1000').id,
    creditId: chart.find(row => row.code === '4000').id,
    amountMinor: 12345, date: year + '-01-01',
    memo: 'Synthetic locale invariant', externalKey: 'locale-report-' + id,
  } })
  expect(entry.status()).toBe(201)
  const reportPath = '/api/spaces/' + id + '/cash-flow'
  async function localizedCashFlow(language, label, exportLabel) {
    await page.goto(route + '&view=reports&forceLanguage=' + language)
    const response = page.waitForResponse(r =>
      r.request().method() === 'GET' && new URL(r.url()).pathname.endsWith(reportPath))
    await page.getByRole('button', { name: new RegExp(label) }).click()
    const actual = await response
    expect(actual.status()).toBe(200)
    await expect(page.getByRole('button', { name: exportLabel, exact: true })).toBeVisible()
    await expect(page.locator('.lf-context-identity')).toContainText(name)
    expect(new URL(page.url()).searchParams.get('spaceId')).toBe(id)
    return actual.json()
  }
  const portuguese = await localizedCashFlow('pt_BR', 'Fluxo de caixa realizado', 'Exportar CSV')
  const english = await localizedCashFlow('en', 'Actual cash flow', 'Export CSV')
  expect(portuguese).toMatchObject({ currency: 'BRL', openingMinor: 0, netMinor: 12345, closingMinor: 12345 })
  expect(english).toEqual(portuguese)
})


test('environment and invitation panels localize accessible actions without changing identifiers', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'personal')
  const id = new URL(page.url()).searchParams.get('spaceId')
  const environment = { id: 'locale-environment', name: 'Projeto Sintético', state: 'enabled_pending_admin', canManage: true }
  const invitation = { id: 93, spaceId: 90021, recipientUid: 'lfmaintestA',
    role: 'auditor', status: 'invited', revision: 4, expiresAt: Math.floor(Date.now() / 1000) + 3600 }
  await page.route('**/apps/librefinance/api/saas/v1/environments', route =>
    route.fulfill({ status: 200, json: { environments: [environment], nextCursor: null } }))
  let accepted = false
  await page.route('**/apps/librefinance/api/saas/v1/invitations**', route =>
    route.fulfill({ status: 200, json: { invitations: [accepted
      ? { ...invitation, status: 'accepted', revision: 5 } : invitation], nextAfterId: null } }))
  await page.route('**/apps/librefinance/api/saas/v1/workspaces/90021/invitations/93/accept', route => {
    expect(route.request().method()).toBe('POST')
    expect(route.request().postDataJSON()).toEqual({ expectedRevision: 4 })
    accepted = true
    return route.fulfill({ status: 200, json: { ...invitation, status: 'accepted', revision: 5 } })
  })
  const url = '/index.php/apps/librefinance/?spaceId=' + id + '&view=spaces&forceLanguage='
  await page.goto(url + 'pt_BR')
  await expect(page.getByRole('region', { name: 'Ambientes LibreFinance' })).toContainText(environment.name)
  await expect(page.getByRole('button', { name: 'Ativar ambiente Projeto Sintético' })).toBeVisible()
  const pt = page.getByRole('region', { name: 'Convites financeiros recebidos' })
  await expect(pt).toContainText('Gestão 90021')
  await expect(pt.getByRole('button', { name: 'Aceitar convite da gestão 90021' })).toBeVisible()
  await page.goto(url + 'en')
  await expect(page.getByRole('region', { name: 'LibreFinance environments' })).toContainText(environment.name)
  await expect(page.getByRole('button', { name: 'Activate environment Projeto Sintético' })).toBeVisible()
  const en = page.getByRole('region', { name: 'Received financial invitations' })
  await expect(en).toContainText('Workspace 90021')
  await expect(en).toContainText('Awaiting acceptance')
  await en.getByRole('button', { name: 'Accept invitation for workspace 90021' }).click()
  await expect(en).toContainText('Accepted')
  expect(accepted).toBe(true)
  await page.goto(url + 'pt_BR')
  await expect(page.getByRole('region', { name: 'Convites financeiros recebidos' })).toContainText('Aceito')
})


test('account and category screens localize real records and native actions', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'personal')
  const id = new URL(page.url()).searchParams.get('spaceId')
  const url = '/index.php/apps/librefinance/?spaceId=' + id
  await page.goto(url + '&view=accounts&forceLanguage=en')
  const view = page.locator('.lf-view')
  await expect(view.getByRole('heading', { name: 'Chart of accounts' })).toBeVisible()
  const sort = view.getByRole('button', { name: 'Sort loaded records by Account', exact: true })
  await expect(sort).toBeVisible()
  await sort.focus()
  await page.keyboard.press('Enter')
  const accountColumn = view.getByRole('columnheader', { name: /Account/ }).first()
  await expect(accountColumn).toHaveAttribute('aria-sort', 'other')
  await expect(accountColumn.getByTestId('account-tree-sort-state')).toHaveText('Sorted ascending within each group')
  await view.getByRole('button', { name: 'Create account', exact: true }).click()
  const dialog = page.getByRole('dialog', { name: 'Create financial account' })
  await dialog.getByRole('textbox', { name: 'Account name' }).fill('Conta sintética locale')
  await dialog.getByRole('textbox', { name: 'Accounting code' }).fill('LOCALE-ACCOUNT')
  await dialog.getByRole('button', { name: 'Save account' }).click()
  await expect(view.getByRole('row', { name: /LOCALE-ACCOUNT/ })).toContainText('Conta sintética locale')
  // Searching flattens the hierarchy, so the same column now has a total order.
  const search = view.locator('.lf-search-field input[type="search"]')
  await search.fill('LOCALE-ACCOUNT')
  await expect(accountColumn).toHaveAttribute('aria-sort', 'ascending')
  await expect(accountColumn.getByTestId('account-tree-sort-state')).toHaveCount(0)
  await sort.click()
  await expect(accountColumn).toHaveAttribute('aria-sort', 'descending')
  await expect(view.getByRole('row', { name: /LOCALE-ACCOUNT/ })).toBeVisible()
  await search.clear()
  await page.goto(url + '&view=accounts&forceLanguage=pt_BR')
  await expect(view.getByRole('heading', { name: 'Plano de contas' })).toBeVisible()
  const row = view.getByRole('row', { name: /LOCALE-ACCOUNT/ })
  await expect(row).toContainText('Conta sintética locale')
  await expect(row).toContainText('Ativo')
  await expect(row.getByRole('button', { name: 'Editar Conta sintética locale' })).toBeVisible()
  await page.goto(url + '&view=categories&forceLanguage=en')
  await expect(view.getByRole('heading', { name: 'Categories' })).toBeVisible()
  await view.getByRole('button', { name: 'New category' }).click()
  const category = page.getByRole('dialog', { name: 'Register category' })
  await category.getByRole('textbox', { name: 'Code', exact: true }).fill('LOCALE-CAT')
  await category.getByRole('textbox', { name: 'Category name' }).fill('Categoria sintética locale')
  await category.getByRole('button', { name: 'Save category' }).click()
  await expect(view.getByRole('row', { name: /LOCALE-CAT/ })).toContainText('Categoria sintética locale')
  await page.goto(url + '&view=categories&forceLanguage=pt_BR')
  await expect(view.getByRole('heading', { name: 'Categorias' })).toBeVisible()
  await expect(view.getByRole('row', { name: /LOCALE-CAT/ })).toContainText('Categoria sintética locale')
})


test('contact and item catalogs preserve real records and unit prices across languages', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'personal')
  const id = new URL(page.url()).searchParams.get('spaceId')
  const url = '/index.php/apps/librefinance/?spaceId=' + id
  await page.goto(url + '&view=contacts&forceLanguage=en')
  const view = page.locator('.lf-view')
  await expect(view.getByRole('heading', { name: 'People and businesses' })).toBeVisible()
  await expect(view.getByRole('button', { name: 'Customize contact fields' })).toBeVisible()
  await view.getByRole('button', { name: 'New contact' }).click()
  const contact = page.getByRole('dialog', { name: 'New contact' })
  await contact.getByRole('textbox', { name: 'Name', exact: true }).fill('Contato sintético locale')
  await contact.getByRole('button', { name: 'Save record' }).click()
  await expect(view.getByRole('row', { name: /Contato sintético locale/ })).toContainText('People I receive money from')
  await page.goto(url + '&view=contacts&forceLanguage=pt_BR')
  await expect(view.getByRole('heading', { name: 'Pessoas e estabelecimentos' })).toBeVisible()
  const row = view.getByRole('row', { name: /Contato sintético locale/ })
  await expect(row).toContainText('De quem recebo')
  await expect(row.getByRole('button', { name: 'Editar Contato sintético locale' })).toBeVisible()

  await page.goto(url + '&view=items&forceLanguage=en')
  await expect(view.getByRole('heading', { name: 'Products and services' })).toBeVisible()
  await view.getByRole('button', { name: 'New product or service' }).click()
  const item = page.getByRole('dialog', { name: 'New product or service' })
  await item.getByRole('textbox', { name: 'Name', exact: true }).fill('Serviço sintético locale')
  await item.getByRole('textbox', { name: 'Code/SKU' }).fill('LOCALE-SKU')
  await item.getByRole('textbox', { name: 'Unit price' }).fill('1234.56')
  const saved = page.waitForResponse(response => response.url().includes('/api/spaces/' + id + '/items')
    && response.request().method() === 'POST' && response.ok())
  await item.getByRole('button', { name: 'Save record' }).click()
  expect((await saved).request().postDataJSON().unitPriceMinor).toBe(123456)
  const itemRow = view.getByRole('row', { name: /LOCALE-SKU/ })
  await expect(itemRow).toContainText('Serviço sintético locale')
  const price = await itemRow.locator('.lf-numeric').innerText()
  await page.goto(url + '&view=items&forceLanguage=pt_BR')
  await expect(view.getByRole('heading', { name: 'Produtos e serviços' })).toBeVisible()
  await expect(itemRow).toContainText('Serviço sintético locale')
  await expect(itemRow.locator('.lf-numeric')).toHaveText(price)
})


test('report templates retain saved filter, columns, name and amounts across languages', async ({ page }) => {
  await login(page)
  await makeSpace(page)
  const id = new URL(page.url()).searchParams.get('spaceId')
  const url = '/index.php/apps/librefinance/?spaceId=' + id + '&view=reports&forceLanguage='
  await page.goto(url + 'en')
  await expect(page.getByRole('heading', { name: 'Reports', exact: true })).toBeVisible()
  await expect(page.getByRole('region', { name: 'Report catalog' })).toBeVisible()
  await page.getByRole('button', { name: 'New report', exact: true }).click()
  const editor = page.getByRole('dialog', { name: 'New report' })
  await editor.getByRole('textbox', { name: 'Report name' }).fill('Ativos sintéticos locale')
  await editor.locator('#lf-saved-report-kind').click()
  await page.getByRole('option', { name: /^Trial b\s*alance$/ }).click()
  await editor.getByText('Accounting code', { exact: true }).click()
  await editor.getByText('Account nature', { exact: true }).click()
  await editor.locator('#lf-saved-report-account-class').click()
  await page.getByRole('option', { name: /^As\s*set$/ }).click()
  const saved = page.waitForResponse(response =>
    response.url().includes('/api/spaces/' + id + '/saved-reports')
    && response.request().method() === 'POST' && response.ok())
  await editor.getByRole('button', { name: 'Save report' }).click()
  const payload = (await saved).request().postDataJSON()
  expect(payload.kind).toBe('trial_balance')
  expect(payload.accountClass).toBe('asset')
  expect(payload.columns).toEqual(['name', 'balanceMinor'])
  expect(payload.through).toMatch(/^\d{4}-\d{2}-\d{2}$/)
  await expect(page.getByRole('heading', { name: 'Ativos sintéticos locale' })).toBeVisible()
  const table = page.locator('.lf-report-preview .lf-data-table')
  await expect(table.locator('thead th')).toHaveText(['Account name', 'Ledger balance'])
  const balances = await table.locator('tbody .lf-numeric').allTextContents()
  expect(balances.length).toBeGreaterThan(0)
  await page.goto(url + 'pt_BR')
  await expect(page.getByRole('heading', { name: 'Relatórios', exact: true })).toBeVisible()
  await page.getByRole('button', { name: /Ativos sintéticos locale/ }).click()
  await expect(table.locator('thead th')).toHaveText(['Nome da conta', 'Saldo contábil'])
  await expect(table.locator('tbody .lf-numeric')).toHaveText(balances)
  await expect(page.getByText('Filtrado por natureza: Ativo.')).toBeVisible()
})


test('journal localization preserves posted amount, calendar date and user text', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'personal')
  const id = new URL(page.url()).searchParams.get('spaceId')
  const url = '/index.php/apps/librefinance/?spaceId=' + id + '&view=transactions&forceLanguage='
  await page.goto(url + 'en')
  const view = page.locator('.lf-view')
  await expect(view.getByRole('heading', { name: 'Inflows and outflows', exact: true })).toBeVisible()
  await view.getByRole('button', { name: 'Record inflow or outflow', exact: true }).click()
  const dialog = page.getByRole('dialog', { name: 'Record inflow or outflow' })
  await expect(dialog.getByRole('button', { name: /Expense Money went out/ })).toHaveAttribute('aria-pressed', 'true')
  await dialog.getByRole('textbox', { name: 'Amount', exact: true }).fill('123.45')
  const memo = 'Despesa sintética locale'
  await dialog.getByRole('textbox', { name: 'Short description' }).fill(memo)
  const notes = dialog.getByRole('textbox', { name: 'Markdown notes' })
  const selected = 'Contrato sintético 123'
  await notes.fill(selected)
  await notes.press('Control+a')
  for (let step = 0; step < 3; step++) await page.keyboard.press('Shift+Tab')
  await expect(dialog.getByRole('button', { name: '**Bold**', exact: true })).toBeFocused()
  await page.keyboard.press('Enter')
  const boldNotes = `**${selected}**`
  await expect(notes).toHaveValue(boldNotes)
  await expect(notes).toBeFocused()
  await expect(notes).toHaveJSProperty('selectionStart', 2)
  await expect(notes).toHaveJSProperty('selectionEnd', 2 + selected.length)
  await notes.press('Control+End')
  await page.keyboard.press('Shift+Tab')
  await page.keyboard.press('Shift+Tab')
  await expect(dialog.getByRole('button', { name: '*Italic*', exact: true })).toBeFocused()
  await page.keyboard.press('Space')
  await expect(notes).toBeFocused()
  await page.keyboard.type('reviewed')
  const expectedNotes = `${boldNotes}_reviewed_`
  await expect(notes).toHaveValue(expectedNotes)
  await expect(dialog.getByText(/Outflow of.*Classification:/)).toBeVisible()
  const saved = page.waitForResponse(response => response.url().includes('/api/spaces/' + id + '/journals')
    && response.request().method() === 'POST' && response.ok())
  await dialog.getByRole('button', { name: 'Post transaction', exact: true }).click()
  const payload = (await saved).request().postDataJSON()
  expect(payload.amountMinor).toBe(12345)
  expect(payload.memo).toBe(memo)
  expect(payload.notesMarkdown).toBe(expectedNotes)
  expect(payload.date).toMatch(/^\d{4}-\d{2}-\d{2}$/)
  const row = view.getByRole('row', { name: new RegExp(memo) })
  await expect(row).toContainText('Markdown notes attached')
  await expect(row.locator('time')).toHaveAttribute('datetime', payload.date)
  const presented = await row.locator('time').innerText()
  const amount = await row.locator('.lf-numeric').innerText()
  await page.goto(url + 'pt_BR')
  await expect(view.getByRole('heading', { name: 'Entradas e saídas', exact: true })).toBeVisible()
  await expect(row).toContainText('Notas em Markdown anexadas')
  await expect(row.locator('time')).toHaveAttribute('datetime', payload.date)
  await expect(row.locator('time')).toHaveText(presented)
  await expect(row.locator('.lf-numeric')).toHaveText(amount)
  const filter = view.getByRole('searchbox', { name: 'Filtrar lançamentos carregados' })
  await filter.fill(presented)
  await expect(row).toBeVisible()
  await filter.fill(payload.date)
  await expect(row).toBeVisible()
})


test('financial assistant localizes consent while previews remain read-only', async ({ page }) => {
  await login(page)
  await makeSpace(page)
  const id = new URL(page.url()).searchParams.get('spaceId')
  const url = '/index.php/apps/librefinance/?spaceId=' + id + '&view=ai&forceLanguage='
  let submissions = 0
  await page.route('**/api/spaces/*/ai/analyze', async route => {
    submissions++
    // A regression must fail safely: never reach a provider during this test.
    await route.abort()
  })
  await page.goto(url + 'en')
  await expect(page.getByRole('heading', { name: 'Financial assistant' })).toBeVisible()
  await expect(page.getByText('No amounts will be sent without your confirmation.', { exact: false })).toBeVisible()
  const enPreview = page.waitForResponse(response => response.url().includes('/api/spaces/' + id + '/ai/preview?')
    && response.request().method() === 'GET' && response.ok())
  await page.getByRole('button', { name: 'Preview amounts', exact: true }).click()
  const en = await (await enPreview).json()
  await expect(page.getByRole('heading', { name: 'Information that would be shared' })).toBeVisible()
  await expect(page.getByRole('checkbox', { name: 'I authorize sending only these totals to the configured provider.' })).not.toBeChecked()
  await expect(page.getByRole('button', { name: 'Request analysis', exact: true })).toBeDisabled()
  await page.goto(url + 'pt_BR')
  await expect(page.getByRole('heading', { name: 'Assistente financeiro' })).toBeVisible()
  const ptPreview = page.waitForResponse(response => response.url().includes('/api/spaces/' + id + '/ai/preview?')
    && response.request().method() === 'GET' && response.ok())
  await page.getByRole('button', { name: 'Pré-visualizar valores', exact: true }).click()
  const pt = await (await ptPreview).json()
  for (const field of ['periodStart', 'periodEnd', 'currency', 'revenueMinor', 'expenseMinor', 'resultMinor']) {
    expect(pt[field], field).toEqual(en[field])
  }
  await expect(page.getByRole('heading', { name: 'Informações que seriam compartilhadas' })).toBeVisible()
  await expect(page.getByRole('checkbox', { name: 'Autorizo o envio somente destes totais ao provedor configurado.' })).not.toBeChecked()
  await expect(page.getByRole('button', { name: 'Solicitar análise', exact: true })).toBeDisabled()
  expect(submissions).toBe(0)
})


test('dashboard localization preserves persisted widget layout and financial amounts', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'personal')
  const id = new URL(page.url()).searchParams.get('spaceId')
  const url = '/index.php/apps/librefinance/?spaceId=' + id + '&view=dashboard&forceLanguage='
  await page.goto(url + 'en')
  await expect(page.getByRole('heading', { name: 'Overview', exact: true })).toBeVisible()
  await expect(page.getByText('Your household workspace is ready', { exact: true })).toBeVisible()
  const amounts = page.locator('.lf-kpi-amount')
  await expect(amounts).toHaveCount(4)
  await expect(amounts.first()).not.toHaveText('—')
  const initialAmounts = await amounts.allTextContents()
  await page.getByRole('button', { name: 'Customize dashboard', exact: true }).click()
  const slots = page.locator('.lf-widget-slot')
  await expect(slots.first()).toContainText('Financial summary')
  const move = page.getByRole('button', { name: 'Move Financial summary down', exact: true })
  await move.focus()
  await page.keyboard.press('Enter')
  await expect(slots.first()).toContainText('Cash movement')
  await slots.first().getByRole('button', { name: 'Double width', exact: true }).click()
  const saved = page.waitForResponse(response =>
    response.url().includes('/api/spaces/' + id + '/dashboard-layout')
    && response.request().method() === 'PUT' && response.ok())
  await page.getByRole('button', { name: 'Finish editing', exact: true }).click()
  const payload = (await saved).request().postDataJSON()
  expect(payload.widgets.slice(0, 2)).toEqual([
    { id: 'cashflow', width: 2, visible: true },
    { id: 'summary', width: 2, visible: true },
  ])
  await expect(slots.first()).toContainText('Cash movement')
  await page.goto(url + 'pt_BR')
  await expect(page.getByRole('heading', { name: 'Visão geral', exact: true })).toBeVisible()
  await expect(slots.first()).toContainText('Movimento do caixa')
  await expect(slots.first()).toHaveClass(/lf-widget-slot--wide/)
  await expect(slots.nth(1)).toContainText('Saldo de caixa')
  await expect(amounts).toHaveText(initialAmounts)
})


test('movement register localizes forms, filters and statement review without changing stored movements', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'personal')
  const id = new URL(page.url()).searchParams.get('spaceId')
  const url = '/index.php/apps/librefinance/?spaceId=' + id + '&view=finance&forceLanguage='
  await page.goto(url + 'en')
  const view = page.locator('.lf-activity-view')
  await expect(view.getByRole('heading', { name: 'Financial movements', exact: true })).toBeVisible()
  await view.getByRole('button', { name: 'Record', exact: true }).click()
  const dialog = page.getByRole('dialog', { name: 'Record movement' })
  await dialog.getByRole('button', { name: /Already happened/ }).click()
  await dialog.getByRole('textbox', { name: 'Description' }).fill('Energia sintética locale')
  await dialog.getByRole('textbox', { name: 'Amount' }).fill('23.50')
  const posted = page.waitForRequest(request => request.method() === 'POST' && /\/journals$/.test(request.url()))
  await dialog.getByRole('button', { name: 'Save', exact: true }).click()
  const payload = (await posted).postDataJSON()
  expect(payload.amountMinor).toBe(2350)
  expect(payload.date).toMatch(/^\d{4}-\d{2}-\d{2}$/)
  expect(payload.memo).toBe('Energia sintética locale')
  const row = view.getByRole('row', { name: /Energia sintética locale/ })
  await expect(row).toContainText('Posted movement')
  await expect(row.locator('time')).toHaveAttribute('datetime', payload.date)
  const amount = await row.locator('.lf-numeric').innerText()
  await expect(view.getByRole('columnheader', { name: 'Date', exact: true })).toBeVisible()
  await view.locator('#lf-activity-status').click()
  await page.getByRole('group', { name: 'Filter financial status' }).getByRole('button', { name: 'Planned movements' }).click()
  await expect(row).toHaveCount(0)
  await view.getByRole('button', { name: 'Clear filters' }).click()
  await expect(row).toHaveCount(1)
  await view.getByRole('button', { name: 'Import statement', exact: true }).click()
  await page.getByRole('menu', { name: 'Import statement' }).getByRole('menuitem', { name: 'CSV file' }).click()
  const importing = page.getByRole('dialog', { name: 'Import CSV statement' })
  await expect(importing).toContainText('id,date,amount,description')
  await expect(importing.getByRole('button', { name: 'Preview statement', exact: true })).toBeDisabled()
  await expect(importing.getByRole('button', { name: 'Confirm import', exact: true })).toHaveCount(0)
  await importing.getByRole('button', { name: 'Cancel', exact: true }).click()
  await page.goto(url + 'pt_BR')
  await expect(view.getByRole('heading', { name: 'Movimentações', exact: true })).toBeVisible()
  await expect(row).toContainText('Realizada')
  await expect(row.locator('time')).toHaveAttribute('datetime', payload.date)
  await expect(row.locator('.lf-numeric')).toHaveText(amount)
  await expect(row).toHaveCount(1)
})


test('purchase payment stays payable after language change and reopening the invoice', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'organization')
  const id = new URL(page.url()).searchParams.get('spaceId')
  const url = '/index.php/apps/librefinance/?spaceId=' + id
  await page.goto(url + '&view=contacts&forceLanguage=pt_BR')
  const contacts = page.locator('.lf-view')
  await contacts.getByRole('button', { name: 'Novo contato' }).click()
  const contact = page.getByRole('dialog', { name: 'Novo contato' })
  await contact.getByRole('textbox', { name: 'Nome', exact: true }).fill('Fornecedor sintético locale')
  await contact.getByRole('button', { name: 'Salvar cadastro' }).click()
  await expect(contact).toHaveCount(0)

  await page.goto(url + '&view=documents&forceLanguage=en')
  await page.getByRole('heading', { name: 'Invoices', exact: true }).waitFor()
  await page.getByRole('button', { name: 'New invoice', exact: true }).click()
  const create = page.getByRole('dialog', { name: 'New invoice' })
  await create.getByRole('button', { name: /Purchase I will pay a supplier/ }).click()
  const number = 'LOCALE-PURCHASE-' + Date.now().toString(36).toUpperCase()
  await create.getByRole('textbox', { name: 'Number', exact: true }).fill(number)
  await create.getByRole('textbox', { name: 'Country (ISO 2, required)' }).fill('BR')
  await create.locator('#lf-invoice-contact').click()
  await page.getByRole('option').filter({ hasText: 'Fornecedor sintético locale' }).first().click()
  await create.getByRole('textbox', { name: 'Line 1 description' }).fill('Compra sintética locale')
  await create.getByRole('textbox', { name: 'Unit price' }).fill('125.75')
  const created = page.waitForRequest(request => request.method() === 'POST' && /\/invoices$/.test(request.url()))
  await create.getByRole('button', { name: 'Save draft', exact: true }).click()
  const draft = (await created).postDataJSON()
  expect(draft.kind).toBe('bill')
  expect(draft.lines[0].unitPriceMinor).toBe(12575)
  expect(draft.lines[0].description).toBe('Compra sintética locale')
  const row = page.getByRole('row', { name: new RegExp(number) })
  await expect(row).toContainText('Draft')
  await row.getByRole('button', { name: 'Details' }).click()
  const detail = page.getByRole('dialog', { name: 'Invoice details' })
  await detail.getByRole('button', { name: 'Confirm purchase' }).click()
  await expect(detail.getByRole('button', { name: 'Record payment', exact: true })).toBeVisible()
  // Reload resets the new-document choice to sale. The persisted bill's
  // payment direction must not depend on this unrelated creation state.
  await page.goto(url + '&view=documents&forceLanguage=pt_BR')
  await expect(row).toContainText('Compra confirmada')
  await row.getByRole('button', { name: 'Detalhes' }).click()
  const ptDetail = page.getByRole('dialog', { name: 'Detalhes da fatura' })
  await ptDetail.getByRole('button', { name: 'Registrar pagamento', exact: true }).click()
  const payment = page.getByRole('dialog', { name: 'Registrar pagamento' })
  await expect(payment).toBeVisible()
  await expect(payment.locator('#lf-existing-journal')).toHaveCount(0)
  await payment.getByRole('textbox', { name: 'Valor recebido ou pago' }).fill('25,75')
  const paid = page.waitForRequest(request => request.method() === 'POST' && /\/invoices\/\d+\/cash-payments$/.test(request.url()))
  await payment.getByRole('button', { name: 'Registrar sem duplicar' }).click()
  const payload = (await paid).postDataJSON()
  expect(payload.amountMinor).toBe(2575)
  expect(payload.paidOn).toMatch(/^\d{4}-\d{2}-\d{2}$/)
  await expect(row).toContainText('Pagamento parcial')
  await page.goto(url + '&view=documents&forceLanguage=en')
  await expect(row).toContainText('Partial payment')
  const cells = row.getByRole('cell')
  await expect(cells.nth(4)).toHaveText(/125[,.]75/)
  await expect(cells.nth(5)).toHaveText(/25[,.]75/)
})


test('migration previews preserve source identifiers, counts and explicit consent across languages', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'organization')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const url = '/index.php/apps/librefinance/?spaceId=' + spaceId + '&view=data&forceLanguage='
  const company = 'locale-migration-' + Date.now().toString(36)
  const fixture = {
    format: 'librefinance.normalized.v1',
    source: { system: 'generic', companyId: company },
    company: { sourceId: company, legalName: 'Organização sintética', country: 'BR',
      taxId: null, tradeName: null, municipalRegistration: null, stateRegistration: null },
    contacts: [], categories: [],
    accounts: [{
      sourceId: 'bank-locale-1', code: 'BANK_LOCALE', name: 'Banco sintético',
      kind: 'bank', currency: 'BRL', openingBalanceMinor: 12345,
      currentBalanceMinor: 23456, balanceAsOf: '2026-11-20',
      bankName: 'Banco sintético', number: null, enabled: true,
    }],
  }
  const preview = async (lang, input, button) => {
    await page.goto(url + lang)
    await page.getByRole('textbox', { name: input }).fill(JSON.stringify(fixture))
    const reply = page.waitForResponse(response => response.url().includes('/api/spaces/' + spaceId + '/preview')
      && response.request().method() === 'POST' && response.ok())
    await page.getByRole('button', { name: button, exact: true }).click()
    return (await reply).json()
  }
  const en = await preview('en', 'Or paste the normalized JSON', 'Validate and preview')
  await expect(page.getByRole('heading', { name: 'Preview result' })).toBeVisible()
  await expect(page.getByText('Ready to confirm', { exact: true })).toBeVisible()
  const row = page.getByRole('row', { name: /bank-locale-1/ })
  await expect(row.locator('[data-status]')).toHaveAttribute('data-status', 'new')
  await expect(row).toContainText('New record')
  await expect(page.getByRole('checkbox')).not.toBeChecked()
  await expect(page.getByRole('button', { name: 'Import validated batch' })).toBeDisabled()
  const pt = await preview('pt_BR', 'Ou cole o JSON normalizado', 'Validar e pré-visualizar')
  await expect(page.getByRole('heading', { name: 'Resultado da prévia' })).toBeVisible()
  await expect(row).toContainText('Novo')
  expect(pt.source).toEqual(en.source)
  expect(pt.counts).toEqual(en.counts)
  expect(pt.records).toEqual(en.records)
  await expect(page.getByRole('checkbox')).not.toBeChecked()
  await expect(page.getByRole('button', { name: 'Importar lote validado' })).toBeDisabled()
  await page.getByText('Confirmo a empresa de destino e autorizo somente os registros', { exact: false }).click()
  const apply = page.waitForResponse(response => response.url().includes('/api/spaces/' + spaceId + '/import')
    && response.request().method() === 'POST' && response.ok())
  await page.getByRole('button', { name: 'Importar lote validado' }).click()
  const applied = await (await apply).json()
  expect(applied.created).toBe(2)
  await expect(page.getByRole('heading', { name: 'Importação concluída' })).toBeVisible()
  const repeated = await preview('en', 'Or paste the normalized JSON', 'Validate and preview')
  expect(repeated.counts.new).toBe(0)
  expect(repeated.counts.unchanged).toBe(2)
  await expect(row.locator('[data-status]')).toHaveAttribute('data-status', 'unchanged')
  await expect(row).toContainText('Already present')
  await expect(page.getByRole('button', { name: 'Import validated batch' })).toBeDisabled()
})


test('localized settings preserve role codes and payment method identity', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'personal')
  const id = new URL(page.url()).searchParams.get('spaceId')
  const url = '/index.php/apps/librefinance/?spaceId=' + id
  await page.goto(url + '&view=access&forceLanguage=en')
  const view = page.locator('.lf-view')
  await expect(view.getByRole('heading', { name: 'Access and sharing' })).toBeVisible()
  const owner = view.locator('[data-role="owner"]')
  await expect(owner).toHaveText('Owner')
  await page.goto(url + '&view=access&forceLanguage=pt_BR')
  await expect(view.getByRole('heading', { name: 'Acessos e compartilhamento' })).toBeVisible()
  await expect(owner).toHaveText('Proprietário')
  await page.goto(url + '&view=paymentMethods&forceLanguage=en')
  await expect(view.getByRole('heading', { name: 'Payment methods' })).toBeVisible()
  await view.getByRole('button', { name: 'New payment method' }).click()
  const editor = page.getByRole('dialog', { name: 'Create payment method' })
  const methodName = 'Carteira sintética locale'
  await editor.getByRole('textbox', { name: 'Payment method name' }).fill(methodName)
  await editor.locator('#lf-payment-kind').click()
  await page.getByRole('option', { name: /Digital wallet or in\s*termediary/ }).click()
  const created = page.waitForResponse(response =>
    response.url().includes('/payment-methods') && response.request().method() === 'POST')
  await editor.getByRole('button', { name: 'Save payment method' }).click()
  const response = await created
  expect(response.ok()).toBe(true)
  expect(response.request().postDataJSON()).toMatchObject({
    name: methodName, kind: 'digital_wallet', bankAccountId: null,
  })
  const row = view.getByRole('row', { name: new RegExp(methodName) })
  await expect(row).toContainText('Digital wallet or intermediary')
  await page.goto(url + '&view=paymentMethods&forceLanguage=pt_BR')
  await expect(row).toContainText('Carteira digital ou intermediador')
  await expect(row.getByRole('button', { name: 'Ações da forma ' + methodName })).toBeVisible()
  await expect(row).toHaveCount(1)
})

test('field studio, legal identity and workspace labels localize without changing stored identifiers', async ({ page }) => {
  await login(page)
  const name = await makeSpace(page)
  const id = new URL(page.url()).searchParams.get('spaceId')
  const url = '/index.php/apps/librefinance/?spaceId=' + id
  await page.goto(url + '&view=fields&forceLanguage=en')
  await page.getByRole('button', { name: 'New field', exact: true }).click()
  const editor = page.getByRole('dialog', { name: 'New custom field' })
  await editor.getByRole('group', { name: 'Choose field target' })
    .getByRole('button', { name: 'Customers and suppliers', exact: true }).click()
  const label = 'Referência privada locale'
  await editor.getByRole('textbox', { name: 'Field name' }).fill(label)
  await editor.getByText('Technical identifier', { exact: true }).click()
  await editor.getByRole('textbox', { name: 'Integration key' }).fill('locale_reference')
  await editor.getByText('Show on the form', { exact: true }).click()
  await expect(editor.getByRole('checkbox', { name: 'Available in the common API' })).not.toBeChecked()
  const fieldCreated = page.waitForResponse(response =>
    response.url().includes('/custom-fields/contact') && response.request().method() === 'POST')
  await editor.getByRole('button', { name: 'Save field' }).click()
  const fieldResponse = await fieldCreated
  expect(fieldResponse.ok()).toBe(true)
  expect(fieldResponse.request().postDataJSON()).toMatchObject({
    key: 'locale_reference', label, type: 'text', visible: false, apiVisible: false, required: false,
  })
  const field = page.locator('.lf-custom-field-row').filter({ hasText: label })
  await expect(field).toContainText('API restricted to managers')
  await page.goto(url + '&view=fields&forceLanguage=pt_BR')
  await expect(field).toContainText('API restrita a gestores')
  await expect(field).toContainText('Interno')
  await expect(field).toHaveCount(1)

  await page.goto(url + '&view=companies&forceLanguage=en')
  await page.getByRole('button', { name: 'Register company', exact: true }).click()
  const company = page.getByRole('dialog', { name: 'Register company' })
  const legalName = 'Organização Sintética Locale'
  await company.getByRole('textbox', { name: 'Legal entity name' }).fill(legalName)
  await company.locator('#lf-company-country').click()
  await page.getByRole('option').filter({ hasText: /(?:Brazil|Brasil)\s*\(BR\)/ }).click()
  const companyCreated = page.waitForResponse(response =>
    response.url().includes('/companies') && response.request().method() === 'POST')
  await company.getByRole('button', { name: 'Save company' }).click()
  const companyResponse = await companyCreated
  expect(companyResponse.ok()).toBe(true)
  expect(companyResponse.request().postDataJSON()).toMatchObject({ legalName, country: 'BR' })
  const row = page.getByRole('row').filter({ hasText: legalName })
  await expect(row).toContainText('BR')
  await page.goto(url + '&view=companies&forceLanguage=pt_BR')
  await expect(row).toContainText('BR')
  await expect(row).toHaveCount(1)

  await page.goto(url + '&view=spaces&forceLanguage=en')
  await expect(page.getByRole('heading', { name: 'Financial workspaces', exact: true })).toBeVisible()
  await expect(page.getByRole('list', { name: 'Workspaces I own' })).toContainText(name)
  await page.goto(url + '&view=spaces&forceLanguage=pt_BR')
  await expect(page.getByRole('heading', { name: 'Gestões financeiras', exact: true })).toBeVisible()
  await expect(page.locator('.lf-context-identity')).toContainText(name)
  expect(new URL(page.url()).searchParams.get('spaceId')).toBe(id)
})

// ---------------------------------------------------------------------------
// Catalog consistency. These tests run in Node only: no browser and no login.
// They read the versioned PO source, the generated POT template and the two
// generated runtime catalogs, and never modify them.
// ---------------------------------------------------------------------------
const root = fileURLToPath(new URL('../../', import.meta.url))
const read = path => readFileSync(root + path, 'utf8')
const SEP = '\u0004'
const PLURAL_FORMS = 'nplurals=2; plural=(n > 1);'

function unquote(literal) {
  return JSON.parse(literal)
}

/** Parse gettext PO/POT text into entries; the header (empty msgid) is returned apart. */
function parsePo(text) {
  const entries = []
  let header = null
  let current = null
  let field = null
  let flags = ''
  const flush = () => {
    if (!current) return
    if (current.msgid === '' && current.msgctxt === undefined) header = current
    else if (current.msgid !== undefined) entries.push(current)
    current = null
    field = null
  }
  for (const raw of text.split('\n')) {
    const line = raw.trim()
    if (line === '') { flush(); flags = ''; continue }
    if (line.startsWith('#~')) continue
    if (line.startsWith('#')) {
      if (current && current.msgstr.length) { flush(); flags = '' }
      if (line.startsWith('#,')) flags += line
      continue
    }
    if (line.startsWith('"')) {
      if (!current || !field) throw new Error('Unexpected string continuation: ' + line)
      if (field.name === 'msgstr') current.msgstr[field.index] += unquote(line)
      else current[field.name] += unquote(line)
      continue
    }
    const match = /^(msgctxt|msgid_plural|msgid|msgstr)(?:\[(\d+)\])?\s+(".*")$/.exec(line)
    if (!match) throw new Error('Unrecognized PO line: ' + line)
    const [, keyword, index, literal] = match
    if (current && current.msgstr.length && (keyword === 'msgctxt' || keyword === 'msgid')) {
      flush()
      flags = ''
    }
    if (!current) current = { msgstr: [], fuzzy: /\bfuzzy\b/.test(flags) }
    if (keyword === 'msgstr') {
      const position = Number(index || 0)
      current.msgstr[position] = unquote(literal)
      field = { name: 'msgstr', index: position }
    } else {
      current[keyword] = unquote(literal)
      field = { name: keyword }
    }
  }
  flush()
  return { header, entries }
}

const keyOf = entry => (entry.msgctxt === undefined ? '' : entry.msgctxt + SEP) + entry.msgid
const catalogKeyOf = entry => entry.msgid_plural === undefined
  ? entry.msgid : entry.msgid + '_::_' + entry.msgid_plural

function countKeys(entries) {
  const seen = new Map()
  for (const entry of entries) seen.set(keyOf(entry), (seen.get(keyOf(entry)) || 0) + 1)
  return seen
}

function tokens(message) {
  const named = message.match(/\{[A-Za-z_][A-Za-z0-9_]*\}/g) || []
  const printf = message.match(/%(?:\d+\$)?[-+ #0]*\d*(?:\.\d+)?[sdiufFeEgGxXoc]|%n/g) || []
  return [...named, ...printf].sort()
}

function isTranslated(entry) {
  return !entry.fuzzy && entry.msgstr.length > 0 && entry.msgstr.every(form => form !== '')
}

function loadCatalogs() {
  const po = parsePo(read('translationfiles/pt_BR/librefinance.po'))
  const pot = parsePo(read('translationfiles/templates/librefinance.pot'))
  const json = JSON.parse(read('l10n/pt_BR.json'))
  const jsText = read('l10n/pt_BR.js')
  const start = jsText.indexOf('{\n', jsText.indexOf('"librefinance"'))
  const end = jsText.lastIndexOf('\n},')
  const js = {
    translations: JSON.parse(jsText.slice(start, end + 2)),
    pluralForm: unquote(jsText.slice(jsText.indexOf('"nplurals', end), jsText.lastIndexOf('"') + 1)),
  }
  return { po, pot, json, js }
}

/** Collect literal first messages (and plural forms) from t()/n() calls, including multi-line calls. */
function sourceMessages(path) {
  return scanMessages(read(path))
}

function scanMessages(text) {
  const messages = []
  const call = /\b(t|n)\s*\(\s*(?:'librefinance'|"librefinance")\s*,\s*/g
  let match
  const literal = /^(?:'((?:[^'\\\n]|\\.)*)'|"((?:[^"\\\n]|\\.)*)"|`((?:[^`\\$]|\\.)*)`)/
  const readConcat = start => {
    let index = start
    let value = ''
    for (;;) {
      const piece = literal.exec(text.slice(index))
      if (!piece) return null
      const body = piece[1] ?? piece[2] ?? piece[3]
      value += body.replace(/\\(['"`\\])/g, '$1').replace(/\\n/g, '\n')
      index += piece[0].length
      const joiner = /^\s*\+\s*/.exec(text.slice(index))
      if (!joiner) return { value, index }
      index += joiner[0].length
    }
  }
  while ((match = call.exec(text))) {
    const first = readConcat(call.lastIndex)
    if (!first) continue // dynamic message: not statically extractable
    if (match[1] === 't') { messages.push({ msgid: first.value }); continue }
    const comma = /^\s*,\s*/.exec(text.slice(first.index))
    const second = comma ? readConcat(first.index + comma[0].length) : null
    if (second) messages.push({ msgid: first.value, msgid_plural: second.value })
  }
  return messages
}

test('catalog: every POT message has exactly one PO entry and no key is duplicated', () => {
  const { po, pot } = loadCatalogs()
  for (const [name, entries] of [['PO', po.entries], ['POT', pot.entries]]) {
    const duplicates = [...countKeys(entries)].filter(([, count]) => count > 1).map(([key]) => key)
    expect(duplicates, name + ' duplicate msgctxt/msgid keys').toEqual([])
  }
  const poByKey = new Map(po.entries.map(entry => [keyOf(entry), entry]))
  const missing = []
  const pluralMismatch = []
  for (const entry of pot.entries) {
    if (entry.msgid === '') continue
    const counterpart = poByKey.get(keyOf(entry))
    if (!counterpart) { missing.push(keyOf(entry)); continue }
    if (entry.msgid_plural !== counterpart.msgid_plural) pluralMismatch.push(keyOf(entry))
  }
  expect(missing, 'POT messages without a PO entry').toEqual([])
  expect(pluralMismatch, 'msgid_plural differs between POT and PO').toEqual([])
})

test('catalog: named placeholders and printf tokens match in every translated form', () => {
  const { po } = loadCatalogs()
  const problems = []
  for (const entry of po.entries) {
    if (!isTranslated(entry)) continue
    if (entry.msgid_plural !== undefined
      && tokens(entry.msgid_plural).join() !== tokens(entry.msgid).join()) {
      problems.push('source forms differ: ' + entry.msgid)
    }
    entry.msgstr.forEach((form, index) => {
      if (tokens(form).join() !== tokens(entry.msgid).join()) {
        problems.push('form ' + index + ' of "' + entry.msgid + '" has tokens ' + tokens(form).join())
      }
    })
  }
  expect(problems).toEqual([])
})

test('catalog: plural forms follow nplurals=2; plural=(n > 1)', () => {
  const { po, json, js } = loadCatalogs()
  expect(po.header.msgstr[0]).toContain('Plural-Forms: ' + PLURAL_FORMS)
  expect(json.pluralForm).toBe(PLURAL_FORMS)
  expect(js.pluralForm).toBe(PLURAL_FORMS)
  const problems = []
  for (const entry of po.entries) {
    const expected = entry.msgid_plural === undefined ? 1 : 2
    if (entry.msgstr.length !== expected) problems.push(entry.msgid + ' has ' + entry.msgstr.length + ' forms')
    for (let index = 0; index < expected; index++) {
      if (!Object.hasOwn(entry.msgstr, index) || typeof entry.msgstr[index] !== 'string') {
        problems.push(entry.msgid + ' has a missing form ' + index)
      }
    }
    // A partly translated plural entry would silently show source text for one count.
    const filled = entry.msgstr.filter(form => form !== '').length
    if (filled !== 0 && filled !== entry.msgstr.length) problems.push(entry.msgid + ' is partly translated')
  }
  expect(problems).toEqual([])
})

test('catalog: translated PO entries equal the runtime JSON and JS catalogs', () => {
  const { po, json, js } = loadCatalogs()
  const expected = {}
  for (const entry of po.entries) {
    if (!isTranslated(entry)) continue
    expected[catalogKeyOf(entry)] = entry.msgid_plural === undefined ? entry.msgstr[0] : entry.msgstr
  }
  expect(json.translations).toEqual(expected)
  expect(js.translations).toEqual(expected)
})

test('catalog: Export CSV maps to Exportar CSV in PO, POT, JSON and JS catalogs', () => {
  const { po, pot, json, js } = loadCatalogs()
  const find = catalog => catalog.entries.filter(entry => entry.msgid === 'Export CSV')
  expect(find(po)).toHaveLength(1)
  expect(find(po)[0].msgstr).toEqual(['Exportar CSV'])
  expect(find(pot)).toHaveLength(1)
  expect(json.translations['Export CSV']).toBe('Exportar CSV')
  expect(js.translations['Export CSV']).toBe('Exportar CSV')
})

test('catalog: every user-facing message in the report scope is translated', () => {
  const { po } = loadCatalogs()
  const byKey = new Map(po.entries.map(entry => [catalogKeyOf(entry), entry]))
  const scope = ['src/views/ReportsView.vue', 'src/components/GeneralLedgerReport.vue']
  const untranslated = []
  let scanned = 0
  for (const path of scope) {
    for (const message of sourceMessages(path)) {
      scanned++
      const entry = byKey.get(catalogKeyOf(message))
      if (!entry || !isTranslated(entry)) untranslated.push(path + ': ' + message.msgid)
    }
  }
  expect(scanned).toBeGreaterThan(40)
  // The failure message lists every untranslated report string.
  expect(untranslated, 'Untranslated report messages').toEqual([])
})

test('catalog scan accepts both quote styles and whitespace before the parenthesis', () => {
  const forms = [
    "t('librefinance', 'Alpha')",
    't("librefinance", "Alpha")',
    "t ('librefinance', 'Alpha')",
    'n\n("librefinance", \'Alpha\', "Alphas", count)',
    "n ( 'librefinance' , 'Alpha' , 'Alphas' , count )",
  ]
  for (const form of forms) {
    const messages = scanMessages(form)
    expect(messages, form).toHaveLength(1)
    expect(messages[0].msgid, form).toBe('Alpha')
    if (form.startsWith('n')) expect(messages[0].msgid_plural, form).toBe('Alphas')
  }
})

test('catalog scan understands multi-line and plural calls', () => {
  const scanned = sourceMessages('src/components/GeneralLedgerReport.vue').map(message => message.msgid)
  expect(scanned).toContain('Export CSV')
  expect(scanned).toContain('Showing {loaded} of {total} posted rows.')
})

// ---------------------------------------------------------------------------
// Native extraction workflow (opt-in). Runs the documented official
// translationtool.phar pipeline on fresh copies of the tree. Set
// LIBREFINANCE_TRANSLATIONTOOL_PHAR to the phar path to enable it; php,
// msgmerge and msgfmt must be on PATH. See docs/LOCALIZATION.md.
// ---------------------------------------------------------------------------
// A nonempty value is resolved once against the launch directory, because the
// PHP calls run with the copied tree as their working directory.
const PHAR = process.env.LIBREFINANCE_TRANSLATIONTOOL_PHAR
  ? resolve(process.cwd(), process.env.LIBREFINANCE_TRANSLATIONTOOL_PHAR)
  : ''
const GENERATED = [
  'translationfiles/templates/librefinance.pot',
  'translationfiles/pt_BR/librefinance.po',
  'l10n/pt_BR.json',
  'l10n/pt_BR.js',
]
// The header is assembled from parts so that REUSE does not parse these string
// literals as license tags of this test file.
const SPDX_TAG = 'SPDX' + '-License-Identifier:'
const SPDX_HEADER = '# SPDX' + '-FileCopyrightText: 2026 LibreCode Coop and contributors\n'
  + '# ' + SPDX_TAG + ' AGPL-3.0-or-later\n'
const EXCLUDED_TOP = new Set(['.git', 'node_modules', 'vendor', 'test-results', 'playwright-report', 'js'])

const COMMAND_TIMEOUT_MS = 200000

function run(command, args, cwd, label, notes) {
  // The timeout is shorter than the 600000 ms test timeout so a stalled command
  // is killed and reported through result.error instead of blocking the worker.
  const result = spawnSync(command, args, {
    cwd,
    encoding: 'utf8',
    maxBuffer: 256 * 1024 * 1024,
    timeout: COMMAND_TIMEOUT_MS,
    killSignal: 'SIGKILL',
  })
  notes.push('$ ' + [command, ...args].join(' ') + '\n' + (result.stdout || '') + (result.stderr || ''))
  if (result.error || result.status !== 0) {
    throw new Error(label + ' failed: ' + (result.error?.message ?? 'exit ' + result.status)
      + '\n' + (result.stdout || '') + (result.stderr || ''))
  }
}

function sha256(path) {
  return createHash('sha256').update(readFileSync(path)).digest('hex')
}

function normalizeCatalog(text, appDir, committedDate, isTemplate) {
  let out = text.split(appDir + '/').join('')
  out = out.replace(/^"POT-Creation-Date: .*\\n"$/m, '"POT-Creation-Date: ' + committedDate + '\\n"')
  if (isTemplate && !out.startsWith('# SPDX-FileCopyrightText')) out = SPDX_HEADER + out
  return out
}

/** Run the documented pipeline on a fresh copy and return its paths, notes and checksums. */
function runPipeline(label, outputDir, outputRoot, notes = []) {
  const base = resolve(outputDir, 'l10n-' + label)
  rmSync(base, { recursive: true, force: true })
  mkdirSync(base, { recursive: true })
  const appDir = join(base, 'librefinance')
  // Exclude the whole configured output root, not only this test's directory,
  // so retained output of earlier tests never enters a project copy.
  const skipped = resolve(outputRoot)
  mkdirSync(appDir, { recursive: true })
  // Copy only Git-tracked files that still exist in the working tree, so tracked
  // edits are kept while untracked scratch files never influence the result.
  // Files under the configured output root are skipped, since that directory may
  // live inside the repository (Playwright's default test-results).
  const listed = spawnSync('git', ['ls-files', '-z'], { cwd: root, encoding: 'utf8', maxBuffer: 256 * 1024 * 1024 })
  if (listed.error || listed.status !== 0) {
    throw new Error('git ls-files failed: ' + (listed.error?.message ?? 'exit ' + listed.status) + '\n' + (listed.stderr || ''))
  }
  for (const relative of listed.stdout.split('\0')) {
    if (relative === '' || EXCLUDED_TOP.has(relative.split('/')[0])) continue
    const from = resolve(root, relative)
    if (from === skipped || from.startsWith(skipped + '/')) continue
    if (!existsSync(from)) continue
    const to = join(appDir, relative)
    mkdirSync(dirname(to), { recursive: true })
    cpSync(from, to)
  }
  const potPath = join(appDir, GENERATED[0])
  const poPath = join(appDir, GENERATED[1])
  const committedPot = read(GENERATED[0])
  const committedDate = /^"POT-Creation-Date: (.*)\\n"$/m.exec(committedPot)[1]

  run('php', [PHAR, 'create-pot-files'], appDir, 'create-pot-files', notes)
  const extractedText = readFileSync(potPath, 'utf8')
  writeFileSync(potPath, normalizeCatalog(extractedText, appDir, committedDate, true))
  run('msgmerge', ['--update', '--no-fuzzy-matching', '--backup=none', poPath, potPath], appDir, 'msgmerge', notes)
  writeFileSync(poPath, normalizeCatalog(readFileSync(poPath, 'utf8'), appDir, committedDate, false))
  run('msgfmt', ['--check', '-o', '/dev/null', poPath], appDir, 'msgfmt --check', notes)
  run('php', [PHAR, 'convert-po-files'], appDir, 'convert-po-files', notes)

  const checksums = Object.fromEntries(GENERATED.map(file => [file, sha256(join(appDir, file))]))
  return { appDir, notes, checksums }
}

// LF_REQUIRE_NATIVE_L10N=1 turns the opt-in group into a required one: missing
// prerequisites fail with an explicit message instead of skipping.
const REQUIRE_NATIVE = process.env.LF_REQUIRE_NATIVE_L10N === '1'

function assertNativePrerequisites() {
  if (!REQUIRE_NATIVE) return
  const problems = []
  if (!process.env.LIBREFINANCE_TRANSLATIONTOOL_PHAR) {
    problems.push('LIBREFINANCE_TRANSLATIONTOOL_PHAR is not set')
  } else if (!existsSync(PHAR)) {
    problems.push('translationtool.phar not found at ' + PHAR)
  }
  for (const [command, args] of [['php', ['--version']], ['msgmerge', ['--version']],
    ['msgfmt', ['--version']], ['git', ['--version']]]) {
    const probe = spawnSync(command, args, { encoding: 'utf8' })
    if (probe.error || probe.status !== 0) problems.push(command + ' is missing or not executable')
  }
  if (problems.length > 0) {
    throw new Error('LF_REQUIRE_NATIVE_L10N=1 but native extraction cannot run: ' + problems.join('; '))
  }
}

test.describe('native translation extraction workflow', () => {
  test.skip(!REQUIRE_NATIVE && (!PHAR || !existsSync(PHAR)),
    'Set LIBREFINANCE_TRANSLATIONTOOL_PHAR to the official translationtool.phar path to run native extraction.')
  test.describe.configure({ mode: 'serial', timeout: 600000 })

  let first = null

  test('catalog: extraction, merge and conversion reproduce the committed catalogs', async ({}, testInfo) => {
    assertNativePrerequisites()
    const notes = []
    try {
      first = runPipeline('first', testInfo.outputDir, testInfo.project.outputDir ?? testInfo.outputDir, notes)
    } finally {
      await testInfo.attach('extraction-log', { body: notes.join('\n\n'), contentType: 'text/plain' })
    }
    const keyWithPlural = entry => keyOf(entry) + '\u0000' + (entry.msgid_plural ?? '')
    const extracted = parsePo(readFileSync(join(first.appDir, GENERATED[0]), 'utf8'))
    const committed = loadCatalogs()
    const idSet = catalog => catalog.entries.filter(entry => entry.msgid !== '').map(keyWithPlural).sort()
    const before = idSet(committed.pot)
    const after = idSet(extracted)
    await testInfo.attach('msgid-summary', {
      body: JSON.stringify({
        committed: before.length,
        extracted: after.length,
        added: after.filter(id => !before.includes(id)).map(id => id.replace('\u0000', ' | ')),
        removed: before.filter(id => !after.includes(id)).map(id => id.replace('\u0000', ' | ')),
      }, null, 2),
      contentType: 'application/json',
    })
    expect(idSet(extracted), 'extracted msgid/msgid_plural/msgctxt set vs committed POT').toEqual(idSet(committed.pot))

    // Merged translations must be unchanged, with Export CSV, placeholders and plurals kept.
    const merged = parsePo(readFileSync(join(first.appDir, GENERATED[1]), 'utf8'))
    const translations = catalog => Object.fromEntries(catalog.entries
      .filter(isTranslated).map(entry => [keyWithPlural(entry), entry.msgstr]))
    expect(translations(merged)).toEqual(translations(committed.po))
    const exportCsv = merged.entries.filter(entry => entry.msgid === 'Export CSV')
    expect(exportCsv).toHaveLength(1)
    expect(exportCsv[0].msgstr).toEqual(['Exportar CSV'])
    for (const entry of merged.entries.filter(isTranslated)) {
      expect(entry.msgstr.length).toBe(entry.msgid_plural === undefined ? 1 : 2)
      for (const form of entry.msgstr) expect(tokens(form).join()).toBe(tokens(entry.msgid).join())
    }
    expect(merged.header.msgstr[0]).toContain('Plural-Forms: ' + PLURAL_FORMS)

    // Regenerated runtime catalogs equal the committed files.
    expect(readFileSync(join(first.appDir, 'l10n/pt_BR.json'), 'utf8')).toBe(read('l10n/pt_BR.json'))
    expect(readFileSync(join(first.appDir, 'l10n/pt_BR.js'), 'utf8')).toBe(read('l10n/pt_BR.js'))
  })

  test('catalog: regeneration from a second clean copy is deterministic', async ({}, testInfo) => {
    assertNativePrerequisites()
    const baselineNotes = []
    const secondNotes = []
    let baseline
    let second
    try {
      const outputRoot = testInfo.project.outputDir ?? testInfo.outputDir
      baseline = first ?? runPipeline('first', testInfo.outputDir, outputRoot, baselineNotes)
      second = runPipeline('second', testInfo.outputDir, outputRoot, secondNotes)
    } finally {
      await testInfo.attach('extraction-log-second',
        { body: [...baselineNotes, ...secondNotes].join('\n\n'), contentType: 'text/plain' })
    }
    expect(second.checksums).toEqual(baseline.checksums)
  })
})
