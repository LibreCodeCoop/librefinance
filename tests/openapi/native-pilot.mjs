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
  'SaasWorkspace', 'Search', 'Space', 'Evidence']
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
  assert.equal(routes.length, 20)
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
    + legacyCompared + ' compared with the legacy specification, ' + excluded.length + ' HTML route excluded)')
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
  assert.equal(routes.length, 93)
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
  const evidence = 'contractVersion,spaceId,evidenceId,subjectType,subjectId,fileId,versionId,sha256,kind,derivativeId,state,status,createdBy,createdAt'
  // Read and revoke return a redacted reference unless the actor also has native file access.
  const evidenceReference = 'contractVersion,spaceId,evidenceId,state,status'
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
    'librefinance.evidence.link': ['201', std, evidenceReference, 'spaceId', 'fileId,subjectType,subjectId,kind?,derivativeId?'],
    'librefinance.evidence.read': ['200', std, evidenceReference, 'spaceId,evidenceId,subjectType?,subjectId?', null],
    'librefinance.evidence.revoke': ['200', std, evidenceReference, 'spaceId,evidenceId', null],
    'librefinance.evidence.download': ['200', conflict, null, 'spaceId,evidenceId,subjectType?,subjectId?', null],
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
    // Evidence link, read and revoke pair Basic with the OCS-APIRequest header in one
    // requirement and offer the browser-session request token as the separate alternative;
    // the explicit evidence download offers Basic or the signed-in session cookie (no
    // request token); every other operation keeps plain Basic.
    const pairedHeader = ['librefinance.evidence.link', 'librefinance.evidence.read',
      'librefinance.evidence.revoke'].includes(route.route)
    const sessionDownload = route.route === 'librefinance.evidence.download'
    assert.deepEqual(old.security, pairedHeader
      ? [{ NextcloudAppPassword: [], OcsApiRequest: [] }]
      : [{ NextcloudAppPassword: [] }], key)
    // The browser-session flow (valid requesttoken, no Basic credentials) cannot be expressed as a
    // security alternative without a cookie scheme, so it is prose-only; the prose must say so.
    if (pairedHeader) {
      assert(/requesttoken/.test(legacy.components.securitySchemes.OcsApiRequest.description)
        && /signed-in browser session/.test(legacy.components.securitySchemes.OcsApiRequest.description)
        && /signed-in browser session flows[^.]*outside this machine-readable contract/.test(legacy.info.description),
      key + ': browser-session flow is described as prose-only')
    }
    // No cookie scheme is declared anywhere: cookie names are installation-specific.
    assert(!JSON.stringify(legacy.components.securitySchemes).includes('"in":"cookie"'), key)
    if (sessionDownload) {
      assert(/cookie jar/.test(old.description), key + ': session authentication is described')
    }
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
      // Evidence download is original bytes of any type, never an image.
      const mimes = route.route === 'librefinance.evidence.download'
        ? ['application/octet-stream'] : ['image/jpeg', 'image/png', 'image/webp']
      assert.deepEqual(Object.keys(content).sort(), mimes, key)
      for (const mime of Object.keys(content)) {
        assert.deepEqual([content[mime].schema.type, content[mime].schema.format], ['string', 'binary'], key)
      }
      for (const name of ['Cache-Control', 'X-Content-Type-Options']) {
        assert(op.responses[success].headers?.[name], key + ': header ' + name)
      }
      assert.equal(op.requestBody, undefined, key)
    } else {
      const ok = op.responses[success].content['application/json'].schema
      // A union response (evidence link: full or redacted) must satisfy the common
      // fields in every variant.
      // Only the evidence link and read declare a union; every other route must be a plain object.
      const declaresUnion = ['librefinance.evidence.link', 'librefinance.evidence.read'].includes(route.route)
      assert(declaresUnion ? Array.isArray(ok.anyOf) : (!ok.anyOf && !ok.oneOf), key + ': union only where declared')
      const okVariants = declaresUnion ? ok.anyOf : [ok]
      for (const okVariant of okVariants) {
        assert.equal(okVariant.type, 'object', key)
        for (const field of list(fieldText)) {
          assert(okVariant.required.includes(field) && okVariant.properties[field], key + ': ' + field)
        }
      }
    }
    for (const status of errors) {
      const error = op.responses[status].content?.['application/json']?.schema
      assert(error, key + ': ' + status + ' has a JSON body schema')
      const variants = expand(error)
      const isEvidence = String(route.route).startsWith('librefinance.evidence.')
      if (isEvidence && status === '403') {
        // Evidence 403 carries both the controller's error body and the framework message.
        assert(variants.some(v => v.properties.error) && variants.some(v => !v.properties.error && v.properties.message),
          key + ': evidence 403 declares error and framework message variants')
      }
      if (isEvidence && status === '401') {
        // Nextcloud's real framework 401 body is {message}: that branch must stay published
        // next to the controller's {error} branch.
        assert(variants.some(v => v.properties.error), key + ': evidence 401 declares the error variant')
        assert(variants.some(v => !v.properties.error && v.properties.message
          && v.properties.message.type === 'string'
          && JSON.stringify(Object.keys(v.properties)) === '["message"]'
          && JSON.stringify(v.required) === '["message"]'),
        key + ': evidence 401 declares the message-only framework variant')
      }
      for (const variant of variants) {
        if ((status === '401' || (isEvidence && status === '403')) && !variant.properties.error) {
          assert(variant.object, key + ': 401 envelope') // framework alternative
          if (isEvidence && status === '403') {
            assert(variant.properties.message && variant.properties.message.type === 'string',
              key + ': evidence 403 framework variant declares a string message')
            assert.deepEqual([Object.keys(variant.properties), variant.required], [['message'], ['message']],
              key + ': evidence 403 framework variant is message-only')
          }
        } else if (status === '401' || (isEvidence && status === '403')) {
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
  // Evidence is a typed contract: exact enums, nullable derivative and no content field.
  // The 201 is two variants: the full reference, or the redacted core when native access or
  // the active state cannot be confirmed after the commit (the link exists; no retry).
  const evidenceLink = body('POST /apps/librefinance/api/evidence/v1/spaces/{spaceId}/evidence', '201')
  // The branches overlap (a full derivative reference with status unavailable also fits the
  // open redacted branch), so they must be anyOf: oneOf would reject such a response.
  assert(!evidenceLink.oneOf && Array.isArray(evidenceLink.anyOf), 'link 201 variants are anyOf, not oneOf')
  const evidenceVariants = evidenceLink.anyOf
  assert(Array.isArray(evidenceVariants) && evidenceVariants.length === 2, 'link 201 has two variants')
  const evidenceBody = evidenceVariants.find(v => v.properties?.fileId)
  const evidenceRedacted = evidenceVariants.find(v => v !== evidenceBody)
  assert(evidenceBody && evidenceRedacted && !evidenceRedacted.properties.fileId, 'full and redacted variants')
  assert.deepEqual(Object.keys(evidenceRedacted.properties).sort(),
    ['contractVersion', 'evidenceId', 'spaceId', 'state', 'status'])
  assert.deepEqual([...evidenceRedacted.required].sort(),
    ['contractVersion', 'evidenceId', 'spaceId', 'state', 'status'])
  assert((evidenceBody.required ?? []).includes('evidenceId'))
  // The pinned extractor emits the 3.0 `nullable` keyword in both dialects (an extractor
  // limitation; the 3.1 rendering is not ours to change). Null acceptance is therefore
  // asserted where the keyword is valid, as for the other nullable groups: in OpenAPI
  // 3.0.3 a typed `nullable: true` accepts an original's null and a derivative's string,
  // checked structurally instead of by substring.
  const derivative30 = (() => {
    const op = native30.standard.paths['/index.php/apps/librefinance/api/evidence/v1/spaces/{spaceId}/evidence'].post
    const schema = op.responses['201'].content['application/json'].schema
    const full = (schema.anyOf ?? schema.oneOf).find(v => v.properties?.fileId)
    return full.properties.derivativeId
  })()
  // OpenAPI 3.1 limit: the pinned extractor renders the same 3.0 `nullable` keyword in the 3.1
  // document, so the 3.1 response schema is an inventory of operations, not a wire contract for a
  // null derivativeId. The wire contract for both kinds is the legacy EvidenceLinked schema below.
  const legacyLinked = legacy.components.schemas.EvidenceLinked
  assert.equal(legacyLinked.oneOf.length, 2, 'legacy EvidenceLinked ties derivativeId to kind')
  const [linkedOriginal, linkedDerivative] = legacyLinked.oneOf
  assert.equal(linkedOriginal.properties.kind.const, 'original')
  assert.equal(linkedOriginal.properties.derivativeId.type, 'null')
  assert.equal(linkedDerivative.properties.kind.const, 'derivative')
  assert.equal(linkedDerivative.properties.derivativeId.type, 'string')
  assert.equal(linkedDerivative.properties.derivativeId.minLength, 1)
  assert.equal(derivative30.type, 'string', 'derivativeId is typed')
  assert.strictEqual(derivative30.nullable, true, 'derivativeId accepts null (original) and a string (derivative)')
  assert(!(evidenceBody.required ?? []).includes('derivativeId') === false, 'derivativeId is always present')
  const enumOf = schema => [...(schema.enum ?? [])].sort()
  assert.deepEqual(enumOf(evidenceBody.properties.status), ['available', 'unavailable'])
  assert.deepEqual(enumOf(evidenceBody.properties.kind), ['derivative', 'original'])
  assert(!('content' in evidenceBody.properties) && !('path' in evidenceBody.properties))
  assert(!('content' in evidenceRedacted.properties) && !('path' in evidenceRedacted.properties))
  // Link and read both return the same two distinct variants: the full reference (every
  // file-derived field required) or the redacted core (always unavailable, no file field).
  const fileFields = ['subjectType', 'subjectId', 'fileId', 'versionId', 'sha256', 'kind',
    'derivativeId', 'createdBy', 'createdAt']
  const readSchema = body('GET /apps/librefinance/api/evidence/v1/spaces/{spaceId}/evidence/{evidenceId}')
  assert(!readSchema.oneOf && Array.isArray(readSchema.anyOf), 'read 200 variants are anyOf, not oneOf')
  const readVariants = readSchema.anyOf
  assert(Array.isArray(readVariants) && readVariants.length === 2, 'read 200 has two variants')
  const readFull = readVariants.find(v => v.properties?.fileId)
  const readRedacted = readVariants.find(v => v !== readFull)
  assert(readFull && readRedacted, 'read full and redacted variants')
  assert.deepEqual(enumOf(readRedacted.properties.status), ['unavailable'])
  // Extractor limitation (documented in docs/OPENAPI.md): the native variant cannot be closed, so
  // it is only checked structurally here; the closed legacy redacted schema (asserted below) is the
  // instance-level guard.
  assert.deepEqual(Object.keys(readRedacted.properties).sort(),
    ['contractVersion', 'evidenceId', 'spaceId', 'state', 'status'])
  assert.deepEqual([...(readRedacted.required ?? [])].sort(),
    ['contractVersion', 'evidenceId', 'spaceId', 'state', 'status'])
  for (const field of fileFields) {
    assert((evidenceBody.required ?? []).includes(field), 'link requires ' + field)
    assert((readFull.required ?? []).includes(field), 'read full variant requires ' + field)
    // A required name must also be declared: the variants describe every file field.
    assert(evidenceBody.properties[field] && readFull.properties[field], 'full variants declare ' + field)
    assert(!(field in evidenceRedacted.properties) && !(field in readRedacted.properties),
      field + ' absent from the redacted variants')
  }
  assert.deepEqual(enumOf(evidenceRedacted.properties.status), ['unavailable'])
  // Revoke promises only the five redacted fields, and only a revoked, unavailable reference.
  const revoked = body('POST /apps/librefinance/api/evidence/v1/spaces/{spaceId}/evidence/{evidenceId}/revoke')
  assert.deepEqual(Object.keys(revoked.properties).sort(),
    ['contractVersion', 'evidenceId', 'spaceId', 'state', 'status'])
  assert.deepEqual([...revoked.required].sort(), ['contractVersion', 'evidenceId', 'spaceId', 'state', 'status'])
  assert.deepEqual(enumOf(revoked.properties.state), ['revoked'])
  assert.deepEqual(enumOf(revoked.properties.status), ['unavailable'])
  assert(operations.get('GET /apps/librefinance/api/evidence/v1/spaces/{spaceId}/evidence/{evidenceId}/download').responses['409'])
  // The legacy contract mirrors what the server accepts: only an original (no
  // derivativeId) or a derivative (kind and derivativeId) link body validates, a
  // binary 200 and a JSON 409 on download, and the subject pairing rule.
  const legacyLink = legacy.paths['/librefinance/api/evidence/v1/spaces/{spaceId}/evidence'].post
    .requestBody.content['application/json'].schema
  assert.equal(legacyLink.oneOf.length, 2)
  const [legacyOriginal, legacyDerivative] = legacyLink.oneOf
  assert.deepEqual(legacyOriginal.properties.kind.enum, ['original'])
  assert.equal(legacyOriginal.properties.derivativeId.type, 'null')
  assert(!legacyOriginal.required.includes('derivativeId'))
  assert.deepEqual(legacyDerivative.properties.kind.enum, ['derivative'])
  assert(legacyDerivative.required.includes('kind') && legacyDerivative.required.includes('derivativeId'))
  assert(legacyOriginal.required.includes('fileId') && legacyDerivative.required.includes('fileId'))
  const legacyDownload = legacy.paths['/librefinance/api/evidence/v1/spaces/{spaceId}/evidence/{evidenceId}/download'].get
  assert.deepEqual(Object.keys(legacyDownload.responses['200'].content), ['application/octet-stream'])
  assert.deepEqual(legacyDownload.responses['200'].content['application/octet-stream'], {})
  const cachePattern = new RegExp(legacyDownload.responses['200'].headers['Cache-Control'].schema.pattern)
  assert(legacyDownload.responses['200'].headers['Cache-Control'].required === true, 'Cache-Control is required')
  assert(cachePattern.test('private, no-store') && cachePattern.test('no-store, private')
    && cachePattern.test('Private, No-Store')
    && !cachePattern.test('private') && !cachePattern.test('no-store')
    && !cachePattern.test('public, no-store') && !cachePattern.test('not-private, no-store')
    && !cachePattern.test('private, example="x, no-store, y"')
    && !cachePattern.test('no-store, example="private"'),
  'Cache-Control accepts both directives in any order')
  assert.deepEqual(legacyDownload.responses['200'].headers['X-Content-Type-Options'].schema.enum, ['nosniff'])
  assert.equal(legacyDownload.responses['200'].headers['X-Content-Type-Options'].required, true,
    'X-Content-Type-Options is required')
  // The attachment disposition is part of both download contracts; the published one is required and constrained.
  const nativeDownload200 = operations.get('GET /apps/librefinance/api/evidence/v1/spaces/{spaceId}/evidence/{evidenceId}/download').responses['200']
  assert(nativeDownload200.headers && nativeDownload200.headers['Content-Disposition'], 'native download declares Content-Disposition')
  const legacyDisposition = legacyDownload.responses['200'].headers['Content-Disposition']
  assert(legacyDisposition, 'legacy download declares Content-Disposition')
  assert.equal(legacyDisposition.required, true, 'legacy Content-Disposition is required')
  assert.equal(legacyDisposition.schema.type, 'string')
  const dispositionPattern = new RegExp(legacyDisposition.schema.pattern)
  assert(dispositionPattern.test('attachment; filename="x"') && dispositionPattern.test('attachment')
    && dispositionPattern.test('Attachment; filename=example.html') && dispositionPattern.test('ATTACHMENT ; filename="x"')
    && !dispositionPattern.test('inline')
    && !dispositionPattern.test('attachment-preview')
    && !dispositionPattern.test('not-attachment')
    && !dispositionPattern.test('inline; filename="attachment.txt"'), 'legacy Content-Disposition enforces attachment')
  // The published schema carries the exact bounded token the server enforces.
  for (const variant of [legacyOriginal, legacyDerivative]) {
    for (const name of ['subjectType', 'subjectId']) {
      assert.equal(variant.properties[name].pattern, '^[A-Za-z0-9][A-Za-z0-9_.:-]{0,95}$', name)
      assert.deepEqual([variant.properties[name].minLength, variant.properties[name].maxLength], [1, 96], name)
    }
  }
  assert.equal(legacyDerivative.properties.derivativeId.pattern, '^[A-Za-z0-9][A-Za-z0-9_.:-]{0,95}$')
  // The derivative branch says what the value is: an active original's evidenceId in the same
  // workspace and subject, not a file ID. The original branch keeps its null type (control).
  // Asserted on the live native extraction (from the controller docblock), which does not depend on
  // the committed legacy openapi.json being regenerated first.
  const nativeLinkBody = native30.standard.paths['/index.php/apps/librefinance/api/evidence/v1/spaces/{spaceId}/evidence']
    .post.requestBody.content['application/json'].schema
  const derivativeNote = nativeLinkBody.properties.derivativeId.description ?? ''
  assert(/evidenceId/.test(derivativeNote) && /active original/.test(derivativeNote)
    && /same workspace/.test(derivativeNote) && /subjectType and subjectId/.test(derivativeNote)
    && /not a file ID/.test(derivativeNote), 'derivative derivativeId description: ' + derivativeNote)
  assert.deepEqual([...legacyOriginal.required].sort(), ['fileId', 'subjectId', 'subjectType'],
    'original requires exactly fileId, subjectType and subjectId')
  assert.deepEqual([...legacyDerivative.required].sort(),
    ['derivativeId', 'fileId', 'kind', 'subjectId', 'subjectType'],
    'derivative requires exactly the original fields plus kind and derivativeId')
  // Exact required members of each published variant: the subject pair is always required,
  // kind stays optional for the original, and the derivative requires kind and derivativeId.
  for (const name of ['fileId', 'subjectType', 'subjectId']) {
    assert(legacyOriginal.required.includes(name), 'original requires ' + name)
    assert(legacyDerivative.required.includes(name), 'derivative requires ' + name)
  }
  assert(!legacyOriginal.required.includes('kind'), 'original keeps kind optional')
  assert(legacyDerivative.required.includes('kind') && legacyDerivative.required.includes('derivativeId'),
    'derivative requires kind and derivativeId')
  // Unauthenticated rejection is documented for every evidence operation.
  for (const path of ['/librefinance/api/evidence/v1/spaces/{spaceId}/evidence',
    '/librefinance/api/evidence/v1/spaces/{spaceId}/evidence/{evidenceId}',
    '/librefinance/api/evidence/v1/spaces/{spaceId}/evidence/{evidenceId}/revoke',
    '/librefinance/api/evidence/v1/spaces/{spaceId}/evidence/{evidenceId}/download']) {
    for (const operation of Object.values(legacy.paths[path])) {
      assert(operation.responses['401'], path + ': legacy 401')
      const unauthenticatedSchema = operation.responses['401'].content['application/json'].schema
      // The enclosing schema carries no validation keyword besides oneOf (and annotations).
      assert.deepEqual(Object.keys(unauthenticatedSchema).filter(k => !['oneOf', 'description', 'example'].includes(k)),
        [], path + ': 401 enclosing schema only composes branches')
      const unauthenticated = unauthenticatedSchema.oneOf
      // Each expected single-field body must validate on its own against one published branch.
      const acceptsBody = (schema, body) => schema.type === 'object'
        && (schema.required ?? []).every(key => key in body)
        && (schema.additionalProperties !== false
          || Object.keys(body).every(key => schema.properties && key in schema.properties))
        && Object.entries(body).every(([key, value]) => {
          const property = schema.properties?.[key]
          if (!property) return true
          // No JSON Schema validator is a dependency here: the keywords the published 401 branches
          // can use are checked explicitly, including the string constraints.
          return (property.type === undefined || property.type === typeof value)
            && (property.enum === undefined || property.enum.includes(value))
            && (property.const === undefined || property.const === value)
            && (typeof value !== 'string'
              || ((property.minLength === undefined || [...value].length >= property.minLength)
                && (property.maxLength === undefined || [...value].length <= property.maxLength)
                && (property.pattern === undefined || new RegExp(property.pattern, 'u').test(value))))
        })
      // oneOf: each body must match exactly one branch, and no extra branch may exist.
      assert.equal(unauthenticated.length, 2, path + ': 401 has exactly two branches')
      // The restricted matcher below understands only these keywords; any object-level
      // constraint it cannot evaluate (minProperties, not, allOf, ...) must fail here instead.
      for (const branch of unauthenticated) {
        assert.deepEqual(Object.keys(branch).filter(k => !['type', 'properties', 'required',
          'additionalProperties', 'description'].includes(k)), [], path + ': 401 branch uses unsupported keywords')
        assert.equal(branch.type, 'object', path + ': 401 branch is an object')
        // Property schemas too: only keywords the matcher evaluates (or that are annotations).
        for (const [name, property] of Object.entries(branch.properties ?? {})) {
          assert.deepEqual(Object.keys(property).filter(k => !['type', 'enum', 'const', 'minLength',
            'maxLength', 'pattern', 'description', 'example'].includes(k)), [],
          path + ': 401 property ' + name + ' uses unsupported keywords')
        }
      }
      const matches = body => unauthenticated.filter(s => acceptsBody(s, body)).length
      assert.equal(matches({ message: 'Current user is not logged in' }), 1, path + ': 401 message body')
      // The framework message is free text (a rejected login can answer an empty message).
      assert.equal(matches({ message: '' }), 1, path + ': 401 empty message body')
      const messageBranch = unauthenticated.find(s => s.properties && 'message' in s.properties)
      assert(messageBranch, path + ': 401 message branch')
      const messageProperty = messageBranch.properties.message
      assert.deepEqual(Object.keys(messageBranch.properties), ['message'], path + ': 401 message branch declares only message')
      assert.deepEqual(messageBranch.required, ['message'], path + ': 401 message branch requires exactly message')
      assert.equal(messageProperty.type, 'string', path + ': 401 message is a string')
      for (const keyword of ['enum', 'const', 'pattern', 'minLength', 'maxLength']) {
        assert.equal(messageProperty[keyword], undefined, path + ': 401 message is unrestricted (' + keyword + ')')
      }
      const errorBranch = unauthenticated.find(s => s.properties && 'error' in s.properties)
      assert(errorBranch, path + ': 401 controller branch')
      assert.deepEqual(errorBranch.required, ['error'], path + ': 401 controller branch requires exactly error')
      assert.deepEqual(Object.keys(errorBranch.properties), ['error'], path + ': 401 controller branch declares only error')
      assert.deepEqual(errorBranch.properties.error.enum, ['authentication_required'],
        path + ': 401 controller error is only authentication_required')
      assert.equal(matches({}), 0, path + ': 401 empty body matches no branch')
      assert.equal(matches({ error: 'other' }), 0, path + ': 401 other error code matches no branch')
      assert.equal(matches({ error: 'authentication_required' }), 1, path + ': 401 error body')
      assert.equal(matches({ message: 'Current user is not logged in', error: 'authentication_required' }), 0,
        path + ': 401 mixed body matches no branch')
      assert(unauthenticated.every(s => s.additionalProperties === false), path + ': 401 branches are closed')
      const invalid = operation.responses['422'].content['application/json'].schema
      assert.deepEqual(invalid.required, ['error'], path + ': 422 requires error')
      assert.equal(invalid.additionalProperties, false)
      const missing = operation.responses['404'].content['application/json'].schema
      assert.deepEqual(missing.required, ['error'], path + ': 404 requires error')
      assert(missing.properties.error.enum.includes('space_not_found')
        && missing.properties.error.enum.includes('evidence_not_found'), path + ': 404 codes')
      assert.equal(missing.properties.error.enum.includes('file_not_found'),
        operation === legacy.paths[path].post && path.endsWith('/evidence'), path + ': file_not_found only on link')
      assert(invalid.properties.error.enum.includes('invalid_evidence_reference')
        && invalid.properties.error.enum.includes('invalid_request'), path + ': 422 codes')
    }
  }
  // Lossless check on the raw text: a JavaScript Number cannot tell 2**63-1 from 2**63.
  const rawLegacy = readFileSync('openapi.json', 'utf8')
  // Scoped to the fileId schema objects only (flat objects): exactly the two link variants carry a
  // maximum, and each carries the exact token with nothing appended and no larger literal.
  const fileIdKey = /"fileId": ?\{/g
  const exactMaximumToken = '9223372036854775807'
  // Each site is located by its own schema path in the raw text: the two link request variants
  // under the link path, and EvidenceLinked.properties.fileId (the response bound), so a bound
  // removed in one place cannot be masked by the same bound on an unrelated fileId schema.
  const linkPathStart = rawLegacy.indexOf('"/librefinance/api/evidence/v1/spaces/{spaceId}/evidence"')
  assert(linkPathStart >= 0, 'link path is located in the raw text')
  // The member's own value is delimited by brace matching (string-aware), so neither the order of
  // the paths nor of the schemas in the document matters.
  const objectAt = (text, keyStart) => {
    // Start after the key's closing quote: a path key such as ".../{spaceId}/evidence" itself
    // contains braces that must not be taken for the start of the member's object.
    const open = text.indexOf('{', text.indexOf('":', keyStart))
    let depth = 0
    let inString = false
    for (let i = open; i < text.length; i++) {
      const ch = text[i]
      if (inString) {
        if (ch === '\\') i++
        else if (ch === '"') inString = false
      } else if (ch === '"') inString = true
      else if (ch === '{') depth++
      else if (ch === '}' && --depth === 0) return text.slice(open, i + 1)
    }
    throw new Error('unterminated object in openapi.json')
  }
  // The original numeric token of the member's own top-level "maximum", read from the parsed schema
  // (JSON.parse source text access), so braces inside descriptions or examples cannot hide it and
  // JavaScript number rounding cannot tell 2**63-1 from 2**63. Undefined when no maximum is declared.
  // The whole document is parsed once with source text access; each fileId schema is then selected
  // by its exact path (never by a text search), and only that property's own "maximum" token counts.
  const maximumSources = new Map()
  const losslessRoot = JSON.parse(rawLegacy, function (key, value, context) {
    if (key === 'maximum' && typeof value === 'number') maximumSources.set(this, context.source)
    return value
  })
  const linkSchema = losslessRoot.paths['/librefinance/api/evidence/v1/spaces/{spaceId}/evidence'].post
    .requestBody.content['application/json'].schema
  assert.equal(linkSchema.oneOf.length, 2, 'link request has the original and derivative variants')
  const fileIdSites = {
    'link original request': linkSchema.oneOf[0].properties.fileId,
    'link derivative request': linkSchema.oneOf[1].properties.fileId,
    'EvidenceLinked response': losslessRoot.components.schemas.EvidenceLinked.properties.fileId,
  }
  for (const [site, schema] of Object.entries(fileIdSites)) {
    assert(schema !== undefined, site + ' fileId schema exists at its path')
    assert.equal(maximumSources.get(schema), exactMaximumToken,
      site + ' fileId maximum is exactly ' + exactMaximumToken)
  }
  assert(legacyOriginal.properties.fileId.maximum !== undefined
    && legacyDerivative.properties.fileId.maximum !== undefined, 'both link variants declare the maximum')
  assert.equal(legacyOriginal.properties.fileId.minimum, 1)
  assert.equal(legacyDerivative.properties.fileId.minimum, 1)
  // Exactly one optional query parameter per name, each with minLength 1, on read and download.
  const assertSubjectParameters = (operation, label) => {
    for (const name of ['subjectType', 'subjectId']) {
      const matches = operation.parameters.filter(p => p.name === name)
      assert.equal(matches.length, 1, label + ': exactly one ' + name)
      assert.equal(matches[0].in, 'query', label + ': ' + name + ' is a query parameter')
      assert(!matches[0].required, label + ': ' + name + ' optional')
      assert.equal(matches[0].schema.minLength, 1, label + ': ' + name + ' minLength 1')
      assert(!('default' in matches[0].schema), label + ': ' + name + ' publishes no default')
    }
  }
  assertSubjectParameters(legacyDownload, 'legacy download')
  assertSubjectParameters(legacy.paths['/librefinance/api/evidence/v1/spaces/{spaceId}/evidence/{evidenceId}'].get,
    'legacy read')
  // Every legacy evidence operation documents the browser sign-in redirect next to 401.
  // Revoke promises exactly a revoked reference.
  for (const path of ['/librefinance/api/evidence/v1/spaces/{spaceId}/evidence',
    '/librefinance/api/evidence/v1/spaces/{spaceId}/evidence/{evidenceId}',
    '/librefinance/api/evidence/v1/spaces/{spaceId}/evidence/{evidenceId}/revoke',
    '/librefinance/api/evidence/v1/spaces/{spaceId}/evidence/{evidenceId}/download']) {
    for (const operation of Object.values(legacy.paths[path])) {
      assert(operation.responses['303']?.headers?.Location && operation.responses['401'],
        path + ': legacy documents 303 and 401')
      assert(operation.responses['302']?.headers?.Location, path + ': legacy documents the same-site 302')
    }
  }
  const legacyRevokeRef = legacy.paths['/librefinance/api/evidence/v1/spaces/{spaceId}/evidence/{evidenceId}/revoke']
    .post.responses['200'].content['application/json'].schema
  const legacyRevoked = legacyRevokeRef.$ref
    ? legacy.components.schemas[legacyRevokeRef.$ref.split('/').pop()] : legacyRevokeRef
  assert.equal(legacyRevoked.properties.state.const, 'revoked', 'legacy revoke state is const revoked')
  assert.equal(legacyRevoked.properties.status.const, 'unavailable', 'legacy revoke status is const unavailable')
  assert.deepEqual([...legacyRevoked.required].sort(),
    ['contractVersion', 'evidenceId', 'spaceId', 'state', 'status'])
  // Legacy link 201 accepts the redacted core as well as the full reference.
  const legacyLinkBody = legacy.paths['/librefinance/api/evidence/v1/spaces/{spaceId}/evidence'].post
    .responses['201'].content['application/json'].schema
  const resolveLegacy = schema => schema.$ref
    ? legacy.components.schemas[schema.$ref.split('/').pop()] : schema
  // Link 201 and read 200 both publish the full-or-redacted pair.
  const legacyReadBody = legacy.paths['/librefinance/api/evidence/v1/spaces/{spaceId}/evidence/{evidenceId}'].get
    .responses['200'].content['application/json'].schema
  // Every declared constraint must agree on "unavailable" (JSON Schema applies const and enum
  // together), and at least one of them must be declared.
  const assertOnlyUnavailable = (schema, label) => {
    assert(schema.const !== undefined || schema.enum !== undefined, label + ' declares const or enum')
    // A declared type must be a string: a type integer with const "unavailable" matches no value.
    if (schema.type !== undefined) assert.equal(schema.type, 'string', label + ' type')
    if (schema.const !== undefined) assert.equal(schema.const, 'unavailable', label + ' const')
    if (schema.enum !== undefined) assert.deepEqual(schema.enum, ['unavailable'], label + ' enum')
    // Pin the allowed keywords: a pattern, negation or composition could reject "unavailable"
    // while const/enum/type still look right. The instance "unavailable" must satisfy the schema.
    const allowedKeywords = ['type', 'const', 'enum', 'description', 'title']
    const extra = Object.keys(schema).filter(key => !allowedKeywords.includes(key))
    assert.deepEqual(extra, [], label + ' has no further validation keywords')
  }
  const checkFullOrRedacted = (body, label) => {
    // The response schema itself is a bare $ref (annotations aside): a sibling validation keyword
    // such as not or minProperties would reject valid responses and is lost when the $ref is resolved.
    assert.equal(body.$ref, '#/components/schemas/EvidenceReference', label + ' response is a $ref to EvidenceReference')
    assert.deepEqual(Object.keys(body).filter(key => !['$ref', 'description', 'title', 'example'].includes(key)),
      [], label + ' response has no validation keyword beside $ref')
    // Each oneOf branch is a bare $ref (annotations aside): a sibling keyword such as not would be
    // applied by a validator but is lost once the reference is resolved below.
    for (const branch of resolveLegacy(body).oneOf ?? []) {
      assert(branch.$ref, label + ' oneOf branch is a $ref')
      assert.deepEqual(Object.keys(branch).filter(key => !['$ref', 'description', 'title', 'example'].includes(key)),
        [], label + ' oneOf branch has no validation keyword beside $ref')
    }
    const variants = (resolveLegacy(body).oneOf ?? []).map(resolveLegacy)
    assert.equal(variants.length, 2, label + ' has two variants')
    assert(variants[0].required.includes('fileId') && variants[0].required.includes('sha256'), label + ' full variant')
    // The full branch is the very EvidenceLinked schema checked above (not a look-alike object),
    // and the redacted branch is EvidenceRedacted.
    const branchRefs = (resolveLegacy(body).oneOf ?? []).map(branch => branch.$ref)
    assert.deepEqual(branchRefs, ['#/components/schemas/EvidenceLinked', '#/components/schemas/EvidenceRedacted'],
      label + ' branches resolve to EvidenceLinked and EvidenceRedacted')
    assert.strictEqual(variants[0], legacyLinked, label + ' full branch is the checked EvidenceLinked schema')
    assert.deepEqual([...variants[1].required].sort(),
      ['contractVersion', 'evidenceId', 'spaceId', 'state', 'status'], label + ' redacted variant')
    // The redacted branch of every operation: exact field set, closed, unavailable only.
    const redacted = variants[1]
    assert.equal(redacted.type, 'object', label + ' redacted branch is an object schema')
    assert.deepEqual(Object.keys(redacted.properties).sort(),
      ['contractVersion', 'evidenceId', 'spaceId', 'state', 'status'], label + ' redacted exact field set')
    assert.equal(redacted.additionalProperties, false, label + ' redacted branch is closed')
    // Instance-level check with a small validator that knows only the keywords used here (any other
    // keyword, for example minProperties, fails closed): a real five-field redacted body must be
    // accepted by exactly the redacted branch in both states, and an extra field must be rejected.
    // Separate allowlists: an object-level const or enum is not evaluated by the object branch, so
    // it must fail closed there instead of being tolerated because scalars may carry it.
    const annotations = ['description', 'title', 'example']
    const objectKeywords = ['type', 'properties', 'required', 'additionalProperties', ...annotations]
    const scalarKeywords = ['type', 'const', 'enum', 'format', 'minimum', 'maximum', 'minLength', 'maxLength', ...annotations]
    const accepts = (schema, value, path) => {
      const allowed = schema.type === 'object' ? objectKeywords : scalarKeywords
      const unknown = Object.keys(schema).filter(key => !allowed.includes(key))
      assert.deepEqual(unknown, [], label + ' ' + path + ' uses only checkable keywords')
      const schemaType = schema.type
      if (schemaType === 'object') {
        if (value === null || typeof value !== 'object' || Array.isArray(value)) return false
        for (const name of schema.required ?? []) if (!(name in value)) return false
        for (const [name, member] of Object.entries(value)) {
          if (schema.properties?.[name] !== undefined) {
            if (!accepts(schema.properties[name], member, path + '.' + name)) return false
          } else if (schema.additionalProperties === false) return false
        }
        return true
      }
      assert(schemaType === 'integer' || schemaType === 'string',
        label + ' ' + path + ' declares an unsupported type ' + String(schemaType))
      if (schemaType === 'integer' && !Number.isInteger(value)) return false
      if (schemaType === 'string' && typeof value !== 'string') return false
      if (schema.const !== undefined && value !== schema.const) return false
      if (schema.enum !== undefined && !schema.enum.includes(value)) return false
      if (schema.minimum !== undefined && value < schema.minimum) return false
      if (schema.maximum !== undefined && value > schema.maximum) return false
      if (typeof value === 'string' && ((schema.minLength !== undefined && value.length < schema.minLength)
        || (schema.maxLength !== undefined && value.length > schema.maxLength))) return false
      return true
    }
    // The enclosing wrapper must be a bare oneOf (annotations aside): a sibling validation keyword
    // such as minProperties, required or not would reject a valid body while the branches look right.
    const wrapper = resolveLegacy(body)
    assert.deepEqual(Object.keys(wrapper).filter(key => !['oneOf', 'description', 'title', 'example'].includes(key)),
      [], label + ' wrapper has no validation keyword beside oneOf')
    for (const state of ['active', 'revoked']) {
      const instance = { contractVersion: 1, spaceId: 1, evidenceId: 'ev-synthetic', state, status: 'unavailable' }
      assert.equal(accepts(variants[1], instance, 'redacted'), true, label + ' accepts a redacted ' + state + ' body')
      assert.equal(variants[0].required.every(name => name in instance), false,
        label + ' full branch rejects the redacted body (its file fields are required)')
      // Whole-schema evaluation: exactly one oneOf branch accepts the redacted body.
      assert.equal([variants[0].required.every(name => name in instance), accepts(variants[1], instance, 'redacted')]
        .filter(Boolean).length, 1, label + ' exactly one branch accepts the redacted ' + state + ' body')
      assert.equal(accepts(variants[1], { ...instance, fileId: 1 }, 'redacted'), false,
        label + ' rejects a redacted body with an extra field')
    }
    assert(!('fileId' in redacted.properties) && !('sha256' in redacted.properties), label + ' redacted has no file fields')
    assertOnlyUnavailable(redacted.properties.status, label + ' redacted status')
    // An active reference whose file the caller cannot read is redacted too: the branch must
    // accept both active and revoked, and must not declare a state that excludes either.
    const redactedState = redacted.properties.state
    if (redactedState.const !== undefined) {
      assert.fail(label + ' redacted state must not be a single const')
    }
    assert.deepEqual([...(redactedState.enum ?? [])].sort(), ['active', 'revoked'], label + ' redacted state accepts active and revoked')
    if (redactedState.type !== undefined) assert.equal(redactedState.type, 'string', label + ' redacted state type')
    // No further validation keyword (for example pattern "^revoked$") may reject either value.
    assert.deepEqual(Object.keys(redactedState).filter(key => !['type', 'enum', 'description', 'title'].includes(key)),
      [], label + ' redacted state has no further validation keywords')
    return variants
  }
  checkFullOrRedacted(legacyReadBody, 'legacy read 200')
  const legacyLinkVariants = checkFullOrRedacted(legacyLinkBody, 'legacy link 201')
  const [legacyFull, legacyRedacted] = legacyLinkVariants
  assert(!('fileId' in legacyRedacted.properties) && !('sha256' in legacyRedacted.properties))
  // The redacted branch carries exactly the unavailable status (a committed link is never "available" here).
  const redactedStatus = legacyRedacted.properties.status
  assertOnlyUnavailable(redactedStatus, 'legacy redacted status permits exactly unavailable')
  // Pin the exact public field set: an extra optional declared property must fail here.
  const publicFields = ['contractVersion', 'evidenceId', 'spaceId', 'state', 'status']
  assert.deepEqual(Object.keys(legacyRedacted.properties).sort(), publicFields, 'legacy redacted exact field set')
  assert.deepEqual(Object.keys(legacyRevoked.properties).sort(), publicFields, 'legacy revoked exact field set')
  // The native variants only list the redacted fields and stay open; the closed legacy schemas
  // are the instance-level guard that no file-derived field can ride along.
  assert.equal(legacyRedacted.type, 'object', 'legacy redacted schema is an object schema')
  assert.equal(legacyRevoked.type, 'object', 'legacy revoked schema is an object schema')
  assert.equal(legacyRedacted.additionalProperties, false, 'legacy redacted schema is closed')
  assert.equal(legacyRevoked.additionalProperties, false, 'legacy revoked schema is closed')
  const legacyDownload409 = legacyDownload.responses['409'].content['application/json'].schema
  assert.equal(legacyDownload409.type, 'object', 'legacy download 409 is an object schema')
  assert.deepEqual(legacyDownload409.required, ['error'])
  assert.deepEqual(legacyDownload409.properties.error.enum, ['evidence_unavailable'], 'legacy download 409 code')
  assert.equal(legacyDownload409.additionalProperties, false, 'legacy download 409 is closed')
  // The legacy header parameter is documented as conditional on the authentication flow: the
  // server accepts OCS-APIRequest or a valid requesttoken, so a schema must not require it.
  for (const [route, verb] of [['', 'post'], ['/{evidenceId}', 'get'], ['/{evidenceId}/revoke', 'post']]) {
    const header = legacy.paths['/librefinance/api/evidence/v1/spaces/{spaceId}/evidence' + route][verb]
      .parameters.find(p => p.name === 'OCS-APIRequest')
    assert.equal(header.required, false, route + ': OCS-APIRequest is not unconditionally required')
    assert(/requesttoken/.test(header.description) && /app-password/.test(header.description), route)
  }
  for (const verb of ['read', 'download']) {
    assert(legacy.paths['/librefinance/api/evidence/v1/spaces/{spaceId}/evidence/{evidenceId}' + (verb === 'read' ? '' : '/download')]
      .get.description.includes('sending only one returns 422 invalid_evidence_reference'), verb)
  }
  console.log('Strict native OpenAPI group: 93 workspace, environment, catalogue, SaaS, governance, logo, evidence and search operations verified')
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
