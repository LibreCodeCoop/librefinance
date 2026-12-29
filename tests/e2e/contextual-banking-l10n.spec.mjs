// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace, userApiContext, openListFilter, removeListFilter } from './helpers.mjs'

test('contextual bank statement localizes import and preserves exact evidence across languages', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'personal')
  const id = new URL(page.url()).searchParams.get('spaceId')
  const url = '/index.php/apps/librefinance/?spaceId=' + id + '&view=banking&forceLanguage='
  await page.goto(url + 'en')
  await expect(page.getByRole('heading', { name: 'Account statement', exact: true })).toBeVisible()
  await expect(page.getByText('No movements imported', { exact: true })).toBeVisible()
  await page.getByRole('button', { name: 'Import statement', exact: true }).click()
  const dialog = page.getByRole('dialog', { name: 'Import bank statement' })
  await expect(dialog.getByRole('button', { name: 'Preview statement' })).toBeDisabled()
  const description = 'Synthetic bank evidence ' + Date.now().toString(36)
  const date = '2026-11-20'
  await dialog.locator('input[type=file]').setInputFiles({
    name: 'synthetic.csv', mimeType: 'text/csv',
    buffer: Buffer.from('id,date,amount,description\nsynthetic-locale,' + date + ',-14.27,' + description + '\n'),
  })
  await expect(dialog.getByText('synthetic.csv', { exact: true })).toBeVisible()
  const imported = page.waitForResponse(r => r.request().method() === 'POST' && /\/imports$/.test(r.url()))
  await dialog.getByRole('button', { name: 'Preview statement' }).click()
  await expect(dialog.getByRole('region', { name: 'Statement import preview' })).toBeVisible()
  await dialog.getByRole('button', { name: 'Confirm import', exact: true }).click()
  const response = await imported
  expect(response.status()).toBe(201)
  expect((await response.json()).imported).toBe(1)
  await expect(dialog).toHaveCount(0)
  const row = page.getByRole('row').filter({ hasText: description })
  await expect(row).toHaveCount(1)
  await expect(row.locator('time')).toHaveAttribute('datetime', date)
  await expect(row).toContainText('Pending')
  const amount = await row.locator('.lf-numeric').innerText()
  await page.goto(url + 'pt_BR')
  await expect(page.getByRole('heading', { name: 'Extrato da conta', exact: true })).toBeVisible()
  await expect(row).toHaveCount(1)
  await expect(row.locator('time')).toHaveAttribute('datetime', date)
  await expect(row.locator('.lf-numeric')).toHaveText(amount)
  await expect(row).toContainText('A conferir')
  const stored = await page.request.get('/index.php/apps/librefinance/api/spaces/' + id + '/transactions', {
    headers: { requesttoken: await page.evaluate(() => OC.requestToken) },
  })
  expect(stored.status()).toBe(200)
  const rows = (await stored.json()).transactions.filter(item => item.description === description)
  expect(rows).toHaveLength(1)
  expect(rows[0]).toMatchObject({ amount_minor: -1427, booking_date: date, status: 'pending' })
})

test('statement period filters imported evidence without changing the ledger', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'personal')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  await page.goto('/index.php/apps/librefinance/?spaceId=' + spaceId + '&view=banking&forceLanguage=en')
  await expect(page.getByRole('heading', { name: 'Account statement', exact: true })).toBeVisible()
  await page.getByRole('button', { name: 'Import statement', exact: true }).click()
  const dialog = page.getByRole('dialog', { name: 'Import bank statement' })
  const suffix = Date.now().toString(36)
  const firstDescription = 'Synthetic earlier ' + suffix
  const secondDescription = 'Synthetic later ' + suffix
  const csv = 'id,date,amount,description\n'
    + 'earlier-' + suffix + ',2026-11-20,-14.27,' + firstDescription + '\n'
    + 'later-' + suffix + ',2026-11-21,15.50,' + secondDescription + '\n'
  await dialog.locator('input[type=file]').setInputFiles({
    name: 'period.csv', mimeType: 'text/csv', buffer: Buffer.from(csv),
  })
  const imported = page.waitForResponse(r => r.request().method() === 'POST' && /\/imports$/.test(r.url()))
  await dialog.getByRole('button', { name: 'Preview statement' }).click()
  await expect(dialog.getByRole('region', { name: 'Statement import preview' })).toBeVisible()
  await dialog.getByRole('button', { name: 'Confirm import', exact: true }).click()
  const response = await imported
  expect(response.status()).toBe(201)
  expect((await response.json()).imported).toBe(2)
  await expect(dialog).toHaveCount(0)
  const first = page.getByRole('row').filter({ hasText: firstDescription })
  const second = page.getByRole('row').filter({ hasText: secondDescription })
  await expect(first).toHaveCount(1)
  await expect(second).toHaveCount(1)
  const period = await openListFilter(page, 'lf-bank', 'period', 'Period')
  const from = period.getByLabel('From', { exact: true })
  const through = period.getByLabel('Through', { exact: true })
  const apply = period.getByRole('button', { name: 'Apply period', exact: true })
  await from.fill('2026-11-21')
  await through.fill('2026-11-20')
  await expect(apply).toBeDisabled()
  await through.fill('2026-11-21')
  await expect(first).toHaveCount(1)
  await expect(second).toHaveCount(1)
  await apply.click()
  await expect(first).toHaveCount(0)
  await expect(second).toHaveCount(1)
  await expect(second).toContainText('Pending')
  // An edited period is only a draft until it is applied.
  await openListFilter(page, 'lf-bank', 'period', 'Period')
  await from.fill('2026-11-20')
  await expect(first).toHaveCount(0)
  await expect(second).toHaveCount(1)
  await page.keyboard.press('Escape')
  await removeListFilter(page, 'lf-bank', 'Period')
  await expect(first).toHaveCount(1)
  await expect(second).toHaveCount(1)
})

// Native manual transfer over real HTTP against a synthetic workspace: no mocks, no live payments.
async function transferFixture(page) {
  await login(page)
  await makeSpace(page, 'personal')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const tag = Date.now().toString(36)
  const make = async (code, name) => {
    const created = await page.request.post(api + '/accounts', {
      headers, data: { code, name, class: 'asset', isBank: true },
    })
    expect(created.status()).toBe(201)
    return { id: (await created.json()).id, name }
  }
  const from = await make('1097', 'Synthetic transfer source ' + tag)
  const to = await make('1098', 'Synthetic transfer destination ' + tag)
  return { spaceId, headers, api, from, to, tag }
}

async function chooseAccount(page, dialog, field, name) {
  await dialog.locator(field).click()
  await page.getByRole('option').filter({ hasText: name }).first().click()
}

// Nextcloud styles the native input; the visible label text is what a person clicks.
async function confirmTransfer(dialog) {
  const checkbox = dialog.getByRole('checkbox', { name: /I confirm this transfer already happened/ })
  await expect(checkbox).not.toBeChecked()
  await dialog.getByText(/I confirm this transfer already happened/).click()
  await expect(checkbox).toBeChecked()
}

test('native transfer: confirmation, exact POST, reload and ledger-backed posted/unreconciled label', async ({ page, playwright }) => {
  test.setTimeout(120_000)
  const { spaceId, headers, api, from, to, tag } = await transferFixture(page)
  await page.goto('/index.php/apps/librefinance/?spaceId=' + spaceId + '&view=banking&forceLanguage=en')
  await page.getByRole('button', { name: 'Record transfer', exact: true }).click()
  const dialog = page.getByRole('dialog', { name: 'Record transfer' })
  await expect(dialog).toBeVisible()
  const submit = dialog.getByRole('button', { name: 'Confirm and record', exact: true })

  await chooseAccount(page, dialog, '#lf-transfer-from', from.name)
  await chooseAccount(page, dialog, '#lf-transfer-to', from.name)
  // The same account twice is refused locally, in the translated text, before any request.
  await expect(dialog.getByText('Choose two different accounts.', { exact: true })).toBeVisible()
  await chooseAccount(page, dialog, '#lf-transfer-to', to.name)
  await dialog.getByLabel('Date', { exact: true }).fill('2026-11-20')
  await dialog.locator('#lf-transfer-amount').fill('1234.56')
  await dialog.locator('#lf-transfer-description').fill('Synthetic native transfer ' + tag)
  await expect(dialog.locator('#lf-transfer-preview')).toContainText(from.name)
  await expect(dialog.locator('#lf-transfer-preview')).toContainText(to.name)

  // Refusal without confirmation: the action stays disabled and nothing is written.
  await expect(submit).toBeDisabled()
  const posts = []
  page.on('request', request => {
    if (request.method() === 'POST' && /\/transfers$/.test(request.url())) posts.push(request.postDataJSON())
  })
  expect(posts).toHaveLength(0)
  expect((await (await page.request.get(api + '/transfers', { headers })).json()).transfers).toHaveLength(0)
  expect((await (await page.request.get(api + '/journals', { headers })).json()).journals).toHaveLength(0)

  await confirmTransfer(dialog)
  await expect(submit).toBeEnabled()
  const posted = page.waitForResponse(r => r.request().method() === 'POST' && /\/transfers$/.test(r.url()))
  await submit.click()
  const response = await posted
  expect(response.status()).toBe(201)
  const body = await response.json()
  expect(body).toMatchObject({
    amountMinor: 123456, status: 'posted_unreconciled', origin: 'native', replayed: false,
    ledgerEntriesPosted: 1, statementLegsCreated: 0, fromAccountId: from.id, toAccountId: to.id,
  })
  expect(posts).toHaveLength(1)
  expect(posts[0]).toMatchObject({
    fromAccountId: from.id, toAccountId: to.id, bookingDate: '2026-11-20', amountMinor: 123456, confirmed: true,
  })
  expect(String(posts[0].idempotencyKey)).toMatch(/^xfer:[0-9a-f]{32}$/)
  await expect(dialog).toHaveCount(0)

  // Reload: the label comes from the stored, ledger-backed record, not from component state.
  await page.reload()
  const native = page.locator('#lf-transfers-native')
  const row = native.locator('tr[data-transfer-status="posted_unreconciled"]')
  await expect(row).toHaveCount(1)
  await expect(row).toContainText('Posted, not reconciled')
  await expect(row).toContainText(from.name)
  await expect(row).toContainText(to.name)
  await expect(row).toContainText(/1[.,]?234[.,]56/)
  await expect(row.locator('time')).toHaveAttribute('datetime', '2026-11-20')

  const journals = (await (await page.request.get(api + '/journals', { headers })).json()).journals
  expect(journals).toHaveLength(1)
  expect(journals[0].id).toBe(body.journalId)
  expect([...journals[0].postings].sort((l, r) => l.amountMinor - r.amountMinor)).toEqual([
    { accountId: from.id, amountMinor: -123456 }, { accountId: to.id, amountMinor: 123456 },
  ])
  for (const account of [from.id, to.id]) {
    const legs = await page.request.get(api + '/transactions?bankAccountId=' + account, { headers })
    expect((await legs.json()).transactions).toEqual([])
  }

  // An exact retry with the same key replays; it never posts twice.
  const replay = await page.request.post(api + '/transfers', {
    headers, data: { ...posts[0] },
  })
  expect(replay.status()).toBe(201)
  expect(await replay.json()).toMatchObject({ replayed: true, id: body.id, journalId: body.journalId })
  expect((await (await page.request.get(api + '/journals', { headers })).json()).journals).toHaveLength(1)

  // Server-side refusals: no confirmation, string confirmation, and a member without bank.manage.
  const fresh = { ...posts[0], idempotencyKey: 'xfer:refused-' + tag }
  const noConfirm = await page.request.post(api + '/transfers', {
    headers, data: Object.fromEntries(Object.entries(fresh).filter(([key]) => key !== 'confirmed')),
  })
  expect(noConfirm.status()).toBe(422)
  expect((await noConfirm.json()).error).toBe('confirmation_required')
  const stringConfirm = await page.request.post(api + '/transfers', { headers, data: { ...fresh, confirmed: 'true' } })
  expect(stringConfirm.status()).toBe(422)
  expect((await stringConfirm.json()).error).toBe('confirmation_required')

  const other = await userApiContext(playwright, page, 'lfmaintestB')
  try {
    const granted = await page.request.post(api + '/members', { headers, data: { uid: 'lfmaintestB', role: 'viewer' } })
    expect(granted.status()).toBe(200)
    const denied = await other.post(api + '/transfers', { data: fresh })
    expect(denied.status()).toBe(403)
  } finally {
    await page.request.delete(api + '/members/lfmaintestB', { headers })
    await other.dispose()
  }
  const outsider = await userApiContext(playwright, page, 'lfmaintestB')
  try {
    expect((await outsider.post(api + '/transfers', { data: fresh })).status()).toBe(404)
  } finally {
    await outsider.dispose()
  }
  expect((await (await page.request.get(api + '/transfers', { headers })).json()).transfers).toHaveLength(1)
  expect((await (await page.request.get(api + '/journals', { headers })).json()).journals).toHaveLength(1)
})

test('native transfer: an unknown outcome keeps the key and the retry replays instead of posting twice', async ({ page }) => {
  test.setTimeout(120_000)
  const { spaceId, headers, api, from, to, tag } = await transferFixture(page)
  await page.goto('/index.php/apps/librefinance/?spaceId=' + spaceId + '&view=banking&forceLanguage=en')
  await page.getByRole('button', { name: 'Record transfer', exact: true }).click()
  const dialog = page.getByRole('dialog', { name: 'Record transfer' })
  await chooseAccount(page, dialog, '#lf-transfer-from', from.name)
  await chooseAccount(page, dialog, '#lf-transfer-to', to.name)
  await dialog.getByLabel('Date', { exact: true }).fill('2026-11-20')
  await dialog.locator('#lf-transfer-amount').fill('10.05')
  await dialog.locator('#lf-transfer-description').fill('Synthetic retry transfer ' + tag)
  await confirmTransfer(dialog)

  const keys = []
  let dropped = false
  // Real network fault: the server processes the first request, but its answer never reaches the page.
  await page.route(/\/api\/spaces\/\d+\/transfers$/, async route => {
    if (route.request().method() !== 'POST') return route.continue()
    keys.push(route.request().postDataJSON().idempotencyKey)
    if (!dropped) {
      dropped = true
      await route.fetch()
      return route.abort('connectionreset')
    }
    return route.continue()
  })
  const submit = dialog.getByRole('button', { name: 'Confirm and record', exact: true })
  await submit.click()
  await expect(dialog.getByText(/The result is unknown\. Press confirm again/)).toBeVisible()
  await expect(dialog).toBeVisible()

  // Closing and reopening must not discard the unresolved attempt: its draft and key come back.
  await dialog.getByRole('button', { name: 'Cancel', exact: true }).click()
  await expect(dialog).toHaveCount(0)
  await page.getByRole('button', { name: 'Record transfer', exact: true }).click()
  await expect(dialog.locator('#lf-transfer-pending')).toBeVisible()
  await expect(dialog.locator('#lf-transfer-amount')).toHaveValue('10.05')
  await expect(dialog.locator('#lf-transfer-description')).toHaveValue('Synthetic retry transfer ' + tag)
  await confirmTransfer(dialog)

  // An edited payload would mint a new key: it is refused locally until the operator starts a different transfer.
  await dialog.locator('#lf-transfer-description').fill('Synthetic edited retry ' + tag)
  await submit.click()
  await expect(dialog.getByText(/The previous attempt has an unknown result\. Confirm it unchanged/)).toBeVisible()
  expect(keys).toHaveLength(1)
  await dialog.locator('#lf-transfer-description').fill('Synthetic retry transfer ' + tag)

  const replayed = page.waitForResponse(r => r.request().method() === 'POST' && /\/transfers$/.test(r.url()))
  await submit.click()
  const response = await replayed
  expect(response.status()).toBe(201)
  expect(await response.json()).toMatchObject({ replayed: true, amountMinor: 1005 })
  expect(keys).toHaveLength(2)
  expect(keys[1]).toBe(keys[0])
  await expect(dialog).toHaveCount(0)
  await expect(page.getByText('This transfer was already recorded. Nothing was duplicated.')).toBeVisible()
  expect((await (await page.request.get(api + '/journals', { headers })).json()).journals).toHaveLength(1)
  expect((await (await page.request.get(api + '/transfers', { headers })).json()).transfers).toHaveLength(1)

  // Once resolved, the next dialog starts a fresh draft.
  await page.getByRole('button', { name: 'Record transfer', exact: true }).click()
  await expect(dialog.locator('#lf-transfer-pending')).toHaveCount(0)
  await expect(dialog.locator('#lf-transfer-amount')).toHaveValue('')
})
