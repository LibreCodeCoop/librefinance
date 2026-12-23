/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { t } from '@nextcloud/l10n'
import { categoryOptions } from './categories.js'
import { contactOptions } from './contactChoices.js'

export { searchText } from './contactChoices.js'

// Choices shared by the list filter bars (movements, invoices, ...).

/** Every category as "Parent › Child", so a parent (which includes its children) is a choice too. */
export function categoryFilterOptions(records, kind = '') {
  return [{ value: 0, label: t('librefinance', 'All categories') },
    ...categoryOptions(records, c => !kind || c.kind === kind)]
}

/**
 * Active contacts only; an archived one stays listed while it is the applied filter.
 * `more` is the rest of the workspace's contacts, past the first page; a contact in both counts once.
 * Those last used before `since` are marked idle: the filter opens without them.
 */
export function contactFilterOptions(contacts, selected = 0, more = [], since = '') {
  return [{ value: 0, label: t('librefinance', 'All contacts') },
    ...contactOptions([...(contacts || []), ...(more || [])], { selected, since })]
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
