// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import axios from '@nextcloud/axios'
import { loadState } from '@nextcloud/initial-state'
import { generateUrl } from '@nextcloud/router'


/**
 * Each user's own list choices (columns, sort, filters per workspace), kept by
 * the server in the per-user app config and handed to the page on load.
 */
let stored = null
function lists() {
  if (stored === null) {
    try {
      stored = loadState('librefinance', 'list-preferences', { lists: {} }).lists || {}
    } catch {
      stored = {}
    }
    if (Array.isArray(stored)) stored = {}
  }
  return stored
}

/** Saved preference of one list, or null. Filters come keyed by workspace id. */
export function listPreference(list) {
  const entry = lists()[list]
  if (!entry || typeof entry !== 'object') return null
  return {
    columns: Array.isArray(entry.columns) ? entry.columns : [],
    sortKey: typeof entry.sortKey === 'string' ? entry.sortKey : '',
    sortDirection: entry.sortDirection === 'desc' ? 'desc' : 'asc',
    filters: entry.filters && typeof entry.filters === 'object' && !Array.isArray(entry.filters) ? entry.filters : {},
  }
}

const timers = new Map()
/**
 * Saves one list's preference after a short pause, so a burst of changes is
 * one request. A failed save keeps working with the choices in memory.
 */
export function saveListPreference(list, { columns, sortKey, sortDirection, spaceId = 0, filters = '' }, delay = 800) {
  const current = lists()
  const entry = current[list] || { filters: {} }
  const spaces = { ...(entry.filters || {}) }
  if (spaceId) {
    delete spaces[String(spaceId)]
    if (filters) spaces[String(spaceId)] = filters
  }
  current[list] = { columns, sortKey, sortDirection, filters: spaces }
  clearTimeout(timers.get(list))
  timers.set(list, setTimeout(() => {
    timers.delete(list)
    axios.put(generateUrl('/apps/librefinance/api/list-preferences/' + encodeURIComponent(list)),
      { columns, sortKey, sortDirection, spaceId, filters }).catch(() => {})
  }, delay))
}
