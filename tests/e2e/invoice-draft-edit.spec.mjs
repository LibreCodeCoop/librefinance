// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { test, expect } from '@playwright/test'
import { login, makeSpace, goToView } from './helpers.mjs'

test('native draft correction, stale recovery, confirmed removal and issued denial', async ({ page }) => {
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
  const payload = { number: 'EDIT-A', kind: 'invoice', contactId: contact.id,
    issueOn: '2026-11-20', dueOn: '2026-12-20', country: 'BR',
    lines: [{ description: 'Synthetic service', quantity: 1, unitPriceMinor: 10000 }] }
  const edited = await request('POST', '/invoices', 201, payload)
  const removable = await request('POST', '/invoices', 201, { ...payload, number: 'EDIT-REMOVE' })
  const issued = await request('POST', '/invoices', 201, { ...payload, number: 'EDIT-ISSUED' })
  await request('POST', '/invoices/' + issued.id + '/issue', 200, {})
  const lines = [{ description: 'Corrected service', quantity: 2, unitPriceMinor: 12345 }]
  const body = (version, extra = {}) => ({ expectedVersion: version, contactId: contact.id,
    issueOn: '2026-11-20', dueOn: '2026-12-21', country: 'BR', lines, ...extra })
  const ledgerBefore = await request('GET', '/journals', 200)

  // Server-side denials: stale revision, issued document, unknown evidence-free removal of issued.
  await request('PUT', '/invoices/' + issued.id, 409, body(1))
  await request('DELETE', '/invoices/' + issued.id + '?expectedVersion=1', 409)

  await page.reload()
  await goToView(page, 'Faturas')
  const row = number => page.getByRole('row').filter({ hasText: number })
  await row('EDIT-A').getByRole('button', { name: 'Detalhes' }).click()
  const detail = page.getByRole('dialog', { name: 'Detalhes da fatura' })
  await detail.getByRole('button', { name: 'Editar rascunho' }).click()
  const edit = page.getByRole('dialog', { name: 'Editar rascunho' })
  await edit.getByRole('textbox', { name: 'Descrição da linha 1' }).fill('Corrected service')
  await edit.getByRole('textbox', { name: 'Preço unitário' }).fill('123,45')

  // Another operator revises the draft after this form was opened.
  await request('PUT', '/invoices/' + edited.id, 200, body(0))
  await edit.getByRole('button', { name: 'Salvar alterações' }).click()
  await expect(edit.getByRole('alert')).toContainText('foi alterado desde que você o abriu')
  await edit.getByRole('button', { name: 'Recarregar a versão mais recente' }).click()
  await expect(edit.getByRole('alert')).toHaveCount(0)
  await expect(edit.getByRole('button', { name: 'Salvar alterações' })).toBeEnabled()
  await edit.getByRole('textbox', { name: 'Preço unitário' }).fill('150,00')
  await edit.getByRole('button', { name: 'Salvar alterações' }).click()
  await expect(page.getByRole('status').filter({ hasText: 'Rascunho atualizado.' })).toBeVisible()
  const saved = await request('GET', '/invoices/' + edited.id, 200)
  expect(saved.invoice.version).toBe(2)
  expect(saved.invoice.total_minor).toBe(30000)
  expect(saved.invoice.number).toBe('EDIT-A')
  if (process.env.LF_DRAFT_EDIT_CAPTURE === '1') {
    await page.screenshot({ path: 'test-results/invoice-draft-edit.png' })
  }

  // Confirmed removal leaves an audited tombstone with a stable identity.
  await page.getByRole('dialog', { name: 'Detalhes da fatura' })
    .getByRole('button', { name: 'Fechar detalhes' }).click()
  await row('EDIT-REMOVE').getByRole('button', { name: 'Detalhes' }).click()
  await page.getByRole('dialog', { name: 'Detalhes da fatura' })
    .getByRole('button', { name: 'Remover rascunho' }).click()
  const confirm = page.getByRole('dialog', { name: 'Remover rascunho' })
  await expect(confirm).toContainText('EDIT-REMOVE')
  await confirm.getByRole('button', { name: 'Manter rascunho' }).click()
  await expect(row('EDIT-REMOVE')).toHaveCount(1)
  await row('EDIT-REMOVE').getByRole('button', { name: 'Detalhes' }).click()
  await page.getByRole('dialog', { name: 'Detalhes da fatura' })
    .getByRole('button', { name: 'Remover rascunho' }).click()
  await page.getByRole('dialog', { name: 'Remover rascunho' })
    .getByRole('button', { name: 'Remover rascunho' }).click()
  await expect(page.getByRole('status').filter({ hasText: 'Rascunho removido' })).toBeVisible()
  await expect(row('EDIT-REMOVE')).toHaveCount(0)
  const tombstone = await request('GET', '/invoices/' + removable.id, 200)
  expect(tombstone.invoice.status).toBe('removed')
  expect(tombstone.invoice.number).toBe('EDIT-REMOVE')
  await request('POST', '/invoices/' + removable.id + '/issue', 409, {})
  await request('PUT', '/invoices/' + removable.id, 409, body(tombstone.invoice.version))

  // An issued document offers no edit or removal.
  await row('EDIT-ISSUED').getByRole('button', { name: 'Detalhes' }).click()
  const issuedDetail = page.getByRole('dialog', { name: 'Detalhes da fatura' })
  await expect(issuedDetail).toContainText('EDIT-ISSUED')
  await expect(issuedDetail.getByRole('button', { name: 'Editar rascunho' })).toHaveCount(0)
  await expect(issuedDetail.getByRole('button', { name: 'Remover rascunho' })).toHaveCount(0)
  expect(await request('GET', '/journals', 200)).toEqual(ledgerBefore)
})
