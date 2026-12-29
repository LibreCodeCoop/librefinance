// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { financeApi } from './services/api.js'

const cache = new Map()
/**
 * The definitions of one entity kind, read once and shared by every component of the page for a
 * short while (a details table shows the fields of each item without one request per item).
 */
export function loadFieldDefinitions(spaceId, entityKind, { maxAgeMs = 30000 } = {}) {
  const key = Number(spaceId) + ':' + entityKind
  const hit = cache.get(key)
  if (hit && Date.now() - hit.at < maxAgeMs) return hit.promise
  const promise = financeApi('librefinance', Number(spaceId), '/custom-fields/' + encodeURIComponent(entityKind))
    .then(response => response.fields || [])
  promise.catch(() => cache.delete(key))
  cache.set(key, { at: Date.now(), promise })
  return promise
}


/** Forgets the shared definitions, after a field was created or changed. */
export function forgetFieldDefinitions() {
  cache.clear()
}
