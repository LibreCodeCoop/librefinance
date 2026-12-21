// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
// List filters kept in the address bar, so a reload keeps them and a copied
// link opens the same filtered list. The URL is untrusted input: every value
// is parsed against a closed schema and the server still authorizes reads.

/** Parameters owned by the app shell; a screen never uses them as filters. */
export const SHELL_URL_PARAMS = Object.freeze(['spaceId', 'view', 'section', 'entity'])

// The server accepts search terms up to 120 characters. The same cap applies
// on read and write, so a reload never turns a search into a different,
// truncated one and a link never sends a term the server rejects.
export const MAX_URL_TEXT = 120

/** A value from a closed list (status, direction, kind...). */
export function oneOf(values) {
  const allowed = new Set(values.map(String))
  return raw => (allowed.has(raw) ? raw : undefined)
}

/** A calendar date as YYYY-MM-DD that exists in the calendar. */
export function isoDate(raw) {
  if (!/^\d{4}-\d{2}-\d{2}$/.test(raw)) return undefined
  const [year, month, day] = raw.split('-').map(Number)
  const date = new Date(Date.UTC(year, month - 1, day))
  return date.getUTCFullYear() === year && date.getUTCMonth() === month - 1
    && date.getUTCDate() === day ? raw : undefined
}

/** A positive record id. Visibility of the record is decided by the server. */
export function positiveId(raw) {
  if (!/^[1-9]\d{0,15}$/.test(raw)) return undefined
  const id = Number(raw)
  return Number.isSafeInteger(id) ? id : undefined
}

/** Free search text, trimmed and capped like the search fields. */
export function text(raw) {
  const value = String(raw).trim()
  return value && value.length <= MAX_URL_TEXT ? value : undefined
}

function assertSchema(schema) {
  for (const key of Object.keys(schema)) {
    if (SHELL_URL_PARAMS.includes(key)) throw new Error('Reserved URL parameter: ' + key)
    if (typeof schema[key].parse !== 'function') throw new Error('Missing parser: ' + key)
  }
}

/** True when the query string carries at least one of the screen's filters. */
export function hasUrlFilters(search, schema) {
  const params = new URLSearchParams(search)
  return Object.keys(schema).some(key => params.has(key))
}

/**
 * Filters present and valid in a query string. Missing or invalid parameters
 * are left out. A reversed date range (`ranges`: [fromKey, throughKey] pairs)
 * is dropped as a whole, because the server rejects it; one-sided ranges stay.
 */
export function readUrlFilters(search, schema, { ranges = [] } = {}) {
  assertSchema(schema)
  const params = new URLSearchParams(search)
  const values = {}
  for (const [key, field] of Object.entries(schema)) {
    if (!params.has(key)) continue
    const value = field.parse(params.get(key))
    if (value !== undefined) values[key] = value
  }
  for (const [from, through] of ranges) {
    if (values[from] && values[through] && values[from] > values[through]) {
      delete values[from]
      delete values[through]
    }
  }
  return values
}

/**
 * Writes filters into a URL object. A filter equal to its default (or empty)
 * is removed, so an unfiltered list keeps a short, clean address.
 */
export function writeUrlFilters(url, schema, values) {
  assertSchema(schema)
  for (const [key, field] of Object.entries(schema)) {
    const value = values[key]
    const empty = value === undefined || value === null || String(value).trim() === ''
    const serialized = empty ? '' : String(value).trim()
    if (!serialized || serialized === String(field.default ?? '') || serialized.length > MAX_URL_TEXT) {
      url.searchParams.delete(key)
    } else url.searchParams.set(key, serialized)
  }
  return url
}

/** Drops a screen's filters when navigating to another screen or workspace. */
export function withoutScreenFilters(url) {
  for (const key of [...url.searchParams.keys()]) {
    if (!SHELL_URL_PARAMS.includes(key)) url.searchParams.delete(key)
  }
  return url
}
