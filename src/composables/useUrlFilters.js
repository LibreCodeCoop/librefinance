// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { ref, watch } from 'vue'
import { hasUrlFilters, readUrlFilters, writeUrlFilters } from '../urlFilters.js'

/**
 * Bumped after every filter write, so code that renders links from
 * `window.location` (the navigation) re-renders with the current filters.
 */
export const urlRevision = ref(0)

/**
 * Keeps a screen's applied filters in the query string.
 *
 * `bindings` maps each schema key to a ref, or to `{ get, set }` when the
 * filter is part of a larger object. When the URL carries any of the screen's
 * filters it describes the whole list: valid values are applied and every
 * other filter returns to its default, so a shared link shows the sender's
 * list, not a mix with the recipient's remembered filters. Without filters in
 * the URL, remembered values are kept and written to it. Afterwards every
 * change replaces the current history entry (no new back-button step).
 * `ranges` lists [fromKey, throughKey] pairs; a reversed pair is ignored.
 * `enabled` lets a component that is also embedded elsewhere sync only where
 * it is the page's main list. `saved` is the user's saved filters of this
 * list (a query string), applied when the URL carries none; `onWrite`
 * receives the list's own filters as a query string after each change, to
 * save them.
 */
export function useUrlFilters(schema, bindings, { enabled = () => true, ranges = [], saved = '', onWrite } = {}) {
  const accessors = Object.fromEntries(Object.entries(bindings).map(([key, binding]) => [key,
    typeof binding?.get === 'function' ? binding
      : { get: () => binding.value, set: value => { binding.value = value } }]))
  const active = enabled()
  const inUrl = hasUrlFilters(window.location.search, schema)
  // The URL wins; without filters there, the saved ones open the list.
  const search = !inUrl && saved && hasUrlFilters('?' + saved, schema) ? '?' + saved : window.location.search
  const fromUrl = active ? readUrlFilters(search, schema, { ranges }) : {}
  if (active && hasUrlFilters(search, schema)) {
    for (const [key, accessor] of Object.entries(accessors)) {
      accessor.set(key in fromUrl ? fromUrl[key] : schema[key].default)
    }
  }
  const snapshot = () => Object.fromEntries(Object.entries(accessors)
    .map(([key, accessor]) => [key, accessor.get()]))
  function sync() {
    if (!enabled()) return
    const url = new URL(window.location.href)
    const before = url.search
    const values = snapshot()
    writeUrlFilters(url, schema, values)
    if (onWrite) {
      const own = writeUrlFilters(new URL('https://list.invalid/'), schema, values)
      onWrite(own.search.slice(1))
    }
    if (url.search !== before) {
      window.history.replaceState(window.history.state, '', url.pathname + url.search)
      urlRevision.value++
    }
  }
  watch(snapshot, sync, { deep: true })
  sync()
  return { fromUrl, sync }
}
