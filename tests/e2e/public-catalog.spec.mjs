// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace } from './helpers.mjs'

test('a manager publishes items on a page that visitors read without an account', async ({ page, browser, baseURL }) => {
  test.setTimeout(240_000)
  await login(page)
  await makeSpace(page, 'organization')
  const id = new URL(page.url()).searchParams.get('spaceId')
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  for (const data of [
    { sku: 'S1', name: 'Synthetic notebook', kind: 'product', unitPriceMinor: 999, salePriceMinor: 2590, unitLabel: 'unidade', description: 'Ruled paper, 96 sheets' },
    { sku: 'S2', name: 'Synthetic repair', kind: 'service', unitPriceMinor: 999, description: 'Repair of small devices' },
    { sku: 'S3', name: 'Synthetic secret', kind: 'product', unitPriceMinor: 999 },
  ]) expect((await page.request.post('/index.php/apps/librefinance/api/spaces/' + id + '/items', { headers, data })).ok()).toBe(true)

  await page.goto('/index.php/apps/librefinance/?spaceId=' + id + '&forceLanguage=pt_BR&view=items')
  await page.getByTestId('catalog-page-open').click()
  const dialog = page.getByTestId('catalog-page')
  await dialog.locator('#lf-catalog-title').fill('Loja sintética')
  await dialog.getByText('Mostrar o preço de venda dos itens que têm um').click()
  await dialog.getByRole('button', { name: 'Ligar a página' }).click()
  await expect(dialog).toContainText('A página está ligada')
  await dialog.getByRole('searchbox').fill('synthetic')
  await dialog.getByRole('button', { name: 'Publicar Synthetic notebook' }).click()
  await dialog.getByRole('button', { name: 'Publicar Synthetic repair' }).click()
  await expect(dialog.getByTestId('catalog-published').locator('li')).toHaveCount(2)
  const picture = await page.evaluate(() => {
    const canvas = document.createElement('canvas')
    canvas.width = 320
    canvas.height = 200
    const context = canvas.getContext('2d')
    context.fillStyle = '#2a7f62'
    context.fillRect(0, 0, 320, 200)
    return canvas.toDataURL('image/png').split(',')[1]
  })
  await dialog.getByRole('button', { name: 'Escolher a imagem de Synthetic notebook' }).click()
  await page.getByTestId('catalog-image').setInputFiles({ name: 'x.png', mimeType: 'image/png', buffer: Buffer.from(picture, 'base64') })
  await page.getByRole('dialog').last().getByRole('button', { name: /Usar/ }).last().click()
  await expect(dialog.getByTestId('catalog-published').locator('img')).toHaveCount(1)
  await page.screenshot({ path: 'test-results/public-catalog-settings.png', animations: 'disabled' })
  const link = new URL(await dialog.getByTestId('catalog-link').textContent()).pathname

  const context = await browser.newContext({ baseURL, locale: 'pt-BR', storageState: { cookies: [], origins: [] } })
  const visitor = await context.newPage()
  await visitor.goto(link)
  const main = visitor.getByRole('main')
  await expect(main.getByRole('heading', { name: 'Synthetic notebook' })).toBeVisible()
  await expect(main).toContainText('25,90 por unidade')
  await expect(main).not.toContainText('Synthetic secret')
  await expect.poll(() => main.locator('li img').evaluate(image => image.naturalWidth)).toBeGreaterThan(0)
  await visitor.screenshot({ path: 'test-results/public-catalog-page.png', fullPage: true })
  await main.getByLabel('Mostrar').selectOption('service')
  await main.getByRole('button', { name: 'Buscar' }).click()
  await expect(main.getByRole('heading', { level: 2 })).toHaveText(['Synthetic repair'])
  await visitor.setViewportSize({ width: 360, height: 740 })
  await visitor.goto(link)
  expect(await visitor.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(360)
  await visitor.screenshot({ path: 'test-results/public-catalog-mobile.png' })

  await dialog.getByRole('button', { name: 'Revogar o link' }).click()
  await dialog.getByTestId('catalog-link-confirm').click()
  await expect(dialog).toContainText('Link revogado')
  expect((await visitor.goto(link)).status()).toBe(404)
  await context.close()
})
