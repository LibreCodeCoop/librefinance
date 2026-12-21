/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { t } from '@nextcloud/l10n'

/** Labels of the home widgets of workspace members, by widget id. */
export function memberWidgetLabels() {
  return {
    summary: t('librefinance', 'Financial summary'),
    cashflow: t('librefinance', 'Cash movement'),
    bankAccounts: t('librefinance', 'Financial accounts'),
    recentActivity: t('librefinance', 'Recent activity'),
    quickActions: t('librefinance', 'Quick access'),
  }
}

/** Labels of the portal widgets, by widget id. */
export function portalWidgetLabels() {
  return {
    portalSummary: t('librefinance', 'Open balance'),
    portalOpen: t('librefinance', 'Open documents'),
    portalHistory: t('librefinance', 'All documents'),
    portalPayment: t('librefinance', 'My payment details'),
  }
}

/** Portal widgets used until the portal layout is read. */
export const portalDefaultWidgets = [
  { id: 'portalSummary', width: 2, visible: true },
  { id: 'portalOpen', width: 1, visible: true },
  { id: 'portalHistory', width: 1, visible: true },
  { id: 'portalPayment', width: 2, visible: true },
]
