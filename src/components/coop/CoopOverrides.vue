<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Production overrides of core cash events and documents (the legacy
// Akaunting custom fields): competence, fixed discount, treatment and the
// contract customer.
import { computed, inject, onBeforeUnmount, onMounted, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import LfSelect from '../LfSelect.vue'
import { coopProductionError, isCompetence } from '../../services/coopProductionApi.js'

const { api, contactName } = inject('lfCoop')
const w = inject('lfWorkspace')
const overrides = ref([])
const busy = ref(false)
const error = ref('')
const success = ref('')
const editing = ref(null)
const removing = ref(null)
let alive = true
const treatments = computed(() => [
  { value: '', label: t('librefinance', 'Default') },
  { value: 'include_pending', label: t('librefinance', 'Include even if unpaid') },
  { value: 'ignore', label: t('librefinance', 'Ignore') },
  { value: 'distinct', label: t('librefinance', 'Distinct money (not a duplicate)') },
])
const kinds = [
  { value: 'event', label: t('librefinance', 'Cash event') },
  { value: 'document', label: t('librefinance', 'Document') },
]
const contactOptions = computed(() => [{ value: '', label: '—' },
  ...w.contacts.value.map(c => ({ value: Number(c.id), label: c.name }))])
const treatmentLabel = value => treatments.value.find(o => o.value === (value ?? ''))?.label ?? value

async function load() {
  busy.value = true
  try {
    const result = await api.overrides()
    if (alive) overrides.value = result.overrides
  } catch (cause) {
    if (alive) error.value = coopProductionError(cause)
  } finally {
    if (alive) busy.value = false
  }
}
function edit(row = null) {
  editing.value = {
    entityKind: row?.entityKind ?? 'event', entityKey: row?.entityKey ?? '', competence: row?.competence ?? '',
    discountPercent: row?.discountPercent ?? '', treatment: row?.treatment ?? '',
    customerContactId: row?.customerContactId ?? '', existing: row !== null,
  }
}
async function act(work, message) {
  if (busy.value) return false
  busy.value = true
  error.value = ''
  success.value = ''
  let ok = false
  try {
    await work()
    success.value = message
    ok = true
  } catch (cause) {
    error.value = coopProductionError(cause)
  } finally {
    busy.value = false
  }
  await load()
  return ok
}
async function save() {
  const f = editing.value
  if (f.competence && !isCompetence(f.competence)) {
    error.value = t('librefinance', 'The competence must be a month in the form YYYY-MM.')
    return
  }
  const body = {
    entityKind: f.entityKind, entityKey: String(f.entityKey).trim(), competence: f.competence || null,
    discountPercent: String(f.discountPercent).trim().replace(',', '.') || null, treatment: f.treatment || null,
    customerContactId: f.customerContactId === '' ? null : Number(f.customerContactId),
  }
  if (await act(() => api.saveOverride(body), t('librefinance', 'Override saved.'))) editing.value = null
}
async function remove() {
  const row = removing.value
  removing.value = null
  await act(() => api.deleteOverride(row.id), t('librefinance', 'Override removed.'))
}
onMounted(load)
onBeforeUnmount(() => { alive = false })
</script>
<template>
  <div data-testid="coop-overrides">
    <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
    <NcNoteCard v-if="success" type="success" role="status">{{ success }}</NcNoteCard>
    <section class="lf-surface">
      <div class="lf-section-heading">
        <h2>{{ t('librefinance', 'Production overrides') }}</h2>
        <NcButton variant="primary" @click="edit()">{{ t('librefinance', 'New override') }}</NcButton>
      </div>
      <p class="lf-muted">{{ t('librefinance', 'Overrides change how an entry counts in the production. Entries read by an approved run cannot change, except to mark distinct money.') }}</p>
      <div v-if="overrides.length" class="lf-table-scroll"><table class="lf-data-table">
        <thead><tr><th>{{ t('librefinance', 'Entry') }}</th><th>{{ t('librefinance', 'Competence') }}</th>
          <th>{{ t('librefinance', 'Fixed discount') }}</th><th>{{ t('librefinance', 'Treatment') }}</th>
          <th>{{ t('librefinance', 'Contract customer') }}</th><th>{{ t('librefinance', 'Changed by') }}</th><th /></tr></thead>
        <tbody><tr v-for="o in overrides" :key="o.id">
          <td>
            <span v-if="o.entityKind === 'document'">{{ t('librefinance', 'Document #{id}', { id: o.entityKey }) }}</span>
            <span v-else class="lf-code">{{ o.entityKey }}</span>
          </td>
          <td>{{ o.competence || '—' }}</td>
          <td>{{ o.discountPercent ? o.discountPercent + ' %' : '—' }}</td>
          <td>{{ o.treatment ? treatmentLabel(o.treatment) : '—' }}</td>
          <td>{{ o.customerContactId ? contactName(o.customerContactId) : '—' }}</td>
          <td>{{ o.updatedBy }}</td>
          <td>
            <NcButton variant="tertiary" @click="edit(o)">{{ t('librefinance', 'Edit') }}</NcButton>
            <NcButton variant="tertiary" @click="removing = o">{{ t('librefinance', 'Remove') }}</NcButton>
          </td>
        </tr></tbody>
      </table></div>
      <NcEmptyContent v-else-if="!busy" :name="t('librefinance', 'No overrides')" />
    </section>
    <NcDialog v-if="editing" :open="true" size="normal" content-classes="lf-finance-dialog-content"
      :name="t('librefinance', 'Production override')" @update:open="$event || (editing = null)">
      <form class="lf-dialog-form" @submit.prevent="save">
        <LfSelect id="lf-coop-override-kind" v-model="editing.entityKind" :options="kinds"
          :disabled="editing.existing" :label="t('librefinance', 'Entry type')" />
        <NcTextField v-model="editing.entityKey" :disabled="editing.existing" required maxlength="64"
          :label="editing.entityKind === 'document' ? t('librefinance', 'Document ID') : t('librefinance', 'Cash event key (alloc:, hist: or journal:)')" />
        <NcTextField v-model="editing.competence" :label="t('librefinance', 'Financial competence (YYYY-MM, optional)')" maxlength="7" />
        <NcTextField v-model="editing.discountPercent" :label="t('librefinance', 'Fixed discount percent (optional)')" inputmode="decimal" />
        <LfSelect id="lf-coop-override-treatment" v-model="editing.treatment" :options="treatments" :label="t('librefinance', 'Treatment')" />
        <LfSelect id="lf-coop-override-customer" v-model="editing.customerContactId" :options="contactOptions" :label="t('librefinance', 'Contract customer')" />
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="editing = null">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton variant="primary" type="submit" :disabled="busy || !String(editing.entityKey).trim()">{{ t('librefinance', 'Save') }}</NcButton>
        </div>
      </form>
    </NcDialog>
    <NcDialog v-if="removing" :open="true" size="small" :name="t('librefinance', 'Remove override')"
      @update:open="$event || (removing = null)">
      <p>{{ t('librefinance', 'The entry will count again by its default rules.') }}</p>
      <div class="lf-form-actions">
        <NcButton variant="tertiary" @click="removing = null">{{ t('librefinance', 'Cancel') }}</NcButton>
        <NcButton variant="error" @click="remove">{{ t('librefinance', 'Remove') }}</NcButton>
      </div>
    </NcDialog>
  </div>
</template>
