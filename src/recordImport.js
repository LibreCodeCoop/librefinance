// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { t } from '@nextcloud/l10n'

export const MAX_BYTES = 1048576
export const BATCH = 100

// What can be done with a row. The value of an update names the record it replaces.
export function rowActions(row, kind) {
  if (row.status === 'invalid') return []
  const actions = [{ value: 'skip', label: t('librefinance', 'Skip') }]
  if (row.status === 'new') return [{ value: 'create', label: t('librefinance', 'Create') }, ...actions]
  for (const match of row.matches) {
    if (match.changes.length) {
      actions.push({ value: 'update:' + match.id,
        label: t('librefinance', 'Update {name}', { name: match.name }, { escape: false, sanitize: false }) })
    }
  }
  // Two items cannot have the same code, and an imported row already has its record.
  if (row.status === 'duplicate' && kind === 'contacts') {
    actions.push({ value: 'create', label: t('librefinance', 'Create anyway') })
  }
  return actions
}

// New rows are created; anything that looks like an existing record waits for the person's choice.
export const defaultAction = row => (row.status === 'new' ? 'create' : 'skip')

export function decision(row, action) {
  if (action.startsWith('update:')) {
    const match = row.matches.find(item => item.id === Number(action.slice(7)))
    return { row: row.row, action: 'update', id: match.id, fingerprint: match.fingerprint }
  }
  return action === 'create' ? { row: row.row, action, seen: row.matches.map(match => match.id) } : { row: row.row, action }
}

// Update every look-alike that has one record to update; the others stay as they are.
export function updateAll(rows, actions) {
  const next = { ...actions }
  for (const row of rows) {
    const changed = row.matches.filter(match => match.changes.length)
    if (row.status !== 'invalid' && changed.length === 1) next[row.row] = 'update:' + changed[0].id
  }
  return next
}

export function batches(rows, actions) {
  const decisions = rows.filter(row => row.status !== 'invalid').map(row => decision(row, actions[row.row] ?? defaultAction(row)))
  const out = []
  for (let i = 0; i < decisions.length; i += BATCH) out.push(decisions.slice(i, i + BATCH))
  return out
}

export function sheetProblem(code) {
  const known = {
    sheet_not_csv: t('librefinance', 'This is not a CSV file. In your spreadsheet program, use “Save as” and choose CSV.'),
    sheet_empty: t('librefinance', 'The file has no rows below the headings.'),
    sheet_too_large: t('librefinance', 'The file is larger than 1 MiB. Split it into smaller files.'),
    sheet_too_many_rows: t('librefinance', 'The file has more than 2000 rows. Split it into smaller files.'),
    sheet_too_many_columns: t('librefinance', 'The file has more than 80 columns.'),
    sheet_cell_too_long: t('librefinance', 'A cell has more than 5000 characters.'),
    sheet_changed: t('librefinance', 'The file changed after the preview. Choose it again.'),
    invalid_sheet_mapping: t('librefinance', 'Each column can fill only one field.'),
  }
  return Object.hasOwn(known, code) ? known[code] : null
}

export function rowProblem(code) {
  const known = {
    required: t('librefinance', 'is missing'),
    number_lost_digits: t('librefinance', 'lost digits in the spreadsheet; format the column as text and fill it in again'),
    required_custom_field: t('librefinance', 'A required custom field is missing.'),
    sku_conflict: t('librefinance', 'Another item already has this code.'),
    record_changed: t('librefinance', 'The record changed after the preview. Preview again.'),
    record_appeared: t('librefinance', 'A similar record was created after the preview. Preview again.'),
    record_not_matched: t('librefinance', 'The record to update was not found. Preview again.'),
    concurrent_change: t('librefinance', 'Another change happened at the same time. Import again to continue.'),
    currency_mismatch: t('librefinance', 'The item uses another currency.'),
    invalid_name: t('librefinance', 'The name is not valid.'),
    invalid_email: t('librefinance', 'The email is not valid.'),
    invalid_tax_id: t('librefinance', 'The tax ID is not valid.'),
    invalid_sku: t('librefinance', 'The code accepts letters, numbers, dots, hyphens and underscores, up to 48 characters.'),
    invalid_contact_profile: t('librefinance', 'A detail such as the website, the country or the address is not valid.'),
  }
  return Object.hasOwn(known, code) ? known[code] : t('librefinance', 'The value is not valid.')
}

export function fileBase64(file) {
  return new Promise((resolve, reject) => {
    const reader = new FileReader()
    reader.onload = () => resolve(String(reader.result).split(',')[1] ?? '')
    reader.onerror = () => reject(reader.error)
    reader.readAsDataURL(file)
  })
}
