// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { nextTick, ref } from 'vue'
import {
  MAX_URL_TEXT, SHELL_URL_PARAMS, hasUrlFilters, isoDate, oneOf, positiveId, readUrlFilters, text, withoutScreenFilters,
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
  assert.equal(readUrlFilters('?search=' + 'x'.repeat(MAX_URL_TEXT), schema).search.length, MAX_URL_TEXT)
  assert.deepEqual(readUrlFilters('?search=' + 'x'.repeat(MAX_URL_TEXT + 1), schema), {})
  assert.equal(hasUrlFilters('?view=finance&spaceId=1', schema), false)
  assert.equal(hasUrlFilters('?view=finance&search=', schema), true)
  assert.equal(positiveId('99999999999999999'), undefined)
  assert.equal(isoDate('2028-02-29'), '2028-02-29')
  assert.equal(isoDate('2027-02-29'), undefined)
})

test('a reversed date range from a link is dropped, one-sided ranges stay', () => {
  const ranged = { ...schema, through: { default: '', parse: isoDate } }
  const ranges = [['from', 'through']]
  assert.deepEqual(readUrlFilters('?from=2026-12-31&through=2026-12-01&direction=in', ranged, { ranges }), { direction: 'in' })
  assert.deepEqual(readUrlFilters('?from=2026-12-01&through=2026-12-01', ranged, { ranges }), { from: '2026-12-01', through: '2026-12-01' })
  assert.deepEqual(readUrlFilters('?through=2026-12-01', ranged, { ranges }), { through: '2026-12-01' })
})

test('a search longer than the URL cap is never written truncated', () => {
  const url = new URL('https://cloud.example/?view=accounts&search=old')
  writeUrlFilters(url, schema, { search: 'x'.repeat(MAX_URL_TEXT + 1) })
  assert.equal(url.searchParams.has('search'), false)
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

test('the composable applies a shared URL as the whole list, then mirrors changes without new history entries', async () => {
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
    const { useUrlFilters, urlRevision } = await import('../../src/composables/useUrlFilters.js')
    const direction = ref('all')
    const period = ref({ from: '', through: '' })
    // Remembered by the recipient, but absent from the shared link.
    const search = ref('remembered')
    const { fromUrl } = useUrlFilters(schema, {
      direction,
      search,
      from: { get: () => period.value.from, set: value => { period.value = { ...period.value, from: value } } },
    })
    assert.deepEqual(fromUrl, { direction: 'in', from: '2026-12-01' })
    assert.equal(direction.value, 'in')
    assert.equal(period.value.from, '2026-12-01')
    assert.equal(search.value, '')
    assert.equal(location.search, '?spaceId=1&view=finance&direction=in&from=2026-12-01')
    const revision = urlRevision.value
    direction.value = 'all'
    await nextTick()
    assert.equal(location.search, '?spaceId=1&view=finance&from=2026-12-01')
    assert.equal(urlRevision.value, revision + 1)
    // Without the screen's filters in the URL, remembered values are kept and written.
    location.search = '?spaceId=1&view=finance'
    const kept = ref('kept')
    useUrlFilters(schema, { search: kept })
    assert.equal(kept.value, 'kept')
    assert.equal(location.searchParams.get('search'), 'kept')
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
