// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { createHash } from 'node:crypto'
import { test, expect } from '@playwright/test'
import {
  deleteSyntheticFile, goToView, login, makeSpace, makeSyntheticFolder, putSyntheticFile,
  shareSyntheticFile, unshareSyntheticFile, userApiContext,
} from './helpers.mjs'

const sha256 = text => createHash('sha256').update(text).digest('hex')

test('evidence links: exact link, ambiguity, modified file, share revocation, denied API and immutable hash', async ({ page, playwright }) => {
  test.setTimeout(240_000)
  await login(page)
  await makeSpace(page, 'personal')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const app = '/index.php/apps/librefinance/api'
  const evidence = app + '/evidence/v1/spaces/' + spaceId + '/evidence'
  const token = await page.evaluate(() => OC.requestToken)
  const headers = { requesttoken: token, 'OCS-APIRequest': 'true' }
  async function request(method, url, status, data) {
    const response = await page.request.fetch(url, { method, headers, ...(data === undefined ? {} : { data }) })
    expect(response.status(), method + ' ' + url).toBe(status)
    return response.json()
  }

  // Two synthetic records (posted movements) with distinct stable identities.
  const accounts = (await request('GET', app + '/spaces/' + spaceId + '/accounts', 200)).accounts
  const bank = accounts.find(a => a.code === '1000')
  const income = accounts.find(a => a.code === '4000')
  const tag = Date.now().toString(36)
  const journals = []
  for (const key of ['one', 'two']) {
    journals.push(await request('POST', app + '/spaces/' + spaceId + '/journals', 201, {
      debitId: bank.id, creditId: income.id, amountMinor: 1234, date: '2026-11-20',
      memo: 'Synthetic evidence record ' + key + ' ' + tag, externalKey: 'evidence-' + tag + '-' + key,
    }))
  }

  // Synthetic Nextcloud files: the same display name in two folders (ambiguous by name).
  const created = []
  const shares = []
  const folderA = 'lf-evidence-e2e-a-' + tag
  const folderB = 'lf-evidence-e2e-b-' + tag
  const sameName = 'invoice-' + tag + '.txt'
  const contentA = 'synthetic evidence A ' + tag
  const contentB = 'synthetic evidence B ' + tag
  const shared = 'lf-evidence-e2e-shared-' + tag + '.txt'
  const other = await userApiContext(playwright, page, 'lfmaintestB')
  try {
    // Each folder is registered for cleanup as soon as it exists.
    await makeSyntheticFolder(page, folderA)
    created.push(folderA)
    await makeSyntheticFolder(page, folderB)
    created.push(folderB)
    const idA = await putSyntheticFile(page, folderA + '/' + sameName, contentA)
    const idB = await putSyntheticFile(page, folderB + '/' + sameName, contentB)
    expect(idA).not.toBe(idB)

    await goToView(page, 'Movimentações')
    const row = page.getByRole('row').filter({ hasText: 'Synthetic evidence record one ' + tag })
    await row.getByRole('button', { name: 'Arquivos de evidência' }).click()
    const dialog = page.getByRole('dialog', { name: 'Arquivos de evidência' })
    await expect(dialog).toBeVisible()
    await expect(dialog.getByText('Registro selecionado')).toBeVisible()
    // The note states that selecting a file grants no financial or download permission.
    await expect(dialog.getByText(/não concede permissão financeira nem de download/)).toBeVisible()

    // Native Files picker: the identity comes from the picked node, never from the name.
    async function pick(path) {
      await dialog.getByTestId('evidence-pick').click()
      const picker = page.getByRole('dialog', { name: 'Selecionar arquivos como evidência' })
      await expect(picker).toBeVisible()
      for (const segment of path.split('/')) {
        // The picker renders the base name and the extension in separate elements, so
        // the row is matched by the base name (unique inside each synthetic folder).
        const stem = segment.replace(/\.[^.]+$/, '')
        // The row element's role and accessible name are internal to the picker, so the
        // visible name text is the stable handle; a click on it bubbles to the row, which
        // enters a folder or selects a file.
        const entry = picker.getByText(stem).first()
        await expect(entry).toBeVisible()
        await entry.click()
      }
      await picker.getByRole('button', { name: 'Usar arquivos selecionados' }).click()
    }

    // Ambiguity: the same native file picked twice is never resolved or linked.
    await pick(folderA + '/' + sameName)
    await expect(dialog.getByTestId('evidence-preview-row')).toHaveCount(1)
    await pick(folderA + '/' + sameName)
    await expect(dialog.getByTestId('evidence-preview-row')).toHaveCount(2)
    await expect(dialog.locator('[data-status="ambiguous"]')).toHaveCount(2)
    await expect(dialog.getByTestId('evidence-confirm')).toBeDisabled()
    if (process.env.LF_EVIDENCE_CAPTURE === '1') {
      await page.screenshot({ path: 'test-results/evidence-ambiguous.png', animations: 'disabled' })
    }
    // Cancel keeps the record untouched.
    await dialog.getByRole('button', { name: 'Cancelar', exact: true }).click()
    await expect(dialog.getByTestId('evidence-notice')).toContainText('Nada foi vinculado')
    await expect(dialog.getByTestId('evidence-preview')).toHaveCount(0)

    // Exact link of the first-folder file to record one.
    await pick(folderA + '/' + sameName)
    const previewRow = dialog.locator('[data-status="ok"]')
    await expect(previewRow).toHaveCount(1)
    await expect(previewRow).toContainText(String(idA))
    await expect(previewRow).toContainText(sha256(contentA))
    if (process.env.LF_EVIDENCE_CAPTURE === '1') {
      await page.screenshot({ path: 'test-results/evidence-preview.png', animations: 'disabled' })
    }
    await dialog.getByTestId('evidence-confirm').click()
    const linkedRow = dialog.getByTestId('evidence-linked-row')
    await expect(linkedRow).toHaveCount(1)
    await expect(linkedRow).toContainText(String(idA))
    await expect(linkedRow).toContainText(sha256(contentA))
    await expect(linkedRow).toContainText('Versão original')
    // The saved list is cheap and unverified by design; the exact status comes from the
    // explicit single-reference check.
    await expect(linkedRow.getByTestId('evidence-state')).toHaveText('Ainda não verificado')
    await linkedRow.getByRole('button', { name: 'Verificar situação' }).click()
    await expect(linkedRow.getByTestId('evidence-state')).toHaveText('Disponível')
    if (process.env.LF_EVIDENCE_CAPTURE === '1') {
      await page.screenshot({ path: 'test-results/evidence-linked.png', animations: 'disabled' })
    }

    // Overlapping status checks: a slow older full answer never undoes a newer redacted one.
    const overlapRead = /\/evidence\/ev[0-9a-f]+$/
    let reads = 0
    let release = () => {}
    let heldDone = () => {}
    const gate = new Promise(resolve => { release = resolve })
    const held = new Promise(resolve => { heldDone = resolve })
    await page.route(overlapRead, async route => {
      if (route.request().method() !== 'GET') return route.continue()
      if (++reads === 1) {
        const real = await route.fetch()
        await gate
        await route.fulfill({ response: real })
        heldDone()
        return
      }
      return route.fulfill({
        status: 200, contentType: 'application/json',
        body: JSON.stringify({
          evidenceId: route.request().url().split('/').pop(), state: 'active', status: 'unavailable',
        }),
      })
    })
    const checkButton = dialog.getByTestId('evidence-linked-row').getByRole('button', { name: 'Verificar situação' })
    await checkButton.click()
    await checkButton.click()
    await expect(dialog.getByTestId('evidence-linked-row')).not.toContainText(sha256(contentA))
    release()
    // Wait for the held older answer to be delivered, never a fixed sleep.
    await held
    await expect(dialog.getByTestId('evidence-linked-row').getByTestId('evidence-state')).toHaveText('Indisponível')
    await expect(dialog.getByTestId('evidence-linked-row')).not.toContainText(sha256(contentA))
    await page.unroute(overlapRead)

    // Closing and reopening the same record loads the saved reference from the server.
    await page.keyboard.press('Escape')
    await expect(dialog).toHaveCount(0)
    await row.getByRole('button', { name: 'Arquivos de evidência' }).click()
    await expect(dialog).toBeVisible()
    await expect(dialog.getByTestId('evidence-linked-row')).toHaveCount(1)
    await expect(dialog.getByTestId('evidence-linked-row')).toContainText(sha256(contentA))
    // The other record has no saved references, so no stale entry is shown for it.
    const listOther = await request('GET', evidence + '?subjectType=movement&subjectId='
      + encodeURIComponent('journal:' + journals[1].id), 200)
    expect(listOther.evidence).toEqual([])

    // Matched statement: a reference made on the pending statement stays reachable from the
    // journal it was matched to, while a journal without statement origin lists only its own.
    const spaceApi = app + '/spaces/' + spaceId
    await request('POST', spaceApi + '/imports', 201, {
      bankAccountId: bank.id,
      csv: 'id,date,amount,description\nevstmt-' + tag + ',2026-11-20,32.10,Synthetic evidence statement\n',
    })
    const statement = (await request('GET', spaceApi + '/transactions', 200)).transactions
      .find(item => item.external_id === 'evstmt-' + tag)
    const statementRef = await request('POST', evidence, 201, {
      fileId: idA, subjectType: 'movement', subjectId: 'statement:' + statement.id,
    })
    const matchedJournal = await request('POST', spaceApi + '/journals', 201, {
      debitId: bank.id, creditId: income.id, amountMinor: 3210, date: '2026-11-20',
      memo: 'Synthetic evidence matched ' + tag, externalKey: 'evidence-' + tag + '-matched',
    })
    await request('POST', spaceApi + '/transactions/' + statement.id + '/match', 200, { journalId: matchedJournal.id })
    const listJournal = id => request('GET', evidence + '?subjectType=movement&subjectId='
      + encodeURIComponent('journal:' + id), 200)
    const viaJournal = await listJournal(matchedJournal.id)
    expect(viaJournal.evidence.map(item => item.evidenceId)).toEqual([statementRef.evidenceId])
    expect(viaJournal.evidence[0].sha256).toBe(sha256(contentA))
    expect((await listJournal(journals[1].id)).evidence).toEqual([])
    // The same reference is revocable from the journal subject's listing.
    await request('POST', evidence + '/' + statementRef.evidenceId + '/revoke', 200)
    const afterRevoke = await listJournal(matchedJournal.id)
    expect(afterRevoke.evidence.map(item => item.state)).toEqual(['revoked'])

    // The same-name file of the other folder is a different file ID and a different record.
    const subject = id => ({ subjectType: 'movement', subjectId: 'journal:' + id })
    const bothPreview = await request('POST', evidence + '/preview', 200, {
      items: [
        { fileId: idA, ...subject(journals[0].id) },
        { fileId: idB, ...subject(journals[1].id) },
      ],
    })
    expect(bothPreview.summary).toEqual({ ok: 2, missing: 0, ambiguous: 0, unavailable: 0 })
    expect(bothPreview.entries[0].sha256).toBe(sha256(contentA))
    expect(bothPreview.entries[1].sha256).toBe(sha256(contentB))
    expect(JSON.stringify(bothPreview)).not.toContain(sameName)

    // Direct API: the same ID twice is ambiguous in the preview and refused by confirm.
    const duplicate = await request('POST', evidence + '/preview', 200, {
      items: [{ fileId: idB, ...subject('x1') }, { fileId: idB, ...subject('x2') }],
    })
    expect(duplicate.summary.ambiguous).toBe(2)
    expect(duplicate.entries.map(e => e.expectedRevision)).toEqual([null, null])
    const refusedDuplicate = await request('POST', evidence + '/confirm', 422, {
      workspaceRevision: duplicate.workspaceRevision,
      items: bothPreview.entries.slice(1).concat(bothPreview.entries.slice(1)).map(e => ({
        fileId: e.fileId, subjectType: e.subjectType, subjectId: e.subjectId, expectedRevision: e.expectedRevision,
      })),
    })
    expect(refusedDuplicate.error).toBe('evidence_ambiguous_selection')

    // Modified file: the revision from the preview is stale; nothing is linked.
    const staleItem = e => ({
      fileId: e.fileId, subjectType: e.subjectType, subjectId: e.subjectId, expectedRevision: e.expectedRevision,
    })
    const second = bothPreview.entries[1]
    const changedContent = contentB + ' modified'
    await putSyntheticFile(page, folderB + '/' + sameName, changedContent)
    const stale = await request('POST', evidence + '/confirm', 409, {
      workspaceRevision: bothPreview.workspaceRevision, items: [staleItem(second)],
    })
    expect(stale.error).toBe('evidence_stale_revision')
    const fresh = await request('POST', evidence + '/preview', 200, { items: [subject(journals[1].id)].map(s => ({ fileId: idB, ...s })) })
    expect(fresh.entries[0].sha256).toBe(sha256(changedContent))
    expect(fresh.entries[0].expectedRevision).not.toBe(second.expectedRevision)
    // A stale workspace token is refused too.
    const staleWorkspace = await request('POST', evidence + '/confirm', 409, {
      workspaceRevision: 'wstale', items: [staleItem(fresh.entries[0])],
    })
    expect(staleWorkspace.error).toBe('evidence_stale_workspace')

    // Unchanged historical hash: link the current version, modify again, and read the reference.
    const confirmed = await request('POST', evidence + '/confirm', 200, {
      workspaceRevision: fresh.workspaceRevision, items: [staleItem(fresh.entries[0])],
    })
    const reference = confirmed.results[0].evidence
    expect(reference.sha256).toBe(sha256(changedContent))
    await putSyntheticFile(page, folderB + '/' + sameName, changedContent + ' again')
    const reread = await request('GET', evidence + '/' + reference.evidenceId, 200)
    expect(reread.status).toBe('unavailable')
    expect(reread.sha256 === undefined || reread.sha256 === sha256(changedContent)).toBe(true)
    expect(JSON.stringify(reread)).not.toContain(sha256(changedContent + ' again'))
    const download = await page.request.fetch(evidence + '/' + reference.evidenceId + '/download', { headers })
    expect(download.status()).toBe(409)

    // Share revocation: a granted operator links a shared file; after unsharing nothing leaks.
    await request('POST', app + '/spaces/' + spaceId + '/members', 200, { uid: 'lfmaintestB', role: 'operator' })
    created.push(shared)
    const sharedId = await putSyntheticFile(page, shared, 'synthetic shared ' + tag)
    // Not yet shared: the operator cannot see the file at all.
    const unseen = await other.post(evidence + '/preview', {
      data: { items: [{ fileId: sharedId, ...subject('shared') }] },
    })
    expect(unseen.status()).toBe(200)
    expect((await unseen.json()).summary.missing).toBe(1)
    const directLink = await other.post(evidence, { data: { fileId: sharedId, ...subject('shared') } })
    expect([403, 404]).toContain(directLink.status())
    shares.push(await shareSyntheticFile(page, shared, 'lfmaintestB'))
    const sharedLink = await other.post(evidence, { data: { fileId: sharedId, ...subject('shared') } })
    expect(sharedLink.status()).toBe(201)
    const sharedReference = await sharedLink.json()
    expect(sharedReference.status).toBe('available')
    // The ID stays registered until the unshare succeeded, so `finally` can retry a failure.
    await unshareSyntheticFile(page, shares[shares.length - 1])
    shares.pop()
    const revoked = await other.get(evidence + '/' + sharedReference.evidenceId)
    expect(revoked.status()).toBe(200)
    const revokedBody = await revoked.json()
    expect(revokedBody.status).toBe('unavailable')
    expect(Object.keys(revokedBody).sort()).toEqual(['contractVersion', 'evidenceId', 'spaceId', 'state', 'status'])
    expect(JSON.stringify(revokedBody)).not.toContain(shared)
    const revokedDownload = await other.get(evidence + '/' + sharedReference.evidenceId + '/download')
    expect([404, 409]).toContain(revokedDownload.status())
    expect(await revokedDownload.text()).not.toContain('synthetic shared')
    // The owner still sees the original hash of the shared reference unchanged.
    const ownerView = await request('GET', evidence + '/' + sharedReference.evidenceId, 200)
    expect(ownerView.sha256).toBe(sha256('synthetic shared ' + tag))

    // Panel permission loss: a 404 file_not_found keeps the saved references (control); a 404
    // space_not_found (last workspace grant lost) clears every file ID, version and hash.
    const singleRead = /\/evidence\/ev[0-9a-f]+$/
    const answer = error => route => route.fulfill({
      status: 404, contentType: 'application/json', body: JSON.stringify({ error }),
    })
    await expect(dialog.getByTestId('evidence-linked-row')).toHaveCount(1)
    await page.route(singleRead, answer('file_not_found'))
    // The answered request is awaited before the route is replaced, so the 404 file_not_found
    // can never be answered by the later space_not_found route.
    const notFoundResponse = page.waitForResponse(response => singleRead.test(response.url())
      && response.request().method() === 'GET' && response.status() === 404)
    await dialog.getByTestId('evidence-linked-row').getByRole('button', { name: 'Verificar situação' }).click()
    await notFoundResponse
    await expect(dialog.getByTestId('evidence-error')).toBeVisible()
    await expect(dialog.getByTestId('evidence-linked-row')).toHaveCount(1)
    await expect(dialog.getByTestId('evidence-linked-row')).toContainText(sha256(contentA))
    await page.unroute(singleRead)
    await page.route(singleRead, answer('space_not_found'))
    // The row disappears as a result of this click, so it is dispatched once (no actionability
    // retry against an element the panel itself removes).
    await dialog.getByTestId('evidence-linked-row').getByRole('button', { name: 'Verificar situação' }).dispatchEvent('click')
    await expect(dialog.getByTestId('evidence-linked-row')).toHaveCount(0)
    await expect(dialog.getByText(sha256(contentA))).toHaveCount(0)
    await page.unroute(singleRead)

    // Denied direct API: a non-member gets 404 for every operation and learns nothing.
    const otherSpace = await request('POST', app + '/spaces', 201, {
      name: 'Evidence private ' + tag, kind: 'personal', currency: 'BRL',
    })
    const privateBase = app + '/evidence/v1/spaces/' + otherSpace.id + '/evidence'
    const deniedPreview = await other.post(privateBase + '/preview', {
      data: { items: [{ fileId: idA, ...subject('denied') }] },
    })
    expect(deniedPreview.status()).toBe(404)
    const deniedLink = await other.post(privateBase, { data: { fileId: idA, ...subject('denied') } })
    expect(deniedLink.status()).toBe(404)
    const deniedRead = await other.get(privateBase + '/' + reference.evidenceId)
    expect([403, 404]).toContain(deniedRead.status())
    expect(await deniedRead.text()).not.toContain(sameName)

    // Derived version: only the authorized API can create it (kind=derivative plus the
    // evidenceId of the active original of the same subject); the panel then labels both.
    const derivedName = 'derived-' + tag + '.txt'
    const derivedContent = 'synthetic derived ' + tag
    const idD = await putSyntheticFile(page, folderA + '/' + derivedName, derivedContent)
    const originalList = await request('GET', evidence + '?subjectType=movement&subjectId='
      + encodeURIComponent('journal:' + journals[0].id), 200)
    const original = originalList.evidence.find(item => item.sha256 === sha256(contentA))
    expect(original).toBeTruthy()
    const derived = await request('POST', evidence, 201, {
      fileId: idD, ...subject(journals[0].id), kind: 'derivative', derivativeId: original.evidenceId,
    })
    expect(derived.kind).toBe('derivative')
    expect(derived.sha256).toBe(sha256(derivedContent))
    async function reopen() {
      await page.keyboard.press('Escape')
      await expect(dialog).toHaveCount(0)
      await row.getByRole('button', { name: 'Arquivos de evidência' }).click()
      await expect(dialog).toBeVisible()
      await expect(dialog.getByTestId('evidence-linked-row')).toHaveCount(2)
    }
    await reopen()
    const originalRow = dialog.getByTestId('evidence-linked-row').filter({ hasText: sha256(contentA) })
    const derivedRow = dialog.getByTestId('evidence-linked-row').filter({ hasText: sha256(derivedContent) })
    await expect(originalRow).toContainText('Versão original')
    await expect(derivedRow).toContainText('Versão derivada')
    await expect(derivedRow).toContainText(String(idD))
    await expect(derivedRow).not.toContainText(derivedName)
    await expect(derivedRow).not.toContainText('Revogado')

    // Revoking the derivative through the API shows the revoked state on reopen.
    await request('POST', evidence + '/' + derived.evidenceId + '/revoke', 200)
    await reopen()
    // A revoked reference is listed in its redacted form (no hash, no kind), so it is
    // identified as the row that no longer carries any hash, never by its former kind label.
    const revokedRow = dialog.getByTestId('evidence-linked-row').filter({ hasNotText: sha256(contentA) })
    await expect(revokedRow).toHaveCount(1)
    await expect(revokedRow.getByTestId('evidence-state')).toHaveText('Revogado')
    await expect(revokedRow).not.toContainText(sha256(derivedContent))
    await expect(revokedRow).not.toContainText(derivedName)
    const stillOriginal = dialog.getByTestId('evidence-linked-row').filter({ hasText: sha256(contentA) })
    await expect(stillOriginal).toContainText('Versão original')
    await expect(stillOriginal.getByTestId('evidence-state')).not.toHaveText('Revogado')
  } finally {
    // Every removal is attempted; failures are collected and reported once at the end.
    const cleanupFailures = []
    const attempt = async (label, action) => {
      try {
        await action()
      } catch (cause) {
        cleanupFailures.push(label + ': ' + String(cause?.message ?? cause).slice(0, 200))
      }
    }
    await attempt('dispose', () => other.dispose())
    for (const id of shares) await attempt('unshare ' + id, () => unshareSyntheticFile(page, id))
    for (const name of created.reverse()) await attempt('delete ' + name, () => deleteSyntheticFile(page, name))
    if (cleanupFailures.length) console.error('Synthetic cleanup failures: ' + cleanupFailures.join(' | '))
    expect.soft(cleanupFailures, 'synthetic cleanup').toEqual([])
  }
})

test('evidence links: a lost confirm answer followed by a failing reload keeps the unknown-outcome warning', async ({ page }) => {
  test.setTimeout(180_000)
  await login(page)
  await makeSpace(page, 'personal')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const app = '/index.php/apps/librefinance/api'
  const token = await page.evaluate(() => OC.requestToken)
  const headers = { requesttoken: token, 'OCS-APIRequest': 'true' }
  const accounts = (await (await page.request.fetch(app + '/spaces/' + spaceId + '/accounts', { headers })).json()).accounts
  const tag = Date.now().toString(36)
  const created = []
  const folder = 'lf-evidence-e2e-lost-' + tag
  // The base name must not be a substring of the folder name: the picker is matched by text,
  // and the folder row or breadcrumb would otherwise be clicked instead of the file.
  const name = 'proof-' + tag + '.txt'
  try {
    const journal = await page.request.fetch(app + '/spaces/' + spaceId + '/journals', {
      method: 'POST', headers,
      data: {
        debitId: accounts.find(a => a.code === '1000').id, creditId: accounts.find(a => a.code === '4000').id,
        amountMinor: 500, date: '2026-11-20', memo: 'Synthetic lost answer ' + tag, externalKey: 'evidence-lost-' + tag,
      },
    })
    expect(journal.status()).toBe(201)
    await makeSyntheticFolder(page, folder)
    created.push(folder)
    await putSyntheticFile(page, folder + '/' + name, 'synthetic lost ' + tag)

    await goToView(page, 'Movimentações')
    const row = page.getByRole('row').filter({ hasText: 'Synthetic lost answer ' + tag })
    await row.getByRole('button', { name: 'Arquivos de evidência' }).click()
    const dialog = page.getByRole('dialog', { name: 'Arquivos de evidência' })
    await expect(dialog).toBeVisible()

    // The confirm request is dropped without any answer; every later list request fails.
    let dropped = false
    await page.route('**/evidence/v1/spaces/*/evidence/confirm', route => {
      dropped = true
      return route.abort('connectionreset')
    })
    await page.route(/\/evidence\/v1\/spaces\/\d+\/evidence\?/, route => (dropped
      ? route.fulfill({ status: 500, contentType: 'application/json', body: '{"error":"server_error"}' })
      : route.continue()))

    await dialog.getByTestId('evidence-pick').click()
    const picker = page.getByRole('dialog', { name: 'Selecionar arquivos como evidência' })
    await expect(picker).toBeVisible()
    await picker.getByText(folder).first().click()
    const fileEntry = picker.getByText(name.replace(/\.[^.]+$/, '')).first()
    await expect(fileEntry).toBeVisible()
    await fileEntry.click()
    await picker.getByRole('button', { name: 'Usar arquivos selecionados' }).click()
    await expect(dialog.locator('[data-status="ok"]')).toHaveCount(1)
    await dialog.getByTestId('evidence-confirm').click()

    // The warning that the outcome is unknown survives the failed reload; reload stays offered.
    await expect(dialog.getByTestId('evidence-error')).toContainText('desconhecido')
    await expect(dialog.getByTestId('evidence-list-retry')).toBeVisible()
    await expect(dialog.getByTestId('evidence-error')).not.toContainText('foram recarregadas')
  } finally {
    const cleanupFailures = []
    for (const entry of created.reverse()) {
      try {
        await deleteSyntheticFile(page, entry)
      } catch (cause) {
        cleanupFailures.push('delete ' + entry + ': ' + String(cause?.message ?? cause).slice(0, 200))
      }
    }
    if (cleanupFailures.length) console.error('Synthetic cleanup failures: ' + cleanupFailures.join(' | '))
    expect.soft(cleanupFailures, 'synthetic cleanup').toEqual([])
  }
})

test('neutral attachments: live-hash preview, digest-bound link of verified files only, replay and stale digest', async ({ page }) => {
  test.setTimeout(240_000)
  await login(page)
  await makeSpace(page, 'organization')
  const spaceId = new URL(page.url()).searchParams.get('spaceId')
  const app = '/index.php/apps/librefinance/api'
  const token = await page.evaluate(() => OC.requestToken)
  const headers = { requesttoken: token, 'OCS-APIRequest': 'true' }
  async function request(method, url, status, data) {
    const response = await page.request.fetch(url, { method, headers, ...(data === undefined ? {} : { data }) })
    expect(response.status(), method + ' ' + url).toBe(status)
    return response.json()
  }
  const tag = Date.now().toString(36)
  const ws = 'att-' + tag
  const okName = 'lf-attachment-ok-' + tag + '.txt'
  const badName = 'lf-attachment-bad-' + tag + '.txt'
  const okBytes = 'synthetic attachment ok ' + tag
  const badBytes = 'synthetic attachment live ' + tag
  const created = []
  try {
    const okId = await putSyntheticFile(page, okName, okBytes)
    created.push(okName)
    const badId = await putSyntheticFile(page, badName, badBytes)
    created.push(badName)

    const ref = (resource, id, role) => ({ workspaceId: ws, resource, id, role, type: 'reference' })
    const record = (id, fields, refs = [], kind = 'source_only') => ({
      id, version: 'v1', kind, state: 'active', createdAt: null, updatedAt: null,
      money: [], references: refs, artifacts: [], fields,
    })
    const attachment = (id, size, hash) => record(id, {
      layout: 'librefinance.neutral.attachment.v1', origin_id: id, subject_type: 'bill',
      role: 'original', size, sha256: hash,
    }, [ref('bills', 'bill-1', 'subject')])
    const groups = {
      contacts: [record('vendor-1', { observed: { name: 'Synthetic vendor ' + tag, kind: 'vendor' } }, [], 'master_data')],
      bills: [{
        ...record('bill-1', { observed: { number: 'ATT-' + tag.toUpperCase(), issue_on: '2026-01-05',
          due_on: '2026-02-05', status: 'open', country: 'BR' } }, [ref('contacts', 'vendor-1', 'contact')], 'commercial_document'),
        money: [{ role: 'total', minor: '1000', currency: 'BRL', scale: 2 }, { role: 'paid', minor: '0', currency: 'BRL', scale: 2 }],
      }],
      attachments: [
        attachment('att-ok', Buffer.byteLength(okBytes), sha256(okBytes)),
        // Declared hash differs from the live bytes of the mapped file.
        attachment('att-bad', Buffer.byteLength(badBytes), sha256('declared ' + tag)),
      ],
    }
    const chunks = {}
    const descriptors = []
    const declared = []
    for (const [resource, records] of Object.entries(groups)) {
      const id = 'att-c' + (descriptors.length + 1)
      const text = JSON.stringify({ format: 'librefinance.interchange.chunk.v1', id, workspaceId: ws, resource, records })
      chunks[id] = text
      declared.push({ resource, status: 'complete', count: records.length })
      descriptors.push({ id, workspaceId: ws, resource, count: records.length,
        bytes: Buffer.byteLength(text), sha256: sha256(text) })
    }
    const manifest = JSON.stringify({ format: 'librefinance.interchange.v1',
      source: { system: 'generic', instanceId: 'att-inst', version: '1' }, snapshotId: 'att-snap',
      cutoff: '2026-01-31T00:00:00Z', workspaces: [{ id: ws, resources: declared }], chunks: descriptors, artifacts: [] })
    const req = { bundleJson: JSON.stringify({ manifest, chunks }), sourceWorkspaceId: ws }
    const base = app + '/spaces/' + spaceId
    await request('POST', base + '/source-bindings', 200, { ...req, sourceCompanyId: ws,
      evidenceDigest: sha256(manifest), expectedRevision: 0 })
    const evidenceList = base.replace('/spaces/', '/evidence/v1/spaces/') + '/evidence?subjectType=bill&subjectId=bill-dest-1'
    const count = async () => (await request('GET', evidenceList, 200)).evidence.length
    const mappings = [
      { recordId: 'att-ok', fileId: okId, subjectId: 'bill-dest-1' },
      { recordId: 'att-bad', fileId: badId, subjectId: 'bill-dest-1' },
    ]

    const plan = await request('POST', base + '/neutral-import/attachments-plan', 200, { ...req, mappings })
    expect(plan.writes).toBe(false)
    expect(plan.summary).toEqual({ verified: 1, missing: 0, mismatch: 1, unsupported: 0 })
    const byId = Object.fromEntries(plan.entries.map(e => [e.recordId, e]))
    expect(byId['att-ok'].status).toBe('verified')
    expect(byId['att-ok'].observedSha256).toBe(sha256(okBytes))
    expect(byId['att-bad'].status).toBe('mismatch')
    expect(byId['att-bad'].reasons).toEqual(['sha256_mismatch'])
    expect(JSON.stringify(plan)).not.toContain(okName)
    expect(await count()).toBe(0)

    const link = { ...req, mappings, digest: plan.digest, workspaceRevision: plan.workspaceRevision, confirmed: true }
    await request('POST', base + '/neutral-import/attachments-link', 422, { ...link, confirmed: false })
    await request('POST', base + '/neutral-import/attachments-link', 409, { ...link, digest: '0'.repeat(64) })
    await request('POST', base + '/neutral-import/attachments-link', 409, { ...link, workspaceRevision: 'w' + '0'.repeat(24) })
    expect(await count()).toBe(0)

    const linked = await request('POST', base + '/neutral-import/attachments-link', 200, link)
    expect(linked.linked).toBe(1)
    expect(linked.skipped).toBe(1)
    expect(linked.results[0]).toMatchObject({ recordId: 'att-ok', result: 'linked', subjectType: 'bill' })
    expect(await count()).toBe(1)
    const replay = await request('POST', base + '/neutral-import/attachments-link', 200, link)
    expect(replay.results[0].result).toBe('linked')
    expect(await count()).toBe(1)
  } finally {
    const failures = []
    for (const name of created.reverse()) {
      try {
        await deleteSyntheticFile(page, name)
      } catch (cause) {
        failures.push('delete ' + name + ': ' + String(cause?.message ?? cause).slice(0, 200))
      }
    }
    expect.soft(failures, 'synthetic cleanup').toEqual([])
  }
})
