// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
// Documents for customers: what needs no server and no Nextcloud globals.

/** Languages are named in themselves, so whoever reads one finds it. */
export const DOCUMENT_LANGUAGES = Object.freeze([
  { value: 'pt_BR', label: 'Português (Brasil)' },
  { value: 'en', label: 'English' },
])

export function invoicePath(invoiceId) {
  const id = Number(invoiceId)
  if (!Number.isSafeInteger(id) || id < 1) throw new RangeError('Invalid invoice')
  return '/invoices/' + id
}

/** A stored version, or the marked preview of a draft. */
export function invoicePdfPath(spaceId, invoiceId, { version = 0, language = '' } = {}) {
  const base = '/apps/librefinance/api/spaces/' + Number(spaceId) + invoicePath(invoiceId)
  return version ? base + '/pdfs/' + Number(version)
    : base + '/pdf-preview' + (language ? '?language=' + encodeURIComponent(language) : '')
}

/** Only the known fields; an empty text is no text. */
export function documentSettingsPayload(settings) {
  const text = value => String(value ?? '').trim() || null
  const bank = {}
  for (const field of ['holder', 'bank', 'iban', 'account', 'swift', 'details']) bank[field] = text(settings.bank?.[field])
  return { language: settings.language, companyId: Number(settings.companyId) || null, bank,
    notes: text(settings.notes), footer: text(settings.footer) }
}

/** "3, 1" as whole days, or null when something else was typed. */
export function reminderDays(text) {
  const parts = String(text ?? '').split(',').map(part => part.trim()).filter(Boolean)
  return parts.every(part => /^\d{1,3}$/.test(part)) ? parts.map(Number) : null
}
