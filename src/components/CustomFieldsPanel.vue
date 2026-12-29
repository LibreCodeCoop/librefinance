<!-- SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
// The custom fields of a record in its form: the workspace's fields, then the fields of each
// installed module under the module's heading (see customFields.js).
import { computed, inject, onMounted, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import LfCustomFieldInput from './LfCustomFieldInput.vue'
import { financeError } from '../services/api.js'
import { loadFieldDefinitions } from '../customFieldDefinitions.js'
import { contactDefault, fieldApplies, fieldSections } from '../customFields.js'
const props = defineProps({
  entityKind: { type: String, required: true },
  modelValue: { type: Object, default: () => ({}) },
  // A movement's direction (in, out or null), for the fields of one direction only.
  direction: { type: String, default: null },
  // The contact of a new document: module fields that take their default from it are prefilled.
  defaultContact: { type: Object, default: null },
})
const emit = defineEmits(['update:modelValue'])
const w = inject('lfWorkspace')
const fields = ref([])
const error = ref('')
const touched = new Set()
let generation = 0
async function load() {
  const token = ++generation
  fields.value = []
  error.value = ''
  try {
    const list = await loadFieldDefinitions(Number(w.activeId.value), props.entityKind)
    if (token !== generation) return
    // Field values are loaded through the role-scoped entity API. Managers
    // also edit internal metadata; members never receive fields not allowed
    // to them by the service.
    fields.value = list.filter(field => field.active
      && (w.manager.value || (field.visible && field.apiVisible)))
  } catch (e) { if (token === generation) error.value = financeError(e) }
}
const sections = computed(() => fieldSections(fields.value
  .filter(field => fieldApplies(field, { direction: props.direction }))))
function setValue(id, value) {
  touched.add(String(id))
  emit('update:modelValue', { ...props.modelValue, [String(id)]: value })
}
// A new document's contact fills the module fields that name it as their default, until the user
// changes them. An unknown contact (outside the loaded pages) leaves them to the server.
watch(() => [props.defaultContact?.id, fields.value], () => {
  if (!props.defaultContact) return
  const next = { ...props.modelValue }
  let changed = false
  for (const field of fields.value) {
    if (touched.has(String(field.id))) continue
    const value = contactDefault(field, props.defaultContact)
    if (value === undefined || next[String(field.id)] === value) continue
    next[String(field.id)] = value
    changed = true
  }
  if (changed) emit('update:modelValue', next)
})
// A field that no longer applies (the movement changed direction) loses its value.
watch(() => props.direction, () => {
  const stale = fields.value.filter(field => !fieldApplies(field, { direction: props.direction })
    && (props.modelValue[String(field.id)] ?? null) !== null)
  if (stale.length) emit('update:modelValue', { ...props.modelValue, ...Object.fromEntries(stale.map(field => [String(field.id), null])) })
})
watch([() => w.activeId.value, () => props.entityKind], load)
onMounted(load)
</script>
<template>
  <div v-if="sections.length || error" class="lf-custom-fields-panel">
    <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
    <section v-for="section in sections" :key="section.key" class="lf-custom-fields-section"
      :data-testid="section.key ? 'module-fields' : 'custom-fields'">
      <h3>{{ section.label || t('librefinance', 'Additional information') }}</h3>
      <p v-if="!section.key" class="lf-muted">{{ t('librefinance', 'Fields defined for this financial workspace. They do not change accounting calculations.') }}</p>
      <div class="lf-custom-fields-grid">
        <div v-for="field in section.fields" :key="field.id" class="lf-field"
          :class="{ 'lf-custom-wide': field.columnSpan === 12 }">
          <LfCustomFieldInput :id="'lf-extra-' + field.id" :field="field" :model-value="modelValue[String(field.id)] ?? null"
            @update:model-value="setValue(field.id, $event)" />
          <small v-if="w.manager.value && (!field.visible || !field.apiVisible)"
            class="lf-muted">{{ t('librefinance', 'Internal data: only managers can view and fill in this field.') }}</small>
          <small v-if="field.help && !field.ownerApp" class="lf-muted">{{ field.help }}</small>
          <small v-if="['integer','number'].includes(field.type)" class="lf-muted">{{ t('librefinance', 'Use a period as the decimal separator; values are not rounded.') }}</small>
        </div>
      </div>
    </section>
  </div>
</template>
