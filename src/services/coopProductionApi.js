// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
// Client of the optional cooperative production module
// (librefinance_coop_production). Every call goes through financeApi(): the
// module's own routes under /apps/librefinance_coop_production/api/spaces/{id},
// with the Nextcloud request token (@nextcloud/axios) and the selected
// financial context. The PHP module gate stays authoritative.

import { businessDateOf, businessToday } from '../date.js'
import { t } from '@nextcloud/l10n'
import { financeApi, financeError } from './api.js'
import { neutralizeCsvText } from '../reportCsv.js'

export const COOP_PRODUCTION_APP = 'librefinance_coop_production'
/** Optional apps that take over screens of the module, listed by its capabilities. */
export const COOP_LIBRECODE_APP = 'librefinance_coop_librecode'
export const COOP_KIMAI_APP = 'librefinance_kimai'
const MAPPING_SOURCES = Object.freeze(['csv', 'kimai'])
const capabilityKey = /^[a-z0-9_]{1,32}$/

const competencePattern = /^[0-9]{4}-(0[1-9]|1[0-2])$/

function invalid() {
  return new Error(t('librefinance', 'Invalid financial request'))
}
function competence(value) {
  if (typeof value !== 'string' || !competencePattern.test(value)) throw invalid()
  return value
}
function id(value) {
  const number = Number(value)
  if (!Number.isSafeInteger(number) || number < 1) throw invalid()
  return number
}

/** True for a worked month in the canonical YYYY-MM form. */
export function isCompetence(value) {
  return typeof value === 'string' && competencePattern.test(value)
}

/** The month before today's month (workspace calendar), the usual competence being closed. */
export function previousCompetence(today = businessToday()) {
  const day = typeof today === 'string' ? today : businessDateOf(Math.floor(today.getTime() / 1000))
  const year = Number(day.slice(0, 4))
  const month = Number(day.slice(5, 7)) - 1 // 0-based: the previous month, 1-based
  return month === 0 ? (year - 1) + '-12' : year + '-' + String(month).padStart(2, '0')
}

/**
 * Which app serves each screen, from the module's capabilities. null (a module
 * without the capabilities route, or a failed read) keeps the module's own
 * routes and every screen, as before the optional apps existed.
 */
export function coopRouting(capabilities = null) {
  const known = capabilities !== null && typeof capabilities === 'object' && !Array.isArray(capabilities)
  const list = value => Array.isArray(value) ? value.filter(item => typeof item === 'string' && capabilityKey.test(item)) : []
  const settings = known && Array.isArray(capabilities.settings) ? capabilities.settings : []
  const screens = key => {
    const entry = settings.find(item => item?.key === key)
    return entry ? list(entry.capabilities) : []
  }
  const librecode = screens('librecode')
  const kimai = screens('kimai')
  const models = known ? list(capabilities.models) : null
  return Object.freeze({
    known,
    overrides: librecode.includes('overrides') ? COOP_LIBRECODE_APP : COOP_PRODUCTION_APP,
    sectorContacts: librecode.includes('sector_contacts') ? COOP_LIBRECODE_APP : COOP_PRODUCTION_APP,
    kimaiConnection: kimai.includes('connection') ? COOP_KIMAI_APP : COOP_PRODUCTION_APP,
    kimaiLinks: kimai.includes('links') ? COOP_KIMAI_APP : COOP_PRODUCTION_APP,
    kimaiCustomers: kimai.includes('customers') ? COOP_KIMAI_APP : COOP_PRODUCTION_APP,
    hoursSources: known ? list(capabilities.hoursSources) : [...MAPPING_SOURCES],
    // Overrides and sector contacts only matter to the revenue distribution model.
    revenueModel: models === null || models.includes('revenue_distribution'),
  })
}

/** Display label of an hours or contract source id: unknown sources show their id. */
export function hoursSourceLabel(source) {
  if (source === 'csv') return 'CSV'
  if (source === 'kimai') return 'Kimai'
  if (source === 'manual') return t('librefinance', 'Manual')
  return source === null || source === undefined || source === '' ? '—' : String(source)
}

// A Kimai customer of the connector app in the module's customer mapping shape.
function kimaiCustomerMapping(customer) {
  return {
    id: customer.id, source: 'kimai', externalId: customer.kimaiCustomerId,
    externalName: customer.kimaiCustomerName ?? null, contactId: customer.contactId,
    updatedBy: customer.updatedBy, updatedAt: customer.updatedAt,
  }
}

/**
 * Bound client of one workspace. Arguments are validated before any request.
 * `routing` returns the current coopRouting(): screens taken over by an
 * optional app call that app's routes, everything else the module's.
 */
export function coopProductionApi(spaceId, routing = () => coopRouting(null)) {
  const call = (route, method = 'GET', data) => financeApi(COOP_PRODUCTION_APP, spaceId, route, method, data)
  const callApp = (app, route, method = 'GET', data) => financeApi(app, spaceId, route, method, data)
  const query = value => value ? '?competence=' + competence(value) : ''
  const viaKimai = screen => routing()[screen] === COOP_KIMAI_APP
  const mappingSource = source => {
    if (!MAPPING_SOURCES.includes(source)) throw invalid()
    return source
  }
  return {
    capabilities: () => call('/capabilities'),
    settings: () => call('/settings'),
    saveSettings: body => call('/settings', 'PUT', body),
    publicationSettings: () => call('/settings/publication'),
    savePublicationSettings: body => call('/settings/publication', 'PUT', body),
    kimai: () => viaKimai('kimaiConnection') ? callApp(COOP_KIMAI_APP, '/connection') : call('/kimai'),
    saveKimai: body => viaKimai('kimaiConnection')
      ? callApp(COOP_KIMAI_APP, '/connection', 'PUT', body) : call('/kimai', 'PUT', body),
    kimaiLinks: () => viaKimai('kimaiLinks') ? callApp(COOP_KIMAI_APP, '/links') : call('/kimai/links'),
    linkKimai: (memberId, kimaiUser) => {
      const body = { kimaiUser: kimaiUser === '' ? null : kimaiUser }
      return viaKimai('kimaiLinks')
        ? callApp(COOP_KIMAI_APP, '/members/' + id(memberId) + '/link', 'PUT', body)
        : call('/members/' + id(memberId) + '/kimai', 'PUT', body)
    },
    members: (month = null) => call('/members' + query(month)),
    member: memberId => call('/members/' + id(memberId)),
    // Optional link to the cooperado's Nextcloud account; empty removes it.
    linkMemberUser: (memberId, userId) => call('/members/' + id(memberId) + '/user', 'PUT',
      { userId: typeof userId === 'string' && userId.trim() !== '' ? userId.trim() : null }),
    createMember: body => call('/members', 'POST', body),
    addMemberVersion: (memberId, body) => call('/members/' + id(memberId) + '/versions', 'POST', body),
    hours: month => call('/hours/' + competence(month)),
    importHoursCsv: (month, csv) => call('/hours/' + competence(month) + '/csv', 'POST', { csv: String(csv) }),
    importHoursKimai: (month, contracted = true) => call('/hours/' + competence(month) + '/kimai', 'POST',
      { contracted: Boolean(contracted) }),
    saveContracted: (month, contracts) => call('/hours/' + competence(month) + '/contracted', 'PUT', { contracts }),
    // With the Kimai connector the Kimai mappings are its customers; the CSV ones stay in the module.
    customerMappings: (source = null) => {
      if (source !== null) mappingSource(source)
      if (!viaKimai('kimaiCustomers')) return call('/customer-mappings' + (source === null ? '' : '?source=' + source))
      return Promise.all([
        source === 'kimai' ? { mappings: [] } : call('/customer-mappings?source=csv'),
        source === 'csv' ? { customers: [] } : callApp(COOP_KIMAI_APP, '/customers'),
      ]).then(([csv, kimai]) => ({ mappings: [...csv.mappings, ...kimai.customers.map(kimaiCustomerMapping)] }))
    },
    saveCustomerMapping: body => {
      if (body?.source !== 'kimai' || !viaKimai('kimaiCustomers')) return call('/customer-mappings', 'PUT', body)
      return callApp(COOP_KIMAI_APP, '/customers', 'PUT', {
        kimaiCustomerId: body.externalId, contactId: body.contactId, kimaiCustomerName: body.externalName || null,
      }).then(kimaiCustomerMapping)
    },
    // Mapping ids are per app: the source says which app holds the mapping.
    deleteCustomerMapping: (mappingId, source = 'csv') => mappingSource(source) === 'kimai' && viaKimai('kimaiCustomers')
      ? callApp(COOP_KIMAI_APP, '/customers/' + id(mappingId), 'DELETE')
      : call('/customer-mappings/' + id(mappingId), 'DELETE'),
    overrides: () => callApp(routing().overrides, '/overrides'),
    saveOverride: body => callApp(routing().overrides, '/overrides', 'PUT', body),
    deleteOverride: overrideId => callApp(routing().overrides, '/overrides/' + id(overrideId), 'DELETE'),
    sectorContacts: () => callApp(routing().sectorContacts,
      routing().sectorContacts === COOP_LIBRECODE_APP ? '/sector-contacts' : '/settings/sector-contacts'),
    // Replaces the whole list: a row left out is removed.
    saveSectorContacts: rows => {
      if (!Array.isArray(rows)) throw invalid()
      const sectorContacts = rows.map(row => ({
        taxId: String(row?.taxId ?? '').trim(), sector: String(row?.sector ?? '').trim(), contactId: id(row?.contactId),
      }))
      return callApp(routing().sectorContacts,
        routing().sectorContacts === COOP_LIBRECODE_APP ? '/sector-contacts' : '/settings/sector-contacts',
        'PUT', { sectorContacts })
    },
    runs: (month = null) => call('/runs' + query(month)),
    run: runId => call('/runs/' + id(runId)),
    statement: (runId, memberId) => call('/runs/' + id(runId) + '/members/' + id(memberId)),
    calculate: month => call('/competences/' + competence(month) + '/runs', 'POST'),
    approve: (runId, supersede = false) => call('/runs/' + id(runId) + '/approve', 'POST', { supersede: Boolean(supersede) }),
    publications: runId => call('/runs/' + id(runId) + '/publication'),
    publish: runId => call('/runs/' + id(runId) + '/publish', 'POST'),
    unpublish: (runId, reason) => {
      const text = String(reason ?? '').trim()
      if (text === '') throw invalid()
      return call('/runs/' + id(runId) + '/unpublish', 'POST', { reason: text })
    },
    importClosings: body => call('/closings/import', 'POST', body),
    // A draft LibreFinance payment batch of the members' open production bills of a published run.
    paymentBatchPreview: runId => call('/runs/' + id(runId) + '/payment-batch/preview'),
    createPaymentBatch: (runId, { connectionId, counterAccountId, scheduledAt, description = '',
      bankScheduling = false, excludeWithoutDestination = false, again = false } = {}) => {
      if (!Number.isSafeInteger(scheduledAt) || scheduledAt <= 0) throw invalid()
      return call('/runs/' + id(runId) + '/payment-batch', 'POST', {
        connectionId: id(connectionId), counterAccountId: id(counterAccountId), scheduledAt,
        description: String(description ?? '').trim(), bankScheduling: Boolean(bankScheduling),
        excludeWithoutDestination: Boolean(excludeWithoutDestination), again: Boolean(again),
      })
    },
  }
}

/** Members listed by a refused payment batch (`members_without_destination`), never the raw body. */
export function membersWithoutDestination(error) {
  const rows = error?.response?.data?.members
  if (error?.response?.data?.error !== 'members_without_destination' || !Array.isArray(rows)) return []
  return rows.filter(row => row && Number.isSafeInteger(row.memberId) && Number.isSafeInteger(row.contactId))
    .slice(0, 1000)
    .map(row => ({ memberId: row.memberId, contactId: row.contactId, name: typeof row.name === 'string' ? row.name : '' }))
}

/**
 * Body of a historical closings import from an uploaded file: JSON files carry
 * `closings` (an array, or an object with `closings`), anything else is CSV.
 */
export function closingsImportBody(source, fileName, text, { competence: month = '', externalKey = '' } = {}) {
  const body = { source: String(source).trim() }
  if (/\.json$/i.test(String(fileName))) {
    let parsed
    try {
      parsed = JSON.parse(text)
    } catch {
      throw new Error(t('librefinance', 'The file is not valid JSON.'))
    }
    const closings = Array.isArray(parsed) ? parsed : parsed?.closings
    if (!Array.isArray(closings)) throw new Error(t('librefinance', 'The JSON file must contain a list of closings.'))
    body.closings = closings
    return body
  }
  body.csv = String(text)
  if (month) body.competence = competence(month)
  if (String(externalKey).trim()) body.externalKey = String(externalKey).trim()
  return body
}

const messages = {
  module_disabled: () => t('librefinance', 'The cooperative production module is disabled in this workspace.'),
  permission_denied: () => t('librefinance', 'Only workspace managers can use cooperative production.'),
  run_not_found: () => t('librefinance', 'Run not found. Refresh the list.'),
  member_not_found: () => t('librefinance', 'Member not found.'),
  member_conflict: () => t('librefinance', 'This contact or tax ID is already a member.'),
  version_not_after_latest: () => t('librefinance', 'New terms must start after the latest terms of the member.'),
  concurrent_change: () => t('librefinance', 'Someone else changed this competence at the same time. Refresh and try again.'),
  competence_closed: () => t('librefinance', 'The competence is closed by an approved run.'),
  run_blocked: () => t('librefinance', 'A blocked run cannot be approved. Resolve the blockers and calculate again.'),
  run_already_approved: () => t('librefinance', 'This run is already approved.'),
  run_superseded: () => t('librefinance', 'This run was superseded by a newer run.'),
  inputs_changed: () => t('librefinance', 'The financial data changed since the calculation. Calculate the competence again before approving.'),
  competence_already_approved: () => t('librefinance', 'The competence already has an approved run. Confirm the replacement to supersede it.'),
  import_conflict: () => t('librefinance', 'A closing with the same key and different content was already imported.'),
  over_appropriated: () => t('librefinance', 'A receipt would be distributed beyond its face value across competences.'),
  run_not_approved: () => t('librefinance', 'Only approved runs can be published.'),
  run_imported: () => t('librefinance', 'Imported historical closings are not published.'),
  competence_already_published: () => t('librefinance', 'Another run of this competence is published. Withdraw that publication first.'),
  tax_year_boundary: () => t('librefinance', 'The payment date falls in another tax year than the worked month. Publication is refused.'),
  invoice_not_cancellable: () => t('librefinance', 'A bill of this publication was already paid or settled and cannot be voided.'),
  invoice_has_dependents: () => t('librefinance', 'A bill of this publication has allocations and cannot be voided.'),
  invoice_number_conflict: () => t('librefinance', 'A bill number of this publication is already used.'),
  fiscal_period_closed: () => t('librefinance', 'The fiscal period is closed.'),
  publication_not_configured: () => t('librefinance', 'Configure the publication settings first.'),
  invalid_tax_id: () => t('librefinance', 'The CPF or CNPJ is invalid.'),
  invalid_competence: () => t('librefinance', 'The competence must be a month in the form YYYY-MM.'),
  settings_not_configured: () => t('librefinance', 'Save the production settings first.'),
  overlapping_category_roles: () => t('librefinance', 'A category has more than one role, or sits inside the category of another role.'),
  kimai_token_required: () => t('librefinance', 'Changing the Kimai address requires the API token again.'),
  kimai_not_configured: () => t('librefinance', 'Configure the Kimai connection first.'),
  kimai_user_conflict: () => t('librefinance', 'This Kimai user is already linked to another member.'),
  kimai_request_failed: () => t('librefinance', 'Kimai did not respond.'),
  kimai_unauthorized: () => t('librefinance', 'Kimai refused the API token.'),
  kimai_invalid_response: () => t('librefinance', 'Kimai answered in an unexpected format.'),
  kimai_too_many_pages: () => t('librefinance', 'Kimai returned too many pages of timesheets.'),
  invalid_import: () => t('librefinance', 'The file has errors. Nothing was imported.'),
  core_read_api_unavailable: () => t('librefinance', 'This LibreFinance version cannot provide data to the module.'),
  core_bill_api_unavailable: () => t('librefinance', 'This LibreFinance version cannot create bills for the module.'),
  publication_not_found: () => t('librefinance', 'Publication not found.'),
  override_not_found: () => t('librefinance', 'Override not found.'),
  mapping_not_found: () => t('librefinance', 'Customer mapping not found.'),
  contact_not_found: () => t('librefinance', 'Contact not found or inactive.'),
  category_not_found: () => t('librefinance', 'Category not found.'),
  production_model_unavailable: () => t('librefinance', 'The production model configured for this workspace is not installed or not enabled.'),
  kimai_managed_by_connector: () => t('librefinance', 'The Kimai connector app manages these Kimai settings. Refresh the page.'),
  user_not_found: () => t('librefinance', 'Nextcloud account not found.'),
  member_user_conflict: () => t('librefinance', 'This Nextcloud account is already linked to another member.'),
  librecode_managed_by_app: () => t('librefinance', 'The LibreCode production app manages these settings. Refresh the page.'),
  run_not_published: () => t('librefinance', 'Publish the run before preparing its payment batch.'),
  members_without_destination: () => t('librefinance', 'Some members have no Pix key or bank account. Register them or leave them out of the batch.'),
  payment_batch_empty: () => t('librefinance', 'No open production bill has a payment destination: there is nothing to pay.'),
  payment_batch_in_progress: () => t('librefinance', 'A payment batch of this run is being prepared. Try again in a few minutes.'),
  payees_read_required: () => t('librefinance', 'You may not read payment destinations, so you cannot prepare this batch.'),
  payable_in_other_batch: () => t('librefinance', 'A bill of this run is already in another payment batch. Cancel that batch first.'),
  payable_not_open: () => t('librefinance', 'A bill of this run is no longer open. Refresh the preview.'),
  connection_not_found: () => t('librefinance', 'Bank connection not found.'),
  payments_unsupported: () => t('librefinance', 'This bank connection cannot send payments.'),
  payment_capability_unsupported: () => t('librefinance', 'The bank of this connection does not support the payment method of a member.'),
  payment_counter_account_required: () => t('librefinance', 'Choose the account that the payments settle.'),
  payment_provider_unavailable: () => t('librefinance', 'The bank did not respond. Try again later.'),
}

/** Closed mapping of module error codes; unknown codes fall back to the core messages. */
export function coopProductionError(error) {
  const code = error?.response?.data?.error
  if (typeof code === 'string' && Object.hasOwn(messages, code)) return messages[code]()
  if (typeof code === 'string' && /^[a-z][a-z0-9_]{0,63}$/.test(code)
    && Number(error?.response?.status) === 422) {
    return t('librefinance', 'The request was refused: {code}', { code }, { escape: false, sanitize: false })
  }
  return financeError(error)
}

/** Row errors of a refused import (`invalid_import`), never the raw body. */
export function importErrorRows(error) {
  const rows = error?.response?.data?.errors
  if (!Array.isArray(rows)) return []
  return rows.filter(row => row && Number.isSafeInteger(row.row) && typeof row.code === 'string')
    .slice(0, 200)
    .map(row => ({
      row: row.row,
      column: typeof row.column === 'string' ? row.column : '',
      code: row.code,
      reference: typeof row.reference === 'string' ? row.reference : '',
    }))
}

/** Worked seconds as h:mm. */
export function formatSeconds(seconds) {
  const value = Number(seconds)
  if (!Number.isFinite(value)) return '—'
  const sign = value < 0 ? '-' : ''
  const minutes = Math.round(Math.abs(value) / 60)
  return sign + Math.floor(minutes / 60) + ':' + String(minutes % 60).padStart(2, '0')
}

/** h:mm[:ss] or decimal hours to seconds; null when not a valid duration. */
export function parseHours(text) {
  const value = String(text ?? '').trim().replace(',', '.')
  if (value === '') return null
  const clock = /^([0-9]{1,5}):([0-5][0-9])(?::([0-5][0-9]))?$/.exec(value)
  if (clock) return Number(clock[1]) * 3600 + Number(clock[2]) * 60 + Number(clock[3] || 0)
  if (/^[0-9]{1,5}(\.[0-9]{1,4})?$/.test(value)) return Math.round(Number(value) * 3600)
  return null
}

export const LINE_KINDS = Object.freeze(['receipt', 'general_income', 'customer_cost', 'internal_expense',
  'surplus', 'work', 'excluded'])

/** Input lines grouped by kind in the memory's order; unknown kinds go last. */
export function groupRunLines(lines) {
  const groups = new Map()
  for (const line of Array.isArray(lines) ? lines : []) {
    // Hours of customers without a countable receipt are excluded work lines.
    const kind = line?.kind === 'excluded' && line?.detail?.reason === 'no_countable_income' ? 'work_excluded' : line?.kind
    if (!groups.has(kind)) groups.set(kind, [])
    groups.get(kind).push(line)
  }
  const order = [...LINE_KINDS, 'work_excluded']
  return [...groups].sort(([a], [b]) => {
    const ia = order.indexOf(a), ib = order.indexOf(b)
    return (ia < 0 ? order.length : ia) - (ib < 0 ? order.length : ib)
  }).map(([kind, rows]) => ({
    kind, lines: rows,
    totalCents: rows.reduce((sum, line) => sum + (Number.isSafeInteger(line.amountCents) ? line.amountCents : 0), 0),
  }))
}

/**
 * Core document behind an input line, for the documents screen: receipts are
 * invoices and costs/expenses are bills. Other lines have no known direction.
 */
export function lineDocument(line) {
  const documentId = Number(line?.documentId)
  if (!Number.isSafeInteger(documentId) || documentId < 1) return null
  if (['receipt', 'general_income'].includes(line.kind)) return { id: documentId, kind: 'invoice' }
  if (['customer_cost', 'internal_expense'].includes(line.kind)) return { id: documentId, kind: 'bill' }
  return null
}

/** Actions a manager can take on a run, from its status and source. */
/**
 * @param published publication state: 'published', 'pending' (outcome unknown:
 *   publishing again replays it, withdrawing voids it), or null/false. true is 'published'.
 */
export function runActions(run, { approvedRunId = null, published = null } = {}) {
  const calculated = run?.source !== 'imported'
  const state = published === true ? 'published' : (published || null)
  return {
    approve: run?.status === 'calculated',
    supersede: run?.status === 'calculated' && approvedRunId !== null && approvedRunId !== run.id,
    publish: run?.status === 'approved' && calculated && state !== 'published',
    unpublish: run?.status === 'approved' && calculated && state !== null,
    payBatch: run?.status === 'approved' && calculated && state === 'published',
  }
}

function cents(value) {
  if (value === null || value === undefined) return ''
  if (!Number.isSafeInteger(value)) throw new Error('Invalid cents')
  const sign = value < 0 ? '-' : ''
  const abs = Math.abs(value)
  return sign + Math.floor(abs / 100) + '.' + String(abs % 100).padStart(2, '0')
}
function csvCell(value) {
  const text = neutralizeCsvText(value)
  return /[",\r\n]/.test(text) ? '"' + text.replace(/"/g, '""') + '"' : text
}

export const MEMBER_COLUMNS = Object.freeze(['seconds', 'productionCents', 'surplusCents', 'frraCents',
  'allowanceCents', 'grossCents', 'inssCents', 'irpfCents', 'otherDiscountsCents', 'capitalCents',
  'discountsCents', 'netCents'])

/**
 * Production per member of a run (legacy "Produção por cooperado") as CSV:
 * decimal amounts with a dot, hours as h:mm, empty cells for values that do
 * not apply (never zero). Names are formula-neutralized.
 */
export function runMembersCsv(run, members, nameOf = () => '') {
  const header = ['competence', 'memberId', 'name', 'taxId', 'hours', 'production', 'surplus', 'frra',
    'allowance', 'gross', 'inss', 'irpf', 'otherDiscounts', 'capital', 'discounts', 'net']
  const rows = [header.join(',')]
  for (const member of Array.isArray(members) ? members : []) {
    rows.push([
      csvCell(run?.competence ?? ''), id(member.memberId), csvCell(nameOf(member.memberId) ?? ''),
      csvCell(member.taxId), formatSeconds(member.seconds),
      ...MEMBER_COLUMNS.slice(1).map(key => cents(member[key])),
    ].join(','))
  }
  return rows.join('\r\n') + '\r\n'
}

/** One member's statement as label,value CSV rows (amounts as decimals). */
export function statementCsv(run, member, name = '', labels = {}) {
  const rows = [['field', 'value'].join(',')]
  rows.push('competence,' + csvCell(run?.competence ?? ''))
  rows.push('revenueCompetence,' + csvCell(run?.revenueCompetence ?? ''))
  rows.push('runId,' + id(run?.id))
  rows.push('member,' + csvCell(name))
  rows.push('taxId,' + csvCell(member?.taxId ?? ''))
  rows.push('hours,' + formatSeconds(member?.seconds))
  for (const key of MEMBER_COLUMNS.slice(1)) {
    rows.push(csvCell(labels[key] ?? key) + ',' + cents(member?.[key] ?? null))
  }
  return rows.join('\r\n') + '\r\n'
}

/** Save text as a downloaded file (browser only). */
export function downloadText(text, fileName, type = 'text/csv;charset=utf-8') {
  const blob = new Blob(['\ufeff' + text], { type })
  const url = URL.createObjectURL(blob)
  try {
    const anchor = document.createElement('a')
    anchor.href = url
    anchor.download = fileName
    document.body.appendChild(anchor)
    anchor.click()
    anchor.remove()
  } finally {
    URL.revokeObjectURL(url)
  }
}
