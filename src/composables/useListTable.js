// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { ref, watch } from 'vue'
import { arrangeColumns } from '../listColumns.js'
import { listPreference, saveListPreference } from '../listPreferences.js'

/**
 * State of one standard list table: the user's columns and sort, restored
 * from their preferences and saved again after each change, plus their saved
 * filters per workspace (see useUrlFilters' `saved` and `onWrite`).
 *
 * The first click on a column sorts it in its `firstDirection` (default asc),
 * the next click reverses it.
 */
export function useListTable(list, columns, { sortKey = '', sortDirection = 'asc', spaceId = () => 0 } = {}) {
  const saved = listPreference(list)
  const sortable = key => columns.some(column => column.key === key && column.sortable)
  const layout = ref(arrangeColumns(columns, saved?.columns))
  const key = ref(saved && sortable(saved.sortKey) ? saved.sortKey : sortKey)
  const direction = ref(saved && sortable(saved.sortKey) ? saved.sortDirection : sortDirection)
  let filtersSpace = Number(spaceId()) || 0
  let filters = filtersSpace ? String(saved?.filters?.[String(filtersSpace)] ?? '') : ''
  let last = JSON.stringify([layout.value, key.value, direction.value, filtersSpace, filters])

  function save() {
    const state = JSON.stringify([layout.value, key.value, direction.value, filtersSpace, filters])
    if (state === last) return
    last = state
    saveListPreference(list, { columns: layout.value, sortKey: key.value, sortDirection: direction.value,
      spaceId: filtersSpace, filters })
  }
  watch([layout, key, direction], save, { deep: true })

  function sort(next) {
    if (key.value === next) {
      direction.value = direction.value === 'asc' ? 'desc' : 'asc'
      return
    }
    key.value = next
    direction.value = columns.find(column => column.key === next)?.firstDirection || 'asc'
  }
  /** The saved filters (query string) of the current workspace. */
  function savedFilters() {
    const id = Number(spaceId()) || 0
    return id ? String(listPreference(list)?.filters?.[String(id)] ?? '') : ''
  }
  /** Saves the list's filters of the current workspace. */
  function rememberFilters(query) {
    const id = Number(spaceId()) || 0
    if (!id) return
    if (filtersSpace === id && filters === query) return
    filtersSpace = id
    filters = query
    save()
  }
  return { layout, sortKey: key, sortDirection: direction, sort, savedFilters, rememberFilters }
}
