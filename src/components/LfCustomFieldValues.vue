<!-- SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
// Custom field values of a record, labelled by the workspace definitions: the workspace's fields,
// then the fields of each installed module under its heading, with the module's help behind "(?)".
// The values come from the role-scoped record API; the definitions only give labels. Where the
// record allows it (`editable`), module fields are edited here beside the record, which never
// changes its amounts or postings.
import { computed, inject, onMounted, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import LfContactName from './LfContactName.vue'
import LfCustomFieldInput from './LfCustomFieldInput.vue'
import LfFieldHelp from './LfFieldHelp.vue'
import { financeApi, financeError } from '../services/api.js'
import { loadFieldDefinitions } from '../customFieldDefinitions.js'
import { fieldApplies, fieldSections, fieldText, valuesOf } from '../customFields.js'
import { formatLedgerDate } from '../date.js'

const props = defineProps({
  entityKind: { type: String, required: true },
  values: { type: [Object, Array], default: () => ({}) },
  // With an entity id and `editable`, module fields can be changed here.
  entityId: { type: [Number, String], default: 0 },
  editable: { type: Boolean, default: false },
  // A movement's direction (in, out or null), for the fields of one direction only.
  direction: { type: String, default: null },
  // One line per value, for the items of a document.
  compact: { type: Boolean, default: false },
})
const emit = defineEmits(['saved'])
const w = inject('lfWorkspace')
const fields = ref([])
const draft = ref({})
const saving = ref(false)
const problem = ref('')
let generation = 0

const editing = computed(() => props.editable && Number(props.entityId) > 0)
async function load() {
  const token = ++generation
  const hasValues = Object.keys(valuesOf(props.values)).length > 0
  if (!hasValues && !editing.value) { fields.value = []; return }
  try {
    const list = await loadFieldDefinitions(Number(w.activeId.value), props.entityKind)
    if (token === generation) fields.value = list
  } catch { if (token === generation) fields.value = [] /* labels are optional: values still show by field number */ }
}
watch(() => [props.entityId, props.values], () => {
  draft.value = { ...valuesOf(props.values) }
  problem.value = ''
}, { immediate: true })
const filled = value => value !== null && value !== undefined && value !== ''
const sections = computed(() => {
  const values = valuesOf(props.values)
  const known = new Set(fields.value.map(field => String(field.id)))
  const shown = fields.value.filter(field => (editing.value && field.ownerApp
    && fieldApplies(field, { direction: props.direction })) || filled(values[String(field.id)]))
  // Values of a field the reader has no definition for still show, by field number.
  const unknown = Object.keys(values).filter(id => !known.has(id) && filled(values[id]))
    .map(id => ({ id: Number(id), label: t('librefinance', 'Field #{id}', { id }, { escape: false, sanitize: false }), type: 'text' }))
  return fieldSections([...shown, ...unknown])
})
const text = (field, value) => fieldText(field, value, { yes: t('librefinance', 'Yes'), no: t('librefinance', 'No'),
  formatDate: formatLedgerDate })
const changed = computed(() => Object.fromEntries(fields.value.filter(field => field.ownerApp)
  .map(field => String(field.id))
  .filter(id => (draft.value[id] ?? null) !== (valuesOf(props.values)[id] ?? null))
  .map(id => [id, draft.value[id] ?? null])))
async function save() {
  if (saving.value || !Object.keys(changed.value).length) return
  const spaceId = Number(w.activeId.value)
  saving.value = true
  problem.value = ''
  try {
    const saved = await financeApi('librefinance', spaceId, '/custom-fields/' + encodeURIComponent(props.entityKind)
      + '/values/' + Number(props.entityId), 'PUT', { values: changed.value })
    if (spaceId === Number(w.activeId.value)) emit('saved', valuesOf(saved.customFields))
  } catch (cause) {
    problem.value = financeError(cause)
  } finally {
    saving.value = false
  }
}
watch([() => w.activeId.value, () => props.entityKind, () => props.values, editing], load)
onMounted(load)
</script>
<template>
  <ul v-if="compact && sections.length" class="lf-custom-field-values--compact" data-testid="custom-field-values">
    <template v-for="section in sections" :key="section.key">
      <li v-for="field in section.fields" :key="field.id">
        <span class="lf-muted">{{ field.label }}:</span>
        <LfContactName v-if="field.type === 'contact'" :id="valuesOf(values)[String(field.id)]" />
        <template v-else>{{ text(field, valuesOf(values)[String(field.id)]) }}</template>
      </li>
    </template>
  </ul>
  <div v-else-if="sections.length" data-testid="custom-field-values">
    <section v-for="section in sections" :key="section.key" class="lf-detail-section"
      :data-testid="section.key ? 'module-field-values' : 'workspace-field-values'">
      <h4>{{ section.label || t('librefinance', 'Additional information') }}</h4>
      <form v-if="section.key && editing" class="lf-category-form" @submit.prevent="save">
        <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
        <LfCustomFieldInput v-for="field in section.fields" :id="'lf-module-field-' + entityId + '-' + field.id" :key="field.id"
          :field="field" :model-value="draft[String(field.id)] ?? null" :disabled="saving"
          @update:model-value="value => { draft = { ...draft, [String(field.id)]: value } }" />
        <NcButton type="submit" variant="secondary" :disabled="saving || !Object.keys(changed).length">
          {{ t('librefinance', 'Save') }}
        </NcButton>
      </form>
      <dl v-else class="lf-invoice-view-grid">
        <div v-for="field in section.fields" :key="field.id">
          <dt>{{ field.label }}<LfFieldHelp v-if="field.help && field.ownerApp" :field="field.label" :text="field.help" /></dt>
          <dd>
            <LfContactName v-if="field.type === 'contact'" :id="valuesOf(values)[String(field.id)]" />
            <template v-else>{{ text(field, valuesOf(values)[String(field.id)]) }}</template>
          </dd>
        </div>
      </dl>
    </section>
  </div>
</template>
<style scoped>
.lf-custom-field-values--compact { margin: 4px 0 0; padding: 0; list-style: none; font-size: 13px; }
</style>
