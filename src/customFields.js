// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
// Custom fields of the workspace and module fields (fields that an installed module app adds to core
// records, see RegisterModuleFieldsEvent): how forms, details and lists group, offer, show and filter
// them. Core never names a module field; everything follows the definitions the server lists.

export const FILTER_ANY = '__any__'
export const FILTER_NONE = '__none__'

export const isModuleField = field => Boolean(field?.ownerApp)

/**
 * Whether a field is offered on a record: active, and for a movement of the direction its scope
 * names (outflow: money leaves the bank accounts; inflow: money comes in; a transfer is neither).
 */
export function fieldApplies(field, { direction = null } = {}) {
  if (!field?.active) return false
  if (field.appliesTo === 'outflow') return direction === 'out'
  if (field.appliesTo === 'inflow') return direction === 'in'
  return true
}

/**
 * Fields grouped for display: the workspace's own fields first (no heading), then the fields of
 * each module under its section label, in the order the server lists them.
 */
export function fieldSections(fields) {
  const sections = []
  for (const field of fields) {
    const key = field.ownerApp || ''
    let section = sections.find(item => item.key === key)
    if (!section) {
      section = { key, label: key ? (field.sectionLabel || key) : null, fields: [] }
      sections.push(section)
    }
    section.fields.push(field)
  }
  return [...sections.filter(section => !section.key), ...sections.filter(section => section.key)]
}

/** A stored value as text: yes or no, a date, a contact name, or the value itself. */
export function fieldText(field, value, { yes = 'Yes', no = 'No', formatDate = v => v, contactName = id => '#' + id } = {}) {
  if (value === null || value === undefined || value === '') return ''
  if (value === true) return yes
  if (value === false) return no
  if (field?.type === 'date') return formatDate(String(value))
  if (field?.type === 'contact') return contactName(Number(value))
  return String(value)
}

/** The values of a record, which the API gives as a map by field id (or an empty list). */
export const valuesOf = values => (values && !Array.isArray(values) ? values : {})

/**
 * Only the values of active fields: a value of an inactive field (or of a module that was turned
 * off) stays stored on the server and is never sent back.
 */
export function activeValues(values, fields) {
  const active = new Set((fields || []).filter(field => field.active).map(field => String(field.id)))
  return Object.fromEntries(Object.entries(valuesOf(values)).filter(([id]) => active.has(String(id))))
}

/** Whether some item of a document has a value of its own in one of the item fields. */
export function hasLineValues(lines) {
  return lines.some(line => Object.values(valuesOf(line.customFields))
    .some(value => value !== null && value !== '' && value !== undefined))
}

/** Every item field cleared on every item (the per-item mode is turned off). */
export function clearLineValues(lines, fields) {
  for (const line of lines) {
    line.customFields = { ...valuesOf(line.customFields), ...Object.fromEntries(fields.map(field => [String(field.id), null])) }
  }
}

/**
 * The value a field of a new document takes from its contact (defaultFrom), or undefined when the
 * contact or its value is unknown: the server then applies the default itself.
 */
export function contactDefault(field, contact) {
  const source = field?.defaultFrom?.fieldId
  if (!source || !contact || !contact.custom_fields || Array.isArray(contact.custom_fields)) return undefined
  return contact.custom_fields[String(source)] ?? null
}

/** Optional list columns of custom fields, hidden until the user shows them (key cf:<id>). */
export function customFieldColumns(fields) {
  return fields.filter(field => field.active && field.visible !== false)
    .map(field => ({ key: 'cf:' + field.id, label: field.label, hidden: true, class: 'lf-col-clip lf-col-secondary', field }))
}

/** Filters by custom field kept in the address bar as one value: "<id>:<value>" pairs, encoded. */
export function parseFieldFilters(raw) {
  const result = {}
  for (const part of String(raw ?? '').split(',')) {
    const match = /^([1-9]\d{0,9}):(.+)$/.exec(part)
    if (!match) continue
    try {
      const value = decodeURIComponent(match[2])
      if (value && value.length <= 200) result[match[1]] = value
    } catch { /* an undecodable value is not a filter */ }
  }
  return result
}

export function serializeFieldFilters(filters) {
  return Object.entries(filters || {})
    .filter(([, value]) => value !== undefined && value !== null && value !== '')
    .sort(([a], [b]) => Number(a) - Number(b))
    .map(([id, value]) => id + ':' + encodeURIComponent(String(value))).join(',')
}

/** Parser for useUrlFilters: the canonical text, or undefined when nothing valid remains. */
export function fieldFiltersParam(raw) {
  const text = serializeFieldFilters(parseFieldFilters(raw))
  return text || undefined
}

/** Adds the filters to an API query (customField[]=<id>:<value>), at most five like the server. */
export function setFieldFilterParams(params, filters) {
  Object.entries(filters || {}).slice(0, 5).forEach(([id, value]) => params.append('customField[]', id + ':' + value))
}

/** Fields that can be filtered with a list of choices: their choices with "some value" and "no value". */
export function fieldFilterOptions(field, { any = 'Any value', none = 'No value', yes = 'Yes', no = 'No', contacts = [] } = {}) {
  const base = [{ value: FILTER_ANY, label: any }, { value: FILTER_NONE, label: none }]
  if (field.type === 'boolean') return [{ value: 'true', label: yes }, { value: 'false', label: no }, ...base]
  if (field.type === 'select') return [...(field.options || []).map(value => ({ value, label: value })), ...base]
  if (field.type === 'contact') return [...contacts, ...base]
  return base
}
