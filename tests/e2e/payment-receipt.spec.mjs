// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { test, expect } from '@playwright/test'
import { login, makeSpace, goToView, openMovementAction } from './helpers.mjs'

test('payment receipt: 58 mm and 80 mm layouts, copy mark and non-fiscal notice', async ({ page }) => {
  test.setTimeout(150_000)
  // The print window of the browser cannot be automated: only the request to open it is counted.
  await page.addInitScript(() => {
    window.print = () => { window.top.lfPrints = (window.top.lfPrints || 0) + 1 }
  })
  await login(page)
  await makeSpace(page, 'organization')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const accounts = (await (await page.request.get(api + '/accounts', { headers })).json()).accounts
  const id = code => Number(accounts.find(account => account.code === code).id)
  // A long name with accents, one long word and a large amount.
  const memo = 'Manutenção preventiva e corretiva de equipamentos de refrigeração São João Conceição '
    + 'IDENTIFICADORMUITOLONGOSEMESPACOS1234567890ABCDEFGHIJ'
  const created = await page.request.post(api + '/journals', { headers, data: { debitId: id('1000'), creditId: id('4000'),
    amountMinor: 123456789012, date: '2026-11-21', memo, externalKey: 'e2e-receipt-' + spaceId } })
  expect(created.status()).toBe(201)
  await page.reload()
  await goToView(page, 'Movimentações')
  await openMovementAction(page.getByRole('row').filter({ hasText: 'Manutenção preventiva' }), 'Ver detalhes')
  await page.getByRole('button', { name: 'Imprimir recibo' }).click()

  const dialog = page.getByTestId('payment-receipt')
  const paper = dialog.frameLocator('iframe')
  const fits = () => paper.locator('main').evaluate(main => {
    const right = main.getBoundingClientRect().right + 1
    return [...main.querySelectorAll('*')].every(element => element.getBoundingClientRect().right <= right)
  })
  await expect(paper.getByText('NÃO É DOCUMENTO FISCAL')).toBeVisible()
  await expect(paper.locator('main')).toContainText('1.234.567.890,12')
  await expect(paper.getByText('CÓPIA')).toHaveCount(0)
  expect(await fits()).toBe(true)
  await dialog.locator('iframe').screenshot({ path: 'test-results/receipt-80mm.png' })

  await dialog.getByRole('button', { name: 'Imprimir', exact: true }).click()
  await expect(paper.getByText('CÓPIA')).toBeVisible()
  expect(await page.evaluate(() => window.lfPrints)).toBe(1)

  await dialog.getByText('Configurações de recibo desta gestão').click()
  await dialog.locator('#lf-receipt-paper').click()
  await page.getByRole('option', { name: '58 mm' }).click()
  await dialog.getByLabel('Mensagem de encerramento').fill('Obrigado e volte sempre!')
  await dialog.getByRole('button', { name: 'Salvar configurações' }).click()
  await expect(paper.getByText('Obrigado e volte sempre!')).toBeVisible()
  expect(await fits()).toBe(true)
  await dialog.locator('iframe').screenshot({ path: 'test-results/receipt-58mm.png' })
  await page.screenshot({ path: 'test-results/receipt-dialog.png' })
})
