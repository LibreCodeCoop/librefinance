// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace, goToView } from './helpers.mjs'

// The answer of the sending route is replaced: this spec never reaches an e-mail server.
test('previews an invoice message, shows a failure and holds the reminders', async ({ page }) => {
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
  const contact = await post('/contacts', { name: 'Cliente do e-mail', kind: 'customer', email: 'cliente@example.test' })
  const invoice = await post('/invoices', { number: 'MAIL-E2E-1', kind: 'invoice', contactId: contact.id, issueOn: '2026-12-05',
    dueOn: '2027-01-04', country: 'BR', lines: [{ description: 'Serviço', quantity: 1, unitPriceMinor: 12345 }] })
  await post('/invoices/' + invoice.id + '/issue', {})

  await page.reload()
  await goToView(page, 'Arquivos e número do comprovante')
  const settings = page.getByTestId('mail-settings')
  await expect(settings.getByTestId('reminder-state')).toHaveText('Desligados. Nada é enviado sozinho.')
  await expect(settings.getByRole('button', { name: 'Aprovar lembretes automáticos' })).toHaveCount(0)
  await settings.getByRole('button', { name: 'Salvar' }).click()
  await settings.getByRole('button', { name: 'Aprovar lembretes automáticos' }).click()
  await expect(settings.getByTestId('reminder-state')).toContainText('Ligados, com aprovação de')
  await settings.screenshot({ path: 'test-results/mail-settings.png' })
  await settings.getByRole('button', { name: 'Desligar lembretes' }).click()
  await expect(settings.getByTestId('reminder-state')).toHaveText('Desligados. Nada é enviado sozinho.')

  await page.route('**/invoices/*/mails', route => route.request().method() === 'POST'
    ? route.fulfill({ status: 201, json: { id: 1, status: 'failed', error: 'mail_not_accepted' } }) : route.continue())
  await goToView(page, 'Faturas')
  await page.getByRole('link', { name: 'MAIL-E2E-1' }).click()
  const panel = page.getByTestId('invoice-mail')
  await expect(panel).toContainText('cliente@example.test')
  await panel.getByTestId('invoice-mail-preview').click()
  await expect(panel.getByTestId('invoice-mail-subject')).toContainText('MAIL-E2E-1')
  await expect(panel.getByTestId('invoice-mail-body')).toContainText('04/01/2027')
  await panel.scrollIntoViewIfNeeded()
  await page.screenshot({ path: 'test-results/invoice-mail.png' })
  await panel.getByTestId('invoice-mail-send').click()
  await expect(panel.getByRole('alert')).toContainText('O servidor de e-mail não aceitou a mensagem')
  await expect(panel.getByRole('checkbox', { name: 'O cliente contesta esta fatura' })).toBeEnabled()
  await panel.getByText('O cliente contesta esta fatura').click()
  await expect(panel.getByRole('checkbox', { name: 'O cliente contesta esta fatura' })).toBeChecked()
})
