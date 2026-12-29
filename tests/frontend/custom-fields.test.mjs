// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { FILTER_ANY, FILTER_NONE, activeValues, clearLineValues, contactDefault, customFieldColumns, fieldApplies,
  fieldFilterOptions, fieldFiltersParam, fieldSections, fieldText, hasLineValues, parseFieldFilters,
  serializeFieldFilters, setFieldFilterParams, valuesOf } from '../../src/customFields.js'

const own = { id: 1, label: 'Project', type: 'text', active: true, ownerApp: null, appliesTo: 'any' }
const moduleField = { id: 7, label: 'Origin', type: 'contact', active: true, ownerApp: 'librefinance_example',
  sectionLabel: 'Example module', help: 'Who asked for it.', appliesTo: 'outflow', defaultFrom: { entity: 'contact', key: 'x', fieldId: 3 } }
const other = { id: 9, label: 'Tier', type: 'select', options: ['Gold'], active: true, ownerApp: 'librefinance_other', sectionLabel: 'Other' }

test('workspace fields come first, then each module under its heading', () => {
  const sections = fieldSections([moduleField, own, other])
  assert.deepEqual(sections.map(section => [section.key, section.label, section.fields.map(field => field.id)]), [
    ['', null, [1]], ['librefinance_example', 'Example module', [7]], ['librefinance_other', 'Other', [9]]])
  assert.equal(fieldSections([{ ...other, sectionLabel: '' }])[0].label, 'librefinance_other')
})

test('a movement field scoped to outflows is offered only where money leaves', () => {
  assert.equal(fieldApplies(moduleField, { direction: 'out' }), true)
  assert.equal(fieldApplies(moduleField, { direction: 'in' }), false)
  assert.equal(fieldApplies(moduleField, { direction: null }), false)
  assert.equal(fieldApplies({ ...moduleField, appliesTo: 'inflow' }, { direction: 'in' }), true)
  assert.equal(fieldApplies(own), true)
  assert.equal(fieldApplies({ ...own, active: false }), false)
})

test('values read as text, and the API empty list is no values', () => {
  assert.equal(fieldText(own, true, { yes: 'Sim' }), 'Sim')
  assert.equal(fieldText(own, false, { no: 'Não' }), 'Não')
  assert.equal(fieldText({ type: 'date' }, '2026-12-01', { formatDate: v => 'd:' + v }), 'd:2026-12-01')
  assert.equal(fieldText(moduleField, 12, { contactName: id => 'C' + id }), 'C12')
  assert.equal(fieldText(own, null), '')
  assert.deepEqual(valuesOf([]), {})
  assert.deepEqual(valuesOf({ 7: 1 }), { 7: 1 })
})

test('the per-item mode is on while some item has a value, and turning it off clears them', () => {
  const lines = [{ customFields: {} }, { customFields: { 7: 12 } }, {}]
  assert.equal(hasLineValues(lines), true)
  clearLineValues(lines, [moduleField])
  assert.deepEqual(lines.map(line => line.customFields), [{ 7: null }, { 7: null }, { 7: null }])
  assert.equal(hasLineValues(lines), false)
})

test('only the values of active fields are sent back', () => {
  const inactive = { ...other, active: false }
  assert.deepEqual(activeValues({ 1: 'a', 7: 3, 9: 'Gold', 44: 'x' }, [own, moduleField, inactive]), { 1: 'a', 7: 3 })
  assert.deepEqual(activeValues([], [own]), {})
  assert.deepEqual(activeValues({ 1: 'a' }, undefined), {})
})

test('a new document takes the default from its contact only when the contact is known', () => {
  assert.equal(contactDefault(moduleField, { id: 5, custom_fields: { 3: 44 } }), 44)
  assert.equal(contactDefault(moduleField, { id: 5, custom_fields: {} }), null)
  assert.equal(contactDefault(moduleField, { id: 5, custom_fields: [] }), undefined)
  assert.equal(contactDefault(moduleField, null), undefined)
  assert.equal(contactDefault(own, { id: 5, custom_fields: { 3: 44 } }), undefined)
})

test('custom field columns are optional and hidden by default', () => {
  assert.deepEqual(customFieldColumns([own, { ...moduleField, active: false }]).map(column => [column.key, column.hidden]),
    [['cf:1', true]])
})

test('filters by custom field survive the address bar and reach the API', () => {
  const text = serializeFieldFilters({ 9: 'Gold, plated', 7: FILTER_ANY, 3: '' })
  assert.equal(text, '7:__any__,9:Gold%2C%20plated')
  assert.deepEqual(parseFieldFilters(text), { 7: FILTER_ANY, 9: 'Gold, plated' })
  assert.equal(fieldFiltersParam('x,0:a,5:%E0%A4%A,7:' + FILTER_NONE), '7:__none__')
  assert.equal(fieldFiltersParam('junk'), undefined)
  const params = new URLSearchParams()
  setFieldFilterParams(params, { 7: '12', 9: FILTER_NONE })
  assert.deepEqual(params.getAll('customField[]'), ['7:12', '9:__none__'])
})

test('choices of a filter follow the field type', () => {
  assert.deepEqual(fieldFilterOptions({ type: 'boolean' }).map(option => option.value), ['true', 'false', FILTER_ANY, FILTER_NONE])
  assert.deepEqual(fieldFilterOptions(other).map(option => option.value), ['Gold', FILTER_ANY, FILTER_NONE])
  assert.deepEqual(fieldFilterOptions(moduleField, { contacts: [{ value: '5', label: 'A' }] }).map(option => option.value),
    ['5', FILTER_ANY, FILTER_NONE])
  assert.deepEqual(fieldFilterOptions(own).map(option => option.value), [FILTER_ANY, FILTER_NONE])
})

test('core screens name no module field: they show whatever fields the server lists', async () => {
  const { readFileSync } = await import('node:fs')
  for (const path of ['views/InvoicesView.vue', 'views/ContactsView.vue', 'components/MovementDetailsDialog.vue',
    'components/InvoiceLinesEditor.vue', 'invoiceLines.js']) {
    const source = readFileSync(new URL('../../src/' + path, import.meta.url), 'utf8')
    assert.doesNotMatch(source, /attributed[_ ]?contact|Attributed customer|attributable/i, path)
  }
  const editor = readFileSync(new URL('../../src/components/InvoiceLinesEditor.vue', import.meta.url), 'utf8')
  assert.match(editor, /data-testid="invoice-lines-fields"/)
  assert.match(editor, /clearLineValues/)
})
