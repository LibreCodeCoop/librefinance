// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace, goToView } from './helpers.mjs'

test('makes, downloads and versions the PDF of a sale', async ({ page }) => {
  test.setTimeout(180_000)
  await login(page)
  await makeSpace(page, 'organization')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const post = async (path, data) => {
    const response = await page.request.post(api + path, { headers, data })
    expect(response.status(), path).toBeLessThan(300)
    return response.json()
  }
  await post('/companies', { legalName: 'Emissora sintética', country: 'BR', taxId: null })
  const contact = await post('/contacts', { name: 'Cliente do PDF', kind: 'customer' })
  const invoice = await post('/invoices', { number: 'PDF-E2E-1', kind: 'invoice', contactId: contact.id, issueOn: '2026-12-05',
    dueOn: '2027-01-04', country: 'BR', lines: [{ description: 'Serviço', quantity: 2, unitPriceMinor: 12345 }] })

  // Settings: a wrong IBAN is explained, a right one is saved.
  await page.reload()
  await goToView(page, 'Arquivos e número do comprovante')
  const settings = page.getByTestId('document-settings')
  await settings.getByLabel('IBAN').fill('GB82WEST12345698765433')
  await settings.getByRole('button', { name: 'Salvar' }).click()
  await expect(settings.getByRole('alert')).toContainText('O IBAN não é válido')
  await settings.getByLabel('IBAN').fill('GB82WEST12345698765432')
  await settings.getByRole('button', { name: 'Salvar' }).click()
  await expect(settings.getByRole('status')).toContainText('Configurações de documentos salvas')
  await expect(settings.getByLabel('IBAN')).toHaveValue('GB82 WEST 1234 5698 7654 32')
  await settings.screenshot({ path: 'test-results/document-settings.png' })

  await goToView(page, 'Faturas')
  const open = () => page.getByRole('link', { name: 'PDF-E2E-1' }).click()
  await open()
  const panel = page.getByTestId('invoice-pdf')
  const preview = await panel.getByTestId('invoice-pdf-preview').getAttribute('href')
  const draft = await page.request.get(preview)
  expect(draft.headers()['content-type']).toContain('application/pdf')
  await expect(panel.getByTestId('invoice-pdf-make')).toHaveCount(0)

  await post('/invoices/' + invoice.id + '/issue', {})
  await page.reload()
  await goToView(page, 'Faturas')
  await open()
  await panel.getByTestId('invoice-pdf-make').click()
  await expect(panel.getByRole('status')).toContainText('A versão 1 está pronta')
  const download = page.waitForEvent('download')
  await panel.getByRole('link', { name: 'Versão 1' }).click()
  expect((await download).suggestedFilename()).toMatch(/PDF-E2E-1.*\.pdf$/)
  await panel.getByTestId('invoice-pdf-make').click()
  await expect(panel.getByRole('status')).toContainText('Nada mudou desde a versão 1')
  await panel.locator('#lf-invoice-pdf-language').click()
  await page.getByRole('option', { name: 'English' }).click()
  await panel.getByText('Sempre usar este idioma para este cliente').click()
  await panel.getByTestId('invoice-pdf-make').click()
  await expect(panel.getByTestId('invoice-pdf-version')).toHaveCount(2)
  await expect(panel.getByTestId('invoice-pdf-version').first()).toContainText('English')
  await panel.scrollIntoViewIfNeeded()
  await page.screenshot({ path: 'test-results/invoice-pdf.png' })
})
