/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Contacts offered by the selection fields and list filters. The list opens
// with the contacts in use; the others are found by typing or with "Show all".

/** Same default as the server (ContactUsageService::DEFAULT_YEARS). */
export const DEFAULT_RECENT_YEARS = 2
/** How many of the last used contacts open the list. */
export const RECENT_CONTACTS = 5
/** A list this short is already easy to read: it is not split into sections. */
export const SHORT_LIST = 8

/** Text compared without regard to case or accents ("Conceição" matches "conceicao"). */
export function searchText(value) {
  return String(value ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLocaleLowerCase().trim()
}

/** First day that still counts as recent; '' when every contact is always listed. */
export function recentSince(today, years = DEFAULT_RECENT_YEARS) {
  const count = Number(years)
  if (!count) return ''
  const [year, month, day] = String(today).split('-')
  return String(Number(year) - count) + '-' + month + '-' + day
}

/**
 * Whether the contact is out of use. One the server sent no usage for (just
 * registered) is in use; null means it never had a document nor a payment.
 */
export function isIdleContact(contact, since) {
  if (!since || contact.has_planned || contact.last_used_on === undefined) return false
  return !contact.last_used_on || contact.last_used_on < since
}

/**
 * Every contact as a choice, by name and once each. An archived one is left
 * out unless it is the selected one or the field asks for them (reports).
 */
export function contactOptions(contacts, { selected = 0, since = '', archived = false } = {}) {
  const seen = new Set()
  return (contacts || [])
    .filter(c => !seen.has(Number(c.id)) && seen.add(Number(c.id)))
    .filter(c => archived || c.active !== false || Number(c.id) === Number(selected))
    .map(c => ({ value: Number(c.id), label: c.name, contact: c,
      archived: c.active === false, idle: c.active === false || isIdleContact(c, since) }))
    .sort((a, b) => a.label.localeCompare(b.label))
}

/**
 * What the open list shows, in order. Rows are the options themselves, plus
 * { heading: 'recent' | 'others' } and, last, { showAll: number of hidden contacts }.
 * Options without a contact ("All contacts", "No contact") stay first.
 */
export function contactRows(options, { search = '', all = false, selected = 0 } = {}) {
  const needle = searchText(search)
  if (needle) return options.filter(option => searchText(option.label).includes(needle))
  const fixed = options.filter(option => !option.contact)
  const contacts = options.filter(option => option.contact)
  const listed = all ? contacts : contacts.filter(option => !option.idle || option.value === Number(selected))
  const hidden = contacts.length - listed.length
  const last = option => option.contact.last_used_on || ''
  const recent = listed.length > SHORT_LIST
    ? listed.filter(option => !option.idle && last(option))
      .sort((a, b) => last(b).localeCompare(last(a))).slice(0, RECENT_CONTACTS)
    : []
  const others = recent.length ? listed.filter(option => !recent.includes(option)) : listed
  return [...fixed,
    ...(recent.length ? [{ heading: 'recent' }, ...recent, { heading: 'others' }] : []),
    ...others,
    ...(hidden ? [{ showAll: hidden }] : [])]
}
