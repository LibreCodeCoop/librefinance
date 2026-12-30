// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

export const RECORD_TYPES = ['invoice', 'bill', 'receivable', 'payable', 'import']
const valuesOf = check => String(check?.value ?? '').split(',').map(item => item.trim()).filter(Boolean)
const every = test => check => valuesOf(check).length > 0 && valuesOf(check).every(test)
const isNumber = value => /^\d+$/.test(value)

export function flowChecks(t) {
  const operators = [
    { operator: 'is', name: t('librefinance', 'is') },
    { operator: '!is', name: t('librefinance', 'is not') },
  ]
  return [
    { class: 'OCA\\LibreFinance\\Flow\\WorkspaceCheck', name: t('librefinance', 'Financial workspace'), operators,
      placeholder: () => t('librefinance', 'Workspace number, such as 12'), validate: every(isNumber) },
    { class: 'OCA\\LibreFinance\\Flow\\RecordTypeCheck', name: t('librefinance', 'Financial record type'), operators,
      placeholder: () => RECORD_TYPES.join(', '), validate: every(value => RECORD_TYPES.includes(value)) },
    { class: 'OCA\\LibreFinance\\Flow\\CategoryCheck', name: t('librefinance', 'Financial category'), operators,
      placeholder: () => t('librefinance', 'Category number, such as 7'), validate: every(isNumber) },
  ]
}
