<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Worked hours of a competence (legacy "Horas por cooperado" and
// "Apontamentos detalhados"): CSV and Kimai imports, contracted hours per
// customer and the mapping of external customers to LibreFinance contacts.
import { formatInstant } from '../../date.js'
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import LfSelect from '../LfSelect.vue'
import CoopImportErrors from './CoopImportErrors.vue'
import {
  coopProductionError, formatSeconds, hoursSourceLabel, importErrorRows, parseHours,
} from '../../services/coopProductionApi.js'

const props = defineProps({ competence: { type: String, default: '' } })
const { api, routing, contactName } = inject('lfCoop')
const w = inject('lfWorkspace')
const summary = ref(null)
const memberContacts = ref({})
const mappings = ref([])
const busy = ref(false)
const error = ref('')
const success = ref('')
const importErrors = ref([])
const file = ref(null)
const withContracts = ref(true)
const contracts = ref({})
const newContractContact = ref('')
const mapping = ref({ source: 'csv', externalId: '', contactId: '', externalName: '' })
let generation = 0

const contactOptions = computed(() => w.contacts.value.map(c => ({ value: Number(c.id), label: c.name })))
// Customer mappings exist for the CSV and Kimai sources the module offers.
const sourceOptions = computed(() => ['csv', 'kimai'].filter(source => routing.value.hoursSources.includes(source))
  .map(source => ({ value: source, label: hoursSourceLabel(source) })))
const kimaiSource = computed(() => routing.value.hoursSources.includes('kimai'))
const memberName = id => memberContacts.value[id] ? contactName(memberContacts.value[id]) : '#' + id
const contractRows = computed(() => Object.keys(contracts.value).map(Number))

async function load() {
  if (!props.competence) return
  const token = ++generation
  busy.value = true
  error.value = ''
  try {
    const [hours, members, maps] = await Promise.all([
      api.hours(props.competence), api.members(props.competence), api.customerMappings(),
    ])
    if (token !== generation) return
    summary.value = hours
    memberContacts.value = Object.fromEntries(members.members.map(e => [e.member.id, e.member.contactId]))
    mappings.value = maps.mappings
    contracts.value = Object.fromEntries(hours.customers.filter(c => c.contractSource === 'manual')
      .map(c => [c.contactId, formatSeconds(c.contractedSeconds)]))
  } catch (cause) {
    if (token === generation) error.value = coopProductionError(cause)
  } finally {
    if (token === generation) busy.value = false
  }
}
async function act(work, message) {
  if (busy.value) return
  const token = ++generation
  busy.value = true
  error.value = ''
  success.value = ''
  importErrors.value = []
  let ok = false
  try {
    const result = await work()
    if (token !== generation) return
    success.value = typeof message === 'function' ? message(result) : message
    ok = true
  } catch (cause) {
    if (token !== generation) return
    error.value = coopProductionError(cause)
    importErrors.value = importErrorRows(cause)
  } finally {
    if (token === generation) busy.value = false
  }
  if (ok) await load()
}
const imported = result => t('librefinance', '{entries} entries imported, {skipped} skipped, {hours} hours.',
  { entries: result.entryCount, skipped: result.skippedCount, hours: formatSeconds(result.totalSeconds) })
function chooseFile(event) {
  file.value = event.target.files?.[0] ?? null
}
async function importCsv() {
  if (!file.value) return
  const text = await file.value.text()
  await act(() => api.importHoursCsv(props.competence, text), imported)
}
function importKimai() {
  act(() => api.importHoursKimai(props.competence, withContracts.value), imported)
}
function addContract(value) {
  const id = Number(value)
  if (id > 0 && !(id in contracts.value)) contracts.value = { ...contracts.value, [id]: '' }
  newContractContact.value = ''
}
function saveContracts() {
  const list = []
  for (const [contactId, text] of Object.entries(contracts.value)) {
    if (String(text).trim() === '') continue
    const seconds = parseHours(text)
    if (seconds === null) {
      error.value = t('librefinance', 'Enter the hours as h:mm or a decimal number.')
      return
    }
    list.push({ contactId: Number(contactId), seconds })
  }
  act(() => api.saveContracted(props.competence, list), t('librefinance', 'Contracted hours saved.'))
}
function saveMapping() {
  const body = { source: mapping.value.source, externalId: mapping.value.externalId.trim(),
    contactId: Number(mapping.value.contactId), externalName: mapping.value.externalName.trim() || null }
  if (!body.externalId || !(body.contactId > 0)) return
  act(async () => {
    await api.saveCustomerMapping(body)
    mapping.value = { source: body.source, externalId: '', contactId: '', externalName: '' }
  }, t('librefinance', 'Customer mapping saved.'))
}
function removeMapping(row) {
  act(() => api.deleteCustomerMapping(row.id, row.source), t('librefinance', 'Customer mapping removed.'))
}
watch(() => props.competence, load, { immediate: true })
onBeforeUnmount(() => { ++generation })
</script>
<template>
  <div data-testid="coop-hours">
    <NcNoteCard v-if="!competence" type="info">{{ t('librefinance', 'Choose the worked month.') }}</NcNoteCard>
    <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
    <CoopImportErrors :errors="importErrors" />
    <NcNoteCard v-if="success" type="success" role="status">{{ success }}</NcNoteCard>
    <NcNoteCard v-if="summary?.closed" type="info">
      {{ t('librefinance', 'This competence is closed by an approved run: its hours can no longer change.') }}
    </NcNoteCard>

    <section v-if="summary && !summary.closed" class="lf-surface">
      <h2>{{ t('librefinance', 'Import hours') }}</h2>
      <p class="lf-muted">{{ t('librefinance', 'An import replaces the hours of the same source in this competence. Any invalid row refuses the whole file.') }}</p>
      <div class="lf-form-grid">
        <label class="lf-field">
          <span class="lf-field-label">{{ t('librefinance', 'CSV file') }}</span>
          <input type="file" accept=".csv,.txt,text/csv" data-testid="coop-hours-file" @change="chooseFile">
          <span class="lf-muted">{{ t('librefinance', 'Columns: member_id or member_tax_id; customer_contact_id or customer_ref; date or competence; seconds or duration (h:mm).') }}</span>
        </label>
        <div class="lf-form-actions">
          <NcButton :disabled="busy || !file" @click="importCsv">{{ t('librefinance', 'Import CSV') }}</NcButton>
        </div>
        <template v-if="kimaiSource">
          <NcCheckboxRadioSwitch v-model="withContracts" type="checkbox">
            {{ t('librefinance', 'Also import the contracted hours from the Kimai budgets') }}
          </NcCheckboxRadioSwitch>
          <div class="lf-form-actions">
            <NcButton :disabled="busy" @click="importKimai">{{ t('librefinance', 'Import from Kimai') }}</NcButton>
          </div>
        </template>
      </div>
    </section>

    <template v-if="summary">
      <section class="lf-surface">
        <div class="lf-section-heading">
          <h2>{{ t('librefinance', 'Hours per member') }}</h2>
          <strong>{{ t('librefinance', 'Total') }}: {{ formatSeconds(summary.totalSeconds) }}</strong>
        </div>
        <div v-if="summary.members.length" class="lf-table-scroll"><table class="lf-data-table">
          <thead><tr><th>{{ t('librefinance', 'Cooperative member') }}</th><th class="lf-numeric">{{ t('librefinance', 'Hours') }}</th></tr></thead>
          <tbody><tr v-for="m in summary.members" :key="m.memberId">
            <td>{{ memberName(m.memberId) }}</td><td class="lf-numeric">{{ formatSeconds(m.seconds) }}</td>
          </tr></tbody>
        </table></div>
        <NcEmptyContent v-else :name="t('librefinance', 'No hours in this competence')" />
        <h3 v-if="summary.batches.length">{{ t('librefinance', 'Current imports') }}</h3>
        <ul v-if="summary.batches.length">
          <li v-for="b in summary.batches" :key="b.id">
            {{ hoursSourceLabel(b.source) }} · {{ t('librefinance', '{entries} entries, {skipped} skipped, {hours} hours', { entries: b.entryCount, skipped: b.skippedCount, hours: formatSeconds(b.totalSeconds) }) }}
            · {{ b.createdBy }} · {{ formatInstant(b.createdAt) }}
          </li>
        </ul>
      </section>

      <section class="lf-surface">
        <h2>{{ t('librefinance', 'Hours per customer and contract') }}</h2>
        <p class="lf-muted">{{ t('librefinance', 'A manual contract takes precedence over the Kimai budget; leave it empty to use the Kimai contract again.') }}</p>
        <div class="lf-table-scroll"><table class="lf-data-table">
          <thead><tr><th>{{ t('librefinance', 'Customer') }}</th><th class="lf-numeric">{{ t('librefinance', 'Worked') }}</th>
            <th class="lf-numeric">{{ t('librefinance', 'Contracted') }}</th><th>{{ t('librefinance', 'Contract source') }}</th>
            <th>{{ t('librefinance', 'Manual contract (h:mm)') }}</th></tr></thead>
          <tbody>
            <tr v-for="c in summary.customers" :key="c.contactId">
              <td>{{ contactName(c.contactId) }}</td>
              <td class="lf-numeric">{{ formatSeconds(c.seconds) }}</td>
              <td class="lf-numeric">{{ c.contractedSeconds === null ? '—' : formatSeconds(c.contractedSeconds) }}</td>
              <td>{{ hoursSourceLabel(c.contractSource) }}</td>
              <td><input v-model="contracts[c.contactId]" type="text" inputmode="decimal" :disabled="summary.closed"
                :aria-label="t('librefinance', 'Manual contract of {name}', { name: contactName(c.contactId) }, { escape: false, sanitize: false })"></td>
            </tr>
            <tr v-for="id in contractRows.filter(id => !summary.customers.some(c => c.contactId === id))" :key="'n' + id">
              <td>{{ contactName(id) }}</td><td class="lf-numeric">0:00</td><td>—</td><td>—</td>
              <td><input v-model="contracts[id]" type="text" inputmode="decimal"></td>
            </tr>
          </tbody>
        </table></div>
        <div v-if="!summary.closed" class="lf-form-grid">
          <LfSelect id="lf-coop-contract-contact" :model-value="newContractContact" :options="contactOptions"
            :label="t('librefinance', 'Add a customer contract')" @update:model-value="addContract" />
          <div class="lf-form-actions">
            <NcButton variant="primary" :disabled="busy" @click="saveContracts">{{ t('librefinance', 'Save contracted hours') }}</NcButton>
          </div>
        </div>
      </section>

      <section class="lf-surface">
        <h2>{{ t('librefinance', 'Imported hours') }}</h2>
        <div v-if="summary.rows.length" class="lf-table-scroll"><table class="lf-data-table">
          <thead><tr><th>{{ t('librefinance', 'Cooperative member') }}</th><th>{{ t('librefinance', 'Customer') }}</th>
            <th>{{ t('librefinance', 'Source') }}</th><th class="lf-numeric">{{ t('librefinance', 'Entries') }}</th>
            <th class="lf-numeric">{{ t('librefinance', 'Hours') }}</th></tr></thead>
          <tbody><tr v-for="(r, i) in summary.rows" :key="i">
            <td>{{ memberName(r.memberId) }}</td><td>{{ contactName(r.contactId) }}</td>
            <td>{{ hoursSourceLabel(r.source) }}</td><td class="lf-numeric">{{ r.entryCount }}</td>
            <td class="lf-numeric">{{ formatSeconds(r.seconds) }}</td>
          </tr></tbody>
        </table></div>
      </section>
    </template>

    <section class="lf-surface">
      <h2>{{ t('librefinance', 'External customers') }}</h2>
      <p class="lf-muted">{{ t('librefinance', 'Map the customer references of the CSV files and the Kimai customer IDs to LibreFinance contacts.') }}</p>
      <div v-if="mappings.length" class="lf-table-scroll"><table class="lf-data-table">
        <thead><tr><th>{{ t('librefinance', 'Source') }}</th><th>{{ t('librefinance', 'External reference') }}</th>
          <th>{{ t('librefinance', 'External name') }}</th><th>{{ t('librefinance', 'Contact') }}</th><th /></tr></thead>
        <tbody><tr v-for="m in mappings" :key="m.source + ':' + m.id">
          <td>{{ hoursSourceLabel(m.source) }}</td><td class="lf-code">{{ m.externalId }}</td><td>{{ m.externalName || '—' }}</td>
          <td>{{ contactName(m.contactId) }}</td>
          <td><NcButton variant="tertiary" :disabled="busy" @click="removeMapping(m)">{{ t('librefinance', 'Remove') }}</NcButton></td>
        </tr></tbody>
      </table></div>
      <form class="lf-form-grid" @submit.prevent="saveMapping">
        <LfSelect id="lf-coop-mapping-source" v-model="mapping.source" :options="sourceOptions" :label="t('librefinance', 'Source')" />
        <NcTextField v-model="mapping.externalId" :label="t('librefinance', 'External reference')" required maxlength="64" />
        <NcTextField v-model="mapping.externalName" :label="t('librefinance', 'External name')" maxlength="255" />
        <LfSelect id="lf-coop-mapping-contact" v-model="mapping.contactId" :options="contactOptions" :label="t('librefinance', 'Contact')" />
        <div class="lf-form-actions">
          <NcButton type="submit" :disabled="busy || !mapping.externalId.trim() || !mapping.contactId">{{ t('librefinance', 'Save mapping') }}</NcButton>
        </div>
      </form>
    </section>
  </div>
</template>
