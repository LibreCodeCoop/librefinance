/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { t } from '@nextcloud/l10n'
import { createAllocationAttempts, financeApi, recordStatementLine, statementRecordError } from './api.js'

const APP = 'librefinance_invoicing'

function randomKey(prefix) {
  return prefix + Array.from(globalThis.crypto.getRandomValues(new Uint8Array(16)),
    byte => byte.toString(16).padStart(2, '0')).join('')
}

const taxed = record => Boolean(Number(record.tax_minor) || Number(record.withheld_minor))

/**
 * The document as it is now, confirmed first when it is still a draft (`confirm`). A bank line may be
 * refused as the payment of a taxed document (`recordsLine`), so its draft is never confirmed for it.
 */
export async function openDocument(spaceId, record, confirm = false, recordsLine = false) {
  let detail = await financeApi(APP, spaceId, '/invoices/' + Number(record.id))
  if (confirm && detail.invoice.status === 'draft') {
    if (recordsLine && taxed(detail.invoice)) {
      throw Object.assign(new Error('taxed_draft'), { response: { data: { error: 'taxed_draft' } } })
    }
    // Exactly the revision that was shown; a changed draft is refused.
    await financeApi(APP, spaceId, '/invoices/' + Number(record.id) + '/issue', 'POST',
      { expectedVersion: Number(record.version) })
    detail = await financeApi(APP, spaceId, '/invoices/' + Number(record.id))
  }
  return detail
}

/**
 * Links movements to a document. A posted movement is only linked; a bank line that is not recorded
 * yet is recorded as the payment and reviewed. An unchanged retry after a lost answer keeps its key.
 */
export function createMovementLinker() {
  const allocations = createAllocationAttempts()
  let line = null
  return async function link(spaceId, detail, movement, counterAccountId = 0) {
    const amountMinor = Math.abs(Number(movement.amountMinor))
    if (movement.source === 'journal') {
      return allocations.submit(APP, spaceId, detail.invoice.id,
        { bankAccountId: Number(movement.accountId), journalId: Number(movement.sourceId), amountMinor })
    }
    const fingerprint = JSON.stringify([spaceId, detail.obligationId, movement.sourceId, counterAccountId])
    if (line?.fingerprint !== fingerprint) line = { fingerprint, key: randomKey('stmt:') }
    return recordStatementLine(spaceId, movement.sourceId, { kind: 'payment', operationKey: line.key,
      obligationId: Number(detail.obligationId), counterAccountId: Number(counterAccountId) })
  }
}

/** Undo a link made by mistake; the movement stays. */
export function unlinkMovement(spaceId, invoiceId, allocationId, operationKey) {
  return financeApi(APP, spaceId, '/invoices/' + Number(invoiceId) + '/allocations/' + Number(allocationId) + '/unlink',
    'POST', { operationKey })
}

export const unlinkKey = () => randomKey('unlink:')

/** Closed mapping of link failures to localized messages; bodies are never echoed. */
export function movementLinkError(error) {
  const taken = t('librefinance', 'This movement is already linked to another document.')
  const known = {
    journal_already_claimed: taken,
    journal_already_allocated: taken,
    journal_not_available: t('librefinance', 'This movement was reversed, so it cannot pay a document.'),
    journal_reversed: t('librefinance', 'This movement was reversed, so it cannot pay a document.'),
    invoice_overpayment: t('librefinance', 'The amount is greater than what is open in this document.'),
    invoice_not_issued: t('librefinance', 'This document is not open for payments. Refresh the list.'),
    invoice_concurrent_change: t('librefinance', 'The document changed meanwhile. Close and open it again.'),
    taxed_draft: t('librefinance', 'This draft has taxes. Confirm it first, then link the bank movement.'),
    payment_unlink_unavailable: t('librefinance', 'This payment was made by a charge, a payment batch or straight to the payables account, so it cannot be only unlinked. Reverse it instead.'),
    allocation_not_found: t('librefinance', 'This payment is no longer recorded on the document.'),
    invoice_obligation_unlinked: t('librefinance', 'Historical invoice without a reconciled obligation. Payment associations require explicit reconciliation before continuing.'),
  }
  const code = error?.response?.data?.error
  return typeof code === 'string' && Object.hasOwn(known, code) ? known[code] : statementRecordError(error)
}
