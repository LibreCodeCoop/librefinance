// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace } from './helpers.mjs'

test('releasing a bank match needs a reason, restores pending and allows a rematch without changing the ledger', async ({ page }) => {
  test.setTimeout(120_000)
  await login(page)
  await makeSpace(page, 'personal')
  const id = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + id
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  async function request(method, path, status, data) {
    const response = await page.request.fetch(api + path, {
      method, headers, ...(data === undefined ? {} : { data }),
    })
    expect(response.status(), method + ' ' + path).toBe(status)
    return response.json()
  }
  const chart = (await request('GET', '/accounts', 200)).accounts
  const bank = chart.find(a => a.code === '1000')
  const income = chart.find(a => a.code === '4000')
  const tag = Date.now().toString(36)
  const journal = await request('POST', '/journals', 201, {
    debitId: bank.id, creditId: income.id, amountMinor: 4321, memo: 'Synthetic release journal',
    date: '2026-11-20', externalKey: 'release-' + tag,
  })
  await request('POST', '/imports', 201, {
    bankAccountId: bank.id,
    csv: 'id,date,amount,description\nrelease-' + tag + ',2026-11-20,43.21,Synthetic release evidence\n',
  })
  const statement = await request('GET', '/transactions', 200)
  const target = statement.transactions.find(row => row.external_id === 'release-' + tag)
  await request('POST', '/transactions/' + target.id + '/match', 200, { journalId: journal.id })
  const ledgerBefore = JSON.stringify([await request('GET', '/journals', 200), await request('GET', '/accounts', 200)])

  const releases = []
  page.on('request', r => {
    if (r.method() === 'POST' && r.url().includes('/transactions/' + target.id + '/release-match')) releases.push(r)
  })
  await page.goto('/index.php/apps/librefinance/?spaceId=' + id + '&forceLanguage=pt_BR&view=banking')
  const row = page.getByRole('row').filter({ hasText: 'Synthetic release evidence' })
  await expect(row.getByText('Conciliada', { exact: true })).toBeVisible()
  await row.getByRole('button', { name: 'Desfazer conciliação do movimento ' + target.id, exact: true }).click()
  const dialog = page.getByRole('dialog', { name: 'Desfazer conciliação', exact: true })
  await expect(dialog).toBeVisible()
  const confirm = dialog.getByRole('button', { name: 'Desfazer conciliação', exact: true })
  const reason = dialog.getByRole('textbox', { name: 'Motivo para desfazer' })

  // A reason is required: blank text never reaches the server.
  await expect(confirm).toBeDisabled()
  await reason.fill('   ')
  await expect(confirm).toBeDisabled()
  expect(releases).toHaveLength(0)
  await dialog.getByRole('button', { name: 'Cancelar', exact: true }).click()
  await expect(dialog).toHaveCount(0)
  expect((await request('GET', '/transactions?status=matched', 200)).transactions.map(r => r.id)).toContain(target.id)

  // Success path.
  await row.getByRole('button', { name: 'Desfazer conciliação do movimento ' + target.id, exact: true }).click()
  await expect(dialog).toBeVisible()
  await reason.fill('Conciliado com o lançamento errado')
  await expect(confirm).toBeEnabled()
  await confirm.click()
  await expect(dialog).toHaveCount(0)
  expect(releases).toHaveLength(1)
  await expect(row.getByText('Pendente')).toBeVisible()
  await expect(row.getByRole('button', { name: 'Conciliar movimento ' + target.id, exact: true })).toBeVisible()
  const pending = (await request('GET', '/transactions?status=pending', 200)).transactions
    .find(r => r.id === target.id)
  expect(pending.status).toBe('pending')
  expect(pending.matched_journal_id).toBeNull()

  // No journal entry, posting or balance changed.
  expect(JSON.stringify([await request('GET', '/journals', 200), await request('GET', '/accounts', 200)])).toBe(ledgerBefore)

  // A repeated release is refused and the item can be matched to the correct journal.
  await request('POST', '/transactions/' + target.id + '/release-match', 409, { reason: 'Nova tentativa', expectedJournalId: journal.id })
  const rematched = await request('POST', '/transactions/' + target.id + '/match', 200, { journalId: journal.id })
  expect(rematched.status).toBe('matched')
  // A stale confirmation for another journal never undoes the new match.
  await request('POST', '/transactions/' + target.id + '/release-match', 409, { reason: 'Confirmação antiga', expectedJournalId: journal.id + 1 })
  expect((await request('GET', '/transactions?status=matched', 200)).transactions.map(r => r.id)).toContain(target.id)
  await page.reload()
  await expect(page.getByRole('row').filter({ hasText: 'Synthetic release evidence' }).getByText('Conciliada', { exact: true })).toBeVisible()
  expect(JSON.stringify([await request('GET', '/journals', 200), await request('GET', '/accounts', 200)])).toBe(ledgerBefore)
})
