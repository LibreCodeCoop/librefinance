// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { t } from '@nextcloud/l10n'
import { businessToday } from './date.js'

/** A confirmed sale or purchase still waiting for money after its due date. */
export function documentOverdue(document, today = businessToday()) {
  return ['issued', 'partially_paid'].includes(document?.status)
    && /^\d{4}-\d{2}-\d{2}$/.test(document.due_on || '') && document.due_on < today
}

/** What the person needs to know about a sale or purchase: is there money to receive or pay? */
export function documentStatusLabel(document) {
  const purchase = document?.kind === 'bill'
  if (documentOverdue(document)) return t('librefinance', 'Overdue')
  return ({
    draft: t('librefinance', 'Draft'),
    issued: purchase ? t('librefinance', 'To pay') : t('librefinance', 'To receive'),
    partially_paid: purchase ? t('librefinance', 'Partly paid') : t('librefinance', 'Partly received'),
    paid: purchase ? t('librefinance', 'Paid') : t('librefinance', 'Received'),
    removed: t('librefinance', 'Removed'),
    cancelled: t('librefinance', 'Cancelled'),
    archived: t('librefinance', 'Archived (deleted in the source)'),
  })[document?.status] || document?.status
}

export function documentStatusClass(document) {
  if (documentOverdue(document)) return 'lf-state-error'
  return ({ paid: 'lf-state-good', issued: 'lf-state-warning', partially_paid: 'lf-state-warning' })[document?.status] || ''
}
