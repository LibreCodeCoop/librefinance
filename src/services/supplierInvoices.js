// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { financeApi, financeError } from './api.js'

const api = (spaceId, rest = '', method = 'GET', data = undefined) => financeApi('librefinance', spaceId, '/supplier-invoices' + rest, method, data)

export const supplierInvoices = (spaceId, beforeId = 0) => api(spaceId, '?' + new URLSearchParams({ beforeId }))
export const supplierInvoice = (spaceId, id) => api(spaceId, '/' + id)
export const billSupplierInvoice = (spaceId, id, data) => api(spaceId, '/' + id + '/bill', 'POST', data)
export const originalUrl = (spaceId, id) => generateUrl('/apps/librefinance/api/spaces/' + Number(spaceId) + '/supplier-invoices/' + Number(id) + '/original')
export function importSupplierInvoice(spaceId, file) {
  const form = new FormData()
  form.append('file', file, file.name || 'invoice.xml')
  return api(spaceId, '', 'POST', form)
}

export function supplierInvoiceError(error) {
  return {
    supplier_invoice_format: t('librefinance', 'This file is not the XML of an NF-e or NFC-e.'),
    supplier_invoice_too_large: t('librefinance', 'The file is larger than 2 MB.'),
    supplier_invoice_not_authorized: t('librefinance', 'This file does not show that the tax authority authorized it. Ask the supplier for the authorized XML.'),
    supplier_invoice_test: t('librefinance', 'This invoice was issued in the test environment and has no value.'),
    supplier_invoice_kind: t('librefinance', 'This invoice is not a sale from a supplier: it may be a return, an adjustment or an entry.'),
    supplier_invoice_event: t('librefinance', 'This event does not cancel an invoice.'),
    supplier_invoice_inconsistent: t('librefinance', 'The parts of this file do not agree. Ask the supplier for the original XML.'),
    supplier_invoice_currency: t('librefinance', 'These invoices are in Brazilian reais. This workspace uses another currency.'),
    supplier_invoice_not_found: t('librefinance', 'This invoice was not imported in this workspace.'),
    supplier_invoice_cancelled: t('librefinance', 'The supplier cancelled this invoice.'),
    supplier_invoice_billed: t('librefinance', 'This invoice already has a bill.'),
    invoice_number_conflict: t('librefinance', 'Another bill already has this number.'),
    contact_not_found: t('librefinance', 'Choose the supplier.'),
    invalid_invoice_number: t('librefinance', 'Use letters, numbers and . _ / : - in the number of the bill.'),
  }[error?.response?.data?.error] || financeError(error)
}
