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
  'Contact', 'ContactLogo', 'CustomField', 'DashboardLayout', 'Environment', 'Governance', 'Item', 'ListPreferences',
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

// Invoice charges by Pix or boleto are checked in their own group below.
const chargePath = path => /\/(invoices\/\{invoiceId\}\/charges|charges\/\{chargeId\}\/(refresh|cancel))$/.test(path)
// Customer PDF of sales invoices and the defaults printed on it (#606).
const customerPdfPath = path => /\/(invoices\/\{invoiceId\}\/(pdf(s|-preview)(\/.*)?|mails|mail-preview|reminder-hold)|contacts\/\{contactId\}\/(reminders|statement(\/pdf|\/mails)?)|document-settings|document-language|mail-settings(\/reminders)?)$/.test(path)
const invoicingPath = path => !chargePath(path) && !customerPdfPath(path) && /\/(invoices|invoice-duplicate-candidates|invoice-origin-identities|obligations|tax-rules)(\/|$)/.test(path)
// Recurrence lifecycle routes (#176) live beside, not inside, the original invoicing path filter.
const recurrenceLifecyclePath = path => /\/recurrence-templates(\/|$)/.test(path)
// Approved recurring invoice and bill templates (#418), also kept outside the original filter.
const recurringInvoicePath = path => /\/invoice-recurring-templates(\/|$)/.test(path)
// Payment receipt numbers: workspace format and per-journal numbers, served by the payment workflow.
const receiptNumberPath = path => /\/(receipt-numbers\/settings|journals\/\{journalId\}\/receipt-number)$/.test(path)
// File layouts: where a workspace writes receipts, supplier documents and NFS-e files (templates, root folders).
const fileLayoutPath = path => /\/file-layouts(\/\{kind\}(\/preview)?)?$/.test(path) || /\/spaces\/\{spaceId\}\/files\/\{kind\}$/.test(path)
const methods = ['get', 'post', 'put', 'patch', 'delete', 'head', 'options', 'trace']
// The dispatcher answers some malformed requests with a 400 that has no body.
// Accept only no content at all, or the sentinel the locked extractor emits for
// JSONResponse<400, list<empty>, array{}>: a bare array schema.
const assertBodiless400 = (response, label) => {
  assert(response, label + ': 400 is declared')
  const content = response.content
  if (content === undefined) return
  const mediaTypes = Object.keys(content)
  assert.deepEqual(mediaTypes, ['application/json'], label + ': 400 is bodiless')
  // The locked extractor emits the empty schema {} for list<empty>/array{}.
  assert.deepEqual(content['application/json'], { schema: {} }, label + ': 400 is bodiless')
}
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
    if (version === '3.0.3') {
      for (const name of ['openapi.json', 'openapi-administration.json', 'openapi-full.json']) {
        assert(readFileSync(join(directory, name)).equals(readFileSync(name)),
          name + ': generated specification is stale; run composer openapi')
      }
    }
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
const native30 = await generateNative('3.0.3')
console.log('Strict native full application: ' + expectedKeys.length + ' operations (OpenAPI 3.0.3)')
{
  const native = native30.standard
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
    // Assert the actual native header and authentication conventions.
    const header = op.parameters.filter(p => p.in === 'header')
    assert.deepEqual(header.map(p => [p.name, p.required, p.schema.type]),
      [['OCS-APIRequest', true, 'boolean']], key)
    assert.deepEqual(op.security, [{ bearer_auth: [] }, { basic_auth: [] }], key)
    const contract = parameters => parameters.filter(p => p.in !== 'header')
      .map(p => [p.in + ':' + p.name, p.schema.type, Boolean(p.required)])
      .sort((a, b) => a[0].localeCompare(b[0]))
    const parameters = {
      index: [['path:spaceId', 'integer', true], ['query:afterId', 'integer', false],
        ['query:sourceCurrency', 'string', false], ['query:targetCurrency', 'string', false],
        ['query:asOf', 'string', false], ['query:sourceType', 'string', false]],
      record: [['path:spaceId', 'integer', true]],
      preview: [['path:spaceId', 'integer', true], ['path:rateId', 'integer', true],
        ['query:sourceMinor', 'string', false], ['query:sourceCurrency', 'string', false],
        ['query:targetCurrency', 'string', false], ['query:asOf', 'string', false],
        ['query:sourceType', 'string', false]],
    }
    const expected = parameters[action].sort((a, b) => a[0].localeCompare(b[0]))
    assert.deepEqual(contract(op.parameters), expected, key)
    assert.deepEqual(Object.keys(op.responses).sort(), ['200', '401', '403', '404', '409', '422'], key)
    const schema = op.responses['200'].content['application/json'].schema
    assert.equal(schema.type, 'object', key)
    for (const field of responseFields[action]) {
      assert(schema.required.includes(field) && schema.properties[field], key + ': ' + field)
    }
    if (action === 'record') {
      const body = op.requestBody.content['application/json'].schema
      const fields = ['sourceCurrency', 'targetCurrency', 'rate', 'effectiveOn', 'sourceType', 'sourceRef']
      assert.deepEqual([...body.required].sort(), fields.sort(), key)
      assert.deepEqual(Object.fromEntries(Object.entries(body.properties).map(([name, p]) => [name, p.type])),
        Object.fromEntries(fields.map(name => [name, 'string'])), key)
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
  const native = native30.standard
  const prefixes = ['banking', 'import', 'inventory', 'report', 'savedreport']
    .map(name => 'librefinance.' + name + '.')
  const allRoutes = JSON.parse(readFileSync('tests/ci/routes-expected.json', 'utf8'))
    .librefinance.filter(route => prefixes.some(prefix => route.route.startsWith(prefix)))
  // The derived OFX export is a file download, verified separately below.
  const exportRoute = allRoutes.find(route => route.route === 'librefinance.banking.exportofx')
  const routes = allRoutes.filter(route => route !== exportRoute)
  const methods = ['get', 'post', 'put', 'patch', 'delete']
  const bankKeys = new Set(routes.map(route => route.request + ' ' + route.path))
  const operations = new Map(Object.entries(native.paths).flatMap(([path, item]) =>
    methods.filter(method => item[method]).map(method =>
      [method.toUpperCase() + ' ' + path.replace(/^\/index\.php/, ''), item[method]]))
    .filter(([key]) => bankKeys.has(key)))
  const keyOf = route => route.request + ' ' + route.path
  assert.equal(routes.length, 71) // includes projected cash flow, the current bank balance of a connection, imported member capital positions (cota parte), statement closings of a bank account, opening balances of imported source accounts (cash basis), native transfer, staged effects and neutral attachment plan and link (#443), currency inventory and staged capture currency inventory (#436), cutover reconciliation (#416), bank match release (#419), audit of inconsistencies (#404), financial summary, drill-down and export (#402), neutral financial effects plan and apply (#401), member capital and reserve summary, drill-down and export (#403), migration control totals (#371), bank connections (#332), auto-sync opt-in (#372), sync status and trigger (#361), import-sources list and preview (#331), historical relationships (#360), source bindings (#368), ledger controls (#377) and neutral-bundle import review, plan and apply (#369)
  assert.deepEqual([...operations.keys()].sort(), routes.map(keyOf).sort())
  {
    const key = exportRoute.request + ' ' + exportRoute.path
    const op = Object.entries(native.paths).flatMap(([path, item]) => item.get
      ? [[path.replace(/^\/index\.php/, ''), item.get]] : [])
      .find(([path]) => 'GET ' + path === key)?.[1]
    assert(op, 'derived OFX export operation is documented')
    assert.deepEqual(op.parameters.filter(p => p.in !== 'header').map(p => [p.name, Boolean(p.required)]).sort(),
      [['bankAccountId', false], ['correctionSourceId', false], ['from', false], ['requireVerified', false],
        ['spaceId', true], ['through', false]])
    assert(op.responses['200'].content['application/x-ofx'], 'OFX download media type')
    for (const status of ['403', '404', '422']) {
      assert(op.responses[status].content?.['application/json']?.schema, 'export ' + status)
    }
  }

  const base = '/apps/librefinance/api/spaces/{spaceId}/'
  // Declared contract per route: [success status, other statuses, required
  // response fields, parameters [name, required], body properties [name, required]].
  // Mirrors the PHP signatures and the existing controller error maps.
  const contracts = {
    'librefinance.banking.providers': ['200', ['401', '403', '404', '422'], ['providers', 'automaticSyncEnabled'],
      [['spaceId', true]], null],
    // Bank connection lifecycle (#332): secret references only, optimistic versions.
    'librefinance.banking.connections': ['200', ['401', '403', '404', '422'], ['connections', 'nextAfterId'],
      [['spaceId', true], ['afterId', false]], null],
    'librefinance.banking.bankbalance': ['200', ['401', '403', '404', '409', '422', '429', '503'],
      ['bankAccountId', 'currency', 'balanceMinor', 'blockedMinor', 'limitMinor', 'asOf', 'date', 'pixNotInStatementMinor'],
      [['spaceId', true], ['connectionId', true]], null],
    'librefinance.banking.connection': ['200', ['401', '403', '404', '422'], ['connection', 'events', 'nextEventAfterId'],
      [['spaceId', true], ['connectionId', true], ['afterEventId', false]], null],
    'librefinance.banking.createconnection': ['201', ['401', '403', '404', '409', '422'],
      ['id', 'spaceId', 'bankAccountId', 'providerId', 'appId', 'currency', 'credentialReference',
        'providerAccountBound', 'providerAccountMask', 'status', 'autoSync', 'version',
        'createdBy', 'updatedBy', 'createdAt', 'updatedAt'],
      [['spaceId', true]], [['bankAccountId', true], ['providerId', true], ['currency', true], ['credentialReference', true],
        ['providerAccountRef', false]]],
    'librefinance.banking.pauseconnection': ['200', ['401', '403', '404', '409', '422'], ['id', 'status', 'version'],
      [['spaceId', true], ['connectionId', true]], [['expectedVersion', true]]],
    'librefinance.banking.resumeconnection': ['200', ['401', '403', '404', '409', '422'], ['id', 'status', 'version'],
      [['spaceId', true], ['connectionId', true]], [['expectedVersion', true]]],
    'librefinance.banking.revokeconnection': ['200', ['401', '403', '404', '409', '422'], ['id', 'status', 'version'],
      [['spaceId', true], ['connectionId', true]], [['expectedVersion', true]]],
    // Scheduled catch-up opt-in (#372): version guarded, never changes the lifecycle status.
    'librefinance.banking.setconnectionautosync': ['200', ['401', '403', '404', '409', '422'],
      ['id', 'status', 'autoSync', 'version'],
      [['spaceId', true], ['connectionId', true]], [['enabled', true], ['expectedVersion', true]]],
    // Bounded synchronization (#361): safe status and an explicit read-only trigger.
    'librefinance.banking.syncstatus': ['200', ['401', '403', '404', '422'],
      ['connectionId', 'windowStart', 'windowEnd', 'revision', 'fence', 'leased', 'leaseExpiresAt', 'lastStatus',
        'lastFailureCode', 'lastAttemptAt', 'lastSuccessAt', 'stagedCount'],
      [['spaceId', true], ['connectionId', true]], null],
    'librefinance.banking.runsync': ['200', ['401', '403', '404', '409', '422', '429', '503'],
      ['status', 'windowStart', 'windowEnd', 'entries', 'created', 'skipped', 'hasMore'],
      [['spaceId', true], ['connectionId', true]], null],
    'librefinance.banking.index': ['200', ['401', '403', '404', '422'], ['transactions', 'sources', 'nextAfterId'],
      [['spaceId', true], ['bankAccountId', false], ['status', false], ['afterId', false], ['from', false], ['through', false],
        ['search', false], ['direction', false], ['amountMin', false], ['amountMax', false], ['exclude', false]], null],
    'librefinance.banking.transfers': ['200', ['401', '403', '404', '422'], ['transfers', 'nextAfterId', 'allTransfersReconciled'],
      [['spaceId', true], ['afterId', false]], null],
    'librefinance.banking.recordtransfer': ['201', ['401', '403', '404', '409', '422'],
      ['id', 'fromAccountId', 'toAccountId', 'bookingDate', 'amountMinor', 'currency', 'description', 'status',
        'ledgerEntriesPosted', 'statementLegsCreated', 'origin', 'journalId'],
      [['spaceId', true]], [['fromAccountId', false], ['toAccountId', false], ['bookingDate', false],
        ['amountMinor', false], ['description', false], ['idempotencyKey', false], ['confirmed', false]]],
    'librefinance.banking.previewimport': ['200', ['401', '403', '404', '422'],
      ['contractVersion', 'counts', 'rows', 'fileError', 'ready', 'previewHash', 'postingCreated'],
      [['spaceId', true]], [['bankAccountId', true], ['csv', false], ['format', false], ['ofx', false]]],
    'librefinance.banking.import': ['201', ['401', '403', '404', '409', '422'], ['imported', 'skipped', 'currency'],
      [['spaceId', true]], [['bankAccountId', true], ['csv', false], ['format', false], ['ofx', false], ['previewHash', false],
        ['sourceFileId', false], ['supersedesSourceId', false]]],
    'librefinance.banking.match': ['200', ['401', '403', '404', '409', '422'], ['id', 'status', 'journalId'],
      [['spaceId', true], ['transactionId', true]], [['journalId', true]]],
    'librefinance.banking.releasematch': ['200', ['401', '403', '404', '409', '422'],
      ['id', 'status', 'releasedJournalId', 'claimId'],
      [['spaceId', true], ['transactionId', true]], [['reason', false], ['expectedJournalId', false]]],
    // Imported statement closings: read-only history with the ledger balance at each period end.
    'librefinance.banking.statementclosings': ['200', ['401', '403', '404', '422'],
      ['accountId', 'currency', 'currencyPrecision', 'closings', 'truncated'],
      [['spaceId', true], ['accountId', true]], null],
    'librefinance.banking.statementbalance': ['200', ['401', '403', '404', '422'],
      ['accountId', 'cutoff', 'status', 'statementBalanceMinor', 'ledgerBalanceMinor', 'unresolvedDifferenceMinor',
        'pending', 'certified', 'readOnly'],
      [['spaceId', true]], [['bankAccountId', true], ['cutoff', true], ['ofx', false], ['statementBalanceMinor', false],
        ['statementDate', false], ['periodFrom', false], ['periodThrough', false]]],
    'librefinance.report.profitloss': ['200', ['403', '404', '422'], ['from', 'through', 'revenueMinor', 'expenseMinor', 'resultMinor'],
      [['spaceId', true], ['from', true], ['through', true]], null],
    'librefinance.report.trialbalance': ['200', ['403', '404', '422'], ['through', 'accounts', 'nextAfterId'],
      [['spaceId', true], ['through', true], ['afterId', false], ['accountClass', false]], null],
    'librefinance.report.cashflow': ['200', ['403', '404', '422'],
      ['openingMinor', 'months', 'netMinor', 'closingMinor', 'basis', 'isForecast'],
      [['spaceId', true], ['from', true], ['through', true], ['bankAccountId', false]], null],
    'librefinance.report.projectedcashflow': ['200', ['403', '404', '422'],
      ['asOf', 'through', 'openingMinor', 'overdue', 'months', 'inflowMinor', 'outflowMinor', 'closingMinor',
        'items', 'includeDrafts', 'draftsAvailable', 'includeScheduled', 'scheduledDocumentsAvailable', 'basis', 'isForecast'],
      [['spaceId', true], ['asOf', false], ['months', false], ['includeDrafts', false], ['includeScheduled', false]], null],
    'librefinance.report.generalledger': ['200', ['403', '404', '409', '422', '429'],
      ['snapshot', 'openingMinor', 'closingMinor', 'rows', 'nextCursor'],
      [['spaceId', true], ['accountId', true], ['from', true], ['through', true], ['snapshot', false], ['afterDate', false], ['afterId', false]], null],
    'librefinance.report.generalledgerexport': ['200', ['403', '404', '409', '422', '429'],
      ['snapshot', 'openingMinor', 'closingMinor', 'rows', 'nextCursor'],
      [['spaceId', true], ['accountId', true], ['from', true], ['through', true], ['snapshot', true], ['afterDate', false], ['afterId', false]], null],
    'librefinance.report.generalledgerjournal': ['200', ['403', '404', '422'], ['id', 'date', 'memo', 'reversedJournalId', 'postings'],
      [['spaceId', true], ['journalId', true]], null],
    'librefinance.report.ledgercontrols': ['200', ['403', '404', '409', '422', '429'],
      ['cutoff', 'fingerprint', 'destination', 'unavailable', 'accounts', 'nextContinuation'],
      [['spaceId', true], ['effectiveOn', true], ['cutoff', false], ['continuation', false]], null],
    'librefinance.report.auditinconsistencies': ['200', ['400', '403', '404', '409', '422', '429'],
      ['basis', 'currency', 'currencyPrecision', 'checks', 'summary', 'findingsTruncated', 'findings', 'ledger', 'fingerprint'],
      [['spaceId', true], ['snapshot', false]], null],
    'librefinance.report.ageing': ['200', ['403', '404', '422', '429'],
      ['asOf', 'direction', 'partyId', 'currencyFilter', 'basis', 'bucketBoundaries', 'currencies'],
      [['spaceId', true], ['asOf', true], ['direction', true], ['partyId', false], ['currency', false]], null],
    'librefinance.report.ageingdetail': ['200', ['403', '404', '422', '429'],
      ['asOf', 'direction', 'partyId', 'currencyFilter', 'items', 'nextAfterId'],
      [['spaceId', true], ['asOf', true], ['direction', true], ['partyId', false], ['currency', false],
        ['afterId', false], ['limit', false], ['openOnly', false]], null],
    'librefinance.report.ageingexport': ['200', ['403', '404', '422', '429'],
      ['asOf', 'direction', 'partyId', 'currencyFilter', 'items', 'nextAfterId'],
      [['spaceId', true], ['asOf', true], ['direction', true], ['partyId', false], ['currency', false],
        ['afterId', false], ['limit', false]], null],
    'librefinance.report.financialsummary': ['200', ['403', '404', '409', '422', '429'],
      ['report', 'source', 'basis', 'from', 'through', 'equivalence', 'limited', 'limitations', 'currencies',
        'breakdown', 'snapshot'],
      [['spaceId', true], ['report', true], ['from', true], ['through', true], ['basis', false], ['source', false],
        ['categoryId', false], ['currency', false], ['partyId', false]], null],
    'librefinance.report.financialsummarydetail': ['200', ['403', '404', '409', '422', '429'],
      ['report', 'source', 'snapshot', 'limited', 'limitations', 'rows', 'nextAfterId'],
      [['spaceId', true], ['report', true], ['from', true], ['through', true], ['basis', false], ['source', false],
        ['categoryId', false], ['currency', false], ['partyId', false], ['snapshot', false], ['afterId', false],
        ['limit', false]], null],
    'librefinance.report.financialsummaryexport': ['200', ['403', '404', '409', '422', '429'],
      ['report', 'source', 'snapshot', 'limited', 'limitations', 'rows', 'nextAfterId'],
      [['spaceId', true], ['report', true], ['from', true], ['through', true], ['snapshot', true], ['basis', false],
        ['source', false], ['categoryId', false], ['currency', false], ['partyId', false], ['afterId', false],
        ['limit', false]], null],
    'librefinance.report.migrationcontroltotals': ['200', ['403', '404', '422', '429'],
      ['cutoff', 'scopes', 'diagnostics', 'diagnosticsTruncated'],
      [['spaceId', true], ['cutoff', true], ['includeBankClosing', false]], null],
    'librefinance.report.cutoverreconciliation': ['200', ['403', '404', '409', '422', '429'],
      ['cutoff', 'sourceWorkspaceId', 'destinationWorkspaceId', 'currency', 'scale', 'status', 'controls',
        'diagnostics', 'limitations'],
      [['spaceId', true]], [['sourceWorkspaceId', false], ['currency', false], ['scale', false], ['cutoff', false],
        ['sourceControls', false]]],
    // Imported member capital positions (cota parte): exact string amounts and workspace totals.
    'librefinance.report.membercapitalpositions': ['200', ['403', '404', '422'],
      ['currency', 'currencyPrecision', 'positions', 'hasMore', 'nextCursor', 'totals'],
      [['spaceId', true], ['afterId', false], ['limit', false]], null],
    'librefinance.report.memberequity': ['200', ['403', '404', '409', '422', '429'],
      ['basis', 'year', 'contactId', 'currency', 'currencyPrecision', 'members', 'months', 'capitalMinor', 'reserveMinor',
        'supersededAnnualCount', 'overlapDifferenceMinor', 'unresolvedCount', 'unresolved', 'unavailable'],
      [['spaceId', true], ['year', true], ['contactId', false]], null],
    'librefinance.report.memberequitypostings': ['200', ['403', '404', '409', '422', '429'],
      ['basis', 'year', 'currency', 'currencyPrecision', 'snapshot', 'items', 'nextAfterId'],
      [['spaceId', true], ['year', true], ['contactId', false], ['month', false], ['classification', false],
        ['afterId', false], ['limit', false], ['snapshot', false]], null],
    'librefinance.report.memberequityexport': ['200', ['403', '404', '409', '422', '429'],
      ['basis', 'year', 'currency', 'currencyPrecision', 'snapshot', 'items', 'nextAfterId'],
      [['spaceId', true], ['year', true], ['contactId', false], ['month', false], ['classification', false],
        ['afterId', false], ['limit', false], ['snapshot', false]], null],
    'librefinance.report.memberequityattribute': ['200', ['403', '404', '409', '422'],
      ['postingId', 'contactId', 'year', 'month', 'classification', 'origin', 'evidenceId'],
      [['spaceId', true]], [['postingId', true], ['contactId', true], ['year', true], ['month', true],
        ['classification', true], ['origin', true], ['evidenceId', true]]],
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
      ['sourceSystem', 'sourceCompanyId', 'kinds', 'unsupportedSourceFields', 'sourceInventoryVerified', 'completeSourceMigration', 'note'],
      [['spaceId', true], ['sourceCompanyId', true], ['sourceSystem', false]], null],
    'librefinance.import.accounts': ['200', ['401', '403', '404', '422'],
      ['accounts', 'nextAfterId', 'sourceInventoryVerified', 'balanceReconciled'],
      [['spaceId', true], ['sourceCompanyId', true], ['sourceSystem', false], ['afterId', false]], null],
    'librefinance.import.openingbalances': ['200', ['401', '403', '404', '409', '422'],
      ['posted', 'replayed', 'zero', 'unresolved'],
      [['spaceId', true]], [['sourceCompanyId', true], ['equityAccountId', true], ['confirmed', false],
        ['sourceSystem', false]]],
    'librefinance.import.preview': ['200', ['401', '403', '404', '422'],
      ['source', 'previewHash', 'total', 'counts', 'records', 'issues', 'ready'],
      [['spaceId', true]], [['exportJson', true]]],
    'librefinance.import.plan': ['200', ['401', '403', '404', '409', '422'],
      ['format', 'source', 'destination', 'cutoff', 'sourceHash', 'mappingRevision', 'planHash', 'total',
        'counts', 'records', 'unavailableResources', 'ready', 'writes', 'applyHandoff'],
      [['spaceId', true]], [['exportJson', true], ['cutoff', false], ['destinationCompanyId', false],
        ['sourceHash', false], ['mappingRevision', false]]],
    'librefinance.import.apply': ['200', ['401', '403', '404', '409', '422'],
      ['created', 'skipped', 'total', 'sourceSystem', 'previewHash', 'complete'],
      [['spaceId', true]], [['exportJson', true], ['previewHash', true], ['confirmed', false],
        ['planHash', false], ['destinationCompanyId', false], ['cutoff', false],
        ['limit', false], ['offset', false]]],
    'librefinance.import.report': ['200', ['401', '403', '404', '422'],
      ['format', 'source', 'kinds', 'items', 'nextAfterId', 'unresolvedResources',
        'sourceInventoryVerified', 'journalsCreated', 'readOnly'],
      [['spaceId', true], ['sourceCompanyId', true], ['sourceSystem', false], ['afterId', false]], null],
    'librefinance.import.sources': ['200', ['401', '403', '404'],
      ['contractVersion', 'supportedContractVersions', 'providers'],
      [['spaceId', true]], null],
    'librefinance.import.sourcepreview': ['200', ['401', '403', '404', '409', '422'],
      ['format', 'providerId', 'sourceSystem', 'sourceVersion', 'cutoff', 'scope', 'sourceAttested',
        'complete', 'readOnly', 'limits', 'inventory'],
      [['spaceId', true], ['sourceId', true]],
      [['format', true], ['bundleJson', true], ['pageSize', false], ['maxPages', false]]],
    // Historical relationship preview (#360): read-only, bounded, deterministic.
    'librefinance.import.historicalrelationships': ['200', ['401', '403', '404', '422'],
      ['format', 'source', 'snapshotId', 'cutoff', 'bundleStatus', 'complete', 'planHash', 'collections', 'counts',
        'controlTotals', 'controlTotalCheck', 'evidenceSummary', 'items', 'total', 'offset', 'nextOffset',
        'readOnly', 'postingCreated', 'paymentCreated', 'reconciliationCreated', 'sourceActivated'],
      [['spaceId', true]], [['bundleJson', true], ['limit', false], ['offset', false]]],
    // Source-instance binding (#368): explicit confirmation, writes only the binding.
    'librefinance.import.confirmsourcebinding': ['200', ['401', '403', '404', '409', '422'],
      ['spaceId', 'system', 'sourceCompanyId', 'instanceId', 'evidenceDigest', 'revision', 'confirmedBy',
        'confirmedAt', 'status', 'created', 'journalCreated', 'paymentCreated', 'reconciliationCreated',
        'settlementCreated', 'recordsRewritten'],
      [['spaceId', true]], [['bundleJson', true], ['sourceCompanyId', true], ['evidenceDigest', true],
        ['expectedRevision', false]]],
    // Neutral-bundle import (#369): review, per-batch plan and per-batch confirmed apply.
    'librefinance.import.neutralreview': ['200', ['401', '403', '404', '409', '422'],
      ['format', 'source', 'destination', 'manifestSha256', 'bundleStatus', 'mappingHash', 'coverage',
        'records', 'controls', 'diagnosticTotal', 'diagnosticsTruncated', 'diagnostics', 'batches', 'writes'],
      [['spaceId', true]], [['bundleJson', true], ['sourceWorkspaceId', true], ['diagnosticOffset', false]]],
    // Read-only currency and monetary scale inventory (#436).
    'librefinance.import.currencyinventory': ['200', ['401', '403', '404', '409', '422'],
      ['format', 'source', 'destination', 'manifestSha256', 'mappingHash', 'registryVersion', 'coverage',
        'evidenceComplete', 'unavailableResources', 'totals', 'classes', 'counts', 'total', 'returned', 'offset', 'nextOffset', 'truncated', 'rows',
        'inventoryHash', 'writes'],
      [['spaceId', true]], [['bundleJson', true], ['sourceWorkspaceId', true], ['offset', false]]],
    // Staged capture currency inventory (#436): one bounded, read-only page, never an aggregate.
    'librefinance.import.stagedcurrencyinventory': ['200', ['401', '403', '404', '409', '422'],
      ['format', 'scope', 'authority', 'capture', 'registryVersion', 'resource', 'resourceCount', 'resourceCounts',
        'unavailableResources', 'after', 'returned', 'firstOrdinal', 'lastOrdinal', 'nextAfter', 'resourceExhausted',
        'aggregateComplete', 'totals', 'classes', 'counts', 'rows', 'inventoryHash', 'sourceAttested',
        'applyAuthorized', 'writes'],
      [['spaceId', true], ['captureId', true], ['resource', true], ['after', false], ['chain', false],
        ['retained', false]], null],
    'librefinance.import.neutralplan': ['200', ['401', '403', '404', '409', '422'],
      ['batchIndex', 'batchCount', 'batchSha256', 'mappingHash', 'binding', 'plan'],
      [['spaceId', true]], [['bundleJson', true], ['sourceWorkspaceId', true], ['batchIndex', true],
        ['mappingHash', false], ['cutoff', false]]],
    'librefinance.import.neutralapply': ['200', ['401', '403', '404', '409', '422'],
      ['created', 'skipped', 'replayed', 'total', 'sourceSystem', 'previewHash', 'complete', 'planHash',
        'offset', 'items'],
      [['spaceId', true]], [['bundleJson', true], ['sourceWorkspaceId', true], ['batchIndex', true],
        ['mappingHash', true], ['planHash', true], ['confirmed', false],
        ['cutoff', false], ['limit', false], ['offset', false]]],
    // Neutral financial effects (#401): read-only plan and confirmed, effects-hash-bound apply.
    'librefinance.import.effectsplan': ['200', ['401', '403', '404', '409', '422'],
      ['format', 'mappingHash', 'effectsHash', 'effects', 'writes'],
      [['spaceId', true]], [['bundleJson', true], ['sourceWorkspaceId', true], ['mappingHash', false]]],
    'librefinance.import.effectsapply': ['200', ['401', '403', '404', '409', '422'],
      ['format', 'mappingHash', 'effectsHash', 'result', 'unresolved'],
      [['spaceId', true]], [['bundleJson', true], ['sourceWorkspaceId', true], ['mappingHash', true],
        ['effectsHash', true], ['confirmed', false]]],
    // Neutral attachments (#443): read-only live-hash preview and digest-bound confirmed linking.
    'librefinance.import.attachmentsplan': ['200', ['401', '403', '404', '409', '422'],
      ['format', 'digest', 'workspaceRevision', 'summary', 'entries', 'writes'],
      [['spaceId', true]], [['bundleJson', true], ['sourceWorkspaceId', true], ['mappings', false]]],
    'librefinance.import.attachmentslink': ['200', ['401', '403', '404', '409', '422'],
      ['format', 'digest', 'linked', 'skipped', 'results'],
      [['spaceId', true]], [['bundleJson', true], ['sourceWorkspaceId', true], ['digest', true],
        ['workspaceRevision', true], ['mappings', false], ['confirmed', false]]],
    // Staged capture effects: bounded review, read-only plan and confirmed, hash-bound apply.
    'librefinance.import.stagedeffectsreview': ['200', ['401', '403', '404', '409', '422'],
      ['format', 'captureId', 'resource', 'after', 'nextAfter', 'verified', 'mapped', 'withheld', 'diagnostics',
        'mappingHash', 'evidenceDigest', 'cutoffDay', 'effects', 'counts', 'sourceAttested', 'writes', 'applyAuthorized'],
      [['spaceId', true], ['captureId', true], ['resource', true], ['after', false]], null],
    'librefinance.import.stagedeffectsplan': ['200', ['401', '403', '404', '409', '422'],
      ['format', 'captureId', 'resource', 'after', 'nextAfter', 'verified', 'mapped', 'withheld', 'diagnostics',
        'mappingHash', 'evidenceDigest', 'cutoffDay', 'effects', 'counts', 'sourceAttested', 'writes', 'applyAuthorized',
        'plan'],
      [['spaceId', true], ['captureId', true]], [['resource', true], ['after', true], ['mappingHash', true]]],
    'librefinance.import.stagedeffectsapply': ['200', ['401', '403', '404', '409', '422'],
      ['format', 'captureId', 'resource', 'after', 'nextAfter', 'verified', 'mapped', 'withheld', 'diagnostics',
        'mappingHash', 'evidenceDigest', 'cutoffDay', 'effects', 'counts', 'sourceAttested', 'writes', 'applyAuthorized',
        'result', 'complete'],
      [['spaceId', true], ['captureId', true]], [['resource', true], ['after', true], ['mappingHash', true],
        ['effectsHash', true], ['confirmed', false]]],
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
      if (route.route === 'librefinance.report.auditinconsistencies' && status === '400') {
        // The request dispatcher rejects a non-string snapshot with a bodiless
        // 400; the LibreFinanceError envelope must not be advertised for it.
        assertBodiless400(op.responses[status], key)
        continue
      }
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

  // Plan-bound apply and identity report (#197): the contract must expose the
  // plan binding, resumable cursor and per-item results as optional additions.
  const assertPlanBinding = specOperations => {
    const apply = specOperations.get('POST ' + base + 'import')
    const request = apply.requestBody.content['application/json'].schema
    for (const field of ['planHash', 'destinationCompanyId', 'cutoff', 'limit', 'offset']) {
      assert(request.properties[field], 'apply request lacks ' + field)
      assert(!(request.required ?? []).includes(field), 'apply ' + field + ' stays optional')
    }
    const applied = apply.responses['200'].content['application/json'].schema
    for (const field of ['replayed', 'planHash', 'offset', 'nextOffset', 'items']) {
      assert(applied.properties[field], 'apply response lacks ' + field)
      assert(!applied.required.includes(field), 'apply response ' + field + ' stays optional')
    }
    assert(applied.properties.items.items.properties.result, 'per-item result')
    assert(specOperations.get('GET ' + base + 'import-report'), 'identity report route')
  }
  assertPlanBinding(operations)
  // Deliberate stale-spec negative check: a specification generated before the
  // plan binding existed must be rejected by the same assertion.
  const staleOperations = new Map(operations)
  const staleApply = structuredClone(operations.get('POST ' + base + 'import'))
  delete staleApply.requestBody.content['application/json'].schema.properties.planHash
  staleOperations.set('POST ' + base + 'import', staleApply)
  assert.throws(() => assertPlanBinding(staleOperations), /apply request lacks planHash/)
  const staleReport = new Map(operations)
  staleReport.delete('GET ' + base + 'import-report')
  assert.throws(() => assertPlanBinding(staleReport), /identity report route/)

  // Neutral-bundle import (#369): every confirmed batch is bound to the source workspace,
  // the mapping hash and the plan hash; the review exposes each diagnostic individually.
  const assertNeutralImport = specOperations => {
    const apply = specOperations.get('POST ' + base + 'neutral-import/apply')
    assert(apply, 'neutral apply route')
    const request = apply.requestBody.content['application/json'].schema
    for (const field of ['sourceWorkspaceId', 'batchIndex', 'mappingHash', 'planHash']) {
      assert(request.properties[field], 'neutral apply request lacks ' + field)
      assert((request.required ?? []).includes(field), 'neutral apply ' + field + ' is required')
    }
    const review = specOperations.get('POST ' + base + 'neutral-import/review')
    assert(review, 'neutral review route')
    const reviewed = review.responses['200'].content['application/json'].schema
    for (const field of ['mappingHash', 'manifestSha256', 'coverage', 'diagnostics', 'batches']) {
      assert(reviewed.properties[field], 'neutral review response lacks ' + field)
    }
    assert(reviewed.properties.diagnostics.items.properties.code, 'neutral diagnostic code')
    assert(specOperations.get('POST ' + base + 'neutral-import/plan'), 'neutral plan route')
    // The apply response is the planned-apply schema, not the legacy six-field one.
    const applied = apply.responses['200'].content['application/json'].schema
    for (const field of ['replayed', 'planHash', 'offset', 'items']) {
      assert(applied.properties[field], 'neutral apply response lacks ' + field)
      assert((applied.required ?? []).includes(field), 'neutral apply response requires ' + field)
    }
    assert(applied.properties.nextOffset, 'neutral apply response lacks nextOffset')
  }
  assertNeutralImport(operations)
  // Deliberate stale-spec negative check: a specification generated before the neutral
  // binding existed must be rejected by the same assertion.
  const staleNeutral = new Map(operations)
  const staleNeutralApply = structuredClone(operations.get('POST ' + base + 'neutral-import/apply'))
  delete staleNeutralApply.requestBody.content['application/json'].schema.properties.mappingHash
  staleNeutral.set('POST ' + base + 'neutral-import/apply', staleNeutralApply)
  assert.throws(() => assertNeutralImport(staleNeutral), /neutral apply request lacks mappingHash/)
  const staleNeutralReview = new Map(operations)
  staleNeutralReview.delete('POST ' + base + 'neutral-import/review')
  assert.throws(() => assertNeutralImport(staleNeutralReview), /neutral review route/)
  // Negative control: a neutral apply response without nextOffset is rejected.
  const staleNeutralNext = new Map(operations)
  const staleNeutralNextApply = structuredClone(operations.get('POST ' + base + 'neutral-import/apply'))
  delete staleNeutralNextApply.responses['200'].content['application/json'].schema.properties.nextOffset
  staleNeutralNext.set('POST ' + base + 'neutral-import/apply', staleNeutralNextApply)
  assert.throws(() => assertNeutralImport(staleNeutralNext), /neutral apply response lacks nextOffset/)

  // Read-only currency inventory (#436): paginated evidence that is never silently truncated.
  const assertCurrencyInventory = specOperations => {
    const inventory = specOperations.get('POST ' + base + 'neutral-import/currency-inventory')
    assert(inventory, 'currency inventory route')
    const request = inventory.requestBody.content['application/json'].schema
    for (const field of ['sourceWorkspaceId', 'bundleJson']) {
      assert(request.properties[field], 'currency inventory request lacks ' + field)
      assert((request.required ?? []).includes(field), 'currency inventory ' + field + ' is required')
    }
    assert(request.properties.offset, 'currency inventory request lacks offset')
    const body = inventory.responses['200'].content['application/json'].schema
    for (const field of ['total', 'returned', 'nextOffset', 'truncated', 'registryVersion', 'writes', 'inventoryHash', 'counts', 'rows', 'coverage', 'evidenceComplete', 'unavailableResources']) {
      assert(body.properties[field], 'currency inventory response lacks ' + field)
    }
  }
  assertCurrencyInventory(operations)
  const staleInventory = new Map(operations)
  staleInventory.delete('POST ' + base + 'neutral-import/currency-inventory')
  assert.throws(() => assertCurrencyInventory(staleInventory), /currency inventory route/)
  const staleInventoryTruncation = new Map(operations)
  const staleInventoryOp = structuredClone(operations.get('POST ' + base + 'neutral-import/currency-inventory'))
  delete staleInventoryOp.responses['200'].content['application/json'].schema.properties.truncated
  staleInventoryTruncation.set('POST ' + base + 'neutral-import/currency-inventory', staleInventoryOp)
  assert.throws(() => assertCurrencyInventory(staleInventoryTruncation), /currency inventory response lacks truncated/)

  // Staged capture inventory (#436): a bounded GET page with a cursor, optional chain pin and
  // retained-audit switch; it is never an aggregate and never writes.
  const stagedInventoryKey = 'GET ' + base + 'staged-captures/{captureId}/currency-inventory'
  const assertStagedCurrencyInventory = specOperations => {
    const staged = specOperations.get(stagedInventoryKey)
    assert(staged, 'staged currency inventory route')
    assert.equal(staged.requestBody, undefined, 'staged currency inventory is a bodiless GET')
    const params = new Map(staged.parameters.filter(p => p.in !== 'header').map(p => [p.name, p]))
    for (const [name, location, required] of [['spaceId', 'path', true], ['captureId', 'path', true],
      ['resource', 'query', true], ['after', 'query', false], ['chain', 'query', false], ['retained', 'query', false]]) {
      assert(params.get(name), 'staged currency inventory lacks parameter ' + name)
      assert.equal(params.get(name).in, location, 'staged currency inventory ' + name + ' location')
      assert.equal(Boolean(params.get(name).required), required, 'staged currency inventory ' + name + ' required')
    }
    assert.equal(params.size, 6, 'staged currency inventory has no undeclared parameter')
    const body = staged.responses['200'].content['application/json'].schema
    for (const field of ['format', 'scope', 'authority', 'capture', 'resource', 'resourceCount', 'after', 'returned',
      'nextAfter', 'resourceExhausted', 'aggregateComplete', 'counts', 'rows', 'inventoryHash', 'writes']) {
      assert(body.properties[field], 'staged currency inventory response lacks ' + field)
      assert(body.required.includes(field), 'staged currency inventory response requires ' + field)
    }
    for (const status of ['403', '404', '409', '422']) {
      assert(staged.responses[status], 'staged currency inventory lacks ' + status)
    }
  }
  assertStagedCurrencyInventory(operations)
  const staleStagedRoute = new Map(operations)
  staleStagedRoute.delete(stagedInventoryKey)
  assert.throws(() => assertStagedCurrencyInventory(staleStagedRoute), /staged currency inventory route/)
  const staleStagedCursor = new Map(operations)
  const staleStagedOp = structuredClone(operations.get(stagedInventoryKey))
  staleStagedOp.parameters = staleStagedOp.parameters.filter(p => p.name !== 'after')
  staleStagedCursor.set(stagedInventoryKey, staleStagedOp)
  assert.throws(() => assertStagedCurrencyInventory(staleStagedCursor), /staged currency inventory lacks parameter after/)
  const staleStagedBody = new Map(operations)
  const staleStagedBodyOp = structuredClone(operations.get(stagedInventoryKey))
  delete staleStagedBodyOp.responses['200'].content['application/json'].schema.properties.aggregateComplete
  staleStagedBody.set(stagedInventoryKey, staleStagedBodyOp)
  assert.throws(() => assertStagedCurrencyInventory(staleStagedBody), /staged currency inventory response lacks aggregateComplete/)

  // Staged capture effects: bounded review (GET), read-only plan and confirmed apply. The client
  // sends identifiers, the cursor and hashes only; the server recomputes rows and hashes.
  const stagedFxKeys = {
    review: 'GET ' + base + 'staged-captures/{captureId}/effects-review',
    plan: 'POST ' + base + 'staged-captures/{captureId}/effects-plan',
    apply: 'POST ' + base + 'staged-captures/{captureId}/effects-apply',
  }
  const assertStagedEffects = specOperations => {
    const review = specOperations.get(stagedFxKeys.review)
    assert(review, 'staged effects review route')
    assert.equal(review.requestBody, undefined, 'staged effects review is a bodiless GET')
    const params = new Map(review.parameters.filter(p => p.in !== 'header').map(p => [p.name, p]))
    for (const [name, location, required] of [['spaceId', 'path', true], ['captureId', 'path', true],
      ['resource', 'query', true], ['after', 'query', false]]) {
      assert(params.get(name), 'staged effects review lacks parameter ' + name)
      assert.equal(params.get(name).in, location, 'staged effects review ' + name + ' location')
      assert.equal(Boolean(params.get(name).required), required, 'staged effects review ' + name + ' required')
    }
    assert.equal(params.size, 4, 'staged effects review has no undeclared parameter')
    const reviewBody = review.responses['200'].content['application/json'].schema
    for (const field of ['format', 'captureId', 'resource', 'after', 'nextAfter', 'verified', 'mapped', 'withheld',
      'diagnostics', 'mappingHash', 'effects', 'counts', 'sourceAttested', 'writes', 'applyAuthorized']) {
      assert(reviewBody.properties[field], 'staged effects review response lacks ' + field)
      assert(reviewBody.required.includes(field), 'staged effects review response requires ' + field)
    }
    const plan = specOperations.get(stagedFxKeys.plan)
    assert(plan, 'staged effects plan route')
    const planRequest = plan.requestBody.content['application/json'].schema
    for (const field of ['resource', 'after', 'mappingHash']) {
      assert(planRequest.properties[field], 'staged effects plan request lacks ' + field)
      assert((planRequest.required ?? []).includes(field), 'staged effects plan ' + field + ' is required')
    }
    const planBody = plan.responses['200'].content['application/json'].schema
    assert(planBody.properties.plan && planBody.required.includes('plan'), 'staged effects plan response lacks plan')
    const apply = specOperations.get(stagedFxKeys.apply)
    assert(apply, 'staged effects apply route')
    const applyRequest = apply.requestBody.content['application/json'].schema
    for (const field of ['resource', 'after', 'mappingHash', 'effectsHash']) {
      assert(applyRequest.properties[field], 'staged effects apply request lacks ' + field)
      assert((applyRequest.required ?? []).includes(field), 'staged effects apply ' + field + ' is required')
    }
    assert(applyRequest.properties.confirmed, 'staged effects apply request lacks confirmed')
    assert.equal(Object.keys(applyRequest.properties).some(name => ['effects', 'rows', 'movements', 'transfers'].includes(name)),
      false, 'staged effects apply accepts no client rows')
    const applyBody = apply.responses['200'].content['application/json'].schema
    for (const field of ['result', 'complete']) {
      assert(applyBody.properties[field] && applyBody.required.includes(field), 'staged effects apply response lacks ' + field)
    }
    for (const [key, statuses] of [[stagedFxKeys.review, ['401', '403', '404', '409', '422']],
      [stagedFxKeys.plan, ['401', '403', '404', '409', '422']], [stagedFxKeys.apply, ['401', '403', '404', '409', '422']]]) {
      for (const status of statuses) assert(specOperations.get(key).responses[status], 'staged effects lacks ' + status)
    }
  }
  assertStagedEffects(operations)
  const staleStagedFxRoute = new Map(operations)
  staleStagedFxRoute.delete(stagedFxKeys.plan)
  assert.throws(() => assertStagedEffects(staleStagedFxRoute), /staged effects plan route/)
  const staleStagedFxApply = new Map(operations)
  const staleStagedFxApplyOp = structuredClone(operations.get(stagedFxKeys.apply))
  delete staleStagedFxApplyOp.requestBody.content['application/json'].schema.properties.effectsHash
  staleStagedFxApply.set(stagedFxKeys.apply, staleStagedFxApplyOp)
  assert.throws(() => assertStagedEffects(staleStagedFxApply), /staged effects apply request lacks effectsHash/)

  // Neutral financial effects (#401): the apply is bound to the mapping and effects hashes.
  const assertNeutralEffects = specOperations => {
    const apply = specOperations.get('POST ' + base + 'neutral-import/effects-apply')
    assert(apply, 'neutral effects apply route')
    const request = apply.requestBody.content['application/json'].schema
    for (const field of ['sourceWorkspaceId', 'mappingHash', 'effectsHash']) {
      assert(request.properties[field], 'neutral effects apply request lacks ' + field)
      assert((request.required ?? []).includes(field), 'neutral effects apply ' + field + ' is required')
    }
    const plan = specOperations.get('POST ' + base + 'neutral-import/effects-plan')
    assert(plan, 'neutral effects plan route')
    const planned = plan.responses['200'].content['application/json'].schema
    for (const field of ['effectsHash', 'effects', 'writes']) {
      assert(planned.properties[field], 'neutral effects plan response lacks ' + field)
    }
  }
  assertNeutralEffects(operations)
  const staleEffects = new Map(operations)
  const staleEffectsApply = structuredClone(operations.get('POST ' + base + 'neutral-import/effects-apply'))
  delete staleEffectsApply.requestBody.content['application/json'].schema.properties.effectsHash
  staleEffects.set('POST ' + base + 'neutral-import/effects-apply', staleEffectsApply)
  assert.throws(() => assertNeutralEffects(staleEffects), /neutral effects apply request lacks effectsHash/)
  const staleEffectsPlan = new Map(operations)
  staleEffectsPlan.delete('POST ' + base + 'neutral-import/effects-plan')
  assert.throws(() => assertNeutralEffects(staleEffectsPlan), /neutral effects plan route/)

  // Historical sales invoices (#359) reuse the purchase-bill contract: coverage and the
  // identity report must expose the salesInvoice kind and its unsupported source fields.
  const assertSalesInvoiceKind = specOperations => {
    const coverage = specOperations.get('GET ' + base + 'coverage')
      .responses['200'].content['application/json'].schema
    assert(coverage.properties.kinds.properties.salesInvoice, 'coverage lacks salesInvoice kind')
    assert(coverage.properties.unsupportedSourceFields.properties.salesInvoice,
      'coverage lacks salesInvoice unsupported source fields')
    const report = specOperations.get('GET ' + base + 'import-report')
      .responses['200'].content['application/json'].schema
    assert(report.properties.kinds.properties.salesInvoice, 'import report lacks salesInvoice kind')
  }
  assertSalesInvoiceKind(operations)
  // Deliberate stale-spec negative check: a specification generated before the sales
  // kind existed must be rejected by the same assertion.
  const staleSales = new Map(operations)
  const staleCoverage = structuredClone(operations.get('GET ' + base + 'coverage'))
  delete staleCoverage.responses['200'].content['application/json'].schema.properties.kinds.properties.salesInvoice
  staleSales.set('GET ' + base + 'coverage', staleCoverage)
  assert.throws(() => assertSalesInvoiceKind(staleSales), /coverage lacks salesInvoice kind/)

  // Neutral sales invoices (#400) reuse the neutral review contract: per-resource record counts
  // (invoices, invoice_lines) and receivable controls are exposed through generic typed maps.
  const assertNeutralReceivables = specOperations => {
    const review = specOperations.get('POST ' + base + 'neutral-import/review')
      .responses['200'].content['application/json'].schema
    assert(review.properties.records, 'neutral review lacks per-resource records')
    assert(review.properties.controls && review.properties.controls.items.properties.minor,
      'neutral review lacks exact control totals')
  }
  assertNeutralReceivables(operations)
  // Deliberate stale-spec negative check: a specification without the control totals is rejected.
  const staleReceivables = new Map(operations)
  const staleReview = structuredClone(operations.get('POST ' + base + 'neutral-import/review'))
  delete staleReview.responses['200'].content['application/json'].schema.properties.controls
  staleReceivables.set('POST ' + base + 'neutral-import/review', staleReview)
  assert.throws(() => assertNeutralReceivables(staleReceivables), /neutral review lacks exact control totals/)

  // Neutral custom fields (#442) reuse the confirmed review/plan/apply contracts and the native
  // Field Studio permissions: the review reports every distinct diagnostic and per-resource record
  // counts through generic typed maps, and the definition routes keep their capability responses.
  const assertNeutralCustomFields = specOperations => {
    const review = specOperations.get('POST ' + base + 'neutral-import/review')
      .responses['200'].content['application/json'].schema
    assert(review.properties.records && review.properties.records.additionalProperties,
      'neutral review lacks generic per-resource record counts for custom fields')
    const diagnostic = review.properties.diagnostics.items.properties
    assert(diagnostic.code && diagnostic.resource && diagnostic.recordId && diagnostic.field && diagnostic.detail,
      'neutral review lacks the diagnostic shape for custom fields')
    const plan = specOperations.get('POST ' + base + 'neutral-import/plan')
      .responses['200'].content['application/json'].schema
    assert(plan.properties.plan, 'neutral plan lacks the mapping plan for custom fields')
  }
  assertNeutralCustomFields(operations)
  // Deliberate stale-spec negative check: a specification generated before the typed diagnostics
  // existed must be rejected by the same assertion.
  const staleCustom = new Map(operations)
  const staleCustomReview = structuredClone(operations.get('POST ' + base + 'neutral-import/review'))
  delete staleCustomReview.responses['200'].content['application/json'].schema.properties.diagnostics.items.properties.detail
  staleCustom.set('POST ' + base + 'neutral-import/review', staleCustomReview)
  assert.throws(() => assertNeutralCustomFields(staleCustom), /neutral review lacks the diagnostic shape for custom fields/)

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
  // Statement balance diagnostic (#192): read-only, nullable unknowns, never certified.
  const assertStatementBalance = specOperations => {
    const operation = specOperations.get('POST ' + base + 'statement-balance')
    assert(operation, 'statement-balance route')
    const request = operation.requestBody.content['application/json'].schema
    for (const field of ['bankAccountId', 'cutoff']) {
      assert(request.required.includes(field), 'statement-balance requires ' + field)
    }
    for (const field of ['ofx', 'statementBalanceMinor', 'statementDate', 'periodFrom', 'periodThrough']) {
      assert(request.properties[field] && !request.required.includes(field), 'statement-balance optional ' + field)
    }
    // OpenAPI 3.0.3: nullable only counts beside a type, so explicit null, 0 and "0"
    // must each be admitted by a typed schema (or a typed oneOf/anyOf branch).
    const admits = (schema, kind) => {
      const branches = schema.oneOf ?? schema.anyOf
      if (branches) return branches.some(branch => admits(branch, kind))
      if (kind === 'null') return schema.nullable === true && typeof schema.type === 'string'
      return schema.type === kind
    }
    const balance = request.properties.statementBalanceMinor
    assert(admits(balance, 'null'), 'statementBalanceMinor admits explicit null')
    assert(admits(balance, 'integer'), 'statementBalanceMinor admits integer 0')
    assert(!balance.required, 'statementBalanceMinor omission stays valid')
    // The generated schema is integer|null only; canonical text is an undeclared tolerance.
    assert.equal(admits(balance, 'string'), false, 'statementBalanceMinor schema does not claim string')
    // The extractor cannot express int|string|null with a typed null branch; the
    // contract is integer|null. Canonical text is a runtime leniency (form bodies).
    assert.equal(admits({ nullable: true, oneOf: [{ type: 'integer' }, { type: 'string' }] }, 'null'), false,
      'a typeless nullable wrapper is not accepted as null-admitting')
    assert.equal(admits({ oneOf: [{ type: 'integer', nullable: true }, { type: 'string' }] }, 'null'), true)
    const result = operation.responses['200'].content['application/json'].schema
    for (const field of ['statementBalanceMinor', 'ledgerBalanceMinor', 'unresolvedDifferenceMinor']) {
      assert(result.properties[field] && result.required.includes(field), 'statement-balance ' + field)
      assert.equal(result.properties[field].nullable, true, field + ' unknown is null, never zero')
    }
    for (const field of ['certified', 'readOnly', 'pending', 'sources', 'statementEvidence']) {
      assert(result.properties[field] && result.required.includes(field), 'statement-balance ' + field)
    }
    assert.equal(result.properties.certified.type, 'boolean')
  }
  // Bank connections (#332): a specification generated before the optimistic
  // version existed must be rejected.
  const assertConnections = ops => {
    for (const name of ['pause', 'resume', 'revoke']) {
      const operation = ops.get('POST ' + base + 'connections/{connectionId}/' + name)
      assert(operation, 'connection ' + name + ' route')
      const body = operation.requestBody.content['application/json'].schema
      assert(body.properties.expectedVersion && body.required.includes('expectedVersion'),
        'connection ' + name + ' lacks expectedVersion')
    }
    const created = ops.get('POST ' + base + 'connections')
    assert(created, 'connection create route')
    const props = created.requestBody.content['application/json'].schema.properties
    assert(props.credentialReference, 'connection create lacks credentialReference')
    assert(props.providerAccountRef && !created.requestBody.content['application/json'].schema.required
      .includes('providerAccountRef'), 'connection create lacks an optional providerAccountRef')
    for (const forbidden of ['password', 'secret', 'token', 'credentials']) {
      assert.equal(props[forbidden], undefined, 'connection create accepts raw ' + forbidden)
    }
    const auto = ops.get('POST ' + base + 'connections/{connectionId}/auto-sync')
    assert(auto, 'connection auto-sync route')
    const autoBody = auto.requestBody.content['application/json'].schema
    assert(autoBody.properties.enabled && autoBody.required.includes('enabled')
      && autoBody.required.includes('expectedVersion'), 'connection auto-sync lacks enabled or expectedVersion')
  }
  assertConnections(operations)
  const staleConnections = new Map(operations)
  const staleRevoke = structuredClone(operations.get('POST ' + base + 'connections/{connectionId}/revoke'))
  delete staleRevoke.requestBody.content['application/json'].schema.properties.expectedVersion
  staleConnections.set('POST ' + base + 'connections/{connectionId}/revoke', staleRevoke)
  assert.throws(() => assertConnections(staleConnections), /connection revoke lacks expectedVersion/)
  assertStatementBalance(operations)
  const staleBalance = new Map(operations)
  staleBalance.delete('POST ' + base + 'statement-balance')
  assert.throws(() => assertStatementBalance(staleBalance), /statement-balance route/)
  const staleBalanceShape = new Map(operations)
  const staleBalanceOperation = structuredClone(operations.get('POST ' + base + 'statement-balance'))
  delete staleBalanceOperation.responses['200'].content['application/json'].schema.properties.certified
  staleBalanceShape.set('POST ' + base + 'statement-balance', staleBalanceOperation)
  assert.throws(() => assertStatementBalance(staleBalanceShape), /statement-balance certified/)
  const preview = schemaOf('POST ' + base + 'imports/preview')
  const precision = preview.properties.currencyPrecision
  assert(preview.required.includes('currencyPrecision'))
  assert.equal(precision.type, 'integer')
  assert.equal(precision.nullable, true,
    'statement preview reports unknown historical currency precision as null')
  for (const name of ['GET ' + base + 'general-ledger', 'GET ' + base + 'general-ledger/export',
    'GET ' + base + 'ageing-report', 'GET ' + base + 'ageing-report/detail',
    'GET ' + base + 'ageing-report/export']) {
    const busy = operations.get(name).responses['429']
    assert.equal(busy.headers['Retry-After'].schema.type, 'string', name)
  }
  // Ageing report (#181): exact string totals, explicit boundaries, nullable
  // outstanding for unavailable evidence. A stale spec must be rejected.
  const assertAgeing = specOperations => {
    const summary = specOperations.get('GET ' + base + 'ageing-report')
      .responses['200'].content['application/json'].schema
    const currency = summary.properties.currencies.items
    assert.equal(currency.properties.outstandingMinor.type, 'string', 'ageing total is an exact string')
    assert(currency.properties.evidenceUnavailable, 'ageing lacks unavailable evidence')
    assert.equal(currency.properties.buckets.items.properties.outstandingMinor.type, 'string')
    assert(summary.properties.bucketBoundaries, 'ageing lacks bucket boundaries')
    const detail = specOperations.get('GET ' + base + 'ageing-report/detail')
      .responses['200'].content['application/json'].schema
    const item = detail.properties.items.items
    for (const field of ['outstandingMinor', 'state', 'unavailableReason', 'linkedInvoiceId', 'bucket']) {
      assert(item.properties[field], 'ageing item lacks ' + field)
    }
    assert(specOperations.get('GET ' + base + 'ageing-report/export'), 'ageing export route')
  }
  assertAgeing(operations)
  const staleAgeing = new Map(operations)
  const staleSummary = structuredClone(operations.get('GET ' + base + 'ageing-report'))
  delete staleSummary.responses['200'].content['application/json'].schema.properties.bucketBoundaries
  staleAgeing.set('GET ' + base + 'ageing-report', staleSummary)
  assert.throws(() => assertAgeing(staleAgeing), /ageing lacks bucket boundaries/)
  const staleExport = new Map(operations)
  staleExport.delete('GET ' + base + 'ageing-report/export')
  assert.throws(() => assertAgeing(staleExport), /ageing export route/)
  // Financial summaries (#402): exact string totals per currency, explicit
  // limitation flags and nullable row values. A stale spec must be rejected.
  const assertFinancialSummary = specOperations => {
    const summary = specOperations.get('GET ' + base + 'financial-summary')
    assert(summary, 'financial summary route')
    const body = summary.responses['200'].content['application/json'].schema
    const currency = body.properties.currencies.items
    assert.equal(currency.properties.incomeMinor.type, 'string', 'summary total is an exact string')
    assert(body.properties.limitations, 'summary lacks limitations')
    assert(body.properties.limited, 'summary lacks limited flag')
    assert(body.properties.equivalence, 'summary lacks equivalence statement')
    const detail = specOperations.get('GET ' + base + 'financial-summary/detail')
    assert(detail, 'financial summary detail route')
    const row = detail.responses['200'].content['application/json'].schema.properties.rows.items
    for (const field of ['amountMinor', 'evidence', 'unavailableReason', 'taxComponents']) {
      assert(row.properties[field], 'summary row lacks ' + field)
    }
    assert.equal(row.properties.amountMinor.nullable, true, 'unavailable row value is null, never zero')
    assert(specOperations.get('GET ' + base + 'financial-summary/export'), 'financial summary export route')
    for (const name of ['financial-summary', 'financial-summary/detail', 'financial-summary/export']) {
      assert.equal(specOperations.get('GET ' + base + name).responses['429'].headers['Retry-After'].schema.type,
        'string', name)
    }
  }
  assertFinancialSummary(operations)
  const staleSummaryShape = new Map(operations)
  const staleSummaryOperation = structuredClone(operations.get('GET ' + base + 'financial-summary'))
  delete staleSummaryOperation.responses['200'].content['application/json'].schema.properties.limitations
  staleSummaryShape.set('GET ' + base + 'financial-summary', staleSummaryOperation)
  assert.throws(() => assertFinancialSummary(staleSummaryShape), /summary lacks limitations/)
  const staleSummaryExport = new Map(operations)
  staleSummaryExport.delete('GET ' + base + 'financial-summary/export')
  assert.throws(() => assertFinancialSummary(staleSummaryExport), /financial summary export route/)
  // Migration control totals (#371): comparator-shaped exact string minors and
  // explicit unverified diagnostics. A stale spec must be rejected.
  const controlsName = 'GET ' + base + 'migration-control-totals'
  const assertControlTotals = specOperations => {
    const op = specOperations.get(controlsName)
    assert(op, 'migration control totals route')
    const totals = op.responses['200'].content['application/json'].schema
    const scope = totals.properties.scopes.items
    for (const field of ['workspaceId', 'currency', 'scale', 'controls']) {
      assert(scope.properties[field], 'control scope lacks ' + field)
    }
    assert.equal(scope.properties.scale.type, 'integer')
    const control = scope.properties.controls.items
    assert.equal(control.properties.minor.type, 'string', 'control minor is an exact string')
    assert(control.properties.name, 'control lacks name')
    const diagnostic = totals.properties.diagnostics.items
    for (const field of ['code', 'control', 'currency', 'reason', 'count', 'obligationIds']) {
      assert(diagnostic.properties[field], 'control diagnostic lacks ' + field)
    }
    assert(totals.properties.diagnosticsTruncated, 'control diagnostics lack truncation flag')
    assert.equal(op.responses['429'].headers['Retry-After'].schema.type, 'string')
  }
  assertControlTotals(operations)
  const staleControls = new Map(operations)
  const staleControlOp = structuredClone(operations.get(controlsName))
  staleControlOp.responses['200'].content['application/json'].schema
    .properties.scopes.items.properties.controls.items.properties.minor.type = 'integer'
  staleControls.set(controlsName, staleControlOp)
  assert.throws(() => assertControlTotals(staleControls), /control minor is an exact string/)
  const missingControls = new Map(operations)
  missingControls.delete(controlsName)
  assert.throws(() => assertControlTotals(missingControls), /migration control totals route/)
  // Cutover reconciliation (#416): per-control matched/different/unverified result.
  const cutoverName = 'POST ' + base + 'cutover-reconciliation'
  const assertCutover = specOperations => {
    const op = specOperations.get(cutoverName)
    assert(op, 'cutover reconciliation route')
    const result = op.responses['200'].content['application/json'].schema
    for (const field of ['cutoff', 'sourceWorkspaceId', 'destinationWorkspaceId', 'currency', 'scale',
      'status', 'controls', 'diagnostics', 'limitations']) {
      assert(result.properties[field], 'cutover reconciliation lacks ' + field)
    }
    assert.deepEqual([...result.properties.status.enum].sort(), ['different', 'matched', 'unverified'],
      'cutover status enumerates matched, different and unverified')
    assert(result.properties.controls.items.properties.reason, 'cutover control lacks reason')
    assert.equal(op.responses['429'].headers['Retry-After'].schema.type, 'string')
    for (const code of ['403', '404', '422']) {
      assert(op.responses[code], 'cutover reconciliation lacks ' + code)
    }
  }
  assertCutover(operations)
  const missingCutover = new Map(operations)
  missingCutover.delete(cutoverName)
  assert.throws(() => assertCutover(missingCutover), /cutover reconciliation route/)
  // Destination ledger controls (#377): additive, exact string totals in the
  // comparator shape, unknown precision nullable. A stale spec must be rejected.
  const assertLedgerControls = specOperations => {
    const operation = specOperations.get('GET ' + base + 'ledger-controls')
    assert(operation, 'ledger-controls route')
    const parameters = operation.parameters.map(parameter => parameter.name)
    for (const name of ['effectiveOn', 'cutoff', 'continuation']) {
      assert(parameters.includes(name), 'ledger-controls lacks parameter ' + name)
    }
    const result = operation.responses['200'].content['application/json'].schema
    for (const field of ['cutoff', 'fingerprint', 'destination', 'unavailable', 'accounts', 'nextContinuation']) {
      assert(result.properties[field] && result.required.includes(field), 'ledger-controls lacks ' + field)
    }
    assert.equal(result.properties.currencyPrecision.nullable, true, 'ledger-controls unknown precision is null')
    const scope = result.properties.destination.properties.scopes.items
    assert.equal(scope.properties.controls.items.properties.minor.type, 'string', 'ledger control minor is a string')
    const account = result.properties.accounts.items
    for (const field of ['debitMinor', 'creditMinor', 'balanceMinor']) {
      assert.equal(account.properties[field].type, 'string', 'ledger-controls account ' + field)
      assert.equal(account.properties[field].nullable, true, 'ledger-controls unavailable ' + field + ' is null')
    }
    assert(operation.responses['409'] && operation.responses['429'], 'ledger-controls stale and budget responses')
  }
  assertLedgerControls(operations)
  const missingLedgerControls = new Map(operations)
  missingLedgerControls.delete('GET ' + base + 'ledger-controls')
  assert.throws(() => assertLedgerControls(missingLedgerControls), /ledger-controls route/)
  const staleLedgerControlsShape = new Map(operations)
  const staleLedgerControlsOperation = structuredClone(operations.get('GET ' + base + 'ledger-controls'))
  delete staleLedgerControlsOperation.responses['200'].content['application/json'].schema.properties.fingerprint
  staleLedgerControlsShape.set('GET ' + base + 'ledger-controls', staleLedgerControlsOperation)
  assert.throws(() => assertLedgerControls(staleLedgerControlsShape), /ledger-controls lacks fingerprint/)
  // Member capital and reserve (#403): exact string totals, nullable unavailable
  // values, unresolved attribution listed and a typed drill-down. A stale spec fails.
  const assertMemberEquity = specOperations => {
    const summary = specOperations.get('GET ' + base + 'member-equity')
    assert(summary, 'member-equity route')
    const result = summary.responses['200'].content['application/json'].schema
    for (const field of ['members', 'unresolved', 'unavailable', 'capitalMinor', 'reserveMinor', 'overlapDifferenceMinor']) {
      assert(result.properties[field] && result.required.includes(field), 'member-equity lacks ' + field)
    }
    assert.equal(result.properties.capitalMinor.type, 'string', 'member-equity total is an exact string')
    assert.equal(result.properties.currencyPrecision.nullable, true, 'member-equity unknown precision is null')
    assert.equal(result.properties.unresolved.items.properties.amountMinor.nullable, true,
      'member-equity unavailable amount is null, never zero')
    assert(summary.responses['429'], 'member-equity budget response')
    const drill = specOperations.get('GET ' + base + 'member-equity/postings')
    assert(drill, 'member-equity drill-down route')
    const item = drill.responses['200'].content['application/json'].schema.properties.items.items
    for (const field of ['postingId', 'journalId', 'evidenceId', 'equityMinor', 'counted']) {
      assert(item.properties[field], 'member-equity drill-down lacks ' + field)
    }
    assert(specOperations.get('GET ' + base + 'member-equity/export'), 'member-equity export route')
    const attribute = specOperations.get('POST ' + base + 'member-equity/attributions')
    assert(attribute, 'member-equity attribution route')
    assert(attribute.responses['409'], 'member-equity duplicate attribution response')
  }
  assertMemberEquity(operations)
  const missingMemberEquity = new Map(operations)
  missingMemberEquity.delete('GET ' + base + 'member-equity/export')
  assert.throws(() => assertMemberEquity(missingMemberEquity), /member-equity export route/)
  const staleMemberEquity = new Map(operations)
  const staleMemberEquityOperation = structuredClone(operations.get('GET ' + base + 'member-equity'))
  delete staleMemberEquityOperation.responses['200'].content['application/json'].schema.properties.unresolved
  staleMemberEquity.set('GET ' + base + 'member-equity', staleMemberEquityOperation)
  assert.throws(() => assertMemberEquity(staleMemberEquity), /member-equity lacks unresolved/)
  // Audit of inconsistencies (#404): read-only, statuses visible per check, exact
  // decimal-string evidence. A stale spec must be rejected.
  const assertAuditInconsistencies = specOperations => {
    const operation = specOperations.get('GET ' + base + 'audit-inconsistencies')
    assert(operation, 'audit-inconsistencies route')
    const parameters = operation.parameters.map(parameter => parameter.name)
    assert(parameters.includes('snapshot'), 'audit-inconsistencies lacks parameter snapshot')
    const result = operation.responses['200'].content['application/json'].schema
    for (const field of ['checks', 'summary', 'findings', 'findingsTruncated', 'fingerprint']) {
      assert(result.properties[field] && result.required.includes(field), 'audit-inconsistencies lacks ' + field)
    }
    assert.equal(result.properties.currencyPrecision.nullable, true, 'audit-inconsistencies unknown precision is null')
    const check = result.properties.checks.items
    for (const field of ['check', 'status', 'reason']) {
      assert(check.properties[field], 'audit-inconsistencies check lacks ' + field)
    }
    const finding = result.properties.findings.items
    for (const field of ['code', 'severity', 'evidence', 'drilldown']) {
      assert(finding.properties[field] && finding.required.includes(field), 'audit-inconsistencies finding lacks ' + field)
    }
    for (const status of ['400', '403', '404', '409', '422', '429']) {
      assert(operation.responses[status], 'audit-inconsistencies lacks response ' + status)
    }
    assertBodiless400(operation.responses['400'], 'audit-inconsistencies')
    assert(operation.responses['422'].content, 'audit-inconsistencies 422 has a JSON error body')
  }
  assertAuditInconsistencies(operations)
  const missingAudit = new Map(operations)
  missingAudit.delete('GET ' + base + 'audit-inconsistencies')
  assert.throws(() => assertAuditInconsistencies(missingAudit), /audit-inconsistencies route/)
  const staleAuditShape = new Map(operations)
  const staleAuditOperation = structuredClone(operations.get('GET ' + base + 'audit-inconsistencies'))
  delete staleAuditOperation.responses['200'].content['application/json'].schema.properties.fingerprint
  staleAuditShape.set('GET ' + base + 'audit-inconsistencies', staleAuditOperation)
  assert.throws(() => assertAuditInconsistencies(staleAuditShape), /audit-inconsistencies lacks fingerprint/)
  assertBodiless400({}, 'control')
  assertBodiless400({ content: { 'application/json': { schema: {} } } }, 'control')
  for (const bad of [{ type: 'string' }, { type: 'array', items: {} }, { type: 'object', properties: { error: { type: 'string' } } },
    { allOf: [{ type: 'object' }] }]) {
    const mutated = new Map(operations)
    const mutatedOperation = structuredClone(operations.get('GET ' + base + 'audit-inconsistencies'))
    mutatedOperation.responses['400'] = { description: 'Bad request', content: { 'application/json': { schema: bad } } }
    mutated.set('GET ' + base + 'audit-inconsistencies', mutatedOperation)
    assert.throws(() => assertAuditInconsistencies(mutated), /400 is bodiless/)
  }
  assert(operations.get('POST ' + base + 'imports').responses['201'])
  assert(!operations.get('POST ' + base + 'imports').responses['200'])
  assert(operations.get('POST ' + base + 'saved-reports').responses['201'])
  assert(operations.get('DELETE ' + base + 'saved-reports/{reportId}/permanent').responses['200'])
  console.log('Strict native OpenAPI group: 23 bank, report, saved-report, import and inventory operations verified (member equity included)')
}

// Ledger, account and organizational dimension contract checks (#184, #167).
{
  const native = native30.full
  const allRoutes = JSON.parse(readFileSync('tests/ci/routes-expected.json', 'utf8')).librefinance
  const routes = allRoutes.filter(route => ledgerGroupPrefixes.some(prefix => route.route.startsWith(prefix)))
  const methods = ['get', 'post', 'put', 'patch', 'delete']
  const keyOf = route => route.request + ' ' + route.path
  const operations = new Map(Object.entries(native.paths).flatMap(([path, item]) =>
    methods.filter(method => item[method]).map(method =>
      [method.toUpperCase() + ' ' + path.replace(/^\/index\.php/, ''), item[method]])))
  assert.equal(routes.length, 32)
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
      // The native extractor marks this nullable field optional;
      // the HTTP contract requires presence: omission is 422 invalid_parent.
      [['spaceId', true], ['accountId', true]], [['parentId', false]]],
    'librefinance.account.templates': ['200', error, ['templates'], [['spaceId', true]], null],
    'librefinance.account.previewtemplate': ['200', ['401', '403', '404', '422'],
      ['template_id', 'version', 'create', 'unchanged', 'requires_confirmation', 'digest'],
      [['spaceId', true], ['templateId', true]], null],
    // 201 when accounts were created, 200 for a confirmed no-op replay.
    'librefinance.account.applytemplate': [['201', '200'], accountHierarchyErrors,
      ['templateId', 'version', 'created', 'unchanged'],
      [['spaceId', true], ['templateId', true]], [['previewHash', true], ['confirmed', true]]],
    'librefinance.account.previewopeningbalances': ['200', ['401', '403', '404', '409', '422'],
      ['currency', 'cutoffDate', 'counterpartAccountId', 'counterpartCode', 'counterpartName',
        'counterpartPostingMinor', 'totalDebitMinor', 'totalCreditMinor', 'lines', 'unresolvedCount',
        'canConfirm', 'previewHash'],
      [['spaceId', true]], [['date', true], ['counterpartAccountId', true], ['balances', true], ['customFields', false]]],
    // 201 when the opening journal was posted, 200 for an identical replay.
    'librefinance.account.confirmopeningbalances': [['201', '200'], ['401', '403', '404', '409', '422'],
      ['journalId', 'replayed', 'cutoffDate', 'previewHash', 'auditAction', 'auditEntityId'],
      [['spaceId', true]], [['date', true], ['counterpartAccountId', true], ['balances', true],
        ['customFields', false], ['previewHash', true], ['confirmed', true]]],
    'librefinance.account.update': ['200', ['401', '403', '404', '409', '422'],
      ['id', 'code', 'name', 'class', 'currency', 'is_bank', 'active', 'kind', 'parent_id'],
      [['spaceId', true], ['accountId', true]],
      [['name', false], ['active', false], ['bankDetails', false], ['kind', false], ['parentId', false]]],
    'librefinance.account.deletionpreview': ['200', error, ['accountId', 'canDelete', 'reasons'],
      [['spaceId', true], ['accountId', true]], null],
    'librefinance.account.delete': ['200', ['401', '403', '404', '409'], ['id', 'deleted'],
      [['spaceId', true], ['accountId', true]], null],
    'librefinance.journal.index': ['200', error, ['journals', 'nextBeforeId'],
      [['spaceId', true], ['beforeId', false]], null],
    'librefinance.journal.show': ['200', error,
      ['id', 'effective_on', 'memo', 'notes_md', 'payment_method_id', 'created_by', 'created_at',
        'reversed_journal_id', 'category_id', 'custom_fields', 'postings'],
      [['spaceId', true], ['journalId', true]], null],
    'librefinance.journal.create': ['201', ['401', '403', '404', '409', '422'], ['id', 'replayed'],
      [['spaceId', true]], [['debitId', true], ['creditId', true], ['amountMinor', true], ['date', true],
        ['memo', true], ['externalKey', true], ['categoryId', false], ['customFields', false],
        ['notesMarkdown', false], ['paymentMethodId', false], ['allocations', false]]],
    // Dimension allocations of immutable postings (#168): read and drill-down pages.
    'librefinance.journal.journalallocations': ['200', ['401', '403', '404', '422'], ['allocations', 'nextAfterId'],
      [['spaceId', true], ['journalId', true], ['afterId', false]], null],
    'librefinance.journal.postingallocations': ['200', ['401', '403', '404', '422'], ['allocations', 'nextAfterId'],
      [['spaceId', true], ['postingId', true], ['afterId', false]], null],
    'librefinance.journal.valueallocations': ['200', ['401', '403', '404', '422'], ['allocations', 'nextAfterId'],
      [['spaceId', true], ['definitionId', true], ['valueId', true], ['afterId', false]], null],
    'librefinance.journal.reverse': ['200', ['401', '403', '404', '409', '422'], ['id', 'replayed'],
      [['spaceId', true], ['journalId', true]], null],
    'librefinance.journal.setcategory': ['200', ['401', '403', '404', '409', '422'], ['id', 'category_id'],
      [['spaceId', true], ['journalId', true]], [['categoryId', false]]],
    'librefinance.activity.index': ['200', importErrors, ['items', 'nextCursor'],
      [['spaceId', true], ['cursor', false], ['direction', false], ['state', false], ['accountId', false],
        ['search', false], ['from', false], ['through', false], ['categoryId', false],
        ['contactId', false], ['amountMin', false], ['amountMax', false], ['exclude', false], ['order', false],
        ['unlinked', false], ['customField[]', false]], null],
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
    // A confirmed template no-op uses 200; initial application uses 201.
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
    const pathNames = [...route.path.matchAll(/\{([^}]+)\}/g)].map(m => m[1]).sort()
    assert.deepEqual(op.parameters.filter(p => p.in === 'path').map(p => p.name).sort(), pathNames, key)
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
  // OpenAPI 3.0.3 requires `items` on every array schema; the exact [] is kept in prose and HTTP tests.
  assert(customVariants.some(sub => typeIs(sub, 'array') && sub.items !== undefined),
    'custom_fields accepts the empty-array representation with a valid items schema')
  assert(allowsNull(schemaOf('GET ' + base + 'journals').properties.nextBeforeId))
  // Posting dimension allocations (#168): signed integer amounts, string stable dimension IDs,
  // immutable snapshot fields and a nullable reversal link. A stale spec must be rejected.
  const allocationOperations = [
    'GET ' + base + 'journals/{journalId}/allocations',
    'GET ' + base + 'postings/{postingId}/allocations',
    'GET ' + base + 'dimensions/{definitionId}/values/{valueId}/allocations',
  ]
  const assertAllocations = specOperations => {
    for (const name of allocationOperations) {
      assert(specOperations.get(name), 'allocation route ' + name)
      const page = specOperations.get(name).responses['200'].content['application/json'].schema
      assert(allowsNull(page.properties.nextAfterId), 'allocation nextAfterId nullable')
      const item = page.properties.allocations.items
      for (const field of ['id', 'journalId', 'postingId', 'definitionId', 'definitionCode', 'valueId',
        'valueCode', 'valueLabel', 'valueRevision', 'amountMinor', 'reversalOfId', 'createdAt']) {
        assert(item.required.includes(field) && item.properties[field], 'allocation lacks ' + field)
      }
      assert.equal(item.properties.amountMinor.type, 'integer', 'allocation amount is an exact integer')
      assert(isStringOnly(item.properties.valueId) && isStringOnly(item.properties.definitionId),
        'allocation dimension IDs are strings')
      assert(allowsNull(item.properties.reversalOfId), 'allocation reversal link nullable')
    }
    const body = specOperations.get('POST ' + base + 'journals').requestBody.content['application/json'].schema
    assert(body.properties.allocations && !(body.required ?? []).includes('allocations'),
      'journal create accepts optional allocations')
  }
  assertAllocations(operations)
  const staleAllocation = new Map(operations)
  const staleAllocationOperation = structuredClone(operations.get(allocationOperations[0]))
  delete staleAllocationOperation.responses['200'].content['application/json'].schema
    .properties.allocations.items.properties.reversalOfId
  staleAllocation.set(allocationOperations[0], staleAllocationOperation)
  assert.throws(() => assertAllocations(staleAllocation), /allocation lacks|Cannot read/)
  const missingAllocationRoute = new Map(operations)
  missingAllocationRoute.delete(allocationOperations[1])
  assert.throws(() => assertAllocations(missingAllocationRoute), /allocation route/)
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
  // Native hierarchy response typing (3.0.3 nullable is meaningful).
  for (const name of ['parent_id', 'rollup_minor']) {
    assert(account.required.includes(name) && account.properties[name].type === 'integer'
      && account.properties[name].nullable === true, 'account ' + name + ' is a nullable integer')
  }
  assert(account.required.includes('rollup_minor_exact') && account.properties.rollup_minor_exact.type === 'string')
  assert(account.required.includes('kind') && account.properties.kind.type === 'string')
  assert(created.required.includes('parent_id') && created.properties.parent_id.type === 'integer'
    && created.properties.parent_id.nullable === true, 'created account has nullable parent')
  const updated = schemaOf('PUT ' + base + 'accounts/{accountId}', '200')
  assert(updated.required.includes('kind') && updated.properties.kind.type === 'string', 'updated account exposes kind')
  assert(updated.required.includes('parent_id') && updated.properties.parent_id.type === 'integer'
    && updated.properties.parent_id.nullable === true, 'updated account has nullable parent')
  const createOp = operations.get('POST ' + base + 'accounts')
  const createBody = createOp.requestBody.content['application/json'].schema
  assert(!createBody.required.includes('clientRequestId') && createBody.properties.clientRequestId.type === 'string')
  assert(/8 to 64/.test(createBody.properties.clientRequestId.description))
  assert(createBody.properties.parentId.type === 'integer' && createBody.properties.parentId.nullable === true)
  const updateOp = operations.get('PUT ' + base + 'accounts/{accountId}')
  const updateBody = updateOp.requestBody.content['application/json'].schema
  for (const [name, type] of [['parentId', 'integer'], ['active', 'boolean'], ['kind', 'string']]) {
    const prop = updateBody.properties[name]
    assert(prop.type === type && prop.nullable === true, 'update ' + name + ' accepts null')
    assert(!(updateBody.required ?? []).includes(name), 'update ' + name + ' may be omitted')
  }
  assert(!('default' in updateBody.properties.parentId), 'omission must not be transformed into moving to root')
  const moveOp = operations.get('PUT ' + base + 'accounts/{accountId}/parent')
  const moveBody = moveOp.requestBody.content['application/json'].schema
  assert(moveBody.properties.parentId.type === 'integer' && moveBody.properties.parentId.nullable === true)
  assert(/Required/.test(moveBody.properties.parentId.description), 'missing parent is rejected by HTTP')
  // Documented extractor limitation: a nullable parameter is published as optional, so the
  // schema cannot enforce presence; the description must say the server rejects omission.
  assert(!(moveBody.required ?? []).includes('parentId'), 'extractor publishes the nullable parent as optional')
  assert(/extractor limitation/.test(moveBody.properties.parentId.description)
    && /422 invalid_parent/.test(moveBody.properties.parentId.description), 'limitation is documented in the operation')
  const apply = operations.get('POST ' + base + 'account-templates/{templateId}/apply')
  assert.deepEqual(apply.requestBody.content['application/json'].schema.properties.confirmed.enum, [true])
  assert(apply.requestBody.content['application/json'].schema.required.includes('confirmed'))
  // HTTP controls for business bounds, replay, exact tokens and null/omission
  // live in account-deletion.php.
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
  console.log('Strict native OpenAPI ledger group: 30 account, journal, activity, movement, transfer and payment-method operations verified ('
    + excluded.length + ' HTML route excluded)')
}

// Workspace authority, catalogue, SaaS and governance contract checks (#187).
{
  const native = native30.standard
  const admin = native30.administration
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
  assert.equal(routes.length, 109)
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
  const customField = 'id,entityKind,key,label,type,required,active,visible,apiVisible,help,sortOrder,columnSpan,options,ownerApp,sectionLabel,appliesTo,defaultFrom'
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
    'librefinance.category.update': ['200', conflict, 'id,code,name,kind,parent_id,account_id,effective_account_id,color,active',
      'spaceId,categoryId', 'name,color,active?,code?,kind?,parentId?,accountId?'],
    'librefinance.category.destroy': ['200', '401,403,404,409', 'id,deleted', 'spaceId,categoryId', null],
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
    'librefinance.contactlogo.upload': ['200', std, 'contactId,logoVersion', 'spaceId,contactId', 'imageBase64'],
    'librefinance.contactlogo.delete': ['200', std, 'contactId,logoVersion', 'spaceId,contactId', null],
    'librefinance.contactlogo.image': ['200', std, null, 'spaceId,contactId', null],
    'librefinance.contact.index': ['200', std, 'contacts,nextAfterId,nextAfterKey', 'spaceId,afterId?,search?,kind?,status?,account?,address?,document?,exclude?,order?,afterKey?', null],
    'librefinance.contact.create': ['201', std, contactFields, 'spaceId', 'name,kind?,email?,taxId?,customFields?,profile?,userId?'],
    'librefinance.contact.update': ['200', std, contactFields, 'spaceId,contactId', 'name,kind,email?,taxId?,active?,customFields?,profile?,userId?'],
    'librefinance.contact.merge': ['200', std, 'contact,mergedIds', 'spaceId,contactId', 'contactIds?'],
    'librefinance.customfield.index': ['200', std, 'fields,entityKind,supportedEntities,supportedTypes', 'spaceId', null],
    'librefinance.customfield.create': ['201', conflict, customField, 'spaceId', fieldBody],
    'librefinance.customfield.update': ['200', conflict, customField, 'spaceId,fieldId', fieldUpdate],
    'librefinance.customfield.indexforentity': ['200', std, 'fields,entityKind,supportedEntities,supportedTypes', 'spaceId,entityKind', null],
    'librefinance.customfield.createforentity': ['201', conflict, customField, 'spaceId,entityKind', fieldBody],
    'librefinance.customfield.updateforentity': ['200', conflict, customField, 'spaceId,entityKind,fieldId', fieldUpdate],
    'librefinance.customfield.setvalues': ['200', std, 'entityKind,entityId,customFields', 'spaceId,entityKind,entityId', 'values?'],
    'librefinance.dashboardlayout.index': ['200', std, 'widgets', 'spaceId', null],
    'librefinance.listpreferences.index': ['200', '401', 'lists', '', null],
    'librefinance.listpreferences.save': ['200', std, 'lists', 'list', 'columns?,sortKey?,sortDirection?,spaceId?,filters?'],
    'librefinance.dashboardlayout.save': ['200', std, 'widgets', 'spaceId', 'widgets'],
    'librefinance.dashboardlayout.reset': ['200', std, 'widgets', 'spaceId', null],
    'librefinance.dashboardlayout.profiles': ['200', std, 'profiles', 'spaceId', null],
    'librefinance.dashboardlayout.saveprofile': ['200', std, 'profiles', 'spaceId,profile', 'widgets'],
    'librefinance.dashboardlayout.resetprofile': ['200', std, 'profiles', 'spaceId,profile', null],
    'librefinance.environment.index': ['200', std, 'contractVersion,environments,nextCursor', '', null],
    'librefinance.environment.admingroups': ['200', std, 'groups,nextOffset', 'search?,offset?', null],
    'librefinance.environment.audit': ['200', std, 'contractVersion,environmentId,events,nextBeforeId', 'gid,beforeId?', null],
    'librefinance.environment.enable': ['200', conflict + ',423', environment, 'gid', 'enabled'],
    'librefinance.environment.recovergroup': ['200', conflict + ',423', environment, 'gid', 'reasonCode'],
    'librefinance.environment.provision': ['200', conflict + ',423', environment, 'environmentId', null],
    'librefinance.evidence.link': ['201', std, evidenceReference, 'spaceId', 'fileId,subjectType,subjectId,kind?,derivativeId?'],
    'librefinance.evidence.preview': ['200', std, 'contractVersion,spaceId,workspaceRevision,summary,entries', 'spaceId', 'items'],
    'librefinance.evidence.confirm': ['200', conflict, 'contractVersion,spaceId,results', 'spaceId', 'workspaceRevision,items'],
    'librefinance.evidence.index': ['200', std, 'contractVersion,spaceId,evidence,hasMore,nextCursor', 'spaceId,subjectType,subjectId,limit?,beforeId?', null],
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
    'librefinance.space.timezone': ['200', conflict, 'id,timezone,timezoneSource,timezoneSetting', 'spaceId', 'timezone?'],
    'librefinance.space.contactrecency': ['200', conflict, 'id,contactRecentYears', 'spaceId', 'years?'],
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
  // The neutral custom-field import reuses the Field Studio permissions (#442): definition reads and
  // writes keep their capability (403) responses, which the import preview and apply inherit.
  const assertCustomFieldPermissions = specOperations => {
    for (const verb of ['GET', 'POST']) {
      const route = specOperations.get(verb + ' ' + base + 'custom-fields/{entityKind}')
      assert(route && route.responses['403'], 'custom field ' + verb + ' route lacks its capability response')
    }
  }
  assertCustomFieldPermissions(operations)
  // Deliberate stale-spec negative check: a specification without the permission response is rejected.
  const staleCustomRoute = new Map(operations)
  const staleCustomPost = structuredClone(operations.get('POST ' + base + 'custom-fields/{entityKind}'))
  delete staleCustomPost.responses['403']
  staleCustomRoute.set('POST ' + base + 'custom-fields/{entityKind}', staleCustomPost)
  assert.throws(() => assertCustomFieldPermissions(staleCustomRoute),
    /custom field POST route lacks its capability response/)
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
  assert(customAlternatives.some(schema => schema.type === 'array' && schema.items !== undefined),
    'custom_fields accepts the empty list with a valid items schema')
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
  assert.equal(derivative30.type, 'string', 'derivativeId is typed')
  assert.strictEqual(derivative30.nullable, true, 'derivativeId accepts null (original) and a string (derivative)')
  assert(!(evidenceBody.required ?? []).includes('derivativeId') === false, 'derivativeId is always present')
  const enumOf = schema => [...(schema.enum ?? [])].sort()
  assert.deepEqual(enumOf(evidenceBody.properties.status), ['available', 'unavailable', 'unverified'])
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
  // The extractor cannot close this shape. Installed HTTP tests verify that a
  // real redacted response contains exactly the public fields and no file data.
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
  // A confirm result is two shapes: linked (evidence is a full or redacted reference object, no
  // error member) and refused (a string error code, no evidence member). Neither shape declares a
  // null-only member: the extractor renders such a member as an untyped {nullable:true}, which
  // validates any value including a string.
  const confirmItems = body('POST /apps/librefinance/api/evidence/v1/spaces/{spaceId}/evidence/confirm')
    .properties.results.items
  const confirmShapes = confirmItems.anyOf ?? confirmItems.oneOf
  assert(Array.isArray(confirmShapes) && confirmShapes.length === 2, 'confirm result has linked and refused shapes')
  const confirmLinked = confirmShapes.find(v => enumOf(v.properties?.result).includes('linked'))
  const confirmRefused = confirmShapes.find(v => enumOf(v.properties?.result).includes('refused'))
  assert(confirmLinked && confirmRefused, 'confirm linked and refused shapes are declared')
  const untyped = schema => !schema.type && !schema.$ref && !schema.anyOf && !schema.oneOf && !schema.allOf
  for (const shape of [confirmLinked, confirmRefused]) {
    for (const [field, schema] of Object.entries(shape.properties)) {
      assert(!untyped(schema), 'confirm result member ' + field + ' is typed (no bare nullable)')
    }
  }
  const linkedEvidence = confirmLinked.properties.evidence
  assert(Array.isArray(linkedEvidence.anyOf) && !linkedEvidence.nullable
    && linkedEvidence.anyOf.length === 2
    && linkedEvidence.anyOf.every(v => v.type === 'object' && v.properties?.evidenceId && !v.nullable),
  'linked evidence is exactly the full or redacted reference object')
  assert(!('error' in confirmLinked.properties), 'linked results declare no error member')
  assert(!('evidence' in confirmRefused.properties), 'refused results declare no evidence member')
  assert.equal(confirmRefused.properties.error.type, 'string', 'refused error is a string code')
  assert((confirmLinked.required ?? []).includes('evidence') && (confirmRefused.required ?? []).includes('error'),
    'confirm shapes require their own member')
  // Native source contract checks replace the retired legacy-schema assertions.
  const evidencePath = '/apps/librefinance/api/evidence/v1/spaces/{spaceId}/evidence'
  const nativeLink = operations.get('POST ' + evidencePath)
  const nativeRead = operations.get('GET ' + evidencePath + '/{evidenceId}')
  const nativeDownload = operations.get('GET ' + evidencePath + '/{evidenceId}/download')
  const nativeLinkBody = nativeLink.requestBody.content['application/json'].schema
  assert.deepEqual([...nativeLinkBody.required].sort(), ['fileId', 'subjectId', 'subjectType'])
  assert.equal(nativeLinkBody.properties.fileId.type, 'integer')
  assert.equal(nativeLinkBody.properties.subjectType.type, 'string')
  assert.equal(nativeLinkBody.properties.subjectId.type, 'string')
  const derivativeNote = nativeLinkBody.properties.derivativeId.description ?? ''
  assert(/evidenceId/.test(derivativeNote) && /active original/.test(derivativeNote)
    && /same workspace/.test(derivativeNote) && /subjectType and subjectId/.test(derivativeNote)
    && /not a file ID/.test(derivativeNote), 'derivative identifier contract')
  for (const operation of [nativeRead, nativeDownload]) {
    for (const name of ['subjectType', 'subjectId']) {
      const matches = operation.parameters.filter(p => p.name === name)
      assert.equal(matches.length, 1, name + ': exactly one parameter')
      assert.equal(matches[0].in, 'query')
      assert(!matches[0].required)
      assert.equal(matches[0].schema.type, 'string')
    }
  }
  const nativeDownload200 = nativeDownload.responses['200']
  for (const name of ['Cache-Control', 'Content-Disposition', 'X-Content-Type-Options']) {
    assert(nativeDownload200.headers?.[name], 'download declares ' + name)
  }
  // Limits the PHP service enforces but the pinned extractor cannot represent
  // (closed shapes, conditional token/subject rules, framework redirects and
  // exact numeric literals) are covered by installed HTTP/negative tests.
  console.log('Strict native OpenAPI group: 93 workspace, environment, catalogue, SaaS, governance, logo, evidence and search operations verified')
}

// Invoice charges by Pix or boleto: four operations, idempotent create, closed error statuses.
{
  const native = native30.standard
  const routes = JSON.parse(readFileSync('tests/ci/routes-expected.json', 'utf8'))
    .librefinance.filter(route => route.route.startsWith('librefinance.charge.'))
  assert.equal(routes.length, 4)
  const methods = ['get', 'post', 'put', 'patch', 'delete']
  const operations = new Map(Object.entries(native.paths)
    .filter(([path]) => chargePath(path.replace(/^\/index\.php/, ''))).flatMap(([path, item]) =>
      methods.filter(method => item[method]).map(method =>
        [method.toUpperCase() + ' ' + path.replace(/^\/index\.php/, ''), item[method]])))
  assert.deepEqual([...operations.keys()].sort(), routes.map(route => route.request + ' ' + route.path).sort())
  for (const [key, operation] of operations) {
    const statuses = Object.keys(operation.responses).sort()
    const success = key.endsWith('/charges') && key.startsWith('POST') ? '201' : '200'
    assert(statuses.includes(success), key + ': ' + success)
    for (const status of ['401', '403', '404']) {
      assert(statuses.includes(status), key + ': ' + status)
    }
  }
  const create = operations.get('POST /apps/librefinance/api/spaces/{spaceId}/invoices/{invoiceId}/charges')
  const body = create.requestBody.content['application/json'].schema
  for (const name of ['connectionId', 'method', 'counterAccountId', 'requestKey']) {
    assert(body.required.includes(name), 'charge create requires ' + name)
  }
  assert.deepEqual(body.properties.method.enum ?? ['pix', 'boleto'], ['pix', 'boleto'])
  console.log('Strict native OpenAPI group: 4 invoice charge operations verified')
}

// Customer PDF of sales invoices: binary downloads, closed error statuses.
{
  const native = native30.standard
  const routes = JSON.parse(readFileSync('tests/ci/routes-expected.json', 'utf8'))
    .librefinance.filter(route => /^librefinance\.(invoicepdf|invoicemail|contactstatement)\./.test(route.route))
  const operations = new Map(Object.entries(native.paths).filter(([path]) => customerPdfPath(path))
    .flatMap(([path, item]) => ['get', 'post', 'put', 'patch', 'delete'].filter(method => item[method])
      .map(method => [method.toUpperCase() + ' ' + path.replace(/^\/index\.php/, ''), item[method]])))
  assert.equal(routes.length, 20)
  assert.deepEqual([...operations.keys()].sort(), routes.map(route => route.request + ' ' + route.path).sort())
  for (const [key, operation] of operations) {
    for (const status of ['401', '403', '404', '422']) assert(operation.responses[status], key + ': ' + status)
  }
  for (const name of ['pdf-preview', 'pdfs/{version}']) {
    const download = operations.get('GET /apps/librefinance/api/spaces/{spaceId}/invoices/{invoiceId}/' + name).responses['200']
    assert(download.content['application/pdf'], name + ' answers a PDF')
    assert(download.headers['Cache-Control'] && download.headers['X-Content-Type-Options'], name + ' declares its headers')
  }
  console.log('Strict native OpenAPI group: 20 customer document operations verified')
}

// Commercial and tax contract checks in the established 3.0 dialect (#185).
{
  const native = native30.standard
  // The extractor emits `nullable: true` for nullable values. That keyword is only
  // valid in OpenAPI 3.0, so this group is extracted and asserted in that dialect.
  assert.equal(native.openapi, '3.0.3', 'invoicing group is extracted as OpenAPI 3.0.3')
  const prefixes = ['invoice', 'obligation', 'paymentworkflow', 'tax', 'filelayout', 'filestore'].map(name => 'librefinance.' + name + '.')
  const routes = JSON.parse(readFileSync('tests/ci/routes-expected.json', 'utf8'))
    .librefinance.filter(route => prefixes.some(prefix => route.route.startsWith(prefix)))
  const methods = ['get', 'post', 'put', 'patch', 'delete']
  const keyOf = route => route.request + ' ' + route.path
  const operations = new Map(Object.entries(native.paths)
    .filter(([path]) => invoicingPath(path.replace(/^\/index\.php/, ''))
      || recurrenceLifecyclePath(path.replace(/^\/index\.php/, ''))
      || recurringInvoicePath(path.replace(/^\/index\.php/, ''))
      || receiptNumberPath(path.replace(/^\/index\.php/, ''))
      || fileLayoutPath(path.replace(/^\/index\.php/, ''))).flatMap(([path, item]) =>
    methods.filter(method => item[method]).map(method =>
      [method.toUpperCase() + ' ' + path.replace(/^\/index\.php/, ''), item[method]])))
  assert.equal(routes.length, 48)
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
    'librefinance.invoice.index': ['200', read, ['invoices', 'nextAfterId', 'nextAfterDue', 'nextAfterKey'],
      [['spaceId', true], ['afterId', false], ['kind', false], ['status', false], ['issueFrom', false], ['issueThrough', false],
        ['search', false], ['contactId', false], ['categoryId', false], ['dueFrom', false], ['dueThrough', false],
        ['amountMin', false], ['amountMax', false], ['order', false], ['afterDue', false], ['exclude', false], ['afterKey', false],
        ['customField[]', false]], null],
    'librefinance.invoice.duplicatecandidates': ['200', read,
      ['contractVersion', 'knownDocumentId', 'originIdentityStatus', 'evidence', 'status', 'candidates', 'nextAfterId'],
      [['spaceId', true], ['invoiceId', false], ['kind', false], ['contactId', false], ['reference', false],
        ['issueOn', false], ['totalMinor', false], ['afterId', false], ['sourceNamespace', false],
        ['sourceCompany', false], ['resource', false], ['sourceRecordId', false]], null],
    'librefinance.invoice.originidentities': ['200', write, ['status', 'invoiceId', 'identity'],
      [['spaceId', true], ['sourceNamespace', true], ['sourceCompany', true], ['resource', true], ['sourceRecordId', true]], null],
    'librefinance.invoice.partysnapshot': ['200', read, ['invoiceId', 'status', 'snapshot'],
      [['spaceId', true], ['invoiceId', true]], null],
    'librefinance.invoice.recordoriginidentity': ['201', write, ['replayed', 'identity'],
      [['spaceId', true], ['invoiceId', true]],
      [['sourceNamespace', true], ['sourceCompany', true], ['resource', true], ['sourceRecordId', true]]],
    'librefinance.invoice.cancel': ['200', write,
      ['id', 'number', 'kind', 'status', 'version', 'obligationId', 'obligationStatus', 'obligationVersion', 'reason', 'fiscalCancellation'],
      [['spaceId', true], ['invoiceId', true]], [['expectedVersion', true], ['reason', true]]],
    'librefinance.invoice.setcategory': ['200', write, ['id', 'category_id', 'version'],
      [['spaceId', true], ['invoiceId', true]], [['expectedVersion', true], ['categoryId', false]]],
    'librefinance.invoice.show': ['200', write, ['invoice', 'lines', 'allocations', 'paymentReversals', 'obligationId', 'cancellation', 'sourceEvidence'],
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
    'librefinance.invoice.allocate': ['201', write, ['id', 'invoiceId', 'status', 'paidMinor', 'ledgerJournalId', 'replayed'],
      [['spaceId', true], ['invoiceId', true]], [['bankAccountId', true], ['journalId', true], ['amountMinor', true], ['operationKey', false]]],
    // Approved recurring invoice and bill templates (#418): drafts only.
    'librefinance.invoice.recurringindex': ['200', read, ['templates', 'nextAfterId'],
      [['spaceId', true], ['afterId', false]], null],
    'librefinance.invoice.recurringpreview': ['200', read, ['kind', 'currency', 'occurrences', 'totalMinor'],
      [['spaceId', true]], [['kind', true], ['contactId', true], ['country', true], ['lines', true],
        ['startOn', true], ['count', false], ['stepMonths', false], ['endOfMonth', false], ['dueDays', false],
        ['numberPrefix', false], ['region', false], ['frequency', false], ['interval', false], ['limitBy', false], ['untilOn', false], ['leadDays', false], ['autoIssue', false]]],
    'librefinance.invoice.recurringapprove': ['201', write,
      ['id', 'kind', 'status', 'approvedBy', 'approvedAt', 'occurrences'],
      [['spaceId', true]], [['requestKey', true], ['kind', true], ['contactId', true], ['country', true],
        ['lines', true], ['startOn', true], ['count', false], ['approvedIssueOn', true],
        ['approvedTotalsMinor', true], ['stepMonths', false], ['endOfMonth', false], ['dueDays', false],
        ['numberPrefix', false], ['region', false], ['frequency', false], ['interval', false], ['limitBy', false], ['untilOn', false], ['leadDays', false], ['autoIssue', false]]],
    'librefinance.invoice.recurringpause': ['200', ['401', '403', '404', '409'],
      ['id', 'kind', 'status', 'approvedBy', 'approvedAt', 'occurrences'],
      [['spaceId', true], ['templateId', true]], null],
    'librefinance.invoice.recurringresume': ['200', ['401', '403', '404', '409'],
      ['id', 'kind', 'status', 'approvedBy', 'approvedAt', 'occurrences'],
      [['spaceId', true], ['templateId', true]], null],
    'librefinance.invoice.recurringstop': ['200', ['401', '403', '404', '409'],
      ['id', 'kind', 'status', 'approvedBy', 'approvedAt', 'occurrences'],
      [['spaceId', true], ['templateId', true]], null],
    'librefinance.obligation.index': ['200', read, ['obligations', 'nextAfterId'],
      [['spaceId', true], ['afterId', false], ['status', false], ['kind', false], ['dueRange', false],
        ['search', false], ['sortBy', false], ['sortDirection', false], ['referenceDate', false]], null],
    'librefinance.obligation.show': ['200', read, ['obligation'],
      [['spaceId', true], ['obligationId', true]], null],
    'librefinance.obligation.recurrencepreview': ['200', read,
      ['templateId', 'kind', 'description', 'amountMinor', 'currency', 'contactId', 'occurrences'],
      [['spaceId', true], ['obligationId', true], ['count', false], ['stepMonths', false], ['endOfMonth', false],
        ['frequency', false], ['interval', false], ['limitBy', false], ['untilOn', false], ['leadDays', false]], null],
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
    'librefinance.obligation.recurrencetemplates': ['200', read, ['templates', 'nextBeforeId'],
      [['spaceId', true], ['sourceObligationId', false], ['beforeId', false]], null],
    'librefinance.obligation.approverecurrence': ['201', write, ['template'],
      [['spaceId', true], ['obligationId', true]],
      [['count', false], ['stepMonths', false], ['endOfMonth', false], ['approvedIssuedOn', true],
        ['approvedAmountMinor', true], ['frequency', false], ['interval', false], ['limitBy', false], ['untilOn', false], ['leadDays', false]]],
    'librefinance.obligation.reviserecurrence': ['200', write, ['template'],
      [['spaceId', true], ['templateId', true]],
      [['count', false], ['stepMonths', false], ['endOfMonth', false], ['approvedIssuedOn', true],
        ['approvedAmountMinor', true], ['frequency', false], ['interval', false], ['limitBy', false], ['untilOn', false], ['leadDays', false]]],
    'librefinance.obligation.pauserecurrence': ['200', write, ['template'],
      [['spaceId', true], ['templateId', true]], null],
    'librefinance.obligation.resumerecurrence': ['200', write, ['template'],
      [['spaceId', true], ['templateId', true]], null],
    'librefinance.obligation.stoprecurrence': ['200', read, ['template'],
      [['spaceId', true], ['templateId', true]], null],
    'librefinance.obligation.recurrenceoccurrences': ['200', read, ['occurrences', 'nextAfterId'],
      [['spaceId', true], ['templateId', true], ['afterId', false]], null],
    'librefinance.paymentworkflow.invoice': ['201', write, ['replayed', 'journalId', 'id', 'sourceId', 'receiptNumber'],
      [['spaceId', true], ['invoiceId', true]],
      [['bankAccountId', true], ['counterAccountId', true], ['amountMinor', true], ['paidOn', true], ['operationKey', true]]],
    'librefinance.paymentworkflow.reverseinvoice': ['200', write,
      ['replayed', 'invoiceId', 'allocationId', 'journalId', 'reversalJournalId', 'amountMinor', 'status', 'paidMinor'],
      [['spaceId', true], ['invoiceId', true], ['allocationId', true]], [['reason', true], ['operationKey', true]]],
    'librefinance.paymentworkflow.unlinkinvoice': ['200', write,
      ['replayed', 'invoiceId', 'allocationId', 'journalId', 'amountMinor', 'status', 'paidMinor'],
      [['spaceId', true], ['invoiceId', true], ['allocationId', true]], [['operationKey', true]]],
    'librefinance.paymentworkflow.obligation': ['201', write, ['replayed', 'journalId', 'id', 'sourceId', 'receiptNumber'],
      [['spaceId', true], ['obligationId', true]],
      [['bankAccountId', true], ['counterAccountId', true], ['amountMinor', true], ['paidOn', true], ['operationKey', true]]],
    'librefinance.paymentworkflow.existing': ['201', write, ['replayed', 'journalId', 'id', 'sourceId', 'receiptNumber'],
      [['spaceId', true], ['obligationId', true]],
      [['bankAccountId', true], ['journalId', true], ['amountMinor', true], ['paidOn', true], ['operationKey', true]]],
    // Payment receipt numbers: server-assigned per posted journal; the workspace format and migrations.
    'librefinance.paymentworkflow.receiptsettings': ['200', read, ['format', 'yearlyReset', 'inUse'],
      [['spaceId', true]], null],
    'librefinance.paymentworkflow.configurereceipts': ['200', write, ['format', 'yearlyReset', 'inUse'],
      [['spaceId', true]], [['format', true], ['yearlyReset', false]]],
    'librefinance.paymentworkflow.assignreceipt': ['200', write, ['journalId', 'number', 'seq', 'period', 'origin'],
      [['spaceId', true], ['journalId', true]], null],
    'librefinance.paymentworkflow.importreceipt': ['200', write, ['journalId', 'number', 'seq', 'period', 'origin'],
      [['spaceId', true], ['journalId', true]], [['seq', true]]],
    // File layouts: per kind path template and root folder; preview renders without writing.
    'librefinance.filelayout.index': ['200', read, ['layouts'], [['spaceId', true]], null],
    'librefinance.filelayout.update': ['200', read, ['layouts'], [['spaceId', true], ['kind', true]],
      [['template', true], ['rootFileId', false]]],
    'librefinance.filelayout.preview': ['200', read, ['kind', 'template', 'segments', 'path', 'example'],
      [['spaceId', true], ['kind', true]], [['template', false], ['values', false]]],
    // Upload (multipart field file) saved at the kind's layout path and linked to its record.
    'librefinance.filestore.store': ['201', write, ['path', 'evidence'], [['spaceId', true], ['kind', true]],
      [['subjectType', false], ['subjectId', false], ['description', false]]],
  }
  assert.deepEqual(Object.keys(contracts).sort(), routes.map(route => route.route).sort())

  const sorted = list => [...list].sort((a, b) => a[0].localeCompare(b[0]))
  for (const route of routes) {
    const key = keyOf(route)
    const op = operations.get(key)
    const [success, errors, fields, parameters, body] = contracts[route.route]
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
    // Declared statuses only; the extractor may add 401 for authenticated routes.
    const expected = new Set([success, ...errors])
    // Exact replays answer 200.
    if (['librefinance.obligation.settle', 'librefinance.invoice.recordoriginidentity', 'librefinance.invoice.allocate'].includes(route.route)) expected.add('200')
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

  // Party identity snapshot (#445): explicit unknown status, nullable identity, and a
  // deliberate stale-spec negative check for a specification generated before the route.
  {
    const partyRoute = routes.find(route => route.route === 'librefinance.invoice.partysnapshot')
    assert(partyRoute, 'party snapshot route is registered')
    const partyOp = operations.get(keyOf(partyRoute))
    const partyOk = partyOp.responses['200'].content['application/json'].schema
    assert.deepEqual(partyOk.required.slice().sort(), ['invoiceId', 'snapshot', 'status'], 'party snapshot response fields')
    assert.deepEqual(partyOk.properties.status.enum?.slice().sort(), ['unknown', 'verified'], 'party snapshot status enum')
    const assertPartySnapshot = ops => {
      const op = ops.get(keyOf(partyRoute))
      if (!op) throw new Error('party snapshot route missing')
      const schema = op.responses['200'].content['application/json'].schema
      if (!schema.required.includes('snapshot')) throw new Error('party snapshot response lacks snapshot')
    }
    assertPartySnapshot(operations)
    const stalePartyOperations = new Map(operations)
    const stalePartyOp = structuredClone(partyOp)
    stalePartyOp.responses['200'].content['application/json'].schema.required = ['invoiceId', 'status']
    stalePartyOperations.set(keyOf(partyRoute), stalePartyOp)
    assert.throws(() => assertPartySnapshot(stalePartyOperations), /lacks snapshot/)
    const missingParty = new Map(operations)
    missingParty.delete(keyOf(partyRoute))
    assert.throws(() => assertPartySnapshot(missingParty), /route missing/)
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
  // InvoiceDetail.cancellation is null for draft and issued documents: it must be a
  // directly typed nullable object, not a nullable allOf wrapper.
  {
    const showRoute = routes.find(route => route.route === 'librefinance.invoice.show')
    const detail = resolve(operations.get(keyOf(showRoute)).responses['200'].content['application/json'].schema)
    const cancellation = resolve(detail.properties.cancellation)
    assert.equal(cancellation.type, 'object', 'invoice detail cancellation is a typed object')
    assert.equal(cancellation.nullable, true, 'invoice detail cancellation accepts null')
    assert(!cancellation.allOf, 'invoice detail cancellation is not a nullable allOf wrapper')
    for (const field of ['reason', 'cancelledBy', 'cancelledAt', 'fiscalCancellation']) {
      assert(cancellation.properties[field], 'invoice detail cancellation ' + field)
    }
    // Deliberate stale-spec check: a spec generated before the typed sourceEvidence contract
    // lacks this schema and fails here until the official extractor regenerates it.
    const evidence = detail.properties.sourceEvidence
    assert(evidence, 'invoice detail declares sourceEvidence (regenerate the OpenAPI artifacts)')
    const sourceEvidence = resolve(evidence)
    assert.equal(sourceEvidence.type, 'object', 'invoice detail sourceEvidence is a typed object')
    assert.equal(sourceEvidence.nullable, true, 'invoice detail sourceEvidence accepts null for documents not imported')
    assert(!sourceEvidence.allOf, 'invoice detail sourceEvidence is not a nullable allOf wrapper')
    for (const field of ['number', 'notes', 'orderReference', 'status', 'reference']) {
      assert(sourceEvidence.properties[field], 'invoice detail sourceEvidence ' + field)
    }
    for (const field of ['number', 'notes', 'orderReference', 'reference']) {
      assert.equal(resolve(sourceEvidence.properties[field]).nullable, true, 'sourceEvidence.' + field + ' is nullable')
    }
    assert.equal(sourceEvidence.properties.status.nullable, undefined, 'sourceEvidence.status is never null')
    assert(sourceEvidence.required.includes('status'), 'sourceEvidence.status is required')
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
  // Recurrence generation (#176): approval binds the exact previewed dates and amount, and
  // occurrences expose their status without any payment, journal or fiscal member.
  const assertRecurrenceGeneration = map => {
    const approve = map.get(post + 'obligations/{obligationId}/recurrence-templates')
    assert(approve, 'recurrence approval route')
    const approval = approve.requestBody?.content?.['application/json']?.schema
    for (const name of ['approvedIssuedOn', 'approvedAmountMinor']) {
      assert(approval?.properties?.[name] && approval.required.includes(name), 'approval lacks ' + name)
    }
    assert.equal(approval.properties.approvedIssuedOn.type, 'array', 'approval dates are a list')
    assert.equal(approval.properties.approvedIssuedOn.items.type, 'string', 'approval dates are strings')
    assert.equal(approval.properties.approvedAmountMinor.type, 'integer', 'approval amount is exact minor units')
    const listing = map.get(base + 'recurrence-templates/{templateId}/occurrences')
    assert(listing, 'occurrence listing route')
    const page = resolve(listing.responses['200'].content['application/json'].schema)
    const row = resolve(page.properties.occurrences.items)
    for (const name of ['id', 'templateVersion', 'index', 'issuedOn', 'dueOn', 'status', 'obligationId', 'blockedReason']) {
      assert(row.properties?.[name] && row.required.includes(name), 'occurrence lacks ' + name)
    }
    assert(accepts(row.properties.obligationId, null) && accepts(row.properties.blockedReason, null),
      'pending occurrences have no obligation or reason')
    assert(!accepts(row.properties.status, null), 'occurrence status is never null')
    for (const forbidden of ['operationKey', 'journalId', 'payment', 'fiscalAuthorization']) {
      assert(!row.properties[forbidden], 'occurrence must not copy ' + forbidden)
    }
    for (const action of ['pause', 'resume', 'stop']) {
      assert(map.get(post + 'recurrence-templates/{templateId}/' + action), 'recurrence ' + action + ' route')
    }
  }
  assertRecurrenceGeneration(operations)
  // Deliberate stale-spec negative check: a specification generated before the approval
  // bound the previewed dates must be rejected.
  const staleRecurrence = new Map(operations)
  const staleApproval = structuredClone(operations.get(post + 'obligations/{obligationId}/recurrence-templates'))
  delete staleApproval.requestBody.content['application/json'].schema.properties.approvedIssuedOn
  staleRecurrence.set(post + 'obligations/{obligationId}/recurrence-templates', staleApproval)
  assert.throws(() => assertRecurrenceGeneration(staleRecurrence), /approval lacks approvedIssuedOn/)
  const staleStop = new Map(operations)
  staleStop.delete(post + 'recurrence-templates/{templateId}/stop')
  assert.throws(() => assertRecurrenceGeneration(staleStop), /recurrence stop route/)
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
  // Idempotent allocation retry (#378). A spec generated before the optional
  // key and replay flag existed must fail with an explicit stale-spec message.
  {
    const allocate = operations.get(post + 'invoices/{invoiceId}/allocations')
    assert(allocate, 'stale OpenAPI spec: invoices/{invoiceId}/allocations is missing; regenerate it with the official nextcloud/openapi-extractor')
    const requestBody = allocate.requestBody.content['application/json'].schema
    assert(requestBody.properties?.operationKey,
      'stale OpenAPI spec: allocation request lacks operationKey; regenerate it with the official nextcloud/openapi-extractor')
    assert(!(requestBody.required ?? []).includes('operationKey'), 'allocation operationKey stays optional for existing clients')
    assert.equal(requestBody.properties.operationKey.type, 'string')
    for (const code of ['200', '201']) {
      assert(allocate.responses[code],
        'stale OpenAPI spec: allocation does not document ' + code + '; regenerate it with the official nextcloud/openapi-extractor')
      const body = allocate.responses[code].content['application/json'].schema
      assert(body.properties?.replayed && body.required.includes('replayed'),
        'stale OpenAPI spec: allocation response ' + code + ' lacks replayed; regenerate it with the official nextcloud/openapi-extractor')
      assert.equal(body.properties.replayed.type, 'boolean')
    }
    assert(allocate.responses['409'], 'allocation documents 409 (idempotency_conflict)')
  }
  assert.equal(schemaOf(post + 'invoices/{invoiceId}/issue').properties.isFiscalDocument.type, 'boolean')
  // Commercial cancellation contract. A spec generated before the typed route
  // existed must fail here with an explicit stale-spec message, never pass.
  const cancelOperation = operations.get(post + 'invoices/{invoiceId}/cancel')
  assert(cancelOperation, 'stale OpenAPI spec: invoices/{invoiceId}/cancel is missing; regenerate it with the official nextcloud/openapi-extractor')
  assert(cancelOperation.responses['200'] && !cancelOperation.responses['201'], 'cancel answers 200')
  for (const code of ['401', '403', '404', '409', '422']) {
    assert(cancelOperation.responses[code], 'cancel documents ' + code)
  }
  const cancelled = schemaOf(post + 'invoices/{invoiceId}/cancel')
  assert.equal(cancelled.properties.fiscalCancellation.type, 'boolean')
  assert.equal(cancelled.properties.status.enum?.[0] ?? cancelled.properties.status.const, 'cancelled')
  assert.equal(cancelled.properties.obligationStatus.enum?.[0] ?? cancelled.properties.obligationStatus.const, 'cancelled')
  assert.equal(cancelled.properties.version.type, 'integer')
  assert.equal(cancelled.properties.reason.type, 'string')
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
    // An untaxed invoice line from the actual UI sends taxRuleId: null.
    // The official extractor warns but preserves this valid optional nullable
    // shape. Do not change the other two inputs in this focused correction.
    assert.equal(accepts(lineInput[field], null), field === 'taxRuleId', 'line input ' + field + ' null contract')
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
  console.log('Strict native OpenAPI group: 29 invoice, obligation, settlement, payment, recurrence (preview, generation lifecycle) and tax-rule operations verified')
}

{
  const native = native30.standard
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
  const batch = native.paths[base + 'reconciliation-matches/batch'].post
  assert(batch, 'batch reconciliation confirmation is extracted from controller metadata')
  for (const status of ['200', '401', '403', '404', '422']) assert(batch.responses[status], 'batch ' + status)
  const batchRequest = batch.requestBody.content['application/json'].schema
  assert.equal(batchRequest.properties.pairs.type, 'array')
  assert.deepEqual(batchRequest.properties.pairs.items.required.sort(), ['journalId', 'transactionId'])
  const batchResult = jsonSchema(base + 'reconciliation-matches/batch', 'post', '200')
  assert.deepEqual(batchResult.properties.contractVersion.enum, [1])
  const batchOutcomes = batchResult.properties.results.items.properties.outcome.enum
  for (const outcome of ['matched', 'already_matched_by_this_request', 'stale', 'ambiguous', 'no_candidate',
    'wrong_account', 'wrong_currency', 'wrong_amount', 'foreign_workspace', 'reversed', 'closed_period',
    'denied', 'competing_claim', 'unknown_commit', 'not_attempted']) assert(batchOutcomes.includes(outcome), 'batch outcome ' + outcome)
  assert(batchResult.properties.summary.properties.unverified, 'batch summary counts unverified rows')
  const mcp = native.paths['/index.php/apps/librefinance/api/mcp'].post
  assert(mcp.parameters.some(p => p.name === 'mcp-protocol-version' && p.description.includes('2025-06-18')))
  assert(mcp.parameters.some(p => p.name === 'origin'))
  assert(mcp.parameters.some(p => p.name === 'content-length'))
  assert(!mcp.responses['202'].content, 'MCP notifications have no response body')
  for (const status of ['200', '400', '403', '404', '413']) assert(mcp.responses[status].content['application/json'])
  const mcpOk = jsonSchema('/index.php/apps/librefinance/api/mcp', 'post', '200')
  const mcpOkBranches = mcpOk.oneOf ?? mcpOk.anyOf
  assert.equal(mcpOkBranches.length, 2, 'MCP 200 is exactly a result or an error message')
  for (const branch of mcpOkBranches) assert.deepEqual(branch.properties.jsonrpc.enum, ['2.0'])
  assert(mcpOkBranches.some(b => b.required.includes('result') && !b.required.includes('error')))
  assert(mcpOkBranches.some(b => b.required.includes('error') && !b.required.includes('result')))
  assert.deepEqual(jsonSchema('/index.php/apps/librefinance/api/mcp', 'post', '404').properties.jsonrpc.enum, ['2.0'])
  assert.equal(mcp.requestBody.required, true, 'MCP request body is required')
  const mcpRequest = mcp.requestBody.content['application/json'].schema
  assert(mcpRequest.required.includes('jsonrpc') && mcpRequest.required.includes('method'),
    'MCP request requires jsonrpc and method')
  assert(!mcpRequest.required.includes('id') && !mcpRequest.required.includes('params'),
    'MCP id and params stay optional')
  console.log('Strict native AI, reconciliation and MCP metadata verified; remaining schema-expression gaps are tracked in docs/OPENAPI.md')
}
{
  // Import source registry (#331): typed, read-only provider discovery and bounded preview.
  // A stale generated specification is already rejected by generateNative (byte comparison).
  const native = native30.standard
  const base = '/index.php/apps/librefinance/api/spaces/{spaceId}/import-sources'
  const list = native.paths[base]?.get
  const start = native.paths[base + '/{sourceId}/preview']?.post
  assert(list && start, 'import source operations are extracted from the controller metadata')
  assert(!native.paths[base].post && !native.paths[base].put && !native.paths[base].delete,
    'provider listing is read-only; no provider can write destination data')
  for (const status of ['200', '401', '403', '404']) assert(list.responses[status], 'list ' + status)
  for (const status of ['200', '401', '403', '404', '409', '422']) assert(start.responses[status], 'preview ' + status)
  const schema = (operation, status) => operation.responses[status].content['application/json'].schema
  const resolved = schema => schema.$ref
    ? native.components.schemas[schema.$ref.split('/').pop()] : schema
  const provider = resolved(resolved(schema(list, '200')).properties.providers.items)
  assert.deepEqual(provider.properties.status.enum,
    ['available', 'disabled', 'incompatible', 'unauthorized', 'duplicate', 'invalid'])
  assert(!Object.keys(provider.properties).some(name => /write|grant|credential|url/i.test(name)),
    'a provider descriptor has no write grant, credential or URL field')
  const preview = resolved(schema(start, '200'))
  assert.equal(preview.properties.readOnly.type, 'boolean')
  assert(preview.required.includes('limits') && preview.required.includes('complete'))
  console.log('Strict native import source registry contract verified')
}
{
  // Historical relationship preview (#360): typed, read-only, no write side effects.
  const native = native30.standard
  const path = '/index.php/apps/librefinance/api/spaces/{spaceId}/historical-relationships'
  const assertRelationshipPreview = paths => {
    const operation = paths[path]?.post
    assert(operation, 'historical relationship operation is extracted from the controller metadata')
    assert(!paths[path].get && !paths[path].put && !paths[path].delete, 'preview is POST only')
    for (const status of ['200', '401', '403', '404', '422']) assert(operation.responses[status], 'relationships ' + status)
    const resolved = schema => schema.$ref ? native.components.schemas[schema.$ref.split('/').pop()] : schema
    const plan = resolved(operation.responses['200'].content['application/json'].schema)
    for (const field of ['readOnly', 'postingCreated', 'paymentCreated', 'reconciliationCreated', 'sourceActivated']) {
      assert.equal(plan.properties[field].type, 'boolean', field)
    }
    const total = resolved(resolved(plan.properties.controlTotals).items)
    for (const field of ['inflowMinor', 'outflowMinor', 'netMinor']) {
      assert.equal(total.properties[field].type, 'string', 'exact minor units: ' + field)
    }
    // A settlement row carries allocation null and a document an object: the schema
    // must be a directly typed nullable object, not a nullable allOf wrapper.
    const item = resolved(resolved(plan.properties.items).items)
    const allocation = item.properties.allocation
    assert.equal(allocation.type, 'object', 'allocation is a typed object')
    assert.equal(allocation.nullable, true, 'allocation accepts null')
    assert(!allocation.allOf, 'allocation is not a nullable allOf wrapper')
    for (const field of ['state', 'allocatedMinor', 'remainingMinor', 'settlementIds']) {
      assert(allocation.properties[field], 'allocation ' + field)
    }
  }
  assertRelationshipPreview(native.paths)
  // Deliberate stale-spec negative check: a specification without the operation is rejected.
  const stale = structuredClone(native.paths)
  delete stale[path]
  assert.throws(() => assertRelationshipPreview(stale), /historical relationship operation is extracted/)
  console.log('Strict native historical relationship preview contract verified')
}
{
  // Source-instance binding (#368): typed confirmation that writes only the binding.
  const native = native30.standard
  const path = '/index.php/apps/librefinance/api/spaces/{spaceId}/source-bindings'
  const assertBinding = paths => {
    const operation = paths[path]?.post
    assert(operation, 'source binding operation is extracted from the controller metadata')
    assert(!paths[path].get && !paths[path].put && !paths[path].delete, 'binding confirmation is POST only')
    for (const status of ['200', '401', '403', '404', '409', '422']) assert(operation.responses[status], 'binding ' + status)
    const resolved = schema => schema.$ref ? native.components.schemas[schema.$ref.split('/').pop()] : schema
    const binding = resolved(operation.responses['200'].content['application/json'].schema)
    for (const field of ['journalCreated', 'paymentCreated', 'reconciliationCreated', 'settlementCreated', 'recordsRewritten', 'created']) {
      assert.equal(binding.properties[field].type, 'boolean', field)
    }
    assert.equal(binding.properties.revision.type, 'integer')
    assert.equal(binding.properties.instanceId.type, 'string')
  }
  assertBinding(native.paths)
  const stale = structuredClone(native.paths)
  delete stale[path]
  assert.throws(() => assertBinding(stale), /source binding operation is extracted/)
  console.log('Strict native source binding contract verified')
}
