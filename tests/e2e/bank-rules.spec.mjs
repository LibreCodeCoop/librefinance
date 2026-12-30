// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace, openMovementAction } from './helpers.mjs'

test('a classification rule is tested on past movements and only suggests', async ({ page }) => {
  test.setTimeout(180_000)
  await login(page)
  await makeSpace(page, 'organization')
  const id = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + id
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  async function request(method, path, status, data) {
    const response = await page.request.fetch(api + path, { method, headers, ...(data === undefined ? {} : { data }) })
    expect(response.status(), method + ' ' + path).toBe(status)
    return response.json()
  }
  const chart = (await request('GET', '/accounts', 200)).accounts
  const code = value => chart.find(account => account.code === value)
  const tag = Date.now().toString(36)
  await request('POST', '/categories', 201,
    { code: 'FEE' + tag, name: 'Synthetic fees', kind: 'expense', accountId: code('5000').id })
  await request('POST', '/imports', 201, { bankAccountId: code('1000').id, csv: 'id,date,amount,description\n'
    + 'fee-' + tag + ',2026-12-21,-9.90,TARIFA MENSAL SYNTHETIC\n'
    + 'sale-' + tag + ',2026-12-21,50.00,Synthetic sale\n' })
  const shot = async name => {
    if (process.env.LF_RULES_CAPTURE === '1') await page.screenshot({ path: 'test-results/' + name + '.png', animations: 'disabled' })
  }

  await page.goto('/index.php/apps/librefinance/?spaceId=' + id + '&forceLanguage=pt_BR&view=banking')
  await page.getByTestId('bank-rules-open').click()
  const rules = page.getByTestId('bank-rules')
  await expect(rules).toContainText('Nenhuma regra ainda')
  await rules.getByTestId('bank-rule-new').click()
  const save = rules.getByRole('button', { name: 'Salvar regra' })
  await expect(save).toBeDisabled()
  await rules.locator('#lf-bank-rule-name').fill('Bank fee')
  await rules.locator('#lf-bank-rule-text').fill('tarifa')
  await rules.getByTestId('bank-rule-test').click()
  await expect(rules.getByTestId('bank-rule-tested')).toContainText('1 movimentação serve, das 2 mais recentes.')
  await expect(rules.getByTestId('bank-rule-tested')).toContainText('TARIFA MENSAL SYNTHETIC')
  await rules.locator('#lf-bank-rule-category').click()
  await page.getByRole('option').filter({ hasText: 'Synthetic fees' }).click()
  await shot('bank-rule-form')
  await save.click()
  await expect(rules).toContainText('Regra salva.')
  await expect(rules.locator('[data-rule-id]')).toContainText('contém “tarifa”')
  await shot('bank-rules')
  await rules.getByRole('button', { name: 'Fechar', exact: true }).click()

  // The suggestion names its rule, and nothing is recorded until the person confirms.
  await page.goto('/index.php/apps/librefinance/?spaceId=' + id + '&forceLanguage=pt_BR&view=finance')
  await openMovementAction(page.getByRole('row').filter({ hasText: 'TARIFA MENSAL SYNTHETIC' }), 'Conferir')
  const dialog = page.getByRole('dialog', { name: 'Conferir movimentação', exact: true })
  await expect(dialog.getByTestId('statement-suggestion')).toContainText('A regra “Bank fee” sugere: Synthetic fees')
  await shot('bank-rule-suggestion')
  expect((await request('GET', '/journals', 200)).journals).toHaveLength(0)
  await dialog.getByTestId('statement-suggested-category').click()
  await dialog.getByRole('button', { name: 'Lançar e conferir' }).click()
  await expect(dialog).toHaveCount(0)
  expect((await request('GET', '/journals', 200)).journals).toHaveLength(1)
})
