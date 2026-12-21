// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { watch } from 'vue'
import { readUrlFilters, writeUrlFilters } from '../urlFilters.js'

/**
 * Keeps a screen's applied filters in the query string.
 *
 * `bindings` maps each schema key to a ref, or to `{ get, set }` when the
 * filter is part of a larger object. Valid values found in the URL when the
 * screen opens win over the screen's defaults or remembered state; afterwards
 * every change replaces the current history entry (no new back-button step).
 * `enabled` lets a component that is also embedded elsewhere sync only where
 * it is the page's main list.
 */
export function useUrlFilters(schema, bindings, { enabled = () => true } = {}) {
  const accessors = Object.fromEntries(Object.entries(bindings).map(([key, binding]) => [key,
    typeof binding?.get === 'function' ? binding
      : { get: () => binding.value, set: value => { binding.value = value } }]))
  const fromUrl = enabled() ? readUrlFilters(window.location.search, schema) : {}
  for (const [key, value] of Object.entries(fromUrl)) accessors[key]?.set(value)
  const snapshot = () => Object.fromEntries(Object.entries(accessors)
    .map(([key, accessor]) => [key, accessor.get()]))
  function sync() {
    if (!enabled()) return
    const url = new URL(window.location.href)
    const before = url.search
    writeUrlFilters(url, schema, snapshot())
    if (url.search !== before) window.history.replaceState(window.history.state, '', url.pathname + url.search)
  }
  watch(snapshot, sync, { deep: true })
  sync()
  return { fromUrl, sync }
}
