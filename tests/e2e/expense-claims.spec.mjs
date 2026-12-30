// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { test, expect } from '@playwright/test'
import { login, makeSpace, goToView, userApiContext } from './helpers.mjs'

test('expense claim: receipt from Files, no approval of the own claim, review of another person', async ({ page, playwright }) => {
  test.setTimeout(150_000)
  await login(page)
  await makeSpace(page, 'organization')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const receipt = 'lf-e2e-recibo-' + Date.now()
  const dav = '/remote.php/dav/files/lfmaintestA/' + receipt + '.txt'
  expect((await page.request.put(dav, { headers, data: 'recibo sintético ' + receipt })).status()).toBe(201)
  const member = await userApiContext(playwright, page, 'lfmaintestB')
  try {
    // An own claim, with the receipt chosen in the Files picker.
    await goToView(page, 'Reembolsos')
    await expect(page.getByText('Nada aguardando análise')).toBeVisible()
    await page.getByRole('button', { name: 'Novo pedido' }).click()
    const form = page.getByTestId('expense-form')
    await form.getByLabel('Para que é o dinheiro').fill('Visita ao cliente')
    await form.getByLabel('Descrição').fill('Táxi')
    await form.getByLabel('Valor').fill('42,10')
    await form.getByRole('button', { name: 'Anexar comprovante dos Arquivos' }).click()
    const picker = page.getByRole('dialog', { name: 'Selecionar o comprovante' })
    await picker.getByText(receipt).first().click()
    await picker.getByRole('button', { name: 'Usar este arquivo' }).click()
    await expect(form.getByText(receipt + '.txt')).toBeVisible()
    await page.screenshot({ path: 'test-results/expense-form.png' })
    await form.getByRole('button', { name: 'Salvar rascunho' }).click()
    const detail = page.getByTestId('expense-detail')
    await expect(detail.getByRole('link', { name: receipt + '.txt' })).toBeVisible()
    await detail.getByRole('button', { name: 'Enviar para análise' }).click()
    await expect(detail.getByTestId('expense-status')).toHaveText('Aguardando conferência')
    await expect(detail.getByRole('button', { name: 'Aprovar' })).toHaveCount(0)
    await page.getByRole('dialog').getByRole('button', { name: 'Fechar' }).click()

    // The claim of somebody else, without a receipt, is reviewed and becomes a bill.
    expect((await page.request.post(api + '/members', { headers, data: { uid: 'lfmaintestB', role: 'viewer' } })).status()).toBe(200)
    const created = await member.post(api + '/expense-claims', { data: { kind: 'expense', title: 'Almoço da equipe',
      items: [{ spentOn: '2026-01-15', description: 'Almoço', amountMinor: 8800, fileId: null }] } })
    expect(created.status()).toBe(201)
    const claim = await created.json()
    expect((await member.post(api + '/expense-claims/' + claim.id + '/submit', { data: { expectedVersion: 1 } })).status()).toBe(200)
    await page.reload()
    await page.getByTestId('expense-list').getByRole('link', { name: 'Almoço da equipe' }).click()
    await expect(detail.getByTestId('expense-items')).toContainText('Sem comprovante')
    await detail.getByRole('button', { name: 'Aprovar' }).click()
    await expect(detail.getByTestId('expense-decision')).toContainText('88,00')
    await page.screenshot({ path: 'test-results/expense-review.png' })
    await detail.getByRole('button', { name: 'Confirmar' }).click()
    await expect(detail.getByTestId('expense-status')).toHaveText('Aprovado')
    const bills = (await (await page.request.get(api + '/obligations?kind=payable', { headers })).json()).obligations
    expect(bills.map(bill => Number(bill.amount_minor))).toEqual([8800])
  } finally {
    await page.request.delete(dav, { headers })
    await page.request.delete(api + '/members/lfmaintestB', { headers })
    await member.dispose()
  }
})
