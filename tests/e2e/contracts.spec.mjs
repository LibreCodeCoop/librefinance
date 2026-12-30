// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { test, expect } from '@playwright/test'
import { login, makeSpace, goToView } from './helpers.mjs'

test('contract: register, put in force, amend by a percentage, suspend and end', async ({ page }) => {
  test.setTimeout(150_000)
  await login(page)
  await makeSpace(page, 'organization')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const contact = await page.request.post(api + '/contacts', { headers, data: { name: 'Cliente de contrato sintético', kind: 'both' } })
  expect(contact.status()).toBe(201)
  const read = async path => (await page.request.get(api + path, { headers })).json()

  await page.reload()
  await goToView(page, 'Contratos')
  await expect(page.getByText('Nenhum contrato ainda')).toBeVisible()
  await page.getByRole('button', { name: 'Novo contrato' }).click()
  const form = page.getByTestId('contract-form')
  await form.getByLabel('Número do contrato').fill('CT-2040/01')
  await form.locator('#lf-contract-contact').click()
  await page.getByRole('option').filter({ hasText: 'Cliente de contrato sintético' }).click()
  await form.getByLabel('Do que se trata').fill('Suporte mensal')
  await form.getByLabel('Data de início').fill('2040-01-01')
  await form.getByLabel('Data de término (vazio quando não tem)').fill('2040-03-31')
  await form.getByLabel('Primeira data de cobrança').fill('2040-01-10')
  await form.getByLabel('País (ISO 2, obrigatório)').fill('BR')
  await form.getByLabel('Descrição da linha 1').fill('Suporte')
  await form.getByLabel('Preço unitário').fill('100,00')
  await form.getByRole('button', { name: 'Salvar contrato' }).click()

  // The registered contract opens as a draft: nothing is billed before the approval.
  const detail = page.getByTestId('contract-detail')
  await expect(detail.getByTestId('contract-status')).toHaveText('Rascunho')
  expect((await read('/invoice-recurring-templates')).templates).toHaveLength(0)
  await detail.getByRole('button', { name: 'Colocar em vigor' }).click()
  await expect(detail.getByTestId('contract-billing-preview').locator('tbody tr')).toHaveCount(3)
  await detail.getByRole('button', { name: 'Confirmar' }).click()
  await expect(detail.getByTestId('contract-status')).toHaveText('Em vigor')
  await expect(detail.getByTestId('contract-totals')).toContainText('300,00')

  // The adjustment is reviewed before it is approved and changes only the later periods.
  await detail.getByRole('button', { name: 'Registrar aditivo' }).click()
  const amendment = page.getByTestId('contract-amendment')
  await amendment.getByLabel('Vale a partir de').fill('2040-02-01')
  await amendment.getByLabel('Percentual (por exemplo 4,62)').fill('4,62')
  await amendment.getByLabel('Motivo').fill('Reajuste anual')
  await amendment.getByRole('button', { name: 'Pré-visualizar a mudança' }).click()
  const preview = page.getByTestId('contract-amendment-preview')
  await expect(preview.locator('tbody tr')).toHaveCount(2)
  await expect(preview.locator('tbody tr').first()).toContainText('104,62')
  await page.getByRole('button', { name: 'Aprovar aditivo' }).click()
  await expect(detail.getByTestId('contract-totals')).toContainText('309,24')
  await expect(detail.getByTestId('contract-periods').locator('tbody tr').first()).toContainText('100,00')
  await detail.getByText('Histórico').click()
  await expect(detail.getByTestId('contract-history')).toContainText('4,62%')
  await page.screenshot({ path: 'test-results/contract-detail.png' })

  await detail.getByRole('button', { name: 'Suspender' }).click()
  await detail.getByLabel('Motivo').fill('Pausa combinada')
  await detail.getByRole('button', { name: 'Confirmar' }).click()
  await expect(detail.getByTestId('contract-status')).toHaveText('Suspenso')
  await detail.getByRole('button', { name: 'Encerrar' }).click()
  await detail.getByLabel('Motivo').fill('Fim do serviço')
  await detail.getByRole('button', { name: 'Confirmar' }).click()
  await expect(detail.getByTestId('contract-status')).toHaveText('Encerrado')
  const [template] = (await read('/invoice-recurring-templates')).templates
  expect(template.status).toBe('stopped')
  await page.getByRole('dialog').getByRole('button', { name: 'Fechar' }).click()
  await expect(page.getByTestId('contract-list')).toContainText('CT-2040/01')
  await page.screenshot({ path: 'test-results/contract-list.png' })
})
