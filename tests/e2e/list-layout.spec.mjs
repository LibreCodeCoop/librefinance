// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace } from './helpers.mjs'

test('lists with long names fit the page without horizontal scroll', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'organization')
  const id = new URL(page.url()).searchParams.get('spaceId')
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const request = async (method, path, data) => {
    const response = await page.request.fetch('/index.php/apps/librefinance/api/spaces/' + id + path,
      { method, headers, ...(data ? { data } : {}) })
    expect(response.ok(), path + ' ' + await response.text()).toBe(true)
    return response.json()
  }
  const chart = (await request('GET', '/accounts')).accounts
  const expense = chart.find(account => account.code === '5000').id
  let category = null
  const names = ['Cooperado', 'Produção', 'Desconto líquido', 'Plano de saúde']
  for (const [index, name] of names.entries()) {
    category = await request('POST', '/categories', { code: 'LAYOUT_' + index, kind: 'expense', color: '#43A047',
      // Imported names may already carry the whole path.
      name: names.slice(0, index).concat(name).join(' > '),
      ...(category ? { parentId: category.id } : { accountId: expense }) })
  }
  const bank = await request('POST', '/accounts', { code: '1099', class: 'asset', isBank: true, currency: 'BRL',
    name: 'Cooperativa de crédito conta corrente principal de movimentação' })
  const contact = await request('POST', '/contacts', { kind: 'both', taxId: '12345678000195',
    name: 'Fornecedor de serviços especializados em tecnologia da informação e comunicação',
    email: 'financeiro.contas-a-receber@fornecedor-de-servicos.example.com' })
  await request('POST', '/items', { sku: 'SERVICO-ESPECIALIZADO-0001', kind: 'service', unitPriceMinor: 123456789,
    name: 'Suporte técnico especializado com atendimento fora do horário comercial' })
  const bill = await request('POST', '/invoices', { number: 'NFS-2026-000000012345', kind: 'bill',
    contactId: contact.id, issueOn: '2026-12-01', dueOn: '2026-12-20', country: 'BR',
    lines: [{ description: 'Plano', quantity: 1, unitPriceMinor: 123456789 }] })
  const detail = await request('GET', '/invoices/' + bill.id)
  await request('PUT', '/invoices/' + bill.id + '/category',
    { categoryId: category.id, expectedVersion: detail.invoice.version })
  await request('POST', '/journals', { debitId: expense, creditId: bank.id, amountMinor: 123456789,
    date: '2026-12-10', externalKey: 'e2e-list-layout-' + id, categoryId: category.id,
    memo: 'Pagamento do plano de saúde dos cooperados, boleto 23793381286008301234567890123456789012345678' })

  for (const view of ['finance', 'documents', 'transactions', 'categories', 'contacts', 'items', 'accounts']) {
    await page.setViewportSize({ width: 1920, height: 900 })
    await page.goto('/index.php/apps/librefinance/?forceLanguage=pt_BR&spaceId=' + id + '&view=' + view)
    const list = page.locator('.lf-table-scroll').first()
    await expect(list.locator('tbody tr').first()).toBeVisible()
    if (view === 'finance') {
      // The last category leads; its parents come once, in the smaller line and in the tooltip.
      const cell = list.getByTitle('Cooperado › Produção › Desconto líquido › Plano de saúde').first()
      await expect(cell).toBeVisible()
      await expect(cell.getByText('Plano de saúde', { exact: true })).toBeVisible()
    }
    for (const width of [1920, 1440, 1280, 1024, 768, 390]) {
      await page.setViewportSize({ width, height: 900 })
      await expect.poll(() => list.evaluate(element => element.scrollWidth - element.clientWidth),
        { message: view + ' at ' + width }).toBeLessThanOrEqual(1)
    }
  }
})
