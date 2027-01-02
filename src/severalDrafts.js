/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { t } from '@nextcloud/l10n'

/** How many drafts one request takes; the server has the same limit. */
export const MAX_DRAFTS = 50

/** What the server needs of each ticked draft: the revision that was shown to the user. */
export function draftRows(drafts, chosen) {
  return drafts.filter(draft => chosen.has(Number(draft.id)))
    .map(draft => ({ id: Number(draft.id), expectedVersion: Number(draft.version) }))
}

export function draftRefusal(code) {
  return {
    invoice_concurrent_change: t('librefinance', 'This draft changed since the list was read. Review it and try again.'),
    invoice_not_draft: t('librefinance', 'This document is no longer a draft.'),
    invoice_has_dependents: t('librefinance', 'This document has linked records and cannot be removed.'),
    invalid_invoice_period: t('librefinance', 'The due date would be before the issue date of this draft.'),
    contact_required: t('librefinance', 'Choose the contact of this draft first.'),
  }[code] || t('librefinance', 'This draft could not be changed. Open it to review.')
}
