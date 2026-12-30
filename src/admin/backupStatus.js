/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { n, t } from '@nextcloud/l10n'

const KINDS = {
  backup: () => t('librefinance', 'Last reported backup'),
  'restore-test': () => t('librefinance', 'Last reported restore test'),
}
export const backupKindLabel = kind => KINDS[kind]?.() ?? kind

/**
 * What was reported, never a verdict on the data: LibreFinance cannot check a
 * backup, so no text here says that the data is protected or safe.
 */
export function backupStateLabel(entry) {
  switch (entry.state) {
  case 'missing': return t('librefinance', 'Nothing reported yet')
  case 'failed': return t('librefinance', 'Reported as failed')
  case 'partial': return t('librefinance', 'Reported as incomplete')
  case 'old': return n('librefinance', 'Reported as successful, but more than %n day ago',
    'Reported as successful, but more than %n days ago', entry.maxAgeDays)
  default: return t('librefinance', 'Reported as successful')
  }
}

/** Note card type of a state: only a recent success is not a warning. */
export const backupStateType = state => ({ failed: 'error', reported: 'info' })[state] || 'warning'
