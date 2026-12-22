// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

// Records that point to their parent (parent_id), listed as an expandable tree in one flat table.

/** Children of each parent, in the order received. */
export function childrenByParent(items) {
  const children = new Map()
  for (const item of items) {
    if (!item.parent_id) continue
    if (!children.has(item.parent_id)) children.set(item.parent_id, [])
    children.get(item.parent_id).push(item)
  }
  return children
}

/**
 * The visible rows with their depth. A record whose parent is not in the list is a root, and
 * the order received is kept among siblings.
 */
export function treeRows(items, isOpen = () => true) {
  const present = new Set(items.map(item => item.id))
  const children = childrenByParent(items)
  const out = []
  const seen = new Set()
  const walk = (item, depth) => {
    if (seen.has(item.id)) return
    seen.add(item.id)
    out.push({ item, depth })
    if (isOpen(item)) for (const child of children.get(item.id) ?? []) walk(child, depth + 1)
  }
  for (const item of items) if (!present.has(item.parent_id)) walk(item, 0)
  return out
}
