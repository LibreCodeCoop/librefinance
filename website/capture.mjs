// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

// Takes the screenshots of the website in a disposable Nextcloud, with made-up data only.
import { fileURLToPath } from 'node:url'
import { chromium } from '@playwright/test'
import { login } from '../tests/e2e/helpers.mjs'

const baseURL = process.env.LF_E2E_URL || ''
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(baseURL)) throw new Error('Use a disposable Nextcloud at LF_E2E_URL=http://127.0.0.1:PORT')
const executablePath = process.env.LF_E2E_CHROMIUM_PATH || undefined
const browser = await chromium.launch({ executablePath })
const page = await browser.newPage({ baseURL, viewport: { width: 1280, height: 800 }, colorScheme: 'light', locale: 'pt-BR' })
const day = offset => new Date(Date.now() + offset * 86_400_000).toISOString().slice(0, 10)
try {
  await login(page)
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const request = async (method, path, data) => {
    const response = await page.request.fetch('/index.php/apps/librefinance/api' + path, { method, headers, ...(data ? { data } : {}) })
    if (!response.ok()) throw new Error(method + ' ' + path + ': ' + response.status() + ' ' + await response.text())
    return response.json()
  }
  const space = await request('POST', '/spaces', { name: 'Padaria Exemplo', kind: 'organization', currency: 'BRL' })
  const base = '/spaces/' + space.id
  const code = Object.fromEntries((await request('GET', base + '/accounts')).accounts.map(row => [row.code, row.id]))
  const category = (name, kind, color) => request('POST', base + '/categories',
    { code: name.toUpperCase().normalize('NFD').replace(/[^A-Z]/g, '').slice(0, 12), name, kind, color, accountId: kind === 'income' ? code[4000] : code[5000] })
  const sales = await category('Vendas no balcão', 'income', '#2f7d4f')
  const orders = await category('Encomendas', 'income', '#14615e')
  const supplies = await category('Ingredientes', 'expense', '#b3541e')
  const rent = await category('Aluguel', 'expense', '#6a4c93')
  let count = 0
  const entry = (offset, amountMinor, memo, record, income) => request('POST', base + '/journals', { debitId: income ? code[1000] : code[5000],
    creditId: income ? code[4000] : code[1000], amountMinor, date: day(offset), memo, externalKey: 'site-capture:' + space.id + ':' + ++count, categoryId: record.id })
  for (const [offset, amount, memo, record, income] of [
    [-34, 812000, 'Vendas da semana', sales, true], [-33, 298000, 'Farinha e fermento', supplies], [-30, 260000, 'Aluguel do mês passado', rent],
    [-27, 774500, 'Vendas da semana', sales, true], [-20, 839900, 'Vendas da semana', sales, true], [-19, 312450, 'Leite, ovos e manteiga', supplies],
    [-13, 801200, 'Vendas da semana', sales, true], [-9, 145000, 'Bolo de casamento', orders, true], [-6, 867300, 'Vendas da semana', sales, true],
    [-5, 204780, 'Embalagens', supplies],
    // The dashboard adds up the year, so it needs something today even on the first of January.
    [0, 158400, 'Vendas do dia', sales, true], [0, 42350, 'Frutas', supplies]]) await entry(offset, amount, memo, record, income)
  const bill = (kind, description, amountMinor, due) => request('POST', base + '/obligations',
    { kind, description, amountMinor, issuedOn: day(-10), dueOn: day(due) })
  await bill('payable', 'Conta de luz', 48790, 0)
  await bill('payable', 'Aluguel do mês', 260000, 3)
  await bill('payable', 'Moinho Exemplo: farinha', 187500, 5)
  await bill('payable', 'Manutenção do forno', 65000, 12)
  await bill('receivable', 'Café da manhã da Escola Exemplo', 132000, 2)
  await bill('receivable', 'Encomenda de salgados', 54000, 6)
  await request('POST', base + '/imports', { bankAccountId: code[1000],
    csv: 'id,date,amount,description\nsite-1,' + day(-1) + ',-487.90,Energia Exemplo\nsite-2,' + day(-1) + ',540.00,Pix recebido\n' })

  const shot = (name, clip) => page.screenshot({ clip, path: fileURLToPath(new URL('./img/' + name + '.png', import.meta.url)), animations: 'disabled' })
  const open = async view => {
    await page.goto('/index.php/apps/librefinance/?spaceId=' + space.id + '&view=' + view)
    await page.locator('[data-testid="librefinance-workspace"]').waitFor()
    await page.waitForLoadState('networkidle')
  }
  await open('dashboard')
  await shot('painel')
  await open('finance')
  await shot('contas')
  await open('banking')
  await page.getByRole('button', { name: /^Conferir movimento \d+$/ }).last().click()
  const dialog = page.getByRole('dialog', { name: 'Conferir movimentação', exact: true })
  const record = dialog.getByRole('button', { name: 'Ainda não foi lançado? Lance agora' })
  await dialog.locator('[data-testid="statement-record"]').or(record).first().waitFor()
  if (await record.isVisible()) await record.click()
  await dialog.locator('[data-obligation-id]').first().waitFor()
  await shot('conciliacao', { x: 330, y: 138, width: 620, height: 524 })
} finally {
  await browser.close()
}
