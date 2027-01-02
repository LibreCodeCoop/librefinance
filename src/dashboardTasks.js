/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { n, t } from '@nextcloud/l10n'

/** Days ahead the server accepts, as select options. */
export const daysAheadOptions = () => [0, 3, 7, 15, 30].map(days => ({
  value: days,
  label: days === 0 ? t('librefinance', 'Only overdue and due today')
    : n('librefinance', 'Up to %n day ahead', 'Up to %n days ahead', days),
}))

/** The request that saves the current choice, with one change applied. */
export function dashboardTasksPayload(settings, change = {}) {
  const { spaceId, enabled, ...options } = change
  const chosen = settings.spaces.filter(s => s.spaceId === spaceId ? enabled : s.enabled)
  return {
    spaceIds: chosen.map(s => s.spaceId),
    showAmounts: settings.showAmounts,
    daysAhead: settings.daysAhead,
    ...options,
  }
}
