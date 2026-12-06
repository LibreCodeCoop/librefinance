// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import assert from 'node:assert/strict'
import { execFileSync } from 'node:child_process'
import { mkdtempSync, readFileSync, rmSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import Parser from '@apidevtools/swagger-parser'

// Existing domain contract checks share the full extracted application.
const group187Controllers = ['Category', 'Company', 'CompanyLogo', 'BankAccountLogo',
  'Contact', 'CustomField', 'DashboardLayout', 'Environment', 'Governance', 'Item',
  'Module', 'SaasExternalInvitation', 'SaasPolicyAudit', 'SaasPolicy',
  'SaasWorkspace', 'Search', 'Space']
const group187Prefixes = group187Controllers.map(name => 'librefinance.' + name.toLowerCase() + '.')
const group187Routes = JSON.parse(readFileSync('tests/ci/routes-expected.json', 'utf8'))
  .librefinance.filter(route => group187Prefixes.some(prefix => route.route.startsWith(prefix)))
const group187Keys = new Set(group187Routes.map(route => route.request + ' ' + route.path))

// Organizational dimensions (#167) and ledger routes (#184).
const dimensionPrefix = 'librefinance.dimension.'
const dimensionRoutes = JSON.parse(readFileSync('tests/ci/routes-expected.json', 'utf8'))
  .librefinance.filter(route => route.route.startsWith(dimensionPrefix))
const dimensionKeys = new Set(dimensionRoutes.map(route => route.request + ' ' + route.path))
const ledgerGroupPrefixes = ['account', 'journal', 'activity', 'movement', 'transfer', 'paymentmethod']
  .map(name => 'librefinance.' + name + '.')
const ledgerGroupKeys = new Set(JSON.parse(readFileSync('tests/ci/routes-expected.json', 'utf8'))
  .librefinance.filter(route => ledgerGroupPrefixes.some(prefix => route.route.startsWith(prefix)))
  .map(route => route.request + ' ' + route.path))

const invoicingPath = path => /\/(invoices|invoice-duplicate-candidates|invoice-origin-identities|obligations|tax-rules)(\/|$)/.test(path)
const methods = ['get', 'post', 'put', 'patch', 'delete', 'head', 'options', 'trace']
const operationKeys = (spec, prefix = /^\/index\.php/) => Object.entries(spec.paths).flatMap(([path, item]) =>
  methods.filter(method => item[method]).map(method => method.toUpperCase() + ' ' + path.replace(prefix, '')))
const declaredRoutes = JSON.parse(readFileSync('tests/ci/routes-expected.json', 'utf8')).librefinance
const excludedRoutes = declaredRoutes.filter(route => route.route === 'librefinance.page.index')
assert.equal(excludedRoutes.length, 1)
assert.equal(excludedRoutes[0].path, '/apps/librefinance/')
const expectedKeys = declaredRoutes.filter(route => route.route !== 'librefinance.page.index')
  .map(route => route.request + ' ' + route.path).sort()
assert.equal(new Set(expectedKeys).size, expectedKeys.length)
async function generateNative(version) {
  const directory = mkdtempSync(join(tmpdir(), 'librefinance-openapi-'))
  try {
    const output = join(directory, 'openapi.json')
    // Run the locked official tool against the real application, not a
    // projection of selected controllers. Output stays in scratch storage.
    execFileSync('php', ['vendor-bin/openapi-extractor/vendor/bin/generate-spec',
      '.', output, '--openapi-version', version], { stdio: 'inherit' })
    const standard = await Parser.validate(output)
    const administration = await Parser.validate(join(directory, 'openapi-administration.json'))
    const full = await Parser.validate(join(directory, 'openapi-full.json'))
    const scopedKeys = [...operationKeys(standard), ...operationKeys(administration)]
    assert.equal(new Set(scopedKeys).size, scopedKeys.length, 'native scopes must be disjoint')
    assert.deepEqual(scopedKeys.sort(), expectedKeys, 'native scopes match the complete installed route inventory')
    assert.deepEqual(operationKeys(full).sort(), expectedKeys, 'native full spec must contain every supported core operation')
    return { standard, administration, full }
  } finally {
    rmSync(directory, { recursive: true, force: true })
  }
}
const native31 = await generateNative('3.1.0')
const native30 = await generateNative('3.0.3')
const legacySpec = JSON.parse(readFileSync('openapi.json', 'utf8'))
assert.deepEqual(operationKeys(legacySpec, /^\/librefinance/).map(key =>
  key.replace(' /api/', ' /apps/librefinance/api/')).sort(), expectedKeys, 'legacy and native route inventories agree')
console.log('Strict native full application: ' + expectedKeys.length + ' operations in both dialects')
{
  const native = native31.standard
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
}

// Bank, report, saved-report, import and inventory contract checks (#186).
{
  const native = native31.standard
  const legacy = JSON.parse(readFileSync('openapi.json', 'utf8'))
  const prefixes = ['banking', 'import', 'inventory', 'report', 'savedreport']
    .map(name => 'librefinance.' + name + '.')
  const routes = JSON.parse(readFileSync('tests/ci/routes-expected.json', 'utf8'))
    .librefinance.filter(route => prefixes.some(prefix => route.route.startsWith(prefix)))
  const methods = ['get', 'post', 'put', 'patch', 'delete']
  const bankKeys = new Set(routes.map(route => route.request + ' ' + route.path))
  const operations = new Map(Object.entries(native.paths).flatMap(([path, item]) =>
    methods.filter(method => item[method]).map(method =>
      [method.toUpperCase() + ' ' + path.replace(/^\/index\.php/, ''), item[method]]))
    .filter(([key]) => bankKeys.has(key)))
  const keyOf = route => route.request + ' ' + route.path
  assert.equal(routes.length, 22)
  assert.deepEqual([...operations.keys()].sort(), routes.map(keyOf).sort())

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
  // Reports and snapshots expose the stored currency and its scale; unknown
  // precision is null and distinct from zero. No conversion is implied.
  for (const name of ['profit-loss', 'cash-flow']) {
    const report = schemaOf('GET ' + base + name)
    for (const field of ['currency', 'currencyPrecision', 'currencyMetadataVersion']) {
      assert(report.required.includes(field) && report.properties[field], name + ': ' + field)
    }
  }
  const trialAccount = schemaOf('GET ' + base + 'trial-balance').properties.accounts.items
  for (const field of ['currencyPrecision', 'currencyMetadataVersion', 'balanceCurrency', 'balanceCurrencyPrecision']) {
    assert(trialAccount.required.includes(field) && trialAccount.properties[field], 'trial-balance: ' + field)
  }
  const sourceAccount = schemaOf('GET ' + base + 'source-accounts').properties.accounts.items
  for (const field of ['currencyPrecision', 'sourceCurrency', 'currencyScaleVerified']) {
    assert(sourceAccount.required.includes(field) && sourceAccount.properties[field], 'source-accounts: ' + field)
  }
  assert.equal(sourceAccount.properties.balanceReconciled.type, 'boolean')
  assert.equal(schemaOf('POST ' + base + 'imports/preview').properties.postingCreated.type, 'boolean')
  const preview = schemaOf('POST ' + base + 'imports/preview')
  const precision = preview.properties.currencyPrecision
  assert(preview.required.includes('currencyPrecision'))
  // The locked extractor emits `nullable: true` beside the type even in 3.1 mode, which is
  // not 3.1 null support. The 3.1 null alternative is therefore not claimed here: the
  // generated 3.1 schema is asserted unmodified, as an integer, and the null contract is
  // asserted on the generated 3.0.3 schema below.
  const types31 = Array.isArray(precision.type) ? precision.type : [precision.type]
  assert(types31.includes('integer'), 'statement preview currencyPrecision is integer-typed in OpenAPI 3.1')
  assert(!types31.includes('string'), 'a string precision does not conform')
  // `nullable` is not OpenAPI 3.1 null support, so no 3.1 null claim is derived from it.
  // Only a real `null` type member would be one; if the generated schema has it, it is
  // still integer-typed (checked above). The null contract is asserted for 3.0.3 below.
  // Real 3.1 null acceptance: a `null` member of a type array, or an anyOf/oneOf branch of
  // type null. `nullable: true` is deliberately not counted.
  const typeList = schema => (Array.isArray(schema.type) ? schema.type : [schema.type])
  const branches31 = schema => [...(schema.anyOf ?? []), ...(schema.oneOf ?? [])]
  const acceptsNull31 = schema => typeList(schema).includes('null')
    || branches31(schema).some(branch => acceptsNull31(branch))
  const hasType31 = (schema, type) => typeList(schema).includes(type)
    || branches31(schema).some(branch => hasType31(branch, type))
  assert(acceptsNull31({ type: ['integer', 'null'] }), 'self-check: type array accepts null')
  assert(acceptsNull31({ anyOf: [{ type: 'integer' }, { type: 'null' }] }), 'self-check: anyOf null accepts null')
  assert(!acceptsNull31({ type: 'integer', nullable: true }), 'self-check: nullable-only rejects null in 3.1')
  assert(!acceptsNull31({ type: 'integer' }), 'self-check: bare integer rejects null in 3.1')
  assert(hasType31(precision, 'integer') && !hasType31(precision, 'string'),
    'statement preview currencyPrecision stays integer-typed: ' + JSON.stringify(precision))
  // The 3.1 native pilot has not yet qualified null semantics. The
  // extractor must not be required to preserve a known incompatible shape.
  // The strict, actual 3.0.3 nullable field assertion below remains required.
  if (!acceptsNull31(precision)) {
    console.warn('UNPROVEN native OpenAPI 3.1: banking preview currencyPrecision does not accept null; native cutover requires extractor parity')
  }
  // The 3.0.3 dialect expresses the null contract with `nullable: true`.
  const previewPath = Object.keys(native30.standard.paths)
    .find(path => path.replace(/^\/index\.php/, '') === base + 'imports/preview')
  const preview30 = native30.standard.paths[previewPath].post.responses['200']
    .content['application/json'].schema
  assert(preview30.required.includes('currencyPrecision'))
  assert(preview30.properties.currencyPrecision.type === 'integer'
    && preview30.properties.currencyPrecision.nullable === true,
  'statement preview reports unknown historical currency precision as null in OpenAPI 3.0')
  for (const name of ['GET ' + base + 'general-ledger', 'GET ' + base + 'general-ledger/export']) {
    const busy = operations.get(name).responses['429']
    assert.equal(busy.headers['Retry-After'].schema.type, 'string', name)
  }
  assert(operations.get('POST ' + base + 'imports').responses['201'])
  assert(!operations.get('POST ' + base + 'imports').responses['200'])
  assert(operations.get('POST ' + base + 'saved-reports').responses['201'])
  assert(operations.get('DELETE ' + base + 'saved-reports/{reportId}/permanent').responses['200'])
  console.log('Strict native OpenAPI group: 22 bank, report, saved-report, import and inventory operations verified')
}

// Ledger, account and organizational dimension contract checks (#184, #167).
{
  const native = native31.full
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
  // Organizational dimensions (#167): the native extractor must produce exactly the
  // eight declared operations with typed schemas, not a generic object.
  assert.equal(dimensionRoutes.length, 8)
  assert.deepEqual([...operations.keys()].filter(key => dimensionKeys.has(key)).sort(),
    dimensionRoutes.map(keyOf).sort())
  const dimensionPageFields = {
    'librefinance.dimension.index': ['definitions', 'nextAfterId'],
    'librefinance.dimension.values': ['values', 'nextAfterId'],
    'librefinance.dimension.resolve': ['id', 'code', 'label', 'parentId', 'status', 'revision',
      'effectiveFrom', 'effectiveTo'],
  }
  const typeIs = (schema, type) => schema.type === type
    || (Array.isArray(schema.type) && schema.type.includes(type))
    || [...(schema.oneOf ?? []), ...(schema.anyOf ?? [])].some(sub => typeIs(sub, type))
  const isStringOnly = schema => Boolean(schema) && !schema.oneOf && !schema.anyOf && !schema.allOf
    && (schema.type === 'string' || (Array.isArray(schema.type) && schema.type.length === 1 && schema.type[0] === 'string'))
  assert(isStringOnly({ type: 'string' }) && !isStringOnly({ type: ['string', 'number'] })
    && !isStringOnly({ type: ['string', 'integer'] }) && !isStringOnly({ type: 'integer' }), 'isStringOnly self-check')
  const allowsNull = schema => schema.nullable === true || typeIs(schema, 'null')
  for (const route of dimensionRoutes) {
    const op = operations.get(keyOf(route))
    assert(op, keyOf(route))
    assert(op.responses['401'] && op.responses['403'] && op.responses['404'], keyOf(route))
    // Exact success status: 201 for the two creates, 200 for the other six; the alternate is rejected.
    const created = route.route === 'librefinance.dimension.create'
      || route.route === 'librefinance.dimension.createvalue'
    const expectedStatus = created ? '201' : '200'
    const otherStatus = created ? '200' : '201'
    assert(op.responses[expectedStatus], keyOf(route) + ': status ' + expectedStatus)
    assert(!op.responses[otherStatus], keyOf(route) + ': unexpected status ' + otherStatus)
    const success = op.responses[expectedStatus]
    const schema = success.content['application/json'].schema
    assert.equal(schema.type, 'object', keyOf(route))
    assert(schema.properties && schema.required, keyOf(route) + ': typed response')
    for (const field of dimensionPageFields[route.route] || ['id', 'code', 'label', 'status', 'revision']) {
      assert(schema.required.includes(field) && schema.properties[field], keyOf(route) + ': ' + field)
      // Stable IDs are decimal strings in every response, never integers.
      if (field === 'id') assert(isStringOnly(schema.properties.id),
        keyOf(route) + ': id is a string')
    }
    // The archive requests must require both fields in the native contract.
    if (route.route.endsWith('.archive') || route.route === 'librefinance.dimension.archivedefinition') {
      const body = op.requestBody?.content?.['application/json']?.schema
      assert(body && Array.isArray(body.required), keyOf(route) + ': typed request body')
      for (const field of ['archived', 'expectedRevision']) {
        assert(body.required.includes(field), keyOf(route) + ': request ' + field + ' required')
      }
    }
    // Record-level shape of the page items: an empty record must not validate.
    const pageItems = { 'librefinance.dimension.index': ['definitions', ['id', 'code', 'label', 'status', 'revision']],
      'librefinance.dimension.values': ['values', ['id', 'code', 'label', 'parentId', 'status', 'revision',
        'effectiveFrom', 'effectiveTo']] }[route.route]
    if (pageItems) {
      const item = schema.properties[pageItems[0]].items
      assert(item && item.type === 'object' && item.properties && Array.isArray(item.required),
        keyOf(route) + ': typed record items')
      for (const field of pageItems[1]) {
        assert(item.required.includes(field) && item.properties[field], keyOf(route) + ': record ' + field)
      }
      assert(isStringOnly(item.properties.id),
        keyOf(route) + ': record id is a string')
      // nextAfterId is nullable so a final page validates.
      assert(allowsNull(schema.properties.nextAfterId), keyOf(route) + ': nextAfterId nullable')
      assert(typeIs(schema.properties.nextAfterId, 'integer'), keyOf(route) + ': nextAfterId integer')
      {
        // Exactly integer or null: no additional cursor type may be allowed.
        const cursor = schema.properties.nextAfterId
        const branches = cursor.anyOf || cursor.oneOf
        const types = branches ? branches.flatMap(b => [].concat(b.type)) : [].concat(cursor.type)
        if (cursor.nullable === true) types.push('null')
        assert.deepEqual([...new Set(types)].sort(), ['integer', 'null'],
          keyOf(route) + ': nextAfterId allows only integer or null')
      }
    }
  }
  // Every generated operation (this group and the already-adapted ones) is a
  // real, declared route: nothing is invented by the extractor.
  const declared = new Set(allRoutes.map(keyOf))
  for (const key of operations.keys()) assert(declared.has(key), key + ': not in routes-expected.json')
  const excluded = allRoutes.filter(route => !operations.has(keyOf(route))).map(route => route.route)
  assert.deepEqual(excluded, ['librefinance.page.index'])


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
    ['kind', false], ['parentId', false], ['clientRequestId', false]]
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
    // 201 when accounts were created, 200 for a confirmed no-op replay.
    'librefinance.account.applytemplate': [['201', '200'], accountHierarchyErrors,
      ['templateId', 'version', 'created', 'unchanged'],
      [['spaceId', true], ['templateId', true]], [['previewHash', true], ['confirmed', true]]],
    'librefinance.account.update': ['200', ['401', '403', '404', '409', '422'],
      ['id', 'code', 'name', 'class', 'currency', 'is_bank', 'active'],
      [['spaceId', true], ['accountId', true]],
      [['name', false], ['active', false], ['bankDetails', false], ['kind', false], ['parentId', false]]],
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
  // Strict OpenAPI 3.1 (JSON Schema 2020-12) check for the scalar shapes used here,
  // evaluated on example values. `nullable` is NOT a 3.1 keyword, so null is accepted
  // only through a real "null" type or a oneOf/anyOf alternative.
  const accepts = (schema, value) => {
    // This evaluator covers only type and oneOf/anyOf; refuse constraints it cannot honour.
    // Allowlist: only the keywords honoured below plus pure annotations (and the
    // `nullable` marker, which is deliberately NOT a 3.1 keyword). Anything else
    // (enum, multipleOf, bounds, patterns, ...) could change acceptance and is refused.
    for (const keyword of Object.keys(schema)) {
      if (!['type', 'oneOf', 'anyOf', 'nullable', 'description', 'default', 'format', 'title', 'example',
        'examples', 'deprecated'].includes(keyword) && !keyword.startsWith('x-')) {
        throw new Error('unsupported schema keyword in strict evaluator: ' + keyword)
      }
    }
    if (schema.oneOf || schema.anyOf) {
      // Combinators always apply, also next to `type`. oneOf: exactly one
      // subschema matches; anyOf: at least one.
      const one = schema.oneOf ? schema.oneOf.filter(sub => accepts(sub, value)).length === 1 : true
      // Evaluate every alternative (no short-circuit) so an unsupported keyword in a
      // later branch is refused even when an earlier branch already matches.
      const any = schema.anyOf ? schema.anyOf.map(sub => accepts(sub, value)).some(Boolean) : true
      if (!one || !any) return false
      if (schema.type === undefined) return true
    }
    const types = Array.isArray(schema.type) ? schema.type : [schema.type]
    for (const type of types) {
      assert(['null', 'integer', 'number', 'string', 'boolean'].includes(type), 'unsupported scalar type ' + type)
    }
    return types.some(type => type === 'null' ? value === null
      : type === 'integer' ? Number.isInteger(value)
        : type === 'number' ? typeof value === 'number' && Number.isFinite(value)
          : type === 'string' ? typeof value === 'string'
            : typeof value === 'boolean')
  }
  const integerOnly = schema => accepts(schema, 7) && !accepts(schema, '7') && !accepts(schema, 7.5) && !accepts(schema, true)
  const strictNullableInteger = schema => accepts(schema, null) && integerOnly(schema)
  // Controls for the validator itself: the 3.0-style marker must never count as strict 3.1.
  assert(!strictNullableInteger({ type: 'integer', nullable: true }), 'control: nullable keyword is not 3.1 null')
  assert(!accepts({ type: 'integer', nullable: true }, null), 'control: nullable keyword rejects null')
  assert(strictNullableInteger({ type: ['integer', 'null'] }), 'control: type union accepts null')
  assert(!strictNullableInteger({ type: ['integer', 'number', 'null'] }), 'control: fractional parent IDs must be rejected')
  assert(strictNullableInteger({ oneOf: [{ type: 'integer' }, { type: 'null' }] }), 'control: oneOf accepts null')
  assert(!strictNullableInteger({ type: 'integer' }), 'control: plain integer rejects null')
  assert(!accepts({ oneOf: [{ type: 'integer' }, { type: ['integer', 'null'] }] }, 7), 'control: overlapping oneOf rejects a double match')
  assert(!strictNullableInteger({ oneOf: [{ type: 'integer' }, { type: ['integer', 'null'] }] }), 'control: overlapping oneOf is not strict nullable')
  assert(strictNullableInteger({ anyOf: [{ type: 'integer' }, { type: ['integer', 'null'] }] }), 'control: overlapping anyOf accepts')
  assert(!accepts({ type: ['integer', 'null'], oneOf: [{ type: 'integer' }] }, null), 'control: sibling oneOf rejects null despite type')
  assert(accepts({ type: ['integer', 'null'], oneOf: [{ type: 'integer' }] }, 7), 'control: sibling oneOf accepts a matching integer')
  // Negative controls: constraints the evaluator cannot honour must be refused, never ignored.
  for (const unsupported of [{ multipleOf: 2 }, { enum: [2] }, { minimum: 10 }, { pattern: '^2$' }]) {
    assert.throws(() => accepts({ type: ['integer', 'null'], ...unsupported }, 7),
      'control: unsupported keyword ' + Object.keys(unsupported)[0] + ' is rejected')
  }
  assert(accepts({ type: ['integer', 'null'], description: 'annotation only' }, 7), 'control: annotations stay allowed')
  assert.throws(() => accepts({ anyOf: [{ type: 'integer' }, { type: 'integer', minimum: 10 }] }, 7),
    'control: an unsupported keyword in a later anyOf branch is refused')
  assert(accepts({ anyOf: [{ type: 'integer' }, { type: 'null' }] }, 7), 'control: supported anyOf branches still match')
  // Extractor limitation: the locked extractor emits `{type:'integer', nullable:true}` even
  // for 3.1.0. That is recorded here explicitly and is NOT counted as strict 3.1 client
  // compatibility; the PHP signature (?int) and the legacy `['integer','null']` stay the
  // behavioral reference. Every schema relying on the marker is listed and reported.
  const extractorNullMarkerOnly = []
  // Null handling is decided by nullableScalar, so a valid nullable string passes typing.
  const stringOnly = schema => accepts(schema, 'x') && !accepts(schema, 7) && !accepts(schema, 7.5) && !accepts(schema, true)
  const booleanOnly = schema => accepts(schema, true) && accepts(schema, false) && !accepts(schema, 7)
    && !accepts(schema, 7.5) && !accepts(schema, 'x')
  // Controls: alternatives that reject 7 (both integer and number match) but admit 7.5.
  const overlapping = [{ type: 'number' }, { type: 'integer' }]
  assert(!stringOnly({ oneOf: [{ type: 'string' }, ...overlapping] }) && !stringOnly({ type: ['string', 'number'] }),
    'control: a fractional number is not a string')
  assert(!booleanOnly({ oneOf: [{ type: 'boolean' }, ...overlapping] }) && !booleanOnly({ type: ['boolean', 'number'] }),
    'control: a fractional number is not a boolean')
  assert(stringOnly({ type: 'string' }) && booleanOnly({ type: 'boolean' }), 'control: plain scalar types pass')
  const nullableScalar = (schema, kind, where) => {
    const typed = { integer: integerOnly, string: stringOnly, boolean: booleanOnly }[kind]
    assert(typed, 'unsupported nullable scalar ' + kind)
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
  assert.equal(nullableScalar({ type: ['string', 'null'] }, 'string', 'control nullable string'), true,
    'control: a strict nullable string is accepted')
  assert.equal(extractorNullMarkerOnly.length, 0, 'control: strict nullable string is not a blocker')
  assert.equal(nullableScalar({ type: 'string', nullable: true }, 'string', 'control marker string'), false,
    'control: the nullable keyword alone is still reported as blocked')
  assert.equal(nullableScalar({ type: ['boolean', 'null'] }, 'boolean', 'control nullable boolean'), true)
  assert.throws(() => nullableScalar({ type: ['boolean', 'number', 'null'] }, 'boolean', 'control invalid boolean union'))
  extractorNullMarkerOnly.length = 0
  const nativeRequiredBlocked = []
  const staleGeneratedSpec = []
  let blockedSummary = ''
  let legacyCompared = 0
  // Dimension parentId regression: the legacy generator's account parentId override
  // (integer|null) must never leak into the dimension anyOf (positive integer,
  // canonical decimal string or null), which DimensionController accepts.
  {
    const accepts = (schema, value) => {
      for (const key of Object.keys(schema)) {
        assert(['anyOf', 'type', 'minimum', 'maximum', 'pattern', 'description', 'default', 'format', 'title'].includes(key),
          'unsupported dimension parent schema keyword ' + key)
      }
      // Evaluate every alternative so an unsupported keyword in a later branch is refused.
      if (schema.anyOf && !schema.anyOf.map(s => accepts(s, value)).some(Boolean)) return false
      const types = Array.isArray(schema.type) ? schema.type : [schema.type]
      const kind = value === null ? 'null' : Number.isInteger(value) ? 'integer' : typeof value
      // An integer is also a JSON Schema number; a decimal is a number but never an integer.
      const typeMatches = types.includes(kind) || (kind === 'integer' && types.includes('number'))
      if (schema.type !== undefined && !typeMatches) return false
      const numeric = kind === 'integer' || kind === 'number'
      if (numeric && schema.minimum !== undefined && value < schema.minimum) return false
      if (numeric && schema.maximum !== undefined && value > schema.maximum) return false
      if (kind === 'string' && schema.pattern !== undefined && !new RegExp(schema.pattern).test(value)) return false
      return true
    }
    assert(!accepts({ anyOf: [{ type: 'integer' }], maximum: 2 }, 3),
      'a matching anyOf branch cannot bypass a sibling maximum')
    assert(accepts({ anyOf: [{ type: 'integer' }], maximum: 2 }, 2))
    assert(!accepts({ type: 'number', maximum: 1 }, 1.5), 'a decimal above a number maximum is refused')
    assert(!accepts({ type: 'number', minimum: 1 }, 0.5), 'a decimal below a number minimum is refused')
    assert(accepts({ type: 'number', maximum: 1 }, 1) && accepts({ type: 'number', maximum: 1 }, 0.5),
      'control: an integer and an in-range decimal match a number branch')
    assert(!accepts({ type: 'integer' }, 1.5), 'control: a decimal is not an integer')
    assert.throws(() => accepts({ anyOf: [{ type: 'integer' }, { type: 'integer', multipleOf: 2 }] }, 7),
      'control: an unsupported keyword in a later anyOf branch is refused')
    for (const [path, verb] of [
      ['/librefinance/api/spaces/{spaceId}/dimensions/{definitionId}/values', 'post'],
      ['/librefinance/api/spaces/{spaceId}/dimension-values/{valueId}', 'put'],
    ]) {
      const operation = legacy.paths[path]?.[verb]
      assert(operation, 'legacy dimension operation missing: ' + verb + ' ' + path)
      const parent = operation.requestBody.content['application/json'].schema.properties.parentId
      assert(Array.isArray(parent.anyOf) && parent.type === undefined,
        verb + ' ' + path + ': dimension parentId keeps its anyOf without an account integer override')
      for (const accepted of [7, '7', '123456789012345678', null]) {
        assert(accepts(parent, accepted), verb + ' ' + path + ': parentId accepts ' + JSON.stringify(accepted))
      }
      // The 19-digit string is rejected (DimensionController accepts at most 18 digits), while the
      // 18-digit string above stays accepted.
      for (const rejected of ['abc', '0', '07', '-1', -1, 0, 1.5, true, false, [], [7], {}, { id: 7 },
        '1234567890123456789']) {
        assert(!accepts(parent, rejected), verb + ' ' + path + ': parentId rejects ' + JSON.stringify(rejected))
      }
    }
  }
  // Value-level check of a scalar schema: type and enum are validated together, so a
  // nullable type whose enum omits null is not mistaken for a schema that accepts null.
  const evaluatedKeywords = new Set(['type', 'enum', 'const', 'minimum', 'maximum'])
  const annotationKeywords = new Set(['description', 'title', 'default', 'example', 'examples', 'deprecated'])
  const acceptsScalar = (schema, value) => {
    // A keyword this helper does not evaluate must never be silently ignored.
    for (const keyword of Object.keys(schema)) {
      if (!evaluatedKeywords.has(keyword) && !annotationKeywords.has(keyword)) {
        throw new Error('acceptsScalar does not evaluate the schema keyword ' + keyword)
      }
    }
    if (schema.const !== undefined && schema.const !== value) return false
    const types = Array.isArray(schema.type) ? schema.type : [schema.type]
    const kind = value === null ? 'null' : Number.isInteger(value) ? 'integer' : typeof value
    const typeMatches = types.includes(kind) || (kind === 'integer' && types.includes('number'))
    if (schema.type !== undefined && !typeMatches) return false
    if (schema.enum !== undefined && !schema.enum.includes(value)) return false
    if (typeof value === 'number' && schema.minimum !== undefined && value < schema.minimum) return false
    if (typeof value === 'number' && schema.maximum !== undefined && value > schema.maximum) return false
    return true
  }
  assert(!acceptsScalar({ type: ['string', 'null'], enum: ['leaf', 'group'] }, null),
    'control: a nullable type whose enum omits null rejects null')
  assert(acceptsScalar({ type: ['string', 'null'], enum: ['leaf', 'group', null] }, null),
    'control: null in the enum is accepted')
  assert(acceptsScalar({ type: ['string', 'null'] }, null), 'control: no enum still accepts null')
  assert(!acceptsScalar({ type: ['integer', 'null'], const: 7 }, null) && acceptsScalar({ type: ['integer', 'null'], const: 7 }, 7),
    'control: a const that excludes null rejects null')
  assert.throws(() => acceptsScalar({ type: ['integer', 'null'], multipleOf: 2 }, null),
    'control: an unevaluated keyword is refused, not ignored')
  assert(!acceptsScalar({ type: ['string', 'null'], enum: ['leaf', 'group', null] }, 'folder'),
    'control: an unknown value is rejected')
  for (const route of routes) {
    const key = keyOf(route)
    const op = operations.get(key)
    const [success, errors, fields, parameters, body] = contracts[route.route]
    if (route.route === 'librefinance.account.update') {
      const legacyUpdate = legacy.paths[route.path.replace(/^\/apps/, '')]?.[route.request.toLowerCase()]
      const legacyBody = legacyUpdate.requestBody.content['application/json'].schema
      assert(!(legacyBody.required ?? []).includes('active'), key + ': active can be omitted')
      assert.deepEqual(legacyBody.properties.active.type, ['boolean', 'null'], key + ': active accepts booleans and null')
      assert.deepEqual(legacyBody.properties.kind.type, ['string', 'null'], key + ': kind accepts strings and null')
      for (const accepted of [null, 'leaf', 'group']) {
        assert(acceptsScalar(legacyBody.properties.kind, accepted), key + ': kind accepts ' + JSON.stringify(accepted))
      }
      assert(!acceptsScalar(legacyBody.properties.kind, 'folder'), key + ': kind rejects an unknown value')
      // The enum is exactly the three permitted values (a set comparison): an added
      // unsupported value such as "summary" must fail even though 'folder' stays rejected.
      assert.deepEqual([...legacyBody.properties.kind.enum].map(String).sort(), ['group', 'leaf', 'null'],
        key + ': kind enum is exactly leaf, group and null')
      assert(!acceptsScalar({ ...legacyBody.properties.kind, enum: [...legacyBody.properties.kind.enum, 'summary'] }, 'folder')
        && JSON.stringify([...[...legacyBody.properties.kind.enum, 'summary'].map(String)].sort())
          !== JSON.stringify(['group', 'leaf', 'null']), 'control: an extra enum value changes the set')
    }
    if (route.route === 'librefinance.account.create') {
      // The committed openapi.json is a generated artifact; guard the generator input that
      // publishes the new constraints, and the optional token itself on the committed contract.
      const generatorSource = readFileSync('tests/openapi/generate.php', 'utf8')
      assert(generatorSource.includes("$value['maximum'] = 9007199254740991;"),
        'generator: account parentId publishes the safe-integer maximum')
      assert(generatorSource.includes("$value['pattern'] = '^[A-Za-z0-9_-]{8,64}$';")
        && generatorSource.includes("$value['minLength'] = 8;") && generatorSource.includes("$value['maxLength'] = 64;"),
        'generator: clientRequestId publishes its length and character-set constraints')
      const tokenPattern = /^[A-Za-z0-9_-]{8,64}$/
      assert(tokenPattern.test('req-12345678') && !tokenPattern.test('x') && !tokenPattern.test('has space 123'),
        'control: the token pattern accepts valid and rejects malformed tokens')
      const legacyCreate = legacy.paths[route.path.replace(/^\/apps/, '')]?.[route.request.toLowerCase()]
      const legacyBody = legacyCreate.requestBody.content['application/json'].schema
      assert(!(legacyBody.required ?? []).includes('clientRequestId'), key + ': clientRequestId stays optional')
      // Value-level check of the generated create schema once openapi.json has been regenerated
      // from the generator above. A generated artifact that predates the constraints is reported
      // as UNPROVEN below, never counted as a pass.
      const token = legacyBody.properties.clientRequestId
      const parent = legacyBody.properties.parentId
      if (token.pattern !== undefined || parent.maximum !== undefined) {
        // Once either constraint is published, both must be: a generator that drops one is a failure.
        assert(token.pattern !== undefined && parent.maximum !== undefined,
          key + ': the generated create schema must publish both the token pattern and the parentId maximum')
        // String keywords only constrain strings: the property itself must be a string, so the valid
        // string is accepted and a bare number (to which pattern and length do not apply) is not.
        assert.equal(token.type, 'string', key + ': generated token schema is a string')
        const published = new RegExp(token.pattern)
        assert(published.test('req-12345678'), key + ': generated token schema accepts req-12345678')
        assert(!published.test('x'), key + ': generated token schema rejects x')
        // Character-set probes apply to the published pattern itself.
        assert(!published.test('has space 123') && !published.test('bad/char-1234') && !published.test('x'.repeat(65)),
          key + ': generated token schema rejects spaces, other characters and overlong tokens')
        assert.equal(token.pattern, '^[A-Za-z0-9_-]{8,64}$', key + ': published token pattern is the declared one')
        assert(token.minLength === 8 && token.maxLength === 64, key + ': generated token length bounds')
        assert(9007199254740991 <= parent.maximum && !(9007199254740992 <= parent.maximum),
          key + ': generated parentId schema rejects 9007199254740992')
      } else {
        staleGeneratedSpec.push(key)
      }
    }
    if (route.route === 'librefinance.account.move') {
      // The legacy contract: parentId is required and nullable.
      const legacyMove = legacy.paths[route.path.replace(/^\/apps/, '')]?.[route.request.toLowerCase()]
      assert(legacyMove, key + ': legacy operation missing')
      const legacyBody = legacyMove.requestBody.content['application/json'].schema
      // The whole body is required, independently of the required-but-nullable field.
      assert.strictEqual(legacyMove.requestBody.required, true, key + ': legacy request body required')
      assert((legacyBody.required ?? []).includes('parentId'), key + ': legacy parentId required')
      assert.deepEqual(legacyBody.properties.parentId.type, ['integer', 'null'], key)
      // The complete property schema must accept an explicit null (move to the root) and a valid
      // integer; a constraint such as an enum cannot reject either. Omission is checked above.
      assert(acceptsScalar(legacyBody.properties.parentId, null), key + ': parentId accepts null')
      assert(acceptsScalar(legacyBody.properties.parentId, 7), key + ': parentId accepts a valid integer')
      assert(!acceptsScalar(legacyBody.properties.parentId, 0) && !acceptsScalar(legacyBody.properties.parentId, 'x'),
        key + ': parentId still rejects zero and non-integers')
      assert(!acceptsScalar({ type: ['integer', 'null'], enum: [7] }, null),
        'control: an enum without null rejects null')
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
      if (route.route === 'librefinance.account.create' || route.route === 'librefinance.account.update') {
        // Omitting parentId stays valid (optional); a present field must accept null.
        nullableInteger(schema.properties.parentId, key + ' parentId')
      }
      if (route.route === 'librefinance.account.update') {
        nullableScalar(schema.properties.active, 'boolean', key + ' active')
        // Explicit null is accepted for name and kind too (omitted = unchanged); requiredness
        // (checked above) and value nullability are independent.
        // Omitting parentId keeps the parent, so no `default: null` may be published for it.
        assert(!('default' in schema.properties.parentId), key + ': parentId publishes no default')
        nullableScalar(schema.properties.name, 'string', key + ' name')
        nullableScalar(schema.properties.kind, 'string', key + ' kind')
      }
      if (route.route === 'librefinance.account.move') {
        // Clients generated from the native schema must still be able to move to the root.
        nullableInteger(schema.properties.parentId, key + ' parentId')
        if (!(schema.required ?? []).includes('parentId')) {
          // The legacy contract and docs/API.md require parentId; the locked
          // extractor emits ?int as optional. Blocked, not satisfied.
          nativeRequiredBlocked.push(key + ' parentId')
        }
        if (op.requestBody.required !== true) {
          // The whole body may then be omitted by a native client (422 invalid_parent).
          nativeRequiredBlocked.push(key + ' request body')
        }
      }
    }
    // Exactly the declared statuses; the create routes answer 201, never 200.
    const successes = Array.isArray(success) ? success : [success]
    assert.deepEqual(Object.keys(op.responses).sort(), [...successes, ...errors].sort(), key)
    for (const status of successes) {
      const ok = op.responses[status].content['application/json'].schema
      assert.equal(ok.type, 'object', key)
      for (const field of fields) {
        assert(ok.required.includes(field) && ok.properties[field], key + ': ' + status + ' ' + field)
      }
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
      for (const status of successes) assert(old.responses[status], key + ': legacy success status ' + status)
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
  const posting = journal.properties.postings.items
  for (const [name, type] of Object.entries({
    legKind: 'string', originalCurrency: 'string', originalScale: 'integer',
    originalMinor: 'integer', fxRateId: 'integer', fxRate: 'string', fxEffectiveOn: 'string',
  })) {
    assert.equal(posting.properties[name]?.type, type, 'typed posting ' + name)
    assert(!posting.required.includes(name), 'legacy posting can omit ' + name)
  }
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
  assert.equal(account.properties.functional_balance_minor.type, 'integer')
  assert(account.required.includes('functional_balance_minor'), 'account exposes functional balance')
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
  // An out-of-range rollup is returned as null (exact decimal in rollup_minor_exact).
  assert(account.required.includes('rollup_minor') && account.required.includes('rollup_minor_exact'))
  nullableInteger(account.properties.rollup_minor, 'GET ' + base + 'accounts 200 accounts[].rollup_minor')
  // The exact decimal is always a string: never an integer and never null.
  const exactRollup = account.properties.rollup_minor_exact
  assert.equal(exactRollup.type, 'string', 'rollup_minor_exact is a string')
  assert(!allowsNull(exactRollup), 'rollup_minor_exact rejects null')
  assert(exactRollup.enum === undefined && exactRollup.nullable !== true, 'rollup_minor_exact is not nullable')
  // Value-level check of the complete field schema: a representative out-of-range exact decimal
  // must be accepted, while null and numbers are refused. Unevaluated keywords are never ignored.
  const acceptsExact = (schema, value) => {
    const annotations = ['description', 'title', 'default', 'example', 'examples', 'deprecated']
    for (const keyword of Object.keys(schema)) {
      if (!['type', 'const', 'enum', 'pattern', 'minLength', 'maxLength', 'nullable', ...annotations].includes(keyword)) {
        throw new Error('rollup_minor_exact: unevaluated schema keyword ' + keyword)
      }
    }
    if (schema.type !== 'string' || typeof value !== 'string') return false
    if (schema.const !== undefined && schema.const !== value) return false
    if (schema.enum !== undefined && !schema.enum.includes(value)) return false
    if (schema.pattern !== undefined && !new RegExp(schema.pattern).test(value)) return false
    if (schema.minLength !== undefined && value.length < schema.minLength) return false
    if (schema.maxLength !== undefined && value.length > schema.maxLength) return false
    return true
  }
  for (const accepted of ['0', '-5', '9007199254740992', '-9223372036854775809']) {
    assert(acceptsExact(exactRollup, accepted), 'rollup_minor_exact accepts the exact decimal ' + accepted)
  }
  assert(!acceptsExact(exactRollup, null) && !acceptsExact(exactRollup, 5),
    'rollup_minor_exact rejects null and numeric values')
  assert(!acceptsExact({ type: 'string', const: '0' }, '9007199254740992'),
    'control: a const schema is detected as rejecting a large exact amount')
  const updated = schemaOf('PUT ' + base + 'accounts/{accountId}')
  assert(updated.required.includes('parent_id'))
  nullableInteger(updated.properties.parent_id, 'PUT ' + base + 'accounts/{accountId} 200 parent_id')
  nullableInteger(schemaOf('PUT ' + base + 'accounts/{accountId}/parent').properties.parent_id,
    'PUT ' + base + 'accounts/{accountId}/parent 200 parent_id')
  // The locked extractor cannot emit strict 3.1 null or a required ?int body field
  // yet (upstream limitation, outside this repository). Only this exact, known set
  // is tolerated and it is never reported as satisfied: any new or changed blocked
  // schema fails, and a fixed extractor (empty set) must be reflected here.
  nullableScalar(schemaOf('POST ' + base + 'account-templates/{templateId}/preview').properties.create.items.properties.parent,
    'string', 'POST ' + base + 'account-templates/{templateId}/preview 200 create[].parent')
  // With no required body property the extractor also marks the entire move body optional.
  const knownRequiredBody = 'PUT /apps/librefinance/api/spaces/{spaceId}/accounts/{accountId}/parent request body'
  const knownBlocked = [
    'PUT /apps/librefinance/api/spaces/{spaceId}/accounts/{accountId}/parent parentId',
    'POST /apps/librefinance/api/spaces/{spaceId}/accounts parentId',
    'PUT /apps/librefinance/api/spaces/{spaceId}/accounts/{accountId} parentId',
    'PUT /apps/librefinance/api/spaces/{spaceId}/accounts/{accountId} active',
    'PUT /apps/librefinance/api/spaces/{spaceId}/accounts/{accountId} name',
    'PUT /apps/librefinance/api/spaces/{spaceId}/accounts/{accountId} kind',
    'PUT ' + base + 'accounts/{accountId} 200 parent_id',
    'GET ' + base + 'accounts 200 accounts[].parent_id',
    'GET ' + base + 'accounts 200 accounts[].rollup_minor',
    'POST ' + base + 'accounts 201 parent_id',
    'PUT ' + base + 'accounts/{accountId}/parent 200 parent_id',
    'POST ' + base + 'account-templates/{templateId}/preview 200 create[].parent',
  ]
  assert.deepEqual([...extractorNullMarkerOnly].sort(), [...knownBlocked].sort(),
    'native strict 3.1 null blockers drifted from the known extractor limitation')
  assert.deepEqual(nativeRequiredBlocked, [knownBlocked[0], knownRequiredBody],
    'native required-field blockers drifted from the known extractor limitation')
  // Reported only after the complete blocker sets (including create[].parent) are asserted.
  if (extractorNullMarkerOnly.length > 0) {
    console.log('BLOCKED native strict 3.1 null compatibility (extractor emits nullable keyword only): ' + [...new Set(extractorNullMarkerOnly)].join('; '))
  }
  if (nativeRequiredBlocked.length > 0) {
    console.log('BLOCKED native required-field fidelity (extractor emits ?int as optional): ' + nativeRequiredBlocked.join('; '))
  }
  if (staleGeneratedSpec.length > 0) {
    console.log('UNPROVEN generated openapi.json predates the account create constraints (regenerate from tests/openapi/generate.php): ' + staleGeneratedSpec.join('; '))
  }
  blockedSummary = ' [UNPROVEN native strict 3.1: ' + knownBlocked.length + ' schemas blocked by extractor, not satisfied]'
  const templatePreview = schemaOf('POST ' + base + 'account-templates/{templateId}/preview')
  assert.equal(templatePreview.properties.requires_confirmation.type, 'boolean')
  assert.equal(templatePreview.properties.create.items.properties.kind.type, 'string')
  assert(allowsNull(templatePreview.properties.create.items.properties.parent))
  assert.equal(schemaOf('GET ' + base + 'account-templates').properties.templates.items.properties.accountCount.type, 'integer')
  for (const status of ['201', '200']) {
    assert.equal(schemaOf('POST ' + base + 'account-templates/{templateId}/apply', status).properties.created.items.type,
      'string', 'template apply ' + status + ' created lists account codes')
  }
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
  console.log('Strict native OpenAPI ledger group: ' + routes.length + ' account, journal, activity, movement, transfer and payment-method operations checked ('
    + legacyCompared + ' compared with the legacy specification, ' + excluded.length + ' HTML route excluded)' + blockedSummary)
}

// Workspace authority, catalogue, SaaS and governance contract checks (#187).
{
  const native = native31.standard
  const admin = native31.administration
  const legacy = JSON.parse(readFileSync('openapi.json', 'utf8'))
  const routes = group187Routes
  const methods = ['get', 'post', 'put', 'patch', 'delete']
  const collect = spec => new Map(Object.entries(spec.paths).flatMap(([path, item]) =>
    methods.filter(method => item[method]).map(method =>
      [method.toUpperCase() + ' ' + path.replace(/^\/index\.php/, ''), item[method]])))
  const keyOf = route => route.request + ' ' + route.path
  // Complete inventory of the real application (all controller groups).
  const extracted = [...collect(native).keys(), ...collect(admin).keys()]
  assert.equal(new Set(extracted).size, extracted.length, 'no operation in both scopes')
  assert.deepEqual(extracted.sort(), expectedKeys)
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
}

// Commercial and tax contract checks in the established 3.0 dialect (#185).
{
  const native = native30.standard
  // The extractor emits `nullable: true` for nullable values. That keyword is only
  // valid in OpenAPI 3.0, so this group is extracted and asserted in that dialect.
  assert.equal(native.openapi, '3.0.3', 'invoicing group is extracted as OpenAPI 3.0.3')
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
  assert.equal(routes.length, 22)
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
        ['issueOn', false], ['totalMinor', false], ['afterId', false], ['sourceNamespace', false],
        ['sourceCompany', false], ['resource', false], ['sourceRecordId', false]], null],
    'librefinance.invoice.originidentities': ['200', write, ['status', 'invoiceId', 'identity'],
      [['spaceId', true], ['sourceNamespace', true], ['sourceCompany', true], ['resource', true], ['sourceRecordId', true]], null],
    'librefinance.invoice.recordoriginidentity': ['201', write, ['replayed', 'identity'],
      [['spaceId', true], ['invoiceId', true]],
      [['sourceNamespace', true], ['sourceCompany', true], ['resource', true], ['sourceRecordId', true]]],
    'librefinance.invoice.show': ['200', write, ['invoice', 'lines', 'allocations', 'obligationId'],
      [['spaceId', true], ['invoiceId', true]], null],
    'librefinance.invoice.create': ['201', write,
      ['id', 'number', 'status', 'currency', 'country', 'region', 'subtotalMinor', 'taxMinor', 'withheldMinor', 'totalMinor'],
      [['spaceId', true]], [['number', true], ['kind', true], ['contactId', true], ['issueOn', true], ['dueOn', true],
        ['lines', true], ['country', true], ['region', false], ['customFields', false]]],
    'librefinance.invoice.update': ['200', write,
      ['id', 'number', 'status', 'version', 'currency', 'country', 'region', 'subtotalMinor', 'taxMinor', 'withheldMinor', 'totalMinor'],
      [['spaceId', true], ['invoiceId', true]], [['expectedVersion', true], ['contactId', true], ['issueOn', true],
        ['dueOn', true], ['lines', true], ['country', true], ['region', false], ['customFields', false]]],
    'librefinance.invoice.remove': ['200', write, ['id', 'number', 'status', 'version', 'disposition'],
      [['spaceId', true], ['invoiceId', true], ['expectedVersion', true]], null],
    'librefinance.invoice.issue': ['200', write, ['id', 'status', 'isFiscalDocument'],
      [['spaceId', true], ['invoiceId', true]], [['expectedVersion', false]]],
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

  // The document is OpenAPI 3.0.3 (asserted above), where null acceptance is
  // `nullable: true` on a Schema Object that also declares a `type`. Evaluate
  // acceptance of concrete values instead of searching for a keyword.
  const resolve = schema => {
    if (typeof schema.$ref !== 'string') return schema
    const target = schema.$ref.replace(/^#\//, '').split('/').reduce((node, key) => node?.[key], native)
    assert(target, 'unresolved $ref ' + schema.$ref)
    // Keep sibling keywords (such as `nullable`) beside `$ref` when resolving.
    const { $ref, ...siblings } = schema
    return resolve({ ...target, ...siblings })
  }
  const accepts = (raw, value) => {
    const schema = resolve(raw)
    // OpenAPI 3.0.3 semantics: null is accepted only when `nullable: true` is set
    // on the schema (also beside anyOf/oneOf), or through an explicit `null` type.
    // OpenAPI 3.0.3 extends null only when the same Schema Object has an explicit `type`.
    if (value === null && schema.nullable === true && schema.type !== undefined) return true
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
  const snapshotSchema = line.properties.tax_snapshot
  // OpenAPI 3.0.3 (the extracted dialect): `nullable: true` adds null only beside
  // an explicit `type`. A typeless wrapper (allOf/anyOf/oneOf) with `nullable` is
  // never counted as accepting null; `accepts` implements exactly that rule.
  assert(accepts({ type: ['integer', 'null'] }, null), 'self-check: type array accepts null')
  assert(!accepts({ type: 'integer' }, null), 'self-check: a bare type rejects null')
  assert(accepts({ type: 'integer', nullable: true }, null), 'self-check: typed nullable accepts null')
  assert(!accepts({ nullable: true, oneOf: [{ type: 'integer' }] }, null), 'self-check: typeless nullable rejects null')
  assert(accepts(snapshotSchema, null), 'tax_snapshot accepts null: ' + JSON.stringify(snapshotSchema))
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
  // An empty page returns `nextAfterId: null`. In OpenAPI 3.0.3 the schema must accept
  // null through `nullable: true` beside an explicit `type`, accept an id, and reject
  // a string. A failure here fails the run; no limitation is tolerated.
  assert(accepts(nextAfterId, null), 'nextAfterId accepts null: ' + JSON.stringify(nextAfterId))
  assert(accepts(nextAfterId, 12), 'nextAfterId accepts an id')
  assert(!accepts(nextAfterId, 'invalid'), 'nextAfterId rejects a string')
  // issued_at is null for a draft and a raw database integer or numeric string once issued.
  const issuedAt = detail.properties.invoice.properties.issued_at
  assert(accepts(issuedAt, null), 'issued_at accepts null: ' + JSON.stringify(issuedAt))
  assert(accepts(issuedAt, 1), 'issued_at accepts an integer')
  assert(accepts(issuedAt, '1'), 'issued_at accepts a numeric string')
  assert(!accepts(issuedAt, true), 'issued_at rejects a boolean')
  // Both origin fields are null when no origin is supplied. They must be inline objects
  // (type: object + nullable) so strict acceptance of null holds, not an untyped allOf alias.
  const duplicateProps = schemaOf(base + 'invoice-duplicate-candidates').properties
  const identitySample = { id: 1, sourceNamespace: 'ns', sourceCompany: 'co', resource: 'invoice',
    sourceRecordId: 'r1', invoiceId: 7, recordedBy: 'user', recordedAt: 1 }
  const originSamples = {
    originMatch: { invoiceId: 7, identity: identitySample },
    knownDocumentOrigin: { status: 'verified', identities: [identitySample] },
  }
  for (const [field, sample] of Object.entries(originSamples)) {
    const origin = duplicateProps[field]
    assert(accepts(origin, null), field + ' accepts null: ' + JSON.stringify(origin))
    assert(accepts(origin, sample), field + ' accepts an object')
    assert(!accepts(origin, 'invalid'), field + ' rejects a string')
    assert(!accepts(origin, {}), field + ' rejects an incomplete object')
  }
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
  // Controls: a bare integer schema rejects null; under 3.0 `nullable: true` accepts it.
  assert(!accepts({ type: 'integer' }, null) && !accepts({ type: 'integer', nullable: false }, null))
  assert(accepts({ type: 'integer', nullable: true }, null), '3.0 nullable accepts null')
  // The extractor marks nullable unions with `nullable: true` on the anyOf wrapper, which `accepts` honours;
  // a bare `nullable` without a type or union, and non-null values outside the union, are still rejected.
  assert(!accepts({ anyOf: [{ type: 'integer' }], nullable: true }, null), 'nullable beside a typeless anyOf is not valid 3.0.3 null acceptance')
  assert(!accepts({ oneOf: [{ type: 'integer' }], nullable: true }, null), 'nullable beside a typeless oneOf is not valid 3.0.3 null acceptance')
  assert(!accepts({ anyOf: [{ type: 'integer' }], nullable: true }, 'invalid'), 'nullable beside anyOf does not accept other values')
  assert(!accepts({ nullable: true }, null), 'nullable without an explicit type or union does not accept null')
  assert(!accepts({ type: ['integer', 'null'] }, 'invalid'))
  assert(accepts({ type: ['integer', 'null'] }, null) && accepts({ anyOf: [{ type: 'integer' }, { type: 'null' }] }, null))
  const lineRequired = operations.get(post + 'invoices').requestBody.content['application/json'].schema.properties.lines.items.required ?? []
  for (const field of ['taxRuleId', 'taxRuleIds', 'discountMinor']) {
    assert(!lineRequired.includes(field), 'line input ' + field + ' is optional')
  }
  assert(operations.get(post + 'obligations').responses['201'])
  assert(operations.get(post + 'tax-rules').responses['409'])
  console.log('Strict native OpenAPI group: 22 invoice, obligation, settlement, payment, recurrence and tax-rule operations verified')
}

{
  const native = native31.standard
  const base = '/index.php/apps/librefinance/api/spaces/{spaceId}/'
  const jsonSchema = (path, method, status) => native.paths[path][method].responses[status].content['application/json'].schema
  const capabilities = jsonSchema(base + 'ai/capabilities', 'get', '200')
  assert.deepEqual(capabilities.properties.automaticFinancialWrites.enum, [false])
  assert.deepEqual(capabilities.properties.explicitConsentRequired.enum, [true])
  const analyze = native.paths[base + 'ai/analyze'].post
  assert.deepEqual(analyze.requestBody.content['application/json'].schema.properties.consent.enum, [true])
  assert.deepEqual(jsonSchema(base + 'ai/analyze', 'post', '202').properties.scope.enum, ['aggregated_totals_only'])
  const reconciliation = native.paths[base + 'transactions/{transactionId}/reconciliation-candidates'].get
  const window = reconciliation.parameters.find(p => p.name === 'windowDays')
  assert.equal(window.schema.type, 'integer')
  assert(window.description.includes('0 to 30') && window.description.includes('422'))
  // Nextcloud also enforces int ranges in @param at dispatch time (400).
  // Keep service-level rejection (422) and its existing error envelope.
  assert.equal(window.schema.minimum, undefined)
  assert.equal(window.schema.maximum, undefined)
  const cursor = reconciliation.parameters.find(p => p.name === 'afterId')
  assert.equal(cursor.schema.type, 'integer')
  assert(cursor.description.includes('Non-negative') && cursor.description.includes('422'))
  const page = jsonSchema(base + 'transactions/{transactionId}/reconciliation-candidates', 'get', '200')
  assert.deepEqual(page.properties.candidateStatus.enum, ['unique', 'ambiguous', 'no_candidate', 'unconfirmed'])
  assert.equal(page.properties.evidence.properties.windowDays.minimum, 0)
  assert.equal(page.properties.evidence.properties.windowDays.maximum, 30)
  const mcp = native.paths['/index.php/apps/librefinance/api/mcp'].post
  assert(mcp.parameters.some(p => p.name === 'mcp-protocol-version' && p.description.includes('2025-06-18')))
  assert(mcp.parameters.some(p => p.name === 'origin'))
  assert(mcp.parameters.some(p => p.name === 'content-length'))
  assert(!mcp.responses['202'].content, 'MCP notifications have no response body')
  for (const status of ['200', '400', '403', '404', '413']) assert(mcp.responses[status].content['application/json'])
  assert.deepEqual(jsonSchema('/index.php/apps/librefinance/api/mcp', 'post', '200').properties.jsonrpc.enum, ['2.0'])
  console.log('Strict native AI, reconciliation and MCP metadata verified; remaining schema-expression gaps are tracked in docs/OPENAPI.md')
}
