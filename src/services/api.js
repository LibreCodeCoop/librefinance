// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { t } from '@nextcloud/l10n'

import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { projectedCashFlowQuery } from '../projectedCashFlow.js'

const invalidRequestMessage = () => t('librefinance', 'Invalid financial request')

// The native shell owns this selection for the lifetime of its mount.
let readSelection

export function bindFinanceSelection(reader) {
  readSelection = reader
  return () => {
    if (readSelection === reader) readSelection = undefined
  }
}

export async function requestFinancialWorkspace(spaceId, url, method, data, { signal } = {}) {
  const reader = readSelection
  const selection = reader?.()
  if (!selection?.context || selection.spaceId !== Number(spaceId)) {
    throw new Error(invalidRequestMessage())
  }
  const response = await axios({
    url, method, data, signal,
    headers: { Accept: 'application/json', 'X-LibreFinance-Context': selection.context },
  }).finally(() => {
    // A delayed success or conflict must not continue an action in the new
    // workspace, even when navigation returned to the same ID.
    if (readSelection !== reader || reader() !== selection) {
      throw new Error(invalidRequestMessage())
    }
  })
  return response.data
}

// Internal domains retain their feature IDs for per-space authorization,
// but their HTTP controllers now belong to the single LibreFinance app.
const internalDomains = new Set([
  'librefinance_reports', 'librefinance_banking',
  'librefinance_invoicing', 'librefinance_obligations',
  'librefinance_import',
])

const accepted = new Set([
  'librefinance', 'librefinance_reports', 'librefinance_banking',
  'librefinance_invoicing', 'librefinance_obligations',
  'librefinance_import', 'librefinance_nfse',
  // Optional external module: its own app routes, gated by the core module check.
  'librefinance_coop_production',
  // Optional apps of that module (its gate applies): Kimai connector, LibreCode production rules.
  'librefinance_kimai', 'librefinance_coop_librecode',
  // Optional Brazilian accounting module: its own app routes, gated by the core module check.
  'librefinance_br_accounting',
])

/**
 * Scope requests to a trusted installed app and one authorized finance space.
 * Never use a URL from a source document or imported record.
 */
export async function financeApi(app, spaceId, route, method = 'GET', data, options) {
  if (!accepted.has(app)
    || !Number.isSafeInteger(Number(spaceId)) || Number(spaceId) < 1
    // URLSearchParams encodes query spaces as '+'. Never allow it in a path.
    || !/^\/[a-zA-Z0-9/_=&%.-]*(?:\?[a-zA-Z0-9/_?=&%+.-]*)?$/.test(route)
    || route.includes('..')) {
    throw new Error(invalidRequestMessage())
  }
  const owner = internalDomains.has(app) ? 'librefinance' : app
  const base = '/apps/' + owner + '/api/spaces/' + Number(spaceId) + route
  return requestFinancialWorkspace(spaceId, generateUrl(base), method, data, options)
}

/**
 * Reads a list whose request may be dropped when the user changes the search.
 */
export function financeRead(app, spaceId, route, signal) {
  return financeApi(app, spaceId, route, 'GET', undefined, { signal })
}

/**
 * Manual invoice/bill payment allocation with one idempotency key per immutable
 * attempt. The key stays pending when the outcome is unknown (no response or a
 * server error) so an unchanged retry replays instead of duplicating; any edited
 * field (document, account, journal or amount) or a definitive answer renews it.
 * Records a payment that already happened; it never instructs a bank.
 */
// Version 4 UUID from getRandomValues(), which also works on non-secure origins.
function newAllocationKey() {
  const bytes = globalThis.crypto.getRandomValues(new Uint8Array(16))
  bytes[6] = (bytes[6] & 0x0f) | 0x40
  bytes[8] = (bytes[8] & 0x3f) | 0x80
  const hex = Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('')
  return 'alloc:' + hex.slice(0, 8) + '-' + hex.slice(8, 12) + '-' + hex.slice(12, 16)
    + '-' + hex.slice(16, 20) + '-' + hex.slice(20)
}

export function createAllocationAttempts(newKey = newAllocationKey) {
  let pending = null
  return {
    async submit(app, spaceId, invoiceId, { bankAccountId, journalId, amountMinor }) {
      const fingerprint = JSON.stringify([Number(spaceId), Number(invoiceId), bankAccountId, journalId, amountMinor])
      if (!pending || pending.fingerprint !== fingerprint) {
        pending = { fingerprint, key: newKey() }
      }
      const attempt = pending
      try {
        const result = await financeApi(app, spaceId, '/invoices/' + Number(invoiceId) + '/allocations', 'POST',
          { bankAccountId, journalId, amountMinor, operationKey: attempt.key })
        if (pending === attempt) pending = null
        return result
      } catch (error) {
        const status = error?.response?.status
        const code = error?.response?.data?.error
        // Keep the key when the outcome is unknown: no response, 5xx, 408/429 or a busy lock.
        const indeterminate = status === undefined || Number.isNaN(status) || status >= 500
          || status === 408 || status === 429 || code === 'account_reference_busy'
        if (!indeterminate && pending === attempt) pending = null
        throw error
      }
    },
  }
}

/**
 * Read-only immutable customer/supplier identity captured when a document was
 * issued. Separate from the live contact; status "unknown" for legacy documents.
 */
export function invoicePartySnapshot(spaceId, invoiceId) {
  const id = Number(invoiceId)
  if (!Number.isSafeInteger(id) || id < 1) {
    throw new Error(invalidRequestMessage())
  }
  return financeApi('librefinance_invoicing', spaceId, '/invoices/' + id + '/party-snapshot')
}

const bankModule = 'librefinance_banking'

/** Bank provider connections of the workspace (secret references only, never credentials). */
export function listBankConnections(spaceId, afterId = 0) {
  return financeApi(bankModule, spaceId, '/connections?afterId=' + Number(afterId))
}

/** One connection with its lifecycle audit events. */
export function inspectBankConnection(spaceId, connectionId) {
  return financeApi(bankModule, spaceId, '/connections/' + Number(connectionId))
}

/** The reference is derived from ids, so the browser never handles a credential.
 * providerAccountRef is an optional non-secret account identifier, sent only when entered. */
export function createBankConnection(spaceId, { bankAccountId, providerId, currency, providerAccountRef }) {
  const body = {
    bankAccountId: Number(bankAccountId), providerId, currency,
    credentialReference: providerId + '/space-' + Number(spaceId) + '/account-' + Number(bankAccountId),
  }
  if (providerAccountRef) body.providerAccountRef = providerAccountRef
  return financeApi(bankModule, spaceId, '/connections', 'POST', body)
}

/** Lifecycle action pause, resume or revoke guarded by the version last read. */
export function changeBankConnection(spaceId, connectionId, action, expectedVersion) {
  if (!['pause', 'resume', 'revoke'].includes(action)) throw new Error(invalidRequestMessage())
  return financeApi(bankModule, spaceId, '/connections/' + Number(connectionId) + '/' + action,
    'POST', { expectedVersion: Number(expectedVersion) })
}

/** Opt-in (default off) of the scheduled read-only catch-up, guarded by the version last read. */
export function setBankConnectionAutoSync(spaceId, connectionId, enabled, expectedVersion) {
  return financeApi(bankModule, spaceId, '/connections/' + Number(connectionId) + '/auto-sync',
    'POST', { enabled: Boolean(enabled), expectedVersion: Number(expectedVersion) })
}

/** Safe synchronization status (window, last status, failure code, counters). */
export function bankSyncStatus(spaceId, connectionId) {
  return financeApi(bankModule, spaceId, '/connections/' + Number(connectionId) + '/sync')
}

/** Explicit, bounded, read-only synchronization of one window (pending evidence only). */
export function runBankSync(spaceId, connectionId) {
  return financeApi(bankModule, spaceId, '/connections/' + Number(connectionId) + '/sync', 'POST', {})
}

/** Pix received by the connection's account between two Brasília dates (live bank read, at most 7 days). */
export function listReceivedPix(spaceId, connectionId, from, to) {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(from) || !/^\d{4}-\d{2}-\d{2}$/.test(to)) throw new Error(invalidRequestMessage())
  return financeApi(bankModule, spaceId, '/connections/' + Number(connectionId) + '/pix?from=' + from + '&to=' + to)
}

/** Current balance of a connection's account, read live from the bank (read-only, never posted). */
export function loadBankBalance(spaceId, connectionId) {
  return financeApi(bankModule, spaceId, '/connections/' + Number(connectionId) + '/bank-balance')
}

/** Received Pix recorded live and not yet in the statement (provisional), plus the last poll (database read only). */
export function listLivePix(spaceId, connectionId) {
  return financeApi(bankModule, spaceId, '/connections/' + Number(connectionId) + '/pix-live')
}

/** Read the bank's Pix API now (read-only) and return the same view as listLivePix. */
export function pollLivePix(spaceId, connectionId) {
  return financeApi(bankModule, spaceId, '/connections/' + Number(connectionId) + '/pix-live/poll', 'POST', {})
}

/** New idempotency key for one Pix refund attempt (keep it while retrying the same attempt). */
export function newPixRefundKey() {
  const bytes = globalThis.crypto.getRandomValues(new Uint8Array(16))
  return 'pixrefund-' + Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('')
}

/** Refund (devolução) part or all of a received Pix. Moves money; the server checks bank.manage and the remaining amount. */
export function refundPix(spaceId, connectionId, endToEndId, { amountCents, description, requestKey }) {
  if (!/^[ED][0-9]{20}[A-Za-z0-9]{11}$/.test(endToEndId)) throw new Error(invalidRequestMessage())
  return financeApi(bankModule, spaceId, '/connections/' + Number(connectionId) + '/pix/' + endToEndId + '/refunds', 'POST',
    { amountCents: Number(amountCents), description: String(description), requestKey: String(requestKey) })
}

/** Bank charges (Pix or boleto) issued for a sales invoice, newest first. */
export function listInvoiceCharges(spaceId, invoiceId) {
  return financeApi('librefinance_invoicing', spaceId, '/invoices/' + Number(invoiceId) + '/charges')
}

/** New idempotency key for one charge attempt (keep it while retrying the same attempt). */
export function newChargeKey() {
  const bytes = globalThis.crypto.getRandomValues(new Uint8Array(16))
  return 'charge-' + Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('')
}

/** Issue a Pix or boleto charge for what is still open on an issued sales invoice. Nothing leaves the account. */
export function createInvoiceCharge(spaceId, invoiceId, { connectionId, method, dueOn, counterAccountId, requestKey }) {
  if (!['pix', 'boleto'].includes(method) || (dueOn && !/^\d{4}-\d{2}-\d{2}$/.test(dueOn))) throw new Error(invalidRequestMessage())
  return financeApi('librefinance_invoicing', spaceId, '/invoices/' + Number(invoiceId) + '/charges', 'POST', {
    connectionId: Number(connectionId), method, counterAccountId: Number(counterAccountId),
    requestKey: String(requestKey), ...(dueOn ? { dueOn } : {}),
  })
}

/** Ask the bank again about a charge; the invoice is settled when the bank reports it paid. */
export function refreshInvoiceCharge(spaceId, chargeId) {
  return financeApi('librefinance_invoicing', spaceId, '/charges/' + Number(chargeId) + '/refresh', 'POST', {})
}

/** Cancel an open charge at the bank so it can no longer be paid. */
export function cancelInvoiceCharge(spaceId, chargeId) {
  return financeApi('librefinance_invoicing', spaceId, '/charges/' + Number(chargeId) + '/cancel', 'POST', {})
}

/** Ask the bank again for a refund that is still processing. */
export function refreshPixRefund(spaceId, connectionId, refundId) {
  return financeApi(bankModule, spaceId, '/connections/' + Number(connectionId) + '/pix-refunds/' + Number(refundId) + '/refresh', 'POST', {})
}

/**
 * Commercial cancellation of an issued, unpaid invoice or bill and its linked
 * obligation. The server validates the revision and reason; nothing is posted,
 * refunded, reversed, deleted or sent to a fiscal authority.
 */
export function cancelInvoice(spaceId, invoiceId, expectedVersion, reason) {
  const id = Number(invoiceId)
  const version = Number(expectedVersion)
  const text = typeof reason === 'string' ? reason.trim() : ''
  if (!Number.isSafeInteger(id) || id < 1 || !Number.isSafeInteger(version) || version < 0
    || text === '' || text.length > 500) {
    throw new Error(invalidRequestMessage())
  }
  return financeApi('librefinance_invoicing', spaceId, '/invoices/' + id + '/cancel', 'POST',
    { expectedVersion: version, reason: text })
}

/**
 * Read-only original-document evidence of an imported invoice detail. Values are
 * kept verbatim as plain strings (rendered only as escaped text); a document
 * that was not imported, or a malformed payload, yields null.
 */
export function invoiceSourceEvidence(detail) {
  const evidence = detail && typeof detail === 'object' ? detail.sourceEvidence : null
  if (!evidence || typeof evidence !== 'object') {
    return null
  }
  const text = (value) => (typeof value === 'string' ? value : null)
  return {
    number: text(evidence.number),
    notes: text(evidence.notes),
    orderReference: text(evidence.orderReference),
    status: text(evidence.status) ?? '',
    reference: text(evidence.reference),
  }
}

const recurringRoot = '/invoice-recurring-templates'
const recurringModule = 'librefinance_invoicing'

function recurringId(templateId) {
  const id = Number(templateId)
  if (!Number.isSafeInteger(id) || id < 1) throw new Error(invalidRequestMessage())
  return id
}

/** Approved recurring invoice and bill templates with their occurrences. */
export function listRecurringInvoiceTemplates(spaceId, afterId = 0) {
  return financeApi(recurringModule, spaceId, recurringRoot + '?afterId=' + Math.max(0, Number(afterId) || 0))
}

/** Read-only preview of dates and exact amounts; nothing is written. */
export function previewRecurringInvoice(spaceId, spec) {
  return financeApi(recurringModule, spaceId, recurringRoot + '/preview', 'POST', spec)
}

/** Approve exactly the reviewed preview. A retry with the same key returns the stored template. */
export function approveRecurringInvoice(spaceId, requestKey, spec, preview) {
  return financeApi(recurringModule, spaceId, recurringRoot, 'POST', {
    ...spec,
    requestKey,
    approvedIssueOn: preview.occurrences.map(o => o.issueOn),
    approvedTotalsMinor: preview.occurrences.map(o => o.totalMinor),
  })
}

/** Lifecycle action of one template: pause, resume or stop. Drafts only; nothing is issued or paid. */
export function changeRecurringInvoice(spaceId, templateId, action) {
  if (!['pause', 'resume', 'stop'].includes(action)) throw new Error(invalidRequestMessage())
  return financeApi(recurringModule, spaceId, recurringRoot + '/' + recurringId(templateId) + '/' + action, 'POST', {})
}

/** Closed vocabulary of recurring-document codes; the response body is never echoed. */
export function recurringInvoiceError(error) {
  const code = error?.response?.data?.error
  switch (code) {
  case 'preview_changed':
    return t('librefinance', 'The preview changed. Review the new dates and amounts before approving.')
  case 'recurrence_stopped':
    return t('librefinance', 'This recurrence is stopped and cannot change.')
  case 'recurring_template_not_found':
    return t('librefinance', 'This recurrence no longer exists.')
  case 'recurrence_day_unavailable':
    return t('librefinance', 'The chosen day does not exist in every month. Use the last day of the month or pick another day.')
  case 'invalid_recurrence':
  case 'invalid_invoice_period':
  case 'invalid_date':
    return t('librefinance', 'Check the start date, number of occurrences and interval.')
  case 'invalid_invoice_lines':
  case 'invalid_invoice_total':
    return t('librefinance', 'Check the lines: every line needs a description, quantity and price.')
  default:
    return financeError(error)
  }
}

/** Registered migration source providers with status and reason (read-only). */
export function importSources(spaceId) {
  return financeApi('librefinance', spaceId, '/import-sources')
}

/**
 * Bounded read-only discovery preview of an exported bundle through an available
 * provider. No network, credential or posting; the provider ID is validated.
 */
export function previewImportSource(spaceId, sourceId, { format, bundleJson, pageSize = 50, maxPages = 10 }) {
  if (!/^[a-z][a-z0-9_-]{2,23}$/.test(String(sourceId))) {
    throw new Error(invalidRequestMessage())
  }
  return financeApi('librefinance', spaceId, '/import-sources/' + sourceId + '/preview', 'POST',
    { format, bundleJson, pageSize, maxPages })
}

/**
 * Local inspection of a neutral bundle for the source-binding confirmation: the
 * declared source instance, the selectable source companies and the SHA-256 digest
 * of the manifest text, which the server recomputes. Nothing is sent or stored.
 */
export async function inspectBindingEvidence(bundleJson) {
  let manifestText
  let manifest
  try {
    manifestText = JSON.parse(bundleJson)?.manifest
    manifest = JSON.parse(manifestText)
  } catch {
    throw new Error(invalidRequestMessage())
  }
  const instanceId = manifest?.source?.instanceId
  const system = manifest?.source?.system
  if (typeof manifestText !== 'string' || typeof instanceId !== 'string' || typeof system !== 'string'
    || !Array.isArray(manifest.workspaces)) {
    throw new Error(invalidRequestMessage())
  }
  if (!globalThis.crypto?.subtle) {
    const insecure = new Error(t('librefinance', 'A secure (HTTPS) connection is required to inspect source evidence.'))
    insecure.code = 'secure_context_required'
    throw insecure
  }
  const bytes = new TextEncoder().encode(manifestText)
  const digest = Array.from(new Uint8Array(await globalThis.crypto.subtle.digest('SHA-256', bytes)))
    .map(byte => byte.toString(16).padStart(2, '0')).join('')
  return {
    system,
    instanceId,
    evidenceDigest: digest,
    companies: manifest.workspaces.map(workspace => String(workspace.id)),
  }
}

/**
 * Explicit confirmation that the inspected instance owns one source-company
 * namespace. It writes only the binding: no journal, payment or reconciliation.
 */
export function confirmSourceBinding(spaceId, { bundleJson, sourceCompanyId, evidenceDigest, expectedRevision = 0 }) {
  return financeApi('librefinance', spaceId, '/source-bindings', 'POST',
    { bundleJson, sourceCompanyId, evidenceDigest, expectedRevision })
}

/**
 * Neutral-bundle import (#369). The source workspace is chosen explicitly from the
 * manifest; the server validates the bundle, requires the verified source-instance
 * binding and recomputes the deterministic batches on every call. Nothing is posted.
 */
export function neutralImportReview(spaceId, { bundleJson, sourceWorkspaceId, diagnosticOffset = 0 }) {
  return financeApi('librefinance', spaceId, '/neutral-import/review', 'POST',
    { bundleJson, sourceWorkspaceId, diagnosticOffset })
}

/** Read-only plan of one batch, bound to the bundle, source workspace and mapping. */
export function neutralImportPlan(spaceId, { bundleJson, sourceWorkspaceId, batchIndex, mappingHash = '', cutoff = '' }) {
  return financeApi('librefinance', spaceId, '/neutral-import/plan', 'POST',
    { bundleJson, sourceWorkspaceId, batchIndex: Number(batchIndex), mappingHash, cutoff })
}

/** Confirmed apply of one batch step; resumable through offset/nextOffset. */
export function neutralImportApply(spaceId, { bundleJson, sourceWorkspaceId, batchIndex, mappingHash, planHash, cutoff = '', limit = 0, offset = 0 }) {
  return financeApi('librefinance', spaceId, '/neutral-import/apply', 'POST',
    { bundleJson, sourceWorkspaceId, batchIndex: Number(batchIndex), mappingHash, planHash,
      confirmed: true, cutoff, limit: Number(limit), offset: Number(offset) })
}

/** Read-only plan of the neutral financial effects (movements, transfers, settlements, reconciliations). */
export function neutralEffectsPlan(spaceId, { bundleJson, sourceWorkspaceId, mappingHash = '' }) {
  return financeApi('librefinance', spaceId, '/neutral-import/effects-plan', 'POST',
    { bundleJson, sourceWorkspaceId, mappingHash })
}

/** Confirmed, effects-hash-bound apply; an exact replay never repeats a financial effect. */
export function neutralEffectsApply(spaceId, { bundleJson, sourceWorkspaceId, mappingHash, effectsHash }) {
  return financeApi('librefinance', spaceId, '/neutral-import/effects-apply', 'POST',
    { bundleJson, sourceWorkspaceId, mappingHash, effectsHash, confirmed: true })
}

/**
 * Staged financial effects of a retained capture (movements and transfer_legs only). The
 * server recomputes the mapping and effects hashes from the sealed capture; the client
 * sends identifiers, the cursor and hashes it was shown, never rows. Review is read-only.
 */
const stagedEffectsPath = (captureId, action) => '/staged-captures/' + encodeURIComponent(captureId) + '/' + action

export function stagedEffectsReview(spaceId, { captureId, resource, after = 0 }) {
  const query = new URLSearchParams({ resource, after: String(Number(after)) })
  return financeApi('librefinance', spaceId, stagedEffectsPath(captureId, 'effects-review') + '?' + query.toString(), 'GET')
}

/** Read-only plan; returns the effects hash required to apply. */
export function stagedEffectsPlan(spaceId, { captureId, resource, after = 0, mappingHash }) {
  return financeApi('librefinance', spaceId, stagedEffectsPath(captureId, 'effects-plan'), 'POST',
    { resource, after: Number(after), mappingHash })
}

/** Confirmed apply of one page; an exact replay never repeats an effect. */
export function stagedEffectsApply(spaceId, { captureId, resource, after = 0, mappingHash, effectsHash }) {
  return financeApi('librefinance', spaceId, stagedEffectsPath(captureId, 'effects-apply'), 'POST',
    { resource, after: Number(after), mappingHash, effectsHash, confirmed: true })
}

/**
 * Cash-basis opening balances of the imported bank accounts of one source company, against an
 * explicitly chosen equity account. Confirmed write; an exact repeat only replays.
 */
export function postImportOpeningBalances(spaceId, { sourceCompanyId, sourceSystem, equityAccountId }) {
  return financeApi('librefinance', spaceId, '/source-accounts/opening-balances', 'POST',
    { sourceCompanyId, sourceSystem, equityAccountId: Number(equityAccountId), confirmed: true })
}

function ageingQuery(scope, extra = {}) {
  const query = new URLSearchParams({
    asOf: scope.asOf, direction: scope.direction,
  })
  if (Number(scope.partyId) > 0) query.set('partyId', String(Number(scope.partyId)))
  if (scope.currency) query.set('currency', scope.currency)
  for (const [name, value] of Object.entries(extra)) query.set(name, String(value))
  return query.toString()
}

/** Ageing totals per currency for one explicit cutoff, direction and party. */
export function ageingSummary(spaceId, scope) {
  return financeApi('librefinance_reports', spaceId, '/ageing-report?' + ageingQuery(scope))
}

/** One stable keyset page of ageing drill-down rows (same scope as the totals). */
export function ageingDetail(spaceId, scope, afterId = 0, limit = 50) {
  return financeApi('librefinance_reports', spaceId,
    '/ageing-report/detail?' + ageingQuery(scope, { afterId, limit }))
}

/** One export page; the export uses exactly the scope and cutoff of the totals. */
export function ageingExportPage(spaceId, scope, afterId = 0, limit = 250) {
  return financeApi('librefinance_reports', spaceId,
    '/ageing-report/export?' + ageingQuery(scope, { afterId, limit }))
}

/** Projected cash flow from today: open titles and (optionally) drafts by due month. */
export function projectedCashFlow(spaceId, options = {}) {
  return financeApi('librefinance_reports', spaceId, '/projected-cash-flow?' + projectedCashFlowQuery(options))
}

function memberEquityQuery(scope, extra = {}) {
  const query = new URLSearchParams({ year: String(Number(scope.year)) })
  if (Number(scope.contactId) > 0) query.set('contactId', String(Number(scope.contactId)))
  if (Number(scope.month) > 0) query.set('month', String(Number(scope.month)))
  if (scope.classification) query.set('classification', scope.classification)
  if (scope.snapshot) query.set('snapshot', scope.snapshot)
  for (const [name, value] of Object.entries(extra)) query.set(name, String(value))
  return query.toString()
}

/** Member capital/reserve totals from explicit attribution evidence for one competence year. */
export function memberEquitySummary(spaceId, scope) {
  return financeApi('librefinance_reports', spaceId, '/member-equity?' + memberEquityQuery({ year: scope.year, contactId: scope.contactId }))
}

/** One keyset page of drill-down rows (source postings and evidence) of the same scope. */
export function memberEquityPostings(spaceId, scope, afterId = 0, limit = 50) {
  return financeApi('librefinance_reports', spaceId,
    '/member-equity/postings?' + memberEquityQuery(scope, { afterId, limit }))
}

/** One keyset page of imported member capital positions (cota parte) with the workspace totals. */
export function memberCapitalPositions(spaceId, afterId = 0, limit = 200) {
  const query = new URLSearchParams({ afterId: String(Number(afterId)), limit: String(Number(limit)) })
  return financeApi('librefinance_reports', spaceId, '/member-capital/positions?' + query.toString())
}

/** One export page; reauthorized by the server with reports.export on every request. */
export function memberEquityExportPage(spaceId, scope, afterId = 0, limit = 250) {
  return financeApi('librefinance_reports', spaceId,
    '/member-equity/export?' + memberEquityQuery(scope, { afterId, limit }))
}

function summaryQuery(scope, extra = {}) {
  const query = new URLSearchParams({
    report: scope.report, from: scope.from, through: scope.through, basis: scope.basis,
  })
  if (scope.source) query.set('source', scope.source)
  if (Number(scope.categoryId) > 0) query.set('categoryId', String(Number(scope.categoryId)))
  if (Number(scope.partyId) > 0) query.set('partyId', String(Number(scope.partyId)))
  if (scope.currency) query.set('currency', scope.currency)
  for (const [name, value] of Object.entries(extra)) query.set(name, String(value))
  return query.toString()
}

/** Income, expense, income/expense, profit-and-loss or tax summary (exact decimal strings). */
export function financialSummary(spaceId, scope) {
  return financeApi('librefinance_reports', spaceId, '/financial-summary?' + summaryQuery(scope))
}

/** One keyset page of the rows contributing to the summary (drill-down). */
export function financialSummaryDetail(spaceId, scope, snapshot = '', afterId = 0, limit = 50) {
  return financeApi('librefinance_reports', spaceId,
    '/financial-summary/detail?' + summaryQuery(scope, { snapshot, afterId, limit }))
}

/** One export page; the snapshot of the totals is required so a changed ledger is refused. */
export function financialSummaryExportPage(spaceId, scope, snapshot, afterId = 0, limit = 250) {
  return financeApi('librefinance_reports', spaceId,
    '/financial-summary/export?' + summaryQuery(scope, { snapshot, afterId, limit }))
}

/** Read-only audit of inconsistencies; a snapshot fingerprint pins a repeat read (409 when records changed). */
export function auditInconsistencies(spaceId, snapshot = '') {
  const query = snapshot ? '?snapshot=' + encodeURIComponent(snapshot) : ''
  return financeApi('librefinance_reports', spaceId, '/audit-inconsistencies' + query)
}

const recurrenceModule = 'librefinance_obligations'

/** Recurrence templates of the workspace with created/pending/blocked/cancelled counts. */
export function recurrenceTemplates(spaceId, { sourceObligationId = 0, beforeId = 0 } = {}) {
  const source = Number(sourceObligationId)
  const before = Number(beforeId)
  if (!Number.isSafeInteger(source) || source < 0 || !Number.isSafeInteger(before) || before < 0) {
    throw new Error(invalidRequestMessage())
  }
  return financeApi(recurrenceModule, spaceId,
    '/recurrence-templates?sourceObligationId=' + source + '&beforeId=' + before)
}

/** One page of occurrences of a template (created obligations and pending dates). */
export function recurrenceOccurrences(spaceId, templateId, afterId = 0) {
  const template = Number(templateId)
  if (!Number.isSafeInteger(template) || template < 1) throw new Error(invalidRequestMessage())
  return financeApi(recurrenceModule, spaceId,
    '/recurrence-templates/' + template + '/occurrences?afterId=' + Number(afterId))
}

/** Only the known rule fields of a recurrence request are sent. */
function recurrenceRuleFields(rule) {
  const keys = ['count', 'stepMonths', 'endOfMonth', 'frequency', 'interval', 'limitBy', 'untilOn', 'leadDays']
  return Object.fromEntries(keys.filter(key => rule[key] !== undefined).map(key => [key, rule[key]]))
}

/**
 * Enable generation by approving the exact previewed dates and amount.
 * Creating the template creates no obligation, settlement, posting or bank instruction.
 */
export function approveRecurrence(spaceId, obligationId, { approvedIssuedOn, approvedAmountMinor, ...rule }) {
  const source = Number(obligationId)
  if (!Number.isSafeInteger(source) || source < 1) throw new Error(invalidRequestMessage())
  return financeApi(recurrenceModule, spaceId, '/obligations/' + source + '/recurrence-templates', 'POST',
    { ...recurrenceRuleFields(rule), approvedIssuedOn, approvedAmountMinor })
}

/** Change a template to a new version; only pending occurrences are replaced. */
export function reviseRecurrence(spaceId, templateId, { approvedIssuedOn, approvedAmountMinor, ...rule }) {
  const template = Number(templateId)
  if (!Number.isSafeInteger(template) || template < 1) throw new Error(invalidRequestMessage())
  return financeApi(recurrenceModule, spaceId, '/recurrence-templates/' + template + '/revisions', 'POST',
    { ...recurrenceRuleFields(rule), approvedIssuedOn, approvedAmountMinor })
}

/** Pause, resume or stop a template; existing obligations are never deleted. */
export function changeRecurrence(spaceId, templateId, action) {
  const template = Number(templateId)
  if (!Number.isSafeInteger(template) || template < 1 || !['pause', 'resume', 'stop'].includes(action)) {
    throw new Error(invalidRequestMessage())
  }
  return financeApi(recurrenceModule, spaceId, '/recurrence-templates/' + template + '/' + action, 'POST', {})
}

/**
 * Read-only statement balance diagnostic for one bank account and cutoff.
 * Sends either OFX text or an explicit balance; nothing is stored or posted.
 */
export async function loadStatementBalance(spaceId, { bankAccountId, cutoff, ofx = '',
  statementBalanceMinor = null, statementDate = null, periodFrom = null, periodThrough = null }) {
  if (!Number.isSafeInteger(Number(bankAccountId)) || Number(bankAccountId) < 1
    || !/^\d{4}-\d{2}-\d{2}$/.test(cutoff)) {
    throw new Error(invalidRequestMessage())
  }
  const payload = { bankAccountId: Number(bankAccountId), cutoff }
  if (ofx) {
    payload.ofx = ofx
  } else {
    if (statementBalanceMinor !== null) payload.statementBalanceMinor = statementBalanceMinor
    if (statementDate) payload.statementDate = statementDate
    if (periodFrom) payload.periodFrom = periodFrom
    if (periodThrough) payload.periodThrough = periodThrough
  }
  return financeApi('librefinance_banking', spaceId, '/statement-balance', 'POST', payload)
}

/**
 * Read-only imported statement closings (reconciliation history) of one bank account,
 * with the ledger balance of the account on each closing date.
 */
export async function loadStatementClosings(spaceId, accountId) {
  if (!Number.isSafeInteger(Number(accountId)) || Number(accountId) < 1) {
    throw new Error(invalidRequestMessage())
  }
  return financeApi('librefinance_banking', spaceId, `/bank-accounts/${Number(accountId)}/statement-closings`)
}

// Closed vocabulary of stable derived-export refusal codes. Anything else is
// reported as the generic code; a response body is never echoed.
const exportCodes = new Set([
  'export_scope_required', 'export_scope_incomplete', 'export_too_large', 'export_unrepresentable',
  'source_unpreserved', 'source_unverified', 'source_not_found', 'invalid_date', 'invalid_period',
  'empty_export', 'permission_denied', 'module_disabled', 'bank_account_not_found',
  'space_not_found', 'unsupported_currency',
])

async function exportFailureCode(error) {
  let code = error?.response?.data?.error
  const body = error?.response?.data
  if (typeof Blob !== 'undefined' && body instanceof Blob) {
    try {
      code = JSON.parse(await body.text())?.error
    } catch {
      code = undefined
    }
  }
  return exportCodes.has(code) ? code : 'export_failed'
}

/**
 * Download the derived OFX of one account and closed period. The result is a
 * Blob plus the server-declared derived/source status; a refusal throws an
 * error that carries only a stable `exportCode`.
 */
export async function downloadDerivedOfx(spaceId, { bankAccountId, from, through,
  requireVerified = false, correctionSourceId = '' }) {
  const reader = readSelection
  const selection = reader?.()
  if (!selection?.context || selection.spaceId !== Number(spaceId)
    || !Number.isSafeInteger(Number(bankAccountId)) || Number(bankAccountId) < 1
    || !/^\d{4}-\d{2}-\d{2}$/.test(from) || !/^\d{4}-\d{2}-\d{2}$/.test(through)
    || (correctionSourceId && !/^[A-Za-z0-9][A-Za-z0-9_.:]{0,63}$/.test(correctionSourceId))) {
    throw new Error(invalidRequestMessage())
  }
  const query = new URLSearchParams({ bankAccountId: String(Number(bankAccountId)), from, through })
  if (requireVerified) query.set('requireVerified', '1')
  if (correctionSourceId) query.set('correctionSourceId', correctionSourceId)
  let response
  try {
    response = await axios({
      url: generateUrl('/apps/librefinance/api/spaces/' + Number(spaceId)
        + '/transactions/export?' + query.toString()),
      method: 'GET', responseType: 'blob',
      headers: { 'X-LibreFinance-Context': selection.context },
    })
  } catch (error) {
    const exportCode = await exportFailureCode(error)
    // A delayed refusal must not surface in a different workspace selection.
    if (readSelection !== reader || reader() !== selection) throw new Error(invalidRequestMessage())
    throw Object.assign(new Error('export_failed'), { exportCode })
  }
  if (readSelection !== reader || reader() !== selection) throw new Error(invalidRequestMessage())
  return {
    blob: response.data,
    filename: 'derived-' + Number(bankAccountId) + '-' + from + '-' + through + '.ofx',
    derived: response.headers?.['x-librefinance-derived'] === 'true',
    sourceStatus: response.headers?.['x-librefinance-source-status'] ?? 'source_unpreserved',
  }
}

function evidenceBase(spaceId) {
  if (!Number.isSafeInteger(Number(spaceId)) || Number(spaceId) < 1) {
    throw new Error(invalidRequestMessage())
  }
  return generateUrl('/apps/librefinance/api/evidence/v1/spaces/' + Number(spaceId) + '/evidence')
}

/** Read-only bulk preview of explicit file IDs; items are {fileId, subjectType, subjectId}. */
export function previewEvidenceLinks(spaceId, items) {
  return requestFinancialWorkspace(spaceId, evidenceBase(spaceId) + '/preview', 'POST', { items })
}

/** Confirm exactly the accepted preview entries; items add expectedRevision. */
export function confirmEvidenceLinks(spaceId, workspaceRevision, items) {
  return requestFinancialWorkspace(spaceId, evidenceBase(spaceId) + '/confirm', 'POST',
    { workspaceRevision, items })
}

/** Link one file ID as original evidence of one explicit subject. */
export function linkEvidence(spaceId, fileId, subjectType, subjectId) {
  return requestFinancialWorkspace(spaceId, evidenceBase(spaceId), 'POST',
    { fileId, subjectType, subjectId })
}

/** List the evidence references of one explicit subject (never content). */
export function listEvidence(spaceId, subjectType, subjectId, beforeId = null) {
  const params = { subjectType, subjectId }
  // Newest first; beforeId is the nextCursor of the previous page.
  if (beforeId !== null) params.beforeId = String(beforeId)
  const query = new URLSearchParams(params).toString()
  return requestFinancialWorkspace(spaceId, evidenceBase(spaceId) + '?' + query, 'GET')
}

/** Read the bounded metadata and status of one evidence reference (never content). */
export function readEvidence(spaceId, evidenceId) {
  return requestFinancialWorkspace(spaceId, evidenceBase(spaceId) + '/' + encodeURIComponent(evidenceId), 'GET')
}

/** Revoke an evidence reference; it stays recorded as unavailable. */
export function revokeEvidence(spaceId, evidenceId) {
  return requestFinancialWorkspace(spaceId, evidenceBase(spaceId) + '/' + encodeURIComponent(evidenceId) + '/revoke', 'POST')
}

/**
 * Upload a receipt or supplier document: the server saves it at the kind's layout path, as the
 * current user, and links it to one explicit subject. Returns {path, evidence}.
 */
export function uploadEvidenceFile(spaceId, kind, subjectType, subjectId, file, description = '') {
  if (!['receipt', 'supplier_document'].includes(kind) || !(file instanceof Blob)
    || !Number.isSafeInteger(Number(spaceId)) || Number(spaceId) < 1) {
    throw new Error(invalidRequestMessage())
  }
  const form = new FormData()
  form.append('subjectType', subjectType)
  form.append('subjectId', subjectId)
  if (description) form.append('description', description)
  form.append('file', file, file.name || 'file')
  return requestFinancialWorkspace(spaceId,
    generateUrl('/apps/librefinance/api/spaces/' + Number(spaceId) + '/files/' + kind), 'POST', form)
}

/** Fixed message of an upload refusal code, else ''. The server body is never echoed. */
export function uploadErrorMessage(error) {
  switch (error?.response?.data?.error) {
  case 'file_root_not_configured':
    return t('librefinance', 'Choose the folder for this kind of file in Settings > Files first.')
  case 'file_root_unavailable':
    return t('librefinance', 'You cannot create files in the folder configured for this kind of file.')
  case 'receipt_number_missing':
    return t('librefinance', 'This entry has no receipt number yet.')
  case 'file_path_conflict':
    return t('librefinance', 'No free file name was found at the configured path.')
  case 'evidence_too_large':
    return t('librefinance', 'The file is too large.')
  case 'file_subject_not_found':
  case 'invalid_file_subject':
    return t('librefinance', 'Files can only be saved for a posted entry or a purchase document.')
  case 'file_write_failed':
    return t('librefinance', 'The file could not be saved now. Try again in a moment.')
  case 'file_empty':
  case 'file_required':
    return t('librefinance', 'Choose a non-empty file.')
  default:
    return ''
  }
}

/** Closed vocabulary of evidence error codes; the server body is never echoed. */
export function evidenceErrorCode(error) {
  const code = error?.response?.data?.error
  return ['evidence_stale_revision', 'evidence_stale_workspace', 'evidence_ambiguous_selection',
    'file_not_found', 'evidence_unavailable', 'evidence_too_large', 'permission_denied',
    'invalid_evidence_reference'].includes(code) ? code : ''
}

/** Stable translated message of an allowlisted provider failure code, else ''. */
export function bankSyncFailureMessage(code) {
  switch (code) {
  case 'sync_rate_limited':
    return t('librefinance', 'The bank limited requests. Nothing was marked as synchronized; try again later.')
  case 'sync_access_rejected':
    return t('librefinance', 'The bank rejected access. Nothing was marked as synchronized.')
  case 'sync_provider_unavailable':
    return t('librefinance', 'The bank is temporarily unavailable. Nothing was marked as synchronized; try again later.')
  case 'sync_binding_mismatch':
    return t('librefinance', 'The bank account does not match this connection. Nothing was marked as synchronized.')
  case 'sync_review_required':
    return t('librefinance', 'The connection needs review before it can synchronize. Nothing was marked as synchronized.')
  case 'sync_reader_unavailable':
    return t('librefinance', 'The statement reader is unavailable. Nothing was marked as synchronized; try again later.')
  default:
    return ''
  }
}

export function chargeFailureMessage(code) {
  switch (code) {
  case 'charge_unsupported':
  case 'charge_method_unavailable':
    return t('librefinance', 'This bank connection cannot issue this kind of charge.')
  case 'charge_due_date_invalid':
    return t('librefinance', 'Choose a due date from today on. A boleto always needs one.')
  case 'charge_payer_invalid':
    return t('librefinance', 'The customer needs a valid CPF or CNPJ and, for a boleto, a complete billing address.')
  case 'charge_already_open':
    return t('librefinance', 'This invoice already has an open charge. Cancel it before issuing another one.')
  case 'charge_nothing_due':
    return t('librefinance', 'Nothing is left to receive on this invoice.')
  case 'charge_rejected':
    return t('librefinance', 'The bank refused the charge. Nothing was created.')
  case 'charge_not_confirmed':
    return t('librefinance', 'The bank has not confirmed this charge yet. Check it again first.')
  case 'charge_access_rejected':
    return t('librefinance', 'The bank rejected access to charges for this connection.')
  case 'charge_rate_limited':
    return t('librefinance', 'The bank limited requests. Try again in a moment.')
  case 'charge_provider_unavailable':
  case 'charge_not_sent':
    return t('librefinance', 'The bank is temporarily unavailable. Try again later.')
  default:
    return ''
  }
}

export function pixFailureMessage(code) {
  switch (code) {
  case 'pix_unsupported':
    return t('librefinance', 'This bank connection does not support Pix.')
  case 'pix_window_invalid':
    return t('librefinance', 'Choose up to 7 days, ending today at the latest.')
  case 'pix_refund_amount_exceeded':
    return t('librefinance', 'The amount is more than what can still be refunded for this Pix.')
  case 'pix_refund_amount_invalid':
    return t('librefinance', 'Enter an amount greater than zero.')
  case 'pix_refund_description_invalid':
    return t('librefinance', 'Enter a reason of up to 140 characters.')
  case 'pix_not_found':
    return t('librefinance', 'The bank did not find this Pix.')
  case 'pix_access_rejected':
    return t('librefinance', 'The bank rejected access to Pix for this connection.')
  case 'pix_rate_limited':
    return t('librefinance', 'The bank limited requests. Try again in a moment.')
  case 'pix_provider_unavailable':
  case 'pix_refund_not_sent':
    return t('librefinance', 'The bank is temporarily unavailable. Try again later.')
  default:
    return ''
  }
}

/**
 * Map a failed request to a localized, safe message. Response bodies, raw
 * server strings and identifiers are never echoed: only the HTTP status and a
 * closed set of actionable codes select a source string.
 */
export function financeError(error) {
  const status = Number(error?.response?.status)
  const code = error?.response?.data?.error
  if (code === 'revision_conflict') {
    return t('librefinance', 'Permissions changed. Refresh the workspace before trying again.')
  }
  if (code === 'grant_revision_required') {
    return t('librefinance', 'Load the current permissions before changing access.')
  }
  if (code === 'invalid_timezone') {
    return t('librefinance', 'Unknown time zone. Choose one from the list.')
  }
  // Closed vocabulary of fixed server codes that identify the failed action.
  // Membership is an exact match, so a body that merely contains one of them
  // (or any identifier) never reaches the screen.
  // These two fixed codes were always shown as-is by the contact profile
  // journey (tests/e2e/contact-profile.spec.mjs asserts them). Only the exact
  // matched constant is returned, never the response body or an identifier.
  if (code === 'permission_denied' || code === 'contact_not_found') {
    return code
  }
  // Closed provider-facing synchronization codes: stable messages, never the body.
  const pixMessage = pixFailureMessage(code)
  if (pixMessage && [404, 422, 429, 503].includes(status)) {
    return pixMessage
  }
  const chargeMessage = chargeFailureMessage(code)
  if (chargeMessage && [409, 422, 429, 503].includes(status)) {
    return chargeMessage
  }
  const syncMessage = bankSyncFailureMessage(code)
  if (syncMessage && [422, 429, 503].includes(status)) {
    return syncMessage
  }
  // Closed invoice-line validation codes of the exact commercial calculation contract.
  if (status === 422 && code === 'invalid_discount') {
    return t('librefinance', 'The discount must be zero or more and cannot exceed the line total.')
  }
  // The server answers 404 for a missing rule id and 422 for the other rule codes.
  if ((status === 422 && ['invalid_tax_rule', 'unsupported_tax_combination',
    'tax_jurisdiction_mismatch', 'tax_rule_not_effective'].includes(code))
    || (status === 404 && code === 'tax_rule_not_found')) {
    return t('librefinance', 'Review the selected tax and withholding rules for the document date and jurisdiction.')
  }
  if (status === 422 && code === 'attributed_contact_same_as_document') {
    return t('librefinance', 'The attributed customer must be another contact than the customer or supplier of the document.')
  }
  if (status === 404 && code === 'attributed_contact_not_found') {
    return t('librefinance', 'The attributed customer was not found or is archived.')
  }
  if ([401, 403, 404].includes(status)) {
    return t('librefinance', 'This financial data is unavailable or you no longer have access to it.')
  }
  if (status >= 500 || (!status && (error?.request || ['ERR_NETWORK', 'ECONNABORTED', 'ETIMEDOUT'].includes(error?.code)))) {
    return t('librefinance', 'The service is temporarily unavailable. Try again in a moment.')
  }
  // Trusted local validation carries a typed code, never a server string.
  if (!status && error?.code === 'select_accounts_and_amount') {
    return t('librefinance', 'Select the accounts and enter the amount.')
  }
  // Local amount parsing throws an already localized message with a typed code.
  if (!status && error?.code === 'invalid_amount' && typeof error?.message === 'string' && error.message) {
    return error.message
  }
  if (!status && error?.code === 'secure_context_required' && typeof error?.message === 'string' && error.message) {
    return error.message
  }
  // The invalid-request guard is a local, already localized message.
  if (!status && error?.message === invalidRequestMessage()) return error.message
  // Local money parsing (src/money.js) throws these exact localized messages
  // without a code. Only an error with no HTTP response can carry them.
  if (!status && !error?.response && [
    t('librefinance', 'Enter a valid amount with up to two decimal places.'),
    t('librefinance', 'Amount outside the permitted limits.'),
  ].includes(error?.message)) {
    return error.message
  }
  return t('librefinance', 'Financial operation failed')
}

/**
 * Request body of one draft line. A line without components keeps the legacy
 * single-rule payload unchanged; a component line sends exact minor-unit
 * discountMinor and ordered taxRuleIds and never taxRuleId. No arithmetic.
 */
export function buildInvoiceLinePayload(line, { parsePrice, parseDiscount }) {
  const base = {
    description: line.description.trim(), quantity: Number(line.quantity),
    unitPriceMinor: parsePrice(line.price),
  }
  // The stored line this line edits: its item field values follow it when the draft is saved.
  if (Number(line.id) > 0) base.id = Number(line.id)
  const customFields = line.customFields && !Array.isArray(line.customFields) ? line.customFields : {}
  if (Object.keys(customFields).length) base.customFields = { ...customFields }
  // Transitional: the stored per-line customer of the native column is sent back unchanged (no
  // screen edits it any more), so saving a draft never clears it.
  if (Number(line.attributedContactId) > 0) base.attributedContactId = Number(line.attributedContactId)
  if (!line.components) return { ...base, taxRuleId: Number(line.taxRuleId) || null }
  return {
    ...base, discountMinor: parseDiscount(line.discount),
    taxRuleIds: (line.taxRuleIds || []).map(Number),
  }
}

/**
 * Editable form line from a persisted line. Component drafts keep every rule
 * (in stored order) and the discount; persisted server amounts are carried
 * read-only for display.
 */
export function normalizeInvoiceLine(line, { amountInput, discountInput }) {
  const form = {
    description: line.description, quantity: line.quantity,
    price: amountInput(Number(line.unit_price_minor)), taxRuleId: line.tax_rule_id || 0,
    components: false, discount: '', taxRuleIds: [], persisted: null,
    id: Number(line.id) || 0,
    customFields: line.custom_fields && !Array.isArray(line.custom_fields) ? { ...line.custom_fields } : {},
    attributedContactId: Number(line.attributed_contact_id) || 0,
  }
  const snapshot = line.tax_snapshot
  if (snapshot?.contractVersion === 'librefinance.historical-withholding.v1' && Array.isArray(snapshot.recordedWithholdings)) {
    // Historical components are immutable source amounts, not native rule IDs.
    return { ...form, persisted: {
      grossMinor: snapshot.grossMinor, discountMinor: snapshot.discountMinor,
      baseMinor: line.base_minor, components: [], recordedWithholdings: snapshot.recordedWithholdings,
    } }
  }
  if (!snapshot || !Array.isArray(snapshot.components)) return form
  const fromComponents = snapshot.components.map(item => Number(item.ruleId))
  const fromRules = Array.isArray(snapshot.rules) ? snapshot.rules.map(item => Number(item.id)) : []
  const ids = (fromComponents.some(id => id > 0) ? fromComponents : fromRules)
    .filter(id => Number.isSafeInteger(id) && id > 0)
  return {
    ...form, taxRuleId: 0, components: true, taxRuleIds: ids,
    discount: discountInput(Number(snapshot.discountMinor) || 0),
    persisted: {
      grossMinor: snapshot.grossMinor, discountMinor: snapshot.discountMinor,
      baseMinor: line.base_minor, components: snapshot.components,
    },
  }
}

/**
 * Release an incorrect bank match. Only the claim of this bank transaction is
 * released and the statement item returns to pending; no journal, posting or
 * balance is changed. A non-empty reason is required.
 */
export async function releaseBankMatch(spaceId, transactionId, reason, expectedJournalId) {
  const id = Number(transactionId)
  const journal = Number(expectedJournalId)
  const text = typeof reason === 'string' ? reason.trim() : ''
  if (!Number.isSafeInteger(id) || id < 1 || !Number.isSafeInteger(journal) || journal < 1 || text === '') {
    throw new Error(invalidRequestMessage())
  }
  return financeApi('librefinance_banking', spaceId,
    '/transactions/' + id + '/release-match', 'POST', { reason: text, expectedJournalId: journal })
}

/**
 * Record the money of a pending statement line and reconcile the line with it, in one step.
 * The server takes account, date and amount from the statement line.
 */
export function recordStatementLine(spaceId, transactionId, data) {
  const id = Number(transactionId)
  if (!Number.isSafeInteger(id) || id < 1) throw new Error(invalidRequestMessage())
  return financeApi('librefinance_banking', spaceId, '/transactions/' + id + '/record', 'POST', data)
}

/** Said when the lines of both statements of an own-account transfer were reviewed at once. */
export function bothSidesReviewed() {
  return t('librefinance', 'Transfer reviewed in both accounts.')
}

/** Closed mapping of recording failures to localized messages; bodies are never echoed. */
export function statementRecordError(error) {
  const known = {
    bank_transaction_matched: t('librefinance', 'This statement line was already reviewed. Refresh the list.'),
    transfer_already_recorded: t('librefinance', 'The statement of another account of yours already recorded a transfer of this amount with this account. If this is the same money, do not record it again: go back and choose that entry.'),
    fiscal_period_closed: t('librefinance', 'The accounting period of this date is closed. Reopen it to record this movement.'),
    invoice_tax_allocation_required: t('librefinance', 'This invoice has taxes or withholdings, so it cannot be paid automatically here. Record the money as income or expense and link the entry to the invoice.'),
    invoice_overpayment: t('librefinance', 'The amount is greater than what is open in this bill.'),
    amount_exceeds_balance: t('librefinance', 'The amount is greater than what is open in this bill.'),
    category_not_found: t('librefinance', 'Choose a category without subcategories.'),
    category_not_leaf: t('librefinance', 'Choose a category without subcategories.'),
    invalid_payment_counterpart: t('librefinance', 'Choose a classification that fits this movement.'),
    account_reference_busy: t('librefinance', 'Someone else is recording at the same time. Try again.'),
  }
  const status = Number(error?.response?.status)
  const code = error?.response?.data?.error
  return [404, 409, 422].includes(status) && Object.hasOwn(known, code) ? known[code] : financeError(error)
}

/** Closed mapping of failures when classifying a posted movement; bodies are never echoed. */
export function movementCategoryError(error) {
  const known = {
    category_not_found: t('librefinance', 'Choose a category without subcategories.'),
    category_not_leaf: t('librefinance', 'Choose a category without subcategories.'),
    category_account_mismatch: t('librefinance', 'This category uses another ledger account than the one this movement was recorded in. Choose another category.'),
    category_account_unresolved: t('librefinance', 'This category has no ledger account. Set one in Categories first.'),
  }
  const status = Number(error?.response?.status)
  const code = error?.response?.data?.error
  return [404, 422].includes(status) && Object.hasOwn(known, code) ? known[code] : financeError(error)
}

/** Closed mapping of release failures to localized messages; bodies are never echoed. */
export function bankMatchReleaseError(error) {
  const status = Number(error?.response?.status)
  const code = error?.response?.data?.error
  if (status === 409 && code === 'not_matched') {
    return t('librefinance', 'This movement is no longer reconciled. Refresh the list.')
  }
  if (status === 409 && code === 'fiscal_period_closed') {
    return t('librefinance', 'The fiscal period is closed. The match cannot be released.')
  }
  if (status === 409 && code === 'journal_claim_owner_mismatch') {
    return t('librefinance', 'The journal entry link belongs to another module and cannot be released here.')
  }
  if (status === 422 && code === 'invalid_release_reason') {
    return t('librefinance', 'Enter a reason of up to 500 characters.')
  }
  return financeError(error)
}
