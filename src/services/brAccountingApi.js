// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
// Client of the optional Brazilian accounting module
// (librefinance_br_accounting). Every call goes through financeApi(): the
// module's own routes under /apps/librefinance_br_accounting/api/spaces/{id},
// with the Nextcloud request token and the selected financial context. The PHP
// module gate stays authoritative; secrets are sent once and never read back.

import { t } from '@nextcloud/l10n'
import { financeApi, financeError } from './api.js'

export const BR_ACCOUNTING_APP = 'librefinance_br_accounting'
export const TAX_REGIMES = Object.freeze(['simples_nacional', 'lucro_presumido', 'lucro_real'])
export const CREDENTIAL_KINDS = Object.freeze(['rfb_integra', 'cgibs'])
export const ENVIRONMENTS = Object.freeze(['restricted', 'production'])
export const CBS_KINDS = Object.freeze(['debitos', 'creditos', 'pagamentos', 'recolhimentos'])
export const CBS_OPEN = Object.freeze(['pending', 'processing'])
const monthPattern = /^[0-9]{4}-(0[1-9]|1[0-2])$/

function invalid() {
  return new Error(t('librefinance', 'Invalid financial request'))
}
function id(value) {
  const number = Number(value)
  if (!Number.isSafeInteger(number) || number < 1) throw invalid()
  return number
}
function cnpj(company) {
  const value = String(company?.tax_id ?? '')
  if (!/^[0-9]{14}$/.test(value)) throw invalid()
  return value
}
function oneOf(value, allowed) {
  if (!allowed.includes(value)) throw invalid()
  return value
}
function month(value) {
  if (typeof value !== 'string' || !monthPattern.test(value)) throw invalid()
  return value
}

/** Active Brazilian companies with a CNPJ: the only ones the module accepts. */
export function brazilianCompanies(companies) {
  return (companies || []).filter(c => c.active && c.country === 'BR' && /^[0-9]{14}$/.test(String(c.tax_id)))
}

export function brAccountingApi(spaceId) {
  const call = (route, method = 'GET', data) => financeApi(BR_ACCOUNTING_APP, spaceId, route, method, data)
  const company = value => '/companies/' + id(value.id)
  const credential = (value, kind, environment) => company(value) + '/credentials/'
    + oneOf(kind, CREDENTIAL_KINDS) + '/' + oneOf(environment, ENVIRONMENTS)
  return {
    profiles: () => call('/profiles'),
    saveProfile: (value, profile) => call(company(value) + '/profile', 'PUT', {
      cnpj: cnpj(value),
      taxRegime: oneOf(profile.taxRegime, TAX_REGIMES),
      cooperative: profile.cooperative === true,
      cooperativeRegimeYear: profile.cooperative === true && profile.cooperativeRegimeYear
        ? id(profile.cooperativeRegimeYear) : null,
      environment: oneOf(profile.environment, ENVIRONMENTS),
    }),
    credentials: value => call(company(value) + '/credentials'),
    // An empty secret keeps the stored one (the server refuses it when the client id changes).
    saveCredential: (value, kind, environment, clientId, clientSecret) => call(credential(value, kind, environment), 'PUT', {
      cnpj: cnpj(value),
      clientId: String(clientId ?? '').trim(),
      ...clientSecret ? { clientSecret: String(clientSecret) } : {},
    }),
    deleteCredential: (value, kind, environment) => call(credential(value, kind, environment)
      + '?cnpj=' + cnpj(value), 'DELETE'),
    obligations: (value, from, to) => call(company(value) + '/obligations?from=' + month(from) + '&to=' + month(to)),
    cbsSummary: value => call(company(value) + '/cbs/summary'),
    cbsRequests: value => call(company(value) + '/cbs/requests'),
    // Sends one request to the Receita Federal (at most 4 a day per kind, checked by the server).
    cbsRequest: (value, kind) => call(company(value) + '/cbs/requests', 'POST', { cnpj: cnpj(value), kind: oneOf(kind, CBS_KINDS) }),
    cbsRefresh: (value, requestId) => call(company(value) + '/cbs/requests/' + id(requestId) + '/refresh', 'POST', { cnpj: cnpj(value) }),
    cbsItems: (value, kind, period) => call(company(value) + '/cbs/items?kind=' + oneOf(kind, CBS_KINDS) + '&period=' + month(period)),
    postingAccounts: value => call(company(value) + '/posting-accounts'),
    // Only the roles with an account chosen are sent; the others keep what is stored.
    savePostingAccounts: (value, choices) => call(company(value) + '/posting-accounts', 'PUT', {
      cnpj: cnpj(value),
      accounts: postingChoices(choices),
    }),
    cbsPostings: value => call(company(value) + '/cbs/postings'),
    cbsPostingPreview: (value, period) => call(company(value) + '/cbs/postings/' + month(period)),
    // Posts the monthly CBS journals in the ledger; a repeat with the same data changes nothing.
    cbsPost: (value, period) => call(company(value) + '/cbs/postings/' + month(period), 'POST', { cnpj: cnpj(value) }),
    // Posts the CBS and IBS payable of each NFS-e issued in the period (reverses what changed).
    nfsePostings: (value, period) => call(company(value) + '/nfse-postings/' + month(period), 'POST', { cnpj: cnpj(value) }),
    darfs: value => call(company(value) + '/cbs/darfs'),
    // Asks the Receita for the CBS DARF of the period: the whole balance, or a partial amount in cents.
    darfRequest: (value, period, amount = null) => call(company(value) + '/cbs/darfs', 'POST', {
      cnpj: cnpj(value),
      period: month(period),
      ...amount === null ? {} : { amount: id(amount) },
    }),
    darfRefresh: (value, darfId) => call(company(value) + '/cbs/darfs/' + id(darfId) + '/refresh', 'POST', { cnpj: cnpj(value) }),
    // Accounts of the workspace ledger (core), to choose the account of each posting role.
    ledgerAccounts: () => financeApi('librefinance', spaceId, '/accounts'),
  }
}

/** Roles posted by the module, in the order the screen shows them. */
export const POSTING_ROLES = Object.freeze(['sales_tax', 'cbs_payable', 'ibs_payable', 'cbs_credit_appropriated', 'purchase_credit_recovery'])

function postingChoices(choices) {
  const accounts = {}
  for (const [role, value] of Object.entries(choices || {})) {
    if (!POSTING_ROLES.includes(role)) throw invalid()
    if (value === '' || value === null || value === undefined) continue
    accounts[role] = id(value)
  }
  if (!Object.keys(accounts).length) throw invalid()
  return accounts
}

/** Active leaf accounts of the ledger: the only ones a journal line may use. */
export function postableAccounts(accounts) {
  return (accounts || []).filter(a => a.active && a.kind === 'leaf')
}

/** The month (YYYY-MM) before the one of `today` (YYYY-MM-DD): the usual period to close. */
export function previousMonth(today) {
  const [year, number] = String(today).split('-').map(Number)
  if (!Number.isInteger(year) || !Number.isInteger(number) || number < 1 || number > 12) throw invalid()
  const index = year * 12 + number - 2
  return Math.floor(index / 12) + '-' + String(index % 12 + 1).padStart(2, '0')
}

/**
 * Cents of an amount typed in reais ("1.234,56", "1234.5" or "10"); null when
 * empty. Anything else is refused before it reaches the network.
 */
export function parseCents(text) {
  let value = String(text ?? '').replace(/\s/g, '')
  if (value === '') return null
  if (value.includes(',')) value = value.replace(/\./g, '').replace(',', '.')
  const match = /^([0-9]{1,13})(?:\.([0-9]{1,2}))?$/.exec(value)
  if (!match) throw invalid()
  const cents = Number(match[1]) * 100 + Number((match[2] || '').padEnd(2, '0'))
  if (!Number.isSafeInteger(cents) || cents < 1) throw invalid()
  return cents
}

export function darfOpen(darf) {
  return Boolean(darf && CBS_OPEN.includes(darf.status))
}

export function postingRoleLabel(role) {
  return {
    sales_tax: t('librefinance', 'CBS and IBS on sales (deduction from revenue)'),
    cbs_payable: t('librefinance', 'CBS payable'),
    ibs_payable: t('librefinance', 'IBS payable'),
    cbs_credit_appropriated: t('librefinance', 'Appropriated CBS credits'),
    purchase_credit_recovery: t('librefinance', 'Recovery of credits on purchases'),
  }[role] || role
}

export function postingKindLabel(kind) {
  return kind === 'nfse' ? t('librefinance', 'NFS-e issued') : t('librefinance', 'CBS month')
}

/** Why a period cannot be posted, in words; null when it can. */
export function postingBlockerLabel(code) {
  if (!code) return null
  return Object.hasOwn(messages, code) ? messages[code]() : code
}

/** First and last month (YYYY-MM) of a window of `months` months starting at `today` (YYYY-MM-DD). */
export function monthWindow(today, months = 3) {
  const [year, number] = String(today).split('-').map(Number)
  if (!Number.isInteger(year) || !Number.isInteger(number) || number < 1 || number > 12 || months < 1) throw invalid()
  const end = year * 12 + number - 1 + months - 1
  const pad = value => String(value).padStart(2, '0')
  return { from: year + '-' + pad(number), to: Math.floor(end / 12) + '-' + pad(end % 12 + 1) }
}

/**
 * The five setup steps of a company and whether each is done: the company,
 * its tax regime, the Receita Federal and the CGIBS credentials (in the
 * profile's environment) and the review of the obligations calendar.
 */
export function setupSteps(company, profile, credentials) {
  const environment = profile?.environment || 'restricted'
  const set = kind => (credentials || []).some(c => c.kind === kind && c.environment === environment && c.secretSet)
  return [
    { id: 'company', done: Boolean(company) },
    { id: 'regime', done: Boolean(profile) },
    { id: 'rfb_integra', done: set('rfb_integra') },
    { id: 'cgibs', done: set('cgibs') },
    { id: 'review', done: Boolean(profile) && set('rfb_integra') && set('cgibs') },
  ]
}

/** The newest request of each kind, and whether a new one can be sent (none open). */
export function cbsKindState(requests) {
  return CBS_KINDS.map(kind => {
    const last = (requests || []).find(r => r.kind === kind) || null
    return { kind, last, open: Boolean(last && CBS_OPEN.includes(last.status)) }
  })
}

export function cbsKindLabel(kind) {
  return {
    debitos: t('librefinance', 'Debits'),
    creditos: t('librefinance', 'Credits'),
    pagamentos: t('librefinance', 'Payments'),
    recolhimentos: t('librefinance', 'Payments as acquirer'),
  }[kind] || kind
}

export function cbsStatusLabel(status) {
  return {
    pending: t('librefinance', 'Waiting for the Receita'),
    processing: t('librefinance', 'Being processed by the Receita'),
    completed: t('librefinance', 'Received'),
    error: t('librefinance', 'Refused by the Receita'),
    expired: t('librefinance', 'Expired'),
    failed: t('librefinance', 'Not sent'),
  }[status] || status
}

export function taxRegimeLabel(value) {
  return {
    simples_nacional: t('librefinance', 'Simples Nacional'),
    lucro_presumido: t('librefinance', 'Presumed profit (lucro presumido)'),
    lucro_real: t('librefinance', 'Actual profit (lucro real)'),
  }[value] || value
}

export function credentialLabel(kind) {
  return {
    rfb_integra: t('librefinance', 'Receita Federal (CBS assisted assessment)'),
    cgibs: t('librefinance', 'IBS Management Committee (CGIBS)'),
  }[kind] || kind
}

export function environmentLabel(value) {
  return value === 'production'
    ? t('librefinance', 'Production')
    : t('librefinance', 'Restricted production (government test environment)')
}

const messages = {
  invalid_tax_regime: () => t('librefinance', 'Choose a tax regime.'),
  cooperative_regime_requires_cooperative: () => t('librefinance', 'Only cooperatives can opt for the cooperative specific regime.'),
  invalid_cooperative_regime_year: () => t('librefinance', 'The cooperative specific regime starts in 2026 or later.'),
  invalid_environment: () => t('librefinance', 'Choose an environment.'),
  production_unavailable: () => t('librefinance', 'The administrator has not enabled the production environment of the government services.'),
  issuer_company_mismatch: () => t('librefinance', 'The profile CNPJ does not match the company.'),
  company_not_found: () => t('librefinance', 'The company was not found in this workspace.'),
  profile_not_found: () => t('librefinance', 'Save the fiscal profile of the company first.'),
  invalid_credential_kind: () => t('librefinance', 'Unknown credential.'),
  invalid_client_id: () => t('librefinance', 'Enter the client ID exactly as the government portal shows it.'),
  invalid_client_secret: () => t('librefinance', 'Enter the client secret exactly as the government portal shows it.'),
  client_secret_required: () => t('librefinance', 'Enter the client secret: it is required for a new client ID.'),
  range_too_long: () => t('librefinance', 'Choose at most 24 months.'),
  concurrent_change: () => t('librefinance', 'Someone else saved at the same time. Reload and try again.'),
  credential_not_configured: () => t('librefinance', 'Save the Receita Federal credential of the company first.'),
  cbs_request_open: () => t('librefinance', 'A request of this kind is still waiting for the Receita.'),
  cbs_daily_limit: () => t('librefinance', 'The Receita accepts 4 requests a day of each kind. Try again tomorrow.'),
  rfb_rate_limited: () => t('librefinance', 'The Receita accepts 4 requests a day of each kind. Try again tomorrow.'),
  rfb_credential_rejected: () => t('librefinance', 'The Receita refused the client ID or secret. Check the credential.'),
  rfb_unauthorized: () => t('librefinance', 'The Receita did not authorize this credential for the company.'),
  rfb_unavailable: () => t('librefinance', 'The Receita did not answer. Try again later.'),
  rfb_file_unavailable: () => t('librefinance', 'The file of the Receita is not available yet.'),
  invalid_cbs_file: () => t('librefinance', 'The file of the Receita could not be read.'),
  invalid_month: () => t('librefinance', 'Choose a month as YYYY-MM.'),
  invalid_posting_role: () => t('librefinance', 'Unknown posting role.'),
  invalid_account: () => t('librefinance', 'Choose an active leaf account of the ledger.'),
  posting_accounts_missing: () => t('librefinance', 'Choose the ledger account of every posting role first.'),
  postings_need_production: () => t('librefinance', 'Only data of the production environment is posted in the ledger.'),
  period_not_posted: () => t('librefinance', 'This period is before the start of the CBS and IBS collection: it is informational and is not posted.'),
  nothing_to_post: () => t('librefinance', 'The files of the Receita have no credit to post in this period.'),
  invalid_cbs_totals: () => t('librefinance', 'The credits of the Receita for this period are inconsistent. Ask for the credits again.'),
  idempotency_conflict: () => t('librefinance', 'This period was posted with other data. Reload and try again.'),
  fiscal_source_unavailable: () => t('librefinance', 'The NFS-e module did not answer. Try again later.'),
  fiscal_source_not_found: () => t('librefinance', 'Install and enable the NFS-e module to post issued notes.'),
  core_upgrade_required: () => t('librefinance', 'Update LibreFinance to post issued notes.'),
  too_many_documents: () => t('librefinance', 'Too many notes in this period to post at once.'),
  invalid_amount: () => t('librefinance', 'Enter a positive amount in reais, or leave it empty for the whole balance.'),
  darf_request_open: () => t('librefinance', 'A DARF of this period is still waiting for the Receita.'),
  darf_not_found: () => t('librefinance', 'The DARF was not found.'),
  before_collection_start: () => t('librefinance', 'There is no CBS to pay for a period before the start of the collection.'),
  invalid_darf_file: () => t('librefinance', 'The DARF of the Receita could not be read.'),
}

/** Closed mapping of module error codes; unknown codes fall back to the core messages. */
export function brAccountingError(error) {
  const code = error?.response?.data?.error
  if (typeof code === 'string' && Object.hasOwn(messages, code)) return messages[code]()
  return financeError(error)
}
