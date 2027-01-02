// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { t } from '@nextcloud/l10n'
import { flowChecks } from './checks.js'

// Nextcloud Flow shows a condition only after its app registers it here.
for (const check of flowChecks(t)) window.OCA?.WorkflowEngine?.registerCheck(check)
