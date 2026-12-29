/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Which movements may pay a document, and which documents a movement may pay.

const words = text => String(text || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase()
  .split(/[^a-z0-9]+/).filter(word => word.length > 2)

/**
 * True when a bank text seems to name this contact: its first name and one more word, or its only
 * word. Banks write full names in capitals and people shorten them, so it only orders suggestions.
 */
export function namesContact(text, contactName) {
  const name = [...new Set(words(contactName))]
  const said = new Set(words(text))
  if (!name.length || !said.has(name[0])) return false
  return name.length === 1 || name.slice(1).some(word => said.has(word))
}

export const movementKey = item => item.source + ':' + item.sourceId

/** Movements of the feed that fit in what is open, the ones naming the contact first, then the newest. */
export function movementChoices(items, openMinor, contactName, withStatement = true) {
  const seen = new Set()
  return (items || []).filter(item => {
    const key = movementKey(item)
    if (seen.has(key) || !Number(item.accountId) || Math.abs(Number(item.amountMinor)) > openMinor
      || !(item.source === 'journal' || (withStatement && item.source === 'statement'))) return false
    seen.add(key)
    return true
  }).map(item => ({ ...item, key: movementKey(item),
    named: namesContact([item.counterparty, item.description].filter(Boolean).join(' '), contactName) }))
    .sort((a, b) => Number(b.named) - Number(a.named) || b.date.localeCompare(a.date) || b.sourceId - a.sourceId)
}

export const chosenTotal = items => items.reduce((sum, item) => sum + Math.abs(Number(item.amountMinor)), 0)

/** What a document still needs, from the fields of the documents list. */
export const documentOpen = record => Number(record.remaining_minor ?? (Number(record.total_minor) - Number(record.paid_minor)))

/**
 * Documents that the whole movement fits in: the ones of who the bank names first, then the same
 * open amount, then the closest due date.
 */
export function documentChoices(records, movement, contactNameOf) {
  const amount = Math.abs(Number(movement.amountMinor))
  const text = [movement.counterparty, movement.description].filter(Boolean).join(' ')
  const days = record => Math.abs(Date.parse(record.due_on) - Date.parse(movement.date)) || 0
  const seen = new Set()
  return (records || []).filter(record => {
    if (seen.has(record.id) || documentOpen(record) < amount) return false
    seen.add(record.id)
    return true
  }).map(record => ({ ...record, leftMinor: documentOpen(record) - amount,
    named: namesContact(text, contactNameOf(record.contact_id)) }))
    .sort((a, b) => Number(b.named) - Number(a.named)
      || Number(b.leftMinor === 0) - Number(a.leftMinor === 0) || days(a) - days(b) || a.id - b.id)
}

/** A calendar date moved by some days (YYYY-MM-DD). */
export function shiftDate(date, days) {
  const moved = new Date(date + 'T00:00:00Z')
  moved.setUTCDate(moved.getUTCDate() + days)
  return moved.toISOString().slice(0, 10)
}
