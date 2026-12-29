// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * The columns to show, in order: the saved order for the columns that still
 * exist, then any column added since in its default place. A required column
 * is always shown.
 */
export function arrangeColumns(columns, saved = []) {
  const known = new Map(columns.map(column => [column.key, column]))
  const placed = []
  for (const entry of saved) {
    const column = known.get(entry?.key)
    if (column && !placed.some(item => item.key === column.key)) {
      placed.push({ key: column.key, visible: column.required ? true : entry.visible !== false })
    }
  }
  columns.forEach((column, index) => {
    if (placed.some(item => item.key === column.key)) return
    const after = columns.slice(0, index).map(item => item.key)
    const position = placed.reduce((at, item, i) => after.includes(item.key) ? i + 1 : at, 0)
    placed.splice(position, 0, { key: column.key, visible: column.required || column.hidden !== true })
  })
  return placed
}

/**
 * The layout to save: the shown columns, then the saved entries of columns the page does not have
 * right now (the columns of custom fields come after their definitions), so their choice is kept.
 */
export function keepSavedColumns(layout, saved = []) {
  const keys = new Set(layout.map(item => item.key))
  return [...layout, ...(saved || []).filter(entry => entry && typeof entry.key === 'string' && !keys.has(entry.key))]
}

/** Moves a column one place up (-1) or down (+1). */
export function moveColumn(layout, key, step) {
  const index = layout.findIndex(item => item.key === key)
  const target = index + step
  if (index < 0 || target < 0 || target >= layout.length) return layout
  const next = [...layout]
  ;[next[index], next[target]] = [next[target], next[index]]
  return next
}
