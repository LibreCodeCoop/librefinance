// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { test, expect } from '@playwright/test'
import { labIdentity, login } from './helpers.mjs'

// Links to one record and Talk conversations (#593). The lab does not have Talk: the first part is
// the real app without it, and starting a conversation uses synthetic answers.
const APP = '/index.php/apps/librefinance/'

test('a link opens the record, and a conversation starts with chosen people', async ({ page, request }) => {
  test.setTimeout(180_000)
  const { user, password } = labIdentity()
  const headers = { Authorization: 'Basic ' + Buffer.from(user + ':' + password).toString('base64'), 'OCS-APIREQUEST': 'true' }
  const tag = Date.now().toString(36).toUpperCase()
  const send = async (method, path, data, status) => {
    const response = await request.fetch(APP + 'api/spaces' + path, { method, headers, data })
    expect(response.status()).toBe(status)
    return response.json()
  }
  const { id } = await send('POST', '', { name: 'Records ' + tag, kind: 'organization', currency: 'BRL' }, 201)
  await send('PUT', `/${id}/modules/librefinance_obligations`, { enabled: true }, 200)
  await send('PUT', `/${id}/modules/librefinance_invoicing`, { enabled: true }, 200)
  await send('POST', `/${id}/members`, { uid: 'lfmaintestB', role: 'viewer' }, 200)
  const contact = await send('POST', `/${id}/contacts`, { name: 'Fornecedor sintético', kind: 'both' }, 201)
  const payable = await send('POST', `/${id}/obligations`, { kind: 'payable', description: 'Aluguel sintético', amountMinor: 5000,
    issuedOn: '2026-11-01', dueOn: '2099-01-10', reference: 'RP-' + tag, contactId: contact.id }, 201)
  const invoice = await send('POST', `/${id}/invoices`, { number: 'RI-' + tag, kind: 'invoice', contactId: contact.id, issueOn: '2026-11-20',
    dueOn: '2099-12-20', country: 'BR', lines: [{ description: 'Serviço', quantity: 1, unitPriceMinor: 5000 }] }, 201)

  await login(page)
  await page.goto(`${APP}?view=finance&spaceId=${id}&record=obligation-${payable.id}`)
  const dialog = page.getByRole('dialog', { name: 'Conta a pagar RP-' + tag })
  await expect(dialog).toContainText('A pagar')
  await expect(dialog.getByRole('button', { name: 'Copiar link' })).toBeVisible()
  await expect(dialog.getByRole('button', { name: 'Iniciar uma conversa no Talk' })).toHaveCount(0)
  await expect(page).not.toHaveURL(/record=/)

  await page.goto(`${APP}?view=finance&spaceId=999999&record=obligation-${payable.id}`)
  await expect(page.getByRole('dialog')).toContainText('não existe ou você não tem acesso')

  const conversations = []
  await page.route('**/records/*/conversations', route => {
    if (route.request().method() === 'POST') {
      expect(route.request().postDataJSON()).toEqual({ people: ['lfmaintestB'] })
      conversations.push({ id: 1, url: 'https://cloud.example.org/call/synthetic', createdBy: user, createdAt: 1798000000, people: 2, mine: true })
    }
    return route.fulfill({ json: { canStart: true, url: 'https://cloud.example.org/', conversations } })
  })
  await page.goto(`${APP}?view=documents&spaceId=${id}&record=invoice-${invoice.id}`)
  const details = page.getByRole('dialog', { name: 'Detalhes da fatura' })
  await expect(details).toContainText('RI-' + tag)
  await details.getByText('Link, conversas e cartões').click()
  await details.getByRole('button', { name: 'Iniciar uma conversa no Talk' }).click()
  await details.getByText('lfmaintestB').click()
  await page.setViewportSize({ width: 390, height: 844 })
  await details.getByRole('button', { name: 'Iniciar conversa', exact: true }).scrollIntoViewIfNeeded()
  await page.screenshot({ path: test.info().outputPath('start-conversation.png') })
  await details.getByRole('button', { name: 'Iniciar conversa', exact: true }).click()
  await expect(details.getByRole('link', { name: 'Abrir conversa no Talk' })).toHaveAttribute('href', /call\/synthetic/)
})
