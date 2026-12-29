// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { ref } from 'vue'
import { latestRequest } from '../../src/latestRequest.js'
import { useKeptVisible } from '../../src/composables/useKeptVisible.js'

test('a newer request, or typing again, aborts only the one in progress', () => {
  const request = latestRequest()
  request.stop()
  const first = request.start()
  assert.equal(first.aborted, false)
  const second = request.start()
  assert.equal(first.aborted, true)
  assert.equal(second.aborted, false)
  request.stop()
  assert.equal(second.aborted, true)
  assert.equal(request.start().aborted, false)
})

test('a filter bar stays once shown, until the workspace changes', () => {
  const hasRows = ref(false)
  const workspace = ref(1)
  const shown = useKeptVisible(hasRows, workspace)
  assert.equal(shown.value, false)
  hasRows.value = true
  assert.equal(shown.value, true)
  hasRows.value = false
  assert.equal(shown.value, true)
  workspace.value = 2
  assert.equal(shown.value, false)
})
