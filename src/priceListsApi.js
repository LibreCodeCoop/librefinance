// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
// Price lists and discount limits of a workspace.
import { t } from '@nextcloud/l10n'
import { financeApi, financeError } from './services/api.js'

const app = 'librefinance_invoicing'
export const readPriceLists = space => financeApi(app, space, '/price-lists')
export const savePriceList = (space, form, list) => form.id
  ? financeApi(app, space, '/price-lists/' + Number(form.id), 'PUT', { expectedRevision: form.revision, list })
  : financeApi(app, space, '/price-lists', 'POST', { list })
export const saveDiscountLimits = (space, limits) => financeApi(app, space, '/discount-limits', 'PUT', { limits })
export const readItemPrice = (space, { itemId, contactId, quantity, on }) => financeApi(app, space, '/item-price?' + new URLSearchParams({ itemId, contactId, quantity, on }))

export function priceListError(error) {
  const known = {
    price_list_not_found: t('librefinance', 'This price list no longer exists.'),
    concurrent_change: t('librefinance', 'This price list changed meanwhile. Close it and open it again.'),
    price_list_limit: t('librefinance', 'This workspace reached the limit of price lists.'),
    invalid_price_list: t('librefinance', 'Give the price list a name.'),
    invalid_price_customers: t('librefinance', 'Choose at least one customer.'),
    invalid_price_period: t('librefinance', 'The end must not be before the start.'),
    invalid_price_rule: t('librefinance', 'Review the prices: each item needs a quantity and a value, once per quantity.'),
  }
  const code = error?.response?.data?.error
  return Object.hasOwn(known, code ?? '') ? known[code] : financeError(error)
}
