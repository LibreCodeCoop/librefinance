// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { readdirSync, readFileSync } from 'node:fs'
import { runInNewContext } from 'node:vm'

const read = path => readFileSync(new URL(path, import.meta.url), 'utf8')
const sourceFiles = dir => readdirSync(dir, { withFileTypes: true }).flatMap(entry => entry.isDirectory()
  ? sourceFiles(new URL(entry.name + '/', dir))
  : /\.(vue|js)$/.test(entry.name) ? [new URL(entry.name, dir)] : [])

test('generated Nextcloud browser and PHP catalogs match', () => {
  const catalog = JSON.parse(read('../../l10n/pt_BR.json'))
  let registered
  runInNewContext(read('../../l10n/pt_BR.js'), {
    OC: { L10N: { register: (app, translations, pluralForm) => {
      assert.equal(app, 'librefinance')
      registered = JSON.parse(JSON.stringify({ translations, pluralForm }))
    } } },
  }, { timeout: 1000 })
  assert.deepEqual(registered, catalog)
  assert.ok(Object.keys(catalog.translations).length >= 80)
  // Every source file is checked, so a new screen needs no entry here.
  for (const path of sourceFiles(new URL('../../src/', import.meta.url))) {
    const calls = [...read(path).matchAll(/\bt\('librefinance', '([^']+)'(?=[,)])/g)]
    for (const [, key] of calls) {
      assert.ok(catalog.translations[key], 'Missing Portuguese translation in ' + path.pathname.replace(/.*\/src\//, 'src/') + ': ' + key)
    }
  }
})
