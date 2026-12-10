// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { test, expect } from '@playwright/test'
import { login, makeSpace, goToView } from './helpers.mjs'

test('native commercial cancellation of an unpaid invoice and bill, denials and zero ledger change', async ({ page }) => {
  test.setTimeout(120_000)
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
  const contact = await request('POST', '/contacts', 201, { name: 'Synthetic customer', kind: 'both' })
  const payload = { number: 'CANCEL-INV', kind: 'invoice', contactId: contact.id,
    issueOn: '2026-11-20', dueOn: '2026-12-20', country: 'BR',
    lines: [{ description: 'Synthetic service', quantity: 1, unitPriceMinor: 10000 }] }
  const issue = async (data) => {
    const draft = await request('POST', '/invoices', 201, data)
    await request('POST', '/invoices/' + draft.id + '/issue', 200, {})
    return draft.id
  }
  const invoiceId = await issue(payload)
  const billId = await issue({ ...payload, number: 'CANCEL-BILL', kind: 'bill' })
  const staleId = await issue({ ...payload, number: 'CANCEL-STALE' })
  const draft = await request('POST', '/invoices', 201, { ...payload, number: 'CANCEL-DRAFT' })
  const before = await request('GET', '/invoices/' + invoiceId, 200)
  const ledgerBefore = await request('GET', '/journals', 200)

  // Server-side denials: missing or invalid reason and revision, stale revision, draft.
  await request('POST', '/invoices/' + invoiceId + '/cancel', 422, { expectedVersion: 1 })
  await request('POST', '/invoices/' + invoiceId + '/cancel', 422, { expectedVersion: 1, reason: '   ' })
  await request('POST', '/invoices/' + invoiceId + '/cancel', 422, { reason: 'No revision' })
  await request('POST', '/invoices/' + invoiceId + '/cancel', 409, { expectedVersion: 0, reason: 'Stale' })
  await request('POST', '/invoices/' + draft.id + '/cancel', 409, { expectedVersion: 0, reason: 'Draft' })

  await page.reload()
  await goToView(page, 'Faturas')
  const row = number => page.getByRole('row').filter({ hasText: number })

  // A draft offers no commercial cancellation.
  await row('CANCEL-DRAFT').getByRole('button', { name: 'Detalhes' }).click()
  const draftDetail = page.getByRole('dialog', { name: 'Detalhes da fatura' })
  await expect(draftDetail).toContainText('CANCEL-DRAFT')
  await expect(draftDetail.getByRole('button', { name: 'Cancelar venda' })).toHaveCount(0)
  await draftDetail.getByRole('button', { name: 'Fechar detalhes' }).click()

  // Native confirmation with a mandatory reason; keeping the document changes nothing.
  await row('CANCEL-INV').getByRole('button', { name: 'Detalhes' }).click()
  await page.getByRole('dialog', { name: 'Detalhes da fatura' })
    .getByRole('button', { name: 'Cancelar venda' }).click()
  const confirm = page.getByRole('dialog', { name: 'Cancelar venda' })
  await expect(confirm).toContainText('CANCEL-INV')
  await expect(confirm).toContainText('cancelamento comercial')
  await expect(confirm.getByRole('button', { name: 'Confirmar cancelamento' })).toBeDisabled()
  await confirm.getByRole('button', { name: 'Manter documento' }).click()
  expect((await request('GET', '/invoices/' + invoiceId, 200)).invoice.status).toBe('issued')

  await row('CANCEL-INV').getByRole('button', { name: 'Detalhes' }).click()
  await page.getByRole('dialog', { name: 'Detalhes da fatura' })
    .getByRole('button', { name: 'Cancelar venda' }).click()
  const reasonDialog = page.getByRole('dialog', { name: 'Cancelar venda' })
  await reasonDialog.getByRole('textbox', { name: 'Motivo do cancelamento' }).fill('Cliente desistiu do pedido')
  await reasonDialog.getByRole('button', { name: 'Confirmar cancelamento' }).click()
  await expect(page.getByRole('status').filter({ hasText: 'Documento cancelado comercialmente' })).toBeVisible()
  const after = await request('GET', '/invoices/' + invoiceId, 200)
  expect(after.invoice.status).toBe('cancelled')
  expect(after.invoice.version).toBe(2)
  expect(after.invoice.total_minor).toBe(before.invoice.total_minor)
  expect(after.invoice.issue_on).toBe(before.invoice.issue_on)
  expect(after.lines).toEqual(before.lines)
  expect(after.cancellation.reason).toBe('Cliente desistiu do pedido')
  expect(after.cancellation.fiscalCancellation).toBe(false)

  // The detail marks the commercial cancellation as distinct from a fiscal one and offers no actions.
  const cancelledDetail = page.getByRole('dialog', { name: 'Detalhes da fatura' })
  await expect(cancelledDetail).toContainText('Cancelado (comercial)')
  await expect(cancelledDetail).toContainText('Não é um cancelamento fiscal')
  await expect(cancelledDetail).toContainText('Cliente desistiu do pedido')
  await expect(cancelledDetail.getByRole('button', { name: 'Cancelar venda' })).toHaveCount(0)
  await expect(cancelledDetail.getByRole('button', { name: 'Registrar recebimento' })).toHaveCount(0)
  await cancelledDetail.getByRole('button', { name: 'Fechar detalhes' }).click()
  await expect(row('CANCEL-INV')).toContainText('Cancelado (comercial)')

  // An unpaid supplier bill is cancelled through the purchase wording.
  await row('CANCEL-BILL').getByRole('button', { name: 'Detalhes' }).click()
  await page.getByRole('dialog', { name: 'Detalhes da fatura' })
    .getByRole('button', { name: 'Cancelar compra' }).click()
  const billDialog = page.getByRole('dialog', { name: 'Cancelar compra' })
  await billDialog.getByRole('textbox', { name: 'Motivo do cancelamento' }).fill('Fornecedor cancelou')
  await billDialog.getByRole('button', { name: 'Confirmar cancelamento' }).click()
  await expect(page.getByRole('status').filter({ hasText: 'Documento cancelado comercialmente' })).toBeVisible()
  expect((await request('GET', '/invoices/' + billId, 200)).invoice.status).toBe('cancelled')
  await page.getByRole('dialog', { name: 'Detalhes da fatura' })
    .getByRole('button', { name: 'Fechar detalhes' }).click()

  // A competing cancellation committed while the dialog was open yields a localized error.
  await row('CANCEL-STALE').getByRole('button', { name: 'Detalhes' }).click()
  await page.getByRole('dialog', { name: 'Detalhes da fatura' })
    .getByRole('button', { name: 'Cancelar venda' }).click()
  const staleDialog = page.getByRole('dialog', { name: 'Cancelar venda' })
  await staleDialog.getByRole('textbox', { name: 'Motivo do cancelamento' }).fill('Duplicada')
  await request('POST', '/invoices/' + staleId + '/cancel', 200, { expectedVersion: 1, reason: 'Outro operador' })
  await staleDialog.getByRole('button', { name: 'Confirmar cancelamento' }).click()
  await expect(staleDialog.getByRole('alert')).toContainText('Somente documentos confirmados e sem pagamentos')
  await staleDialog.getByRole('button', { name: 'Manter documento' }).click()

  // Linked obligations are cancelled and show the commercial wording in the worklist.
  const obligations = await request('GET', '/obligations?status=cancelled', 200)
  expect(obligations.obligations.map(item => item.linkedInvoiceId).sort())
    .toEqual([invoiceId, billId, staleId].sort())
  for (const item of obligations.obligations) {
    expect(item.paid_minor).toBe(0)
  }
  // The routed Movimentações feed is open-only (open and partial obligations): the cancelled
  // documents must not appear there, while the invoice list shows them as commercially cancelled.
  await goToView(page, 'Movimentações')
  await page.waitForLoadState('networkidle')
  await expect(page.getByText('CANCEL-INV')).toHaveCount(0)
  await expect(page.getByText('CANCEL-BILL')).toHaveCount(0)
  await expect(page.getByText('CANCEL-STALE')).toHaveCount(0)

  // No ledger entry was created, reversed or changed by any cancellation.
  expect(await request('GET', '/journals', 200)).toEqual(ledgerBefore)
  if (process.env.LF_INVOICE_CANCEL_CAPTURE === '1') {
    await page.screenshot({ path: 'test-results/invoice-cancellation.png' })
  }
})
