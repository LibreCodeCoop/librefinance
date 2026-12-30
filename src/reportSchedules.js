// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { t } from '@nextcloud/l10n'

const REASONS = {
  space_not_found: () => t('librefinance', 'no access to the workspace'),
  permission_denied: () => t('librefinance', 'no permission for reports'),
  user_unavailable: () => t('librefinance', 'the account is disabled or was removed'),
  saved_report_not_found: () => t('librefinance', 'the report was archived or deleted'),
  recipient_without_email: () => t('librefinance', 'the account has no e-mail address'),
  report_mail_not_sent: () => t('librefinance', 'the e-mail could not be sent, and is not tried again to avoid a second copy'),
  report_file_not_saved: () => t('librefinance', 'the file could not be saved'),
}
export const scheduleReason = code => (REASONS[code] || (() => t('librefinance', 'reports are not available in this workspace')))()

/** A delivery that started and never finished may have arrived: it is shown, never repeated. */
export function deliveryProblem(last) {
  if (!last || last.status === 'sent') return ''
  return last.status === 'sending' ? t('librefinance', 'the delivery was interrupted, and may or may not have arrived')
    : scheduleReason(last.error)
}

/** Schedules that did not deliver, or no longer run. */
export const hasProblem = schedule => Boolean(schedule.stoppedReason)
  || schedule.recipients.some(person => deliveryProblem(person.last))
