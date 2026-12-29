// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { test, expect } from '@playwright/test'
import { login, makeSpace, goToView, openRowAction, movementActionNames } from './helpers.mjs'

// One bill paid in two parts, one already in the ledger and one still waiting in the bank statement;
// then the other way around, from the movement to the document. Synthetic data only.
test('several movements pay one document, and a movement finds its document', async ({ page }) => {
  test.setTimeout(150_000)
  await login(page)
  await makeSpace(page, 'organization')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const request = async (method, path, code, data) => {
    const response = await page.request.fetch(api + path, { method, headers, ...(data === undefined ? {} : { data }) })
    expect(response.status(), method + ' ' + path).toBe(code)
    return response.json()
  }
  const desktop = page.viewportSize()
  // Nothing in the open dialog is cut or scrolls sideways, on a desktop and on a phone.
  const shot = async (name, dialog, shown = dialog) => {
    for (const [size, viewport] of [['desktop', desktop], ['phone', { width: 390, height: 844 }]]) {
      await page.setViewportSize(viewport)
      await expect.poll(() => dialog.evaluate(root => [...root.querySelectorAll('.lf-link-row')].filter(row => {
        const list = row.closest('.lf-link-list').getBoundingClientRect()
        return [row, ...row.children].some(part => part.getBoundingClientRect().right > list.right + 1)
      }).length)).toBe(0)
      await shown.scrollIntoViewIfNeeded()
      if (process.env.LF_LINK_CAPTURE === '1') await page.screenshot({ path: `test-results/${name}-${size}.png`, animations: 'disabled' })
    }
    await page.setViewportSize(desktop)
  }
  const tag = Date.now().toString(36)
  const chart = {}
  for (const account of (await request('GET', '/accounts', 200)).accounts) chart[account.code] = account.id
  const contact = await request('POST', '/contacts', 201, { name: 'Synthetic Worker Alpha', kind: 'both' })
  const bill = async (number, cents) => request('POST', '/invoices', 201, { number, kind: 'bill', contactId: contact.id,
    issueOn: '2026-12-10', dueOn: '2026-12-20', country: 'BR',
    lines: [{ description: 'Synthetic work', quantity: 1, unitPriceMinor: cents }] })
  const split = await bill('SPLIT-A', 500000)
  const other = await bill('SPLIT-B', 80000)
  await request('POST', '/invoices/' + other.id + '/issue', 200, {})
  const spend = (cents, date, memo) => request('POST', '/journals', 201, { debitId: chart['5000'], creditId: chart['1000'],
    amountMinor: cents, date, memo, externalKey: 'link:' + memo.replaceAll(' ', '-') + tag })
  const first = await spend(400000, '2026-12-14', 'Synthetic first part')
  const extra = await spend(30000, '2026-12-15', 'Synthetic other expense')
  await spend(20000, '2026-01-05', 'Synthetic old expense')
  await request('POST', '/imports', 201, { bankAccountId: chart['1000'], csv: 'id,date,amount,description\n'
    + 'part-' + tag + ',2026-12-21,-1000.00,Synthetic second part\n' })
  const before = (await request('GET', '/accounts', 200)).accounts.find(row => row.id === chart['1000']).balance_minor

  // From the draft bill: both parts at once.
  await page.goto('/index.php/apps/librefinance/?spaceId=' + spaceId + '&forceLanguage=pt_BR&view=finance')
  await goToView(page, 'Faturas')
  const row = number => page.getByRole('row').filter({ hasText: number })
  await openRowAction(row('SPLIT-A'), 'Associar movimentações')
  const dialog = page.getByRole('dialog', { name: 'Associar movimentações' })
  const movement = text => dialog.locator('[data-movement]').filter({ hasText: text })
  const total = dialog.getByTestId('link-total')
  const confirm = dialog.getByTestId('link-confirm')
  await expect(movement('Synthetic first part')).toBeVisible()
  await expect(movement('Synthetic second part')).toContainText('Veio do banco')
  await expect(movement('Synthetic old expense')).toHaveCount(0)
  await dialog.getByRole('button', { name: 'Mostrar movimentações mais antigas' }).click()
  await expect(movement('Synthetic old expense')).toBeVisible()
  await expect(confirm).toBeDisabled()
  await movement('Synthetic first part').locator('.lf-link-row').click()
  await expect(total).toContainText('1.000,00')
  await expect(total).toContainText('em aberto')
  await movement('Synthetic second part').locator('.lf-link-row').click()
  await expect(total).toContainText('5.000,00')
  await expect(total).toContainText('quita')
  await shot('link-movements', dialog)
  // More than what is open is never sent.
  await movement('Synthetic other expense').locator('.lf-link-row').click()
  await expect(confirm).toBeDisabled()
  await movement('Synthetic other expense').locator('.lf-link-row').click()
  await expect(confirm).toHaveText('Confirmar e associar')
  await confirm.click()
  await expect(dialog).toHaveCount(0)
  await expect(page.getByText('2 movimentações associadas.')).toBeVisible()
  const paid = await request('GET', '/invoices/' + split.id, 200)
  expect(paid.invoice.status).toBe('paid')
  expect(paid.allocations.map(item => [item.paid_on, item.amount_minor])).toEqual([['2026-12-14', 400000], ['2026-12-21', 100000]])
  // Only the bank line that was not in the ledger yet changed the balance.
  expect((await request('GET', '/accounts', 200)).accounts.find(item => item.id === chart['1000']).balance_minor).toBe(before - 100000)
  const details = page.getByRole('dialog', { name: 'Detalhes da compra' }).or(page.getByRole('dialog', { name: 'Detalhes da fatura' }))
  await expect(details.getByTestId('invoice-payment')).toHaveCount(2)
  await shot('link-movements-done', details, details.getByTestId('invoice-payment').last())

  // Unlinked, the bill is open again and the movement is kept.
  await details.getByTestId('invoice-payment-unlink').first().click()
  await expect(details.getByTestId('invoice-payment-unlink-form')).toContainText('4.000,00')
  await shot('link-movements-unlink', details, details.getByTestId('invoice-payment-unlink-confirm'))
  await details.getByTestId('invoice-payment-unlink-confirm').click()
  await expect(details.getByTestId('invoice-payment')).toHaveCount(1)
  await expect(details.getByTestId('invoice-payment-reversal')).toContainText('a movimentação foi mantida')
  expect((await request('GET', '/invoices/' + split.id, 200)).invoice.remaining_minor).toBe(400000)
  expect((await request('GET', '/accounts', 200)).accounts.find(item => item.id === chart['1000']).balance_minor).toBe(before - 100000)

  // From the movement: back to the same bill, with the exact amount first.
  await page.goto('/index.php/apps/librefinance/?spaceId=' + spaceId + '&forceLanguage=pt_BR&view=finance')
  await openRowAction(row('Synthetic first part'), 'Associar a uma fatura')
  const chooser = page.getByRole('dialog', { name: 'Associar a uma fatura' })
  // A document with less than the movement open cannot take it.
  await expect(chooser.locator('[data-invoice]')).toHaveCount(1)
  await expect(chooser.locator(`[data-invoice="${split.id}"]`)).toContainText('Mesmo valor')
  await shot('link-invoice', chooser)
  await chooser.locator(`[data-invoice="${split.id}"]`).click()
  await chooser.getByTestId('link-confirm').click()
  await expect(chooser).toHaveCount(0)
  expect((await request('GET', '/invoices/' + split.id, 200)).allocations.map(item => item.journal_id)).toContain(first.id)

  // A part of another bill, from the details of the movement; a linked movement is not offered again.
  await expect(page.getByText('Movimentação associada')).toBeVisible()
  await expect(row(/Prevista|Em atraso/)).toHaveCount(1)
  expect(await movementActionNames(row('Synthetic first part'))).not.toContain('Associar a uma fatura')
  await openRowAction(row('Synthetic other expense'), 'Ver detalhes')
  await page.getByTestId('movement-details-link').click()
  await expect(chooser.locator(`[data-invoice="${other.id}"]`)).toContainText('500,00')
  await chooser.locator(`[data-invoice="${other.id}"]`).click()
  await chooser.getByTestId('link-confirm').click()
  await expect(chooser).toHaveCount(0)
  const partial = await request('GET', '/invoices/' + other.id, 200)
  expect(partial.invoice.status).toBe('partially_paid')
  expect(partial.allocations.map(item => item.journal_id)).toEqual([extra.id])

  // A bank line cannot pay a taxed draft by itself: it is refused before the draft is confirmed.
  const tax = await request('POST', '/tax-rules', 201, { code: 'T' + tag, label: 'Synthetic tax', inclusive: false,
    kind: 'vat', rateBps: 1000, validFrom: '2026-01-01', sourceRef: 'Synthetic rule', country: 'BR' })
  const taxed = await request('POST', '/invoices', 201, { number: 'TAXED-A', kind: 'bill', contactId: contact.id,
    issueOn: '2026-12-10', dueOn: '2026-12-20', country: 'BR',
    lines: [{ description: 'Synthetic taxed work', quantity: 1, unitPriceMinor: 7000, taxRuleId: tax.id }] })
  await request('POST', '/imports', 201, { bankAccountId: chart['1000'], csv: 'id,date,amount,description\n'
    + 'taxed-' + tag + ',2026-12-22,-77.00,Synthetic taxed part\n' })
  await page.reload()
  await openRowAction(row('Synthetic taxed part'), 'Associar a uma fatura')
  await chooser.locator(`[data-invoice="${taxed.id}"]`).click()
  await chooser.getByTestId('link-confirm').click()
  await expect(chooser.getByRole('alert')).toContainText('Este rascunho tem impostos')
  expect((await request('GET', '/invoices/' + taxed.id, 200)).invoice.status).toBe('draft')
})
