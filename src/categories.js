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

// Leading names that repeat the start of the parents' path ("Cooperado > Imposto"
// below "Cooperado > Produção" is "Imposto"); the category keeps at least its last name.
function withoutRepeatedParents(names, above) {
  let shared = 0
  while (shared < above.length && shared < names.length - 1 && names[shared] === above[shared]) shared++
  return names.slice(shared)
}

/**
 * Names from the topmost parent down to the category itself. People also write the whole
 * path in the name ("Customer > Internal"); those parents are not repeated.
 */
export function categoryTrail(category, index) {
  let names = nameParts(category)
  let parent = category.parent_id ? index.get(Number(category.parent_id)) : null
  for (let depth = 0; parent && depth < 10; depth++) {
    const above = nameParts(parent)
    names = [...above, ...withoutRepeatedParents(names, above)]
    parent = parent.parent_id ? index.get(Number(parent.parent_id)) : null
  }
  return names
}

/** The category's own name, for lists that already show it below its parent. */
export function categoryOwnName(category, index) {
  const parent = category.parent_id ? index.get(Number(category.parent_id)) : null
  const above = parent ? categoryTrail(parent, index) : []
  return withoutRepeatedParents(nameParts(category), above).join(' › ')
}

/** "Parent › Child" for a category record. */
export const categoryPath = (category, index) => categoryTrail(category, index).join(' › ')

/** Select options with the full path and the colour, sorted by path. */
export function categoryOptions(records, include = () => true) {
  const index = categoryIndex(records)
  return (records || []).filter(include)
    .map(category => {
      const trail = categoryTrail(category, index)
      return { value: Number(category.id), label: trail.join(' › '), color: categoryColor(category),
        name: trail.at(-1), parents: trail.slice(0, -1).join(' › ') }
    })
    .sort((a, b) => a.label.localeCompare(b.label))
}

/**
 * Categories a movement may receive: active, without subcategories and of the direction of the
 * money. The stored one is kept in the list even when it could not be chosen anew.
 */
export function movementCategoryOptions(records, direction, storedId = null) {
  const kind = direction === 'in' ? 'income' : 'expense'
  const parents = new Set((records || []).filter(record => record.parent_id).map(record => Number(record.parent_id)))
  return categoryOptions(records, record => Number(record.id) === Number(storedId || 0)
    || (record.kind === kind && record.active && !parents.has(Number(record.id))))
}

/** The server requires a unique code; people only name the category. */
export function newCategoryCode(name, random = Math.random) {
  const slug = String(name).normalize('NFD').replace(/[\u0300-\u036f]/g, '').toUpperCase()
    .replace(/[^A-Z0-9]+/g, '_').replace(/^_+|_+$/g, '').slice(0, 30)
  const suffix = Math.floor(random() * 36 ** 6).toString(36).toUpperCase().padStart(6, '0')
  return (slug || 'CAT') + '_' + suffix
}

const OPPOSITE_RESULT = { income: 'expense', expense: 'revenue' }
const RESULT = { income: 'revenue', expense: 'expense' }
const isPostable = account => account.active && account.kind !== 'group' && !account.is_bank

/**
 * Accounts a category may point to: its own result class, or a balance sheet account when the
 * money is neither revenue nor expense (member capital, advances, withheld taxes).
 */
export const categoryAccounts = (accounts, kind, keepId = 0) => (accounts || []).filter(account =>
  (isPostable(account) || (keepId && Number(account.id) === Number(keepId)))
  && account.kind !== 'group' && account.class !== OPPOSITE_RESULT[kind])

/** Own result class first: it is the choice of almost every category. */
export function categoryAccountOptions(accounts, kind, classLabel, keepId = 0) {
  const own = account => account.class === RESULT[kind]
  return categoryAccounts(accounts, kind, keepId)
    .sort((a, b) => own(b) - own(a) || String(a.code).localeCompare(String(b.code)))
    .map(account => ({ value: account.id,
      label: account.code + ' · ' + account.name + (own(account) ? '' : ' (' + classLabel(account.class) + ')') }))
}

/**
 * Accounts a movement of this direction may post to: its result class and the balance sheet
 * accounts that the active categories of the direction use.
 */
export function movementCounterparts(accounts, records, kind) {
  const used = new Set((records || []).filter(record => record.kind === kind && record.active)
    .map(record => Number(record.effective_account_id)))
  return (accounts || []).filter(account => isPostable(account)
    && (account.class === RESULT[kind] || used.has(Number(account.id))))
}

/**
 * Accounts the payment of a document may post to: the result class of its direction, or the
 * account of the document's own category.
 */
export function documentCounterparts(accounts, records, kind, categoryId) {
  const category = (records || []).find(record => Number(record.id) === Number(categoryId) && record.kind === kind)
  const own = category ? Number(category.effective_account_id) : 0
  return (accounts || []).filter(account => isPostable(account)
    && (account.class === RESULT[kind] || Number(account.id) === own))
}

/** The account of the document's category when it is one of the options; otherwise a sole option. */
export function defaultCounterpart(options, records, categoryId) {
  const category = (records || []).find(record => Number(record.id) === Number(categoryId))
  const own = Number(category?.effective_account_id || 0)
  if (options.some(option => Number(option.value) === own)) return own
  return options.length === 1 ? Number(options[0].value) : 0
}
