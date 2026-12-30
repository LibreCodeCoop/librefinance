/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { t } from '@nextcloud/l10n'
import { documentStatusLabel } from './documentStatus.js'

/** The record of a link such as ?spaceId=5&record=invoice-12, or null. */
export function recordFromSearch(search) {
  const values = new URLSearchParams(search)
  const space = /^[1-9]\d{0,9}$/.exec(values.get('spaceId') || '')
  const match = /^(invoice|obligation)-([1-9]\d{0,9})$/.exec(values.get('record') || '')
  return space && match ? { spaceId: Number(space[0]), record: match[0], type: match[1], id: Number(match[2]) } : null
}

export const recordKind = kind => ({ invoice: t('librefinance', 'Invoice'), bill: t('librefinance', 'Bill'),
  payable: t('librefinance', 'Payable'), receivable: t('librefinance', 'Receivable') })[kind] || kind

const DOCUMENT_STATUS = { open: 'issued', partial: 'partially_paid', settled: 'paid' }
export function recordStatus({ kind, status }) {
  if (status === 'overdue') return t('librefinance', 'Overdue')
  return documentStatusLabel({ kind: ['bill', 'payable'].includes(kind) ? 'bill' : 'invoice', status: DOCUMENT_STATUS[status] || status })
}

/** Other members, for a list of people to choose. */
export const otherPeople = (members, self) => members.filter(member => member.uid !== self)
  .map(member => ({ uid: member.uid, name: member.displayName || member.display_name || member.uid }))
