/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { t } from '@nextcloud/l10n'
import { buildInvoiceLinePayload, recurringInvoiceError } from './services/api.js'

export const contractModule = 'librefinance_invoicing'

export const kindOptions = () => [
  { value: 'customer', label: t('librefinance', 'Customer contract') },
  { value: 'supplier', label: t('librefinance', 'Supplier contract') },
]
export const renewalOptions = () => [
  { value: 'none', label: t('librefinance', 'Does not renew') },
  { value: 'manual', label: t('librefinance', 'Renews by agreement') },
  { value: 'automatic', label: t('librefinance', 'Renews by itself, as the contract says') },
]

export function statusLabel(status) {
  return {
    draft: t('librefinance', 'Draft'), active: t('librefinance', 'In force'),
    suspended: t('librefinance', 'Suspended'), ended: t('librefinance', 'Ended'),
  }[status] || status
}

export function actionLabel(action) {
  return {
    created: t('librefinance', 'Registered'), edited: t('librefinance', 'Edited'),
    activated: t('librefinance', 'Entered into force'), amended: t('librefinance', 'Amended'),
    suspended: t('librefinance', 'Suspended'), resumed: t('librefinance', 'Resumed'),
    ended: t('librefinance', 'Ended'),
  }[action] || action
}

/** What the list says beside the status: the closest thing that needs a person, or ''. */
export function attentionLabel(contract) {
  if (contract.expired) return t('librefinance', 'Past its end date')
  if (contract.needsAttention) return t('librefinance', 'Notice period')
  return ''
}

/** A percentage typed with a comma or a point, as the server takes it; '' when it is not one. */
export function percentInput(value) {
  const text = String(value ?? '').trim().replace(',', '.').replace(/^\+/, '')
  return /^-?\d{1,4}(\.\d{1,4})?$/.test(text) && Number(text) !== 0 ? text : ''
}

const blankLine = () => ({ description: '', quantity: 1, price: '', taxRuleId: 0 })

/** Stored line back to an editable one. */
export function lineForm(line, amountInput) {
  const components = Array.isArray(line.taxRuleIds) || line.discountMinor !== undefined
  return {
    description: line.description, quantity: line.quantity, price: amountInput(Number(line.unitPriceMinor)),
    taxRuleId: Number(line.taxRuleId) || 0, components, taxRuleIds: line.taxRuleIds || [],
    discount: components ? amountInput(Number(line.discountMinor) || 0) : '', persisted: null,
  }
}

export function contractForm(contract, { today, amountInput, country = '' }) {
  const terms = contract?.terms
  return {
    kind: contract?.kind || 'customer', number: contract?.number || '', contactId: contract?.contactId || 0,
    title: contract?.title || '', startsOn: contract?.startsOn || today, endsOn: contract?.endsOn || '',
    responsible: contract?.responsible || '', notes: contract?.notes || '',
    renewal: contract?.renewal || 'none', noticeDays: contract?.noticeDays ?? 30,
    billed: contract ? Boolean(terms) : true, firstIssueOn: terms?.firstIssueOn || today,
    frequency: terms?.frequency || 'monthly', interval: terms?.interval || 1, endOfMonth: terms?.endOfMonth || 'clamp',
    dueDays: terms?.dueDays ?? 10, leadDays: terms?.leadDays ?? 0, autoIssue: Boolean(terms?.autoIssue),
    country: terms?.country || country, region: terms?.region || '',
    lines: terms ? terms.lines.map(line => lineForm(line, amountInput)) : [blankLine()],
  }
}

export function contractPayload(form, { parsePrice, parseDiscount = parsePrice }) {
  return {
    kind: form.kind, number: form.number.trim(), contactId: Number(form.contactId), title: form.title.trim(),
    startsOn: form.startsOn, endsOn: form.endsOn || null, notes: form.notes.trim() || null,
    responsible: form.responsible.trim() || null, renewal: form.renewal, noticeDays: Number(form.noticeDays) || 0,
    terms: form.billed ? {
      country: form.country.trim(), region: form.region.trim() || null,
      lines: form.lines.map(line => buildInvoiceLinePayload(line, { parsePrice, parseDiscount })),
      firstIssueOn: form.firstIssueOn, frequency: form.frequency, interval: Number(form.interval),
      endOfMonth: form.endOfMonth, dueDays: Number(form.dueDays) || 0, leadDays: Number(form.leadDays) || 0,
      autoIssue: Boolean(form.autoIssue),
    } : null,
  }
}

/** Fields the approver reviewed, in the order the server compares them. */
export function approval(rows) {
  return { approvedIssueOn: rows.map(row => row.issueOn), approvedTotalsMinor: rows.map(row => row.totalMinor) }
}

/** Closed vocabulary of contract codes; the response body is never echoed. */
export function contractError(error) {
  switch (error?.response?.data?.error) {
  case 'contract_number_conflict':
    return t('librefinance', 'Another contract of this type already uses this number.')
  case 'concurrent_change':
  case 'contract_status_conflict':
    return t('librefinance', 'This contract changed meanwhile. Close it and open it again.')
  case 'contract_terms_locked':
    return t('librefinance', 'Parties, dates and amounts of a contract in force only change by an amendment.')
  case 'contract_not_found':
    return t('librefinance', 'This contract no longer exists.')
  case 'invalid_contract_period':
    return t('librefinance', 'Check the dates: the end and the first billing date must be inside the contract.')
  case 'invalid_contract_percent':
    return t('librefinance', 'Enter a percentage above -100 and up to 1000, with up to four decimal places.')
  case 'contract_reason_required':
    return t('librefinance', 'Say why, in up to 500 characters.')
  case 'contract_unchanged':
    return t('librefinance', 'Nothing changed. Enter a percentage, new items, a payment term or an end date.')
  case 'contract_change_too_far':
    return t('librefinance', 'This date is too far ahead. Record the amendment closer to it.')
  case 'contract_recurrence_mismatch':
    return t('librefinance', 'This recurrence is of another party or already belongs to a contract.')
  case 'contract_recurrence_period':
    return t('librefinance', 'The dates of this recurrence do not fit the dates of the contract.')
  case 'recurrence_start_in_past':
  case 'auto_issue_past_start':
    return t('librefinance', 'The first billing date has passed. Choose the next date to bill.')
  case 'invalid_contract':
    return t('librefinance', 'Check the number, the title and the other details of the contract.')
  default:
    return recurringInvoiceError(error)
  }
}
