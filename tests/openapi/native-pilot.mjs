// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import assert from 'node:assert/strict'
import { execFileSync } from 'node:child_process'
import { copyFileSync, existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'
import Parser from '@apidevtools/swagger-parser'

// Workspace and environment authority, catalogue and related controllers
// (#187). ResponseDefinitions is shared and the extractor rejects types that
// no scanned controller uses, so every pilot run scans this group as well.
// ApiController (the base class) has no routes and is part of every run.
const group187Controllers = ['Category', 'Company', 'CompanyLogo', 'BankAccountLogo',
  'Contact', 'CustomField', 'DashboardLayout', 'Environment', 'Governance', 'Item',
  'Module', 'SaasExternalInvitation', 'SaasPolicyAudit', 'SaasPolicy',
  'SaasWorkspace', 'Search', 'Space']
const group187Files = group187Controllers.map(name => 'lib/Controller/' + name + 'Controller.php')
const group187Prefixes = group187Controllers.map(name => 'librefinance.' + name.toLowerCase() + '.')
const group187Routes = JSON.parse(readFileSync('tests/ci/routes-expected.json', 'utf8'))
  .librefinance.filter(route => group187Prefixes.some(prefix => route.route.startsWith(prefix)))
const group187Keys = new Set(group187Routes.map(route => route.request + ' ' + route.path))

// The extractor scans every controller. Until #188, isolate this declared
// group of real source files; do not rewrite controllers or generate a spec
// ourselves. The published legacy spec remains unchanged.
// Controllers of the #184 group (accounts, journals, activity, movements,
// transfers, payment methods). The shared ResponseDefinitions carries their
// types, so every isolated run below scans them with it.
const ledgerGroupFiles = ['lib/Controller/AccountController.php',
  'lib/Controller/JournalController.php', 'lib/Controller/ActivityController.php',
  'lib/Controller/MovementController.php', 'lib/Controller/TransferController.php',
  'lib/Controller/PaymentMethodController.php']
const ledgerGroupPrefixes = ['account', 'journal', 'activity', 'movement', 'transfer', 'paymentmethod']
  .map(name => 'librefinance.' + name + '.')
const ledgerGroupKeys = new Set(JSON.parse(readFileSync('tests/ci/routes-expected.json', 'utf8'))
  .librefinance.filter(route => ledgerGroupPrefixes.some(prefix => route.route.startsWith(prefix)))
  .map(route => route.request + ' ' + route.path))

const work = mkdtempSync(join(tmpdir(), 'librefinance-openapi-'))
try {
  for (const file of ['appinfo/info.xml', 'lib/Controller/ApiController.php',
    'lib/Controller/RateHistoryController.php', 'lib/ResponseDefinitions.php',
    // The shared ResponseDefinitions now also carries the types of the #186
    // group; its controllers must be scanned with it so every type resolves.
    'lib/Controller/BankingController.php', 'lib/Controller/ImportController.php',
    'lib/Controller/InventoryController.php', 'lib/Controller/ReportController.php',
    'lib/Controller/SavedReportController.php', ...ledgerGroupFiles, ...group187Files]) {
    const target = join(work, file)
    mkdirSync(dirname(target), { recursive: true })
    copyFileSync(file, target)
  }
  const output = join(work, 'openapi.json')
  execFileSync('php', ['vendor-bin/openapi-extractor/vendor/bin/generate-spec',
    work, output, '--openapi-version', '3.1.0'], { stdio: 'inherit' })
  const native = await Parser.validate(output)
  const legacy = JSON.parse(readFileSync('openapi.json', 'utf8'))
  const routes = JSON.parse(readFileSync('tests/ci/routes-expected.json', 'utf8'))
    .librefinance.filter(route => route.route.startsWith('librefinance.ratehistory.'))
  const methods = ['get', 'post', 'put', 'patch', 'delete']
  // Only the rate-history operations are asserted here; the group is below.
  const operations = Object.entries(native.paths)
    .filter(([path]) => path.includes('/exchange-rates')).flatMap(([path, item]) =>
    methods.filter(method => item[method]).map(method =>
      [method.toUpperCase() + ' ' + path.replace(/^\/index\.php/, ''), item[method]]))
  assert.equal(routes.length, 3)
  assert.deepEqual(operations.map(([key]) => key).sort(),
    routes.map(route => route.request + ' ' + route.path).sort())

  // Assertions about the existing HTTP contract, not another schema generator.
  // The installed currency-rate-history.php suite independently exercises it.
  const responseFields = {
    index: ['contractVersion', 'metadataVersion', 'supportedCurrencies', 'rates', 'nextAfterId'],
    record: ['rate', 'replayed'],
    preview: ['contractVersion', 'rate', 'sourceMinor', 'targetMinor', 'rounding', 'postingCreated'],
  }
  for (const route of routes) {
    const key = route.request + ' ' + route.path
    const op = operations.find(([name]) => name === key)[1]
    const action = route.route.split('.').at(-1)
    const old = legacy.paths[route.path.replace(/^\/apps/, '')][route.request.toLowerCase()]
    // The official extractor adds OCS-APIRequest; it is not silently
    // treated as legacy parity. Pin this known difference until #188.
    const header = op.parameters.filter(p => p.in === 'header')
    assert.deepEqual(header.map(p => [p.name, p.required, p.schema.type]),
      [['OCS-APIRequest', true, 'boolean']], key)
    assert(!old.parameters.some(p => p.in === 'header'), key)
    assert.deepEqual(op.security, [{ bearer_auth: [] }, { basic_auth: [] }], key)
    assert.deepEqual(old.security, [{ NextcloudAppPassword: [] }], key)
    const contract = parameters => parameters.filter(p => p.in !== 'header')
      .map(p => [p.in + ':' + p.name, p.schema.type, Boolean(p.required)])
      .sort((a, b) => a[0].localeCompare(b[0]))
    const expected = contract(old.parameters)
    if (action === 'preview') {
      const amount = expected.find(p => p[0] === 'query:sourceMinor')
      assert.equal(amount[2], true)
      amount[2] = false // PHP default; missing value is rejected by the HTTP service.
    }
    assert.deepEqual(contract(op.parameters), expected, key)
    assert.deepEqual(Object.keys(op.responses).sort(), ['200', '401', '403', '404', '409', '422'], key)
    assert.deepEqual(Object.keys(old.responses).sort(),
      [action === 'record' ? '201' : '200', '403', '404', '409', '422'], key)
    const schema = op.responses['200'].content['application/json'].schema
    assert.equal(schema.type, 'object', key)
    for (const field of responseFields[action]) {
      assert(schema.required.includes(field) && schema.properties[field], key + ': ' + field)
    }
    if (action === 'record') {
      const body = op.requestBody.content['application/json'].schema
      assert.deepEqual([...body.required].sort(),
        [...old.requestBody.content['application/json'].schema.required].sort(), key)
      assert.deepEqual(Object.fromEntries(Object.entries(body.properties).map(([name, p]) => [name, p.type])),
        Object.fromEntries(Object.entries(old.requestBody.content['application/json'].schema.properties)
          .map(([name, p]) => [name, p.type])), key)
      assert.equal(body.properties.rate.type, 'string')
    }
    if (action === 'preview') {
      assert.equal(op.parameters.find(p => p.name === 'sourceMinor').schema.type, 'string')
      assert.equal(schema.properties.targetMinor.type, 'integer')
      assert.equal(schema.properties.sourceMinor.type, 'integer')
    }
  }
  console.log('Strict native OpenAPI pilot: three rate-history operations verified')
} finally {
  rmSync(work, { recursive: true, force: true })
}

// Native adaptation of the bank import, report, saved-report, source import
// and inventory controllers (#186). The same official, locked generate-spec
// runs over an isolated copy of exactly this group. ReconciliationController
// (reconciliation-candidates) is outside the files of this change and is
// recorded as excluded, not silently counted. The legacy spec is untouched.
const groupWork = mkdtempSync(join(tmpdir(), 'librefinance-openapi-group-'))
try {
  // ResponseDefinitions is shared: the extractor rejects schemas that no
  // scanned controller uses, so the rate-history controller (and its base
  // class) are scanned too. Its operations are excluded from the group
  // assertions below.
  for (const file of ['appinfo/info.xml', 'lib/ResponseDefinitions.php',
    'lib/Controller/ApiController.php', 'lib/Controller/RateHistoryController.php',
    'lib/Controller/BankingController.php', 'lib/Controller/ImportController.php',
    'lib/Controller/InventoryController.php', 'lib/Controller/ReportController.php',
    'lib/Controller/SavedReportController.php', ...ledgerGroupFiles, ...group187Files]) {
    const target = join(groupWork, file)
    mkdirSync(dirname(target), { recursive: true })
    copyFileSync(file, target)
  }
  const output = join(groupWork, 'openapi.json')
  execFileSync('php', ['vendor-bin/openapi-extractor/vendor/bin/generate-spec',
    groupWork, output, '--openapi-version', '3.1.0'], { stdio: 'inherit' })
  const native = await Parser.validate(output)
  const legacy = JSON.parse(readFileSync('openapi.json', 'utf8'))
  const prefixes = ['banking', 'import', 'inventory', 'report', 'savedreport']
    .map(name => 'librefinance.' + name + '.')
  const routes = JSON.parse(readFileSync('tests/ci/routes-expected.json', 'utf8'))
    .librefinance.filter(route => prefixes.some(prefix => route.route.startsWith(prefix)))
  const methods = ['get', 'post', 'put', 'patch', 'delete']
  const operations = new Map(Object.entries(native.paths)
    .filter(([path]) => !path.includes('/exchange-rates')).flatMap(([path, item]) =>
    methods.filter(method => item[method]).map(method =>
      [method.toUpperCase() + ' ' + path.replace(/^\/index\.php/, ''), item[method]]))
    // The #184 and #187 groups are scanned for their shared types and
    // asserted separately below.
    .filter(([key]) => !ledgerGroupKeys.has(key) && !group187Keys.has(key)))
  const keyOf = route => route.request + ' ' + route.path
  assert.equal(routes.length, 22)
  assert.deepEqual([...operations.keys()].sort(), routes.map(keyOf).sort())
  // Not part of this group's writable files: reported, never generated here.
  assert(!operations.has('GET /apps/librefinance/api/spaces/{spaceId}/transactions/{transactionId}/reconciliation-candidates'))

  const base = '/apps/librefinance/api/spaces/{spaceId}/'
  // Declared contract per route: [success status, other statuses, required
  // response fields, parameters [name, required], body properties [name, required]].
  // Mirrors the PHP signatures and the existing controller error maps.
  const contracts = {
    'librefinance.banking.providers': ['200', ['401', '403', '404', '422'], ['providers', 'automaticSyncEnabled'],
      [['spaceId', true]], null],
    'librefinance.banking.index': ['200', ['401', '403', '404', '422'], ['transactions', 'nextAfterId'],
      [['spaceId', true], ['bankAccountId', false], ['status', false], ['afterId', false], ['from', false], ['through', false]], null],
    'librefinance.banking.transfers': ['200', ['401', '403', '404', '422'], ['transfers', 'nextAfterId', 'allTransfersReconciled'],
      [['spaceId', true], ['afterId', false]], null],
    'librefinance.banking.previewimport': ['200', ['401', '403', '404', '422'],
      ['contractVersion', 'counts', 'rows', 'fileError', 'ready', 'previewHash', 'postingCreated'],
      [['spaceId', true]], [['bankAccountId', true], ['csv', false], ['format', false], ['ofx', false]]],
    'librefinance.banking.import': ['201', ['401', '403', '404', '409', '422'], ['imported', 'skipped', 'currency'],
      [['spaceId', true]], [['bankAccountId', true], ['csv', false], ['format', false], ['ofx', false], ['previewHash', false]]],
    'librefinance.banking.match': ['200', ['401', '403', '404', '409', '422'], ['id', 'status', 'journalId'],
      [['spaceId', true], ['transactionId', true]], [['journalId', true]]],
    'librefinance.report.profitloss': ['200', ['403', '404', '422'], ['from', 'through', 'revenueMinor', 'expenseMinor', 'resultMinor'],
      [['spaceId', true], ['from', true], ['through', true]], null],
    'librefinance.report.trialbalance': ['200', ['403', '404', '422'], ['through', 'accounts', 'nextAfterId'],
      [['spaceId', true], ['through', true], ['afterId', false], ['accountClass', false]], null],
    'librefinance.report.cashflow': ['200', ['403', '404', '422'],
      ['openingMinor', 'months', 'netMinor', 'closingMinor', 'basis', 'isForecast'],
      [['spaceId', true], ['from', true], ['through', true], ['bankAccountId', false]], null],
    'librefinance.report.generalledger': ['200', ['403', '404', '409', '422', '429'],
      ['snapshot', 'openingMinor', 'closingMinor', 'rows', 'nextCursor'],
      [['spaceId', true], ['accountId', true], ['from', true], ['through', true], ['snapshot', false], ['afterDate', false], ['afterId', false]], null],
    'librefinance.report.generalledgerexport': ['200', ['403', '404', '409', '422', '429'],
      ['snapshot', 'openingMinor', 'closingMinor', 'rows', 'nextCursor'],
      [['spaceId', true], ['accountId', true], ['from', true], ['through', true], ['snapshot', true], ['afterDate', false], ['afterId', false]], null],
    'librefinance.report.generalledgerjournal': ['200', ['403', '404', '422'], ['id', 'date', 'memo', 'reversedJournalId', 'postings'],
      [['spaceId', true], ['journalId', true]], null],
    'librefinance.savedreport.index': ['200', ['401', '403', '404', '422'], ['reports', 'nextAfterId', 'supportedKinds'],
      [['spaceId', true], ['afterId', false]], null],
    'librefinance.savedreport.create': ['201', ['401', '403', '404', '422'],
      ['id', 'name', 'kind', 'from', 'through', 'columns', 'accountClass', 'created_at', 'updated_at'],
      // `from` is ?string without a PHP default: nullable, so the extractor
      // (correctly) marks it optional; it is ignored for trial_balance.
      [['spaceId', true]], [['name', true], ['kind', true], ['from', false], ['through', true], ['columns', false], ['accountClass', false]]],
    'librefinance.savedreport.update': ['200', ['401', '403', '404', '422'],
      ['id', 'name', 'kind', 'from', 'through', 'columns', 'accountClass', 'updated_at'],
      [['spaceId', true], ['reportId', true]], [['name', true], ['kind', true], ['from', false], ['through', true], ['columns', false], ['accountClass', false]]],
    'librefinance.savedreport.archive': ['200', ['401', '403', '404', '422'], ['id', 'archived'],
      [['spaceId', true], ['reportId', true]], null],
    'librefinance.savedreport.deletepermanently': ['200', ['401', '403', '404', '422'], ['id', 'deleted'],
      [['spaceId', true], ['reportId', true]], null],
    'librefinance.import.coverage': ['200', ['401', '403', '404', '422'],
      ['sourceSystem', 'sourceCompanyId', 'kinds', 'sourceInventoryVerified', 'completeSourceMigration', 'note'],
      [['spaceId', true], ['sourceCompanyId', true], ['sourceSystem', false]], null],
    'librefinance.import.accounts': ['200', ['401', '403', '404', '422'],
      ['accounts', 'nextAfterId', 'sourceInventoryVerified', 'balanceReconciled'],
      [['spaceId', true], ['sourceCompanyId', true], ['sourceSystem', false], ['afterId', false]], null],
    'librefinance.import.preview': ['200', ['401', '403', '404', '422'],
      ['source', 'previewHash', 'total', 'counts', 'records', 'issues', 'ready'],
      [['spaceId', true]], [['exportJson', true]]],
    'librefinance.import.apply': ['200', ['401', '403', '404', '409', '422'],
      ['created', 'skipped', 'total', 'sourceSystem', 'previewHash', 'complete'],
      [['spaceId', true]], [['exportJson', true], ['previewHash', true], ['confirmed', false]]],
    'librefinance.inventory.preview': ['200', ['401', '403', '404', '422'],
      ['format', 'source', 'manifestHash', 'resources', 'summary', 'readOnly', 'notes'],
      [['spaceId', true]], [['inventoryJson', true]]],
  }
  assert.deepEqual(Object.keys(contracts).sort(), routes.map(route => route.route).sort())

  const sorted = list => [...list].sort((a, b) => a[0].localeCompare(b[0]))
  for (const route of routes) {
    const key = keyOf(route)
    const op = operations.get(key)
    const [success, errors, fields, parameters, body] = contracts[route.route]
    // The complete legacy specification still describes this exact operation.
    const old = legacy.paths[route.path.replace(/^\/apps/, '')]?.[route.request.toLowerCase()]
    assert(old, key + ': legacy operation missing')
    assert.deepEqual(old.security, [{ NextcloudAppPassword: [] }], key)
    // Known extractor convention, as in the rate-history pilot.
    const header = op.parameters.filter(p => p.in === 'header')
    assert.deepEqual(header.map(p => [p.name, p.required, p.schema.type]),
      [['OCS-APIRequest', true, 'boolean']], key)
    assert.deepEqual(op.security, [{ bearer_auth: [] }, { basic_auth: [] }], key)
    assert.deepEqual(sorted(op.parameters.filter(p => p.in !== 'header')
      .map(p => [p.name, Boolean(p.required)])), sorted(parameters), key)
    for (const p of op.parameters.filter(p => p.in === 'path')) {
      assert.equal(p.required, true, key + ': path ' + p.name)
    }
    if (body === null) {
      assert.equal(op.requestBody, undefined, key)
    } else {
      const schema = op.requestBody.content['application/json'].schema
      assert.deepEqual(sorted(Object.keys(schema.properties).map(name =>
        [name, (schema.required ?? []).includes(name)])), sorted(body), key)
    }
    // Declared statuses only; the extractor may add 401 for authenticated
    // routes whose existing error map does not return it.
    const expected = new Set([success, ...errors])
    const actual = new Set(Object.keys(op.responses))
    for (const status of expected) assert(actual.has(status), key + ': missing ' + status)
    for (const status of actual) {
      assert(expected.has(status) || status === '401', key + ': undeclared ' + status)
    }
    const ok = op.responses[success].content['application/json'].schema
    assert.equal(ok.type, 'object', key)
    assert(Object.keys(ok.properties).length >= fields.length, key)
    for (const field of fields) {
      assert(ok.required.includes(field) && ok.properties[field], key + ': ' + field)
    }
    for (const status of errors) {
      const error = op.responses[status].content?.['application/json']?.schema
      assert(error, key + ': ' + status + ' has a JSON body schema')
      // The extractor may compose a schema (allOf/oneOf/anyOf); flatten it
      // before comparing it with the declared LibreFinanceError shape.
      // allOf is a conjunction (merged); oneOf/anyOf are alternatives, each of
      // which must independently satisfy the envelope.
      const expand = schema => {
        let variants = [{
          object: schema.type === 'object',
          properties: { ...(schema.properties ?? {}) },
          required: [...(schema.required ?? [])],
        }]
        for (const sub of schema.allOf ?? []) {
          const subs = expand(sub)
          variants = variants.flatMap(a => subs.map(b => ({
            object: a.object || b.object,
            properties: { ...a.properties, ...b.properties },
            required: [...new Set([...a.required, ...b.required])],
          })))
        }
        for (const list of [schema.oneOf, schema.anyOf]) {
          if (!list) continue
          const alternatives = list.flatMap(expand)
          variants = variants.flatMap(a => alternatives.map(b => ({
            object: a.object || b.object,
            properties: { ...a.properties, ...b.properties },
            required: [...new Set([...a.required, ...b.required])],
          })))
        }
        return variants
      }
      const variants = expand(error)
      const framework401 = status === '401' && variants.every(v => !v.properties.error)
      for (const variant of variants) {
        if (framework401 || (status === '401' && !variant.properties.error)) {
          // 401 is also generated by the extractor for authenticated routes;
          // its own envelope is not LibreFinanceError. Only require an object.
          // When the extractor emits alternatives, the framework alternative
          // is accepted here and the application one is checked below.
          assert(variant.object, key + ': 401 envelope')
        } else if (status === '401') {
          // The application's real {error} shape is merged by the extractor
          // with the framework-generated {message} envelope.
          assert.deepEqual([variant.object, variant.required.includes('error'),
            Object.keys(variant.properties).filter(name => name !== 'message')],
          [true, true, ['error']], key + ': ' + status)
        } else {
          assert.deepEqual([variant.object, variant.required, Object.keys(variant.properties)],
            [true, ['error'], ['error']], key + ': ' + status)
        }
      }
    }
  }

  // Exact monetary and nullable semantics visible to clients.
  const schemaOf = (name, status = '200') =>
    operations.get(name).responses[status].content['application/json'].schema
  const ledger = schemaOf('GET ' + base + 'general-ledger')
  for (const field of ['openingMinor', 'closingMinor', 'pageOpeningMinor']) {
    assert.equal(ledger.properties[field].type, 'string', 'ledger ' + field)
  }
  assert.equal(ledger.properties.rows.items.properties.amountMinor.type, 'string')
  assert.equal(schemaOf('GET ' + base + 'profit-loss').properties.resultMinor.type, 'integer')
  assert.equal(schemaOf('GET ' + base + 'cash-flow').properties.isForecast.type, 'boolean')
  assert.equal(schemaOf('POST ' + base + 'imports/preview').properties.postingCreated.type, 'boolean')
  for (const name of ['GET ' + base + 'general-ledger', 'GET ' + base + 'general-ledger/export']) {
    const busy = operations.get(name).responses['429']
    assert.equal(busy.headers['Retry-After'].schema.type, 'string', name)
  }
  assert(operations.get('POST ' + base + 'imports').responses['201'])
  assert(!operations.get('POST ' + base + 'imports').responses['200'])
  assert(operations.get('POST ' + base + 'saved-reports').responses['201'])
  assert(operations.get('DELETE ' + base + 'saved-reports/{reportId}/permanent').responses['200'])
  console.log('Strict native OpenAPI group: 22 bank, report, saved-report, import and inventory operations verified')
} finally {
  rmSync(groupWork, { recursive: true, force: true })
}

// Native adaptation of accounts, journals, activity, movements, transfers and
// payment methods (#184). A third isolated run of the same locked
// generate-spec scans these controllers with the shared ApiController,
// ResponseDefinitions and the already-adapted groups (whose types live in the
// same file). Nothing here is a second schema generator; the legacy
// openapi.json, generate.php and CI stay unchanged until the #188 cutover.
const ledgerWork = mkdtempSync(join(tmpdir(), 'librefinance-openapi-ledger-'))
try {
  for (const file of ['appinfo/info.xml', 'lib/ResponseDefinitions.php',
    'lib/Controller/ApiController.php', 'lib/Controller/RateHistoryController.php',
    'lib/Controller/BankingController.php', 'lib/Controller/ImportController.php',
    'lib/Controller/InventoryController.php', 'lib/Controller/ReportController.php',
    // #187 types share ResponseDefinitions and must be scanned as well.
    'lib/Controller/SavedReportController.php', ...ledgerGroupFiles, ...group187Files]) {
    const target = join(ledgerWork, file)
    mkdirSync(dirname(target), { recursive: true })
    copyFileSync(file, target)
  }
  const output = join(ledgerWork, 'openapi.json')
  execFileSync('php', ['vendor-bin/openapi-extractor/vendor/bin/generate-spec',
    ledgerWork, output, '--openapi-version', '3.1.0'], { stdio: 'inherit' })
  const native = await Parser.validate(output)
  const legacy = JSON.parse(readFileSync('openapi.json', 'utf8'))
  const allRoutes = JSON.parse(readFileSync('tests/ci/routes-expected.json', 'utf8')).librefinance
  const routes = allRoutes.filter(route => ledgerGroupPrefixes.some(prefix => route.route.startsWith(prefix)))
  const methods = ['get', 'post', 'put', 'patch', 'delete']
  const keyOf = route => route.request + ' ' + route.path
  const operations = new Map(Object.entries(native.paths).flatMap(([path, item]) =>
    methods.filter(method => item[method]).map(method =>
      [method.toUpperCase() + ' ' + path.replace(/^\/index\.php/, ''), item[method]])))
  assert.equal(routes.length, 25)
  // The group's operations are exactly its route inventory.
  assert.deepEqual([...operations.keys()].filter(key => ledgerGroupKeys.has(key)).sort(),
    routes.map(keyOf).sort())
  // Every generated operation (this group and the already-adapted ones) is a
  // real, declared route: nothing is invented by the extractor.
  const declared = new Set(allRoutes.map(keyOf))
  for (const key of operations.keys()) assert(declared.has(key), key + ': not in routes-expected.json')
  // Explicitly excluded: routes of controllers that are not part of this
  // group and whose native adaptation is tracked by their own issue until
  // #188. They are reported, never silently counted.
  const excluded = allRoutes.filter(route => !operations.has(keyOf(route))).map(route => route.route)
  assert(excluded.includes('librefinance.page.index')) // HTML page, not an API route
  assert(excluded.includes('librefinance.reconciliation.candidates')
    || excluded.some(name => name.startsWith('librefinance.reconciliation.')))
  for (const name of excluded) {
    assert(!ledgerGroupPrefixes.some(prefix => name.startsWith(prefix)), name + ': group route excluded')
  }

  const base = '/apps/librefinance/api/spaces/{spaceId}/'
  const error = ['401', '403', '404']
  const importErrors = ['401', '403', '404', '422']
  const importApplyErrors = ['401', '403', '404', '409', '422']
  const movement = ['source', 'previewHash', 'total', 'counts', 'records', 'issues', 'ready', 'ledgerEntriesPosted', 'transfersImported']
  const transferPreview = ['source', 'previewHash', 'total', 'counts', 'records', 'issues', 'ready', 'statementLegsCreated', 'ledgerEntriesPosted']
  const importBody = [['exportJson', true]]
  const applyBody = [['exportJson', true], ['previewHash', true], ['confirmed', false]]
  const coverageParams = [['spaceId', true], ['sourceCompanyId', true], ['sourceSystem', false]]
  const accountBank = [['code', true], ['name', true], ['class', true], ['isBank', false], ['bankDetails', false],
    ['kind', false], ['parentId', false]]
  const accountHierarchyErrors = ['401', '403', '404', '409', '422']
  // [success status, other statuses, required response fields, parameters, body].
  // Mirrors the PHP signatures and the controllers' existing error maps.
  const contracts = {
    'librefinance.account.index': ['200', error, ['accounts'], [['spaceId', true]], null],
    'librefinance.account.create': ['201', ['401', '403', '404', '409', '422'],
      ['id', 'code', 'name', 'class', 'currency', 'is_bank', 'active', 'balance_minor', 'kind', 'parent_id'],
      [['spaceId', true]], accountBank],
    'librefinance.account.setkind': ['200', accountHierarchyErrors, ['id', 'kind'],
      [['spaceId', true], ['accountId', true]], [['kind', true]]],
    'librefinance.account.move': ['200', accountHierarchyErrors, ['id', 'parent_id'],
      // Known extractor mismatch (the `false` below is the extractor's view): ?int is
      // optional in the native schema, but the API contract is required and
      // nullable, asserted against the legacy operation. A missing parentId is
      // 422 invalid_parent; an explicit null moves to the root.
      [['spaceId', true], ['accountId', true]], [['parentId', false]]],
    'librefinance.account.templates': ['200', error, ['templates'], [['spaceId', true]], null],
    'librefinance.account.previewtemplate': ['200', ['401', '403', '404', '422'],
      ['template_id', 'version', 'create', 'unchanged', 'requires_confirmation', 'digest'],
      [['spaceId', true], ['templateId', true]], null],
    'librefinance.account.applytemplate': ['200', accountHierarchyErrors,
      ['templateId', 'version', 'created', 'unchanged'],
      [['spaceId', true], ['templateId', true]], [['previewHash', true], ['confirmed', true]]],
    'librefinance.account.update': ['200', ['401', '403', '404', '409', '422'],
      ['id', 'code', 'name', 'class', 'currency', 'is_bank', 'active'],
      [['spaceId', true], ['accountId', true]], [['name', true], ['active', false], ['bankDetails', false]]],
    'librefinance.account.deletionpreview': ['200', error, ['accountId', 'canDelete', 'reasons'],
      [['spaceId', true], ['accountId', true]], null],
    'librefinance.account.delete': ['200', ['401', '403', '404', '409'], ['id', 'deleted'],
      [['spaceId', true], ['accountId', true]], null],
    'librefinance.journal.index': ['200', error, ['journals', 'nextBeforeId'],
      [['spaceId', true], ['beforeId', false]], null],
    'librefinance.journal.create': ['201', ['401', '403', '404', '409', '422'], ['id', 'replayed'],
      [['spaceId', true]], [['debitId', true], ['creditId', true], ['amountMinor', true], ['date', true],
        ['memo', true], ['externalKey', true], ['categoryId', false], ['customFields', false],
        ['notesMarkdown', false], ['paymentMethodId', false]]],
    'librefinance.journal.reverse': ['200', ['401', '403', '404', '409', '422'], ['id', 'replayed'],
      [['spaceId', true], ['journalId', true]], null],
    'librefinance.activity.index': ['200', importErrors, ['items', 'nextCursor'],
      [['spaceId', true], ['cursor', false], ['direction', false], ['state', false], ['accountId', false],
        ['search', false], ['from', false], ['through', false]], null],
    'librefinance.movement.preview': ['200', importErrors, movement, [['spaceId', true]], importBody],
    'librefinance.movement.apply': ['200', importApplyErrors,
      ['created', 'skipped', 'total', 'source', 'bankEntriesPending', 'ledgerEntriesPosted', 'transfersImported', 'sourceInventoryVerified'],
      [['spaceId', true]], applyBody],
    'librefinance.movement.coverage': ['200', importErrors,
      ['sourceSystem', 'sourceCompanyId', 'mapped', 'targetPresent', 'missingTarget', 'pending', 'matched',
        'sourceInventoryVerified', 'balanceReconciled', 'completeSourceMigration'],
      coverageParams, null],
    'librefinance.movement.reconciliation': ['200', importErrors,
      ['sourceSystem', 'sourceCompanyId', 'accounts', 'nextAfterId', 'sourceInventoryVerified', 'balanceReconciled', 'note'],
      [...coverageParams, ['afterId', false]], null],
    'librefinance.transfer.preview': ['200', importErrors, transferPreview, [['spaceId', true]], importBody],
    'librefinance.transfer.apply': ['200', importApplyErrors,
      ['created', 'skipped', 'total', 'source', 'transfersPendingSourceMatch', 'statementLegsCreated', 'ledgerEntriesPosted', 'sourceInventoryVerified'],
      [['spaceId', true]], applyBody],
    'librefinance.transfer.coverage': ['200', importErrors,
      ['sourceSystem', 'sourceCompanyId', 'mapped', 'targetPresent', 'missingTarget', 'pendingSourceMatch',
        'statementLegsCreated', 'ledgerEntriesPosted', 'sourceInventoryVerified', 'transferLegsReconciled', 'completeSourceMigration'],
      coverageParams, null],
    'librefinance.paymentmethod.index': ['200', importErrors,
      ['methods', 'nextAfterId', 'supportedKinds', 'automaticProvidersConnected'],
      [['spaceId', true], ['afterId', false]], null],
    'librefinance.paymentmethod.create': ['201', importErrors, ['id', 'name', 'kind', 'bank_account_id', 'active'],
      [['spaceId', true]], [['name', true], ['kind', true], ['bankAccountId', false]]],
    'librefinance.paymentmethod.update': ['200', importApplyErrors, ['id', 'name', 'kind', 'bank_account_id', 'active'],
      [['spaceId', true], ['methodId', true]], [['name', true], ['bankAccountId', false], ['active', false]]],
    'librefinance.paymentmethod.delete': ['200', ['401', '403', '404', '409'], ['id', 'deleted'],
      [['spaceId', true], ['methodId', true]], null],
  }
  assert.deepEqual(Object.keys(contracts).sort(), routes.map(route => route.route).sort())

  const sorted = list => [...list].sort((a, b) => a[0].localeCompare(b[0]))
  const typeIs = (schema, type) => schema.type === type
    || (Array.isArray(schema.type) && schema.type.includes(type))
    || [...(schema.oneOf ?? []), ...(schema.anyOf ?? [])].some(sub => typeIs(sub, type))
  const allowsNull = schema => schema.nullable === true || typeIs(schema, 'null')
  // Strict OpenAPI 3.1 (JSON Schema 2020-12) check for the scalar shapes used here,
  // evaluated on example values. `nullable` is NOT a 3.1 keyword, so null is accepted
  // only through a real "null" type or a oneOf/anyOf alternative.
  const accepts = (schema, value) => {
    // This evaluator covers only type and oneOf/anyOf; refuse constraints it cannot honour.
    for (const keyword of ['enum', 'const', 'not', 'allOf', 'if', 'pattern', 'minimum', 'maximum', 'minLength', 'maxLength']) {
      if (keyword in schema) throw new Error('unsupported schema keyword in strict evaluator: ' + keyword)
    }
    if (schema.oneOf || schema.anyOf) {
      // Combinators always apply, also next to `type`. oneOf: exactly one
      // subschema matches; anyOf: at least one.
      const one = schema.oneOf ? schema.oneOf.filter(sub => accepts(sub, value)).length === 1 : true
      const any = schema.anyOf ? schema.anyOf.some(sub => accepts(sub, value)) : true
      if (!one || !any) return false
      if (schema.type === undefined) return true
    }
    const types = Array.isArray(schema.type) ? schema.type : [schema.type]
    return types.some(type => type === 'null' ? value === null
      : type === 'integer' ? Number.isInteger(value)
        : type === 'string' ? typeof value === 'string'
          : false)
  }
  const integerOnly = schema => accepts(schema, 7) && !accepts(schema, '7') && !accepts(schema, 7.5)
  const strictNullableInteger = schema => accepts(schema, null) && integerOnly(schema)
  // Controls for the validator itself: the 3.0-style marker must never count as strict 3.1.
  assert(!strictNullableInteger({ type: 'integer', nullable: true }), 'control: nullable keyword is not 3.1 null')
  assert(!accepts({ type: 'integer', nullable: true }, null), 'control: nullable keyword rejects null')
  assert(strictNullableInteger({ type: ['integer', 'null'] }), 'control: type union accepts null')
  assert(strictNullableInteger({ oneOf: [{ type: 'integer' }, { type: 'null' }] }), 'control: oneOf accepts null')
  assert(!strictNullableInteger({ type: 'integer' }), 'control: plain integer rejects null')
  assert(!accepts({ oneOf: [{ type: 'integer' }, { type: ['integer', 'null'] }] }, 7), 'control: overlapping oneOf rejects a double match')
  assert(!strictNullableInteger({ oneOf: [{ type: 'integer' }, { type: ['integer', 'null'] }] }), 'control: overlapping oneOf is not strict nullable')
  assert(strictNullableInteger({ anyOf: [{ type: 'integer' }, { type: ['integer', 'null'] }] }), 'control: overlapping anyOf accepts')
  assert(!accepts({ type: ['integer', 'null'], oneOf: [{ type: 'integer' }] }, null), 'control: sibling oneOf rejects null despite type')
  assert(accepts({ type: ['integer', 'null'], oneOf: [{ type: 'integer' }] }, 7), 'control: sibling oneOf accepts a matching integer')
  // Extractor limitation: the locked extractor emits `{type:'integer', nullable:true}` even
  // for 3.1.0. That is recorded here explicitly and is NOT counted as strict 3.1 client
  // compatibility; the PHP signature (?int) and the legacy `['integer','null']` stay the
  // behavioral reference. Every schema relying on the marker is listed and reported.
  const extractorNullMarkerOnly = []
  const stringOnly = schema => accepts(schema, 'x') && !accepts(schema, 7) && !accepts(schema, null)
  const nullableScalar = (schema, kind, where) => {
    const typed = kind === 'integer' ? integerOnly : stringOnly
    assert(typed({ ...schema, nullable: undefined }), where + ': ' + kind + ' typing')
    if (accepts(schema, null) && typed(schema)) return true
    // Only the exact known marker-only output is isolated; any other shape
    // (enum, bounds, combinators, ...) is not silently classified as the known limitation.
    const keys = Object.keys(schema).filter(key => !['description', 'default', 'format'].includes(key)).sort()
    assert.deepEqual(keys, ['nullable', 'type'], where + ': unexpected nullable schema shape ' + JSON.stringify(schema))
    assert(schema.nullable === true && schema.type === kind, where + ': no null representation')
    // Marker-only: the schema rejects null under OpenAPI 3.1, so native null
    // compatibility is BLOCKED (reported below), never counted as satisfied.
    extractorNullMarkerOnly.push(where)
    return false
  }
  const nullableInteger = (schema, where) => nullableScalar(schema, 'integer', where)
  assert.throws(() => nullableInteger({ type: 'integer', nullable: true, enum: [7] }, 'control enum'),
    'control: enum is not isolated as the known marker-only output')
  assert.throws(() => nullableScalar({ type: 'string' }, 'string', 'control plain string'), 'control: plain string has no null')
  extractorNullMarkerOnly.length = 0
  const nativeRequiredBlocked = []
  let blockedSummary = ''
  let legacyCompared = 0
  for (const route of routes) {
    const key = keyOf(route)
    const op = operations.get(key)
    const [success, errors, fields, parameters, body] = contracts[route.route]
    if (route.route === 'librefinance.account.move') {
      // The legacy contract: parentId is required and nullable.
      const legacyMove = legacy.paths[route.path.replace(/^\/apps/, '')]?.[route.request.toLowerCase()]
      assert(legacyMove, key + ': legacy operation missing')
      const legacyBody = legacyMove.requestBody.content['application/json'].schema
      assert((legacyBody.required ?? []).includes('parentId'), key + ': legacy parentId required')
      assert.deepEqual(legacyBody.properties.parentId.type, ['integer', 'null'], key)
    }
    // Same documented extractor convention as the earlier runs.
    assert.deepEqual(op.parameters.filter(p => p.in === 'header').map(p => [p.name, p.required, p.schema.type]),
      [['OCS-APIRequest', true, 'boolean']], key)
    assert.deepEqual(op.security, [{ bearer_auth: [] }, { basic_auth: [] }], key)
    assert.deepEqual(sorted(op.parameters.filter(p => p.in !== 'header')
      .map(p => [p.name, Boolean(p.required)])), sorted(parameters), key)
    for (const p of op.parameters.filter(p => p.in === 'path')) {
      assert.equal(p.required, true, key + ': path ' + p.name)
    }
    if (body === null) {
      assert.equal(op.requestBody, undefined, key)
    } else {
      const schema = op.requestBody.content['application/json'].schema
      // The move body's parentId requiredness is checked in the move-specific
      // branch below (optional = BLOCKED, required = correct).
      const requiredOf = name => route.route === 'librefinance.account.move' && name === 'parentId'
        ? false : (schema.required ?? []).includes(name)
      assert.deepEqual(sorted(Object.keys(schema.properties).map(name => [name, requiredOf(name)])), sorted(body), key)
      if (route.route === 'librefinance.account.create') {
        // Omitting parentId stays valid (optional); a present field must accept null.
        nullableInteger(schema.properties.parentId, key + ' parentId')
      }
      if (route.route === 'librefinance.account.move') {
        // Clients generated from the native schema must still be able to move to the root.
        nullableInteger(schema.properties.parentId, key + ' parentId')
        if (!(schema.required ?? []).includes('parentId')) {
          // The legacy contract and docs/API.md require parentId; the locked
          // extractor emits ?int as optional. Blocked, not satisfied.
          nativeRequiredBlocked.push(key + ' parentId')
        }
      }
    }
    // Exactly the declared statuses; the create routes answer 201, never 200.
    assert.deepEqual(Object.keys(op.responses).sort(), [success, ...errors].sort(), key)
    const ok = op.responses[success].content['application/json'].schema
    assert.equal(ok.type, 'object', key)
    for (const field of fields) {
      assert(ok.required.includes(field) && ok.properties[field], key + ': ' + field)
    }
    for (const status of errors) {
      const schema = op.responses[status].content?.['application/json']?.schema
      assert(schema, key + ': ' + status + ' has a JSON body schema')
      // allOf is a conjunction (merged); every oneOf/anyOf alternative must
      // independently satisfy the envelope.
      const expandErrors = node => {
        let variants = [{
          object: node.type === 'object',
          properties: { ...(node.properties ?? {}) },
          required: [...(node.required ?? [])],
        }]
        const combine = subs => {
          variants = variants.flatMap(a => subs.map(b => ({
            object: a.object || b.object,
            properties: { ...a.properties, ...b.properties },
            required: [...new Set([...a.required, ...b.required])],
          })))
        }
        for (const sub of node.allOf ?? []) combine(expandErrors(sub))
        for (const list of [node.oneOf, node.anyOf]) {
          if (list) combine(list.flatMap(expandErrors))
        }
        return variants
      }
      const variants = expandErrors(schema)
      for (const variant of variants) {
        if (status === '401' && !variant.properties.error) {
          // Framework-generated 401 envelope; only an object is required.
          assert(variant.object, key + ': 401 envelope')
        } else {
          assert(variant.required.includes('error') && variant.properties.error?.type === 'string',
            key + ': ' + status + ' error envelope')
        }
      }
    }
    // Compare with the complete legacy specification where it describes the
    // operation; it is never modified here.
    const old = legacy.paths[route.path.replace(/^\/apps/, '')]?.[route.request.toLowerCase()]
    if (old) {
      ++legacyCompared
      assert(old.responses[success], key + ': legacy success status')
      const legacyPath = old.parameters.filter(p => p.in === 'path').map(p => p.name).sort()
      assert.deepEqual(op.parameters.filter(p => p.in === 'path').map(p => p.name).sort(), legacyPath, key)
    }
  }

  const schemaOf = (name, status = '200') =>
    operations.get(name).responses[status].content['application/json'].schema
  // Journal list: scalar typing normalised in the controller.
  const journal = schemaOf('GET ' + base + 'journals').properties.journals.items
  assert.equal(journal.properties.created_at.type, 'integer')
  assert(journal.required.includes('created_at') && journal.required.includes('reversed_journal_id'))
  assert(typeIs(journal.properties.reversed_journal_id, 'integer'))
  assert(allowsNull(journal.properties.reversed_journal_id))
  assert(allowsNull(journal.properties.payment_method_id) && allowsNull(journal.properties.category_id))
  assert(allowsNull(journal.properties.notes_md))
  assert.equal(journal.properties.postings.items.properties.amountMinor.type, 'integer')
  // LedgerService returns [] (not {}) when a journal has no custom fields, and
  // the controller preserves it: the schema must accept both the empty list
  // and a populated string-keyed map (control: the map branch stays typed).
  const customFields = journal.properties.custom_fields
  assert(journal.required.includes('custom_fields'))
  const customVariants = [customFields, ...(customFields.oneOf ?? []), ...(customFields.anyOf ?? [])]
  assert(customVariants.some(sub => typeIs(sub, 'object')), 'custom_fields accepts a populated map')
  assert(customVariants.some(sub => typeIs(sub, 'array') && (sub.maxItems === 0 || sub.items === undefined
    || sub.items === false || Object.keys(sub.items).length === 0 || sub.items.not !== undefined)),
  'custom_fields accepts the empty-array representation')
  assert(allowsNull(schemaOf('GET ' + base + 'journals').properties.nextBeforeId))
  // Accounts: exact integer balance, nullable bank identifiers.
  const account = schemaOf('GET ' + base + 'accounts').properties.accounts.items
  assert.equal(account.properties.balance_minor.type, 'integer')
  assert.equal(account.properties.is_bank.type, 'boolean')
  for (const name of ['iban', 'swift_bic', 'institution_name', 'logo_version', 'currencyPrecision']) {
    assert(account.required.includes(name) && allowsNull(account.properties[name]), 'account ' + name)
  }
  const created = schemaOf('POST ' + base + 'accounts', '201')
  assert(created.properties.iban && !created.required.includes('iban'), 'created bank details are optional')
  // Hierarchy: group/leaf kind and a nullable parent on every account shape.
  for (const [shape, label] of [[account, 'GET ' + base + 'accounts 200 accounts[].parent_id'],
    [created, 'POST ' + base + 'accounts 201 parent_id']]) {
    assert(shape.required.includes('kind') && shape.properties.kind.type === 'string')
    assert(shape.required.includes('parent_id'))
    nullableInteger(shape.properties.parent_id, label)
  }
  nullableInteger(schemaOf('PUT ' + base + 'accounts/{accountId}/parent').properties.parent_id,
    'PUT ' + base + 'accounts/{accountId}/parent 200 parent_id')
  if (extractorNullMarkerOnly.length > 0) {
    console.log('BLOCKED native strict 3.1 null compatibility (extractor emits nullable keyword only): ' + [...new Set(extractorNullMarkerOnly)].join('; '))
  }
  if (nativeRequiredBlocked.length > 0) {
    console.log('BLOCKED native required-field fidelity (extractor emits ?int as optional): ' + nativeRequiredBlocked.join('; '))
  }
  // The locked extractor cannot emit strict 3.1 null or a required ?int body field
  // yet (upstream limitation, outside this repository). Only this exact, known set
  // is tolerated and it is never reported as satisfied: any new or changed blocked
  // schema fails, and a fixed extractor (empty set) must be reflected here.
  nullableScalar(schemaOf('POST ' + base + 'account-templates/{templateId}/preview').properties.create.items.properties.parent,
    'string', 'POST ' + base + 'account-templates/{templateId}/preview 200 create[].parent')
  const knownBlocked = [
    'PUT /apps/librefinance/api/spaces/{spaceId}/accounts/{accountId}/parent parentId',
    'POST /apps/librefinance/api/spaces/{spaceId}/accounts parentId',
    'GET ' + base + 'accounts 200 accounts[].parent_id',
    'POST ' + base + 'accounts 201 parent_id',
    'PUT ' + base + 'accounts/{accountId}/parent 200 parent_id',
    'POST ' + base + 'account-templates/{templateId}/preview 200 create[].parent',
  ]
  assert.deepEqual([...extractorNullMarkerOnly].sort(), [...knownBlocked].sort(),
    'native strict 3.1 null blockers drifted from the known extractor limitation')
  assert.deepEqual(nativeRequiredBlocked, [knownBlocked[0]],
    'native required-field blockers drifted from the known extractor limitation')
  blockedSummary = ' [UNPROVEN native strict 3.1: ' + knownBlocked.length + ' schemas blocked by extractor, not satisfied]'
  const templatePreview = schemaOf('POST ' + base + 'account-templates/{templateId}/preview')
  assert.equal(templatePreview.properties.requires_confirmation.type, 'boolean')
  assert.equal(templatePreview.properties.create.items.properties.kind.type, 'string')
  assert(allowsNull(templatePreview.properties.create.items.properties.parent))
  assert.equal(schemaOf('GET ' + base + 'account-templates').properties.templates.items.properties.accountCount.type, 'integer')
  assert.equal(schemaOf('POST ' + base + 'account-templates/{templateId}/apply').properties.created.items.type, 'string')
  // Activity: source-specific fields are optional, links are nullable.
  const item = schemaOf('GET ' + base + 'activity').properties.items.items
  for (const name of ['totalMinor', 'paidMinor', 'reversal', 'reference']) {
    assert(item.properties[name] && !item.required.includes(name), 'activity optional ' + name)
  }
  for (const name of ['accountId', 'obligationId', 'invoiceId']) {
    assert(item.required.includes(name) && allowsNull(item.properties[name]), 'activity ' + name)
  }
  assert.equal(item.properties.amountMinor.type, 'integer')
  assert.equal(item.properties.countsAsCash.type, 'boolean')
  // Payment methods and staged imports.
  const method = schemaOf('GET ' + base + 'payment-methods').properties.methods.items
  assert(method.required.includes('bank_account_id') && allowsNull(method.properties.bank_account_id))
  assert.equal(schemaOf('GET ' + base + 'payment-methods').properties.automaticProvidersConnected.type, 'boolean')
  assert.equal(schemaOf('POST ' + base + 'movement-preview').properties.ledgerEntriesPosted.type, 'integer')
  assert.equal(schemaOf('POST ' + base + 'transfer-import').properties.transfersPendingSourceMatch.type, 'boolean')
  assert(allowsNull(schemaOf('GET ' + base + 'movement-reconciliation').properties.nextAfterId))
  // Status semantics: create routes answer 201 only; applying an import stays 200.
  for (const name of ['POST ' + base + 'accounts', 'POST ' + base + 'journals', 'POST ' + base + 'payment-methods']) {
    assert(operations.get(name).responses['201'] && !operations.get(name).responses['200'], name)
  }
  for (const name of ['POST ' + base + 'movement-import', 'POST ' + base + 'transfer-import']) {
    assert(operations.get(name).responses['200'] && !operations.get(name).responses['201'], name)
  }
  console.log('Strict native OpenAPI ledger group: 20 account, journal, activity, movement, transfer and payment-method operations verified ('
    + legacyCompared + ' compared with the legacy specification, ' + excluded.length + ' routes of other controllers excluded)' + blockedSummary)
} finally {
  rmSync(ledgerWork, { recursive: true, force: true })
}

// Native adaptation of the workspace and environment authority, catalogue,
// SaaS, governance, logo and search controllers (#187). The same official,
// locked generate-spec runs over an isolated copy of every adapted
// controller. Business rules, URLs, methods and access are unchanged; the
// installed HTTP suites remain the behavioural evidence and the legacy
// openapi.json is not replaced. Excluded and not adapted here: the page route
// (PageController) and the controllers of the other groups, see docs/OPENAPI.md.
const group187Work = mkdtempSync(join(tmpdir(), 'librefinance-openapi-187-'))
try {
  // The shared ResponseDefinitions needs every controller that uses its types.
  for (const file of ['appinfo/info.xml', 'lib/ResponseDefinitions.php',
    'lib/Controller/ApiController.php', 'lib/Controller/RateHistoryController.php',
    'lib/Controller/BankingController.php', 'lib/Controller/ImportController.php',
    'lib/Controller/InventoryController.php', 'lib/Controller/ReportController.php',
    'lib/Controller/SavedReportController.php', ...ledgerGroupFiles, ...group187Files]) {
    const target = join(group187Work, file)
    mkdirSync(dirname(target), { recursive: true })
    copyFileSync(file, target)
  }
  const output = join(group187Work, 'openapi.json')
  execFileSync('php', ['vendor-bin/openapi-extractor/vendor/bin/generate-spec',
    group187Work, output, '--openapi-version', '3.1.0'], { stdio: 'inherit' })
  const native = await Parser.validate(output)
  // GovernanceController /api/admin/... uses the administration scope: the
  // extractor writes it to its own file, not to the default specification.
  const adminOutput = join(group187Work, 'openapi-administration.json')
  assert(existsSync(adminOutput), 'administration scope specification is generated')
  const admin = await Parser.validate(adminOutput)
  const legacy = JSON.parse(readFileSync('openapi.json', 'utf8'))
  const routes = group187Routes
  const methods = ['get', 'post', 'put', 'patch', 'delete']
  const collect = spec => new Map(Object.entries(spec.paths).flatMap(([path, item]) =>
    methods.filter(method => item[method]).map(method =>
      [method.toUpperCase() + ' ' + path.replace(/^\/index\.php/, ''), item[method]])))
  const keyOf = route => route.request + ' ' + route.path
  // Complete inventory of every scanned controller (this group plus the ones
  // scanned with it for the shared ResponseDefinitions): nothing extracted
  // may be missing or unexpected before the group is selected.
  const scannedPrefixes = [...group187Prefixes, ...ledgerGroupPrefixes, ...['ratehistory', 'banking', 'import',
    'inventory', 'report', 'savedreport'].map(name => 'librefinance.' + name + '.')]
  const scannedKeys = JSON.parse(readFileSync('tests/ci/routes-expected.json', 'utf8'))
    .librefinance.filter(route => scannedPrefixes.some(prefix => route.route.startsWith(prefix)))
    .map(keyOf)
  const extracted = [...collect(native).keys(), ...collect(admin).keys()]
  assert.equal(new Set(extracted).size, extracted.length, 'no operation in both scopes')
  assert.deepEqual(extracted.sort(), [...scannedKeys].sort())
  const inGroup = operations => new Map([...operations].filter(([key]) => group187Keys.has(key)))
  const adminNames = ['show', 'configure', 'groups', 'delegates', 'grantdelegate',
    'revokedelegate', 'contexts', 'provision', 'archive', 'restore', 'bind']
    .map(name => 'librefinance.governance.' + name)
  const adminKeys = routes.filter(route => adminNames.includes(route.route)).map(keyOf)
  assert.equal(adminKeys.length, 11)
  const defaultOperations = inGroup(collect(native))
  const adminOperations = inGroup(collect(admin))
  assert.deepEqual([...adminOperations.keys()].sort(), [...adminKeys].sort())
  for (const key of adminKeys) assert(!defaultOperations.has(key), key + ' stays out of the default scope')
  const operations = new Map([...defaultOperations, ...adminOperations])
  assert.equal(routes.length, 89)
  assert.deepEqual([...operations.keys()].sort(), routes.map(keyOf).sort())
  // Excluded, non-API route: the HTML page is never part of the specification.
  for (const spec of [native, admin]) {
    assert(!Object.keys(spec.paths).some(path => /^\/index\.php\/apps\/librefinance\/?$/.test(path)))
  }

  // Declared contract per route, mirroring the PHP signatures and ApiController::respond:
  // [success, other statuses, required response fields, parameters, body properties].
  // Parameters and body use 'name' (required) or 'name?' (optional).
  const std = '401,403,404,422'
  const conflict = '401,403,404,409,422'
  const invitation = 'id,spaceId,recipientUid,role,status,expiresAt,revision,createdAt,acceptedAt,revokedAt'
  const policy = 'key,type,contractVersion,supportedScopes,allowChildOverride,effectiveValue,sourceScope,sourceIdentifier,blockedBy,allowedValues,maxAllowed,editableByCurrentActor,revision,inherited'
  const customField = 'id,entityKind,key,label,type,required,active,visible,apiVisible,help,sortOrder,columnSpan,options'
  const fieldBody = 'key,label,type,required?,options?,visible?,help?,sortOrder?,columnSpan?,apiVisible?'
  const fieldUpdate = 'label,required?,active?,visible?,help?,sortOrder?,columnSpan?,apiVisible?'
  const contactFields = 'id,name,kind,email,tax_id,active,profile,custom_fields'
  const itemFields = 'id,sku,name,kind,description,unit_price_minor,currency,active,unit_code,unit_label,sale_price_minor,purchase_price_minor,pricing_mapping,custom_fields'
  const itemPricing = 'unitCode?,unitLabel?,salePriceMinor?,purchasePriceMinor?'
  const environment = 'contractVersion,environment'
  const audit = 'events,nextBeforeId'
  const contracts = {
    'librefinance.category.index': ['200', std, 'categories,nextAfterId', 'spaceId,afterId?', null],
    'librefinance.category.create': ['201', conflict, 'id,code,name,kind,parent_id,account_id,effective_account_id,active,color',
      'spaceId', 'code,name,kind,parentId?,accountId?,color?'],
    'librefinance.category.update': ['200', std, 'id,name,color,active', 'spaceId,categoryId', 'name,color,active?'],
    'librefinance.company.index': ['200', std, 'companies,nextAfterId', 'spaceId,afterId?,search?', null],
    'librefinance.company.create': ['201', conflict, 'id,legal_name,trade_name,country,tax_id,municipal_registration,state_registration,brand_color,active,custom_fields,logo_version,created_at,updated_at',
      'spaceId', 'legalName,country?,taxId?,tradeName?,municipalRegistration?,stateRegistration?,customFields?,profile?'],
    'librefinance.company.update': ['200', conflict, 'id,legal_name,trade_name,country,tax_id,municipal_registration,state_registration,active,custom_fields,updated_at',
      'spaceId,companyId', 'legalName,country?,taxId?,tradeName?,municipalRegistration?,stateRegistration?,active?,customFields?,profile?'],
    'librefinance.companylogo.upload': ['200', std, 'companyId,logoVersion', 'spaceId,companyId', 'imageBase64'],
    'librefinance.companylogo.delete': ['200', std, 'companyId,logoVersion', 'spaceId,companyId', null],
    'librefinance.companylogo.image': ['200', std, null, 'spaceId,companyId', null],
    'librefinance.bankaccountlogo.upload': ['200', std, 'accountId,logoVersion', 'spaceId,accountId', 'imageBase64'],
    'librefinance.bankaccountlogo.delete': ['200', std, 'accountId,logoVersion', 'spaceId,accountId', null],
    'librefinance.bankaccountlogo.image': ['200', std, null, 'spaceId,accountId', null],
    'librefinance.contact.index': ['200', std, 'contacts,nextAfterId', 'spaceId,afterId?,search?', null],
    'librefinance.contact.create': ['201', std, contactFields, 'spaceId', 'name,kind?,email?,taxId?,customFields?,profile?'],
    'librefinance.contact.update': ['200', std, contactFields, 'spaceId,contactId', 'name,kind,email?,taxId?,active?,customFields?,profile?'],
    'librefinance.customfield.index': ['200', std, 'fields,entityKind,supportedEntities,supportedTypes', 'spaceId', null],
    'librefinance.customfield.create': ['201', conflict, customField, 'spaceId', fieldBody],
    'librefinance.customfield.update': ['200', std, customField, 'spaceId,fieldId', fieldUpdate],
    'librefinance.customfield.indexforentity': ['200', std, 'fields,entityKind,supportedEntities,supportedTypes', 'spaceId,entityKind', null],
    'librefinance.customfield.createforentity': ['201', conflict, customField, 'spaceId,entityKind', fieldBody],
    'librefinance.customfield.updateforentity': ['200', std, customField, 'spaceId,entityKind,fieldId', fieldUpdate],
    'librefinance.dashboardlayout.index': ['200', std, 'widgets', 'spaceId', null],
    'librefinance.dashboardlayout.save': ['200', std, 'widgets', 'spaceId', 'widgets'],
    'librefinance.dashboardlayout.reset': ['200', std, 'widgets', 'spaceId', null],
    'librefinance.environment.index': ['200', std, 'contractVersion,environments,nextCursor', '', null],
    'librefinance.environment.admingroups': ['200', std, 'groups,nextOffset', 'search?,offset?', null],
    'librefinance.environment.audit': ['200', std, 'contractVersion,environmentId,events,nextBeforeId', 'gid,beforeId?', null],
    'librefinance.environment.enable': ['200', conflict + ',423', environment, 'gid', 'enabled'],
    'librefinance.environment.recovergroup': ['200', conflict + ',423', environment, 'gid', 'reasonCode'],
    'librefinance.environment.provision': ['200', conflict + ',423', environment, 'environmentId', null],
    'librefinance.governance.capabilities': ['200', std, 'managed,canCreate', '', null],
    'librefinance.governance.scoped': ['200', std, 'governanceGroup,groupGoverned,canChangeGroupGrants,canGrantManager', 'spaceId', null],
    'librefinance.governance.show': ['200', std, 'managed', '', null],
    'librefinance.governance.configure': ['200', std, 'managed', '', 'managed'],
    'librefinance.governance.groups': ['200', std, 'groups,nextOffset', 'search?,offset?', null],
    'librefinance.governance.delegates': ['200', std, 'delegates', 'gid', null],
    'librefinance.governance.grantdelegate': ['201', std, 'uid,group', 'gid', 'uid'],
    'librefinance.governance.revokedelegate': ['200', std, 'revoked', 'gid,uid', null],
    'librefinance.governance.contexts': ['200', std, 'contexts', '', null],
    'librefinance.governance.provision': ['201', std, 'id,name,kind,currency,accent_color,role', '', 'name,kind,gid,currency?'],
    'librefinance.governance.archive': ['200', conflict, 'id,name,archived', 'spaceId', null],
    'librefinance.governance.restore': ['200', conflict, 'id,name,archived', 'spaceId', null],
    'librefinance.governance.bind': ['200', conflict, 'spaceId,governanceGroup', 'spaceId', 'gid'],
    'librefinance.item.index': ['200', std, 'items,nextAfterId', 'spaceId,afterId?,search?', null],
    'librefinance.item.create': ['201', conflict, itemFields, 'spaceId', 'sku,name,kind,unitPriceMinor,description?,customFields?,' + itemPricing],
    'librefinance.item.update': ['200', conflict, itemFields, 'spaceId,itemId', 'sku,name,kind,unitPriceMinor,description?,active?,customFields?,' + itemPricing],
    'librefinance.module.index': ['200', std, 'modules', 'spaceId', null],
    'librefinance.module.toggle': ['200', std, 'id,enabled,blockedByPolicy', 'spaceId,moduleId', 'enabled'],
    'librefinance.saasexternalinvitation.inbox': ['200', std, 'invitations,nextAfterId', 'afterId?', null],
    'librefinance.saasexternalinvitation.index': ['200', std, 'invitations,nextAfterId', 'spaceId,afterId?', null],
    'librefinance.saasexternalinvitation.create': ['201', conflict, invitation, 'spaceId', 'recipientUid,role,expiresAt,expectedRevision?'],
    'librefinance.saasexternalinvitation.accept': ['200', conflict, invitation, 'spaceId,invitationId', 'expectedRevision'],
    'librefinance.saasexternalinvitation.revoke': ['200', conflict, invitation, 'spaceId,invitationId,expectedRevision', null],
    'librefinance.saasexternalinvitation.history': ['200', std, 'events,nextAfterId', 'spaceId,afterId?', null],
    'librefinance.saaspolicyaudit.instance': ['200', std, audit, 'beforeId?', null],
    'librefinance.saaspolicyaudit.environment': ['200', std + ',423', audit, 'environmentId,beforeId?', null],
    'librefinance.saaspolicyaudit.workspace': ['200', std, audit, 'spaceId,beforeId?', null],
    'librefinance.saaspolicyaudit.user': ['200', std, audit, 'spaceId,beforeId?', null],
    'librefinance.saaspolicy.effective': ['200', std + ',423', 'policies', 'environmentId', null],
    'librefinance.saaspolicy.readenvironment': ['200', std + ',423', policy, 'environmentId,policyKey', null],
    'librefinance.saaspolicy.writeenvironment': ['200', conflict + ',423', policy, 'environmentId,policyKey', 'valueJson,expectedRevision'],
    'librefinance.saaspolicy.clearenvironment': ['200', conflict + ',423', policy, 'environmentId,policyKey,expectedRevision', null],
    'librefinance.saaspolicy.effectiveuser': ['200', std, 'policies', 'spaceId', null],
    'librefinance.saaspolicy.readuser': ['200', std, policy, 'spaceId,policyKey', null],
    'librefinance.saaspolicy.writeuser': ['200', conflict, policy, 'spaceId,policyKey', 'valueJson,expectedRevision'],
    'librefinance.saaspolicy.clearuser': ['200', conflict, policy, 'spaceId,policyKey,expectedRevision', null],
    'librefinance.saaspolicy.effectiveworkspace': ['200', std, 'policies', 'spaceId', null],
    'librefinance.saaspolicy.readworkspace': ['200', std, policy, 'spaceId,policyKey', null],
    'librefinance.saaspolicy.writeworkspace': ['200', conflict, policy, 'spaceId,policyKey', 'valueJson,expectedRevision'],
    'librefinance.saaspolicy.clearworkspace': ['200', conflict, policy, 'spaceId,policyKey,expectedRevision', null],
    'librefinance.saaspolicy.index': ['200', std, 'policies', '', null],
    'librefinance.saaspolicy.read': ['200', std, policy, 'policyKey', null],
    'librefinance.saaspolicy.write': ['200', conflict, policy, 'policyKey', 'valueJson,expectedRevision'],
    'librefinance.saaspolicy.clear': ['200', conflict, policy, 'policyKey,expectedRevision', null],
    'librefinance.saasworkspace.index': ['200', std + ',423', 'workspaces,nextAfterId', 'environmentId,afterId?', null],
    'librefinance.saasworkspace.create': ['201', conflict + ',423', 'id,name,kind,currency,ownerUid,environmentId', 'environmentId',
      'name,ownerUid,idempotencyKey,kind?,currency?,color?,legalName?,companyCountry?,companyTaxId?'],
    'librefinance.search.index': ['200', std, 'query,type,results,limitPerType', 'spaceId,query,type?', null],
    'librefinance.space.index': ['200', std, 'spaces', '', null],
    'librefinance.space.create': ['201', std, 'id,name,kind,currency,accent_color,role', '', 'name,kind?,currency?,color?'],
    'librefinance.space.archived': ['200', std, 'spaces', '', null],
    'librefinance.space.rename': ['200', conflict, 'id,name,accent_color,archived', 'spaceId', 'name,color?'],
    'librefinance.space.archive': ['200', conflict, 'id,name,archived', 'spaceId', null],
    'librefinance.space.restore': ['200', conflict, 'id,name,archived', 'spaceId', null],
    'librefinance.space.members': ['200', conflict, 'members,grantRevision,canManageMembers', 'spaceId', null],
    'librefinance.space.share': ['200', conflict + ',428', 'ok', 'spaceId', 'uid,role?,expectedRevision?'],
    'librefinance.space.groups': ['200', std, 'groups', 'spaceId', null],
    'librefinance.space.sharegroup': ['200', std, 'ok', 'spaceId', 'gid,role?'],
    'librefinance.space.unshare': ['200', conflict + ',428', 'ok', 'spaceId,uid,expectedRevision?', null],
    'librefinance.space.unsharegroup': ['200', std, 'ok', 'spaceId,gid', null],
  }
  assert.deepEqual(Object.keys(contracts).sort(), routes.map(route => route.route).sort())

  const list = text => text === '' || text === null ? [] : text.split(',')
  const pairs = text => text === null ? null : list(text).map(name =>
    name.endsWith('?') ? [name.slice(0, -1), false] : [name, true])
  const sorted = items => [...items].sort((a, b) => a[0].localeCompare(b[0]))
  // allOf is a conjunction; oneOf/anyOf are alternatives (see the group above).
  const expand = schema => {
    let variants = [{ object: schema.type === 'object', properties: { ...(schema.properties ?? {}) },
      required: [...(schema.required ?? [])] }]
    for (const sub of schema.allOf ?? []) {
      const subs = expand(sub)
      variants = variants.flatMap(a => subs.map(b => ({ object: a.object || b.object,
        properties: { ...a.properties, ...b.properties },
        required: [...new Set([...a.required, ...b.required])] })))
    }
    for (const alternatives of [schema.oneOf, schema.anyOf]) {
      if (!alternatives) continue
      const expanded = alternatives.flatMap(expand)
      variants = variants.flatMap(a => expanded.map(b => ({ object: a.object || b.object,
        properties: { ...a.properties, ...b.properties },
        required: [...new Set([...a.required, ...b.required])] })))
    }
    return variants
  }
  for (const route of routes) {
    const key = keyOf(route)
    const op = operations.get(key)
    const [success, errorText, fieldText, parameterText, bodyText] = contracts[route.route]
    const errors = list(errorText)
    const binary = fieldText === null
    // The complete legacy specification still describes this exact operation.
    const old = legacy.paths[route.path.replace(/^\/apps/, '')]?.[route.request.toLowerCase()]
    assert(old, key + ': legacy operation missing')
    assert.deepEqual(old.security, [{ NextcloudAppPassword: [] }], key)
    // Known extractor convention, as in the previous groups.
    const header = (op.parameters ?? []).filter(p => p.in === 'header')
    // Binary logo reads are #[NoCSRFRequired] (plain browser image requests),
    // so the extractor correctly omits the OCS-APIRequest header for them.
    assert.deepEqual(header.map(p => [p.name, p.required, p.schema.type]),
      binary ? [] : [['OCS-APIRequest', true, 'boolean']], key)
    assert.deepEqual(op.security, [{ bearer_auth: [] }, { basic_auth: [] }], key)
    const actualParameters = (op.parameters ?? []).filter(p => p.in !== 'header')
    assert.deepEqual(sorted(actualParameters.map(p => [p.name, Boolean(p.required)])),
      sorted(pairs(parameterText)), key)
    for (const p of actualParameters.filter(p => p.in === 'path')) {
      assert.equal(p.required, true, key + ': path ' + p.name)
    }
    // Every URL placeholder is a declared path parameter (exact live URLs).
    const placeholders = [...route.path.matchAll(/\{(\w+)\}/g)].map(match => match[1]).sort()
    assert.deepEqual(actualParameters.filter(p => p.in === 'path').map(p => p.name).sort(), placeholders, key)
    if (bodyText === null) {
      assert.equal(op.requestBody, undefined, key)
    } else {
      const schema = op.requestBody.content['application/json'].schema
      assert.deepEqual(sorted(Object.keys(schema.properties).map(name =>
        [name, (schema.required ?? []).includes(name)])), sorted(pairs(bodyText)), key)
    }
    // Declared statuses only; the extractor may add 401 for authenticated routes.
    const expected = new Set([success, ...errors])
    const actual = new Set(Object.keys(op.responses))
    for (const status of expected) assert(actual.has(status), key + ': missing ' + status)
    for (const status of actual) {
      assert(expected.has(status) || status === '401', key + ': undeclared ' + status)
    }
    if (binary) {
      // Binary logo: dynamic image type, never an object placeholder.
      const content = op.responses[success].content
      assert.deepEqual(Object.keys(content).sort(), ['image/jpeg', 'image/png', 'image/webp'], key)
      for (const mime of Object.keys(content)) {
        assert.deepEqual([content[mime].schema.type, content[mime].schema.format], ['string', 'binary'], key)
      }
      for (const name of ['Cache-Control', 'X-Content-Type-Options']) {
        assert(op.responses[success].headers?.[name], key + ': header ' + name)
      }
      assert.equal(op.requestBody, undefined, key)
    } else {
      const ok = op.responses[success].content['application/json'].schema
      assert.equal(ok.type, 'object', key)
      for (const field of list(fieldText)) {
        assert(ok.required.includes(field) && ok.properties[field], key + ': ' + field)
      }
    }
    for (const status of errors) {
      const error = op.responses[status].content?.['application/json']?.schema
      assert(error, key + ': ' + status + ' has a JSON body schema')
      const variants = expand(error)
      for (const variant of variants) {
        if (status === '401' && !variant.properties.error) {
          assert(variant.object, key + ': 401 envelope') // framework alternative
        } else if (status === '401') {
          assert.deepEqual([variant.object, variant.required.includes('error'),
            Object.keys(variant.properties).filter(name => name !== 'message')],
          [true, true, ['error']], key + ': ' + status)
        } else {
          assert.deepEqual([variant.object, variant.required, Object.keys(variant.properties)],
            [true, ['error'], ['error']], key + ': ' + status)
        }
      }
    }
  }

  // Status, nullable and exact-value semantics visible to clients.
  const base = '/apps/librefinance/api/spaces/{spaceId}/'
  const body = (key, status = '200') => operations.get(key).responses[status].content['application/json'].schema
  const serialized = value => JSON.stringify(value)
  for (const key of ['POST ' + base + 'categories', 'POST ' + base + 'companies',
    'POST ' + base + 'contacts', 'POST ' + base + 'items', 'POST ' + base + 'company-fields',
    'POST ' + base + 'custom-fields/{entityKind}', 'POST /apps/librefinance/api/spaces',
    'POST /apps/librefinance/api/admin/groups/{gid}/delegates',
    'POST /apps/librefinance/api/saas/v1/workspaces/{spaceId}/invitations',
    'POST /apps/librefinance/api/saas/v1/environments/{environmentId}/workspaces']) {
    assert(operations.get(key).responses['201'], key + ': 201')
    assert(!operations.get(key).responses['200'], key + ': no 200')
  }
  assert(operations.get('POST ' + base + 'companies/{companyId}/logo').responses['200'])
  assert(operations.get('PUT /apps/librefinance/api/saas/v1/admin/groups/{gid}/enablement').responses['423'])
  assert(operations.get('POST /apps/librefinance/api/saas/v1/environments/{environmentId}/provision').responses['423'])
  assert(operations.get('POST ' + base + 'members').responses['428'])
  assert(operations.get('DELETE ' + base + 'members/{uid}').responses['428'])
  assert(operations.get('POST ' + base + 'categories').responses['409'])
  assert(operations.get('POST ' + base + 'items').responses['409'])
  // Exact amounts are integers in minor units; nullable fields stay nullable.
  const item = body('POST ' + base + 'items', '201')
  assert.equal(item.properties.unit_price_minor.type, 'integer')
  assert(serialized(item.properties.sale_price_minor).includes('null'))
  assert(serialized(item.properties.description).includes('null'))
  assert(serialized(body('GET ' + base + 'categories').properties.nextAfterId).includes('null'))
  assert(serialized(body('GET /apps/librefinance/api/saas/v1/invitations').properties.invitations.items
    .properties.acceptedAt).includes('null'))
  // Custom values are a map, or the empty list PHP encodes for an empty map.
  const customFields = body('POST ' + base + 'companies', '201').properties.custom_fields
  const customAlternatives = customFields.anyOf ?? customFields.oneOf ?? [customFields]
  assert(customAlternatives.some(schema => schema.type === 'object'), 'custom_fields accepts a map')
  assert(customAlternatives.some(schema => schema.type === 'array' && schema.maxItems === 0),
    'custom_fields accepts the empty list')
  assert(operations.get('PUT /apps/librefinance/api/saas/v1/admin/groups/{gid}/enablement').responses['409'])
  assert(operations.get('GET /apps/librefinance/api/saas/v1/policy-audit/environments/{environmentId}').responses['423'])
  assert(serialized(body('DELETE ' + base + 'companies/{companyId}/logo').properties.logoVersion).includes('null'))
  // Environment-manager workspace and policy operations can hit a suspended environment (423).
  for (const key of [
    'GET /apps/librefinance/api/saas/v1/environments/{environmentId}/workspaces',
    'POST /apps/librefinance/api/saas/v1/environments/{environmentId}/workspaces',
    'GET /apps/librefinance/api/saas/v1/environments/{environmentId}/policies/effective',
    'GET /apps/librefinance/api/saas/v1/environments/{environmentId}/policies/{policyKey}',
    'PUT /apps/librefinance/api/saas/v1/environments/{environmentId}/policies/{policyKey}',
    'DELETE /apps/librefinance/api/saas/v1/environments/{environmentId}/policies/{policyKey}']) {
    assert(operations.get(key).responses['423'], key + ': 423')
  }
  // Control: workspace-scoped policy reads are not environment-guarded.
  assert(!operations.get('GET /apps/librefinance/api/saas/v1/workspaces/{spaceId}/policies/me/effective').responses['423'])
  // Profile fields can be null in company create/update responses; they stay optional.
  for (const [key, status] of [['POST ' + base + 'companies', '201'], ['PUT ' + base + 'companies/{companyId}', '200']]) {
    const company = body(key, status)
    for (const field of ['contact_email', 'contact_phone', 'website', 'address_line1',
      'address_line2', 'city', 'region', 'postal_code']) {
      assert(serialized(company.properties[field]).includes('null'), key + ': ' + field + ' nullable')
      assert(!(company.required ?? []).includes(field), key + ': ' + field + ' optional')
    }
    assert(!serialized(company.properties.brand_color).includes('null'), key + ': brand_color not nullable')
  }
  console.log('Strict native OpenAPI group: 89 workspace, environment, catalogue, SaaS, governance, logo and search operations verified')
} finally {
  rmSync(group187Work, { recursive: true, force: true })
}
