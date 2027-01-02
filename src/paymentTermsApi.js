// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
// Payment terms of a workspace and of one document.
import { t } from '@nextcloud/l10n'
import { financeApi, financeError } from './services/api.js'

const app = 'librefinance_invoicing'
const document = invoiceId => '/invoices/' + Number(invoiceId)

export const readPaymentTerms = spaceId => financeApi(app, spaceId, '/payment-terms')
export const savePaymentTerm = (spaceId, form, definition) => financeApi(app, spaceId, '/payment-terms' + (form.id ? '/' + Number(form.id) : ''),
  form.id ? 'PUT' : 'POST', { name: form.name, definition, ...(form.id ? { active: form.active, expectedVersion: form.version } : {}) })
export const saveHolidays = (spaceId, holidays) => financeApi(app, spaceId, '/holidays', 'PUT', { holidays })
export const readInvoiceTerms = (spaceId, invoiceId, on) => financeApi(app, spaceId, document(invoiceId) + '/terms' + (on ? '?on=' + on : ''))
export const applyPaymentTerm = (spaceId, invoiceId, termId, expectedVersion) => financeApi(app, spaceId, document(invoiceId) + '/terms', 'PUT',
  { termId: termId || null, expectedVersion })
export const decideLateCharges = (spaceId, invoiceId, decision) => financeApi(app, spaceId, document(invoiceId) + '/late-charges', 'POST', decision)

export function paymentTermError(error) {
  const known = {
    payment_term_name_conflict: t('librefinance', 'Another payment term already has this name.'),
    payment_term_changed: t('librefinance', 'This payment term changed meanwhile. Reload and try again.'),
    payment_term_limit: t('librefinance', 'This workspace reached the limit of payment terms.'),
    payment_term_not_found: t('librefinance', 'This payment term is not available. Choose another one.'),
    invalid_payment_term_name: t('librefinance', 'Give the payment term a name.'),
    invalid_holidays: t('librefinance', 'Review the holidays: each date can appear only once.'),
    invoice_not_draft: t('librefinance', 'Only a draft can receive payment terms.'),
    invoice_concurrent_change: t('librefinance', 'This document changed meanwhile. Review the latest details and try again.'),
    late_charge_changed: t('librefinance', 'The amount changed meanwhile. Review it and try again.'),
    late_charge_nothing_due: t('librefinance', 'There is no late charge to decide.'),
    late_charge_future: t('librefinance', 'Choose today or an earlier day.'),
    reason_required: t('librefinance', 'Write why the late charges are waived.'),
  }
  const code = error?.response?.data?.error
  return Object.hasOwn(known, code ?? '') ? known[code] : financeError(error)
}
