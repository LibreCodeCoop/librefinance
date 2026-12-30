// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { readFileSync } from 'node:fs'
import { test, expect } from '@playwright/test'
import { login, makeSpace } from './helpers.mjs'

const file = name => ({ name: name + '.xml', mimeType: 'text/xml', buffer: readFileSync(new URL('../fixtures/supplier-invoices/' + name + '.xml', import.meta.url)) })

test('a supplier invoice is imported once, reviewed, billed as a draft and flagged when cancelled', async ({ page }) => {
  test.setTimeout(240_000)
  await login(page)
  await makeSpace(page, 'organization')
  const id = new URL(page.url()).searchParams.get('spaceId')
  await page.goto('/index.php/apps/librefinance/?spaceId=' + id + '&forceLanguage=pt_BR&view=documents')
  await page.getByTestId('supplier-invoices-open').click()
  const dialog = page.getByTestId('supplier-invoices')
  const input = page.getByTestId('supplier-invoice-file')
  const shot = name => page.screenshot({ path: 'test-results/' + name + '.png', animations: 'disabled' })
  // The list loads again after each step; until then the button does not accept a file.
  const send = async (name, content) => {
    await expect(dialog.getByRole('button', { name: 'Importar um arquivo XML' })).toBeEnabled()
    await input.setInputFiles(content ?? file(name))
  }
  await expect(dialog).toContainText('Nenhuma nota recebida ainda')
  await send('x', { name: 'x.xml', mimeType: 'text/xml', buffer: Buffer.from('<x/>') })
  await expect(dialog).toContainText('Este arquivo não é o XML de uma NF-e ou NFC-e.')
  await send('invoice')
  await expect(dialog).toContainText('Nota importada')
  await expect(dialog.getByTestId('supplier-invoice-lines')).toContainText('Synthetic cable (2.5 M)')
  await expect(dialog.getByTestId('supplier-invoice-lines')).toContainText('Frete, impostos e outros valores da nota')
  await dialog.getByRole('button', { name: 'Cadastrar Synthetic Paper Supplier como fornecedor' }).click()
  await expect(dialog.getByRole('button', { name: 'Cadastrar Synthetic Paper Supplier' })).toHaveCount(0)
  await shot('supplier-invoice-review')
  await dialog.getByRole('button', { name: 'Criar rascunho da conta' }).click()
  await expect(dialog).toContainText('Rascunho de conta criado')
  await dialog.getByRole('button', { name: 'Voltar à lista' }).click()
  await send('invoice')
  await expect(dialog).toContainText('Esta nota já foi importada.')
  await dialog.getByRole('button', { name: 'Voltar à lista' }).click()
  await send('cancellation')
  await expect(dialog).toContainText('Remova ou cancele a conta 123/1 98765432000198')
  await dialog.getByRole('button', { name: 'Voltar à lista' }).click()
  await expect(dialog).toContainText('Cancelada pelo fornecedor')
  await shot('supplier-invoice-list')
  await page.keyboard.press('Escape')
  await expect(page.locator('#lf-invoice-table')).toContainText('123/1 98765432000198')
})
