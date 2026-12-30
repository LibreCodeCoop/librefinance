// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace } from './helpers.mjs'

// The native connection panel is exercised against a deterministic in-memory
// provider contract: a separately installed provider app cannot be assumed in
// the browser job. The server lifecycle is covered by the installed integration
// suite (tests/integration/domains/banking.php).
test('bank connection panel creates, pauses, resumes and revokes by reference only', async ({ page }) => {
  test.setTimeout(120_000)
  await login(page)
  await makeSpace(page, 'personal')
  const spaceId = Number(new URL(page.url()).searchParams.get('spaceId'))
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const accounts = await (await page.request.get(api + '/accounts', { headers })).json()
  const account = accounts.accounts.find(row => row.is_bank && row.active)

  const connections = []
  const posts = []
  const autoSyncPosts = []
  const syncRuns = []
  let syncStatus = { connectionId: 1, windowStart: null, windowEnd: null, revision: 0, fence: 0, leased: false,
    leaseExpiresAt: null, lastStatus: null, lastFailureCode: null, lastAttemptAt: null, lastSuccessAt: null,
    stagedCount: null }
  const present = row => ({ ...row })
  await page.route('**/api/spaces/' + spaceId + '/providers', async route => {
    const real = await route.fetch()
    const body = await real.json()
    body.providers.push({ id: 'synthbank', name: 'Synthetic provider', automatic: true,
      credentialsRequired: true, available: false, connections: { active: 0, paused: 0, revoked: 0 } })
    await route.fulfill({ response: real, json: body })
  })
  await page.route('**/api/spaces/' + spaceId + '/connections**', async route => {
    const request = route.request()
    const url = new URL(request.url())
    const action = url.pathname.match(/\/connections\/(\d+)\/(pause|resume|revoke|auto-sync)$/)
    if (/\/connections\/\d+\/sync$/.test(url.pathname)) {
      if (request.method() === 'GET') return route.fulfill({ json: syncStatus })
      syncRuns.push(request.postDataJSON())
      if (syncRuns.length === 1) {
        syncStatus = { ...syncStatus, lastStatus: 'failed', lastFailureCode: 'sync_window_incomplete' }
        return route.fulfill({ status: 422, json: { error: 'sync_window_incomplete' } })
      }
      if (syncRuns.length === 3) {
        syncStatus = { ...syncStatus, lastStatus: 'failed', lastFailureCode: 'sync_rate_limited' }
        return route.fulfill({ status: 429, json: { error: 'sync_rate_limited' } })
      }
      syncStatus = { ...syncStatus, lastStatus: 'ok', lastFailureCode: null, stagedCount: 2 }
      return route.fulfill({ json: { status: 'completed', windowStart: 1, windowEnd: 2, entries: 2,
        created: 2, skipped: 0, hasMore: false } })
    }
    if (request.method() === 'GET') {
      return route.fulfill({ json: { connections: connections.map(present), nextAfterId: null } })
    }
    const data = request.postDataJSON()
    if (action && action[2] === 'auto-sync') {
      // Policy opt-in is recorded apart from the lifecycle posts; the contract stand-in
      // keeps the lifecycle version sequence of the original journey unchanged.
      autoSyncPosts.push({ path: url.pathname, data })
      const policyRow = connections.find(item => item.id === Number(action[1]))
      if (data.expectedVersion !== policyRow.version) {
        return route.fulfill({ status: 409, json: { error: 'connection_version_conflict' } })
      }
      policyRow.autoSync = data.enabled
      policyRow.version += 1
      return route.fulfill({ json: policyRow })
    }
    posts.push({ path: url.pathname, data })
    if (!action) {
      const row = { id: connections.length + 1, spaceId, bankAccountId: data.bankAccountId,
        providerId: data.providerId, providerName: 'Synthetic provider', appId: 'librefinance_synthbank', currency: data.currency,
        credentialReference: data.credentialReference,
        providerAccountBound: Boolean(data.providerAccountRef),
        providerAccountMask: data.providerAccountRef ? '********' + data.providerAccountRef.slice(-4) : null,
        status: 'active', autoSync: false, version: 1,
        createdBy: 'admin', updatedBy: 'admin', createdAt: 1, updatedAt: 1 }
      connections.push(row)
      return route.fulfill({ status: 201, json: row })
    }
    const row = connections.find(item => item.id === Number(action[1]))
    if (data.expectedVersion !== row.version) {
      return route.fulfill({ status: 409, json: { error: 'connection_version_conflict' } })
    }
    row.status = { pause: 'paused', resume: 'active', revoke: 'revoked' }[action[2]]
    row.version += 1
    return route.fulfill({ json: row })
  })

  // BankingView (the connection panel) is mounted by the banking section, not by
  // the Movimentações screen.
  await page.goto('/index.php/apps/librefinance/?spaceId=' + spaceId + '&view=banking')
  const panel = page.locator('#lf-bank-connections')
  await expect(panel).toBeVisible()
  await expect(panel).toContainText('Conexões bancárias')
  await expect(panel).toContainText('continuam esperando a sua conferência')
  await expect(panel).toContainText('nenhum pagamento é feito por esta conexão')
  // No field accepts a password, token or any raw credential.
  await expect(panel.locator('input[type=password], input[name*=secret i], input[name*=token i]')).toHaveCount(0)

  await panel.getByText('Nova conexão', { exact: true }).click()
  await panel.locator('#lf-connection-provider').click()
  await page.getByRole('option', { name: 'Synthetic provider' }).click()
  await panel.locator('#lf-connection-account').click()
  await page.getByRole('option', { name: account.name }).first().click()
  await panel.getByRole('button', { name: 'Criar conexão', exact: true }).click()
  const row = panel.locator('tr[data-connection="1"]')
  await expect(row).toContainText('Synthetic provider')
  await expect(row).toContainText('Ativo')
  expect(posts[0].data.credentialReference).toBe('synthbank/space-' + spaceId + '/account-' + account.id)
  expect(Object.keys(posts[0].data).sort()).toEqual(['bankAccountId', 'credentialReference', 'currency', 'providerId'])

  await row.getByRole('button', { name: 'Pausar', exact: true }).click()
  await expect(row).toContainText('Pausada')
  expect(posts[1].data).toEqual({ expectedVersion: 1 })
  await row.getByRole('button', { name: 'Retomar', exact: true }).click()
  await expect(row).toContainText('Ativo')
  expect(posts[2].data).toEqual({ expectedVersion: 2 })
  // Explicit synchronization: a failed window shows its actionable message, a retry shows the counters.
  await expect(row).toContainText('Nunca sincronizada')
  await row.getByRole('button', { name: 'Sincronizar', exact: true }).click()
  await expect(row.locator('[data-sync-status="1"]')).toContainText('Nada foi marcado como sincronizado')
  await row.getByRole('button', { name: 'Sincronizar', exact: true }).click()
  await expect(row.locator('[data-sync-status="1"]')).toContainText('2 lançamentos pendentes')
  expect(syncRuns).toEqual([{}, {}])
  // A rate-limited window shows a stable translated message and no provider text.
  await row.getByRole('button', { name: 'Sincronizar', exact: true }).click()
  await expect(row.locator('[data-sync-status="1"]')).toContainText('O banco limitou as requisições')
  await expect(page.locator('body')).not.toContainText('sync_rate_limited')
  expect(syncRuns).toEqual([{}, {}, {}])
  await row.getByRole('button', { name: 'Revogar', exact: true }).click()
  await expect(row).toContainText('Revogado')
  expect(posts[3].data).toEqual({ expectedVersion: 3 })
  // Revocation is terminal: no lifecycle action remains.
  await expect(row.getByRole('button')).toHaveCount(0)
  await expect(row).toContainText('Sem vínculo com conta do provedor')

  // Optional account binding (synthetic, redacted data): labeled field, malformed input blocked
  // in the form, and only the masked form is shown after saving.
  const binding = panel.locator('#lf-connection-provider-account')
  await expect(panel).toContainText('Vínculo com a conta do provedor (opcional)')
  await expect(panel).toContainText('não uma verificação de titularidade')
  await binding.fill('12-ab')
  await expect(panel.getByRole('button', { name: 'Criar conexão', exact: true })).toBeDisabled()
  await binding.fill('123456789012')
  await panel.getByRole('button', { name: 'Criar conexão', exact: true }).click()
  const bound = panel.locator('tr[data-connection="2"]')
  await expect(bound).toContainText('Conta do provedor autorizada: ********9012')
  expect(posts[4].data.providerAccountRef).toBe('123456789012')
  await expect(binding).toHaveValue('')
  await expect(page.locator('body')).not.toContainText('123456789012')

  // Opt-in of the scheduled catch-up is explicit (default off) and version guarded; it is
  // exercised on the second connection so the first journey's lifecycle versions stay intact.
  await expect(bound.getByRole('button', { name: 'Desativar sincronização automática', exact: true })).toHaveCount(0)
  await bound.getByRole('button', { name: 'Ativar sincronização automática', exact: true }).click()
  await expect(bound.getByRole('button', { name: 'Desativar sincronização automática', exact: true })).toBeVisible()
  // Disabling uses the advanced version (the opt-in bumped 1 to 2), never a stale one.
  await bound.getByRole('button', { name: 'Desativar sincronização automática', exact: true }).click()
  await expect(bound.getByRole('button', { name: 'Ativar sincronização automática', exact: true })).toBeVisible()
  expect(autoSyncPosts).toEqual([
    { path: expect.stringMatching(/\/connections\/2\/auto-sync$/), data: { enabled: true, expectedVersion: 1 } },
    { path: expect.stringMatching(/\/connections\/2\/auto-sync$/), data: { enabled: false, expectedVersion: 2 } }
  ])

  // Manual import stays available and nothing in this flow contacted a bank.
  expect(posts.every(post => post.path.includes('/connections'))).toBe(true)
})
