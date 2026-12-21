// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Form helpers of a contact's payment destinations (Pix key or bank account).
 * The server validates and normalizes everything; these only shape the form.
 */

/** COMPE code to ISPB of common banks, to fill the ISPB for the user. Editable. */
export const KNOWN_BANKS = Object.freeze({
  '001': '00000000', // Banco do Brasil
  '033': '90400888', // Santander
  '077': '00416968', // Inter
  '104': '00360305', // Caixa
  '237': '60746948', // Bradesco
  '260': '18236120', // Nubank
  '336': '31872495', // C6
  '341': '60701190', // Itaú
  '748': '01181521', // Sicredi
  '756': '02038232', // Sicoob
})

export function emptyDestinationDraft(contactName = '', contactTaxId = '') {
  return {
    id: 0, method: 'pix_key', keyType: 'cpf', pixKey: '',
    bankCode: '', ispb: '', branch: '', account: '', accountDigit: '', accountType: 'checking',
    holderName: contactName || '', holderTaxId: contactTaxId || '', preferred: false,
  }
}

/** Draft from a listed destination; masked (null) values stay empty and must be typed again. */
export function destinationDraft(destination) {
  return {
    id: destination.id, method: destination.method,
    keyType: destination.keyType || 'cpf', pixKey: destination.pixKey || '',
    bankCode: destination.bankCode || '', ispb: destination.ispb || '', branch: destination.branch || '',
    account: destination.account || '', accountDigit: destination.accountDigit || '',
    accountType: destination.accountType || 'checking', holderName: destination.holderName || '',
    holderTaxId: destination.holderTaxId || '', preferred: Boolean(destination.preferred),
  }
}

const text = value => {
  const trimmed = String(value ?? '').trim()
  return trimmed === '' ? null : trimmed
}

/** Request body: only the fields of the chosen method, blanks as null. */
export function destinationPayload(draft) {
  if (draft.method === 'pix_key') {
    return { method: 'pix_key', keyType: draft.keyType, pixKey: text(draft.pixKey) }
  }
  const bankCode = text(draft.bankCode)
  return {
    method: draft.method,
    bankCode,
    ispb: text(draft.ispb) ?? (bankCode ? KNOWN_BANKS[bankCode] ?? null : null),
    branch: text(draft.branch), account: text(draft.account), accountDigit: text(draft.accountDigit),
    accountType: draft.accountType, holderName: text(draft.holderName), holderTaxId: text(draft.holderTaxId),
  }
}

/** Longest reason the finance team may give when it rejects payment details sent through the portal. */
export const REJECTION_REASON_MAX = 255

/** A rejection reason as the server stores it (blanks collapsed); null when empty or too long. */
export function rejectionReason(value) {
  const reason = String(value ?? '').replace(/\s+/gu, ' ').trim()
  return reason === '' || reason.length > REJECTION_REASON_MAX ? null : reason
}

/**
 * What the portal widget shows about a member's payment details: the preferred one, the ones waiting for
 * the finance team's confirmation, and whether more may be sent (the server refuses beyond maxPending).
 */
export function portalPaymentSummary(destinations, maxPending) {
  const list = Array.isArray(destinations) ? destinations : []
  const waiting = list.filter(d => d.status === 'pending')
  return {
    preferred: list.find(d => d.preferred) || null,
    requested: list.find(d => d.preferenceRequested) || null,
    waiting: waiting.length,
    canSend: waiting.length < Number(maxPending || 0),
  }
}
