// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { test, expect } from '@playwright/test'
import { login, makeSpace, goToView } from './helpers.mjs'

test('approved recurring invoice drafts: preview, approval, lifecycle and unchanged balances', async ({ page }) => {
  test.setTimeout(150_000)
  await login(page)
  await makeSpace(page, 'organization')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const request = async (method, path, code, data) => {
    const response = await page.request.fetch(api + path, { method, headers,
      ...(data === undefined ? {} : { data }) })
    expect(response.status(), method + ' ' + path).toBe(code)
    return response.json()
  }
  const contact = await request('POST', '/contacts', 201, { name: 'Cliente recorrente sintético', kind: 'both' })
  const snapshot = async () => ({
    journals: await request('GET', '/journals', 200),
    obligations: await request('GET', '/obligations', 200),
    invoices: (await request('GET', '/invoices', 200)).invoices.length,
  })
  const before = await snapshot()

  await page.reload()
  await goToView(page, 'Faturas')
  const panel = page.getByTestId('invoice-recurrence')
  await expect(panel.getByRole('heading', { name: 'Faturas e compras recorrentes' })).toBeVisible()
  await expect(panel.getByText('Nenhuma recorrência aprovada ainda.')).toBeVisible()

  await panel.getByRole('button', { name: 'Nova recorrência' }).click()
  const dialog = page.getByRole('dialog', { name: 'Nova recorrência' })
  await dialog.locator('#lf-rec-contact').click()
  await page.getByRole('option').filter({ hasText: 'Cliente recorrente sintético' }).click()
  await dialog.getByLabel('País (ISO 2, obrigatório)').fill('BR')
  await dialog.getByLabel('Primeira data de emissão').fill('2028-01-31')
  await dialog.getByLabel('Número de ocorrências').fill('3')
  await dialog.getByLabel('Dias até o vencimento').fill('10')
  await dialog.getByLabel('Descrição da linha 1').fill('Mensalidade sintética')
  await dialog.getByLabel('Preço unitário').fill('10,00')

  // Preview shows leap-year month-end dates and exact amounts, and writes nothing.
  await dialog.getByRole('button', { name: 'Pré-visualizar datas e valores' }).click()
  const preview = dialog.getByTestId('recurrence-preview')
  await expect(preview).toBeVisible()
  await expect(dialog.getByText('Nada é emitido, lançado ou pago automaticamente.', { exact: false })).toBeVisible()
  await expect.poll(() => preview.locator('tbody tr').evaluateAll(rows =>
    rows.map(row => row.querySelector('time').dateTime))).toEqual(['2028-01-31', '2028-02-29', '2028-03-31'])
  await expect(preview.locator('tbody tr').first()).toContainText('10,00')
  expect(await snapshot()).toEqual(before)

  // Explicit approval creates only the schedule: no draft, journal or obligation.
  await dialog.getByRole('button', { name: 'Aprovar recorrência' }).click()
  await expect(page.getByTestId('recurrence-status')).toContainText('Recorrência aprovada')
  // Locate the item by its stable template id, never by a state label that changes.
  const approvedList = await request('GET', '/invoice-recurring-templates', 200)
  expect(approvedList.templates).toHaveLength(1)
  const item = panel.getByTestId('recurrence-' + approvedList.templates[0].id)
  await expect(item).toBeVisible()
  await expect(item).toContainText('Ativo')
  await expect(item.getByRole('row')).toHaveCount(4)
  expect(await snapshot()).toEqual(before)

  // Pause, resume and stop, each announced in a live region.
  await item.getByRole('button', { name: 'Pausar' }).click()
  await expect(page.getByTestId('recurrence-status')).toContainText('Recorrência pausada')
  await expect(item).toContainText('Pausada')
  await item.getByRole('button', { name: 'Retomar' }).click()
  await expect(page.getByTestId('recurrence-status')).toContainText('Recorrência retomada')
  await item.getByRole('button', { name: 'Encerrar' }).click()
  const confirm = page.getByRole('dialog', { name: 'Encerrar esta recorrência?' })
  await confirm.getByRole('button', { name: 'Encerrar recorrência' }).click()
  await expect(page.getByTestId('recurrence-status')).toContainText('Recorrência encerrada')
  await expect(item).toContainText('Interrompida')
  await expect(item.getByRole('button', { name: 'Pausar' })).toHaveCount(0)

  // API denials use stable codes and a stopped schedule cannot be revived.
  const list = await request('GET', '/invoice-recurring-templates', 200)
  expect(list.templates).toHaveLength(1)
  const templateId = list.templates[0].id
  expect(list.templates[0].occurrences.map(o => o.status)).toEqual(['cancelled', 'cancelled', 'cancelled'])
  expect(list.templates[0].contactId).toBe(contact.id)
  expect((await request('POST', '/invoice-recurring-templates/' + templateId + '/resume', 409)).error)
    .toBe('recurrence_stopped')
  expect((await request('POST', '/invoice-recurring-templates/preview', 200, {
    kind: 'invoice', contactId: contact.id, country: 'BR', startOn: '2028-01-30', count: 1,
    endOfMonth: 'reject', lines: [{ description: 'x', quantity: 1, unitPriceMinor: 100 }],
  })).occurrences).toHaveLength(1)
  await request('POST', '/invoice-recurring-templates/preview', 422, {
    kind: 'invoice', contactId: contact.id, country: 'BR', startOn: '2028-01-30', count: 2,
    endOfMonth: 'reject', lines: [{ description: 'x', quantity: 1, unitPriceMinor: 100 }],
  })
  expect(await snapshot()).toEqual(before)
})
