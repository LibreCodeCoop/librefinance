/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { t } from '@nextcloud/l10n'

const REPOSITORY = 'https://github.com/LibreCodeCoop/librefinance'

/** Public addresses of the project. They are only opened when the person follows a link. */
export const PROJECT_LINKS = Object.freeze({
  source: REPOSITORY,
  documentation: REPOSITORY + '/tree/main/docs',
  license: REPOSITORY + '/blob/main/LICENSE',
  issues: REPOSITORY + '/issues',
  backup: REPOSITORY + '/blob/main/docs/BACKUP.md',
  security: REPOSITORY + '/blob/main/SECURITY.md',
  developer: 'https://librecode.coop',
  professional: 'https://librecode.coop/contato/',
})

const DATABASES = { sqlite: 'SQLite', sqlite3: 'SQLite', mysql: 'MySQL/MariaDB', pgsql: 'PostgreSQL', oci: 'Oracle' }

/**
 * Plain text for a bug report: versions and browser only. Built from a closed
 * list of fields, so a new field of the server never gets copied by accident.
 */
export function technicalDetails(about, userAgent = '') {
  return [
    'LibreFinance: ' + about.version,
    ...(about.extensions || []).map(e => e.id + ': ' + e.version),
    'Nextcloud: ' + about.nextcloudVersion,
    about.phpVersion ? 'PHP: ' + about.phpVersion : '',
    about.database ? 'Database: ' + (DATABASES[about.database] || about.database) : '',
    userAgent ? 'Browser: ' + userAgent : '',
  ].filter(Boolean).join('\n')
}

/** Ways to get help from the project, each with its own destination. The administrator may hide paid services. */
export const helpPaths = ({ paidServices = true } = {}) => [
  { key: 'usage', title: t('librefinance', 'Questions about use'), href: PROJECT_LINKS.documentation,
    text: t('librefinance', 'Start with the documentation. If it does not answer, ask in a public issue of the project.'),
    action: t('librefinance', 'Open the documentation') },
  { key: 'bug', title: t('librefinance', 'Report a problem'), href: PROJECT_LINKS.issues,
    text: t('librefinance', 'Search the known issues first. Then describe what you did, what you expected and what happened, with the technical details below.'),
    action: t('librefinance', 'Open the issue list') },
  { key: 'security', title: t('librefinance', 'Report a security problem'), href: PROJECT_LINKS.security,
    text: t('librefinance', 'Never describe a security problem in a public issue. Follow the private process of the security policy.'),
    action: t('librefinance', 'Open the security policy') },
  ...(paidServices ? [{ key: 'professional', title: t('librefinance', 'Professional support'), href: PROJECT_LINKS.professional,
    text: t('librefinance', 'LibreCode, the cooperative that develops LibreFinance, offers professional support.'),
    action: t('librefinance', 'Contact LibreCode') }] : []),
]
