// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { t } from '@nextcloud/l10n'
import { financeApi, financeError } from './api.js'

const api = (spaceId, path = '', method = 'GET', data = undefined) =>
  financeApi('librefinance', spaceId, '/stock' + path, method, data)

export const stockList = (spaceId, { search = '', belowMinimum = false, afterId = 0 } = {}) => {
  const query = new URLSearchParams()
  if (search) query.set('search', search)
  if (belowMinimum) query.set('belowMinimum', '1')
  if (afterId) query.set('afterId', String(afterId))
  return api(spaceId, query.size ? '?' + query : '')
}
export const stockMovements = (spaceId, itemId, beforeId = 0) =>
  api(spaceId, '/items/' + itemId + '/movements' + (beforeId ? '?beforeId=' + beforeId : ''))
export const saveStockSettings = (spaceId, allowNegative) => api(spaceId, '/settings', 'PUT', { allowNegative })
export const trackStock = (spaceId, itemId, data) => api(spaceId, '/items/' + itemId, 'PUT', data)
export const recordStock = (spaceId, itemId, data) => api(spaceId, '/items/' + itemId + '/movements', 'POST', data)
export const correctStock = (spaceId, movementId, data) => api(spaceId, '/movements/' + movementId + '/correct', 'POST', data)

export const stockCounts = (spaceId, beforeId = 0) => api(spaceId, '/counts' + (beforeId ? '?beforeId=' + beforeId : ''))
export const stockCount = (spaceId, id) => api(spaceId, '/counts/' + id)
export const createStockCount = (spaceId, data) => api(spaceId, '/counts', 'POST', data)
export const enterStockCount = (spaceId, id, itemId, quantity) => api(spaceId, '/counts/' + id + '/items/' + itemId, 'PUT', { quantity })
// action: finish, reopen, approve or cancel
export const changeStockCount = (spaceId, id, action, data = {}) => api(spaceId, '/counts/' + id + '/' + action, 'POST', data)

export const stockValueSettings = spaceId => api(spaceId, '/value/settings')
export const saveStockValueSettings = (spaceId, accounts) => api(spaceId, '/value/settings', 'PUT', accounts)
export const stockValue = (spaceId, from, to) => api(spaceId, '/value?' + new URLSearchParams({ from, to }))
export const setStockValue = (spaceId, itemId, data) => api(spaceId, '/items/' + itemId + '/value', 'PUT', data)

export function stockError(error) {
  const known = {
    stock_would_be_negative: t('librefinance', 'There is not enough stock. A manager can allow negative balances in the stock settings.'),
    stock_already_open: t('librefinance', 'This product already has movements. Use an adjustment instead.'),
    stock_not_tracked: t('librefinance', 'This product does not track stock.'),
    stock_product_only: t('librefinance', 'Only products track stock, not services.'),
    stock_decimals_in_use: t('librefinance', 'Recorded quantities use more decimal places. Keep at least as many.'),
    stock_quantity_too_precise: t('librefinance', 'The quantity has more decimal places than this product accepts.'),
    stock_movement_corrected: t('librefinance', 'This movement was already corrected.'),
    stock_count_closed: t('librefinance', 'Someone already moved this count to another step. Open it again.'),
    stock_count_empty: t('librefinance', 'Count at least one product first.'),
    stock_count_incomplete: t('librefinance', 'Some products were not counted. Confirm that they keep their balances.'),
    stock_second_count_only: t('librefinance', 'Only the products that differed are counted again.'),
    stock_second_count_missing: t('librefinance', 'Count again every product marked first.'),
    stock_value_account: t('librefinance', 'Choose five different accounts that are active and are not bank accounts.'),
    stock_value_in_use: t('librefinance', 'These accounts already have stock entries and cannot be changed.'),
    stock_value_needs_no_negative: t('librefinance', 'The stock value needs balances that are never negative.'),
    stock_value_off: t('librefinance', 'The stock value is off in this workspace.'),
    stock_value_missing: t('librefinance', 'This product already had stock. A manager sets its value in Stock value first.'),
    stock_value_without_units: t('librefinance', 'There are no units in stock to value.'),
    stock_cost_required: t('librefinance', 'Type the cost of what came in.'),
    stock_cost_not_accepted: t('librefinance', 'This movement does not take an amount: its cost comes from the stock.'),
    stock_cost_unknown: t('librefinance', 'This product never had a cost. Record stock in with its cost instead.'),
    invalid_stock_quantity: t('librefinance', 'Enter a valid quantity.'),
    invalid_stock_date: t('librefinance', 'Choose a day that is not in the future, and not before the movement being corrected.'),
    invalid_stock_reason: t('librefinance', 'Choose a reason. “Other” needs a note.'),
  }
  const code = error?.response?.data?.error
  return Object.hasOwn(known, code) ? known[code] : financeError(error)
}
