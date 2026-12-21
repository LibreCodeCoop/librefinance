// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import assert from 'node:assert/strict'
import { register } from 'node:module'
import test from 'node:test'

const stubs = {
  '@nextcloud/axios': 'export default config => globalThis.coopRequestStub(config)',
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
  coopProductionApi, coopProductionError, importErrorRows, closingsImportBody, formatSeconds, parseHours,
  groupRunLines, lineDocument, runActions, runMembersCsv, statementCsv, isCompetence, previousCompetence,
  coopRouting, hoursSourceLabel, membersWithoutDestination,
} = await import('../../src/services/coopProductionApi.js')

const context = 'ad0d4e8b-78f9-49e5-bf58-d34b0cbb4d33'

function capture(t) {
  const requests = []
  const unbind = bindFinanceSelection(() => selection)
  const selection = { spaceId: 7, context }
  t.after(unbind)
  t.after(() => { delete globalThis.coopRequestStub })
  globalThis.coopRequestStub = config => {
    requests.push(config)
    return Promise.resolve({ data: { ok: true } })
  }
  return requests
}

test('the client calls the module routes of the selected workspace with the financial context', async (t) => {
  const requests = capture(t)
  const api = coopProductionApi(7)
  await api.runs('2026-03')
  await api.calculate('2026-03')
  await api.approve(12, true)
  await api.publish(12)
  await api.unpublish(12, '  wrong month ')
  await api.statement(12, 4)
  await api.importHoursCsv('2026-03', 'member_id,seconds\n1,3600')
  await api.importHoursKimai('2026-03', false)
  await api.saveContracted('2026-03', [{ contactId: 3, seconds: 7200 }])
  await api.linkKimai(4, '')
  await api.linkMemberUser(4, ' ana ')
  await api.linkMemberUser(4, '')
  await api.customerMappings('kimai')
  await api.deleteOverride(9)
  const base = '/index.php/apps/librefinance_coop_production/api/spaces/7'
  assert.deepEqual(requests.map(r => [r.method, r.url.slice(base.length), r.data]), [
    ['GET', '/runs?competence=2026-03', undefined],
    ['POST', '/competences/2026-03/runs', undefined],
    ['POST', '/runs/12/approve', { supersede: true }],
    ['POST', '/runs/12/publish', undefined],
    ['POST', '/runs/12/unpublish', { reason: 'wrong month' }],
    ['GET', '/runs/12/members/4', undefined],
    ['POST', '/hours/2026-03/csv', { csv: 'member_id,seconds\n1,3600' }],
    ['POST', '/hours/2026-03/kimai', { contracted: false }],
    ['PUT', '/hours/2026-03/contracted', { contracts: [{ contactId: 3, seconds: 7200 }] }],
    ['PUT', '/members/4/kimai', { kimaiUser: null }],
    ['PUT', '/members/4/user', { userId: 'ana' }],
    ['PUT', '/members/4/user', { userId: null }],
    ['GET', '/customer-mappings?source=kimai', undefined],
    ['DELETE', '/overrides/9', undefined],
  ])
  assert.ok(requests.every(r => r.url.startsWith(base) && r.headers['X-LibreFinance-Context'] === context))
})

test('invalid competences, identifiers and empty reasons never reach the network', async (t) => {
  const requests = capture(t)
  const api = coopProductionApi(7)
  for (const call of [
    () => api.runs('2026-13'), () => api.calculate('2026-3'), () => api.hours('../x'),
    () => api.run(0), () => api.run('1/2'), () => api.statement(1, -1), () => api.unpublish(1, '  '),
    () => api.customerMappings('other'), () => api.deleteCustomerMapping(1.5),
  ]) {
    assert.throws(call, /Invalid financial request/)
  }
  await assert.rejects(coopProductionApi(0).settings(), /Invalid financial request/)
  assert.equal(requests.length, 0)
  assert.ok(isCompetence('2026-01') && !isCompetence('2026-00'))
  assert.equal(previousCompetence(new Date(2026, 0, 15)), '2025-12')
  assert.equal(previousCompetence(new Date(2026, 9, 2)), '2026-09')
})

test('module error codes have closed messages; bodies are never echoed', () => {
  const error = (status, data) => ({ response: { status, data } })
  assert.match(coopProductionError(error(409, { error: 'inputs_changed' })), /Calculate the competence again/)
  assert.match(coopProductionError(error(409, { error: 'competence_already_published' })), /Withdraw/)
  assert.match(coopProductionError(error(409, { error: 'member_user_conflict' })), /already linked to another member/)
  assert.match(coopProductionError(error(404, { error: 'user_not_found' })), /Nextcloud account not found/)
  assert.match(coopProductionError(error(422, { error: 'invalid_weight' })), /invalid_weight/)
  assert.doesNotMatch(coopProductionError(error(422, { error: '<b>x</b>' })), /<b>/)
  assert.deepEqual(importErrorRows(error(422, { error: 'invalid_import', errors: [
    { row: 2, column: 'hours', code: 'invalid_duration', reference: '2026-03' }, { row: 'x', code: 'y' },
  ] })), [{ row: 2, column: 'hours', code: 'invalid_duration', reference: '2026-03' }])
})

test('closing files: JSON lists or objects, CSV with optional competence and key', () => {
  assert.deepEqual(closingsImportBody(' legacy ', 'a.JSON', '[{"competence":"2025-01"}]'),
    { source: 'legacy', closings: [{ competence: '2025-01' }] })
  assert.deepEqual(closingsImportBody('legacy', 'a.json', '{"closings":[]}'), { source: 'legacy', closings: [] })
  assert.throws(() => closingsImportBody('legacy', 'a.json', '{"x":1}'), /list of closings/)
  assert.throws(() => closingsImportBody('legacy', 'a.json', '{'), /not valid JSON/)
  assert.deepEqual(closingsImportBody('legacy', 'a.csv', 'h\n1', { competence: '2025-02', externalKey: ' k ' }),
    { source: 'legacy', csv: 'h\n1', competence: '2025-02', externalKey: 'k' })
  assert.throws(() => closingsImportBody('legacy', 'a.csv', 'h', { competence: '2025-2' }), /Invalid/)
})

test('hours are shown and parsed as h:mm or decimal hours', () => {
  assert.equal(formatSeconds(0), '0:00')
  assert.equal(formatSeconds(576000), '160:00')
  assert.equal(formatSeconds(5430), '1:31')
  assert.equal(formatSeconds(null), '0:00')
  assert.equal(formatSeconds('x'), '—')
  assert.equal(parseHours('160'), 576000)
  assert.equal(parseHours('160,5'), 577800)
  assert.equal(parseHours('1:30'), 5400)
  assert.equal(parseHours('1:30:15'), 5415)
  assert.equal(parseHours(''), null)
  assert.equal(parseHours('1:75'), null)
  assert.equal(parseHours('-1'), null)
})

test('memory lines are grouped by kind in a stable order, with document links by direction', () => {
  const lines = [
    { kind: 'excluded', amountCents: 50, documentId: 3, detail: { reason: 'draft' } },
    { kind: 'excluded', amountCents: 0, detail: { reason: 'no_countable_income', seconds: 3600 } },
    { kind: 'internal_expense', amountCents: 200, documentId: 8, detail: {} },
    { kind: 'receipt', amountCents: 1000, documentId: 5, detail: {} },
    { kind: 'receipt', amountCents: 500, documentId: null, detail: {} },
    { kind: 'work', amountCents: 0, detail: {} },
  ]
  assert.deepEqual(groupRunLines(lines).map(g => [g.kind, g.lines.length, g.totalCents]),
    [['receipt', 2, 1500], ['internal_expense', 1, 200], ['work', 1, 0], ['excluded', 1, 50], ['work_excluded', 1, 0]])
  assert.deepEqual(lineDocument(lines[3]), { id: 5, kind: 'invoice' })
  assert.deepEqual(lineDocument(lines[2]), { id: 8, kind: 'bill' })
  assert.equal(lineDocument(lines[0]), null)
  assert.equal(lineDocument(lines[4]), null)
})

test('run actions follow the status, source and publication', () => {
  const run = { id: 2, status: 'calculated', source: 'calculated' }
  assert.deepEqual(runActions(run), { approve: true, supersede: false, publish: false, unpublish: false, payBatch: false })
  assert.equal(runActions(run, { approvedRunId: 1 }).supersede, true)
  assert.deepEqual(runActions({ ...run, status: 'approved' }), { approve: false, supersede: false, publish: true, unpublish: false, payBatch: false })
  assert.equal(runActions({ ...run, status: 'approved' }, { published: true }).unpublish, true)
  assert.deepEqual(runActions({ ...run, status: 'approved', source: 'imported' }),
    { approve: false, supersede: false, publish: false, unpublish: false, payBatch: false })
  assert.equal(runActions({ ...run, status: 'blocked' }).approve, false)
})

test('a payment batch is prepared only from a published run, as a draft request to the module', async (t) => {
  const run = { id: 2, status: 'approved', source: 'calculated' }
  assert.equal(runActions(run, { published: 'published' }).payBatch, true)
  assert.equal(runActions(run, { published: 'pending' }).payBatch, false)
  assert.equal(runActions({ ...run, source: 'imported' }, { published: 'published' }).payBatch, false)
  const requests = capture(t)
  const api = coopProductionApi(7)
  await api.paymentBatchPreview(12)
  await api.createPaymentBatch(12, { connectionId: 3, counterAccountId: 60, scheduledAt: 1775100000,
    description: '  June  ', excludeWithoutDestination: 1 })
  const base = '/index.php/apps/librefinance_coop_production/api/spaces/7'
  assert.deepEqual(requests.map(r => [r.method, r.url.slice(base.length), r.data]), [
    ['GET', '/runs/12/payment-batch/preview', undefined],
    ['POST', '/runs/12/payment-batch', { connectionId: 3, counterAccountId: 60, scheduledAt: 1775100000,
      description: 'June', bankScheduling: false, excludeWithoutDestination: true, again: false }],
  ])
  for (const call of [
    () => api.createPaymentBatch(12, { connectionId: 0, counterAccountId: 60, scheduledAt: 1 }),
    () => api.createPaymentBatch(12, { connectionId: 3, counterAccountId: 60, scheduledAt: 0 }),
    () => api.createPaymentBatch('1/2', { connectionId: 3, counterAccountId: 60, scheduledAt: 1 }),
  ]) {
    assert.throws(call, /Invalid financial request/)
  }
  assert.equal(requests.length, 2)
  const refused = { response: { status: 422, data: { error: 'members_without_destination',
    members: [{ memberId: 3, contactId: 502, name: 'Synthetic member' }, { memberId: 'x' }] } } }
  assert.deepEqual(membersWithoutDestination(refused), [{ memberId: 3, contactId: 502, name: 'Synthetic member' }])
  assert.deepEqual(membersWithoutDestination({ response: { data: { error: 'other', members: [{ memberId: 1, contactId: 2 }] } } }), [])
  assert.match(coopProductionError(refused), /Pix key or bank account/)
})

test('production and statement CSV keep exact cents, empty non-applicable values and neutral names', () => {
  const run = { id: 3, competence: '2026-03', revenueCompetence: '2026-04' }
  const member = { memberId: 4, taxId: '52998224725', seconds: 576000, productionCents: 1234567, surplusCents: null,
    frraCents: 102880, allowanceCents: 246913, grossCents: 884774, inssCents: -5, irpfCents: 0,
    otherDiscountsCents: 1000, capitalCents: 1000, discountsCents: 300000, netCents: 934567 }
  const csv = runMembersCsv(run, [member], () => '=SUM(A1)')
  assert.equal(csv, 'competence,memberId,name,taxId,hours,production,surplus,frra,allowance,gross,inss,irpf,'
    + 'otherDiscounts,capital,discounts,net\r\n'
    + "2026-03,4,'=SUM(A1),52998224725,160:00,12345.67,,1028.80,2469.13,8847.74,-0.05,0.00,10.00,10.00,3000.00,9345.67\r\n")
  const statement = statementCsv(run, member, 'Ana, B', { netCents: 'Net' })
  assert.match(statement, /^field,value\r\ncompetence,2026-03\r\nrevenueCompetence,2026-04\r\nrunId,3\r\nmember,"Ana, B"\r\n/)
  assert.match(statement, /\r\nNet,9345\.67\r\n$/)
  assert.throws(() => runMembersCsv(run, [{ ...member, netCents: 1.5 }]), /Invalid cents/)
})

test('a pending publication can be published again or withdrawn', () => {
  const run = { id: 7, status: 'approved', source: 'calculated' }
  assert.deepEqual(runActions(run, { published: 'pending' }), { approve: false, supersede: false, publish: true, unpublish: true, payBatch: false })
  assert.deepEqual(runActions(run, { published: 'published' }), { approve: false, supersede: false, publish: false, unpublish: true, payBatch: true })
  assert.deepEqual(runActions(run, { published: null }), { approve: false, supersede: false, publish: true, unpublish: false, payBatch: false })
})

test('without capabilities every screen stays on the module routes', () => {
  for (const capabilities of [null, undefined, [], 'x']) {
    const routing = coopRouting(capabilities)
    assert.equal(routing.known, false)
    assert.equal(routing.overrides, 'librefinance_coop_production')
    assert.equal(routing.kimaiCustomers, 'librefinance_coop_production')
    assert.deepEqual(routing.hoursSources, ['csv', 'kimai'])
    assert.equal(routing.revenueModel, true)
  }
  const only = coopRouting({ models: ['valued_entries'], hoursSources: ['csv', 'Bad id', 'x-y'], settings: [] })
  assert.deepEqual(only.hoursSources, ['csv'])
  assert.equal(only.revenueModel, false)
  assert.equal(only.sectorContacts, 'librefinance_coop_production')
})

const allApps = {
  models: ['revenue_distribution', 'valued_entries'], hoursSources: ['csv', 'kimai', 'shifts'],
  settings: [{ key: 'kimai', capabilities: ['connection', 'customers', 'links'] },
    { key: 'librecode', capabilities: ['overrides', 'sector_contacts'] }],
}

test('screens taken over by the optional apps call their routes', async (t) => {
  const requests = capture(t)
  globalThis.coopRequestStub = config => {
    requests.push(config)
    if (config.url.endsWith('/customers') && config.method === 'GET') {
      return Promise.resolve({ data: { customers: [{ id: 3, kimaiCustomerId: '41', kimaiCustomerName: 'K', contactId: 9, updatedBy: 'u', updatedAt: 1 }] } })
    }
    if (config.url.endsWith('/customers') && config.method === 'PUT') {
      return Promise.resolve({ data: { id: 4, kimaiCustomerId: '42', kimaiCustomerName: null, contactId: 8, updatedBy: 'u', updatedAt: 2 } })
    }
    if (config.url.includes('/customer-mappings')) return Promise.resolve({ data: { mappings: [{ id: 3, source: 'csv', externalId: 'C' }] } })
    return Promise.resolve({ data: { ok: true } })
  }
  const routing = coopRouting(allApps)
  const api = coopProductionApi(7, () => routing)
  await api.kimai()
  await api.saveKimai({ baseUrl: 'https://kimai.example', userField: 'id' })
  await api.kimaiLinks()
  await api.linkKimai(4, 'user')
  const merged = await api.customerMappings()
  const saved = await api.saveCustomerMapping({ source: 'kimai', externalId: '42', contactId: 8, externalName: '' })
  await api.saveCustomerMapping({ source: 'csv', externalId: 'C2', contactId: 8 })
  await api.deleteCustomerMapping(3, 'kimai')
  await api.deleteCustomerMapping(3)
  await api.overrides()
  await api.deleteOverride(9)
  await api.sectorContacts()
  await api.saveSectorContacts([{ taxId: ' 123 ', sector: ' Saude ', contactId: 5, updatedBy: 'x' }])
  await api.importHoursKimai('2026-03')
  const app = name => '/index.php/apps/' + name + '/api/spaces/7'
  const [m, k, l] = [app('librefinance_coop_production'), app('librefinance_kimai'), app('librefinance_coop_librecode')]
  assert.deepEqual(requests.map(r => [r.method, r.url, r.data]), [
    ['GET', k + '/connection', undefined],
    ['PUT', k + '/connection', { baseUrl: 'https://kimai.example', userField: 'id' }],
    ['GET', k + '/links', undefined],
    ['PUT', k + '/members/4/link', { kimaiUser: 'user' }],
    ['GET', m + '/customer-mappings?source=csv', undefined],
    ['GET', k + '/customers', undefined],
    ['PUT', k + '/customers', { kimaiCustomerId: '42', contactId: 8, kimaiCustomerName: null }],
    ['PUT', m + '/customer-mappings', { source: 'csv', externalId: 'C2', contactId: 8 }],
    ['DELETE', k + '/customers/3', undefined],
    ['DELETE', m + '/customer-mappings/3', undefined],
    ['GET', l + '/overrides', undefined],
    ['DELETE', l + '/overrides/9', undefined],
    ['GET', l + '/sector-contacts', undefined],
    ['PUT', l + '/sector-contacts', { sectorContacts: [{ taxId: '123', sector: 'Saude', contactId: 5 }] }],
    ['POST', m + '/hours/2026-03/kimai', { contracted: true }],
  ])
  assert.deepEqual(merged.mappings.map(row => [row.source, row.id, row.externalId]), [['csv', 3, 'C'], ['kimai', 3, '41']])
  assert.deepEqual(saved, { id: 4, source: 'kimai', externalId: '42', externalName: null, contactId: 8, updatedBy: 'u', updatedAt: 2 })
  assert.deepEqual(routing.hoursSources, ['csv', 'kimai', 'shifts'])
})

test('without the optional apps the module serves sector contacts and Kimai', async (t) => {
  const requests = capture(t)
  const api = coopProductionApi(7, () => coopRouting({ models: ['revenue_distribution'], hoursSources: ['csv', 'kimai'], settings: [] }))
  await api.sectorContacts()
  await api.saveSectorContacts([])
  await api.customerMappings('kimai')
  await api.kimai()
  const base = '/index.php/apps/librefinance_coop_production/api/spaces/7'
  assert.deepEqual(requests.map(r => [r.method, r.url.slice(base.length), r.data]), [
    ['GET', '/settings/sector-contacts', undefined],
    ['PUT', '/settings/sector-contacts', { sectorContacts: [] }],
    ['GET', '/customer-mappings?source=kimai', undefined],
    ['GET', '/kimai', undefined],
  ])
  assert.throws(() => api.saveSectorContacts([{ taxId: '1', sector: 's', contactId: 0 }]), /Invalid financial request/)
  assert.throws(() => api.saveSectorContacts('x'), /Invalid financial request/)
})

test('hours sources show a label, unknown ones their id', () => {
  assert.deepEqual(['csv', 'kimai', 'manual', 'shifts', null, ''].map(hoursSourceLabel),
    ['CSV', 'Kimai', 'Manual', 'shifts', '—', '—'])
  assert.match(coopProductionError({ response: { status: 409, data: { error: 'kimai_managed_by_connector' } } }), /Kimai connector/)
  assert.match(coopProductionError({ response: { status: 409, data: { error: 'librecode_managed_by_app' } } }), /LibreCode/)
})
