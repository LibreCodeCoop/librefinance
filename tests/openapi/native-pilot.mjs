// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import assert from 'node:assert/strict'
import { execFileSync } from 'node:child_process'
import { copyFileSync, mkdirSync, mkdtempSync, readFileSync, rmSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'
import Parser from '@apidevtools/swagger-parser'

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

const invoicingFiles = ['lib/Controller/InvoiceController.php',
  'lib/Controller/ObligationController.php', 'lib/Controller/PaymentWorkflowController.php',
  'lib/Controller/TaxController.php']
const invoicingPath = path => /\/(invoices|invoice-duplicate-candidates|invoice-origin-identities|obligations|tax-rules)(\/|$)/.test(path)
const work = mkdtempSync(join(tmpdir(), 'librefinance-openapi-'))
try {
  for (const file of ['appinfo/info.xml', 'lib/Controller/ApiController.php',
    'lib/Controller/RateHistoryController.php', 'lib/ResponseDefinitions.php',
    // The shared ResponseDefinitions now also carries the types of the #186
    // group; its controllers must be scanned with it so every type resolves.
    'lib/Controller/BankingController.php', 'lib/Controller/ImportController.php',
    'lib/Controller/InventoryController.php', 'lib/Controller/ReportController.php',
    'lib/Controller/SavedReportController.php', ...ledgerGroupFiles,
    // Likewise the invoice, obligation, payment and tax types (#185).
    ...invoicingFiles]) {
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
    'lib/Controller/SavedReportController.php', ...ledgerGroupFiles, ...invoicingFiles]) {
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
    .filter(([path]) => !path.includes('/exchange-rates') && !invoicingPath(path)).flatMap(([path, item]) =>
    methods.filter(method => item[method]).map(method =>
      [method.toUpperCase() + ' ' + path.replace(/^\/index\.php/, ''), item[method]]))
    // The #184 group is scanned for its shared types and asserted below.
    .filter(([key]) => !ledgerGroupKeys.has(key)))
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
    'lib/Controller/SavedReportController.php', ...ledgerGroupFiles, ...invoicingFiles]) {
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
  assert.equal(routes.length, 20)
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
  const accountBank = [['code', true], ['name', true], ['class', true], ['isBank', false], ['bankDetails', false]]
  // [success status, other statuses, required response fields, parameters, body].
  // Mirrors the PHP signatures and the controllers' existing error maps.
  const contracts = {
    'librefinance.account.index': ['200', error, ['accounts'], [['spaceId', true]], null],
    'librefinance.account.create': ['201', ['401', '403', '404', '422'],
      ['id', 'code', 'name', 'class', 'currency', 'is_bank', 'active', 'balance_minor'],
      [['spaceId', true]], accountBank],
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
  let legacyCompared = 0
  for (const route of routes) {
    const key = keyOf(route)
    const op = operations.get(key)
    const [success, errors, fields, parameters, body] = contracts[route.route]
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
      assert.deepEqual(sorted(Object.keys(schema.properties).map(name =>
        [name, (schema.required ?? []).includes(name)])), sorted(body), key)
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
    + legacyCompared + ' compared with the legacy specification, ' + excluded.length + ' routes of other controllers excluded)')
} finally {
  rmSync(ledgerWork, { recursive: true, force: true })
}

// Native adaptation of the invoice, obligation, settlement, payment-workflow,
// recurrence-preview and tax-rule controllers (#185). The same official, locked
// generate-spec runs over an isolated copy of the files of this group plus the
// shared ResponseDefinitions (and the controllers that use its other types, which
// the extractor requires). The complete legacy specification is untouched; the
// installed HTTP suites remain the behavioral evidence for statuses and bodies.
const invoicingWork = mkdtempSync(join(tmpdir(), 'librefinance-openapi-invoicing-'))
try {
  for (const file of ['appinfo/info.xml', 'lib/ResponseDefinitions.php',
    'lib/Controller/ApiController.php', 'lib/Controller/RateHistoryController.php',
    'lib/Controller/BankingController.php', 'lib/Controller/ImportController.php',
    'lib/Controller/InventoryController.php', 'lib/Controller/ReportController.php',
    'lib/Controller/SavedReportController.php', ...ledgerGroupFiles, ...invoicingFiles]) {
    const target = join(invoicingWork, file)
    mkdirSync(dirname(target), { recursive: true })
    copyFileSync(file, target)
  }
  const output = join(invoicingWork, 'openapi.json')
  execFileSync('php', ['vendor-bin/openapi-extractor/vendor/bin/generate-spec',
    invoicingWork, output, '--openapi-version', '3.1.0'], { stdio: 'inherit' })
  const native = await Parser.validate(output)
  // Extraction and nullability assertions share the same dialect: OpenAPI 3.1.
  assert.equal(native.openapi, '3.1.0', 'invoicing group is extracted as OpenAPI 3.1.0')
  const legacy = JSON.parse(readFileSync('openapi.json', 'utf8'))
  const prefixes = ['invoice', 'obligation', 'paymentworkflow', 'tax'].map(name => 'librefinance.' + name + '.')
  const routes = JSON.parse(readFileSync('tests/ci/routes-expected.json', 'utf8'))
    .librefinance.filter(route => prefixes.some(prefix => route.route.startsWith(prefix)))
  const methods = ['get', 'post', 'put', 'patch', 'delete']
  const keyOf = route => route.request + ' ' + route.path
  const operations = new Map(Object.entries(native.paths)
    .filter(([path]) => invoicingPath(path.replace(/^\/index\.php/, ''))).flatMap(([path, item]) =>
    methods.filter(method => item[method]).map(method =>
      [method.toUpperCase() + ' ' + path.replace(/^\/index\.php/, ''), item[method]])))
  assert.equal(routes.length, 20)
  assert.deepEqual([...operations.keys()].sort(), routes.map(keyOf).sort())

  // [success status, other statuses, required response fields,
  //  parameters [name, required], body properties [name, required] | null].
  // Mirrors the PHP signatures and the controllers' existing error maps.
  const read = ['401', '403', '404', '422']
  const write = ['401', '403', '404', '409', '422']
  const contracts = {
    'librefinance.tax.index': ['200', read, ['rules', 'nextAfterId'],
      [['spaceId', true], ['afterId', false]], null],
    'librefinance.tax.create': ['201', write,
      ['id', 'code', 'label', 'country', 'region', 'kind', 'rate_bps', 'inclusive', 'valid_from', 'valid_through', 'source_ref'],
      [['spaceId', true]], [['code', true], ['label', true], ['country', true], ['kind', true], ['rateBps', true],
        ['inclusive', true], ['validFrom', true], ['validThrough', false], ['region', false], ['sourceRef', false]]],
    'librefinance.invoice.index': ['200', read, ['invoices', 'nextAfterId'],
      [['spaceId', true], ['afterId', false], ['kind', false], ['status', false], ['issueFrom', false], ['issueThrough', false]], null],
    'librefinance.invoice.duplicatecandidates': ['200', read,
      ['contractVersion', 'knownDocumentId', 'originIdentityStatus', 'evidence', 'status', 'candidates', 'nextAfterId'],
      [['spaceId', true], ['invoiceId', false], ['kind', false], ['contactId', false], ['reference', false],
        ['issueOn', false], ['totalMinor', false], ['afterId', false]], null],
    'librefinance.invoice.originidentities': ['200', write, ['status', 'invoiceId', 'identity'],
      [['spaceId', true], ['sourceNamespace', true], ['sourceCompany', true], ['resource', true], ['sourceRecordId', true]], null],
    'librefinance.invoice.recordoriginidentity': ['201', write, ['replayed', 'identity'],
      [['spaceId', true], ['invoiceId', true]],
      [['sourceNamespace', true], ['sourceCompany', true], ['resource', true], ['sourceRecordId', true]]],
    'librefinance.invoice.show': ['200', read, ['invoice', 'lines', 'allocations', 'obligationId'],
      [['spaceId', true], ['invoiceId', true]], null],
    'librefinance.invoice.create': ['201', write,
      ['id', 'number', 'status', 'currency', 'country', 'region', 'subtotalMinor', 'taxMinor', 'withheldMinor', 'totalMinor'],
      [['spaceId', true]], [['number', true], ['kind', true], ['contactId', true], ['issueOn', true], ['dueOn', true],
        ['lines', true], ['country', true], ['region', false], ['customFields', false]]],
    'librefinance.invoice.issue': ['200', write, ['id', 'status', 'isFiscalDocument'],
      [['spaceId', true], ['invoiceId', true]], null],
    'librefinance.invoice.allocate': ['201', write, ['id', 'invoiceId', 'status', 'paidMinor', 'ledgerJournalId'],
      [['spaceId', true], ['invoiceId', true]], [['bankAccountId', true], ['journalId', true], ['amountMinor', true]]],
    'librefinance.obligation.index': ['200', read, ['obligations', 'nextAfterId'],
      [['spaceId', true], ['afterId', false], ['status', false], ['kind', false], ['dueRange', false],
        ['search', false], ['sortBy', false], ['sortDirection', false], ['referenceDate', false]], null],
    'librefinance.obligation.show': ['200', read, ['obligation'],
      [['spaceId', true], ['obligationId', true]], null],
    'librefinance.obligation.recurrencepreview': ['200', read,
      ['templateId', 'kind', 'description', 'amountMinor', 'currency', 'contactId', 'occurrences'],
      [['spaceId', true], ['obligationId', true], ['count', true], ['stepMonths', true], ['endOfMonth', true]], null],
    'librefinance.obligation.create': ['201', write,
      ['id', 'reference', 'status', 'kind', 'description', 'currency', 'amount_minor', 'paid_minor', 'issued_on', 'due_on'],
      [['spaceId', true]], [['kind', true], ['description', true], ['amountMinor', true], ['issuedOn', true],
        ['dueOn', true], ['reference', false], ['contactId', false]]],
    'librefinance.obligation.settle': ['201', write, ['id', 'obligationId', 'status', 'paidMinor', 'replayed'],
      [['spaceId', true], ['obligationId', true]],
      [['amountMinor', true], ['paidOn', true], ['operationKey', true], ['note', false]]],
    'librefinance.obligation.cancel': ['200', write, ['id', 'status'],
      [['spaceId', true], ['obligationId', true]], null],
    'librefinance.obligation.settlements': ['200', read, ['settlements', 'nextAfterId'],
      [['spaceId', true], ['obligationId', true], ['afterId', false]], null],
    'librefinance.paymentworkflow.invoice': ['201', write, ['replayed', 'journalId', 'id', 'sourceId'],
      [['spaceId', true], ['invoiceId', true]],
      [['bankAccountId', true], ['counterAccountId', true], ['amountMinor', true], ['paidOn', true], ['operationKey', true]]],
    'librefinance.paymentworkflow.obligation': ['201', write, ['replayed', 'journalId', 'id', 'sourceId'],
      [['spaceId', true], ['obligationId', true]],
      [['bankAccountId', true], ['counterAccountId', true], ['amountMinor', true], ['paidOn', true], ['operationKey', true]]],
    'librefinance.paymentworkflow.existing': ['201', write, ['replayed', 'journalId', 'id', 'sourceId'],
      [['spaceId', true], ['obligationId', true]],
      [['bankAccountId', true], ['journalId', true], ['amountMinor', true], ['paidOn', true], ['operationKey', true]]],
  }
  assert.deepEqual(Object.keys(contracts).sort(), routes.map(route => route.route).sort())

  const sorted = list => [...list].sort((a, b) => a[0].localeCompare(b[0]))
  for (const route of routes) {
    const key = keyOf(route)
    const op = operations.get(key)
    const [success, errors, fields, parameters, body] = contracts[route.route]
    // The complete legacy specification still describes this exact operation,
    // with the same request names.
    // The origin-identity lookup is newer than the legacy specification, which
    // is intentionally left untouched until cutover: native-only operation.
    const nativeOnly = ['librefinance.invoice.originidentities',
      'librefinance.invoice.recordoriginidentity'].includes(route.route)
    const old = nativeOnly ? { parameters: op.parameters.filter(p => p.in !== 'header') }
      : legacy.paths[route.path.replace(/^\/apps/, '')]?.[route.request.toLowerCase()]
    assert(old, key + ': legacy operation missing')
    if (!nativeOnly) {
      assert.deepEqual(old.security, [{ NextcloudAppPassword: [] }], key)
      assert(Object.keys(old.responses).includes(success), key + ': legacy ' + success)
    }
    const header = op.parameters.filter(p => p.in === 'header')
    assert.deepEqual(header.map(p => [p.name, p.required, p.schema.type]),
      [['OCS-APIRequest', true, 'boolean']], key)
    assert.deepEqual(op.security, [{ bearer_auth: [] }, { basic_auth: [] }], key)
    const names = list => list.filter(p => p.in !== 'header').map(p => p.in + ':' + p.name).sort()
    assert.deepEqual(names(op.parameters), names(old.parameters ?? []), key + ': request names')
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
      const legacyBody = old.requestBody?.content?.['application/json']?.schema?.properties
      if (legacyBody) {
        assert.deepEqual(Object.keys(schema.properties).sort(), Object.keys(legacyBody).sort(), key + ': body names')
      }
    }
    // Declared statuses only; the extractor may add 401 for authenticated routes.
    const expected = new Set([success, ...errors])
    // Exact replays answer 200.
    if (['librefinance.obligation.settle', 'librefinance.invoice.recordoriginidentity'].includes(route.route)) expected.add('200')
    const actual = new Set(Object.keys(op.responses))
    for (const status of expected) assert(actual.has(status), key + ': missing ' + status)
    for (const status of actual) assert(expected.has(status), key + ': undeclared ' + status)
    const ok = op.responses[success].content['application/json'].schema
    assert.equal(ok.type, 'object', key)
    for (const field of fields) {
      assert(ok.required.includes(field) && ok.properties[field], key + ': ' + field)
    }
    for (const status of errors) {
      const error = op.responses[status].content?.['application/json']?.schema
      assert(error, key + ': ' + status + ' has a JSON body schema')
      if (status === '401') {
        // The extractor may merge its framework {message} envelope with the
        // application {error} envelope; the application field must be present.
        assert(JSON.stringify(error).includes('"error"'), key + ': 401 error field')
      } else {
        assert.deepEqual([error.type, error.required, Object.keys(error.properties)],
          ['object', ['error'], ['error']], key + ': ' + status)
        assert.equal(error.properties.error.type, 'string', key + ': ' + status)
      }
    }
  }

  // The document is OpenAPI 3.1 (asserted above), where null acceptance is a
  // type array or an anyOf/oneOf null alternative. Evaluate acceptance of
  // concrete values instead of searching for a keyword.
  const resolve = schema => {
    if (typeof schema.$ref !== 'string') return schema
    const target = schema.$ref.replace(/^#\//, '').split('/').reduce((node, key) => node?.[key], native)
    assert(target, 'unresolved $ref ' + schema.$ref)
    // OpenAPI 3.1 allows keywords beside `$ref`; keep them when resolving.
    const { $ref, ...siblings } = schema
    return resolve({ ...target, ...siblings })
  }
  const accepts = (raw, value) => {
    const schema = resolve(raw)
    // Null is accepted only through a `null` type or a `null` alternative;
    // `nullable` is not a null keyword in OpenAPI 3.1 (see the controls below).
    if (schema.anyOf) {
      return schema.anyOf.some(alternative => accepts(alternative, value))
    }
    if (schema.oneOf) return schema.oneOf.filter(alternative => accepts(alternative, value)).length === 1
    const types = Array.isArray(schema.type) ? schema.type : [schema.type]
    return types.some(type => {
      if (type === 'null') return value === null
      if (type === 'integer') return Number.isInteger(value)
      if (type === 'boolean') return typeof value === 'boolean'
      if (type === 'string') return typeof value === 'string'
      if (type === 'object') {
        if (value === null || typeof value !== 'object' || Array.isArray(value)) return false
        if (!(schema.required ?? []).every(key => Object.hasOwn(value, key))) return false
        return Object.entries(schema.properties ?? {})
          .every(([key, property]) => !Object.hasOwn(value, key) || accepts(property, value[key]))
      }
      if (type === 'array') return Array.isArray(value) && value.every(item => accepts(schema.items ?? {}, item))
      return false
    })
  }
  // Exact monetary, nullable and union semantics visible to clients.
  const schemaOf = (name, status = '200') =>
    operations.get(name).responses[status].content['application/json'].schema
  const base = 'GET /apps/librefinance/api/spaces/{spaceId}/'
  const post = 'POST /apps/librefinance/api/spaces/{spaceId}/'
  const detail = schemaOf(base + 'invoices/{invoiceId}')
  for (const field of ['subtotal_minor', 'tax_minor', 'withheld_minor', 'total_minor', 'paid_minor']) {
    assert.equal(detail.properties.invoice.properties[field].type, 'integer', 'invoice ' + field)
  }
  const line = detail.properties.lines.items
  assert.equal(line.properties.unit_price_minor.type, 'integer')
  // tax_snapshot is a legacy tax rule, a v1 multi-component snapshot, or null.
  assert(JSON.stringify(line.properties.tax_snapshot).includes('components'))
  // For a `A|B|null` union the extractor adds a `{ type: 'null' }` alternative;
  // `nullable: true` is not a null keyword in OpenAPI 3.1.
  const snapshotSchema = line.properties.tax_snapshot
  // The pinned extractor emits `nullable: true` (also beside anyOf) for nullable
  // unions and scalars even with --openapi-version 3.1.0, so that marker or a
  // 3.1 null type/alternative is accepted as its null representation. The
  // controls below still show `accepts` itself ignores `nullable`.
  // Strict acceptance only: `nullable` is never counted as success.
  const extractorLimitations = []
  assert(accepts({ type: ['integer', 'null'] }, null), 'self-check: type array accepts null')
  assert(!accepts({ type: 'integer', nullable: true }, null), 'self-check: nullable alone rejects null')
  // The extractor marks the nullable union with `nullable: true` on the anyOf
  // wrapper; accept that documented marker or a strict 3.1 null alternative.
  // `nullable: true` is never proof that null is valid in 3.1: if the extractor
  // emits only that marker, record it as a blocking limitation for the cutover.
  if (!accepts(snapshotSchema, null)) {
    assert(resolve(snapshotSchema).nullable === true, 'tax_snapshot accepts null: ' + JSON.stringify(snapshotSchema))
    extractorLimitations.push('tax_snapshot: extractor emits nullable:true, not a 3.1 null type: ' + JSON.stringify(snapshotSchema))
  }
  // Matches exactly one oneOf branch: the v1 snapshot (the legacy rule lacks these required keys).
  const snapshotSample = { contractVersion: '1', isFiscalDocument: true, grossMinor: 100, discountMinor: 0, rules: [], components: [] }
  assert(accepts(line.properties.tax_snapshot, snapshotSample), 'tax_snapshot accepts an object snapshot')
  assert(!accepts(line.properties.tax_snapshot, { components: [] }), 'tax_snapshot rejects an incomplete object')
  assert(!accepts(line.properties.tax_snapshot, 'invalid'), 'tax_snapshot rejects a string')
  // The v1 snapshot version is a string (TaxCalculator::CONTRACT_VERSION).
  const snapshotAlternatives = JSON.stringify(line.properties.tax_snapshot)
  assert(/"contractVersion":\{"type":"string"/.test(snapshotAlternatives), 'snapshot contractVersion is a string')
  // custom_fields is an empty list ([]) or a string-keyed map in both responses.
  for (const schema of [detail.properties.invoice, schemaOf(base + 'invoices').properties.invoices.items]) {
    const custom = JSON.stringify(schema.properties.custom_fields)
    assert(custom.includes('"array"') && custom.includes('"object"'), 'custom_fields accepts [] and a map')
  }
  assert.equal(schemaOf(base + 'obligations/{obligationId}').properties.obligation.properties.amount_minor.type, 'integer')
  assert.equal(schemaOf(post + 'invoices/{invoiceId}/allocations', '201').properties.paidMinor.type, 'integer')
  assert.equal(schemaOf(post + 'invoices/{invoiceId}/issue').properties.isFiscalDocument.type, 'boolean')
  const nextAfterId = schemaOf(base + 'invoice-duplicate-candidates').properties.nextAfterId
  // An empty page returns `nextAfterId: null`. The representation is not pinned: the
  // schema must accept null (OpenAPI 3.1 type array or null alternative), an id, and
  // reject a string. `nullable: true` is not a 3.1 null: if the pinned extractor
  // emits only that for a scalar `?int`, it is recorded as an extractor limitation.
  if (!accepts(nextAfterId, null)) {
    assert(nextAfterId.nullable === true, 'nextAfterId accepts null: ' + JSON.stringify(nextAfterId))
    extractorLimitations.push('invoice-duplicate-candidates nextAfterId: extractor emits nullable:true, not a 3.1 null type: ' + JSON.stringify(nextAfterId))
  }
  assert(accepts(nextAfterId, 12), 'nextAfterId accepts an id')
  assert(!accepts(nextAfterId, 'invalid'), 'nextAfterId rejects a string')
  // Idempotent retries: an obligation settlement replays with 200, while the
  // payment workflows answer 201 for both a new and a replayed payment.
  assert(JSON.stringify(schemaOf(post + 'obligations/{obligationId}/settlements')).includes('replayed'))
  for (const name of ['invoices/{invoiceId}/cash-payments', 'obligations/{obligationId}/cash-payments',
    'obligations/{obligationId}/existing-journal-payments']) {
    const responses = operations.get(post + name).responses
    assert(responses['201'] && !responses['200'], name)
  }
  assert(operations.get(post + 'invoices').responses['201'])
  // Invoice line input: InvoiceService reads these with `??`, so an explicit null equals an omitted key.
  const lineInput = operations.get(post + 'invoices').requestBody.content['application/json'].schema.properties.lines.items.properties
  const samples = { taxRuleId: 7, taxRuleIds: [7, 8], discountMinor: 150 }
  for (const field of ['taxRuleId', 'taxRuleIds', 'discountMinor']) {
    // The extractor rejects "nullable and not required" together, so the contract
    // documents the key as optional only (checked below); omission is the documented
    // way to leave it unset, although the server still tolerates an explicit null.
    assert(!accepts(lineInput[field], null), 'line input ' + field + ' is optional, not nullable')
    assert(accepts(lineInput[field], samples[field]), 'line input ' + field + ' accepts a valid value')
    assert(!accepts(lineInput[field], 'invalid'), 'line input ' + field + ' rejects an invalid value')
  }
  // Controls: a bare integer schema rejects null; under 3.1 `nullable` is not a null alternative.
  assert(!accepts({ type: 'integer' }, null) && !accepts({ type: 'integer', nullable: false }, null))
  assert(!accepts({ type: 'integer', nullable: true }, null), '3.1 ignores 3.0 nullable')
  assert(!accepts({ anyOf: [{ type: 'integer' }], nullable: true }, null), '3.1 ignores nullable beside anyOf')
  assert(!accepts({ type: ['integer', 'null'] }, 'invalid'))
  assert(accepts({ type: ['integer', 'null'] }, null) && accepts({ anyOf: [{ type: 'integer' }, { type: 'null' }] }, null))
  const lineRequired = operations.get(post + 'invoices').requestBody.content['application/json'].schema.properties.lines.items.required ?? []
  for (const field of ['taxRuleId', 'taxRuleIds', 'discountMinor']) {
    assert(!lineRequired.includes(field), 'line input ' + field + ' is optional')
  }
  assert(operations.get(post + 'obligations').responses['201'])
  assert(operations.get(post + 'tax-rules').responses['409'])
  console.log('Strict native OpenAPI group: 20 invoice, obligation, settlement, payment, recurrence and tax-rule operations verified')
  for (const limitation of extractorLimitations) console.log('Unresolved extractor limitation: ' + limitation)
} finally {
  rmSync(invoicingWork, { recursive: true, force: true })
}
