// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace } from './helpers.mjs'

test('contacts come from a CSV after a preview, and look-alikes wait for a choice', async ({ page }) => {
  test.setTimeout(180_000)
  await login(page)
  await makeSpace(page, 'organization')
  const id = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + id
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const contacts = async () => (await (await page.request.get(api + '/contacts', { headers })).json()).contacts
  expect((await page.request.post(api + '/contacts', { headers, data: { name: 'Synthetic Ana', kind: 'customer', email: 'old@example.org' } })).status()).toBe(201)
  await page.goto('/index.php/apps/librefinance/?spaceId=' + id + '&forceLanguage=pt_BR&view=contacts')
  await page.getByTestId('record-sheet-open').click()
  const dialog = page.getByTestId('record-import')
  const shot = async name => {
    if (process.env.LF_IMPORT_CAPTURE === '1') await page.screenshot({ path: 'test-results/' + name + '.png', animations: 'disabled' })
  }
  await expect(dialog.getByTestId('record-export')).toHaveAttribute('href', /record-exports\/contacts$/)
  await shot('record-import-start')

  await dialog.getByTestId('record-import-file').setInputFiles({ name: 'contatos.csv', mimeType: 'text/csv',
    buffer: Buffer.from('Nome;E-mail;CPF\nJoão Sintético;joao@example.org;00123456000109\nSynthetic Ana;new@example.org;\nBad;x;\n') })
  await expect(dialog.getByTestId('record-import-totals')).toContainText('Novas: 1')
  await expect(dialog.locator('[data-import-row="3"]')).toContainText('mesmo nome')
  await expect(dialog.locator('[data-import-row="4"]')).toContainText('E-mail')
  expect(await contacts()).toHaveLength(1)
  await dialog.getByRole('button', { name: 'Atualizar todos os parecidos' }).click()
  await expect(dialog.locator('[data-import-row="3"]')).toContainText('new@example.org')
  await shot('record-import-preview')
  await dialog.getByTestId('record-import-confirm').click()
  await expect(dialog.getByTestId('record-import-result')).toContainText('Criado: 1')
  await expect(dialog.getByTestId('record-import-result')).toContainText('Atualizado: 1')
  await expect(dialog.getByTestId('record-import-result')).toContainText('Recusado: 1')
  await shot('record-import-result')
  await dialog.getByRole('button', { name: 'Concluir' }).click()
  await expect(page.getByText('João Sintético')).toBeVisible()
  const saved = await contacts()
  expect(saved).toHaveLength(2)
  expect(saved.find(contact => contact.name === 'João Sintético').tax_id).toBe('00123456000109')
  expect(saved.find(contact => contact.name === 'Synthetic Ana').email).toBe('new@example.org')
})
