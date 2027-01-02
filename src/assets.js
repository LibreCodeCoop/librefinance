/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { t } from '@nextcloud/l10n'

export function assetStatus(status) {
  return { active: t('librefinance', 'In use'), sold: t('librefinance', 'Sold'), written_off: t('librefinance', 'Written off'),
    removed: t('librefinance', 'Removed') }[status] || status
}

export function assetMovement(kind) {
  return { acquisition: t('librefinance', 'Acquisition'), depreciation: t('librefinance', 'Depreciation'), transfer: t('librefinance', 'Transfer'),
    update: t('librefinance', 'Description change'), sale: t('librefinance', 'Sale'), write_off: t('librefinance', 'Write-off') }[kind] || kind
}

export const assetConditions = () => [
  { value: '', label: t('librefinance', 'Not informed') }, { value: 'new', label: t('librefinance', 'New') },
  { value: 'good', label: t('librefinance', 'Good') }, { value: 'fair', label: t('librefinance', 'Fair') },
  { value: 'poor', label: t('librefinance', 'Poor') }, { value: 'unusable', label: t('librefinance', 'Unusable') },
]
export const assetSituations = () => [
  { value: '', label: t('librefinance', 'Not informed') }, { value: 'in_use', label: t('librefinance', 'In use') },
  { value: 'stored', label: t('librefinance', 'Stored') }, { value: 'lent', label: t('librefinance', 'Lent') },
  { value: 'maintenance', label: t('librefinance', 'Under maintenance') }, { value: 'missing', label: t('librefinance', 'Not found') },
]

/** One line per change of an asset: what it was and what it became. */
export function assetChanges(changes) {
  const names = { name: t('librefinance', 'Name'), reference: t('librefinance', 'Tag or serial number'), location: t('librefinance', 'Location'),
    responsible: t('librefinance', 'Responsible'), condition: t('librefinance', 'State of conservation'), situation: t('librefinance', 'Situation') }
  const options = { condition: assetConditions(), situation: assetSituations() }
  const text = (field, value) => value ? options[field]?.find(option => option.value === value)?.label ?? value : '—'
  return (changes || []).map(({ field, from, to }) => (names[field] || field) + ': ' + text(field, from) + ' → ' + text(field, to))
}

/** Gain (positive) or loss of ending an asset now, or null while the amount is not valid. */
export function disposalResult(asset, proceedsMinor) {
  return Number.isSafeInteger(proceedsMinor) && proceedsMinor >= 0 ? proceedsMinor - asset.bookMinor : null
}

export function assetError(code) {
  return {
    invalid_asset: t('librefinance', 'Check cost, residual value, useful life, earlier depreciation and dates.'),
    asset_account_incompatible: t('librefinance', 'Choose different accounts. Cost and accumulated depreciation need asset accounts that are not bank accounts.'),
    asset_category_incompatible: t('librefinance', 'Choose a category of the right kind that posts to a revenue or expense account.'),
    asset_reference_in_use: t('librefinance', 'Another asset already has this tag or serial number.'),
    asset_preview_changed: t('librefinance', 'The depreciation changed since it was shown. Review it again.'),
    asset_nothing_to_depreciate: t('librefinance', 'There is nothing to depreciate.'),
    asset_not_newest_month: t('librefinance', 'Only the newest month can be undone.'),
    asset_not_active: t('librefinance', 'An asset involved is no longer in use. Undo its sale or write-off first.'),
    asset_has_depreciation: t('librefinance', 'An asset with depreciation is not removed. Undo the depreciation, sell it or write it off.'),
    asset_depreciation_pending: t('librefinance', 'Post the depreciation of the months before this date first.'),
    asset_depreciation_ahead: t('librefinance', 'This month or a later one is already depreciated. Undo it or use a later date.'),
    asset_month_in_future: t('librefinance', 'Depreciation is posted until the current month at most.'),
    invalid_asset_disposal: t('librefinance', 'Check the date and the amount. A sale needs an amount and the account that receives it.'),
    fiscal_period_closed: t('librefinance', 'The accounting period is closed. For months closed before, register the depreciation already recorded.'),
    concurrent_change: t('librefinance', 'Someone changed this at the same time. Open it again and review.'),
  }[code] || ''
}
