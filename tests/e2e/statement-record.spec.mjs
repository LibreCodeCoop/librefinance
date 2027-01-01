// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace, openMovementAction } from './helpers.mjs'

test('a statement line without an entry is recorded and reviewed in one step', async ({ page }) => {
  test.setTimeout(120_000)
  await login(page)
  await makeSpace(page, 'organization')
  const id = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + id
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  async function request(method, path, status, data) {
    const response = await page.request.fetch(api + path, { method, headers, ...(data === undefined ? {} : { data }) })
    expect(response.status(), method + ' ' + path).toBe(status)
    return response.json()
  }
  const chart = (await request('GET', '/accounts', 200)).accounts
  const code = value => chart.find(account => account.code === value)
  const tag = Date.now().toString(36)
  const other = await request('POST', '/accounts', 201,
    { code: '1100', name: 'Synthetic savings', class: 'asset', isBank: true })
  const category = await request('POST', '/categories', 201,
    { code: 'FEE' + tag, name: 'Synthetic fees', kind: 'expense', accountId: code('5000').id })
  const bill = (description, amountMinor) => request('POST', '/obligations', 201,
    { kind: 'payable', description, amountMinor, issuedOn: '2026-12-01', dueOn: '2026-12-22' })
  const exact = await bill('Synthetic hosting bill', 117668)
  await bill('Synthetic larger bill', 120000)
  await bill('Synthetic smaller bill', 110000)
  const far = await bill('Synthetic distant bill', 900000)
  await request('POST', '/imports', 201, { bankAccountId: code('1000').id, csv: 'id,date,amount,description\n'
    + 'bill-' + tag + ',2026-12-21,-1176.68,Synthetic line bill\n'
    + 'fee-' + tag + ',2026-12-21,-9.90,Synthetic line fee\n'
    + 'move-' + tag + ',2026-12-21,-50.00,Synthetic line transfer\n' })
  await page.goto('/index.php/apps/librefinance/?spaceId=' + id + '&forceLanguage=pt_BR&view=finance')
  const dialog = page.getByRole('dialog', { name: 'Conferir movimentação', exact: true })
  const row = name => page.getByRole('row').filter({ hasText: name })
  const shot = async name => {
    if (process.env.LF_RECONCILIATION_CAPTURE === '1') await page.screenshot({ path: 'test-results/' + name + '.png', animations: 'disabled' })
  }
  async function open(name) {
    await openMovementAction(row(name), 'Conferir')
    await expect(dialog).toBeVisible()
    await expect(dialog.getByText('Ainda não: nenhum lançamento com este valor')).toBeVisible()
    // Nothing to confirm yet, so the dialog offers ways forward instead of a disabled button.
    await expect(dialog.getByRole('button', { name: 'Confirmar conferência' })).toHaveCount(0)
  }

  // An open bill with the same amount comes first; one with less than the statement cannot be used.
  await open('Synthetic line bill')
  const bills = dialog.locator('[data-obligation-id]')
  await expect(bills).toHaveCount(3)
  await expect(bills.first()).toContainText('Synthetic hosting bill')
  await expect(bills.first()).toContainText('Mesmo valor')
  await expect(bills.filter({ hasText: 'Synthetic larger bill' })).toContainText('Pagamento parcial')
  await expect(bills.filter({ hasText: 'Synthetic smaller bill' }).getByRole('button')).toBeDisabled()
  await shot('statement-record-bills')
  await dialog.getByRole('searchbox', { name: 'Buscar em todas as contas em aberto' }).fill('distant')
  await expect(bills).toHaveCount(1)
  await expect(bills.first()).toHaveAttribute('data-obligation-id', String(far.id))
  await dialog.getByRole('searchbox', { name: 'Buscar em todas as contas em aberto' }).fill('')
  await expect(bills).toHaveCount(3)
  await bills.first().getByRole('button').click()
  await shot('statement-record-pay')
  await dialog.getByRole('button', { name: 'Lançar e conferir' }).click()
  await expect(dialog).toHaveCount(0)
  await expect(page.getByText('Movimentação lançada e conferida.')).toBeVisible()
  expect((await request('GET', '/obligations/' + exact.id, 200)).obligation.status).toBe('settled')
  // The list is up to date again: the open bill gave way to its payment.
  await expect(row('Synthetic hosting bill')).toHaveCount(0)

  // An expense with a category.
  await open('Synthetic line fee')
  await expect(dialog.getByText('Nenhuma conta em aberto com valor parecido.')).toBeVisible()
  await shot('statement-record-none')
  await dialog.getByTestId('statement-record-entry').click()
  const submit = dialog.getByRole('button', { name: 'Lançar e conferir' })
  await expect(submit).toBeDisabled()
  await dialog.locator('#lf-statement-category').click()
  await page.getByRole('option').filter({ hasText: 'Synthetic fees' }).click()
  await dialog.getByLabel('Descrição').fill('Synthetic bank fee')
  await shot('statement-record-expense')
  await submit.click()
  await expect(dialog).toHaveCount(0)
  await expect(row('Synthetic bank fee')).toContainText('Synthetic fees')

  // A transfer between own accounts: the line of the other statement is reviewed along with it.
  await request('POST', '/imports', 201, { bankAccountId: other.id, csv: 'id,date,amount,description\n'
    + 'back-' + tag + ',2026-12-22,50.00,Synthetic other side\n' })
  await open('Synthetic line transfer')
  await dialog.getByTestId('statement-record-transfer').click()
  await submit.click()
  await expect(dialog).toHaveCount(0)
  await expect(page.getByText('Transferência conferida nas duas contas.')).toBeVisible()

  const journals = (await request('GET', '/journals', 200)).journals
  expect(journals).toHaveLength(3)
  expect(journals.every(journal => journal.effective_on === '2026-12-21')).toBe(true)
  expect(journals.find(journal => journal.memo === 'Synthetic bank fee').category_id).toBe(category.id)
  const accounts = (await request('GET', '/accounts', 200)).accounts
  expect(Number(accounts.find(account => account.id === other.id).balance_minor)).toBe(5000)
  const lines = (await request('GET', '/transactions', 200)).transactions
  expect(lines.map(line => line.status)).toEqual(['matched', 'matched', 'matched', 'matched'])
})

test('money received is recorded from the bank statement screen, on a phone', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'organization')
  await page.setViewportSize({ width: 390, height: 844 })
  const id = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + id
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const chart = (await (await page.request.get(api + '/accounts', { headers })).json()).accounts
  const cash = chart.find(account => account.code === '1000')
  const imported = await page.request.post(api + '/imports', { headers, data: { bankAccountId: cash.id,
    csv: 'id,date,amount,description\nincome-1,2026-12-21,75.00,Synthetic money received\n' } })
  expect(imported.status()).toBe(201)
  await page.goto('/index.php/apps/librefinance/?spaceId=' + id + '&forceLanguage=pt_BR&view=banking')
  await page.getByRole('button', { name: /^Conferir movimento \d+$/ }).click()
  const dialog = page.getByRole('dialog', { name: 'Conferir movimentação', exact: true })
  await dialog.getByRole('button', { name: 'Ainda não foi lançado? Lance agora' }).click()
  await dialog.getByRole('button', { name: 'Lançar como receita' }).click()
  await expect(dialog.getByRole('button', { name: 'Lançar e conferir' })).toBeEnabled()
  expect(await dialog.evaluate(node => node.scrollWidth <= node.clientWidth)).toBe(true)
  if (process.env.LF_RECONCILIATION_CAPTURE === '1') await page.screenshot({ path: 'test-results/statement-record-phone.png', animations: 'disabled' })
  await dialog.getByRole('button', { name: 'Lançar e conferir' }).click()
  await expect(dialog).toHaveCount(0)
  await expect(page.getByText('Movimentação lançada e conferida.')).toBeVisible()
  const journals = (await (await page.request.get(api + '/journals', { headers })).json()).journals
  expect(journals).toHaveLength(1)
  expect(journals[0].memo).toBe('Synthetic money received')
})

test('a transfer recorded before is confirmed for both statements', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'organization')
  const id = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + id
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  async function request(method, path, status, data) {
    const response = await page.request.fetch(api + path, { method, headers, ...(data === undefined ? {} : { data }) })
    expect(response.status(), method + ' ' + path).toBe(status)
    return response.json()
  }
  const cash = (await request('GET', '/accounts', 200)).accounts.find(account => account.code === '1000')
  const other = await request('POST', '/accounts', 201,
    { code: '1100', name: 'Synthetic savings', class: 'asset', isBank: true })
  await request('POST', '/journals', 201, { debitId: other.id, creditId: cash.id, amountMinor: 7000,
    date: '2026-12-21', memo: 'Synthetic known transfer', externalKey: 'e2e-transfer-' + id })
  const statement = (bankAccountId, amount) => request('POST', '/imports', 201, { bankAccountId,
    csv: 'id,date,amount,description\nside-' + bankAccountId + ',2026-12-21,' + amount + ',Synthetic side ' + amount + '\n' })
  await statement(cash.id, '-70.00')
  await statement(other.id, '70.00')
  await page.goto('/index.php/apps/librefinance/?spaceId=' + id + '&forceLanguage=pt_BR&view=finance')
  const dialog = page.getByRole('dialog', { name: 'Conferir movimentação', exact: true })
  await openMovementAction(page.getByRole('row').filter({ hasText: 'Synthetic side 70.00' }), 'Conferir')
  // The only entry that fits comes selected.
  await expect(dialog.getByRole('radio', { name: /Synthetic known transfer/ })).toBeChecked()
  await dialog.getByRole('button', { name: 'Confirmar conferência' }).click()
  await expect(dialog).toHaveCount(0)
  await expect(page.getByText('Transferência conferida nas duas contas.')).toBeVisible()
  const lines = (await request('GET', '/transactions', 200)).transactions
  expect(lines.map(line => line.status)).toEqual(['matched', 'matched'])
  expect(new Set(lines.map(line => line.matched_journal_id)).size).toBe(1)
})

test('a refused second recording of a transfer leads back to its entry', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'organization')
  const id = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + id
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  async function request(method, path, status, data) {
    const response = await page.request.fetch(api + path, { method, headers, ...(data === undefined ? {} : { data }) })
    expect(response.status(), method + ' ' + path).toBe(status)
    return response.json()
  }
  const cash = (await request('GET', '/accounts', 200)).accounts.find(account => account.code === '1000')
  const other = await request('POST', '/accounts', 201,
    { code: '1100', name: 'Synthetic savings', class: 'asset', isBank: true })
  const statement = (bankAccountId, amount) => request('POST', '/imports', 201, { bankAccountId,
    csv: 'id,date,amount,description\nside-' + bankAccountId + ',2026-12-21,' + amount + ',Synthetic side ' + amount + '\n' })
  await statement(cash.id, '-70.00')
  const line = (await request('GET', '/transactions', 200)).transactions[0]
  const journal = await request('POST', '/transactions/' + line.id + '/record', 201,
    { kind: 'transfer', operationKey: 'e2e-transfer-' + id, counterAccountId: other.id })
  await statement(other.id, '70.00')
  await page.goto('/index.php/apps/librefinance/?spaceId=' + id + '&forceLanguage=pt_BR&view=finance')
  const dialog = page.getByRole('dialog', { name: 'Conferir movimentação', exact: true })
  await openMovementAction(page.getByRole('row').filter({ hasText: 'Synthetic side 70.00' }), 'Conferir')
  const entry = dialog.locator('[data-journal-id="' + journal.journalId + '"]')
  await expect(entry).toBeChecked()
  await dialog.getByTestId('statement-record-open').click()
  await dialog.getByTestId('statement-record-transfer').click()
  await dialog.getByRole('button', { name: 'Lançar e conferir' }).click()
  await expect(dialog.getByText('volte e escolha esse lançamento')).toBeVisible()
  await dialog.getByRole('button', { name: 'Voltar' }).click()
  await expect(entry).toBeChecked()
  await dialog.getByRole('button', { name: 'Confirmar conferência' }).click()
  await expect(dialog).toHaveCount(0)
  expect((await request('GET', '/transactions', 200)).transactions.map(row => row.status)).toEqual(['matched', 'matched'])
})

test('one statement line pays several open bills', async ({ page }) => {
  test.setTimeout(120_000)
  await login(page)
  await makeSpace(page, 'organization')
  const id = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + id
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  async function request(method, path, status, data) {
    const response = await page.request.fetch(api + path, { method, headers, ...(data === undefined ? {} : { data }) })
    expect(response.status(), method + ' ' + path).toBe(status)
    return response.json()
  }
  const cash = (await request('GET', '/accounts', 200)).accounts.find(account => account.code === '1000')
  const bill = (description, amountMinor, dueOn) => request('POST', '/obligations', 201,
    { kind: 'payable', description, amountMinor, issuedOn: '2026-12-01', dueOn })
  const rent = await bill('Synthetic rent', 30000, '2026-12-18')
  const power = await bill('Synthetic power', 12050, '2026-12-19')
  const water = await bill('Synthetic water', 9000, '2026-12-20')
  await request('POST', '/imports', 201, { bankAccountId: cash.id,
    csv: 'id,date,amount,description\ngroup-1,2026-12-21,-470.50,Synthetic grouped line\n' })
  await page.setViewportSize({ width: 390, height: 844 })
  await page.goto('/index.php/apps/librefinance/?spaceId=' + id + '&forceLanguage=pt_BR&view=banking')
  await page.getByRole('button', { name: /^Conferir movimento \d+$/ }).click()
  const dialog = page.getByRole('dialog', { name: 'Conferir movimentação', exact: true })
  await dialog.getByRole('button', { name: 'Ainda não foi lançado? Lance agora' }).click()
  await dialog.getByTestId('statement-record-group').click()
  const group = dialog.getByTestId('statement-group')
  const submit = group.getByRole('button', { name: 'Lançar e conferir' })
  const row = record => group.locator('[data-obligation-id="' + record.id + '"]')
  await expect(group.locator('[data-obligation-id]')).toHaveCount(3)
  await expect(submit).toBeDisabled()
  for (const record of [rent, power, water]) await row(record).getByText('Synthetic').click()
  const total = group.getByTestId('statement-group-total')
  await expect(total).toContainText('a mais que esta movimentação')
  // The last bill is paid in part: the amounts have to match the line exactly.
  await row(water).getByRole('textbox').fill('50,00')
  await expect(total).toHaveText('A soma confere com esta movimentação.')
  // A ticked bill stays in view and selected while another search is made.
  await group.getByRole('searchbox').fill('no such bill')
  await expect(group.locator('[data-obligation-id]')).toHaveCount(3)
  expect(await dialog.evaluate(node => node.scrollWidth <= node.clientWidth)).toBe(true)
  if (process.env.LF_RECONCILIATION_CAPTURE === '1') await page.screenshot({ path: 'test-results/statement-group-phone.png', animations: 'disabled' })
  await submit.click()
  await expect(dialog).toHaveCount(0)
  await expect(page.getByText('Movimentação lançada e conferida.')).toBeVisible()
  const state = async record => (await request('GET', '/obligations/' + record.id, 200)).obligation
  expect((await state(rent)).status).toBe('settled')
  expect((await state(power)).status).toBe('settled')
  expect((await state(water)).paid_minor).toBe(5000)
  const accounts = (await request('GET', '/accounts', 200)).accounts
  expect(Number(accounts.find(account => account.code === 'GROUPED').balance_minor)).toBe(0)
  expect(Number(accounts.find(account => account.code === '1000').balance_minor)).toBe(-47050)
})
