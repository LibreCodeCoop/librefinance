// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect } from '@playwright/test'

export function labIdentity() {
  const password = process.env.LF_TEST_USER_PASS
  if (!password) throw new Error('Missing LF_TEST_USER_PASS for synthetic Nextcloud lab')
  return { user: 'lfmaintestA', password }
}

export async function login(page) {
  const { user, password } = labIdentity()
  await page.goto('/index.php/login')
  await page.locator('#user').fill(user)
  await page.locator('#password').fill(password)
  await page.locator('button[type=submit]').first().click()
  await page.waitForURL(url => !url.pathname.endsWith('/login'), { timeout: 25_000 })
  const errors = []
  page.on('pageerror', error => errors.push(String(error.message).slice(0, 260)))
  page.on('console', message => {
    if (message.type() === 'error') errors.push(message.text().slice(0, 260))
  })
  const response = await page.goto('/index.php/apps/librefinance/')
  // The shell must load in both first-run and existing-context states.
  // Waiting for a particular empty-state heading made every test pay a
  // 10-second timeout once a context already existed.
  try {
    await expect(page.locator('.lf-product-name')).toHaveText('LibreFinance', { timeout: 15_000 })
    await expect(page.locator('[data-testid="librefinance-workspace"]')).toBeVisible()
  } catch (cause) {
    const details = await page.evaluate(() => ({
      mount: Boolean(document.getElementById('librefinance-app')),
      nodes: document.getElementById('librefinance-app')?.childElementCount,
      title: document.title,
    }))
    console.error('LibreFinance UI boot diagnostics',
      JSON.stringify({ status: response?.status(), ...details, errors }))
    throw cause
  }
}

export async function goToView(page, view) {
  const nav = page.getByRole('navigation', { name: 'Navegação do LibreFinance' })
  await expect(nav).toBeVisible()
  // Old test vocabulary follows the same safe, task-specific navigation.
  const aliases = {
    'Resumo financeiro': 'Movimentações',
    'Contas a pagar': 'Movimentações',
    'Contas a receber': 'Movimentações',
    'A pagar e receber': 'Movimentações',
    'Bancos e caixa': 'Contas e bancos',
    'Bancos e extratos': 'Movimentações',
    'Extratos e conciliação': 'Movimentações',
    'Vendas': 'Faturas',
    'Compras': 'Faturas',
    'Entradas e saídas': 'Movimentações',
    'Lançamentos contábeis': 'Histórico contábil',
  }
  view = aliases[view] || view
  if (view === 'Migração de dados') {
    await goToView(page, 'Dados e migração')
    return
  }
  const parent = ({
    'Movimentações':'Financeiro', 'Faturas':'Financeiro',
    'Contas e bancos':'Gerenciar',
    'Regras tributárias': 'Gerenciar',
    'Plano de contas': 'Gerenciar',
    'Histórico contábil': 'Gerenciar',
    'Assistente financeiro': 'Gerenciar',
    'Clientes e fornecedores': 'Gerenciar',
    'Pessoas e estabelecimentos': 'Gerenciar',
    'Organizações (opcional)': 'Gerenciar',
    'Produtos e serviços': 'Gerenciar',
    'Categorias': 'Gerenciar',
    'Dados da organização': 'Gerenciar',
    'Gestões financeiras': 'Gerenciar',

    'Acessos e compartilhamento': 'Gerenciar',
    'Campos personalizados': 'Gerenciar',
    'Formas de pagamento': 'Gerenciar',
    'Arquivos e número do comprovante': 'Gerenciar',
    'Recursos instalados': 'Gerenciar',
    'Dados e migração': 'Gerenciar',
  })[view]
  // The financial-context subgroup may have the same accessible name as
  // its child destination. The leaf navigation link is rendered last.
  const target = nav.getByRole('link', { name: view, exact: true }).last()
  if (parent) {
    // The submenu can be open but outside the scroll viewport after creating a
    // space using the footer action. Do not collapse it just because it is
    // scrolled out of view. Inspect the native Nextcloud aria-expanded state.
    const trigger = nav.getByRole('link', { name: parent, exact: true })
    // Module discovery and navigation remount asynchronously after a space
    // change. Let Playwright retry the current locator instead of retaining a
    // DOM element that may be detached during the module refresh.
    await expect(trigger).toBeVisible({ timeout: 20_000 })
    if ((await trigger.getAttribute('aria-expanded')) !== 'true') await trigger.click()
  }
  if (parent) {
    const subgroup = ({
      'Clientes e fornecedores':'Cadastros', 'Pessoas e estabelecimentos':'Cadastros',
      'Produtos e serviços':'Cadastros', 'Categorias':'Cadastros',
      'Dados da organização':'Cadastros', 'Organizações (opcional)':'Cadastros',
      'Gestões financeiras':'Gestões financeiras',
      'Plano de contas':'Financeiro e fiscal',
      'Histórico contábil':'Financeiro e fiscal',
      'Contas e bancos':'Cadastros',
      'Formas de pagamento':'Financeiro e fiscal',
      'Arquivos e número do comprovante':'Financeiro e fiscal',
      'Regras tributárias':'Financeiro e fiscal',
      'Acessos e compartilhamento':'Equipe e personalização',
      'Campos personalizados':'Equipe e personalização',
      'Recursos instalados':'Recursos e dados','Dados e migração':'Recursos e dados',
      'Assistente financeiro':'Recursos e dados',
    })[view]
    if (subgroup) {
      const link=nav.getByRole('link', { name: subgroup, exact:true }).first()
      await expect(link).toBeVisible({timeout:20_000})
      if ((await link.getAttribute('aria-expanded')) !== 'true') await link.click()
    }
  }
  await target.click({ timeout: 20_000 })
}

export async function selectFinanceSpace(page, name) {
  const selection = page.locator('#lf-space-select')
  await selection.click()
  // NcSelect highlights labels across spans; DOM textContent is intact.
  await page.getByRole('option').filter({ hasText: name }).click()
  await expect(page.locator('.lf-context-identity')).toContainText(name)
}

export async function makeSpace(page, kind = 'organization') {
  const name = 'E2E ' + Date.now().toString(36) + Math.random().toString(36).slice(2, 8)
  const firstRun = page.getByRole('button', { name: 'Gerenciar ou criar gestões', exact: true })
  const management = page.getByRole('navigation', { name: 'Navegação do LibreFinance' })
    .getByRole('link', { name: 'Gerenciar', exact: true })
  await expect(firstRun.or(management).first()).toBeVisible({ timeout: 15_000 })
  if (await firstRun.isVisible()) await firstRun.click()
  else await goToView(page, 'Gestões financeiras')
  await expect(page.getByRole('heading', { name: 'Gestões financeiras' })).toBeVisible()
  await page.getByRole('button', { name: 'Nova gestão', exact: true }).click()
  await expect(page.getByRole('dialog', { name: 'Criar gestão financeira' })).toBeVisible()
  await page.getByRole('dialog', { name: 'Criar gestão financeira' })
    .getByRole('textbox', { name: 'Nome da gestão' }).fill(name)
  await page.locator('#lf-space-kind-new').click()
  const index = ({ personal: 0, collective: 1, organization: 2 })[kind]
  // NcSelect's highlighted accessibility text may contain injected whitespace.
  await page.getByRole('option').nth(index).click()
  await page.getByRole('dialog', { name: 'Criar gestão financeira' })
    .getByRole('button', { name: 'Criar gestão independente', exact: true }).click()
  await expect(page.locator('.lf-context-identity')).toContainText(name)
  // Do not pass while a previous space is still being refreshed. Wait for the
  // actual module-discovery contract for the new active space to complete.
  await expect(page.locator('[data-testid="librefinance-workspace"]'))
    .toHaveAttribute('data-modules-loaded', 'true', { timeout: 20_000 })
  await expect(page.locator('.lf-loading')).toHaveCount(0)
  if (kind === 'organization') {
    const onboarding = page.getByRole('dialog', { name: 'Cadastrar empresa' })
    await expect(onboarding).toBeVisible({timeout:20_000})
    await onboarding.getByRole('button', { name: 'Cancelar' }).click()
    await goToView(page, 'Visão geral')
  }
  return name
}


/** A single pay/receive form chooses direction; sales and purchases are separate. */
export async function openFinanceAction(page, action) {
  if (['Conta a pagar', 'Cobrança a receber'].includes(action)) {
    await goToView(page, 'A pagar e receber')
    const create=page.getByRole('button',{name:'Nova conta ou cobrança',exact:true})
    await expect(create).toBeVisible()
    await create.click()
    const editor=page.getByRole('dialog',{name:'Nova conta ou cobrança'})
    await expect(editor).toBeVisible()
    await editor.getByRole('button',{
      name:action==='Conta a pagar'?/Vou pagar/:/Vou receber/,
    }).click()
    return
  }
  if (['Despesa já paga','Receita já recebida'].includes(action)) {
    await goToView(page,'A pagar e receber')
    await page.getByRole('button',{name:'Dinheiro já entrou ou saiu'}).click()
    const editor=page.getByRole('dialog',{name:'Registrar entrada ou saída'})
    await expect(editor).toBeVisible()
    if (action==='Receita já recebida')
      await editor.getByRole('button',{name:/Receita Dinheiro entrou/}).click()
    return
  }
  const target={
    'Fatura de venda':['Vendas','Nova venda'],
    'Fatura de compra':['Compras','Nova compra'],
  }[action]
  if (!target) throw new Error('Unsupported finance action in test: '+action)
  await goToView(page,target[0])
  const create=page.getByRole('button',{name:target[1],exact:true})
  await expect(create).toBeVisible()
  await create.click()
}

// ---- Synthetic Nextcloud Files helpers (evidence journeys) ----
// Every file uses synthetic bytes and a unique name; callers delete them.

function davPath(user, name) {
  return '/remote.php/dav/files/' + encodeURIComponent(user) + '/'
    + name.split('/').map(encodeURIComponent).join('/')
}

async function requestToken(page) {
  return page.evaluate(() => OC.requestToken)
}

/** Numeric native file ID (oc:fileid) of a path in the signed-in user's Files. */
export async function syntheticFileId(page, name) {
  const { user } = labIdentity()
  const response = await page.request.fetch(davPath(user, name), {
    method: 'PROPFIND',
    headers: { requesttoken: await requestToken(page), Depth: '0', 'Content-Type': 'application/xml' },
    data: '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><oc:fileid/></d:prop></d:propfind>',
  })
  expect(response.status(), 'PROPFIND ' + name).toBe(207)
  const match = /<oc:fileid>(\d+)<\/oc:fileid>/.exec(await response.text())
  if (!match) throw new Error('Synthetic file has no native file ID')
  return Number(match[1])
}

/** Create or replace a synthetic file; returns its native file ID. */
export async function putSyntheticFile(page, name, content) {
  const { user } = labIdentity()
  const response = await page.request.fetch(davPath(user, name), {
    method: 'PUT', data: content, headers: { requesttoken: await requestToken(page) },
  })
  expect([201, 204], 'PUT ' + name).toContain(response.status())
  return syntheticFileId(page, name)
}

export async function makeSyntheticFolder(page, name) {
  const { user } = labIdentity()
  const response = await page.request.fetch(davPath(user, name), {
    method: 'MKCOL', headers: { requesttoken: await requestToken(page) },
  })
  expect([201, 405], 'MKCOL ' + name).toContain(response.status())
}

export async function deleteSyntheticFile(page, name) {
  const { user } = labIdentity()
  // 423 is a transient native lock (e.g. a request still reading the file after the client
  // dropped it); retry briefly, but any other unexpected status still fails.
  let response
  for (let attempt = 0; attempt < 8; attempt++) {
    response = await page.request.fetch(davPath(user, name), {
      method: 'DELETE', headers: { requesttoken: await requestToken(page) },
    })
    if (response.status() !== 423) break
    await page.waitForTimeout(500 * (attempt + 1))
  }
  expect([204, 404], 'DELETE ' + name).toContain(response.status())
}

/** Share a synthetic file read-only with another synthetic user; returns the share ID. */
export async function shareSyntheticFile(page, name, uid) {
  const response = await page.request.fetch('/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json', {
    method: 'POST',
    headers: { requesttoken: await requestToken(page), 'OCS-APIRequest': 'true', Accept: 'application/json' },
    form: { path: '/' + name, shareType: '0', shareWith: uid, permissions: '1' },
  })
  expect(response.status(), 'share ' + name).toBe(200)
  return String((await response.json()).ocs.data.id)
}

export async function unshareSyntheticFile(page, shareId) {
  const response = await page.request.fetch(
    '/ocs/v2.php/apps/files_sharing/api/v1/shares/' + encodeURIComponent(shareId) + '?format=json', {
      method: 'DELETE',
      headers: { requesttoken: await requestToken(page), 'OCS-APIRequest': 'true', Accept: 'application/json' },
    })
  expect([200, 404]).toContain(response.status())
}

/** Authenticated API context for a second synthetic user (basic auth, no UI session). */
export async function userApiContext(playwright, page, uid) {
  const { password } = labIdentity()
  return playwright.request.newContext({
    baseURL: new URL(page.url()).origin,
    httpCredentials: { username: uid, password, send: 'always' },
    extraHTTPHeaders: { 'OCS-APIRequest': 'true', Accept: 'application/json' },
  })
}

// Row actions in Financial movements live in a per-row NcActions menu.
export function movementActionsToggle(row) {
  return row.locator('.lf-row-actions').getByRole('button', { name: /^(Ações para|Actions for) / })
}

export function movementAction(row, name) {
  return row.page().getByRole('menuitem', { name, exact: true })
}

export async function openMovementAction(row, name) {
  await movementActionsToggle(row).click()
  await movementAction(row, name).click()
}

// Lists the action names of a row without leaving its menu open.
export async function movementActionNames(row) {
  await movementActionsToggle(row).click()
  const menu = row.page().getByRole('menu')
  await expect(menu).toBeVisible()
  const names = (await menu.getByRole('menuitem').allInnerTexts()).map(text => text.trim())
  await row.page().keyboard.press('Escape')
  await expect(menu).toHaveCount(0)
  return names
}

// Any list row with an "Ações para …" menu (movements, invoices).
export const openRowAction = openMovementAction

// Closes a dialog with its own header close button.
export async function closeDialog(dialog) {
  await dialog.getByRole('button', { name: 'Fechar', exact: true }).first().click()
}

// List filter bar: filters live in a panel that opens from the search field.
// Opens the panel when needed, then the filter, and returns the filter's group.
export async function openListFilter(page, barId, filterId, label) {
  const trigger = page.locator(`#${barId}-${filterId}`)
  if (!(await trigger.isVisible())) await page.locator(`#${barId}-toggle`).click()
  await trigger.click()
  const group = page.getByRole('group', { name: label, exact: true })
  await expect(group).toBeVisible()
  return group
}

// Applied filters are chips under the search field; a chip is removed by its
// filter name or value.
export function listFilterChips(page, barId) {
  return page.locator(`#${barId}-chips`)
}

export async function removeListFilter(page, barId, text) {
  await listFilterChips(page, barId).getByRole('button', { name: new RegExp(': .*' + text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')) }).click()
}

/** Confirms the crop dialog that opens after an image is chosen, keeping the whole image. */
export async function useWholeImage(page) {
  const crop = page.getByRole('dialog', { name: 'Recortar imagem' })
  await crop.getByRole('button', { name: 'Usar imagem' }).click()
  await expect(crop).toHaveCount(0)
}
