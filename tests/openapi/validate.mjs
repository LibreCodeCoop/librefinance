// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import assert from 'node:assert/strict'
import Parser from '@apidevtools/swagger-parser'

const spec = await Parser.validate('./openapi-full.json')
// Nextcloud discovers this app's specification at its installed root.
const { readFile } = await import('node:fs/promises')
const manifest = await readFile('./appinfo/info.xml', 'utf8')
const appId = manifest.match(/<id>([^<]+)<\/id>/)?.[1]
assert.equal(spec.info.title, appId + '-full')
assert.equal(spec.openapi, '3.0.3')
const api = '/index.php/apps/librefinance/api'
if (Object.keys(spec.paths).some(path => !path.startsWith(api + '/'))) {
  throw new Error('Core OpenAPI must not publish optional app routes')
}
const operations = []
for (const [path, methods] of Object.entries(spec.paths)) {
  for (const [method, operation] of Object.entries(methods)) {
    if (!['get', 'post', 'put', 'patch', 'delete'].includes(method)) continue
    if (!operation.operationId || !operation.responses || !operation.security?.length) {
      throw new Error('OpenAPI operation lacks required security/response data: ' + method + ' ' + path)
    }
    const pathNames = [...path.matchAll(/\{([^}]+)\}/g)].map(match => match[1])
    for (const name of pathNames) {
      if (!operation.parameters?.some(param => param.name === name && param.in === 'path'
        && param.required === true)) {
        throw new Error('OpenAPI path variable is undocumented: ' + method + ' ' + path)
      }
    }
    operations.push(operation.operationId)
  }
}
if (new Set(operations).size !== operations.length || operations.length < 49) {
  throw new Error('Duplicate or missing OpenAPI operation IDs')
}
const mcp = spec.paths['/index.php/apps/librefinance/api/mcp']?.post
if (!mcp?.description?.includes('no tool mutation')
  || !mcp.parameters.some(parameter => parameter.name.toLowerCase() === 'mcp-protocol-version'
    && parameter.description.includes('2025-06-18'))) {
  throw new Error('MCP read-only contract or protocol header missing')
}
const ai = spec.paths['/index.php/apps/librefinance/api/spaces/{spaceId}/ai/analyze']?.post
if (JSON.stringify(ai?.requestBody?.content?.['application/json']?.schema?.properties?.consent?.enum) !== '[true]') {
  throw new Error('Explicit consent is missing from Nextcloud AI API schema')
}
const schemaChecks = [
  ['/index.php/apps/librefinance/api/spaces', 'get', 'SpaceList'],
  ['/index.php/apps/librefinance/api/spaces/archived', 'get', 'ArchivedSpaceList'],
  ['/index.php/apps/librefinance/api/saas/v1/environments/{environmentId}/workspaces', 'get', 'SaasWorkspaceList'],
  ['/index.php/apps/librefinance/api/spaces/{spaceId}/accounts', 'get', 'AccountList'],
  ['/index.php/apps/librefinance/api/spaces/{spaceId}/journals', 'post', 'JournalPosted'],
  ['/index.php/apps/librefinance/api/spaces/{spaceId}/ai/preview', 'get', 'AiPreview'],
  ['/index.php/apps/librefinance/api/spaces/{spaceId}/ai/analyze', 'post', 'AiTaskQueued'],
  ['/index.php/apps/librefinance/api/mcp', 'post', 'McpErrorMessage'],
  ['/index.php/apps/librefinance/api/mcp', 'post', 'McpResultMessage'],
  ['/index.php/apps/librefinance/api/spaces/{spaceId}/profit-loss', 'get', 'ReportProfitLoss'],
  ['/index.php/apps/librefinance/api/spaces/{spaceId}/cash-flow', 'get', 'ReportCashFlow'],
]
for (const [path, method, name] of schemaChecks) {
  const op = spec.paths[path]?.[method]
  // The OpenAPI Parser dereferences $ref during validate(); compare the
  // expanded structural contract rather than expecting a retained $ref.
  const expected = spec.components.schemas[name]
  const response = Object.values(op?.responses || {}).find(item => {
    const root = item?.content?.['application/json']?.schema
    // A oneOf/anyOf response (MCP result or error) satisfies the contract
    // when any alternative carries every required field of the named schema.
    return [root, ...(root?.oneOf ?? []), ...(root?.anyOf ?? [])].some(actual =>
      actual && expected?.required?.length
      && expected.required.every(field => actual.required?.includes(field)
        && actual.properties?.[field] !== undefined))
  })
  if (!response) {
    throw new Error('Missing typed output contract for ' + method + ' ' + path)
  }
}
for (const [path, field] of [
  ['/index.php/apps/librefinance/api/spaces', 'spaces'],
  ['/index.php/apps/librefinance/api/spaces/archived', 'spaces'],
  ['/index.php/apps/librefinance/api/saas/v1/environments/{environmentId}/workspaces', 'workspaces'],
  ['/index.php/apps/librefinance/api/spaces/{spaceId}/accounts', 'accounts'],
]) {
  const item = spec.paths[path]?.get?.responses?.['200']?.content?.['application/json']
    ?.schema?.properties?.[field]?.items
  if (!item || !['currency', 'currencyPrecision', 'currencyMetadataVersion']
    .every(key => item.required?.includes(key))
    || !(item.properties.currencyPrecision.type === 'integer' && item.properties.currencyPrecision.nullable === true)) {
    throw new Error('Missing explicit nullable currency metadata in ' + path)
  }
}
const previewHash = ai?.requestBody?.content?.['application/json']?.schema
  ?.properties?.previewHash
// The official extractor does not express fixed-length hexadecimal strings.
// Keep the constraint in the source description and verify enforcement in
// tests/integration/mcp-ai.php; do not rewrite the generated specification.
assert.equal(previewHash?.type, 'string')
assert.match(previewHash.description, /64-character lowercase hexadecimal/)
const mcpBody = mcp.requestBody?.content?.['application/json']?.schema?.properties
assert.deepEqual(Object.keys(mcpBody ?? {}).sort(), ['id', 'jsonrpc', 'method', 'params'])
assert.deepEqual(mcpBody.jsonrpc.enum, ['2.0'])
const idTypes = (mcpBody.id.oneOf ?? mcpBody.id.anyOf ?? [mcpBody.id])
  .map(schema => schema.type)
assert(idTypes.includes('string') && idTypes.includes('integer'),
  'MCP protocol requires both JSON-RPC string and integer IDs')
const isNullBranch = schema => schema.nullable === true
  || (Array.isArray(schema.type) && schema.type.includes('null'))
const requestBranches = mcpBody.id.oneOf ?? mcpBody.id.anyOf ?? [mcpBody.id]
assert(requestBranches.some(isNullBranch),
  'MCP request null ID must be carried by a typed alternative, not only the wrapper')
const mcpOk = mcp.responses?.['200']?.content?.['application/json']?.schema
const mcpOkBranches = mcpOk?.oneOf ?? mcpOk?.anyOf ?? []
assert.equal(mcpOkBranches.length, 2, 'MCP 200 is a oneOf of result and error messages')
const resultMessage = spec.components.schemas.McpResultMessage
const errorMessage = spec.components.schemas.McpErrorMessage
assert(resultMessage?.required?.includes('result') && !Object.hasOwn(resultMessage.properties, 'error'))
assert(errorMessage?.required?.includes('error') && !Object.hasOwn(errorMessage.properties, 'result'))
const responseId = resultMessage?.properties?.id
const responseBranches = responseId?.oneOf ?? responseId?.anyOf ?? [responseId]
assert(responseBranches.some(schema => schema.type === 'string')
  && responseBranches.some(schema => schema.type === 'integer'),
'MCP response IDs keep string and integer alternatives')
assert(responseId?.nullable === true
  || responseBranches.some(schema => schema.nullable === true
    || (Array.isArray(schema.type) && schema.type.includes('null'))),
'MCP error responses must accept a null JSON-RPC ID')
assert(responseBranches.some(schema => schema.nullable === true
  || (Array.isArray(schema.type) && schema.type.includes('null'))),
'MCP null ID must be carried by a typed alternative, not only the wrapper')
for (const path of [
  api + '/spaces/{spaceId}/fiscal-years/{yearId}',
  api + '/spaces/{spaceId}/fiscal-periods/{periodId}',
]) {
  const revision = spec.paths[path]?.delete?.parameters?.find(p => p.name === 'expectedRevision')
  assert.equal(revision?.required, true, path + ': revision is required')
  assert.equal(revision.schema.type, 'integer')
  assert(!Object.hasOwn(revision.schema, 'default'), path + ': no successful default revision')
}
for (const [route, method] of [
  ['/spaces/{spaceId}/dimensions/{definitionId}/values', 'post'],
  ['/spaces/{spaceId}/dimension-values/{valueId}', 'put'],
]) {
  const input = spec.paths[api + route][method].requestBody.content['application/json'].schema
  const parent = input.properties.parentId
  // OpenAPI 3.0 requires nullable on the same schema as the explicit type.
  // An outer nullable flag on oneOf does not make its alternatives nullable.
  assert.equal(parent.nullable, undefined, route)
  assert.equal(parent.oneOf.length, 2, route)
  assert.deepEqual(parent.oneOf.find(branch => branch.type === 'integer'),
    { type: 'integer', format: 'int64', nullable: true }, route)
  assert.deepEqual(parent.oneOf.find(branch => branch.type === 'string'),
    { type: 'string' }, route)
  assert(!input.required.includes('parentId'), route + ': omission remains allowed')
}
const aiInput = ai.requestBody.content['application/json'].schema
for (const field of ['consent', 'previewHash']) {
  assert(aiInput.required.includes(field), field + ': required input')
  assert(!Object.hasOwn(aiInput.properties[field], 'default'))
}
const date = spec.paths[api + '/spaces/{spaceId}/fiscal-periods/lookup'].get.parameters.find(p => p.name === 'date')
assert.equal(date.required, true)
assert(!Object.hasOwn(date.schema, 'default'))
const itemUpdate = spec.paths[api + '/spaces/{spaceId}/items/{itemId}'].put.requestBody.content['application/json'].schema
for (const field of ['unitCode', 'unitLabel', 'salePriceMinor', 'purchasePriceMinor']) {
  assert(!itemUpdate.required.includes(field), field + ': optional update')
  assert(!Object.hasOwn(itemUpdate.properties[field], 'default'), field + ': no implicit clear')
  assert.equal(itemUpdate.properties[field].nullable, true, field + ': explicit clear')
}
const parentUpdate = spec.paths[api + '/spaces/{spaceId}/dimension-values/{valueId}'].put.requestBody.content['application/json'].schema
assert(!Object.hasOwn(parentUpdate.properties.parentId, 'default'))
for (const [route, method] of [['/contacts', 'post'], ['/contacts/{contactId}', 'put']]) {
  const profile = spec.paths[api + '/spaces/{spaceId}' + route][method].requestBody.content['application/json'].schema.properties.profile.additionalProperties
  assert((profile.oneOf ?? profile.anyOf).some(branch => branch.type === 'string' && branch.nullable === true))
  assert((profile.oneOf ?? profile.anyOf).some(branch => branch.type === 'object'))
  assert(!profile.nullable, 'nullable belongs on a typed alternative')
}
const invoiceLine = spec.components.schemas.InvoiceLineInput
assert(!invoiceLine.required.includes('taxRuleId'))
assert.equal(invoiceLine.properties.taxRuleId.type, 'integer')
assert.equal(invoiceLine.properties.taxRuleId.nullable, true)
// Preserve the currency-selection contract integrated by #302. Its
// values come from the server's qualified currency metadata.
const spaceList = spec.paths[api + '/spaces'].get.responses['200'].content['application/json'].schema
assert(spaceList.required.includes('creatableCurrencies'))
const creatable = spaceList.properties.creatableCurrencies
assert.equal(creatable.type, 'array')
assert.deepEqual([...creatable.items.required].sort(), ['code', 'precision'])
assert.equal(creatable.items.properties.code.type, 'string')
assert.equal(creatable.items.properties.precision.type, 'integer')
const ledger = spec.components.schemas.LedgerPage
assert(ledger.required.includes('currency') && ledger.required.includes('currencyPrecision'))
assert.equal(ledger.properties.currency.type, 'string')
assert.equal(ledger.properties.currencyPrecision.type, 'integer')
assert.equal(ledger.properties.account.properties.currency.type, 'string')
assert.equal(ledger.properties.rows.items.properties.currency.type, 'string')
// Deliberate stale-spec self-test. It applies the same checks as the native
// check (byte equality with the committed files and exact route-inventory
// parity) to scratch copies, and proves mutated copies are rejected while
// unmodified copies are accepted. Committed files are never written.
{
  const { mkdtempSync, rmSync, writeFileSync, readFileSync, copyFileSync } = await import('node:fs')
  const { tmpdir } = await import('node:os')
  const { join } = await import('node:path')
  const names = ['openapi.json', 'openapi-administration.json', 'openapi-full.json']
  const verbs = ['get', 'post', 'put', 'patch', 'delete', 'head', 'options', 'trace']
  const keysOf = document => Object.entries(document.paths).flatMap(([path, item]) =>
    verbs.filter(verb => item[verb]).map(verb => verb.toUpperCase() + ' ' + path.replace(/^\/index\.php/, '')))
  const expectedKeys = JSON.parse(readFileSync('tests/ci/routes-expected.json', 'utf8'))
    .librefinance.filter(route => !['librefinance.page.index', 'librefinance.publicquote.show', 'librefinance.publicquote.answer'].includes(route.route))
    .map(route => route.request + ' ' + route.path).sort()
  // Returns the list of problems; empty means the copies are current.
  const staleProblems = directory => {
    const problems = []
    for (const name of names) {
      if (!readFileSync(join(directory, name)).equals(readFileSync(name))) {
        problems.push(name + ': bytes differ from the generated specification')
      }
    }
    const scoped = [...keysOf(JSON.parse(readFileSync(join(directory, names[0]), 'utf8'))),
      ...keysOf(JSON.parse(readFileSync(join(directory, names[1]), 'utf8')))].sort()
    if (JSON.stringify(scoped) !== JSON.stringify(expectedKeys)) problems.push('scoped route inventory mismatch')
    if (JSON.stringify(keysOf(JSON.parse(readFileSync(join(directory, names[2]), 'utf8'))).sort())
      !== JSON.stringify(expectedKeys)) problems.push('full route inventory mismatch')
    return problems
  }
  const scratch = mkdtempSync(join(tmpdir(), 'librefinance-stale-'))
  try {
    for (const name of names) copyFileSync(name, join(scratch, name))
    assert.deepEqual(staleProblems(scratch), [], 'unmodified copies are accepted')

    // One operation removed from the full specification copy.
    const fullPath = join(scratch, 'openapi-full.json')
    const full = JSON.parse(readFileSync(fullPath, 'utf8'))
    const [firstPath, firstItem] = Object.entries(full.paths)[0]
    delete firstItem[verbs.find(verb => firstItem[verb])]
    if (!verbs.some(verb => firstItem[verb])) delete full.paths[firstPath]
    writeFileSync(fullPath, JSON.stringify(full, null, 2) + '\n')
    const operationProblems = staleProblems(scratch)
    assert(operationProblems.some(problem => problem.startsWith('openapi-full.json')), 'removed operation changes bytes')
    assert(operationProblems.includes('full route inventory mismatch'), 'removed operation breaks inventory')
    copyFileSync('openapi-full.json', fullPath)
    assert.deepEqual(staleProblems(scratch), [], 'restored copy is accepted again')

    // One byte changed in the default specification copy.
    const standardPath = join(scratch, 'openapi.json')
    const bytes = readFileSync(standardPath)
    bytes[bytes.length - 1] = bytes[bytes.length - 1] === 0x0a ? 0x20 : 0x0a
    writeFileSync(standardPath, bytes)
    assert(staleProblems(scratch).some(problem => problem.startsWith('openapi.json:')), 'one changed byte is rejected')
  } finally {
    rmSync(scratch, { recursive: true, force: true })
  }
}
console.log('Official OpenAPI 3.0.3 validated:', operations.length, 'operations across',
  Object.keys(spec.paths).length, 'paths,', schemaChecks.length, 'typed output contracts;',
  'stale-spec negative self-test passed')
