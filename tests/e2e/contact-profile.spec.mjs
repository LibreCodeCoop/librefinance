// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, expect } from '@playwright/test'
import { login, makeSpace, goToView, openRowAction, selectFinanceSpace, useWholeImage } from './helpers.mjs'

test('native contact profiles keep billing and shipping distinct and preserve legacy fields', async ({ page }) => {
  test.setTimeout(120_000)
  await login(page)
  await makeSpace(page, 'organization')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  async function request(method, path, status, data) {
    const response = await page.request.fetch(api + path, {
      method, headers, ...(data === undefined ? {} : { data }),
    })
    expect(response.status(), method + ' ' + path).toBe(status)
    return response.json()
  }
  const name = 'Synthetic profile customer ' + Date.now().toString(36)
  await goToView(page, 'Clientes e fornecedores')
  await page.getByRole('button', { name: 'Novo contato', exact: true }).click()
  const create = page.getByRole('dialog', { name: 'Novo contato', exact: true })
  await expect(create).toBeVisible()
  await create.getByRole('textbox', { name: 'Nome', exact: true }).fill(name)
  const section = create.getByRole('region', { name: 'Perfil do contato' })
  await section.locator('summary').filter({ hasText: 'Perfil do contato' }).click()
  await section.getByRole('textbox', { name: 'Pessoa de contato' }).fill('Pessoa Sintética')
  await section.getByRole('textbox', { name: 'Telefone', exact: true }).fill('+55 21 0000-0000')
  await section.locator('summary').filter({ hasText: 'Endereço de cobrança' }).click()
  const billing = section.getByRole('group', { name: 'Endereço de cobrança', exact: true })
  await billing.getByRole('textbox', { name: 'Endereço, linha 1' }).fill('Rua Exemplo, 10')
  await billing.getByRole('textbox', { name: 'Cidade', exact: true }).fill('Rio de Janeiro')
  await billing.getByRole('textbox', { name: 'Código postal (CEP)' }).fill('00123-000')
  await billing.getByRole('textbox', { name: 'País (ISO 2)', exact: true }).fill('BR')
  await section.locator('summary').filter({ hasText: 'Endereço de entrega' }).click()
  const shipping = section.getByRole('group', { name: 'Endereço de entrega', exact: true })
  await shipping.getByRole('textbox', { name: 'Endereço, linha 1' }).fill('Synthetic Street, 2')
  await shipping.getByRole('textbox', { name: 'Cidade', exact: true }).fill('Lisboa')
  await shipping.getByRole('textbox', { name: 'País (ISO 2)', exact: true }).fill('PT')
  if (process.env.LF_CONTACT_PROFILE_CAPTURE === '1') {
    await shipping.scrollIntoViewIfNeeded()
    await page.screenshot({ path: 'test-results/contact-profile-create.png', animations: 'disabled' })
  }
  await create.getByRole('button', { name: 'Salvar cadastro', exact: true }).click()
  await expect(create).toHaveCount(0)
  const row = page.getByRole('row').filter({ hasText: name })
  await expect(row).toBeVisible()
  const data = (await request('GET', '/contacts', 200)).contacts.find(c => c.name === name)
  expect(data.profile).toMatchObject({
    contactPerson: 'Pessoa Sintética', phone: '+55 21 0000-0000',
    billingAddress: { line1: 'Rua Exemplo, 10', city: 'Rio de Janeiro', postalCode: '00123-000', country: 'BR' },
    shippingAddress: { line1: 'Synthetic Street, 2', city: 'Lisboa', country: 'PT' },
  })
  await row.getByRole('button', { name: 'Editar ' + name, exact: true }).click()
  const edit = page.getByRole('dialog', { name: 'Editar contato', exact: true })
  await expect(edit).toBeVisible()
  const editing = edit.getByRole('region', { name: 'Perfil do contato' })
  await editing.locator('summary').filter({ hasText: 'Endereço de cobrança' }).click()
  const editingBilling = editing.getByRole('group', { name: 'Endereço de cobrança', exact: true })
  await expect(editingBilling.getByRole('textbox', { name: 'Código postal (CEP)' })).toHaveValue('00123-000')
  // A separate authorized API caller changes an unrelated optional field
  // after the dialog opens; submitting only the edited field preserves it.
  await request('PUT', '/contacts/' + data.id, 200, {
    name, kind: data.kind, active: false, profile: { phone: '+55 21 9999-9999' },
  })
  await editingBilling.getByRole('textbox', { name: 'Cidade', exact: true }).fill('São José')
  await edit.getByRole('button', { name: 'Salvar cadastro', exact: true }).click()
  await expect(edit).toHaveCount(0)
  const changed = (await request('GET', '/contacts', 200)).contacts.find(c => c.id === data.id)
  expect(changed.profile.phone).toBe('+55 21 9999-9999')
  expect(changed.profile.billingAddress.city).toBe('São José')
  expect(changed.profile.shippingAddress).toEqual(data.profile.shippingAddress)
  expect(changed.active).toBe(false)
  await expect(row).toContainText('Inativo')
  // An explicit lifecycle change still works from the updated dialog.
  await row.getByRole('button', { name: 'Editar ' + name, exact: true }).click()
  await expect(edit).toBeVisible()
  await edit.getByText('Registro ativo', { exact: true }).click()
  await edit.getByRole('button', { name: 'Salvar cadastro', exact: true }).click()
  await expect(edit).toHaveCount(0)
  await expect(row.getByText('Ativo', { exact: true })).toBeVisible()
  const restored = (await request('GET', '/contacts', 200)).contacts.find(c => c.id === data.id)
  expect(restored.active).toBe(true)
  expect(restored.profile).toEqual(changed.profile)
})

test('pending contact searches do not expose selectable results from an older query or workspace', async ({ page }) => {
  test.setTimeout(120_000)
  await login(page)
  const first = await makeSpace(page, 'organization')
  const firstId = new URL(page.url()).searchParams.get('spaceId')
  const name = 'Synthetic private contact ' + Date.now().toString(36)
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const response = await page.request.post('/index.php/apps/librefinance/api/spaces/' + firstId + '/contacts', {
    headers, data: { name, kind: 'customer', profile: { phone: '+55 21 1234-5678' } },
  })
  expect(response.status()).toBe(201)
  const second = await makeSpace(page, 'organization')
  await selectFinanceSpace(page, first)
  await goToView(page, 'Clientes e fornecedores')
  const search = page.getByRole('searchbox', { name: 'Buscar contatos' })
  const row = page.getByRole('row').filter({ hasText: name })
  const initialResult = page.waitForResponse(response =>
    new URL(response.url()).pathname.endsWith('/contacts')
    && new URL(response.url()).searchParams.get('search') === name
    && response.ok())
  await search.fill(name)
  await initialResult
  await expect(row).toBeVisible()
  // Hold a real authorized result for a different query. Until it arrives,
  // previously returned rows must not be actionable.
  const term = name.slice(0, -1)
  const pattern = '**/api/spaces/' + firstId + '/contacts?*'
  let started, release, finished
  const requested = new Promise(resolve => { started = resolve })
  const gate = new Promise(resolve => { release = resolve })
  const completed = new Promise(resolve => { finished = resolve })
  const handler = async route => {
    if (new URL(route.request().url()).searchParams.get('search') !== term) return route.continue()
    const result = await route.fetch()
    started()
    await gate
    try {
      await route.fulfill({ response: result })
    } finally {
      finished()
    }
  }
  await page.route(pattern, handler)
  try {
    await search.fill(term)
    await requested
    // They wait dimmed and inert: neither the mouse nor the keyboard reaches them.
    await expect(row).toHaveCount(1)
    await expect(page.locator('#lf-contacts-table tbody')).toHaveJSProperty('inert', true)
    await page.getByRole('button', { name: 'Editar ' + name }).click({ force: true })
    await expect(page.getByRole('dialog')).toHaveCount(0)
    await selectFinanceSpace(page, second)
    await goToView(page, 'Clientes e fornecedores')
    release()
    await completed
    await expect(search).toBeVisible()
    await expect(row).toHaveCount(0)
    await expect(page.getByRole('dialog')).toHaveCount(0)
  } finally {
    release()
    await page.unroute(pattern, handler)
  }
})

test('denied contact refresh removes previously loaded profiles from the selected workspace', async ({ page }) => {
  test.setTimeout(120_000)
  await login(page)
  await makeSpace(page, 'organization')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const name = 'Synthetic revoked contact ' + Date.now().toString(36)
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const response = await page.request.post('/index.php/apps/librefinance/api/spaces/' + spaceId + '/contacts', {
    headers, data: { name, kind: 'customer', profile: { phone: '+55 21 1234-5678' } },
  })
  expect(response.status()).toBe(201)
  await page.reload()
  await goToView(page, 'Clientes e fornecedores')
  const row = page.getByRole('row').filter({ hasText: name })
  await expect(row).toBeVisible()
  const refresh = page.getByRole('button', { name: 'Atualizar dados', exact: true })
  const path = '**/api/spaces/' + spaceId + '/contacts'
  // Simulate an explicit denial while other workspace endpoints still succeed.
  await page.route(path, route => route.fulfill({ status: 403, json: { error: 'permission_denied' } }))
  try {
    await refresh.click()
    await expect(page.getByRole('alert').filter({ hasText: 'Falha ao carregar: contacts' })).toBeVisible()
    await expect(row).toHaveCount(0)
    await expect(page.getByRole('button', { name: 'Editar ' + name })).toHaveCount(0)
    await expect(page.getByRole('dialog')).toHaveCount(0)
  } finally {
    await page.unroute(path)
  }
  await refresh.click()
  await expect(row).toBeVisible()
})


test('contact save distinguishes record absence, manage denial and loss of read access', async ({ page }) => {
  test.setTimeout(120_000)
  await login(page)
  await makeSpace(page, 'organization')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const base = '/index.php/apps/librefinance/api/spaces/' + spaceId + '/contacts'
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const name = 'Synthetic save denial ' + Date.now().toString(36)
  const created = await page.request.post(base, {
    headers, data: { name, kind: 'customer', profile: { phone: '+55 21 1111-2222' } },
  })
  expect(created.status()).toBe(201)
  const id = (await created.json()).id
  await page.reload()
  await goToView(page, 'Clientes e fornecedores')
  const row = page.getByRole('row').filter({ hasText: name })
  await expect(row).toBeVisible()
  const edit = page.getByRole('dialog', { name: 'Editar contato', exact: true })
  const save = edit.getByRole('button', { name: 'Salvar cadastro', exact: true })
  const endpoint = '**/api/spaces/' + spaceId + '/contacts/' + id
  const catalog = '**/api/spaces/' + spaceId + '/contacts'
  let status = 404
  let code = 'contact_not_found'
  let denyRead = false
  await page.route(endpoint, route => route.fulfill({ status, json: { error: code } }))
  await page.route(catalog, route => denyRead && route.request().method() === 'GET'
    ? route.fulfill({ status: 404, json: { error: 'space_not_found' } }) : route.continue())
  try {
    await row.getByRole('button', { name: 'Editar ' + name, exact: true }).click()
    await save.click()
    await expect(edit.getByRole('alert')).toContainText('contact_not_found')
    await expect(row).toBeVisible()
    status = 403
    code = 'permission_denied'
    await save.click()
    await expect(edit.getByRole('alert')).toContainText('permission_denied')
    await expect(row).toBeVisible()
    await expect(save).toBeEnabled()
    denyRead = true
    await save.click()
    await expect(edit).toHaveCount(0)
    await expect(row).toHaveCount(0)
    await expect(page.getByRole('alert').filter({ hasText: 'permission_denied' })).toBeVisible()
  } finally {
    await page.unroute(endpoint)
    await page.unroute(catalog)
  }
})

test('a contact logo or photo is uploaded with the form, shown with the contact and removed', async ({ page }) => {
  test.setTimeout(120_000)
  await login(page)
  await makeSpace(page)
  const fixture = 'tests/e2e/fixtures/logo.png'
  const loaded = image => image.evaluate(element => element.complete && element.naturalWidth > 0)
  await goToView(page, 'Clientes e fornecedores')
  await page.getByRole('button', { name: 'Novo contato' }).click()
  let dialog = page.getByRole('dialog', { name: 'Novo contato' })
  await dialog.getByRole('textbox', { name: 'Nome', exact: true }).fill('Synthetic photo contact')
  const chooser = page.waitForEvent('filechooser')
  await dialog.getByRole('button', { name: 'Enviar imagem' }).click()
  await (await chooser).setFiles(fixture)
  await useWholeImage(page)
  await expect.poll(() => loaded(dialog.getByRole('img', { name: 'Imagem selecionada' }))).toBe(true)
  // The first image upload fails: the contact stays saved and a retry does not create another one.
  const route = '**/api/spaces/*/contacts/*/logo'
  await page.route(route, request => request.request().method() === 'POST'
    ? request.fulfill({ status: 422, contentType: 'application/json', body: '{"error":"invalid_contact_logo"}' })
    : request.fallback())
  await dialog.getByRole('button', { name: 'Salvar cadastro' }).click()
  dialog = page.getByRole('dialog')
  await expect(dialog.getByText(/Contato salvo, mas a imagem não foi atualizada/)).toBeVisible()
  await page.unroute(route)
  await dialog.getByRole('button', { name: 'Salvar cadastro' }).click()
  await expect(dialog).toHaveCount(0)
  const row = page.getByRole('row', { name: /Synthetic photo contact/ })
  await expect(row).toHaveCount(1)
  const image = row.locator('img.lf-record-logo')
  await expect.poll(() => loaded(image)).toBe(true)

  await row.getByRole('button', { name: 'Editar Synthetic photo contact' }).click()
  await dialog.getByRole('button', { name: 'Remover imagem' }).click()
  await dialog.getByRole('button', { name: 'Salvar cadastro' }).click()
  await expect(dialog).toHaveCount(0)
  await expect(row).toHaveCount(1)
  await expect(image).toHaveCount(0)
})

test('a contact linked to a Nextcloud account shows its photo in lists, choices and documents', async ({ page }) => {
  test.setTimeout(150_000)
  await login(page)
  await makeSpace(page)
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const api = '/index.php/apps/librefinance/api/spaces/' + spaceId
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const post = async (path, data) => {
    const response = await page.request.post(api + path, { headers, data })
    expect(response.status(), path).toBe(201)
    return response.json()
  }
  // More contacts than one page brings: the linked one is not among those loaded first.
  for (let i = 1; i <= 51; i++) await post('/contacts', { name: 'Synthetic contact ' + i })
  const name = 'Synthetic member with account'
  const contact = await post('/contacts', { name, email: 'member@example.invalid' })
  await post('/invoices', { number: 'PHOTO-1', kind: 'invoice', contactId: contact.id,
    issueOn: '2026-12-01', dueOn: '2026-12-20', country: 'BR',
    lines: [{ description: 'Synthetic service', quantity: 1, unitPriceMinor: 1000 }] })
  await page.reload()

  await goToView(page, 'Clientes e fornecedores')
  await page.getByRole('searchbox', { name: 'Buscar contatos' }).or(page.getByLabel('Buscar contatos')).first().fill(name)
  const row = page.getByRole('row').filter({ hasText: name })
  const photo = scope => scope.locator('.lf-record-avatar img[src*="/avatar/"]')
  await expect(row.locator('.lf-record-avatar')).toBeVisible()
  await expect(photo(row)).toHaveCount(0)
  await row.getByRole('button', { name: 'Editar ' + name, exact: true }).click()
  const dialog = page.getByRole('dialog', { name: 'Editar contato', exact: true })
  const account = dialog.getByRole('combobox', { name: 'Conta do Nextcloud (opcional)' })
  const uid = await page.evaluate(() => OC.getCurrentUser().uid)
  await account.fill(uid)
  await page.getByRole('option').filter({ hasText: uid }).first().click()
  await expect(photo(dialog.locator('.lf-logo-field'))).toBeVisible()
  await dialog.getByRole('button', { name: 'Salvar cadastro' }).click()
  await expect(dialog).toHaveCount(0)
  await expect(photo(row)).toBeVisible()

  await goToView(page, 'Faturas')
  await openRowAction(page.getByRole('row').filter({ hasText: 'PHOTO-1' }), 'Ver detalhes')
  const details = page.getByRole('dialog', { name: 'Detalhes da fatura' })
  await expect(details.locator('.lf-contact-name')).toContainText(name)
  await expect(photo(details.locator('.lf-contact-name'))).toBeVisible()
})

test('the portal settings show each account once, with all its contacts', async ({ page }) => {
  await login(page)
  await makeSpace(page)
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const headers = { requesttoken: await page.evaluate(() => OC.requestToken) }
  const uid = await page.evaluate(() => OC.getCurrentUser().uid)
  const name = 'Synthetic person registered twice'
  for (const kind of ['customer', 'vendor']) {
    const response = await page.request.post('/index.php/apps/librefinance/api/spaces/' + spaceId + '/contacts',
      { headers, data: { name, kind, userId: uid } })
    expect(response.status()).toBe(201)
  }
  await page.goto('/index.php/apps/librefinance/?spaceId=' + spaceId + '&view=portalSettings')
  const rows = page.locator('.lf-portal-access tbody tr')
  await expect(rows).toHaveCount(1)
  await expect(rows.getByText(name)).toHaveCount(2)
  await expect(rows.getByText('Fornecedor', { exact: true })).toBeVisible()
  await rows.getByRole('button', { name: new RegExp(name + ' \\(Cliente\\)') }).click()
  await expect(rows.getByText(name)).toHaveCount(1)
  await expect(rows.getByText('Fornecedor', { exact: true })).toBeVisible()
  await expect(page.getByRole('combobox', { name: 'Conta do Nextcloud', exact: true })).toBeVisible()
})

test('a chosen image is cropped to the selected part and always fits the size limit', async ({ page }) => {
  test.setTimeout(120_000)
  await login(page)
  await makeSpace(page)
  await goToView(page, 'Clientes e fornecedores')
  // A 2400x1200 picture, larger than what the server accepts: left half red, right half blue.
  const picture = Buffer.from(await page.evaluate(() => {
    const canvas = Object.assign(document.createElement('canvas'), { width: 2400, height: 1200 })
    const context = canvas.getContext('2d')
    context.fillStyle = '#f00'
    context.fillRect(0, 0, 1200, 1200)
    context.fillStyle = '#00f'
    context.fillRect(1200, 0, 1200, 1200)
    return canvas.toDataURL('image/png').split(',')[1]
  }), 'base64')
  const pixels = image => image.evaluate(async element => {
    await element.decode()
    const { naturalWidth: width, naturalHeight: height } = element
    const canvas = Object.assign(document.createElement('canvas'), { width, height })
    const context = canvas.getContext('2d')
    context.drawImage(element, 0, 0)
    const at = (x, y) => [...context.getImageData(Math.floor(width * x), Math.floor(height * y), 1, 1).data]
    return { width, height, top: at(0.5, 0.05)[3], left: at(0.1, 0.5), right: at(0.9, 0.5) }
  })
  await page.getByRole('button', { name: 'Novo contato' }).click()
  const dialog = page.getByRole('dialog', { name: 'Novo contato' })
  await dialog.getByRole('textbox', { name: 'Nome', exact: true }).fill('Synthetic cropped contact')
  const input = dialog.locator('input[type="file"]')
  const crop = page.getByRole('dialog', { name: 'Recortar imagem' })
  const preview = dialog.getByRole('img', { name: 'Imagem selecionada' })
  const file = { name: 'wide.png', mimeType: 'image/png', buffer: picture }

  // Cancelling, also with the keyboard, keeps the form open and chooses nothing.
  await input.setInputFiles(file)
  await crop.getByRole('button', { name: 'Cancelar' }).click()
  await expect(crop).toHaveCount(0)
  await input.setInputFiles(file)
  await expect(crop.getByRole('button', { name: 'Usar imagem' })).toBeEnabled()
  await page.keyboard.press('Escape')
  await expect(crop).toHaveCount(0)
  await expect(dialog).toBeVisible()
  await expect(preview).toHaveCount(0)

  // An image chosen while the previous dialog is still closing keeps its own dialog. The
  // late closing notice comes 300 ms after the dialog is hidden, so wait past it.
  await input.setInputFiles(file)
  await expect(crop.getByRole('button', { name: 'Usar imagem' })).toBeEnabled()
  await page.keyboard.press('Escape')
  await input.setInputFiles(file)
  await page.waitForTimeout(600)
  await expect(crop).toHaveCount(1)
  await page.keyboard.press('Escape')
  await expect(crop).toHaveCount(0)

  // Confirming at once keeps the whole image in a square with transparent bands.
  await input.setInputFiles(file)
  await crop.getByRole('button', { name: 'Usar imagem' }).click()
  await expect(preview).toBeVisible()
  expect(await pixels(preview)).toEqual({ width: 512, height: 512, top: 0, left: [255, 0, 0, 255], right: [0, 0, 255, 255] })

  // Dragging a corner inwards and moving the frame keeps only the blue part.
  await input.setInputFiles(file)
  await expect(crop.getByRole('button', { name: 'Usar imagem' })).toBeEnabled()
  const picked = async () => (await crop.locator('.vue-rectangle-stencil').boundingBox())
  const drag = async (from, to) => {
    await page.mouse.move(from.x, from.y)
    await page.mouse.down()
    await page.mouse.move(to.x, to.y, { steps: 8 })
    await page.mouse.up()
  }
  const whole = await picked()
  await drag({ x: whole.x, y: whole.y }, { x: whole.x + whole.width * 0.7, y: whole.y + whole.height * 0.7 })
  await page.waitForTimeout(600)
  const small = await picked()
  const area = await crop.locator('.vue-advanced-cropper').boundingBox()
  await drag({ x: small.x + small.width / 2, y: small.y + small.height / 2 },
    { x: area.x + area.width * 0.62, y: area.y + area.height / 2 })
  await crop.getByRole('button', { name: 'Usar imagem' }).click()
  await expect(crop).toHaveCount(0)
  const blue = await pixels(preview)
  expect(blue.left).toEqual([0, 0, 255, 255])
  expect(blue.right).toEqual([0, 0, 255, 255])

  await dialog.getByRole('button', { name: 'Salvar cadastro' }).click()
  await expect(dialog).toHaveCount(0)
  const stored = page.getByRole('row', { name: /Synthetic cropped contact/ }).locator('img.lf-record-logo')
  expect((await pixels(stored)).left).toEqual([0, 0, 255, 255])
})
