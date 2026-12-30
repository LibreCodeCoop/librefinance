// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { test, expect } from '@playwright/test'
import { labIdentity, login, openRowAction } from './helpers.mjs'

// Signature requests of a linked file (#609). The lab does not have LibreSign: without it nothing
// is shown, and the rest uses synthetic answers in the format of its OpenAPI document.
const APP = '/index.php/apps/librefinance/'

test('signatures are asked once, refused, cancelled and never assumed', async ({ page, request }) => {
  test.setTimeout(240_000)
  const { user, password } = labIdentity()
  const headers = { Authorization: 'Basic ' + Buffer.from(user + ':' + password).toString('base64'), 'OCS-APIREQUEST': 'true' }
  const tag = Date.now().toString(36)
  const send = async (method, path, data, status) => {
    const response = await request.fetch(APP + 'api' + path, { method, headers, data })
    expect(response.status(), path).toBe(status)
    return response.json()
  }
  const { id } = await send('POST', '/spaces', { name: 'Signatures ' + tag, kind: 'organization', currency: 'BRL' }, 201)
  await send('PUT', `/spaces/${id}/modules/librefinance_invoicing`, { enabled: true }, 200)
  await send('POST', `/spaces/${id}/members`, { uid: 'lfmaintestB', role: 'viewer' }, 200)
  const contact = await send('POST', `/spaces/${id}/contacts`, { name: 'Cliente sintético', kind: 'both' }, 201)
  const number = 'SG-' + tag.toUpperCase()
  const invoice = await send('POST', `/spaces/${id}/invoices`, { number, kind: 'invoice', contactId: contact.id, issueOn: '2026-11-20',
    dueOn: '2099-12-20', country: 'BR', lines: [{ description: 'Serviço', quantity: 1, unitPriceMinor: 5000 }] }, 201)
  const upload = await request.fetch(`/remote.php/dav/files/${user}/contrato-${tag}.pdf`, { method: 'PUT', headers, data: 'synthetic' })
  expect(upload.status()).toBe(201)
  const fileId = parseInt(upload.headers()['oc-fileid'], 10)
  const { evidenceId } = await send('POST', `/evidence/v1/spaces/${id}/evidence`, { fileId, subjectType: 'document', subjectId: 'invoice:' + invoice.id }, 201)

  const details = page.getByRole('dialog', { name: 'Detalhes da fatura' })
  const openFiles = async () => {
    await page.goto(`${APP}?view=documents&spaceId=${id}`)
    await openRowAction(page.getByRole('row', { name: new RegExp(number) }), 'Ver detalhes')
    await details.getByTestId('invoice-files').locator('summary').click()
    await expect(details.getByTestId('evidence-linked-row')).toHaveCount(1)
  }
  await login(page)
  await openFiles()
  await expect(details.getByTestId('evidence-signature')).toHaveCount(0)

  let rows = []
  let documents = []
  let answers = true
  const sent = []
  await page.route(`**/api/spaces/${id}/signatures**`, route => {
    const method = route.request().method()
    if (method === 'GET') return route.fulfill({ json: { available: true, requests: rows } })
    if (method === 'POST' && !rows.length) rows = [{ id: 1, evidenceId, fileId, requestId: null, changed: false, createdBy: user, createdAt: 1798000000, mine: true, removable: true }]
    if (method === 'PUT') rows[0].requestId = route.request().postDataJSON().requestId
    if (method === 'DELETE') rows = []
    return route.fulfill({ json: { id: 1 } })
  })
  const ocs = data => ({ json: { ocs: { meta: { status: 'ok', statuscode: 200, message: 'OK' }, data } } })
  await page.route('**/ocs/v2.php/apps/libresign/api/v1/**', route => {
    const [url, method] = [route.request().url(), route.request().method()]
    if (method === 'GET') return route.fulfill(ocs({ pagination: {}, data: documents }))
    if (method === 'DELETE') {
      documents = []
      return route.fulfill(ocs({ message: 'Success' }))
    }
    expect(url).toContain('/request-signature')
    sent.push(route.request().postDataJSON())
    documents = [{ id: 9, nodeId: fileId, status: 1, statusText: 'Pronto para assinar', requested_by: { userId: user },
      signers: [{ signRequestId: 1, displayName: 'lfmaintestB', status: 1, statusText: 'Pronto para assinar' }] }]
    // The first answer is lost on the way.
    return answers ? route.fulfill(ocs({ id: 9 })) : route.abort()
  })
  answers = false
  await openFiles()
  const box = details.getByTestId('evidence-signature')
  await box.getByRole('button', { name: 'Pedir assinaturas' }).click()
  await box.getByText('lfmaintestB').click()
  await page.setViewportSize({ width: 390, height: 844 })
  const submit = box.getByRole('button', { name: 'Enviar pedido' })
  await submit.scrollIntoViewIfNeeded()
  const form = await box.locator('form').boundingBox()
  expect(form.x).toBeGreaterThanOrEqual(0)
  expect(form.x + form.width).toBeLessThanOrEqual(390)
  await page.screenshot({ path: test.info().outputPath('request-form.png') })
  await submit.click()
  await expect(box.getByRole('alert')).toContainText('Tente de novo')
  await submit.click()
  await expect(box).toContainText('Situação no LibreSign: Pronto para assinar')
  expect(sent).toHaveLength(1)
  expect(sent[0]).toMatchObject({ file: { nodeId: fileId }, status: 1, signers: [{ identifyMethods: [{ method: 'account', value: 'lfmaintestB', requirement: 'required' }] }] })

  // Another content after the request.
  rows[0].changed = true
  await page.setViewportSize({ width: 1280, height: 800 })
  await openFiles()
  await expect(box).toContainText('O arquivo mudou depois do pedido')
  await box.scrollIntoViewIfNeeded()
  await page.screenshot({ path: test.info().outputPath('request-status.png') })
  await box.getByRole('button', { name: 'Cancelar pedido de assinatura' }).click()
  await box.getByRole('button', { name: 'Cancelar e excluir' }).click()
  await expect(box.getByRole('button', { name: 'Pedir assinaturas' })).toBeVisible()
  expect([rows, documents]).toEqual([[], []])

  // Refused by a signer: the request is closed, and there is nothing to cancel.
  rows = [{ id: 2, evidenceId, fileId, requestId: 9, changed: false, createdBy: user, createdAt: 1798000000, mine: true, removable: true }]
  documents = [{ id: 9, nodeId: fileId, status: 6, statusText: 'Cancelado', requested_by: { userId: user },
    signers: [{ signRequestId: 1, displayName: 'lfmaintestB', status: 3, statusText: 'Recusado', rejection: { rejectedAt: '2026-12-01T10:00:00Z', comment: 'Data errada' } }] }]
  await openFiles()
  await expect(box).toContainText('Situação no LibreSign: Cancelado')
  await expect(box).toContainText('lfmaintestB: Recusado (Data errada)')
  await expect(box.getByRole('button')).toHaveCount(0)
  // Deleted in LibreSign.
  documents = []
  await openFiles()
  await expect(box).toContainText('não está mais no LibreSign')
})
