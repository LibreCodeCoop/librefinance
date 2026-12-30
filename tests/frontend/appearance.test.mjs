// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'

// Only the pure functions: the module also imports browser packages.
const source = readFileSync(new URL('../../src/appearance.js', import.meta.url), 'utf8')
const pure = source.replace(/^import .*$/gm, '').split('function setThemes')[0]
const { appliedThemes, themeAttributes } = await import('data:text/javascript,' + encodeURIComponent(pure))

test('following Nextcloud, an unknown value or an enforced theme changes nothing', () => {
  assert.deepEqual(appliedThemes({ theme: 'nextcloud' }, { nextcloudThemes: ['dark'], moreContrast: true }), [])
  assert.deepEqual(appliedThemes({ theme: 'sepia' }), [])
  assert.deepEqual(appliedThemes({ theme: 'dark', enforced: true }), [])
})

test('light and dark are applied over any ordinary Nextcloud theme', () => {
  assert.deepEqual(appliedThemes({ theme: 'light' }, { nextcloudThemes: ['dark'] }), ['light'])
  assert.deepEqual(appliedThemes({ theme: 'dark' }, { nextcloudThemes: ['default'] }), ['dark'])
})

test('accessibility choices are never lost', () => {
  assert.deepEqual(appliedThemes({ theme: 'light' }, { nextcloudThemes: ['dark-highcontrast'] }), ['light', 'light-highcontrast'])
  assert.deepEqual(appliedThemes({ theme: 'dark' }, { moreContrast: true }), ['dark', 'dark-highcontrast'])
  assert.deepEqual(appliedThemes({ theme: 'dark' }, { nextcloudThemes: ['default', 'reduced-motion'] }), ['dark', 'reduced-motion'])
  assert.deepEqual(appliedThemes({ theme: 'dark' }, { reducedMotion: true }), ['dark', 'reduced-motion'])
})

test('attributes are those of the Nextcloud theme style sheets', () => {
  assert.deepEqual(themeAttributes(['dark', 'dark-highcontrast']),
    { 'data-theme-dark': 'dark', 'data-theme-dark-highcontrast': 'dark-highcontrast' })
})
