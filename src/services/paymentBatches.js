// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
// Payment batches: requests and pure helpers of the "Payments" screen.
// The server validates and authorizes everything; these helpers only shape
// what the person typed and translate the server's closed error codes.

import { t } from '@nextcloud/l10n'
import { financeApi, financeError } from './api.js'

const bank = 'librefinance_banking'
const batchPath = id => '/payment-batches/' + Number(id)

export const MAX_BATCH_ITEMS = 1000
export const BANK_TIMEZONE = 'America/Sao_Paulo'
export const PIX_KEY_TYPES = Object.freeze(['cpf', 'cnpj', 'email', 'phone', 'evp'])
export const ACCOUNT_TYPES = Object.freeze(['checking', 'savings', 'payment', 'salary'])
const FINAL_ITEM = new Set(['paid', 'failed', 'cancelled'])

export function listPaymentBatches(spaceId, { status = '', afterId = 0 } = {}) {
  const query = new URLSearchParams()
  if (status) query.set('status', status)
  if (afterId) query.set('afterId', String(Number(afterId)))
  const text = query.toString()
  return financeApi(bank, spaceId, '/payment-batches' + (text ? '?' + text : ''))
}
export function showPaymentBatch(spaceId, batchId) {
  return financeApi(bank, spaceId, batchPath(batchId))
}
export function createPaymentBatch(spaceId, { connectionId, description, scheduledAt, items, bankScheduling = false }) {
  return financeApi(bank, spaceId, '/payment-batches', 'POST',
    { connectionId: Number(connectionId), description, scheduledAt: Number(scheduledAt), items, bankScheduling })
}
export function updatePaymentBatch(spaceId, batchId, { expectedVersion, description, scheduledAt, items, bankScheduling = false }) {
  return financeApi(bank, spaceId, batchPath(batchId), 'PUT',
    { expectedVersion: Number(expectedVersion), description, scheduledAt: Number(scheduledAt), items, bankScheduling })
}
/** submit, return-to-draft, cancel: guarded by the version last read. */
export function changePaymentBatch(spaceId, batchId, action, expectedVersion) {
  if (!['submit', 'return-to-draft', 'cancel'].includes(action)) throw new Error('invalid_action')
  return financeApi(bank, spaceId, batchPath(batchId) + '/' + action, 'POST', { expectedVersion: Number(expectedVersion) })
}
/** The approval covers exactly the content the approver saw (its hash). */
export function approvePaymentBatch(spaceId, batchId, contentHash) {
  return financeApi(bank, spaceId, batchPath(batchId) + '/approve', 'POST', { contentHash })
}
export function refreshPaymentBatch(spaceId, batchId) {
  return financeApi(bank, spaceId, batchPath(batchId) + '/refresh', 'POST', {})
}
export function listPaymentApprovalRules(spaceId) {
  return financeApi(bank, spaceId, '/payment-approval-rules')
}
export function savePaymentApprovalRule(spaceId, rule) {
  return financeApi(bank, spaceId, '/payment-approval-rules', 'PUT', {
    connectionId: Number(rule.connectionId) || 0,
    requiredApprovals: Number(rule.requiredApprovals),
    twoApprovalsFromCents: rule.twoApprovalsFromCents ? Number(rule.twoApprovalsFromCents) : null,
    preparerMayApprove: Boolean(rule.preparerMayApprove),
    exemptUserIds: [...new Set(rule.exemptUserIds || [])],
  })
}
export function deletePaymentApprovalRule(spaceId, connectionId) {
  return financeApi(bank, spaceId, '/payment-approval-rules/' + Number(connectionId), 'DELETE')
}

/** Canonical Pix key as the DICT stores it (digits for CPF/CNPJ, lowercase e-mail and EVP, +55 phone). */
export function normalizePixKey(type, raw) {
  const value = String(raw ?? '').trim()
  if (type === 'cpf' || type === 'cnpj') return value.replace(/\D/g, '')
  if (type === 'email' || type === 'evp') return value.toLowerCase()
  if (type === 'phone') {
    const digits = value.replace(/\D/g, '')
    if (digits === '') return ''
    return '+' + (digits.length <= 11 ? '55' + digits : digits)
  }
  return value
}

/** Request destination from the form fields of one item; empty fields are left out. */
export function buildDestination(form) {
  if (form.method === 'pix_key') {
    return { method: 'pix_key', keyType: form.keyType, key: normalizePixKey(form.keyType, form.key) }
  }
  const destination = { method: form.method }
  for (const field of ['ispb', 'bankCode', 'branch', 'account', 'accountDigit', 'accountType', 'holderName', 'holderTaxId']) {
    let value = String(form[field] ?? '').trim()
    if (field === 'holderTaxId') value = value.replace(/\D/g, '')
    if (value !== '') destination[field] = value
  }
  return destination
}

/** Request item. A payable item without an amount pays what is still open. */
export function buildItem(row, counterAccountId) {
  const item = { destination: buildDestination(row.destination) }
  const description = String(row.description ?? '').trim()
  if (description) item.description = description
  const taxId = String(row.payeeTaxId ?? '').replace(/\D/g, '')
  if (taxId) item.payeeTaxId = taxId
  if (row.contactId) item.contactId = Number(row.contactId)
  if (row.amountCents) item.amountCents = Number(row.amountCents)
  if (row.obligationId) item.obligationId = Number(row.obligationId)
  if (row.invoiceId) item.invoiceId = Number(row.invoiceId)
  if ((row.obligationId || row.invoiceId) && counterAccountId) item.counterAccountId = Number(counterAccountId)
  return item
}

/** Form fields back from a stored item (for editing a draft). */
export function destinationForm(destination = {}) {
  return {
    method: destination.method || 'pix_key', keyType: destination.keyType || 'cpf', key: destination.key || '',
    ispb: destination.ispb || '', bankCode: destination.bankCode || '', branch: destination.branch || '',
    account: destination.account || '', accountDigit: destination.accountDigit || '',
    accountType: destination.accountType || 'checking', holderName: destination.holderName || '',
    holderTaxId: destination.holderTaxId || '',
  }
}

/** Unix seconds of a local date and time typed in the bank's timezone (Brasília, UTC-3, no DST since 2019). */
export function scheduleSeconds(date, time) {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(date || '') || !/^\d{2}:\d{2}$/.test(time || '')) return 0
  const ms = Date.parse(date + 'T' + time + ':00-03:00')
  return Number.isFinite(ms) ? Math.floor(ms / 1000) : 0
}
/** Date (YYYY-MM-DD) and time (HH:MM) in Brasília of Unix seconds. */
export function scheduleParts(seconds) {
  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone: BANK_TIMEZONE, year: 'numeric', month: '2-digit', day: '2-digit',
    hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
  }).formatToParts(new Date(Number(seconds) * 1000))
  const part = type => parts.find(p => p.type === type)?.value || ''
  return { date: part('year') + '-' + part('month') + '-' + part('day'), time: part('hour') + ':' + part('minute') }
}

export function isFinalItem(status) {
  return FINAL_ITEM.has(status)
}
export function itemCounts(items = []) {
  const counts = { paid: 0, failed: 0, cancelled: 0, open: 0 }
  for (const item of items) {
    if (FINAL_ITEM.has(item.status)) counts[item.status]++
    else counts.open++
  }
  return counts
}

export function batchStatusLabel(status) {
  switch (status) {
  case 'draft': return t('librefinance', 'Draft')
  case 'pending_approval': return t('librefinance', 'Awaiting approval')
  case 'approved': return t('librefinance', 'Approved, waiting for the date')
  case 'executing': return t('librefinance', 'Paying')
  case 'completed': return t('librefinance', 'Paid')
  case 'completed_with_failures': return t('librefinance', 'Finished with failures')
  case 'cancelled': return t('librefinance', 'Cancelled')
  default: return status
  }
}
export function itemStatusLabel(status) {
  switch (status) {
  case 'pending': return t('librefinance', 'Not sent')
  case 'sent':
  case 'processing': return t('librefinance', 'Processing at the bank')
  case 'awaiting_bank_signature': return t('librefinance', 'Awaiting signature at the bank')
  case 'unknown': return t('librefinance', 'Checking with the bank')
  case 'paid': return t('librefinance', 'Paid')
  case 'failed': return t('librefinance', 'Not paid')
  case 'cancelled': return t('librefinance', 'Cancelled')
  default: return status
  }
}
export function methodLabel(method) {
  switch (method) {
  case 'pix_key': return t('librefinance', 'Pix key')
  case 'pix_account': return t('librefinance', 'Pix to bank account')
  case 'ted': return t('librefinance', 'Bank transfer (TED)')
  case 'internal': return t('librefinance', 'Transfer within the same bank')
  default: return method
  }
}

/** Message for a closed payment code (item failure, batch error or request error); empty when unknown. */
export function paymentCodeMessage(code) {
  switch (code) {
  case 'pix_key_not_found': return t('librefinance', 'The Pix key does not exist.')
  case 'payment_payee_mismatch': return t('librefinance', 'The Pix key belongs to another CPF/CNPJ.')
  case 'payment_rejected': return t('librefinance', 'The bank refused the payment.')
  case 'payment_cancelled': return t('librefinance', 'The payment was cancelled.')
  case 'payment_rate_limited': return t('librefinance', 'The bank asked to slow down. Sending continues shortly.')
  case 'payment_access_rejected': return t('librefinance', 'The bank refused the access of this connection. Check the bank credentials.')
  case 'payment_provider_unavailable': return t('librefinance', 'The bank is unavailable. Try again in a moment.')
  case 'payment_unknown':
  case 'payment_unconfirmed': return t('librefinance', 'The bank did not confirm the payment yet. It is checked again before any new attempt.')
  case 'payment_capability_unsupported':
  case 'payments_unsupported': return t('librefinance', 'This bank connection cannot make this kind of payment.')
  case 'sync_connection_inactive': return t('librefinance', 'The bank connection is paused or revoked.')
  case 'payment_batch_changed': return t('librefinance', 'The batch changed after it was approved and must be approved again.')
  case 'payment_approval_insufficient': return t('librefinance', 'The approvals no longer meet the approval rule. Approve the batch again.')
  case 'payment_preparer_cannot_approve': return t('librefinance', 'Whoever prepared the batch cannot approve it.')
  case 'payment_already_approved': return t('librefinance', 'You already approved this batch.')
  case 'payment_batch_state_conflict':
  case 'payment_batch_version_conflict': return t('librefinance', 'The batch was changed by someone else. Reload it and try again.')
  case 'payment_batch_busy': return t('librefinance', 'The batch is being processed right now. Try again in a moment.')
  case 'payment_batch_empty': return t('librefinance', 'Add at least one payment.')
  case 'payment_batch_too_large': return t('librefinance', 'A batch has at most 1000 payments.')
  case 'payment_batch_description_invalid':
  case 'payment_description_invalid': return t('librefinance', 'Enter a description of up to 140 characters.')
  case 'payment_batch_schedule_invalid': return t('librefinance', 'Choose a date and time within the next 400 days.')
  case 'payment_amount_exceeds_payable': return t('librefinance', 'The amount is more than what is still open.')
  case 'payment_amount_invalid': return t('librefinance', 'Enter an amount greater than zero.')
  case 'payment_counter_account_required': return t('librefinance', 'Choose the expense account for the payables.')
  case 'payment_account_not_found': return t('librefinance', 'The chosen account is unavailable.')
  case 'payment_payee_tax_id_invalid': return t('librefinance', 'Check the payee CPF/CNPJ.')
  case 'invalid_pix_key': return t('librefinance', 'Check the Pix key.')
  case 'invalid_payment_destination': return t('librefinance', 'Check the bank details of the payee.')
  case 'payable_in_other_batch': return t('librefinance', 'This payable is already in another payment batch.')
  case 'payable_not_open':
  case 'payable_not_found': return t('librefinance', 'This payable is no longer open.')
  case 'payable_duplicated': return t('librefinance', 'The same payable appears twice in the batch.')
  case 'payment_currency_mismatch': return t('librefinance', 'The payable currency differs from the bank account currency.')
  case 'payment_rule_exempt_not_member': return t('librefinance', 'Only members of the workspace can be exempt.')
  case 'payment_rule_invalid': return t('librefinance', 'Check the approval rule.')
  case 'contact_not_found': return t('librefinance', 'The contact is unavailable.')
  default: return ''
  }
}

/** Error of a payment request: a known payment code first, then the general finance messages. */
export function paymentError(error) {
  const status = Number(error?.response?.status)
  const code = error?.response?.data?.error
  if ([403, 409, 422, 503].includes(status) && typeof code === 'string') {
    const message = paymentCodeMessage(code)
    if (message) return message
  }
  return financeError(error)
}
