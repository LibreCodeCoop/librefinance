// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { t } from '@nextcloud/l10n'

import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

const invalidRequestMessage = () => t('librefinance', 'Invalid financial request')

// The native shell owns this selection for the lifetime of its mount.
let readSelection

export function bindFinanceSelection(reader) {
  readSelection = reader
  return () => {
    if (readSelection === reader) readSelection = undefined
  }
}

export async function requestFinancialWorkspace(spaceId, url, method, data) {
  const reader = readSelection
  const selection = reader?.()
  if (!selection?.context || selection.spaceId !== Number(spaceId)) {
    throw new Error(invalidRequestMessage())
  }
  const response = await axios({
    url, method, data,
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
])

/**
 * Scope requests to a trusted installed app and one authorized finance space.
 * Never use a URL from a source document or imported record.
 */
export async function financeApi(app, spaceId, route, method = 'GET', data) {
  if (!accepted.has(app)
    || !Number.isSafeInteger(Number(spaceId)) || Number(spaceId) < 1
    // URLSearchParams encodes query spaces as '+'. Never allow it in a path.
    || !/^\/[a-zA-Z0-9/_=&%.-]*(?:\?[a-zA-Z0-9/_?=&%+.-]*)?$/.test(route)
    || route.includes('..')) {
    throw new Error(invalidRequestMessage())
  }
  const owner = internalDomains.has(app) ? 'librefinance' : app
  const base = '/apps/' + owner + '/api/spaces/' + Number(spaceId) + route
  return requestFinancialWorkspace(spaceId, generateUrl(base), method, data)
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

/** Read the bounded metadata and status of one evidence reference (never content). */
export function readEvidence(spaceId, evidenceId) {
  return requestFinancialWorkspace(spaceId, evidenceBase(spaceId) + '/' + encodeURIComponent(evidenceId), 'GET')
}

/** Revoke an evidence reference; it stays recorded as unavailable. */
export function revokeEvidence(spaceId, evidenceId) {
  return requestFinancialWorkspace(spaceId, evidenceBase(spaceId) + '/' + encodeURIComponent(evidenceId) + '/revoke', 'POST')
}

/** Closed vocabulary of evidence error codes; the server body is never echoed. */
export function evidenceErrorCode(error) {
  const code = error?.response?.data?.error
  return ['evidence_stale_revision', 'evidence_stale_workspace', 'evidence_ambiguous_selection',
    'file_not_found', 'evidence_unavailable', 'evidence_too_large', 'permission_denied',
    'invalid_evidence_reference'].includes(code) ? code : ''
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
  // Closed vocabulary of fixed server codes that identify the failed action.
  // Membership is an exact match, so a body that merely contains one of them
  // (or any identifier) never reaches the screen.
  // These two fixed codes were always shown as-is by the contact profile
  // journey (tests/e2e/contact-profile.spec.mjs asserts them). Only the exact
  // matched constant is returned, never the response body or an identifier.
  if (code === 'permission_denied' || code === 'contact_not_found') {
    return code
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
