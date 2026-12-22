// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace } from './helpers.mjs'

test('categories open in place as one tree and what was just saved is in sight', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'organization')
  const id = new URL(page.url()).searchParams.get('spaceId')
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const api = '/index.php/apps/librefinance/api/spaces/' + id
  const chart = await (await page.request.get(api + '/accounts', { headers })).json()
  const expense = chart.accounts.find(account => account.code === '5000').id
  let sequence = 0
  const category = async (name, parentId, color) => {
    const response = await page.request.post(api + '/categories', { headers, data: { code: 'TREE_' + sequence++, name,
      kind: 'expense', color, ...(parentId ? { parentId } : { accountId: expense }) } })
    expect(response.ok(), await response.text()).toBe(true)
    return (await response.json()).id
  }
  const cooperative = await category('Cooperado', null, '#43A047')
  // Imported names may already carry the whole path.
  const production = await category('Cooperado > Produção', cooperative, '#43A047')
  await category('Cooperado > Produção > Plano de saúde', production, '#E53935')
  await category('Capacitação', cooperative, '#1E88E5')
  await category('Impostos', null, '#FB8C00')

  await page.goto('/index.php/apps/librefinance/?forceLanguage=pt_BR&spaceId=' + id + '&view=categories')
  const rows = page.locator('tr[data-depth]')
  const tree = async () => rows.evaluateAll(list => list.map(row =>
    row.dataset.depth + ' ' + row.querySelector('.lf-category__name').textContent.trim()))
  await expect(rows.first()).toBeVisible()
  // It starts closed, with only the topmost categories.
  const closed = await tree()
  expect(closed).toEqual(expect.arrayContaining(['0 Cooperado', '0 Impostos']))
  expect(closed.every(row => row.startsWith('0 '))).toBe(true)
  await expect(page.getByRole('button', { name: 'Expandir Impostos' })).toHaveCount(0)

  const open = page.getByRole('button', { name: 'Expandir Cooperado', exact: true })
  await expect(open).toHaveAttribute('aria-expanded', 'false')
  await open.press('Enter')
  const at = closed.indexOf('0 Cooperado')
  await expect.poll(async () => (await tree()).slice(at, at + 3)).toEqual(['0 Cooperado', '1 Capacitação', '1 Produção'])
  // The name is a target too.
  await rows.getByText('Produção', { exact: true }).click()
  await expect.poll(async () => (await tree()).slice(at, at + 4))
    .toEqual(['0 Cooperado', '1 Capacitação', '1 Produção', '2 Plano de saúde'])
  await expect(rows.filter({ hasText: 'Plano de saúde' })).toContainText('Dentro de Produção')

  await page.getByRole('button', { name: 'Recolher Cooperado', exact: true }).click()
  await expect.poll(tree).toEqual(closed)

  await page.getByRole('button', { name: 'Nova categoria' }).click()
  const dialog = page.getByRole('dialog', { name: 'Cadastrar categoria' })
  await dialog.getByRole('textbox', { name: 'Nome da categoria' }).fill('Ajuda de custo')
  await dialog.locator('#lf-category-kind').click()
  await page.getByRole('option', { name: 'Despesa', exact: true }).click()
  await dialog.locator('#lf-category-parent').click()
  await page.getByRole('option', { name: 'Cooperado › Produção', exact: true }).click()
  await dialog.getByRole('button', { name: 'Salvar categoria' }).click()
  await expect(dialog).toHaveCount(0)
  await expect(rows.filter({ hasText: 'Ajuda de custo' })).toHaveAttribute('data-depth', '2')

  await page.getByRole('button', { name: 'Recolher tudo' }).click()
  await expect.poll(tree).toEqual(closed)
  await page.getByRole('button', { name: 'Expandir tudo' }).click()
  await expect(rows.filter({ hasText: 'Plano de saúde' })).toBeVisible()
})
