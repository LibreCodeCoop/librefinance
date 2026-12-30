// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
// E-mail of sales invoices and payment reminders.
import { t } from '@nextcloud/l10n'
import { financeApi } from './services/api.js'
import { invoicePath } from './customerDocuments.js'
import { invoicePdfError } from './invoicePdfs.js'

const app = 'librefinance_invoicing'

export const listInvoiceMails = (spaceId, invoiceId) => financeApi(app, spaceId, invoicePath(invoiceId) + '/mails')
export const previewInvoiceMail = (spaceId, invoiceId, kind, language = '') => financeApi(app, spaceId,
  invoicePath(invoiceId) + '/mail-preview?' + new URLSearchParams({ kind, ...(language ? { language } : {}) }))
export const sendInvoiceMail = (spaceId, invoiceId, requestKey, language) => financeApi(app, spaceId,
  invoicePath(invoiceId) + '/mails', 'POST', { requestKey, language })
export const holdInvoiceReminders = (spaceId, invoiceId, reason) => financeApi(app, spaceId,
  invoicePath(invoiceId) + '/reminder-hold', 'PUT', { reason })
export const pauseContactReminders = (spaceId, contactId, paused) => financeApi(app, spaceId,
  '/contacts/' + Number(contactId) + '/reminders', 'PUT', { paused })
export const readMailSettings = spaceId => financeApi(app, spaceId, '/mail-settings')
export const saveMailSettings = (spaceId, settings) => financeApi(app, spaceId, '/mail-settings', 'PUT', settings)
export const approveReminders = (spaceId, enabled, expectedVersion) => financeApi(app, spaceId, '/mail-settings/reminders', 'PUT',
  { enabled, expectedVersion })

export function mailKindLabel(kind) {
  return { invoice: t('librefinance', 'Invoice'), before: t('librefinance', 'Reminder before the due date'),
    after: t('librefinance', 'Reminder after the due date'), statement: t('librefinance', 'Statement of account') }[kind] ?? kind
}

/** Accepted by the server is all that is known: never "delivered" or "read". */
export function mailStatusLabel(status) {
  return { sent: t('librefinance', 'Handed to the e-mail server'), failed: t('librefinance', 'Not sent'),
    skipped: t('librefinance', 'Not sent on purpose'), sending: t('librefinance', 'Unknown whether it was sent') }[status] ?? status
}

function reasons() {
  return {
    mail_no_address: t('librefinance', 'This customer has no registered e-mail.'),
    mail_invalid_address: t('librefinance', 'The registered e-mail of this customer is not valid.'),
    mail_not_accepted: t('librefinance', 'The e-mail server did not accept the message.'),
    mail_failed: t('librefinance', 'The message could not be prepared.'),
    mail_limit: t('librefinance', 'This customer already received many messages today.'),
    contact_limit: t('librefinance', 'The limit of reminders for this customer was reached.'),
    contact_paused: t('librefinance', 'Reminders to this customer are paused.'),
    invoice_paused: t('librefinance', 'The reminders of this invoice are paused.'),
    invoice_disputed: t('librefinance', 'The customer disputes this invoice.'),
    invoice_paid: t('librefinance', 'The invoice is paid.'),
    invoice_cancelled: t('librefinance', 'The invoice is cancelled.'),
    invoice_not_issued: t('librefinance', 'Confirm the sale before sending it.'),
    reminders_stopped: t('librefinance', 'Automatic reminders are off.'),
    mail_settings_changed: t('librefinance', 'Somebody else changed these settings. Reload the page and review them.'),
    invalid_mail_template: t('librefinance', 'A message is too long or uses a field that does not exist.'),
    invalid_reminder_days: t('librefinance', 'Use at most five days: 0 to 60 before and 1 to 180 after the due date.'),
    reminder_days_required: t('librefinance', 'Set at least one reminder day first.'),
  }
}

export function mailReason(code) {
  return reasons()[code] ?? t('librefinance', 'The message could not be sent.')
}

export function mailError(error) {
  const code = error?.response?.data?.error
  return Object.hasOwn(reasons(), code ?? '') ? mailReason(code) : invoicePdfError(error)
}
