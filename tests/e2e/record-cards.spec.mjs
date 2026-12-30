// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { test, expect } from '@playwright/test'
import { labIdentity, login } from './helpers.mjs'

// Deck cards of a record (#600). The lab does not have Deck: LibreFinance answers for real, and
// the REST API of Deck has synthetic answers in the format of its documentation.
const APP = '/index.php/apps/librefinance/'

test('a card is created, found again after a lost answer, hidden and unlinked', async ({ page, request }) => {
  test.setTimeout(180_000)
  const { user, password } = labIdentity()
  const headers = { Authorization: 'Basic ' + Buffer.from(user + ':' + password).toString('base64'), 'OCS-APIREQUEST': 'true' }
  const tag = Date.now().toString(36).toUpperCase()
  const send = async (method, path, data, status) => {
    const response = await request.fetch(APP + 'api/spaces' + path, { method, headers, data })
    expect(response.status()).toBe(status)
    return response.json()
  }
  const { id } = await send('POST', '', { name: 'Cards ' + tag, kind: 'organization', currency: 'BRL' }, 201)
  await send('PUT', `/${id}/modules/librefinance_obligations`, { enabled: true }, 200)
  const payable = await send('POST', `/${id}/obligations`, { kind: 'payable', description: 'Aluguel sintético', amountMinor: 5000,
    issuedOn: '2026-11-01', dueOn: '2099-01-10', reference: 'CP-' + tag }, 201)
  const link = `${APP}?view=finance&spaceId=${id}&record=obligation-${payable.id}`

  await login(page)
  // Without Deck there is no section at all.
  await page.goto(link)
  const dialog = page.getByRole('dialog', { name: 'Conta a pagar CP-' + tag })
  await expect(dialog.getByRole('button', { name: 'Copiar link' })).toBeVisible()
  await expect(dialog.getByTestId('record-cards')).toHaveCount(0)

  const deck = []
  let loseAnswer = true
  let mayOpen = true
  await page.route(`**/api/spaces/${id}/records/*/cards**`, async route => {
    if (route.request().method() === 'POST' && loseAnswer) {
      loseAnswer = false
      return route.abort()
    }
    const response = await route.fetch()
    return route.fulfill({ response, json: { ...await response.json(), available: true } })
  })
  await page.route('**/apps/deck/api/v1.0/**', route => {
    const [path, method] = [new URL(route.request().url()).pathname.split('/api/v1.0')[1], route.request().method()]
    if (path === '/boards') return route.fulfill({ json: [{ id: 3, title: 'Financeiro', archived: false, deletedAt: 0, permissions: { PERMISSION_READ: true, PERMISSION_EDIT: true } }] })
    if (path === '/boards/3/stacks') return route.fulfill({ json: [{ id: 7, title: 'A fazer', cards: deck }] })
    if (method === 'POST' && path === '/boards/3/stacks/7/cards') {
      deck.push({ id: 70 + deck.length, done: null, archived: false, deletedAt: 0, ...route.request().postDataJSON() })
      return route.fulfill({ json: deck.at(-1) })
    }
    const card = deck.find(item => path.endsWith('/cards/' + item.id))
    return card && mayOpen ? route.fulfill({ json: card }) : route.fulfill({ status: 403, json: { status: 403, message: 'Permission denied' } })
  })

  await page.goto(link)
  const cards = dialog.getByTestId('record-cards')
  await cards.getByRole('button', { name: 'Criar um cartão no Deck' }).click()
  await expect(cards).toContainText('Todos no quadro leem o título')
  await expect(cards.getByLabel('Título')).toHaveValue('Item financeiro para acompanhar')
  await page.setViewportSize({ width: 390, height: 844 })
  const create = cards.getByRole('button', { name: 'Criar cartão' })
  await create.scrollIntoViewIfNeeded()
  await page.screenshot({ path: test.info().outputPath('create-card.png') })
  await create.click()
  await expect(cards.getByRole('alert')).toBeVisible()
  await create.click()
  await expect(cards).toContainText('nenhum outro cartão foi criado')
  expect(deck).toHaveLength(1)
  expect(JSON.stringify(deck)).not.toMatch(/sintético|5000|50,00|CP-/)
  expect(deck[0].description).toContain(`record=obligation-${payable.id}`)
  await expect(cards.getByRole('link', { name: 'Item financeiro para acompanhar' })).toHaveAttribute('href', /apps\/deck\/board\/3\/card\/70/)

  // The board was closed to this person, or the card was deleted.
  mayOpen = false
  await page.goto(link)
  await expect(cards).toContainText('1 cartão associado foi excluído ou está em um quadro que você não pode abrir')
  await cards.getByRole('button', { name: 'Remover uma destas associações' }).click()
  await expect(cards).not.toContainText('cartão associado')
  expect((await send('GET', `/${id}/records/obligation-${payable.id}/cards`, undefined, 200)).cards).toEqual([])
})
