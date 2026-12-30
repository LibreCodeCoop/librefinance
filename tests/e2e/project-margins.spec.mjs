// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace } from './helpers.mjs'

test('a sale is divided among projects and the margin report shows what is missing', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'organization')
  const id = new URL(page.url()).searchParams.get('spaceId')
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const app = '/index.php/apps/librefinance/api/spaces/' + id
  const call = async (method, path, data) => {
    const response = await page.request[method](app + path, { headers, ...(data ? { data } : {}) })
    expect(response.ok(), await response.text()).toBe(true)
    return response.json()
  }
  const project = await call('post', '/dimensions', { code: 'project', label: 'Projeto' })
  for (const name of ['Alfa', 'Beta']) await call('post', '/dimensions/' + project.id + '/values', { code: name.toLowerCase(), label: name })
  const contact = await call('post', '/contacts', { name: 'Cliente Exemplo', kind: 'customer' })
  const today = new Date().toISOString().slice(0, 10)
  const sale = await call('post', '/invoices', { contactId: contact.id, issueOn: today, dueOn: today, country: 'BR', number: 'P-1', kind: 'invoice',
    lines: [{ description: 'Serviço', quantity: 1, unitPriceMinor: 100001 }] })
  await call('post', '/invoices/' + sale.id + '/issue', {})

  await page.goto('/index.php/apps/librefinance/?forceLanguage=pt_BR&spaceId=' + id + '&view=invoices')
  await page.getByRole('row').filter({ hasText: 'P-1' }).getByText('P-1').first().click()
  const split = page.getByTestId('invoice-split')
  await split.getByText('Projetos e dimensões').click()
  const choose = async (row, name, amount) => {
    await split.locator('#lf-split-value-' + row).click()
    await page.getByRole('option').filter({ hasText: name }).click()
    await split.getByRole('textbox', { name: 'Valor' }).nth(row).fill(amount)
  }
  await choose(0, 'Alfa', '400,00')
  await expect(split.getByTestId('invoice-split-save')).toBeDisabled()
  await split.getByRole('button', { name: 'Adicionar valor' }).click()
  await choose(1, 'Beta', '600,01')
  if (process.env.LF_E2E_SHOTS) await page.screenshot({ path: process.env.LF_E2E_SHOTS + '/document-split.png' })
  await split.getByTestId('invoice-split-save').click()
  await expect.poll(async () => (await call('get', '/invoices/' + sale.id + '/split')).parts.length).toBe(2)

  await page.goto('/index.php/apps/librefinance/?forceLanguage=pt_BR&spaceId=' + id + '&view=reports')
  await page.getByRole('button', { name: /Margem por projeto/ }).click()
  const row = page.getByTestId('project-margin-row').filter({ hasText: 'Beta' })
  await expect(row).toContainText('600,01')
  await expect(row).toContainText('Nenhum custo registrado')
  if (process.env.LF_E2E_SHOTS) await page.screenshot({ path: process.env.LF_E2E_SHOTS + '/project-margin.png' })
})
