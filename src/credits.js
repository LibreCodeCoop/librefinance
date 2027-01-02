/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { t } from '@nextcloud/l10n'
import { documentOpen } from './movementLinks.js'

/** Issued documents a credit may settle: same contact and direction, with something open. */
export function creditTargets(invoices, credit) {
  return (invoices || []).filter(invoice => invoice.kind === credit.kind
    && Number(invoice.contact_id) === Number(credit.contactId) && invoice.currency === credit.currency
    && ['issued', 'partially_paid'].includes(invoice.status) && documentOpen(invoice) > 0)
}

/** Only one of the two documents is in the ledger since its issue: the other needs a result account. */
export function creditNeedsAccount(credit, target) {
  return target === null ? credit.journalId === null
    : (credit.journalId === null) !== (target.accrual?.journalId == null)
}

/** Closed mapping of credit failures; anything else keeps the generic message. */
export function creditError(code) {
  return {
    credit_exceeds_invoice: t('librefinance', 'Credit notes cannot exceed the total of the document.'),
    credit_exceeds_available: t('librefinance', 'There is not that much credit available.'),
    credit_exceeds_open_amount: t('librefinance', 'The amount is more than what is open in that document.'),
    credit_too_small: t('librefinance', 'The amount is too small to divide the taxes of this document.'),
    credit_before_document: t('librefinance', 'The date cannot be before the date of the document or of the credit note.'),
    credit_in_use: t('librefinance', 'This credit was used in another document or refunded. Undo that first.'),
    credit_void: t('librefinance', 'This credit note was voided.'),
    credit_basis_changed: t('librefinance', 'The document was posted to the ledger in another way since then. It cannot be undone here.'),
    accrual_not_posted: t('librefinance', 'This document still waits to be posted to the ledger. Post it first.'),
    invoice_has_credit_notes: t('librefinance', 'A credit note depends on this amount. Void it first.'),
    invoice_tax_allocation_required: t('librefinance', 'This document has taxes and was not posted at its issue, so this cannot be recorded automatically.'),
    payment_account_not_found: t('librefinance', 'Choose an active account.'),
    invalid_payment_counterpart: t('librefinance', 'Choose the account of the category of the document.'),
    fiscal_period_closed: t('librefinance', 'The accounting period of this date is closed.'),
    advance_account_incompatible: t('librefinance', 'Choose an active liability account for customers or asset account for suppliers.'),
    contact_required: t('librefinance', 'The document has no contact.'),
    concurrent_change: t('librefinance', 'The document changed meanwhile. Close and open it again.'),
    invoice_concurrent_change: t('librefinance', 'The document changed meanwhile. Close and open it again.'),
    invalid_reason: t('librefinance', 'Give a reason of up to 255 characters.'),
  }[code] || ''
}
