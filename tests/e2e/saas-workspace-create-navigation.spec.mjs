// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { test, expect } from '@playwright/test'
import { login, makeSpace, goToView } from './helpers.mjs'

test('a delayed workspace creation respects subsequent browser navigation', async ({ page }) => {
  await login(page)
  const originalName = await makeSpace(page, 'personal')
  await goToView(page, 'Visão geral')
  const original = new URL(page.url())
  await goToView(page, 'Gestões financeiras')
  await page.getByRole('button', { name: 'Nova gestão', exact: true }).click()
  const dialog = page.getByRole('dialog', { name: 'Criar gestão financeira' })
  const newName = 'Synthetic late creation ' + Date.now().toString(36)
  await dialog.getByRole('textbox', { name: 'Nome da gestão' }).fill(newName)
  await page.locator('#lf-space-kind-new').click()
  await page.getByRole('option').nth(2).click()

  let deliver
  let release
  const committed = new Promise(resolve => { deliver = resolve })
  const delayed = new Promise(resolve => { release = resolve })
  await page.route('**/apps/librefinance/api/spaces', async route => {
    if (route.request().method() !== 'POST') return route.continue()
    // Use the real server write; only delay delivery of its response.
    const response = await route.fetch()
    deliver(response.status())
    await delayed
    await route.fulfill({ response })
  })
  try {
    await dialog.getByRole('button', { name: 'Criar gestão independente', exact: true }).click()
    expect(await committed).toBe(201)
    await page.goBack()
    await expect(dialog).toBeHidden()
    await expect(page).toHaveURL(original.href)
    const refreshed = page.waitForResponse(response =>
      response.request().method() === 'GET' && response.url().endsWith('/api/spaces'))
    release()
    expect((await refreshed).status()).toBe(200)
    // Observe the new authorized listing, not just the completion of HTTP.
    await page.locator('#lf-space-select').click()
    await expect(page.getByRole('option').filter({ hasText: newName })).toBeVisible()
    await page.keyboard.press('Escape')
    await expect(page.locator('.lf-context-identity')).toContainText(originalName)
    await expect(page).toHaveURL(original.href)
    await expect(page.getByRole('dialog', { name: 'Cadastrar empresa' })).toHaveCount(0)
    if (process.env.LF_WORKSPACE_CREATE_REVIEW_CAPTURE === '1') {
      await page.locator('.lf-context-identity').screenshot({ path: 'test-results/workspace-create-navigation-history.png' })
    }
  } finally {
    release()
  }
})

test('a delayed workspace creation respects a cancelled and reopened dialog', async ({ page }) => {
  await login(page)
  const originalName = await makeSpace(page, 'personal')
  await goToView(page, 'Visão geral')
  await goToView(page, 'Gestões financeiras')
  const original = new URL(page.url())
  await page.getByRole('button', { name: 'Nova gestão', exact: true }).click()
  const dialog = page.getByRole('dialog', { name: 'Criar gestão financeira' })
  const newName = 'Synthetic late creation ' + Date.now().toString(36)
  await dialog.getByRole('textbox', { name: 'Nome da gestão' }).fill(newName)
  await page.locator('#lf-space-kind-new').click()
  await page.getByRole('option').nth(2).click()

  let deliver
  let release
  const committed = new Promise(resolve => { deliver = resolve })
  const delayed = new Promise(resolve => { release = resolve })
  await page.route('**/apps/librefinance/api/spaces', async route => {
    if (route.request().method() !== 'POST') return route.continue()
    // Use the real server write; only delay delivery of its response.
    const response = await route.fetch()
    deliver(response.status())
    await delayed
    await route.fulfill({ response })
  })
  try {
    await dialog.getByRole('button', { name: 'Criar gestão independente', exact: true }).click()
    expect(await committed).toBe(201)
    await dialog.getByRole('button', { name: 'Cancelar', exact: true }).click()
    await expect(dialog).toBeHidden()
    await page.getByRole('button', { name: 'Nova gestão', exact: true }).click()
    const nextDraft = dialog.getByRole('textbox', { name: 'Nome da gestão' })
    await nextDraft.fill('Synthetic next draft')
    await expect(page).toHaveURL(original.href)
    const refreshed = page.waitForResponse(response =>
      response.request().method() === 'GET' && response.url().endsWith('/api/spaces'))
    release()
    expect((await refreshed).status()).toBe(200)
    // The response belongs to the previous dialog, not to this draft.
    await expect(dialog).toBeVisible()
    await expect(nextDraft).toHaveValue('Synthetic next draft')
    await expect(dialog.getByRole('button', { name: 'Criar gestão independente', exact: true })).toBeEnabled()
    await dialog.getByRole('button', { name: 'Cancelar', exact: true }).click()
    await expect(page.getByRole('list', { name: 'Áreas de minha propriedade' })
      .getByText(newName, { exact: true })).toBeVisible()
    await expect(page.locator('.lf-context-identity')).toContainText(originalName)
    await expect(page).toHaveURL(original.href)
    await expect(page.getByRole('dialog', { name: 'Cadastrar empresa' })).toHaveCount(0)
    if (process.env.LF_WORKSPACE_CREATE_REVIEW_CAPTURE === '1') {
      await page.locator('.lf-context-identity').screenshot({ path: 'test-results/workspace-create-navigation-cancel.png' })
    }
  } finally {
    release()
  }
})

test('the creation dialog offers only server-qualified currencies and submits the explicit choice', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'personal')
  await goToView(page, 'Gestões financeiras')
  await page.getByRole('button', { name: 'Nova gestão', exact: true }).click()
  const dialog = page.getByRole('dialog', { name: 'Criar gestão financeira' })
  const newName = 'Synthetic JPY book ' + Date.now().toString(36)
  await dialog.getByRole('textbox', { name: 'Nome da gestão' }).fill(newName)
  await page.locator('#lf-space-currency-new').click()
  const options = page.getByRole('option')
  await expect(options).toHaveText(['BRL', 'JPY', 'KWD'])
  await options.filter({ hasText: 'JPY' }).click()
  const posted = page.waitForRequest(request =>
    request.method() === 'POST' && request.url().endsWith('/api/spaces'))
  await dialog.getByRole('button', { name: 'Criar gestão independente', exact: true }).click()
  expect((await posted).postDataJSON().currency).toBe('JPY')
  await expect(page.locator('.lf-context-identity')).toContainText(newName)
  if (process.env.LF_WORKSPACE_CREATE_REVIEW_CAPTURE === '1') {
    await page.locator('.lf-context-identity').screenshot({ path: 'test-results/workspace-create-currency.png' })
  }
})

test('managed creation submits the explicit currency, keeps it after a failure and replays the same key', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'personal')
  const env = { id: 'synthetic-currency-environment', name: 'Ambiente M', state: 'active', canManage: true }
  const creates = []
  await page.route('**/apps/librefinance/api/saas/v1/environments', route =>
    route.fulfill({ status: 200, json: { environments: [env], nextCursor: null } }))
  await page.route('**/apps/librefinance/api/saas/v1/environments/*/policies/effective', route =>
    route.fulfill({ status: 200, json: { policies: [] } }))
  await page.route('**/apps/librefinance/api/saas/v1/environments/*/workspaces', route => {
    const request = route.request()
    if (request.method() === 'GET') return route.fulfill({ status: 200, json: { workspaces: [] } })
    if (request.method() !== 'POST') return route.continue()
    creates.push(request.postDataJSON())
    if (creates.length === 1) {
      return route.fulfill({ status: 503, json: { error: 'synthetic_failure' } })
    }
    return route.fulfill({ status: 201, json: {
      id: 911, name: 'Synthetic JPY managed', ownerUid: 'synthetic-owner',
      kind: 'organization', environmentId: env.id,
    } })
  })
  await goToView(page, 'Gestões financeiras')
  const panel = page.locator('.lf-saas-workspaces')
  await panel.getByRole('textbox', { name: 'Nome da gestão' }).fill('Synthetic JPY managed')
  await panel.getByRole('textbox', { name: 'Usuário Nextcloud do proprietário' }).fill('synthetic-owner')
  await page.locator('#lf-saas-new-currency').click()
  await expect(page.getByRole('option')).toHaveText(['BRL', 'JPY', 'KWD'])
  await page.getByRole('option').filter({ hasText: 'JPY' }).click()
  await panel.getByRole('button', { name: 'Revisar criação' }).click()
  const dialog = page.getByRole('dialog', { name: 'Confirmar gestão financeira independente' })
  await expect(dialog).toContainText('JPY')
  await dialog.getByRole('button', { name: 'Criar gestão independente' }).click()
  // Ambiguous failure: the pending JPY choice stays open for a safe retry.
  await expect(dialog.getByRole('alert')).toBeVisible()
  await expect(dialog).toContainText('JPY')
  await dialog.getByRole('button', { name: 'Criar gestão independente' }).click()
  await expect(dialog).toBeHidden()
  expect(creates).toHaveLength(2)
  expect(creates[0].currency).toBe('JPY')
  expect(creates[1].currency).toBe('JPY')
  expect(creates[1].idempotencyKey).toBe(creates[0].idempotencyKey)
  expect(creates[0].idempotencyKey).toMatch(/^[A-Za-z0-9_-]{8,64}$/)
})

test('a delayed workspace list never advertises a false first-run state', async ({ page }) => {
  await login(page)
  const name = await makeSpace(page, 'personal')
  let deliver
  let release
  const requested = new Promise(resolve => { deliver = resolve })
  const delayed = new Promise(resolve => { release = resolve })
  await page.route('**/apps/librefinance/api/spaces', async route => {
    if (route.request().method() !== 'GET') return route.continue()
    const response = await route.fetch()
    deliver(response.status())
    await delayed
    await route.fulfill({ response })
  })
  try {
    await page.reload({ waitUntil: 'domcontentloaded' })
    expect(await requested).toBe(200)
    const shell = page.getByTestId('librefinance-workspace')
    await expect(shell).toBeVisible()
    await expect(shell.getByRole('button', { name: 'Gerenciar ou criar gestões', exact: true })).toHaveCount(0)
    await expect(shell.getByText('Carregando dados financeiros…', { exact: true })).toBeVisible()
    release()
    await expect(page.locator('.lf-context-identity')).toContainText(name)
    await expect(shell).toHaveAttribute('data-modules-loaded', 'true')
    await expect(shell.getByRole('button', { name: 'Gerenciar ou criar gestões', exact: true })).toHaveCount(0)
  } finally {
    release()
  }
})

test('a failed initial workspace list is not an empty list and can be retried', async ({ page }) => {
  await login(page)
  const name = await makeSpace(page, 'personal')
  const listing = '**/apps/librefinance/api/spaces'
  await page.route(listing, async route => {
    if (route.request().method() !== 'GET') return route.continue()
    await route.fulfill({ status: 503, json: { error: 'synthetic_listing_failure' } })
  })
  await page.reload()
  const shell = page.getByTestId('librefinance-workspace')
  await expect(shell.getByRole('alert')).toContainText('O serviço está temporariamente indisponível. Tente novamente em instantes.')
  await expect(shell.getByRole('alert')).not.toContainText('synthetic_listing_failure')
  await expect(shell.getByRole('button', { name: 'Gerenciar ou criar gestões', exact: true })).toHaveCount(0)
  await page.unroute(listing)
  await shell.getByRole('button', { name: 'Atualizar dados', exact: true }).click()
  await expect(page.locator('.lf-context-identity')).toContainText(name)
  await expect(shell).toHaveAttribute('data-modules-loaded', 'true')
  await expect(shell.getByText('synthetic_listing_failure', { exact: true })).toHaveCount(0)
})
