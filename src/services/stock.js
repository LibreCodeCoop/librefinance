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

export function stockError(error) {
  const known = {
    stock_would_be_negative: t('librefinance', 'There is not enough stock. A manager can allow negative balances in the stock settings.'),
    stock_already_open: t('librefinance', 'This product already has movements. Use an adjustment instead.'),
    stock_not_tracked: t('librefinance', 'This product does not track stock.'),
    stock_product_only: t('librefinance', 'Only products track stock, not services.'),
    stock_decimals_in_use: t('librefinance', 'Recorded quantities use more decimal places. Keep at least as many.'),
    stock_quantity_too_precise: t('librefinance', 'The quantity has more decimal places than this product accepts.'),
    stock_movement_corrected: t('librefinance', 'This movement was already corrected.'),
    invalid_stock_quantity: t('librefinance', 'Enter a valid quantity.'),
    invalid_stock_date: t('librefinance', 'Choose a day that is not in the future, and not before the movement being corrected.'),
    invalid_stock_reason: t('librefinance', 'Choose a reason. “Other” needs a note.'),
  }
  const code = error?.response?.data?.error
  return Object.hasOwn(known, code) ? known[code] : financeError(error)
}
