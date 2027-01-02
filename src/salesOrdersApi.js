// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
// Sales orders of a workspace.
import { t } from '@nextcloud/l10n'
import { financeApi } from './services/api.js'
import { quoteError } from './quotesApi.js'

const app = 'librefinance_invoicing'
const path = id => '/sales-orders/' + Number(id)

export const listOrders = (space, filter, beforeId = 0) => financeApi(app, space, '/sales-orders?filter=' + encodeURIComponent(filter) + '&beforeId=' + Number(beforeId))
export const readOrder = (space, id) => financeApi(app, space, path(id))
export const saveOrder = (space, form, order) => form.id
  ? financeApi(app, space, path(form.id), 'PUT', { expectedRevision: form.revision, order })
  : financeApi(app, space, '/sales-orders', 'POST', { order, number: form.number })
export const orderFromQuote = (space, quoteId) => financeApi(app, space, '/quotes/' + Number(quoteId) + '/order', 'POST', {})
/** deliveries, deliveries/{id}/undo, invoices or finish. */
export const moveOrder = (space, order, action, data = {}) => financeApi(app, space, path(order.id) + '/' + action, 'POST',
  { expectedRevision: order.revision, ...data })
export const acceptExcess = (space, id, invoiceId, reason) => financeApi(app, space, path(id) + '/invoices/' + Number(invoiceId) + '/excess', 'POST', { reason })

export const orderStatuses = {
  open: t('librefinance', 'Open order'),
  closed: t('librefinance', 'Closed'),
  cancelled: t('librefinance', 'Withdrawn'),
}

export function orderError(error) {
  const known = {
    order_number_conflict: t('librefinance', 'Another order already has this number.'),
    order_concurrent_change: t('librefinance', 'This order changed meanwhile. Review the latest details and try again.'),
    order_not_open: t('librefinance', 'This order is closed.'),
    order_has_events: t('librefinance', 'This order already has a delivery or an invoice.'),
    order_quantity_exceeded: t('librefinance', 'The quantity is more than what is left of the order.'),
    invalid_order_quantity: t('librefinance', 'Enter whole quantities, at least one above zero.'),
    invalid_order_date: t('librefinance', 'The delivery date must not be before the order date.'),
    invalid_order_number: t('librefinance', 'The number uses letters, digits, spaces and . / : _ - only.'),
    reason_required: t('librefinance', 'Give a reason.'),
  }
  const code = error?.response?.data?.error
  return Object.hasOwn(known, code ?? '') ? known[code] : quoteError(error)
}
