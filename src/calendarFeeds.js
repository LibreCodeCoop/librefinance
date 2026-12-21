/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { t } from '@nextcloud/l10n'

/** Select value of a feed: off, calendar or copy:{calendarId}. */
export function calendarTarget(feed) {
  if (feed?.mode === 'copy') return 'copy:' + Number(feed.calendarId || 0)
  return feed?.mode === 'calendar' ? 'calendar' : 'off'
}

/** Human text for the last sync problem of a copied workspace. */
export function calendarErrorLabel(code) {
  switch (code) {
  case 'calendar_not_found':
    return t('librefinance', 'The target calendar no longer exists or is no longer yours. Choose another one.')
  case 'permission_denied':
  case 'module_disabled':
  case 'space_not_found':
    return t('librefinance', 'You no longer have access to this workspace; its events were removed from the calendar.')
  case 'user_unavailable':
    return t('librefinance', 'The account is disabled.')
  default:
    return t('librefinance', 'The last copy to the calendar failed. It will be tried again automatically.')
  }
}
