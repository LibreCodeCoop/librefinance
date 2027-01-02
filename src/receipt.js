/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { t } from '@nextcloud/l10n'
import { formatLedgerDate } from './date.js'
import { formatTaxId } from './taxId.js'

/** Blocks of a payment receipt. Every value comes from the server's reading of the posted payment. */
export function receiptBlocks(receipt, { copy = false, money, logoUrl = '' }) {
  const row = (label, value) => value ? [{ type: 'row', label, value }] : []
  const received = receipt.direction === 'received'
  return [
    ...(logoUrl ? [{ type: 'image', src: logoUrl }] : []),
    { type: 'title', text: receipt.issuer.name },
    ...(receipt.issuer.taxId ? [{ type: 'text', text: formatTaxId(receipt.issuer.taxId) }] : []),
    { type: 'line' },
    { type: 'title', text: received ? t('librefinance', 'Payment received') : t('librefinance', 'Payment made') },
    ...(receipt.reversed ? [{ type: 'notice', text: t('librefinance', 'REVERSED PAYMENT - THIS RECEIPT IS NOT VALID') }] : []),
    ...(copy ? [{ type: 'notice', text: t('librefinance', 'COPY') }] : []),
    ...row(t('librefinance', 'Receipt number'), receipt.number || '#' + receipt.journalId),
    ...row(t('librefinance', 'Date'), formatLedgerDate(receipt.paidOn)),
    ...row(received ? t('librefinance', 'From') : t('librefinance', 'Paid to'), receipt.partyName),
    ...row(t('librefinance', 'Customer document'), receipt.partyDocument),
    ...row(t('librefinance', 'Refers to'), receipt.documentNumber),
    ...row(t('librefinance', 'Description'), receipt.description),
    ...row(t('librefinance', 'Payment method'), receipt.paymentMethod),
    { type: 'line' },
    { type: 'total', label: t('librefinance', 'Total'), value: money(receipt.amountMinor, receipt) },
    { type: 'line' },
    { type: 'notice', text: t('librefinance', 'NOT A FISCAL DOCUMENT') },
    ...(receipt.layout.footer ? [{ type: 'text', text: receipt.layout.footer }] : []),
  ]
}
