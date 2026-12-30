// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
// Credit limit of a customer.
import { t } from '@nextcloud/l10n'
import { financeApi, financeError } from './services/api.js'

const app = 'librefinance_invoicing'
const path = contactId => '/contacts/' + Number(contactId) + '/credit'
export const readCredit = (space, contactId, invoiceId = 0) => financeApi(app, space, path(contactId) + '?invoiceId=' + Number(invoiceId))
export const saveCredit = (space, contactId, limitMinor, mode) => financeApi(app, space, path(contactId), 'PUT', { limitMinor, mode })
export const approveCredit = (space, contactId, data) => financeApi(app, space, path(contactId) + '/approvals', 'POST', data)

export function creditError(error) {
  const known = {
    reason_required: t('librefinance', 'Give a reason.'),
    credit_exposure_changed: t('librefinance', 'The amounts changed meanwhile. Review them and approve again.'),
    credit_not_exceeded: t('librefinance', 'This sale is within the limit now.'),
  }
  const code = error?.response?.data?.error
  return Object.hasOwn(known, code ?? '') ? known[code] : financeError(error)
}
