/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { t } from '@nextcloud/l10n'

/** The mapping in force on a day (inclusive ends), or null. */
export function mappingOn(mappings, accountId, date) {
  return mappings.find(item => item.accountId === Number(accountId) && item.validFrom <= date
    && (item.validThrough === null || item.validThrough >= date)) ?? null
}

/**
 * Accounts that take a code (active leaves), by code, each with its mapping on the day.
 * Accounts that no longer take one stay in the list while they have mappings to review.
 */
export function mappingRows(accounts, mappings, date) {
  const used = new Set(mappings.map(item => item.accountId))
  return (accounts || []).filter(account => (account.active && account.kind !== 'group') || used.has(Number(account.id)))
    .sort((a, b) => String(a.code).localeCompare(String(b.code)))
    .map(account => ({ account, mapping: mappingOn(mappings, account.id, date),
      required: Boolean(account.active) && account.kind !== 'group' }))
}

/** The nature a class has when nobody chose another. */
export function derivedNature(accountClass) {
  return ['revenue', 'expense'].includes(accountClass) ? 'result' : accountClass
}

export function natureLabel(nature) {
  return {
    asset: t('librefinance', 'Asset'),
    liability: t('librefinance', 'Liability'),
    equity: t('librefinance', 'Equity'),
    result: t('librefinance', 'Result'),
    memorandum: t('librefinance', 'Memorandum'),
    other: t('librefinance', 'Other'),
  }[nature] || nature
}

/** Closed mapping of failures; anything else keeps the generic message. */
export function mappingError(code) {
  return {
    account_mapping_overlap: t('librefinance', 'The account already has a code in part of this period. Remove it or choose other dates.'),
    invalid_account_scheme_code: t('librefinance', 'This code does not exist in the chosen list of codes.'),
    invalid_mapping_period: t('librefinance', 'The end date must not be before the start date.'),
    invalid_date: t('librefinance', 'Use valid calendar dates.'),
    account_scheme_not_found: t('librefinance', 'The app that provides this list of codes is no longer active.'),
    account_mapping_not_found: t('librefinance', 'This code was already removed. Open the window again.'),
  }[code] || ''
}
