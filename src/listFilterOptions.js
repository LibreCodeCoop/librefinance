/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { t } from '@nextcloud/l10n'

// Choices shared by the list filter bars (movements, invoices, ...).

function categoryPath(category, byId) {
  const names = [category.name]
  let parent = byId.get(category.parent_id)
  for (let depth = 0; parent && depth < 10; depth++) {
    names.unshift(parent.name)
    parent = byId.get(parent.parent_id)
  }
  return names.join(' › ')
}

/** Every category as "Parent › Child", so a parent (which includes its children) is a choice too. */
export function categoryFilterOptions(records, kind = '') {
  const list = records || []
  const byId = new Map(list.map(c => [c.id, c]))
  return [{ value: 0, label: t('librefinance', 'All categories') },
    ...list.filter(c => !kind || c.kind === kind)
      .map(c => ({ value: Number(c.id), label: categoryPath(c, byId) }))
      .sort((a, b) => a.label.localeCompare(b.label))]
}

/** Active contacts only; an archived one stays listed while it is the applied filter. */
export function contactFilterOptions(contacts, selected = 0) {
  return [{ value: 0, label: t('librefinance', 'All contacts') },
    ...(contacts || []).filter(c => c.active !== false || Number(c.id) === Number(selected))
      .map(c => ({ value: Number(c.id), label: c.name }))
      .sort((a, b) => a.label.localeCompare(b.label))]
}

/** Amount bounds are magnitudes in minor units; null marks text that is not an amount. */
export function amountParser(parseMoney) {
  return text => {
    try {
      const minor = Math.abs(Number(parseMoney(text)))
      return Number.isSafeInteger(minor) ? minor : null
    } catch { return null }
  }
}
