// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test, mock } from 'node:test'
import assert from 'node:assert/strict'
import { debounced, SEARCH_DELAY_MS } from '../../src/searchDelay.js'

test('a search runs once, with the last text, after the user stops typing', () => {
  mock.timers.enable({ apis: ['setTimeout'] })
  try {
    const calls = []
    const search = debounced(text => calls.push(text))
    for (const text of ['c', 'co', 'coo', 'coop']) {
      search.schedule(text)
      mock.timers.tick(SEARCH_DELAY_MS - 1)
    }
    assert.deepEqual(calls, [])
    mock.timers.tick(1)
    assert.deepEqual(calls, ['coop'])
  } finally {
    mock.timers.reset()
  }
})

test('Enter searches now and a cleared field drops the pending search', () => {
  mock.timers.enable({ apis: ['setTimeout'] })
  try {
    const calls = []
    const search = debounced(text => calls.push(text))
    search.schedule('nf')
    search.flush()
    assert.deepEqual(calls, ['nf'])
    search.schedule('nfs')
    search.cancel()
    mock.timers.tick(SEARCH_DELAY_MS * 2)
    assert.deepEqual(calls, ['nf'])
    search.flush()
    assert.deepEqual(calls, ['nf'])
  } finally {
    mock.timers.reset()
  }
})

test('the wait is long enough for a person typing between keys', () => {
  assert.ok(SEARCH_DELAY_MS >= 400)
})
