// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { goToView, login, makeSpace } from './helpers.mjs'

test('accounts receive external codes and a nature on the chart of accounts', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'organization')
  const id = new URL(page.url()).searchParams.get('spaceId')
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const read = async path => {
    const response = await page.request.get('/index.php/apps/librefinance/api/spaces/' + id + path, { headers })
    expect(response.ok(), await response.text()).toBe(true)
    return response.json()
  }
  const total = (await read('/accounts')).accounts.filter(account => account.active && account.kind === 'leaf').length
  await goToView(page, 'Plano de contas')
  await page.getByTestId('account-mappings-open').click()
  const dialog = page.getByRole('dialog', { name: 'Códigos para relatórios contábeis' })
  await expect(dialog.getByTestId('mapping-completeness')).toContainText(`0 de ${total} contas`)

  const row = dialog.locator('[data-account-code="4000"]')
  await expect(row).toContainText('Sem código')
  await row.getByRole('button').click()
  const form = dialog.getByTestId('account-code-form')
  const add = async (code, from) => {
    await form.getByLabel('Código', { exact: true }).fill(code)
    await form.locator('#lf-mapping-from').fill(from)
    await form.getByRole('button', { name: 'Adicionar código' }).click()
  }
  await add('3.01.01', '2020-01-01')
  await expect(dialog.getByTestId('account-codes')).toContainText('3.01.01')
  // One code per day: an overlapping period is explained and nothing is stored.
  await add('3.01.02', '2021-01-01')
  await expect(dialog.getByRole('alert')).toContainText('já tem um código em parte deste período')
  await expect(dialog.getByTestId('account-codes').getByRole('listitem')).toHaveCount(1)

  await dialog.locator('#lf-account-nature').click()
  await page.getByRole('option').filter({ hasText: 'Compensação' }).click()
  await expect.poll(async () => (await read('/accounts')).accounts.find(account => account.code === '4000').nature_override)
    .toBe('memorandum')
  await page.screenshot({ path: 'test-results/account-mappings-account.png', animations: 'disabled' })

  await dialog.getByRole('button', { name: 'Voltar' }).click()
  await expect(dialog.getByTestId('mapping-completeness')).toContainText(`1 de ${total} contas`)
  await expect(row).toContainText('3.01.01')
  await page.screenshot({ path: 'test-results/account-mappings-list.png', animations: 'disabled' })
  await dialog.getByText('Mostrar só contas sem código').click()
  await expect(row).toHaveCount(0)
  await dialog.getByText('Mostrar só contas sem código').click()
  // Before the code starts, the account has none.
  await dialog.locator('#lf-mapping-date').fill('2019-12-31')
  await expect(dialog.getByTestId('mapping-completeness')).toContainText(`0 de ${total} contas`)

  await row.getByRole('button').click()
  await dialog.getByRole('button', { name: 'Remover código 3.01.01' }).click()
  await expect(dialog.getByTestId('account-codes')).toHaveCount(0)
  expect((await read('/account-mappings')).mappings).toEqual([])
})
