// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
// Quotes of a workspace.
import { t } from '@nextcloud/l10n'
import { financeApi, financeError } from './services/api.js'

const app = 'librefinance_invoicing'
const path = id => '/quotes/' + Number(id)

export const listQuotes = (space, filter, beforeId = 0) => financeApi(app, space, '/quotes?filter=' + encodeURIComponent(filter) + '&beforeId=' + Number(beforeId))
export const readQuote = (space, id, version) => financeApi(app, space, path(id) + (version ? '?version=' + Number(version) : ''))
export const saveQuote = (space, form, quote) => form.id
  ? financeApi(app, space, path(form.id), 'PUT', { expectedRevision: form.revision, quote })
  : financeApi(app, space, '/quotes', 'POST', { quote, number: form.number, template: form.isTemplate })
export const duplicateQuote = (space, id, template) => financeApi(app, space, path(id) + '/duplicate', 'POST', { template })
/** send, versions, cancel or answer. */
export const moveQuote = (space, quote, action, data = {}) => financeApi(app, space, path(quote.id) + '/' + action, 'POST',
  { expectedRevision: quote.revision, ...data })
export const createQuoteLink = (space, id) => financeApi(app, space, path(id) + '/links', 'POST', {})
export const revokeQuoteLink = (space, id, linkId) => financeApi(app, space, path(id) + '/links/' + Number(linkId), 'DELETE')
export const convertQuote = (space, id, data) => financeApi(app, space, path(id) + '/invoice', 'POST', data)

export const quoteStates = {
  draft: t('librefinance', 'Draft'),
  sent: t('librefinance', 'Sent'),
  accepted: t('librefinance', 'Accepted'),
  declined: t('librefinance', 'Declined'),
  expired: t('librefinance', 'Expired'),
  cancelled: t('librefinance', 'Withdrawn'),
}

export function quoteError(error) {
  const known = {
    quote_number_conflict: t('librefinance', 'Another quote already has this number.'),
    quote_concurrent_change: t('librefinance', 'This quote changed meanwhile. Review the latest details and try again.'),
    quote_state_conflict: t('librefinance', 'This quote is in another state now. Review the latest details.'),
    quote_expired: t('librefinance', 'The validity of this quote has passed. Make a new version with a later date.'),
    quote_total_changed: t('librefinance', 'The tax rules changed the total. Edit and save the draft again before sending.'),
    quote_converted: t('librefinance', 'This quote already became an invoice or an order.'),
    quote_link_limit: t('librefinance', 'This quote reached the limit of private links.'),
    quote_links_disabled: t('librefinance', 'The administrator does not allow public links without a password. Record the answer of the customer here instead.'),
    invalid_quote_number: t('librefinance', 'The number uses letters, digits, spaces and . / : _ - only.'),
    invalid_quote_validity: t('librefinance', 'The validity must not end before the date of the quote.'),
    contact_required: t('librefinance', 'Choose a customer.'),
    invoice_number_conflict: t('librefinance', 'Another document already has this number.'),
    invalid_invoice_number: t('librefinance', 'Give the invoice a number.'),
  }
  const code = error?.response?.data?.error
  return Object.hasOwn(known, code ?? '') ? known[code] : financeError(error)
}
