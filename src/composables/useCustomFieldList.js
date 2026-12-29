// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { computed, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import { mdiTagOutline } from '@mdi/js'
import { loadFieldDefinitions } from '../customFieldDefinitions.js'
import { customFieldColumns, fieldFilterOptions, setFieldFilterParams } from '../customFields.js'
import { contactFilterOptions } from '../listFilterOptions.js'

/**
 * The custom fields of a list (workspace and module fields alike): optional columns, hidden until
 * the user shows them, and one filter per field. Filters are kept as { fieldId: value } and go to
 * the API as customField[]=<fieldId>:<value>.
 */
export function useCustomFieldList(w, kinds) {
  const fields = ref([])
  const filters = ref({})
  async function load() {
    const spaceId = Number(w.activeId.value)
    fields.value = []
    if (!spaceId) return
    const lists = await Promise.all(kinds().map(kind => loadFieldDefinitions(spaceId, kind).catch(() => [])))
    if (spaceId !== Number(w.activeId.value)) return
    const seen = new Set()
    fields.value = lists.flat().filter(field => field.active && !seen.has(field.id) && seen.add(field.id)
      && (w.manager.value || (field.visible && field.apiVisible)))
    // A filter by a field the list no longer has (another workspace or kind) is dropped.
    const known = Object.keys(filters.value).filter(id => seen.has(Number(id)))
    if (known.length !== Object.keys(filters.value).length) {
      filters.value = Object.fromEntries(known.map(id => [id, filters.value[id]]))
    }
  }
  watch(() => [w.activeId.value, kinds().join(',')], load, { immediate: true })
  const columns = computed(() => customFieldColumns(fields.value))
  const contactChoices = () => contactFilterOptions(w.contacts.value, 0, w.otherContacts?.value || [],
    w.contactsSince?.value || '').slice(1).map(option => ({ ...option, value: String(option.value) }))
  const descriptors = computed(() => fields.value.map(field => ({
    id: 'cf:' + field.id, label: field.label, icon: mdiTagOutline, type: 'choice',
    searchable: field.type === 'contact', searchLabel: t('librefinance', 'Search contacts'),
    options: [{ value: '', label: t('librefinance', 'All') }, ...fieldFilterOptions(field, {
      any: t('librefinance', 'Any value'), none: t('librefinance', 'No value'),
      yes: t('librefinance', 'Yes'), no: t('librefinance', 'No'),
      contacts: field.type === 'contact' ? contactChoices() : [] })],
    value: filters.value[String(field.id)] ?? '', defaultValue: '' })))
  const active = computed(() => Object.keys(filters.value).length > 0)
  /** Applies a filter of the filter bar; false when the id is not a custom field filter. */
  function update(id, value) {
    const match = /^cf:(\d+)$/.exec(String(id))
    if (!match) return false
    const next = { ...filters.value }
    if (value === '' || value === null || value === undefined) delete next[match[1]]
    else next[match[1]] = String(value)
    filters.value = next
    return true
  }
  function clear() {
    if (active.value) filters.value = {}
  }
  const apply = params => setFieldFilterParams(params, filters.value)
  const value = (field, row) => {
    const values = row?.custom_fields ?? row?.customFields
    return values && !Array.isArray(values) ? values[String(field.id)] ?? null : null
  }
  return { fields, columns, filters, descriptors, active, update, clear, apply, value }
}
