// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { t } from '@nextcloud/l10n'

/** Server formats behind the single "bank file" choice; the server tells them apart by content. */
export const DETECTED_FORMATS = ['camt053', 'mt940']
export const ALL_FORMATS = ['csv', 'ofx', ...DETECTED_FORMATS]
const CHOICES = ['csv', 'ofx', 'auto']
const EXTENSIONS = {
  csv: ['.csv'], ofx: ['.ofx'],
  auto: ['.xml', '.camt', '.sta', '.mt940', '.940', '.swi', '.txt'],
}
const MEDIA_TYPES = { csv: ['text/csv'], ofx: ['application/x-ofx'], auto: [] }

/** Choices offered on screen for the formats the policy allows. */
export function statementChoices(allowed) {
  if (!Array.isArray(allowed)) return []
  return CHOICES.filter(choice => choice === 'auto'
    ? DETECTED_FORMATS.some(format => allowed.includes(format)) : allowed.includes(choice))
}

export function formatName(choice) {
  return choice === 'auto' ? t('librefinance', 'CAMT.053 or MT940') : choice.toUpperCase()
}

export function acceptedFiles(choice) {
  return [...EXTENSIONS[choice], ...MEDIA_TYPES[choice]]
}

export function maxBytes(choice) {
  return choice === 'auto' ? 2097152 : 262144
}

export function sizeProblem(choice, file) {
  if (file.size && file.size <= maxBytes(choice)) return ''
  return choice === 'auto' ? t('librefinance', 'The file must not be empty or exceed 2 MiB.')
    : t('librefinance', 'The file must not be empty or exceed 256 KiB.')
}

/** Why a chosen file cannot be reviewed, or an empty string. */
export function fileProblem(choice, file) {
  const name = file.name.toLowerCase()
  if (!EXTENSIONS[choice].some(extension => name.endsWith(extension))) {
    return t('librefinance', 'Select a {format} file.', { format: formatName(choice) }, { escape: false, sanitize: false })
  }
  return sizeProblem(choice, file)
}
