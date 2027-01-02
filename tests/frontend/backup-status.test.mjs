/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { backupKindLabel, backupStateLabel, backupStateType } from '../../src/admin/backupStatus.js'

const states = ['missing', 'failed', 'partial', 'old', 'reported']

test('every state has its own text, and only a recent success is not a warning', () => {
  assert.equal(new Set(states.map(state => backupStateLabel({ state, maxAgeDays: 7 }))).size, states.length)
  assert.deepEqual(states.map(backupStateType), ['warning', 'error', 'warning', 'warning', 'info'])
  assert.notEqual(backupKindLabel('backup'), backupKindLabel('restore-test'))
})

test('no text promises that the data is protected', () => {
  const source = ['../../src/admin/backupStatus.js', '../../src/admin/BackupStatusCard.vue']
    .map(file => readFileSync(new URL(file, import.meta.url), 'utf8').replace(/^\s*(\/\*|\*).*$/gm, '')).join('')
  assert.doesNotMatch(source, /protected|safe\b|secured/i)
})
