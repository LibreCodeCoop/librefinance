/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// How a category is shown to people: its name (with the parents when that helps) and
// its colour. The category code is an internal identifier and is never displayed.

export const DEFAULT_CATEGORY_COLOR = '#64748B'

export const categoryColor = category => category?.color || DEFAULT_CATEGORY_COLOR

export function categoryIndex(records) {
  return new Map((records || []).map(category => [Number(category.id), category]))
}

const nameParts = category => String(category.name).split(/\s+[>›]\s+/).filter(Boolean)

/**
 * Names from the topmost parent down to the category itself. People also write the whole
 * path in the name ("Customer > Internal"); those parents are not repeated.
 */
export function categoryTrail(category, index) {
  let names = nameParts(category)
  let parent = category.parent_id ? index.get(Number(category.parent_id)) : null
  for (let depth = 0; parent && depth < 10; depth++) {
    const above = nameParts(parent)
    if (!above.every((name, position) => names.length > above.length && names[position] === name)) {
      names = [...above, ...names]
    }
    parent = parent.parent_id ? index.get(Number(parent.parent_id)) : null
  }
  return names
}

/** The category's own name, for lists that already show it below its parent. */
export function categoryOwnName(category, index) {
  const parent = category.parent_id ? index.get(Number(category.parent_id)) : null
  const above = parent ? categoryTrail(parent, index) : []
  const names = nameParts(category)
  const repeated = names.length > above.length && above.every((name, position) => names[position] === name)
  return (repeated ? names.slice(above.length) : names).join(' › ')
}

/** "Parent › Child" for a category record. */
export const categoryPath = (category, index) => categoryTrail(category, index).join(' › ')

/** Select options with the full path and the colour, sorted by path. */
export function categoryOptions(records, include = () => true) {
  const index = categoryIndex(records)
  return (records || []).filter(include)
    .map(category => ({ value: Number(category.id), label: categoryPath(category, index),
      color: categoryColor(category) }))
    .sort((a, b) => a.label.localeCompare(b.label))
}

/** The server requires a unique code; people only name the category. */
export function newCategoryCode(name, random = Math.random) {
  const slug = String(name).normalize('NFD').replace(/[\u0300-\u036f]/g, '').toUpperCase()
    .replace(/[^A-Z0-9]+/g, '_').replace(/^_+|_+$/g, '').slice(0, 30)
  const suffix = Math.floor(random() * 36 ** 6).toString(36).toUpperCase().padStart(6, '0')
  return (slug || 'CAT') + '_' + suffix
}
