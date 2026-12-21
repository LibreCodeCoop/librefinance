// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import assert from 'node:assert/strict'
import { register } from 'node:module'
import test from 'node:test'

const stubs = {
  '@nextcloud/axios': 'export default config => globalThis.brRequestStub(config)',
  '@nextcloud/router': 'export const generateUrl = path => "/index.php" + path',
  '@nextcloud/l10n': 'export const t = (_, message, vars) => vars ? message.replace(/\\{(\\w+)\\}/g, (_, k) => vars[k]) : message; export const getLocale = () => "en_US"',
}
register('data:text/javascript,' + encodeURIComponent(`
  const stubs = ${JSON.stringify(stubs)}
  export function resolve(specifier, context, nextResolve) {
    if (Object.hasOwn(stubs, specifier)) {
      return { url: 'data:text/javascript,' + encodeURIComponent(stubs[specifier]), shortCircuit: true }
    }
    return nextResolve(specifier, context)
  }
`))
const { bindFinanceSelection } = await import('../../src/services/api.js')
const {
  brAccountingApi, brAccountingError, brazilianCompanies, cbsKindState, darfOpen, monthWindow, parseCents, postableAccounts,
  postingBlockerLabel, postingKindLabel, postingRoleLabel, previousMonth, setupSteps,
} = await import('../../src/services/brAccountingApi.js')

const context = 'ad0d4e8b-78f9-49e5-bf58-d34b0cbb4d33'

function capture(t) {
  const requests = []
  const unbind = bindFinanceSelection(() => selection)
  const selection = { spaceId: 7, context }
  t.after(unbind)
  t.after(() => { delete globalThis.brRequestStub })
  globalThis.brRequestStub = config => {
    requests.push(config)
    return Promise.resolve({ data: { ok: true } })
  }
  return requests
}

const company = { id: 3, tax_id: '11222333000181', active: true, country: 'BR', legal_name: 'Synthetic' }

test('the client calls the module routes of the selected workspace', async (t) => {
  const requests = capture(t)
  const api = brAccountingApi(7)
  await api.profiles()
  await api.saveProfile(company, { taxRegime: 'lucro_real', cooperative: true, cooperativeRegimeYear: '2027', environment: 'restricted' })
  await api.saveProfile(company, { taxRegime: 'lucro_real', cooperative: false, cooperativeRegimeYear: '2027', environment: 'restricted' })
  await api.credentials(company)
  await api.saveCredential(company, 'rfb_integra', 'restricted', ' client-1 ', 's3cret')
  await api.saveCredential(company, 'cgibs', 'restricted', 'client-2', '')
  await api.deleteCredential(company, 'cgibs', 'restricted')
  await api.obligations(company, '2026-12', '2027-02')
  const base = '/index.php/apps/librefinance_br_accounting/api/spaces/7'
  assert.deepEqual(requests.map(r => [r.method, r.url.slice(base.length), r.data]), [
    ['GET', '/profiles', undefined],
    ['PUT', '/companies/3/profile', { cnpj: '11222333000181', taxRegime: 'lucro_real', cooperative: true,
      cooperativeRegimeYear: 2027, environment: 'restricted' }],
    ['PUT', '/companies/3/profile', { cnpj: '11222333000181', taxRegime: 'lucro_real', cooperative: false,
      cooperativeRegimeYear: null, environment: 'restricted' }],
    ['GET', '/companies/3/credentials', undefined],
    ['PUT', '/companies/3/credentials/rfb_integra/restricted', { cnpj: '11222333000181', clientId: 'client-1', clientSecret: 's3cret' }],
    ['PUT', '/companies/3/credentials/cgibs/restricted', { cnpj: '11222333000181', clientId: 'client-2' }],
    ['DELETE', '/companies/3/credentials/cgibs/restricted?cnpj=11222333000181', undefined],
    ['GET', '/companies/3/obligations?from=2026-12&to=2027-02', undefined],
  ])
  assert.ok(requests.every(r => r.headers['X-LibreFinance-Context'] === context))
})

test('invalid values never reach the network', async (t) => {
  const requests = capture(t)
  const api = brAccountingApi(7)
  assert.throws(() => api.saveProfile(company, { taxRegime: 'mei', environment: 'restricted' }))
  assert.throws(() => api.saveProfile({ ...company, tax_id: '123' }, { taxRegime: 'lucro_real', environment: 'restricted' }))
  assert.throws(() => api.saveCredential(company, 'serpro', 'restricted', 'x', 'y'))
  assert.throws(() => api.deleteCredential(company, 'cgibs', 'homologation'))
  assert.throws(() => api.obligations(company, '2026-13', '2027-01'))
  assert.throws(() => api.credentials({ id: 'x' }))
  assert.equal(requests.length, 0)
})

test('helpers: companies, month window, setup steps and errors', () => {
  assert.deepEqual(brazilianCompanies([company, { ...company, id: 4, country: 'PT' }, { ...company, id: 5, active: false },
    { ...company, id: 6, tax_id: '' }]).map(c => c.id), [3])
  assert.deepEqual(monthWindow('2026-12-21', 3), { from: '2026-12', to: '2027-02' })
  assert.deepEqual(monthWindow('2026-01-05', 1), { from: '2026-01', to: '2026-01' })
  const profile = { environment: 'restricted' }
  const steps = setupSteps(company, profile, [
    { kind: 'rfb_integra', environment: 'restricted', secretSet: true },
    { kind: 'cgibs', environment: 'production', secretSet: true },
  ])
  assert.deepEqual(steps.map(s => [s.id, s.done]),
    [['company', true], ['regime', true], ['rfb_integra', true], ['cgibs', false], ['review', false]])
  assert.deepEqual(setupSteps(null, null, []).map(s => s.done), [false, false, false, false, false])
  assert.equal(brAccountingError({ response: { status: 422, data: { error: 'client_secret_required' } } }),
    'Enter the client secret: it is required for a new client ID.')
})

test('CBS assisted assessment calls and request state', async (t) => {
  const requests = capture(t)
  const api = brAccountingApi(7)
  await api.cbsSummary(company)
  await api.cbsRequests(company)
  await api.cbsRequest(company, 'creditos')
  await api.cbsRefresh(company, 12)
  await api.cbsItems(company, 'debitos', '2027-01')
  const base = '/index.php/apps/librefinance_br_accounting/api/spaces/7'
  assert.deepEqual(requests.map(r => [r.method, r.url.slice(base.length), r.data]), [
    ['GET', '/companies/3/cbs/summary', undefined],
    ['GET', '/companies/3/cbs/requests', undefined],
    ['POST', '/companies/3/cbs/requests', { cnpj: '11222333000181', kind: 'creditos' }],
    ['POST', '/companies/3/cbs/requests/12/refresh', { cnpj: '11222333000181' }],
    ['GET', '/companies/3/cbs/items?kind=debitos&period=2027-01', undefined],
  ])
  assert.throws(() => api.cbsRequest(company, 'darf'))
  assert.throws(() => api.cbsRefresh(company, 0))
  assert.throws(() => api.cbsItems(company, 'debitos', '2027-1'))
  assert.equal(requests.length, 5)

  const state = cbsKindState([
    { id: 3, kind: 'debitos', status: 'processing' },
    { id: 2, kind: 'debitos', status: 'completed' },
    { id: 1, kind: 'creditos', status: 'error' },
  ])
  assert.deepEqual(state.map(s => [s.kind, s.last?.id ?? null, s.open]),
    [['debitos', 3, true], ['creditos', 1, false], ['pagamentos', null, false], ['recolhimentos', null, false]])
  assert.equal(brAccountingError({ response: { status: 429, data: { error: 'cbs_daily_limit' } } }),
    'The Receita accepts 4 requests a day of each kind. Try again tomorrow.')
})

test('ledger postings and DARF calls', async (t) => {
  const requests = capture(t)
  const api = brAccountingApi(7)
  await api.postingAccounts(company)
  await api.savePostingAccounts(company, { sales_tax: 41, cbs_payable: '42', ibs_payable: '' })
  await api.cbsPostings(company)
  await api.cbsPostingPreview(company, '2027-01')
  await api.cbsPost(company, '2027-01')
  await api.nfsePostings(company, '2027-01')
  await api.darfs(company)
  await api.darfRequest(company, '2027-01')
  await api.darfRequest(company, '2027-02', 12345)
  await api.darfRefresh(company, 9)
  await api.ledgerAccounts()
  const base = '/index.php/apps/librefinance_br_accounting/api/spaces/7'
  const cnpj = '11222333000181'
  assert.deepEqual(requests.slice(0, 10).map(r => [r.method, r.url.slice(base.length), r.data]), [
    ['GET', '/companies/3/posting-accounts', undefined],
    ['PUT', '/companies/3/posting-accounts', { cnpj, accounts: { sales_tax: 41, cbs_payable: 42 } }],
    ['GET', '/companies/3/cbs/postings', undefined],
    ['GET', '/companies/3/cbs/postings/2027-01', undefined],
    ['POST', '/companies/3/cbs/postings/2027-01', { cnpj }],
    ['POST', '/companies/3/nfse-postings/2027-01', { cnpj }],
    ['GET', '/companies/3/cbs/darfs', undefined],
    ['POST', '/companies/3/cbs/darfs', { cnpj, period: '2027-01' }],
    ['POST', '/companies/3/cbs/darfs', { cnpj, period: '2027-02', amount: 12345 }],
    ['POST', '/companies/3/cbs/darfs/9/refresh', { cnpj }],
  ])
  assert.equal(requests[10].method, 'GET')
  assert.equal(requests[10].url, '/index.php/apps/librefinance/api/spaces/7/accounts')
  assert.throws(() => api.savePostingAccounts(company, { unknown_role: 1 }))
  assert.throws(() => api.savePostingAccounts(company, { sales_tax: '' }))
  assert.throws(() => api.savePostingAccounts(company, { sales_tax: 1.5 }))
  assert.throws(() => api.cbsPost(company, '2027-13'))
  assert.throws(() => api.nfsePostings({ ...company, tax_id: '1' }, '2027-01'))
  assert.throws(() => api.darfRequest(company, '2027-01', 0))
  assert.throws(() => api.darfRefresh(company, -1))
  assert.equal(requests.length, 11)
})

test('posting helpers', () => {
  assert.deepEqual(postableAccounts([
    { id: 1, active: true, kind: 'leaf' }, { id: 2, active: false, kind: 'leaf' }, { id: 3, active: true, kind: 'group' },
  ]).map(a => a.id), [1])
  assert.equal(previousMonth('2027-01-10'), '2026-12')
  assert.equal(previousMonth('2027-03-31'), '2027-02')
  assert.throws(() => previousMonth('2027-13-01'))
  assert.equal(parseCents(''), null)
  assert.equal(parseCents(' 1.234,56 '), 123456)
  assert.equal(parseCents('1234.5'), 123450)
  assert.equal(parseCents('10'), 1000)
  for (const bad of ['0', '0,00', '-1', '1,234', 'abc', '1e3']) assert.throws(() => parseCents(bad), bad)
  assert.equal(darfOpen({ status: 'processing' }), true)
  assert.equal(darfOpen({ status: 'completed' }), false)
  assert.equal(postingBlockerLabel(null), null)
  assert.equal(postingBlockerLabel('period_not_posted'),
    'This period is before the start of the CBS and IBS collection: it is informational and is not posted.')
  assert.equal(postingBlockerLabel('something_new'), 'something_new')
  assert.equal(postingRoleLabel('cbs_payable'), 'CBS payable')
  assert.equal(postingKindLabel('nfse'), 'NFS-e issued')
  assert.equal(brAccountingError({ response: { status: 409, data: { error: 'darf_request_open' } } }),
    'A DARF of this period is still waiting for the Receita.')
})
