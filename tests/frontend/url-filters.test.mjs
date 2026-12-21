// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { nextTick, ref } from 'vue'
import {
  SHELL_URL_PARAMS, isoDate, oneOf, positiveId, readUrlFilters, text, withoutScreenFilters,
  writeUrlFilters,
} from '../../src/urlFilters.js'

const schema = {
  direction: { default: 'all', parse: oneOf(['all', 'in', 'out']) },
  accountId: { default: 0, parse: positiveId },
  search: { default: '', parse: text },
  from: { default: '', parse: isoDate },
}

test('reads only valid filters from an untrusted query string', () => {
  assert.deepEqual(readUrlFilters('?view=finance&spaceId=1&direction=in&accountId=20&search=%20Luz%20&from=2026-12-01', schema),
    { direction: 'in', accountId: 20, search: 'Luz', from: '2026-12-01' })
  assert.deepEqual(readUrlFilters('?direction=sideways&accountId=-1&search=%20%20&from=2026-02-30', schema), {})
  assert.deepEqual(readUrlFilters('?accountId=0&from=26-12-01', schema), {})
  assert.equal(readUrlFilters('?search=' + 'x'.repeat(500), schema).search.length, 120)
  assert.equal(positiveId('99999999999999999'), undefined)
  assert.equal(isoDate('2028-02-29'), '2028-02-29')
  assert.equal(isoDate('2027-02-29'), undefined)
})

test('writes non-default filters and keeps shell parameters', () => {
  const url = new URL('https://cloud.example/apps/librefinance/?spaceId=1&view=finance&direction=out')
  writeUrlFilters(url, schema, { direction: 'all', accountId: 7, search: 'água', from: '' })
  assert.equal(url.searchParams.get('spaceId'), '1')
  assert.equal(url.searchParams.get('view'), 'finance')
  assert.equal(url.searchParams.has('direction'), false)
  assert.equal(url.searchParams.get('accountId'), '7')
  assert.equal(url.searchParams.get('search'), 'água')
  assert.equal(url.searchParams.has('from'), false)
  writeUrlFilters(url, schema, { accountId: 0, search: '' })
  assert.equal(url.search, '?spaceId=1&view=finance')
})

test('a screen schema can never take over the shell parameters', () => {
  for (const key of SHELL_URL_PARAMS) {
    assert.throws(() => readUrlFilters('', { [key]: { parse: text } }), /Reserved/)
  }
})

test('navigating away drops the previous screen filters only', () => {
  const url = withoutScreenFilters(new URL('https://cloud.example/?spaceId=2&view=fields&entity=bill&section=x&status=paid&search=a'))
  assert.equal(url.search, '?spaceId=2&view=fields&entity=bill&section=x')
})

test('the composable restores URL filters, then mirrors changes without new history entries', async () => {
  const calls = []
  const location = new URL('https://cloud.example/apps/librefinance/?spaceId=1&view=finance&direction=in&from=2026-12-01')
  globalThis.window = {
    get location() { return { href: location.href, search: location.search } },
    history: {
      state: null,
      replaceState(_state, _title, path) {
        calls.push(path)
        const next = new URL(path, location.origin)
        location.search = next.search
      },
      pushState() { throw new Error('filters must not add history entries') },
    },
  }
  try {
    const { useUrlFilters } = await import('../../src/composables/useUrlFilters.js')
    const direction = ref('all')
    const period = ref({ from: '', through: '' })
    const search = ref('kept')
    const { fromUrl } = useUrlFilters(schema, {
      direction,
      search,
      from: { get: () => period.value.from, set: value => { period.value = { ...period.value, from: value } } },
    })
    assert.deepEqual(fromUrl, { direction: 'in', from: '2026-12-01' })
    assert.equal(direction.value, 'in')
    assert.equal(period.value.from, '2026-12-01')
    // A remembered value without a URL parameter is written to the URL.
    assert.equal(location.searchParams.get('search'), 'kept')
    direction.value = 'all'
    search.value = ''
    await nextTick()
    assert.equal(location.search, '?spaceId=1&view=finance&from=2026-12-01')
    const disabled = ref('out')
    const before = calls.length
    useUrlFilters(schema, { direction: disabled }, { enabled: () => false })
    disabled.value = 'in'
    await nextTick()
    assert.equal(disabled.value, 'in')
    assert.equal(calls.length, before)
  } finally {
    delete globalThis.window
  }
})
