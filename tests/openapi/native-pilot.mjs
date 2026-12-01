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
const work = mkdtempSync(join(tmpdir(), 'librefinance-openapi-'))
try {
  for (const file of ['appinfo/info.xml', 'lib/Controller/ApiController.php',
    'lib/Controller/RateHistoryController.php', 'lib/ResponseDefinitions.php']) {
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
  const operations = Object.entries(native.paths).flatMap(([path, item]) =>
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
