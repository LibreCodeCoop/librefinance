/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { t } from '@nextcloud/l10n'
import { categoryOptions } from './categories.js'

// Choices shared by the list filter bars (movements, invoices, ...).

/** Every category as "Parent › Child", so a parent (which includes its children) is a choice too. */
export function categoryFilterOptions(records, kind = '') {
  return [{ value: 0, label: t('librefinance', 'All categories') },
    ...categoryOptions(records, c => !kind || c.kind === kind)]
}

/** Active contacts only; an archived one stays listed while it is the applied filter. */
export function contactFilterOptions(contacts, selected = 0) {
  return [{ value: 0, label: t('librefinance', 'All contacts') },
    ...(contacts || []).filter(c => c.active !== false || Number(c.id) === Number(selected))
      .map(c => ({ value: Number(c.id), label: c.name, contact: c }))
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
