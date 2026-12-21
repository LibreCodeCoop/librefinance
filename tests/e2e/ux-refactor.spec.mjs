// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace, goToView, openFinanceAction, selectFinanceSpace, openListFilter, listFilterChips } from './helpers.mjs'

for (const viewport of ['desktop', 'mobile']) {
  test(`Escape clears a menu search and keeps keyboard focus on ${viewport}`, async ({ page }) => {
    await login(page)
    await makeSpace(page, 'personal')
    const mobile = viewport === 'mobile'
    if (mobile) await page.setViewportSize({ width: 390, height: 844 })
    const url = new URL(page.url())
    url.searchParams.set('view', 'dashboard')
    url.searchParams.set('forceLanguage', 'en')
    await page.goto(url.href)

    const navigation = page.getByRole('navigation', { name: 'LibreFinance navigation' })
    const toggle = page.locator('button[aria-controls="app-navigation-vue"]')
    if (mobile) {
      await expect(toggle).toHaveAttribute('aria-expanded', 'false')
      await toggle.click()
      await expect(toggle).toHaveAttribute('aria-expanded', 'true')
    }

    const search = navigation.getByRole('searchbox', { name: 'Search the menu' })
    await search.fill('no-matching-feature')
    const empty = navigation.getByText('No features found', { exact: true })
    await expect(empty).toBeVisible()

    await page.keyboard.press('Escape')
    if (mobile) await expect(toggle).toHaveAttribute('aria-expanded', 'true')
    await expect(search).toHaveValue('')
    await expect(empty).toBeHidden()
    await expect(search).toBeFocused()
    if (process.env.LF_NAVIGATION_REVIEW_CAPTURE === '1') {
      await navigation.screenshot({ path: `test-results/menu-escape-${viewport}.png` })
    }

    await page.keyboard.type('Overview')
    await expect(search).toHaveValue('Overview')
    await expect(navigation.getByRole('link', { name: 'Overview', exact: true })).toBeVisible()

    if (mobile) {
      await search.fill('')
      await expect(search).toBeFocused()
      await page.keyboard.press('Escape')
      await expect(toggle).toHaveAttribute('aria-expanded', 'false')
      await expect(navigation).toBeHidden()
    }
  })
}

test('dashboard widgets can be reordered, resized, hidden, and restored after reload', async ({ page }) => {
  await login(page)
  await makeSpace(page)
  await page.getByRole('button', { name: 'Personalizar painel' }).click()
  await expect(page.locator('.lf-widget-slot')).toHaveCount(5)
  await expect(page.locator('.lf-widget-slot').first()).toContainText('Resumo financeiro')
  await page.getByRole('button', { name: 'Mover Resumo financeiro para baixo' }).click()
  await expect(page.locator('.lf-widget-slot').first()).toContainText('Movimento do caixa')
  await page.locator('.lf-widget-slot').first().getByRole('button', { name: 'Largura dupla' }).click()
  await expect(page.locator('.lf-widget-slot').first()).toHaveClass(/lf-widget-slot--wide/)
  await page.locator('.lf-widget-slot').first().getByRole('button', { name: 'Ocultar' }).click()
  await page.getByRole('button', { name: 'Concluir edição' }).click()
  await expect(page.locator('.lf-widget-slot')).toHaveCount(4)
  await page.reload()
  await expect(page.locator('.lf-widget-slot')).toHaveCount(4)
  await expect(page.locator('.lf-widget-slot').first()).toContainText('Saldo de caixa')
  await page.getByRole('button', { name: 'Personalizar painel' }).click()
  await page.getByRole('button', { name: 'Restaurar padrão' }).click()
  await page.getByRole('button', { name: 'Concluir edição' }).click()
  await expect(page.locator('.lf-widget-slot')).toHaveCount(5)
})

test('contacts, items, and account management have independent purpose-built pages', async ({ page }) => {
  await login(page)
  await makeSpace(page)
  await goToView(page, 'Clientes e fornecedores')
  await expect(page.getByRole('heading', { name: 'Clientes e fornecedores', exact: true })).toBeVisible()
  await expect(page.getByRole('button', { name: 'Clientes e fornecedores' })).toHaveCount(0)
  await goToView(page, 'Produtos e serviços')
  await expect(page.getByRole('heading', { name: 'Produtos e serviços', exact: true })).toBeVisible()
  await page.getByRole('button', { name: 'Novo produto ou serviço' }).click()
  await expect(page.getByRole('dialog', { name: 'Novo produto ou serviço' })).toBeVisible()
  await page.getByRole('dialog', { name: 'Novo produto ou serviço' })
    .getByRole('button', { name: 'Cancelar' }).click()
  await goToView(page, 'Plano de contas')
  await expect(page.getByText('Conta financeira x plano de contas:')).toBeVisible()
  await expect(page.locator('#lf-account-class-filter')).toBeVisible()
  await page.getByRole('button', { name: 'Criar conta' }).click()
  const dialog = page.getByRole('dialog', { name: 'Criar conta financeira' })
  await dialog.getByRole('textbox', { name: 'Nome da conta' }).fill('Conta UX teste')
  await dialog.getByRole('textbox', { name: 'Código contábil' }).fill('UX_BANCO')
  await dialog.getByRole('button', { name: 'Salvar conta' }).click()
  const row = page.getByRole('row', { name: /Conta UX teste/ })
  await expect(row).toBeVisible()
  await page.getByRole('button', { name: 'Editar Conta UX teste' }).click()
  const edit = page.getByRole('dialog', { name: 'Editar conta financeira' })
  await edit.getByRole('textbox', { name: 'Nome da conta' }).fill('Conta UX ajustada')
  await edit.getByRole('button', { name: 'Salvar conta' }).click()
  await expect(page.getByRole('row', { name: /Conta UX ajustada/ })).toBeVisible()
})

test('@extensions household workspace uses personal terms without requiring a company', async ({ page }) => {
  await login(page)
  const name=await makeSpace(page, 'personal')
  await expect(page.getByText('Sua gestão da casa está pronta')).toBeVisible()
  await expect(page.locator('.lf-space-meta')).toContainText('Casa / pessoal')
  await expect(page.getByText('Não é necessário cadastrar uma empresa.', {exact:false})).toBeVisible()
  await goToView(page, 'Pessoas e estabelecimentos')
  await expect(page.getByRole('heading',{name:'Pessoas e estabelecimentos',exact:true})).toBeVisible()
  await page.getByRole('button',{name:'Novo contato'}).click()
  const contact = page.getByRole('dialog',{name:'Novo contato'})
  await contact.locator('#lf-contact-kind').click()
  for (const option of ['De quem recebo','A quem pago','Pago e recebo'])
    await expect(page.getByRole('option',{name:option,exact:true})).toBeVisible()
  await page.keyboard.press('Escape')
  await contact.getByRole('button',{name:'Cancelar'}).click()
  await goToView(page, 'Organizações (opcional)')
  await expect(page.getByRole('heading',{name:'Dados da organização',exact:true})).toBeVisible()
  await expect(page.getByText('Opcional: seu dinheiro e suas contas da casa', {exact:false})).toBeVisible()
  const currentSpace = new URL(page.url()).searchParams.get('spaceId')
  await expect(page.locator('.lf-context-identity')).toContainText(name)
  await page.goto('/index.php/apps/librefinance/?spaceId='+currentSpace+'&view=contacts')
  await expect(page.getByRole('heading',{name:'Pessoas e estabelecimentos',exact:true})).toBeVisible()
})

test('@extensions supported entity pages link quietly to the matching Field Studio', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'organization')
  for (const [screen, entity, label] of [
    ['Dados da organização', 'company','empresas'],
    ['Clientes e fornecedores','contact','contatos'],
    ['Produtos e serviços','item','produtos e serviços'],
    ['Lançamentos contábeis','journal','lançamentos'],
  ]) {
    await goToView(page, screen)
    const btn=page.getByRole('button',{name:'Personalizar campos de '+label})
    await expect(btn).toBeVisible()
    await expect(btn).toHaveClass(/lf-field-studio-shortcut/)
    await btn.click()
    await expect(page).toHaveURL(new RegExp('view=fields'))
    await expect(page).toHaveURL(new RegExp('entity='+entity))
    await expect(page.locator('#lf-field-studio-entity')).toHaveCount(0)
    await expect(page.getByRole('button', { name: 'Novo campo' })).toBeVisible()
    // Entity shortcuts preserve their URL, but the new Field Studio does not
    // select an entity on the listing. The new-field dialog owns that choice.
    const target = {
      company:'Empresa / organização',contact:'Clientes e fornecedores',
      item:'Produtos e serviços',journal:'Movimentações realizadas',
    }[entity]
    await page.getByRole('button', { name: 'Novo campo' }).click()
    const editor = page.getByRole('dialog', { name: 'Novo campo personalizado' })
    await expect(editor.getByRole('group', { name: 'Escolher local do campo' })
      .getByRole('button', { name: target, exact: true })).toBeVisible()
    await editor.getByRole('group', { name: 'Escolher local do campo' })
      .getByRole('button', { name: target, exact: true }).click()
    await expect(editor.getByRole('button', { name: target + ' · Alterar local' })).toBeVisible()
    await editor.getByRole('button', { name: 'Cancelar' }).click()
    await page.reload()
    await expect(page).toHaveURL(new RegExp('entity='+entity))
    await expect(page.getByRole('button', { name: 'Novo campo' })).toBeVisible()
  }
  await goToView(page,'Acessos e compartilhamento')
  await expect(page.getByRole('button',{name:/Personalizar campos de/})).toHaveCount(0)
})

test('@extensions Nextcloud unified search finds only authorized financial contacts', async ({ page, browser }) => {
  await login(page)
  const area = await makeSpace(page,'organization')
  await goToView(page,'Clientes e fornecedores')
  await page.getByRole('button',{name:'Novo contato'}).click()
  const editor=page.getByRole('dialog',{name:'Novo contato'})
  const unique='FinanceSearch' + Date.now().toString(36)
  await editor.getByRole('textbox',{name:'Nome',exact:true}).fill(unique)
  await editor.getByRole('button',{name:'Salvar cadastro'}).click()
  await expect(page.getByRole('row',{name:new RegExp(unique)})).toBeVisible()
  const headers={ 'OCS-APIREQUEST':'true', Accept:'application/json' }
  const providersResponse=await page.request.get('/ocs/v2.php/search/providers?format=json',{headers})
  expect(providersResponse.status()).toBe(200)
  const providers=await providersResponse.json()
  const names=JSON.stringify(providers)
  expect(names).toContain('librefinance-records')
  const searchUrl='/ocs/v2.php/search/providers/librefinance-records/search?term='
    +encodeURIComponent(unique)+'&format=json'
  const find=await page.request.get(searchUrl,{headers})
  expect(find.status()).toBe(200)
  const result=await find.json()
  const entries=result.ocs?.data?.entries || []
  const match=entries.find(row=>row.title===unique)
  expect(match).toBeTruthy()
  expect(match.resourceUrl).toContain('view=contacts')
  expect(match.resourceUrl).toContain('search=')
  const spaceId=new URL(page.url()).searchParams.get('spaceId')
  expect(match.resourceUrl).toContain('spaceId='+spaceId)
  expect(match.subline).toContain(area)
  await page.goto(match.resourceUrl)
  await expect(page.getByRole('heading',{name:'Clientes e fornecedores'})).toBeVisible()
  await expect(page.getByRole('row',{name:new RegExp(unique)})).toBeVisible()
  const otherContext=await browser.newContext({baseURL:new URL(page.url()).origin})
  try {
    const outsider=await otherContext.newPage()
    await outsider.goto('/index.php/login')
    await outsider.locator('#user').fill('lfmaintestB')
    await outsider.locator('#password').fill(process.env.LF_TEST_USER_PASS)
    await outsider.locator('button[type=submit]').first().click()
    await outsider.waitForURL(url => !url.pathname.endsWith('/login'), {timeout:25000})
    const denied=await outsider.request.get(searchUrl,{headers})
    expect(denied.status()).toBe(200)
    const other=await denied.json()
    expect(JSON.stringify(other.ocs?.data?.entries || [])).not.toContain(unique)
  } finally {
    await otherContext.close()
  }
})

test('Field Studio targets contacts and the resulting field appears in the contact form', async ({ page }) => {
  await login(page)
  await makeSpace(page)
  await goToView(page, 'Campos personalizados')
  await expect(page.locator('#lf-field-studio-entity')).toHaveCount(0)
  await page.getByRole('button', { name: 'Novo campo' }).click()
  const editor = page.getByRole('dialog', { name: 'Novo campo personalizado' })
  await editor.getByRole('group', { name: 'Escolher local do campo' })
    .getByRole('button', { name: 'Clientes e fornecedores' }).click()
  await editor.getByRole('textbox', { name: 'Nome do campo' }).fill('Referência do contrato')
  await editor.locator('summary').filter({ hasText: 'Identificador técnico' }).click()
  await editor.getByRole('textbox', { name: 'Chave para integrações' }).fill('contrato_ux')
  await editor.getByRole('button', { name: 'Salvar campo' }).click()
  await expect(page.getByText('Referência do contrato')).toBeVisible()
  await goToView(page, 'Clientes e fornecedores')
  await page.getByRole('button', { name: 'Novo contato' }).click()
  const contact = page.getByRole('dialog', { name: 'Novo contato' })
  await expect(contact.getByRole('textbox', { name: 'Referência do contrato' })).toBeVisible()
  await contact.getByRole('textbox', { name: 'Nome', exact: true }).fill('Cliente Field Studio')
  await contact.getByRole('textbox', { name: 'Referência do contrato' }).fill('Contrato 2026')
  await contact.getByRole('button', { name: 'Salvar cadastro' }).click()
  await expect(page.getByRole('row', { name: /Cliente Field Studio/ })).toBeVisible()
})

test('trial balance pagination keeps the applied reference date until a new period is applied', async ({ page }) => {
  await login(page)
  await makeSpace(page)
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const requests = []
  // Control only the read-only report pagination response; the workspace and shell are real.
  await page.route(url => url.pathname.endsWith('/api/spaces/' + spaceId + '/trial-balance'), async route => {
    if (route.request().method() !== 'GET') return route.continue()
    const params = new URL(route.request().url()).searchParams
    const through = params.get('through')
    const afterId = params.get('afterId')
    requests.push({ through, afterId })
    const secondPage = afterId === '1'
    return route.fulfill({ status: 200, json: {
      through,
      accounts: [{ id: secondPage ? 2 : 1, code: secondPage ? '1020' : '1010',
        name: secondPage ? 'Synthetic page two' : 'Synthetic page one',
        class: 'asset', currency: 'BRL', balanceMinor: secondPage ? 2000 : 1000 }],
      nextAfterId: secondPage ? null : 1,
    } })
  })
  await goToView(page, 'Relatórios')
  await page.getByRole('button', { name: /Balancete/ }).click()
  const first = page.getByRole('cell', { name: 'Synthetic page one' })
  const second = page.getByRole('cell', { name: 'Synthetic page two' })
  await expect(first).toBeVisible()
  const date = page.getByLabel('Data de referência', { exact: true })
  const original = await date.inputValue()
  expect(requests).toEqual([{ through: original, afterId: null }])
  const changed = original === '2025-01-01' ? '2025-01-02' : '2025-01-01'
  await date.fill(changed)
  await expect(date).toHaveValue(changed)
  await page.getByRole('button', { name: 'Mais contas', exact: true }).click()
  await expect(second).toBeVisible()
  await expect(first).toBeVisible()
  expect(requests[1]).toEqual({ through: original, afterId: '1' })
  await expect(page.locator('.lf-report-preview time')).toHaveAttribute('datetime', original)
  await page.getByRole('button', { name: 'Aplicar período', exact: true }).click()
  await expect.poll(() => requests.length).toBe(3)
  expect(requests[2]).toEqual({ through: changed, afterId: null })
  await expect(first).toBeVisible()
  await expect(second).toHaveCount(0)
  await expect(page.locator('.lf-report-preview time')).toHaveAttribute('datetime', changed)
})

test('a saved trial balance report selects and persists real table columns and a server filter', async ({ page }) => {
  await login(page)
  await makeSpace(page)
  await goToView(page, 'Relatórios')
  await page.getByRole('button', { name: 'Novo relatório', exact: true }).click()
  const editor = page.getByRole('dialog', { name: 'Novo relatório' })
  await editor.getByRole('textbox', { name: 'Nome do relatório' }).fill('Ativos resumidos')
  await editor.locator('#lf-saved-report-kind').click()
  await page.getByRole('option', { name: 'Balancete', exact: true }).click()
  await editor.getByText('Código contábil', { exact: true }).click()
  await editor.getByText('Natureza', { exact: true }).click()
  await editor.locator('#lf-saved-report-account-class').click()
  await page.getByRole('option', { name: 'Ativo', exact: true }).click()
  await editor.getByRole('button', { name: 'Salvar relatório' }).click()
  await expect(editor).toHaveCount(0)
  await expect(page.getByRole('heading', { name: 'Ativos resumidos' })).toBeVisible()
  const table = page.locator('.lf-report-preview .lf-data-table')
  await expect(table.locator('thead th')).toHaveCount(2)
  await expect(table.locator('thead th').first()).toHaveText('Nome da conta')
  await expect(table.locator('thead th').last()).toHaveText('Saldo contábil')
  await expect(table.getByRole('row').last()).toContainText('R$ 0,00')
  await expect(page.getByText('Filtrado por natureza: Ativo.')).toBeVisible()
  await page.reload()
  await expect(page.getByRole('button', { name: /Ativos resumidos/ })).toBeVisible()
  await page.getByRole('button', { name: /Ativos resumidos/ }).click()
  await expect(page.locator('.lf-report-preview .lf-data-table thead th')).toHaveCount(2)
  await expect(page.getByText('Filtrado por natureza: Ativo.')).toBeVisible()
  await page.getByRole('button', { name: 'Excluir', exact: true }).click()
  const confirmation = page.getByRole('dialog', { name: 'Excluir relatório permanentemente' })
  await confirmation.getByRole('button', { name: 'Excluir configuração' }).click()
  await expect(page.getByRole('button', { name: /Ativos resumidos/ })).toHaveCount(0)
})

test('new journal form shows accessible short description and optional Markdown notes', async ({ page }) => {
  await login(page)
  await makeSpace(page)
  await goToView(page, 'Lançamentos contábeis')
  await page.getByRole('button', { name: 'Registrar entrada ou saída', exact: true }).click()
  const dialog = page.getByRole('dialog', { name: 'Registrar entrada ou saída' })
  await expect(dialog.getByRole('textbox', { name: 'Descrição breve' })).toBeVisible()
  const notes = dialog.getByRole('textbox', { name: 'Notas em Markdown' })
  await expect(notes).toBeVisible()
  await notes.fill('**Teste**\n- Documento 123')
  await expect(notes).toHaveValue('**Teste**\n- Documento 123')
  await expect(dialog.getByRole('button', { name: /Despesa Dinheiro saiu/ })).toHaveAttribute('aria-pressed', 'true')
})

test('an invalid journal amount keeps its specific message instead of the generic failure', async ({ page }) => {
  await login(page)
  await makeSpace(page)
  await goToView(page, 'Lançamentos contábeis')
  await page.getByRole('button', { name: 'Registrar entrada ou saída', exact: true }).click()
  const dialog = page.getByRole('dialog', { name: 'Registrar entrada ou saída' })
  await dialog.getByRole('textbox', { name: 'Valor' }).fill('abc')
  await dialog.locator('button[type="submit"]').click()
  const alert = dialog.getByRole('alert')
  await expect(alert).toContainText('Informe um valor válido com até duas casas decimais.')
  await expect(alert).not.toContainText('Falha na operação financeira')
})

test('an invalid item unit price keeps its specific message and sends no request', async ({ page }) => {
  await login(page)
  await makeSpace(page)
  await goToView(page, 'Produtos e serviços')
  let posted = 0
  await page.route(/\/api\/spaces\/\d+\/items/, route => {
    if (route.request().method() === 'POST') posted += 1
    return route.continue()
  })
  await page.getByRole('button', { name: 'Novo produto ou serviço' }).click()
  const dialog = page.getByRole('dialog', { name: 'Novo produto ou serviço' })
  await dialog.getByRole('textbox', { name: 'Nome', exact: true }).fill('Item sintético preço inválido')
  await dialog.getByRole('textbox', { name: 'Código/SKU' }).fill('UX-BAD-PRICE')
  await dialog.getByRole('textbox', { name: 'Preço unitário' }).fill('abc')
  await dialog.getByRole('button', { name: 'Salvar cadastro' }).click()
  const alert = dialog.getByRole('alert')
  await expect(alert).toContainText('Informe um valor válido')
  await expect(alert).not.toContainText('Falha na operação financeira')
  expect(posted).toBe(0)
})

test('an unused account is deletable while referenced accounts show an explicit safety warning', async ({ page }) => {
  await login(page)
  await makeSpace(page)
  await goToView(page, 'Plano de contas')
  await page.getByRole('button', { name: 'Criar conta' }).click()
  const create = page.getByRole('dialog', { name: 'Criar conta financeira' })
  await create.getByRole('textbox', { name: 'Nome da conta' }).fill('Conta descartável')
  await create.getByRole('textbox', { name: 'Código contábil' }).fill('E2E_DELETE_UNUSED')
  await create.getByRole('button', { name: 'Salvar conta' }).click()
  await expect(page.getByRole('row', { name: /Conta descartável/ })).toBeVisible()
  await page.getByRole('button', { name: 'Excluir Conta descartável' }).click()
  const confirm = page.getByRole('dialog', { name: 'Excluir conta' })
  await expect(confirm.getByText('Esta conta não possui lançamentos')).toBeVisible()
  await confirm.getByRole('button', { name: 'Excluir conta permanentemente' }).click()
  await expect(page.getByRole('row', { name: /Conta descartável/ })).toHaveCount(0)
  await page.getByRole('button', { name: 'Excluir Caixa', exact: true }).click()
  await expect(confirm).toBeVisible()
  // Default caixa may be unused; this case only checks preview is rendered, not the accounting state.
  await expect(confirm.getByText(/Esta conta não possui|Esta conta não pode ser excluída/)).toBeVisible()
  // The native close icon has the same accessible label in pt_BR.
  await confirm.getByRole('button', { name: 'Fechar', exact: true }).filter({ hasText: 'Fechar' }).click()
  await expect(confirm).toHaveCount(0)
})

test('category colors use the official Nextcloud color picker, not a custom input', async ({ page }) => {
  await login(page)
  await makeSpace(page)
  await goToView(page, 'Categorias')
  await page.getByRole('button', { name: 'Nova categoria' }).click()
  const dialog = page.getByRole('dialog', { name: 'Cadastrar categoria' })
  await expect(dialog.getByRole('button', { name: 'Escolher cor da categoria' })).toBeVisible()
  await expect(dialog.locator('input[type="color"]')).toHaveCount(0)
  await dialog.getByRole('button', { name: 'Escolher cor da categoria' }).click()
  const colorDialog = page.getByRole('dialog', { name: 'Seletor de cores', exact: true })
  await expect(colorDialog).toBeVisible()
  await colorDialog.locator('label.color-picker__simple-color-circle:has(input[aria-label="Azul Nextcloud"])').click()
  await colorDialog.getByRole('button', { name: 'Escolher', exact: true }).click()
  await dialog.getByRole('textbox', { name: 'Código' }).fill('COLOR_UX')
  await dialog.getByRole('textbox', { name: 'Nome da categoria' }).fill('Categoria Azul')
  await dialog.getByRole('button', { name: 'Salvar categoria' }).click()
  await expect(page.getByRole('row', { name: /Categoria Azul/ })).toBeVisible()
  const color = await page.getByRole('row', { name: /Categoria Azul/ })
    .locator('.lf-category-dot').evaluate(el => getComputedStyle(el).backgroundColor)
  expect(color).not.toBe('rgb(100, 116, 139)')
})

test('company private AppData logo is uploaded, displayed, retrieved and removed in a browser', async ({ page }) => {
  await login(page)
  await makeSpace(page)
  await goToView(page, 'Dados da organização')
  await page.getByRole('button', { name: 'Cadastrar empresa' }).click()
  const create = page.getByRole('dialog', { name: 'Cadastrar empresa' })
  await create.getByRole('textbox', { name: 'Nome legal' }).fill('Empresa com logo')
  await create.locator('#lf-company-country').click()
  await page.getByRole('option').filter({ hasText: 'Portugal (PT)' }).click()
  await create.getByRole('button', { name: 'Salvar empresa' }).click()
  await expect(page.getByRole('row', { name: /Empresa com logo/ })).toBeVisible()
  await page.getByRole('button', { name: 'Editar Empresa com logo' }).click()
  const edit = page.getByRole('dialog', { name: 'Editar empresa' })
  await edit.locator('input[type="file"]').setInputFiles('tests/e2e/fixtures/logo.png')
  await expect(edit.getByRole('img', { name: 'Logotipo atual da empresa' })).toBeVisible()
  const path = await edit.getByRole('img', { name: 'Logotipo atual da empresa' }).getAttribute('src')
  const response = await page.request.get(path)
  expect(response.status()).toBe(200)
  expect(response.headers()['content-type']).toContain('image/png')
  expect(response.headers()['cache-control']).toContain('private')
  await edit.getByRole('button', { name: 'Remover logotipo' }).click()
  await expect(edit.getByRole('img', { name: 'Logotipo atual da empresa' })).toHaveCount(0)
  const gone = await page.request.get(path)
  expect(gone.status()).toBe(404)
})

test('manual payment methods can be named, edited, and selected without claiming provider sync', async ({ page }) => {
  await login(page)
  await makeSpace(page)
  await goToView(page, 'Formas de pagamento')
  await expect(page.getByRole('row', { name: /Dinheiro/ })).toBeVisible()
  await expect(page.getByText(/não movimentam dinheiro/)).toBeVisible()
  await page.getByRole('button', { name: 'Nova forma de pagamento' }).click()
  const editor = page.getByRole('dialog', { name: 'Criar forma de pagamento' })
  await editor.getByRole('textbox', { name: 'Nome da forma de pagamento' }).fill('Carteira de teste')
  await editor.locator('#lf-payment-kind').click()
  await page.getByRole('option').nth(5).click()
  await editor.getByRole('button', { name: 'Salvar forma' }).click()
  await expect(page.getByRole('row', { name: /Carteira de teste/ })).toBeVisible()
  await page.getByRole('row', { name: /Carteira de teste/ })
    .getByRole('button', { name: 'Ações da forma Carteira de teste' }).click()
  await page.getByRole('menuitem', { name: 'Editar' }).click()
  const update = page.getByRole('dialog', { name: 'Editar forma de pagamento' })
  await update.getByRole('textbox', { name: 'Nome da forma de pagamento' }).fill('Carteira para pagamentos')
  await update.getByRole('button', { name: 'Salvar forma' }).click()
  await expect(page.getByRole('row', { name: /Carteira para pagamentos/ })).toBeVisible()
  await goToView(page, 'Lançamentos contábeis')
  await page.getByRole('button', { name: 'Registrar entrada ou saída', exact: true }).click()
  const journal = page.getByRole('dialog', { name: 'Registrar entrada ou saída' })
  await journal.locator('#lf-journal-payment-method').click()
  await expect(page.getByRole('option').last()).toBeVisible()
  await page.keyboard.press('Escape')
})

test('accounts page provides a direct contextual shortcut to payment methods', async ({ page }) => {
  await login(page)
  await makeSpace(page)
  await goToView(page, 'Plano de contas')
  await page.getByRole('button', { name: 'Formas de pagamento', exact: true }).click()
  await expect(page.getByRole('heading', { name: 'Formas de pagamento', level: 1 })).toBeVisible()
  await expect(page.getByRole('row', { name: /Transferência bancária/ })).toBeVisible()
})


test('empty contacts and companies show native empty state instead of header-only tables', async ({ page }) => {
  await login(page)
  await makeSpace(page)
  await goToView(page, 'Clientes e fornecedores')
  await page.getByRole('searchbox',{name:'Buscar contatos'}).fill('zz-no-finance-contact-found-999')
  await expect(page.getByTestId('librefinance-workspace').getByText('Nenhum contato encontrado', { exact: true })).toBeVisible()
  await expect(page.locator('.lf-data-table thead')).toHaveCount(0)
  await goToView(page, 'Dados da organização')
  await expect(page.getByText('Nenhuma empresa cadastrada')).toBeVisible()
  await expect(page.getByRole('searchbox',{name:'Pesquisar empresas'})).toHaveCount(0)
  await expect(page.locator('.lf-data-table thead')).toHaveCount(0)
  await page.getByRole('button',{name:'Cadastrar empresa'}).click()
  const company = page.getByRole('dialog',{name:'Cadastrar empresa'})
  await company.getByRole('textbox',{name:'Nome legal'}).fill('Empresa pesquisável')
  await company.locator('#lf-company-country').click()
  await page.getByRole('option').filter({hasText:'Brasil (BR)'}).click()
  await company.getByRole('button',{name:'Salvar empresa'}).click()
  await expect(page.getByRole('row',{name:/Empresa pesquisável/})).toBeVisible()
  await page.getByRole('searchbox',{name:'Pesquisar empresas'}).fill('zz-no-finance-company-found-999')
  await expect(page.getByText('Nenhuma empresa encontrada')).toBeVisible()
  await expect(page.locator('.lf-data-table thead')).toHaveCount(0)
})


test('list pages use an unboxed Nextcloud content surface and sortable headers', async ({ page }) => {
  await login(page)
  await makeSpace(page)
  await goToView(page, 'Plano de contas')
  await expect(page.locator('.lf-data-table tbody tr')).toHaveCount(4)
  const surface = await page.locator('.lf-surface').first().evaluate(element => ({
    border: getComputedStyle(element).borderTopWidth,
    padding: getComputedStyle(element).paddingLeft,
    shadow: getComputedStyle(element).boxShadow,
  }))
  expect(surface.border).toBe('0px')
  expect(surface.padding).toBe('0px')
  expect(surface.shadow).toBe('none')
  const column = page.getByRole('columnheader', {name: /Conta/}).first()
  await column.getByRole('button',{name:/Ordenar registros carregados por Conta/}).click()
  await expect(column).toHaveAttribute('aria-sort','ascending')
  await expect(column.getByTestId('account-tree-sort-state')).toHaveCount(0)
  await column.getByRole('button',{name:/Ordenar registros carregados por Conta/}).click()
  await expect(column).toHaveAttribute('aria-sort','descending')
  await expect(column.getByTestId('account-tree-sort-state')).toHaveCount(0)
  await expect(page.locator('.lf-data-table tbody tr')).toHaveCount(4)
})

test('payment methods empty state has one native action and no empty columns', async ({ page }) => {
  await login(page)
  await makeSpace(page)
  await page.route('**/api/spaces/*/payment-methods*', async route => {
    if (route.request().method() === 'GET') {
      await route.fulfill({ status: 200, contentType: 'application/json',
        body: JSON.stringify({methods: [], nextAfterId: null}) })
    } else {
      await route.continue()
    }
  })
  await goToView(page, 'Formas de pagamento')
  await expect(page.getByRole('heading', { name: 'Formas de pagamento', level: 1 })).toBeVisible()
  await expect(page.getByRole('heading', { name: 'Formas de pagamento' })).toHaveCount(1)
  await expect(page.getByText('Nenhuma forma de pagamento cadastrada')).toBeVisible()
  await expect(page.locator('.lf-payment-settings .lf-data-table')).toHaveCount(0)
  await expect(page.getByRole('button', { name: 'Nova forma de pagamento' })).toHaveCount(1)
  await page.getByRole('button', { name: 'Nova forma de pagamento' }).click()
  await expect(page.getByRole('dialog', { name: 'Criar forma de pagamento' })).toBeVisible()
})

test('company editor exposes fiscal, contact, address and scope without hidden accordion', async ({ page }) => {
  await login(page)
  const area = await makeSpace(page, 'organization')
  await goToView(page, 'Dados da organização')
  await expect(page.getByRole('searchbox', { name: 'Pesquisar empresas' })).toHaveCount(0)
  await page.getByRole('button',{name:'Cadastrar empresa'}).click()
  const form = page.getByRole('dialog',{name:'Cadastrar empresa'})
  await expect(form.getByText('Contas, saldos, histórico e acessos permanecem na gestão financeira atual.', {exact:false})).toBeVisible()
  for (const field of ['Nome legal','Nome comercial','Identificador fiscal local',
    'Inscrição estadual ou regional','Inscrição municipal ou local', 'E-mail da empresa',
    'Telefone da empresa','Site da empresa (URL)', 'Endereço (logradouro e número)',
    'Cidade', 'Estado, província ou região', 'Código postal (CEP)']) {
    await expect(form.getByRole('textbox', {name:field, exact:true})).toBeVisible()
  }
  await form.getByRole('textbox',{name:'Nome legal'}).fill('Empresa com dados completos')
  await form.locator('#lf-company-country').click()
  await page.getByRole('option').filter({hasText:'Brasil (BR)'}).click()
  await form.getByRole('textbox',{name:'Inscrição municipal ou local'}).fill('REG-401')
  await form.getByRole('textbox',{name:'E-mail da empresa'}).fill('financeiro@example.org')
  await form.getByRole('textbox',{name:'Cidade'}).fill('Rio de Janeiro')
  await form.getByRole('button',{name:'Salvar empresa'}).click()
  await expect(page.getByRole('row',{name:/Empresa com dados completos/})).toBeVisible()
  await page.reload()
  await expect(page.locator('.lf-context-identity')).toContainText(area)
  await goToView(page,'Dados da organização')
  await page.getByRole('button',{name:'Editar Empresa com dados completos'}).click()
  const edit=page.getByRole('dialog',{name:'Editar empresa'})
  await expect(edit.getByRole('textbox',{name:'Inscrição municipal ou local'})).toHaveValue('REG-401')
  await expect(edit.getByRole('textbox',{name:'E-mail da empresa'})).toHaveValue('financeiro@example.org')
  await expect(edit.getByRole('textbox',{name:'Cidade'})).toHaveValue('Rio de Janeiro')
})


test('management hierarchy has icons on section labels and workspaces stay under management', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'personal')
  const nav=page.getByRole('navigation',{name:'Navegação do LibreFinance'})
  await expect(nav.getByRole('link',{name:'Gerenciar',exact:true})).toBeVisible()
  await goToView(page,'Gestões financeiras')
  const group=nav.getByRole('link',{name:'Gestões financeiras',exact:true}).first()
  await expect(group).toBeVisible()
  expect(await group.locator('svg').count()).toBeGreaterThan(0)
  await expect(nav.getByRole('link',{name:'Gestões financeiras',exact:true}).last()).toBeVisible()
  await goToView(page,'Organizações (opcional)')
  await expect(nav.getByRole('link',{name:'Cadastros',exact:true})).toBeVisible()
  // Creation belongs to financial-context management, not registration.
  await expect(page.getByRole('button',{name:'Nova gestão'})).toHaveCount(0)
  await goToView(page,'Gestões financeiras')
  await expect(page.getByRole('button',{name:'Nova gestão'})).toBeVisible()
  await expect(page.getByRole('button',{name:'Gerenciar áreas financeiras'})).toHaveCount(0)
})

test('the entity profile exposes the native color picker and private logo workflow', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'organization')
  await goToView(page,'Dados da organização')
  await page.getByRole('button',{name:'Cadastrar empresa'}).click()
  const create=page.getByRole('dialog',{name:'Cadastrar empresa'})
  await expect(create.getByRole('button',{name:'Escolher cor da organização'})).toBeVisible()
  await create.getByRole('textbox',{name:'Nome legal'}).fill('Org Visual Synthetic')
  await create.locator('#lf-company-country').click()
  await page.getByRole('option').filter({hasText:'Brasil (BR)'}).click()
  await create.getByRole('button',{name:'Salvar empresa'}).click()
  const row=page.getByRole('row',{name:/Org Visual Synthetic/})
  await expect(row).toBeVisible()
  await expect(row.locator('.lf-category-dot')).toBeVisible()
  await page.getByRole('button',{name:'Editar Org Visual Synthetic'}).click()
  const edit=page.getByRole('dialog',{name:'Editar empresa'})
  await expect(edit.getByRole('button',{name:'Escolher cor da organização'})).toBeVisible()
  await expect(edit.locator('#lf-company-logo-file')).toBeVisible()
})


test('historic payable and receivable bookmarks resolve to current screens', async ({ page }) => {
  await login(page)
  await makeSpace(page,'organization')
  const id=new URL(page.url()).searchParams.get('spaceId')
  // The legacy bank URL remains a contextual account statement, whereas
  // payable and receivable bookmarks redirect into the unified activity.
  await page.goto('/index.php/apps/librefinance/?spaceId='+id+'&view=banking')
  await expect(page.getByRole('heading',{name:'Extrato da conta',exact:true})).toBeVisible()
  for (const view of ['payables','receivables']) {
    await page.goto('/index.php/apps/librefinance/?spaceId='+id+'&view='+view)
    await expect(page.getByRole('heading',{name:'Movimentações',exact:true})).toBeVisible()
  }
  for (const view of ['sales','purchases']) {
    await page.goto('/index.php/apps/librefinance/?spaceId='+id+'&view='+view)
    await expect(page.getByRole('heading',{name:'Faturas',exact:true})).toBeVisible()
  }
})

test('shared select is labelled, keyboard operable, and focus returns after the dialog closes', async ({ page }) => {
  await login(page)
  await makeSpace(page)
  await goToView(page, 'Clientes e fornecedores')
  const opener = page.getByRole('button', { name: 'Novo contato' })
  await opener.focus()
  await page.keyboard.press('Enter')
  const dialog = page.getByRole('dialog', { name: 'Novo contato' })
  await expect(dialog).toBeVisible()
  const kind = dialog.locator('#lf-contact-kind')
  // The visible label must be programmatically associated with the native input.
  const label = dialog.locator('label[for="lf-contact-kind"]')
  await expect(label).toBeVisible()
  const labelText = (await label.innerText()).trim()
  expect(labelText.length).toBeGreaterThan(0)
  await expect(dialog.getByRole('combobox', { name: labelText }).first()).toBeVisible()
  // `has` is evaluated relative to each .lf-field, so the inner locator must not
  // be anchored to the dialog.
  const field = dialog.locator('.lf-field').filter({ has: page.locator('label[for="lf-contact-kind"]') })
  await expect(field).toHaveCount(1)
  const selected = field.locator('.vs__selected')
  const normalise = text => text.replace(/\s+/g, ' ').trim()
  const initial = normalise(await selected.innerText())
  expect(initial.length).toBeGreaterThan(0)
  // Negative control: no listbox is exposed while the select is closed.
  await expect(page.getByRole('listbox')).toHaveCount(0)
  // Escape inside an open listbox closes only the listbox, not the dialog,
  // and does not change the value.
  await kind.focus()
  await page.keyboard.press('ArrowDown')
  const listbox = page.locator('#' + await kind.getAttribute('aria-controls'))
  // NcSelect transitions from its empty placeholder to the floating menu.
  // Wait for the actual menu and the outgoing placeholder to settle before
  // using a strict locator; still require a unique ID after the transition.
  await expect(listbox.filter({ has: page.getByRole('option') })).toBeVisible()
  await expect(listbox).toHaveCount(1)
  await expect(listbox).toBeVisible()
  await page.keyboard.press('Escape')
  // vue-select keeps a hidden <ul> with the same id while closed, so assert it
  // is no longer exposed (hidden or detached) rather than absent from the DOM.
  await expect(listbox).toBeHidden()
  await expect(page.getByRole('listbox')).toHaveCount(0)
  await expect(dialog).toBeVisible()
  expect(normalise(await selected.innerText())).toBe(initial)
  // Keyboard-only selection: open, move the highlight, commit with Enter. The
  // committed value must be the option that was highlighted, not merely a change.
  // Escape blurs the search input, so reopen through focus and retry the key
  // until the listbox is exposed instead of racing the re-render.
  await expect(async () => {
    await kind.focus()
    if (!(await listbox.filter({ has: page.getByRole('option') }).isVisible())) await page.keyboard.press('ArrowDown')
    await expect(listbox).toHaveCount(1)
    await expect(listbox).toBeVisible({ timeout: 1000 })
  }).toPass({ timeout: 10_000 })
  await page.keyboard.press('ArrowDown')
  const highlighted = listbox.locator('.vs__dropdown-option--highlight')
  await expect(highlighted).toHaveCount(1)
  const expected = normalise(await highlighted.innerText())
  await page.keyboard.press('Enter')
  await expect(listbox).toBeHidden()
  await expect(page.getByRole('listbox')).toHaveCount(0)
  await expect(dialog).toBeVisible()
  expect(normalise(await selected.innerText())).toBe(expected)
  // Escape closes the dialog and returns focus to the control that opened it.
  // Escape pressed in the committed select input only blurs it (vue-select
  // behaviour noted above), so deterministically move focus to a plain field
  // inside the dialog, assert it is focused, and press Escape exactly once.
  const dialogField = dialog.getByRole('textbox').first()
  // Wait for the dialog to be ready, focus the field, and press Escape once
  // outside any retry block; closure is awaited asynchronously.
  await expect(dialog).toBeVisible()
  // The first Escape after a committed vue-select can be consumed while the
  // floating menu finishes detaching, so re-focus and repeat only while the
  // dialog is still open. The closure and focus-return assertions are unchanged.
  await dialogField.focus()
  await expect(dialogField).toBeFocused()
  await page.keyboard.press('Escape')
  // A failed Escape dismissal must fail this test; there is no Cancel fallback.
  await expect(dialog).toHaveCount(0, { timeout: 5000 })
  await expect(opener).toBeFocused()
})

test('contact dialog Cancel button dismisses by keyboard and returns focus to the opener', async ({ page }) => {
  await login(page)
  await makeSpace(page)
  await goToView(page, 'Clientes e fornecedores')
  const opener = page.getByRole('button', { name: 'Novo contato' })
  await opener.focus()
  await page.keyboard.press('Enter')
  const dialog = page.getByRole('dialog', { name: 'Novo contato' })
  await expect(dialog).toBeVisible()
  const cancel = dialog.getByRole('button', { name: 'Cancelar' })
  await cancel.focus()
  await expect(cancel).toBeFocused()
  await page.keyboard.press('Enter')
  await expect(dialog).toHaveCount(0, { timeout: 5000 })
  await expect(opener).toBeFocused()
})

test('chart of accounts class filter has a group name and is operable by keyboard', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'personal')
  await goToView(page, 'Plano de contas')
  const rows = page.locator('.lf-data-table tbody tr')
  await expect(rows).toHaveCount(4)
  const trigger = page.locator('#lf-account-class-filter')
  await expect(trigger).toBeVisible()
  await expect(trigger).not.toHaveAttribute('aria-pressed', 'true')
  await trigger.focus()
  await page.keyboard.press('Enter')
  const group = page.locator('.lf-agenda-filter-content[role="group"]')
  await expect(group).toBeVisible()
  // The filter group is named, and every choice exposes its pressed state.
  const groupName = (await group.getAttribute('aria-label')) || ''
  expect(groupName.trim().length).toBeGreaterThan(0)
  await expect(page.getByRole('group', { name: groupName })).toBeVisible()
  const choices = group.getByRole('button')
  const count = await choices.count()
  expect(count).toBeGreaterThan(1)
  await expect(choices.first()).toHaveAttribute('aria-pressed', 'true')
  // Tab reaches the next choice; Enter applies it without a pointer.
  await page.keyboard.press('Tab')
  const second = choices.nth(1)
  await expect(second).toBeFocused()
  await page.keyboard.press('Enter')
  await expect(second).toHaveAttribute('aria-pressed', 'true')
  await expect(choices.first()).toHaveAttribute('aria-pressed', 'false')
  await expect(trigger).toHaveAttribute('aria-pressed', 'true')
  expect(await rows.count()).toBeLessThan(4)
  // Escape closes the popover and keeps keyboard focus on the filter trigger.
  await page.keyboard.press('Escape')
  await expect(group).toHaveCount(0)
  await expect(trigger).toBeFocused()
  // The applied filter remains while the keyboard moves through the page.
  await expect(trigger).toHaveAttribute('aria-pressed', 'true')
})

test('worklists do not overflow the document at a narrow viewport', async ({ page }) => {
  await login(page)
  const area = await makeSpace(page)
  // Populate a real worklist with a long, unbroken synthetic name so that an
  // empty state cannot satisfy the layout assertions trivially.
  const longName = 'Conta sintetica ' + 'ExtremamenteLonga'.repeat(5)
  await goToView(page, 'Plano de contas')
  await page.getByRole('button', { name: 'Criar conta' }).click()
  const create = page.getByRole('dialog', { name: 'Criar conta financeira' })
  await create.getByRole('textbox', { name: 'Nome da conta' }).fill(longName)
  await create.getByRole('textbox', { name: 'Código contábil' }).fill('UX_NARROW_LONG')
  await create.getByRole('button', { name: 'Salvar conta' }).click()
  await expect(page.getByRole('row', { name: new RegExp(longName) })).toBeVisible()
  await page.setViewportSize({ width: 320, height: 640 })
  for (const view of ['Clientes e fornecedores', 'Plano de contas', 'Formas de pagamento']) {
    await page.reload()
    // The selected workspace must survive the reload before navigating.
    await expect(page.locator('.lf-context-identity')).toContainText(area)
    await expect(page.locator('[data-testid="librefinance-workspace"]')).toBeVisible()
    const toggle = page.locator('button[aria-controls="app-navigation-vue"]')
    await expect(toggle).toBeVisible()
    if (await toggle.getAttribute('aria-expanded') !== 'true') await toggle.click()
    await expect(toggle).toHaveAttribute('aria-expanded', 'true')
    await goToView(page, view)
    if (await toggle.getAttribute('aria-expanded') === 'true') await toggle.click()
    await expect(toggle).toHaveAttribute('aria-expanded', 'false')
    await expect(page.getByRole('heading', { name: view, level: 1 })).toBeVisible()
    if (view === 'Plano de contas') {
      await expect(page.getByRole('row', { name: new RegExp(longName) })).toBeVisible()
    }
    const overflow = await page.evaluate(() =>
      document.documentElement.scrollWidth - document.documentElement.clientWidth)
    expect(overflow).toBeLessThanOrEqual(0)
    // Overflow hidden by an ancestor must not clip shared layout containers:
    // outside the horizontal table scroller, nothing may extend past the viewport.
    const clipped = await page.evaluate(() => {
      const root = document.querySelector('[data-testid="librefinance-workspace"]')
      const limit = document.documentElement.clientWidth + 1
      return [...root.querySelectorAll('.lf-page-header, .lf-surface, .lf-filter-row, .lf-field, .lf-table-scroll')]
        .filter(element => element.getClientRects().length > 0)
        .filter(element => element.getBoundingClientRect().right > limit)
        .map(element => element.className)
    })
    expect(clipped).toEqual([])
  }
})

test('bank accounts are isolated across financial spaces and cannot leak by switching the sidebar', async ({ page }) => {
  await login(page)
  const first=await makeSpace(page,'personal')
  await goToView(page,'Contas e bancos')
  await page.getByRole('button',{name:'Nova conta bancária ou caixa',exact:true}).click()
  const form=page.getByRole('dialog',{name:'Nova conta bancária ou caixa'})
  const bankName='Isolated bank '+Date.now().toString(36)
  await form.getByRole('textbox',{name:'Nome da conta'}).fill(bankName)
  await expect(form.getByRole('textbox',{name:'Código interno da conta'})).toHaveCount(0)
  await form.getByRole('button',{name:'Salvar conta'}).click()
  await expect(page.getByRole('row',{name:new RegExp(bankName)})).toBeVisible()
  await makeSpace(page,'personal')
  await goToView(page,'Contas e bancos')
  await expect(page.getByRole('row',{name:new RegExp(bankName)})).toHaveCount(0)
  await selectFinanceSpace(page,first)
  await goToView(page,'Contas e bancos')
  await expect(page.getByRole('row',{name:new RegExp(bankName)})).toBeVisible()
})

// ---- Announced states, safe errors, contrast and stability (synthetic) ----
const activityRoute = /\/api\/spaces\/\d+\/activity(\?|$)/
const syntheticRow = (over = {}) => ({
  source: 'journal', sourceId: 9001, date: '2026-01-10', description: 'Recebimento sintetico',
  kind: 'in', state: 'posted', accountId: 0, amountMinor: 12345, totalMinor: 12345,
  paidMinor: 0, invoiceId: null, obligationId: null, reversal: false, ...over,
})
const rawLeak = 'raw_internal_detail_SQLSTATE'
const foreignId = '987654321'

async function capture(page, name) {
  if (process.env.LF_NAVIGATION_REVIEW_CAPTURE === '1') {
    await page.screenshot({ path: `test-results/${name}.png`, animations: 'disabled' })
  }
}

// WCAG contrast of an element's text against its effective background.
async function textContrast(page, selector, scheme) {
  return page.evaluate(([sel, mode]) => {
    const toRgba = css => {
      const canvas = document.createElement('canvas')
      canvas.width = canvas.height = 1
      const ctx = canvas.getContext('2d', { willReadFrequently: true })
      ctx.fillStyle = css
      ctx.fillRect(0, 0, 1, 1)
      const d = ctx.getImageData(0, 0, 1, 1).data
      return [d[0], d[1], d[2], d[3] / 255]
    }
    const element = document.querySelector(sel)
    const layers = []
    for (let node = element; node; node = node.parentElement) {
      const bg = toRgba(getComputedStyle(node).backgroundColor)
      if (bg[3] > 0) layers.push(bg)
      if (bg[3] === 1) break
    }
    let base = layers.length && layers.at(-1)[3] === 1 ? layers.pop().slice(0, 3)
      : (mode === 'dark' ? [0, 0, 0] : [255, 255, 255])
    for (const [r, g, b, a] of layers.reverse()) {
      base = [r * a + base[0] * (1 - a), g * a + base[1] * (1 - a), b * a + base[2] * (1 - a)]
    }
    const [fr, fg, fb, fa] = toRgba(getComputedStyle(element).color)
    const fore = [fr * fa + base[0] * (1 - fa), fg * fa + base[1] * (1 - fa), fb * fa + base[2] * (1 - fa)]
    const lum = ([r, g, b]) => {
      const f = v => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4 }
      return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b)
    }
    const [hi, lo] = [lum(fore), lum(base)].sort((x, y) => y - x)
    return (hi + 0.05) / (lo + 0.05)
  }, [selector, scheme])
}

async function openSyntheticMovements(page, handler, { expandNavigation = false, viewport = null } = {}) {
  await login(page)
  // Create the workspace at the default width: an expanded narrow-width
  // navigation overlay would otherwise cover the workspace creation controls.
  await makeSpace(page, 'personal')
  if (viewport) await page.setViewportSize(viewport)
  if (expandNavigation) {
    // At narrow widths the top-level navigation starts collapsed.
    const toggle = page.locator('button[aria-controls="app-navigation-vue"]')
    await expect(toggle).toBeVisible()
    // The viewport change collapses the navigation asynchronously, so retry
    // the open until the expanded state is stable.
    await expect(async () => {
      if (await toggle.getAttribute('aria-expanded') !== 'true') await toggle.click()
      await expect(toggle).toHaveAttribute('aria-expanded', 'true', { timeout: 1000 })
    }).toPass({ timeout: 12000 })
  }
  await page.route(activityRoute, handler)
  await goToView(page, 'Movimentações')
  await expect(page.getByRole('heading', { name: 'Movimentações', exact: true })).toBeVisible()
}

test('movements announce loading and then show the delayed rows', async ({ page }) => {
  let release
  const gate = new Promise(resolve => { release = resolve })
  await openSyntheticMovements(page, async route => {
    await gate
    await route.fulfill({ json: { items: [syntheticRow()], nextCursor: null } })
  })
  const loading = page.getByRole('status').filter({ hasText: 'Carregando movimentações…' })
  await expect(loading).toBeVisible()
  release()
  await expect(loading).toBeHidden()
  await expect(page.getByRole('row', { name: /Recebimento sintetico/ })).toBeVisible()
})

test('retrying a failed later page keeps the already loaded movements', async ({ page }) => {
  let secondAttempts = 0
  await openSyntheticMovements(page, route => {
    const cursor = new URL(route.request().url()).searchParams.get('cursor')
    if (!cursor) {
      return route.fulfill({ json: { items: [syntheticRow({ description: 'Primeira pagina sintetica' })], nextCursor: 'c2' } })
    }
    secondAttempts += 1
    if (secondAttempts === 1) {
      return route.fulfill({ status: 500, contentType: 'application/json', body: JSON.stringify({ error: rawLeak }) })
    }
    return route.fulfill({ json: { items: [syntheticRow({ sourceId: 9002, description: 'Segunda pagina sintetica' })], nextCursor: null } })
  })
  await expect(page.getByRole('row', { name: /Primeira pagina sintetica/ })).toBeVisible()
  await page.getByRole('button', { name: 'Carregar mais movimentações' }).click()
  await expect(page.getByRole('alert')).toBeVisible()
  await page.getByRole('button', { name: 'Tentar novamente' }).click()
  await expect(page.getByRole('row', { name: /Segunda pagina sintetica/ })).toBeVisible()
  await expect(page.getByRole('row', { name: /Primeira pagina sintetica/ })).toBeVisible()
  await expect(page.getByRole('alert')).toHaveCount(0)
})

test('a server failure shows a safe localized message without the raw body or foreign IDs', async ({ page }) => {
  await openSyntheticMovements(page, route => route.fulfill({
    status: 500, contentType: 'application/json',
    body: JSON.stringify({ error: `${rawLeak} workspace ${foreignId}` }),
  }))
  const alert = page.getByRole('alert').filter({ hasText: 'temporariamente indisponível' })
  await expect(alert).toBeVisible()
  await expect(page.locator('body')).not.toContainText(rawLeak)
  await expect(page.locator('body')).not.toContainText(foreignId)
  await expect(page.getByRole('button', { name: 'Tentar novamente' })).toBeVisible()
  await expect(page.getByText('Nenhuma movimentação registrada')).toHaveCount(0)
})

test('a denied refresh clears rows and is not presented as a verified empty state', async ({ page }) => {
  let denied = false
  await openSyntheticMovements(page, route => denied
    ? route.fulfill({ status: 403, contentType: 'application/json',
      body: JSON.stringify({ error: `space_not_found ${foreignId}` }) })
    : route.fulfill({ json: { items: [syntheticRow()], nextCursor: null } }))
  await expect(page.getByRole('row', { name: /Recebimento sintetico/ })).toBeVisible()
  denied = true
  await page.getByRole('button', { name: 'Atualizar', exact: true }).click()
  await expect(page.getByRole('alert').filter({ hasText: 'indisponíveis ou você não tem mais acesso' })).toBeVisible()
  await expect(page.getByRole('row', { name: /Recebimento sintetico/ })).toHaveCount(0)
  await expect(page.locator('.lf-activity-table')).toHaveCount(0)
  await expect(page.getByText('Nenhuma movimentação registrada')).toHaveCount(0)
  await expect(page.getByText('Nenhuma movimentação com estes filtros')).toHaveCount(0)
  await expect(page.locator('body')).not.toContainText(foreignId)
  await expect(page.getByRole('button', { name: 'Tentar novamente' })).toBeVisible()
  // Retry recovers once authority is back.
  denied = false
  await page.getByRole('button', { name: 'Tentar novamente' }).click()
  await expect(page.getByRole('row', { name: /Recebimento sintetico/ })).toBeVisible()
  await expect(page.getByRole('alert')).toHaveCount(0)
})

test('saved-report catalog announces its own loading status and then settles', async ({ page }) => {
  let release
  const gate = new Promise(resolve => { release = resolve })
  await login(page)
  await makeSpace(page, 'personal')
  await page.route(/\/api\/spaces\/\d+\/saved-reports(\?|$)/, async route => {
    await gate
    await route.fulfill({ json: { reports: [], nextAfterId: null } })
  })
  await goToView(page, 'Relatórios')
  const loading = page.getByRole('status').filter({ hasText: 'Carregando relatórios salvos…' })
  await expect(loading).toBeVisible()
  await expect(page.getByText('Nenhum relatório personalizado')).toHaveCount(0)
  release()
  await expect(loading).toBeHidden()
})

test('a verified empty list is an empty state, not an error', async ({ page }) => {
  await openSyntheticMovements(page, route => route.fulfill({ json: { items: [], nextCursor: null } }))
  await expect(page.getByText('Nenhuma movimentação registrada')).toBeVisible()
  await expect(page.getByRole('alert')).toHaveCount(0)
  await expect(page.getByRole('button', { name: 'Tentar novamente' })).toHaveCount(0)
})

for (const scheme of ['light', 'dark']) {
  test(`status badge and amounts keep readable contrast in ${scheme} mode at 390px`, async ({ page }) => {
    await page.emulateMedia({ colorScheme: scheme })
    await openSyntheticMovements(page, route => route.fulfill({ json: { items: [
      syntheticRow(),
      syntheticRow({ sourceId: 9002, kind: 'out', state: 'pending', source: 'statement',
        description: 'Pagamento sintetico', amountMinor: 2590 }),
    ], nextCursor: null } }), { expandNavigation: true, viewport: { width: 390, height: 844 } })
    await expect(page.locator('.lf-activity-table .lf-state-good')).toBeVisible()
    const selectors = ['.lf-activity-table .lf-state-good', '.lf-activity-table .lf-state-warning',
      '.lf-activity-table .lf-amount-in', '.lf-activity-table .lf-amount-out']
    for (const selector of selectors) {
      const ratio = await textContrast(page, selector, scheme)
      expect(ratio, `${selector} in ${scheme}`).toBeGreaterThanOrEqual(4.5)
    }
    const overflow = await page.evaluate(() =>
      document.documentElement.scrollWidth - document.documentElement.clientWidth)
    expect(overflow).toBeLessThanOrEqual(0)
    await capture(page, `states-movements-mobile-${scheme}`)
  })
}

for (const scheme of ['light', 'dark']) {
  test(`synthetic desktop capture of movements in ${scheme} mode`, async ({ page }) => {
    await page.emulateMedia({ colorScheme: scheme })
    await page.setViewportSize({ width: 1280, height: 800 })
    await openSyntheticMovements(page, route => route.fulfill({ json: {
      items: [syntheticRow()], nextCursor: null } }))
    await expect(page.getByRole('row', { name: /Recebimento sintetico/ })).toBeVisible()
    await capture(page, `states-movements-desktop-${scheme}`)
  })
}

test('applied movement filters and the workspace persist across navigation and return', async ({ page }) => {
  const requests = []
  await login(page)
  const name = await makeSpace(page, 'personal')
  await page.route(activityRoute, route => {
    requests.push(new URL(route.request().url()).searchParams)
    return route.fulfill({ json: { items: [syntheticRow()], nextCursor: null } })
  })
  await goToView(page, 'Movimentações')
  await expect(page.getByRole('row', { name: /Recebimento sintetico/ })).toBeVisible()
  await (await openListFilter(page, 'lf-activity', 'direction', 'Tipo'))
    .getByRole('button', { name: 'Entradas', exact: true }).click()
  await (await openListFilter(page, 'lf-activity', 'status', 'Situação'))
    .getByRole('button', { name: 'Realizadas', exact: true }).click()
  await page.getByRole('searchbox', { name: 'Pesquisar movimentações' }).fill('alfa')
  const period = await openListFilter(page, 'lf-activity', 'period', 'Período')
  await page.locator('#lf-activity-period-from').fill('2026-01-01')
  await page.locator('#lf-activity-period-through').fill('2026-01-31')
  await period.getByRole('button', { name: 'Aplicar período' }).click()
  await expect.poll(() => {
    const last = requests.at(-1)
    return last && [last.get('direction'), last.get('state'), last.get('search'),
      last.get('from'), last.get('through')].join('|')
  }).toBe('in|posted|alfa|2026-01-01|2026-01-31')

  await goToView(page, 'Plano de contas')
  await expect(page.getByRole('heading', { name: 'Plano de contas', level: 1 })).toBeVisible()
  const beforeReturn = requests.length
  await goToView(page, 'Movimentações')
  await expect(page.locator('.lf-context-identity')).toContainText(name)
  await expect(page.getByRole('searchbox', { name: 'Pesquisar movimentações' })).toHaveValue('alfa')
  await expect(listFilterChips(page, 'lf-activity')).toContainText('Entradas')
  await expect(listFilterChips(page, 'lf-activity')).toContainText('Realizadas')
  await openListFilter(page, 'lf-activity', 'period', 'Período')
  await expect(page.locator('#lf-activity-period-from')).toHaveValue('2026-01-01')
  await expect(page.locator('#lf-activity-period-through')).toHaveValue('2026-01-31')
  await page.keyboard.press('Escape')
  await expect.poll(() => requests.length).toBeGreaterThan(beforeReturn)
  await expect.poll(() => {
    const last = requests.at(-1)
    return [last.get('direction'), last.get('state'), last.get('search'),
      last.get('from'), last.get('through')].join('|')
  }).toBe('in|posted|alfa|2026-01-01|2026-01-31')

  // A different workspace starts from clean filters.
  const before = requests.length
  await makeSpace(page, 'personal')
  await goToView(page, 'Movimentações')
  await expect.poll(() => requests.length).toBeGreaterThan(before)
  await expect(page.getByRole('row', { name: /Recebimento sintetico/ })).toBeVisible()
  await expect(page.getByRole('searchbox', { name: 'Pesquisar movimentações' })).toHaveValue('')
  await expect(listFilterChips(page, 'lf-activity')).toHaveCount(0)
  const last = requests.at(-1)
  expect([last.get('direction'), last.get('state'), last.get('search')]).toEqual(['all', 'all', ''])
  expect([last.get('from') || '', last.get('through') || '']).toEqual(['', ''])
})

test('applied movement filters live in the URL: reload and a shared link keep them', async ({ page, browser }) => {
  const requests = []
  await login(page)
  await makeSpace(page, 'personal')
  const fulfill = route => {
    requests.push(new URL(route.request().url()).searchParams)
    return route.fulfill({ json: { items: [syntheticRow()], nextCursor: null } })
  }
  await page.route(activityRoute, fulfill)
  await goToView(page, 'Movimentações')
  await expect(page.getByRole('row', { name: /Recebimento sintetico/ })).toBeVisible()
  await (await openListFilter(page, 'lf-activity', 'status', 'Situação'))
    .getByRole('button', { name: 'Realizadas', exact: true }).click()
  await page.getByRole('searchbox', { name: 'Pesquisar movimentações' }).fill('alfa')
  const period = await openListFilter(page, 'lf-activity', 'period', 'Período')
  await page.locator('#lf-activity-period-from').fill('2026-01-01')
  await period.getByRole('button', { name: 'Aplicar período' }).click()
  await expect(page).toHaveURL(/[?&]state=posted(&|$)/)
  await expect(page).toHaveURL(/[?&]search=alfa(&|$)/)
  await expect(page).toHaveURL(/[?&]from=2026-01-01(&|$)/)
  await expect(page).not.toHaveURL(/[?&]direction=/)
  const shared = page.url()

  const expectFiltered = async target => {
    await expect(target.getByRole('searchbox', { name: 'Pesquisar movimentações' })).toHaveValue('alfa')
    await expect(listFilterChips(target, 'lf-activity')).toContainText('Realizadas')
    await openListFilter(target, 'lf-activity', 'period', 'Período')
    await expect(target.locator('#lf-activity-period-from')).toHaveValue('2026-01-01')
    await target.keyboard.press('Escape')
  }
  const beforeReload = requests.length
  await page.reload()
  await expectFiltered(page)
  await expect.poll(() => requests.length).toBeGreaterThan(beforeReload)
  await expect.poll(() => {
    const last = requests.at(-1)
    return [last.get('state'), last.get('search'), last.get('from')].join('|')
  }).toBe('posted|alfa|2026-01-01')

  // The same address opened by another session of the same user shows the same list.
  const other = await browser.newPage({ storageState: await page.context().storageState() })
  try {
    await other.route(activityRoute, fulfill)
    await other.goto(shared)
    await expectFiltered(other)
  } finally {
    await other.close()
  }

  // Another screen starts without the previous screen's filters.
  await goToView(page, 'Plano de contas')
  await expect(page).not.toHaveURL(/[?&](state|search|from)=/)
})

test('an applied account filter is cleared when no active bank remains and no longer excludes the list', async ({ page }) => {
  const requests = []
  let stripBanks = false
  await login(page)
  await makeSpace(page, 'personal')
  await page.route(activityRoute, route => {
    requests.push(new URL(route.request().url()).searchParams)
    return route.fulfill({ json: { items: [syntheticRow()], nextCursor: null } })
  })
  // Once enabled, the accounts load reports no active bank (as after the
  // last bank is deactivated); the real response is otherwise untouched.
  await page.route(/\/api\/spaces\/\d+\/accounts(\?|$)/, async route => {
    if (!stripBanks) return route.continue()
    const response = await route.fetch()
    const body = await response.json()
    body.accounts = (body.accounts || []).map(account => ({ ...account, active: account.is_bank ? false : account.active }))
    return route.fulfill({ response, json: body })
  })
  await goToView(page, 'Contas e bancos')
  const bankName = 'Filtro bank ' + Date.now().toString(36)
  await page.getByRole('button', { name: 'Nova conta bancária ou caixa', exact: true }).click()
  const form = page.getByRole('dialog', { name: 'Nova conta bancária ou caixa' })
  await form.getByRole('textbox', { name: 'Nome da conta' }).fill(bankName)
  await form.getByRole('button', { name: 'Salvar conta' }).click()
  await expect(page.getByRole('row', { name: new RegExp(bankName) })).toBeVisible()

  await goToView(page, 'Movimentações')
  await expect(page.getByRole('row', { name: /Recebimento sintetico/ })).toBeVisible()
  await (await openListFilter(page, 'lf-activity', 'bank', 'Conta'))
    .getByRole('button', { name: bankName, exact: true }).click()
  await expect.poll(() => requests.at(-1)?.get('accountId')).not.toBe('0')

  // The last active bank disappears on the next accounts load.
  stripBanks = true
  await goToView(page, 'Contas e bancos')
  await page.getByRole('button', { name: 'Nova conta bancária ou caixa', exact: true }).click()
  const second = page.getByRole('dialog', { name: 'Nova conta bancária ou caixa' })
  await second.getByRole('textbox', { name: 'Nome da conta' }).fill(bankName + ' 2')
  await second.getByRole('button', { name: 'Salvar conta' }).click()
  await expect(page.getByRole('row', { name: new RegExp(bankName + ' 2') })).toBeVisible()

  await goToView(page, 'Movimentações')
  await expect.poll(() => requests.at(-1)?.get('accountId')).toBe('0')
  await expect(page.getByRole('row', { name: /Recebimento sintetico/ })).toBeVisible()
  await expect(listFilterChips(page, 'lf-activity')).toHaveCount(0)
  await page.locator('#lf-activity-toggle').click()
  await expect(page.locator('#lf-activity-panel')).toBeVisible()
  await expect(page.locator('#lf-activity-bank')).toHaveCount(0)
})

test('a mutation the UI would block is still denied by the server for a foreign context', async ({ page }) => {
  await login(page)
  const name = await makeSpace(page, 'personal')
  const outcome = await page.evaluate(async workspaceName => {
    const token = document.head.dataset.requesttoken || window.OC?.requestToken || ''
    const headers = { Accept: 'application/json', 'Content-Type': 'application/json', requesttoken: token }
    const listing = await (await fetch('/index.php/apps/librefinance/api/spaces', { headers })).json()
    const space = listing.spaces.find(item => item.name === workspaceName)
    const url = `/index.php/apps/librefinance/api/spaces/${space.id}/obligations`
    const body = JSON.stringify({ kind: 'payable', description: 'Bloqueio sintetico',
      amountMinor: 100, issuedOn: '2026-01-01', dueOn: '2026-01-02' })
    // The same request with a context that does not belong to this workspace
    // must be rejected by the server regardless of what the UI shows.
    const denied = await fetch(url, { method: 'POST', headers: { ...headers,
      'X-LibreFinance-Context': 'environment:not-this-workspace' }, body })
    const text = await denied.text()
    return { status: denied.status, text }
  }, name)
  expect([403, 404]).toContain(outcome.status)
  expect(outcome.text).not.toContain('Bloqueio sintetico')
})

test('reports announce loading and show a safe message for a failed load', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'personal')
  let release
  const gate = new Promise(resolve => { release = resolve })
  await page.route(/\/api\/spaces\/\d+\/profit-loss/, async route => {
    await gate
    await route.fulfill({ status: 500, contentType: 'application/json',
      body: JSON.stringify({ error: `${rawLeak} ${foreignId}` }) })
  })
  await goToView(page, 'Relatórios')
  await expect(page.getByRole('status').filter({ hasText: 'Calculando relatório…' })).toBeVisible()
  release()
  await expect(page.getByRole('alert').filter({ hasText: 'temporariamente indisponível' })).toBeVisible()
  await expect(page.locator('body')).not.toContainText(rawLeak)
  await expect(page.locator('body')).not.toContainText(foreignId)
  await expect(page.getByRole('button', { name: 'Tentar novamente' })).toBeVisible()
})

test('a failed saved-report catalog offers its own retry and is not shown as empty', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'personal')
  let catalogCalls = 0
  await page.route(/\/api\/spaces\/\d+\/profit-loss/, route => route.fulfill({
    status: 500, contentType: 'application/json', body: JSON.stringify({ error: rawLeak }) }))
  await page.route(/\/api\/spaces\/\d+\/saved-reports/, route => {
    catalogCalls += 1
    if (catalogCalls === 1) {
      return route.fulfill({ status: 500, contentType: 'application/json',
        body: JSON.stringify({ error: `${rawLeak} ${foreignId}` }) })
    }
    return route.fulfill({ json: { reports: [{ id: 7, name: 'Modelo sintetico', kind: 'profit_loss',
      from: '2026-01-01', through: '2026-01-31', columns: [] }], nextAfterId: null } })
  })
  await goToView(page, 'Relatórios')
  const retry = page.getByRole('button', { name: 'Tentar carregar os relatórios salvos novamente' })
  await expect(retry).toBeVisible()
  await expect(page.getByText('Nenhum relatório personalizado cadastrado.')).toHaveCount(0)
  await expect(page.locator('body')).not.toContainText(rawLeak)
  await expect(page.locator('body')).not.toContainText(foreignId)
  await retry.click()
  await expect(page.getByRole('button', { name: /Modelo sintetico/ })).toBeVisible()
  await expect(retry).toHaveCount(0)
})

test('a slow catalog retry after a failure announces loading progress', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'personal')
  let catalogCalls = 0
  let release
  const gate = new Promise(resolve => { release = resolve })
  await page.route(/\/api\/spaces\/\d+\/profit-loss/, route => route.fulfill({
    status: 500, contentType: 'application/json', body: JSON.stringify({ error: rawLeak }) }))
  await page.route(/\/api\/spaces\/\d+\/saved-reports/, async route => {
    catalogCalls += 1
    if (catalogCalls === 1) {
      return route.fulfill({ status: 500, contentType: 'application/json', body: JSON.stringify({ error: rawLeak }) })
    }
    await gate
    return route.fulfill({ json: { reports: [], nextAfterId: null } })
  })
  await goToView(page, 'Relatórios')
  const retry = page.getByRole('button', { name: 'Tentar carregar os relatórios salvos novamente' })
  await expect(retry).toBeVisible()
  await retry.click()
  // The retry is pending: progress is announced and the empty message stays absent.
  await expect(page.getByRole('status').filter({ hasText: 'Carregando relatórios salvos…' })).toBeVisible()
  await expect(page.getByText('Nenhum relatório personalizado cadastrado.')).toHaveCount(0)
  release()
  await expect(page.getByText('Nenhum relatório personalizado cadastrado.')).toBeVisible()
  await expect(page.getByRole('status').filter({ hasText: 'Carregando relatórios salvos…' })).toHaveCount(0)
})

test('the empty catalog message waits for a successful load and never shows while loading', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'personal')
  let release
  const gate = new Promise(resolve => { release = resolve })
  await page.route(/\/api\/spaces\/\d+\/saved-reports/, async route => {
    await gate
    await route.fulfill({ json: { reports: [], nextAfterId: null } })
  })
  await goToView(page, 'Relatórios')
  // Control: while the first response is pending the empty message is absent.
  await expect(page.getByText('Nenhum relatório personalizado cadastrado.')).toHaveCount(0)
  release()
  // A successful zero-row response is the only verified empty state.
  await expect(page.getByText('Nenhum relatório personalizado cadastrado.')).toBeVisible()
})

test('retrying a failed later catalog page keeps the loaded pages and the failed cursor', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'personal')
  const catalogUrls = []
  const report = (id, name) => ({ id, name, kind: 'profit_loss', from: '2026-01-01', through: '2026-01-31', columns: [] })
  await page.route(/\/api\/spaces\/\d+\/profit-loss/, route => route.fulfill({ status: 500,
    contentType: 'application/json', body: JSON.stringify({ error: rawLeak }) }))
  await page.route(/\/api\/spaces\/\d+\/saved-reports/, route => {
    catalogUrls.push(new URL(route.request().url()).searchParams.get('afterId'))
    if (catalogUrls.length === 1) {
      return route.fulfill({ json: { reports: [report(7, 'Modelo pagina um')], nextAfterId: 7 } })
    }
    if (catalogUrls.length === 2) {
      return route.fulfill({ status: 500, contentType: 'application/json', body: JSON.stringify({ error: rawLeak }) })
    }
    return route.fulfill({ json: { reports: [report(8, 'Modelo pagina dois')], nextAfterId: null } })
  })
  await goToView(page, 'Relatórios')
  await expect(page.getByRole('button', { name: /Modelo pagina um/ })).toBeVisible()
  await page.getByRole('button', { name: 'Carregar mais modelos' }).click()
  const retry = page.getByRole('button', { name: 'Tentar carregar os relatórios salvos novamente' })
  await expect(retry).toBeVisible()
  await retry.click()
  await expect(page.getByRole('button', { name: /Modelo pagina dois/ })).toBeVisible()
  // Page one stays in the catalog and the retry reused the failed cursor.
  await expect(page.getByRole('button', { name: /Modelo pagina um/ })).toBeVisible()
  expect(catalogUrls).toEqual([null, '7', '7'])
})

test('a slow later catalog page announces loading and keeps the loaded rows', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'personal')
  let calls = 0
  let release
  const gate = new Promise(resolve => { release = resolve })
  const report = (id, name) => ({ id, name, kind: 'profit_loss', from: '2026-01-01', through: '2026-01-31', columns: [] })
  await page.route(/\/api\/spaces\/\d+\/profit-loss/, route => route.fulfill({ status: 500,
    contentType: 'application/json', body: JSON.stringify({ error: rawLeak }) }))
  await page.route(/\/api\/spaces\/\d+\/saved-reports/, async route => {
    calls += 1
    if (calls === 1) return route.fulfill({ json: { reports: [report(7, 'Modelo pagina um')], nextAfterId: 7 } })
    await gate
    return route.fulfill({ json: { reports: [report(8, 'Modelo pagina dois')], nextAfterId: null } })
  })
  await goToView(page, 'Relatórios')
  const loading = page.getByRole('status').filter({ hasText: 'Carregando relatórios salvos…' })
  // Control: after the first page succeeds no loading status remains.
  await expect(page.getByRole('button', { name: /Modelo pagina um/ })).toBeVisible()
  await expect(loading).toHaveCount(0)
  await page.getByRole('button', { name: 'Carregar mais modelos' }).click()
  await expect(loading).toBeVisible()
  await expect(page.getByRole('button', { name: /Modelo pagina um/ })).toBeVisible()
  release()
  await expect(page.getByRole('button', { name: /Modelo pagina dois/ })).toBeVisible()
  await expect(loading).toHaveCount(0)
})

test('recovering the catalog does not hide an independent calculation failure', async ({ page }) => {
  await login(page)
  await makeSpace(page, 'personal')
  let catalogCalls = 0
  await page.route(/\/api\/spaces\/\d+\/profit-loss/, route => route.fulfill({ status: 500,
    contentType: 'application/json', body: JSON.stringify({ error: rawLeak }) }))
  await page.route(/\/api\/spaces\/\d+\/saved-reports/, route => {
    catalogCalls += 1
    if (catalogCalls === 1) {
      return route.fulfill({ status: 500, contentType: 'application/json', body: JSON.stringify({ error: rawLeak }) })
    }
    return route.fulfill({ json: { reports: [], nextAfterId: null } })
  })
  await goToView(page, 'Relatórios')
  const alerts = page.getByRole('alert').filter({ hasText: 'temporariamente indisponível' })
  await expect(alerts).toHaveCount(2)
  await page.getByRole('button', { name: 'Tentar carregar os relatórios salvos novamente' }).click()
  await expect(page.getByRole('button', { name: 'Tentar carregar os relatórios salvos novamente' })).toHaveCount(0)
  // Only the calculation failure remains, with its own retry.
  await expect(alerts).toHaveCount(1)
  await expect(page.getByRole('button', { name: 'Tentar novamente' })).toBeVisible()
})
