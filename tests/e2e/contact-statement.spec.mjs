// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { readFileSync } from 'node:fs'
import { test, expect } from '@playwright/test'
import { login, makeSpace, goToView } from './helpers.mjs'

test('shows the statement of a customer and exports it', async ({ page }) => {
  test.setTimeout(180_000)
  await login(page)
  await makeSpace(page, 'organization')
  const api = '/index.php/apps/librefinance/api/spaces/' + new URL(page.url()).searchParams.get('spaceId')
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const post = async (path, data) => {
    const response = await page.request.post(api + path, { headers, data })
    expect(response.status(), path).toBeLessThan(300)
    return response.json()
  }
  const contact = await post('/contacts', { name: 'Cliente do extrato', kind: 'customer', email: 'cliente@example.test' })
  const today = new Date().toISOString().slice(0, 10)
  const invoice = await post('/invoices', { number: 'EXTRATO-1', kind: 'invoice', contactId: contact.id, issueOn: '2026-01-05', dueOn: today,
    country: 'BR', lines: [{ description: 'Serviço', quantity: 1, unitPriceMinor: 12345 }] })
  await post('/invoices/' + invoice.id + '/issue', {})

  await page.reload()
  await goToView(page, 'Clientes e fornecedores')
  await page.getByRole('button', { name: 'Editar Cliente do extrato' }).click()
  await page.getByTestId('statement-open').click()
  const dialog = page.getByTestId('contact-statement')
  await expect(dialog.getByTestId('statement-balance')).toContainText('123,45')
  await expect(dialog).toContainText('EXTRATO-1')
  await expect(dialog).toContainText('cliente@example.test')
  await page.screenshot({ path: 'test-results/contact-statement.png' })

  const [download] = await Promise.all([page.waitForEvent('download'), dialog.getByRole('button', { name: /CSV/ }).click()])
  expect(readFileSync(await download.path(), 'utf8')).toContain('EXTRATO-1')
  const pdf = await page.request.get(new URL(await dialog.getByTestId('statement-pdf').getAttribute('href'), page.url()).href)
  expect(pdf.headers()['content-type']).toContain('application/pdf')
  expect((await pdf.body()).subarray(0, 5).toString()).toBe('%PDF-')
})
