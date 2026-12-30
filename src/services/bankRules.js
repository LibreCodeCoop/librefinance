// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { t } from '@nextcloud/l10n'
import { financeApi, financeError } from './api.js'

const MODULE = 'librefinance_banking'

export const bankRules = spaceId => financeApi(MODULE, spaceId, '/bank-rules')
export const saveBankRule = (spaceId, id, rule) => financeApi(MODULE, spaceId, '/bank-rules' + (id ? '/' + id : ''),
  id ? 'PUT' : 'POST', rule)
export const deleteBankRule = (spaceId, id) => financeApi(MODULE, spaceId, '/bank-rules/' + id, 'DELETE')
export const testBankRule = (spaceId, conditions) => financeApi(MODULE, spaceId, '/bank-rules/test', 'POST', conditions)
export const bankSuggestion = async (spaceId, transactionId) =>
  (await financeApi(MODULE, spaceId, '/transactions/' + transactionId + '/suggestion')).suggestion

export function bankRuleError(error) {
  const known = {
    bank_rule_not_found: t('librefinance', 'This rule was deleted. Open the rules again.'),
    bank_rule_too_broad: t('librefinance', 'Give the rule a text or an amount to look for.'),
    bank_rule_without_suggestion: t('librefinance', 'Choose the category or the contact the rule suggests.'),
    bank_rule_limit: t('librefinance', 'This workspace already has 200 rules. Delete one first.'),
    invalid_bank_rule: t('librefinance', 'Check the text (at least two characters) and the amounts of the rule.'),
  }
  const code = error?.response?.data?.error
  return Object.hasOwn(known, code) ? known[code] : financeError(error)
}
