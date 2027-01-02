/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import test from 'node:test'
import assert from 'node:assert/strict'
import { PROJECT_LINKS, helpPaths, technicalDetails } from '../../src/about.js'
import { canOpenView, PAGE_NAMES } from '../../src/navigation.js'

const about = { version: '1.2.3', nextcloudVersion: '35.0.4', phpVersion: null, database: null, administrator: false,
  extensions: [{ id: 'librefinance_example', name: 'Example', version: '0.1.0' }],
  support: { name: 'Help desk', url: 'https://help.example.org', email: 'help@example.org', phone: '', notes: '' } }

test('technical details carry versions only, whatever else the server answers', () => {
  const text = technicalDetails({ ...about, uid: 'someone', spaces: ['Synthetic workspace'] }, 'Example Browser/1')
  assert.equal(text, 'LibreFinance: 1.2.3\nlibrefinance_example: 0.1.0\nNextcloud: 35.0.4\nBrowser: Example Browser/1')
})

test('an administrator also copies PHP and the kind of database', () => {
  const text = technicalDetails({ ...about, extensions: [], phpVersion: '8.4.1', database: 'pgsql' })
  assert.equal(text, 'LibreFinance: 1.2.3\nNextcloud: 35.0.4\nPHP: 8.4.1\nDatabase: PostgreSQL')
})

test('security problems never lead to public issues', () => {
  const security = helpPaths().find(path => path.key === 'security')
  assert.match(security.href, /SECURITY\.md$/)
  assert.ok(!security.href.includes('/issues'))
  assert.deepEqual(helpPaths().map(path => path.key), ['usage', 'bug', 'security', 'professional'])
  for (const link of Object.values(PROJECT_LINKS)) assert.match(link, /^https:\/\//)
})

test('the administrator can hide paid services', () => {
  assert.deepEqual(helpPaths({ paidServices: false }).map(path => path.key), ['usage', 'bug', 'security'])
})

test('the page opens for everyone, without a workspace or role', () => {
  assert.equal(canOpenView([], 'about'), true)
  assert.ok(PAGE_NAMES.about)
})
