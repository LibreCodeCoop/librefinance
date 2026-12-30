// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
// Customer PDF of sales invoices and the defaults printed on it.
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { financeApi, financeError } from './services/api.js'

const app = 'librefinance_invoicing'

/** Languages are named in themselves, so whoever reads one finds it. */
export const DOCUMENT_LANGUAGES = Object.freeze([
  { value: 'pt_BR', label: 'Português (Brasil)' },
  { value: 'en', label: 'English' },
])

function invoicePath(invoiceId) {
  const id = Number(invoiceId)
  if (!Number.isSafeInteger(id) || id < 1) throw new Error(t('librefinance', 'Invalid financial request'))
  return '/invoices/' + id
}

export function listInvoicePdfs(spaceId, invoiceId) {
  return financeApi(app, spaceId, invoicePath(invoiceId) + '/pdfs')
}

/** Without a language the customer's or the workspace's one is used. */
export function createInvoicePdf(spaceId, invoiceId, language) {
  return financeApi(app, spaceId, invoicePath(invoiceId) + '/pdfs', 'POST', language ? { language } : {})
}

export function saveInvoicePdf(spaceId, invoiceId, version) {
  return financeApi(app, spaceId, invoicePath(invoiceId) + '/pdfs/' + Number(version) + '/file', 'POST', {})
}

/** Address of a stored version, or of the marked preview of a draft. */
export function invoicePdfUrl(spaceId, invoiceId, { version = 0, language = '' } = {}) {
  const base = '/apps/librefinance/api/spaces/' + Number(spaceId) + invoicePath(invoiceId)
  return generateUrl(version ? base + '/pdfs/' + Number(version)
    : base + '/pdf-preview' + (language ? '?language=' + encodeURIComponent(language) : ''))
}

export function saveContactLanguage(spaceId, contactId, language) {
  return financeApi('librefinance', spaceId, '/contacts/' + Number(contactId) + '/document-language', 'PUT',
    { language: language || null })
}

export function readDocumentSettings(spaceId) {
  return financeApi(app, spaceId, '/document-settings')
}

export function saveDocumentSettings(spaceId, settings) {
  return financeApi(app, spaceId, '/document-settings', 'PUT', documentSettingsPayload(settings))
}

/** Only the known fields; an empty text is no text. */
export function documentSettingsPayload(settings) {
  const text = value => String(value ?? '').trim() || null
  const bank = {}
  for (const field of ['holder', 'bank', 'iban', 'account', 'swift', 'details']) bank[field] = text(settings.bank?.[field])
  return { language: settings.language, companyId: Number(settings.companyId) || null, bank,
    notes: text(settings.notes), footer: text(settings.footer) }
}

export function invoicePdfError(error) {
  const known = {
    invoice_pdf_issuer_required: t('librefinance', 'Choose the company that issues your documents in Files and receipt numbers, or register it in Organization details.'),
    invoice_pdf_unavailable: t('librefinance', 'The file of this version is not available. Make a new version.'),
    invoice_pdf_limit: t('librefinance', 'This invoice reached the limit of PDF versions.'),
    pdf_unavailable: t('librefinance', 'The server cannot make PDFs now. Ask the administrator.'),
    pdf_too_large: t('librefinance', 'This invoice is too long for a PDF.'),
    file_root_not_configured: t('librefinance', 'Choose the folder of sales invoice PDFs in Files and receipt numbers.'),
    file_root_unavailable: t('librefinance', 'You cannot save files in the configured folder.'),
    invalid_document_iban: t('librefinance', 'The IBAN is not valid. Check every character.'),
    invalid_document_swift: t('librefinance', 'The SWIFT/BIC code has 8 or 11 characters.'),
    invalid_document_text: t('librefinance', 'A text is too long or has characters that cannot be printed.'),
    invoice_concurrent_change: t('librefinance', 'This document changed meanwhile. Review the latest details and try again.'),
  }
  const code = error?.response?.data?.error
  return Object.hasOwn(known, code ?? '') ? known[code] : financeError(error)
}
