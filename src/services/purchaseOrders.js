// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { t } from '@nextcloud/l10n'
import { financeApi, financeError } from './api.js'

const api = (spaceId, path = '', method = 'GET', data = undefined) =>
  financeApi('librefinance', '/spaces/' + spaceId + '/purchase-orders' + path, method, data)

export const purchaseOrders = (spaceId, { beforeId = 0, status = '' } = {}) => api(spaceId, '?' + new URLSearchParams({ beforeId, status }))
export const purchaseOrder = (spaceId, id) => api(spaceId, '/' + id)
export const savePurchaseOrder = (spaceId, id, data) => api(spaceId, id ? '/' + id : '', id ? 'PUT' : 'POST', data)
export const decidePurchaseOrder = (spaceId, id, data) => api(spaceId, '/' + id + '/decision', 'POST', data)
export const receivePurchaseOrder = (spaceId, id, data) => api(spaceId, '/' + id + '/receipts', 'POST', data)
export const undoPurchaseReceipt = (spaceId, id, receiptId, note) => api(spaceId, '/' + id + '/receipts/' + receiptId + '/undo', 'POST', { note })
export const billPurchaseOrder = (spaceId, id, data) => api(spaceId, '/' + id + '/bills', 'POST', data)
export const purchaseSettings = spaceId => financeApi('librefinance', '/spaces/' + spaceId + '/purchase-order-settings')
export const savePurchaseSettings = (spaceId, data) => financeApi('librefinance', '/spaces/' + spaceId + '/purchase-order-settings', 'PUT', data)

export function purchaseError(error) {
  return {
    purchase_approval_limit: t('librefinance', 'This total is above what your role may approve.'),
    purchase_other_approver: t('librefinance', 'Another person has to approve: you requested or changed this order.'),
    purchase_order_not_found: t('librefinance', 'This order does not exist in this workspace.'),
    purchase_order_status: t('librefinance', 'The order is in another step now. Open it again.'),
    purchase_order_in_use: t('librefinance', 'Something already arrived or was billed. Close the order instead.'),
    purchase_line_in_use: t('librefinance', 'What already arrived or was billed cannot be removed or reduced.'),
    purchase_exceeds_order: t('librefinance', 'This goes beyond the order. Confirm the decision and say why.'),
    purchase_note_required: t('librefinance', 'Say why in the note.'),
    purchase_receipt_undone: t('librefinance', 'This receipt was already undone.'),
    invalid_purchase_lines: t('librefinance', 'Check the lines: each one needs a description, whole units and a price.'),
    concurrent_change: t('librefinance', 'Someone changed this order meanwhile. Open it again.'),
    contact_not_found: t('librefinance', 'Choose the supplier.'),
  }[error?.response?.data?.error] || financeError(error)
}
