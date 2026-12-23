// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { searchText } from './listFilterOptions.js'

/** Digits of a CPF/CNPJ, so a formatted and a plain number are the same document. */
function documentDigits(value) {
  return String(value ?? '').replace(/\D/g, '')
}

/**
 * Contacts that can be merged into `kept`, the likely duplicates first: same name (ignoring case
 * and accents) or same CPF/CNPJ. `likely` is true for those, which start selected.
 */
export function mergeCandidates(kept, contacts) {
  const name = searchText(kept?.name)
  const document = documentDigits(kept?.tax_id)
  return (contacts || [])
    .filter(c => Number(c.id) !== Number(kept?.id))
    .map(contact => ({
      contact,
      likely: (name !== '' && searchText(contact.name) === name)
        || (document.length >= 11 && documentDigits(contact.tax_id) === document),
    }))
    .sort((a, b) => Number(b.likely) - Number(a.likely) || Number(a.contact.id) - Number(b.contact.id))
}

/** Two contacts linked to different Nextcloud accounts are two people: they are not offered together. */
export function accountConflict(kept, contact) {
  return Boolean(kept?.user_id && contact?.user_id && kept.user_id !== contact.user_id)
}
