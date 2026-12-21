<!-- SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
// Read-only custom field values of a record, labelled by the workspace definitions.
// The values come from the role-scoped record API; the definitions only give labels.
import { computed, inject, onMounted, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import { financeApi } from '../services/api.js'
import { formatLedgerDate } from '../date.js'

const props = defineProps({
  entityKind: { type: String, required: true },
  values: { type: [Object, Array], default: () => ({}) },
})
const w = inject('lfWorkspace')
const fields = ref([])
let generation = 0

async function load() {
  const token = ++generation
  fields.value = []
  if (!props.values || Array.isArray(props.values) || !Object.keys(props.values).length) return
  try {
    const response = await financeApi('librefinance', Number(w.activeId.value),
      '/custom-fields/' + encodeURIComponent(props.entityKind))
    if (token === generation) fields.value = response.fields || []
  } catch { /* labels are optional: values still show by field number */ }
}
const rows = computed(() => {
  const values = props.values
  if (!values || Array.isArray(values)) return []
  return Object.entries(values)
    .filter(([, value]) => value !== null && value !== '')
    .map(([id, value]) => {
      const field = fields.value.find(item => String(item.id) === String(id))
      const text = value === true ? t('librefinance', 'Yes')
        : value === false ? t('librefinance', 'No')
          : field?.type === 'date' ? formatLedgerDate(String(value)) : String(value)
      return { id, label: field?.label || t('librefinance', 'Field #{id}', { id }, { escape: false, sanitize: false }), text }
    })
})
watch([() => w.activeId.value, () => props.entityKind, () => props.values], load)
onMounted(load)
</script>
<template>
  <section v-if="rows.length" data-testid="custom-field-values">
    <h4>{{ t('librefinance', 'Additional information') }}</h4>
    <dl class="lf-invoice-view-grid">
      <div v-for="row in rows" :key="row.id">
        <dt>{{ row.label }}</dt>
        <dd>{{ row.text }}</dd>
      </div>
    </dl>
  </section>
</template>
