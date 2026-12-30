<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Contacts or catalog items from a CSV spreadsheet and back. The server reads the file; this only shows and asks.
import { computed, inject, ref, watch } from 'vue'
import { generateUrl } from '@nextcloud/router'
import { t, n } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcProgressBar from '@nextcloud/vue/components/NcProgressBar'
import LfSelect from './LfSelect.vue'
import { financeApi, financeError } from '../services/api.js'
import { batches, defaultAction, fileBase64, MAX_BYTES, rowActions, rowProblem, sheetProblem, updateAll } from '../recordImport.js'

const props = defineProps({
  open: { type: Boolean, default: false },
  kind: { type: String, required: true }, // contacts | items
  canImport: { type: Boolean, default: false },
})
const emit = defineEmits(['close', 'changed'])
const w = inject('lfWorkspace')
const PAGE = 20
const contacts = computed(() => props.kind === 'contacts')
const input = ref(null)
const file = ref(null) // { name, base64 }
const preview = ref(null)
const options = ref({ mapping: null, decimal: '', dates: '', defaultKind: '' })
const actions = ref({})
const shown = ref(PAGE)
const busy = ref(false)
const progress = ref(0)
const results = ref(null)
const problem = ref('')
let generation = 0

const exportUrl = template => generateUrl('/apps/librefinance/api/spaces/' + Number(w.activeId.value) + '/record-exports/' + props.kind)
  + (template ? '?template=1' : '')
const labels = computed(() => Object.fromEntries((preview.value?.fields ?? []).map(field => [field.field, field.label])))
// Only what needs a look: new rows are counted, not listed.
const review = computed(() => (preview.value?.rows ?? []).filter(row => row.status !== 'new'))
const updatable = computed(() => review.value.some(row => row.matches.some(match => match.changes.length)))
const planned = computed(() => {
  const counts = { create: 0, update: 0, skip: 0 }
  for (const row of preview.value?.rows ?? []) {
    if (row.status !== 'invalid') counts[(actions.value[row.row] ?? defaultAction(row)).split(':')[0]]++
  }
  return counts
})
const columnChoices = computed(() => [{ value: -1, label: t('librefinance', 'Not in the file') },
  ...(preview.value?.columns ?? []).map((name, index) => ({ value: index, label: name || t('librefinance', 'Column {number}', { number: index + 1 }) }))])
const decimals = [{ value: ',', label: t('librefinance', 'Comma (1.234,56)') }, { value: '.', label: t('librefinance', 'Point (1,234.56)') }]
const dateOrders = [{ value: 'dmy', label: t('librefinance', 'Day, month, year') }, { value: 'mdy', label: t('librefinance', 'Month, day, year') }]
const kinds = computed(() => (contacts.value
  ? [['customer', t('librefinance', 'Customer')], ['vendor', t('librefinance', 'Supplier')], ['both', t('librefinance', 'Customer and supplier')]]
  : [['product', t('librefinance', 'Product')], ['service', t('librefinance', 'Service')]]).map(([value, label]) => ({ value, label })))
const statusText = { duplicate: t('librefinance', 'Looks like an existing record'), imported: t('librefinance', 'Imported before'), invalid: t('librefinance', 'With errors') }
const by = { taxId: t('librefinance', 'same tax ID'), email: t('librefinance', 'same email'), name: t('librefinance', 'same name'), sku: t('librefinance', 'same code') }
const resultText = { created: t('librefinance', 'Row created'), updated: t('librefinance', 'Row updated'), skipped: t('librefinance', 'Row skipped'), rejected: t('librefinance', 'Row rejected') }
const resultCounts = computed(() => Object.keys(resultText).map(key => ({ key, label: resultText[key],
  count: (results.value ?? []).filter(row => row.result === key).length })))

function reset() {
  generation++
  file.value = preview.value = results.value = null
  options.value = { mapping: null, decimal: '', dates: '', defaultKind: '' }
  actions.value = {}
  shown.value = PAGE
  busy.value = false
  progress.value = 0
  problem.value = ''
}
watch(() => [props.open, props.kind, Number(w.activeId.value)], reset)

function fail(error) {
  problem.value = sheetProblem(error?.response?.data?.error) ?? financeError(error)
}
async function read(next = {}) {
  const token = ++generation
  busy.value = true
  problem.value = ''
  try {
    const answer = await financeApi('librefinance', Number(w.activeId.value), '/record-imports/preview', 'POST',
      { kind: props.kind, fileBase64: file.value.base64, ...options.value, ...next })
    if (token !== generation) return
    preview.value = answer
    options.value = { mapping: { ...answer.mapping }, decimal: answer.decimal, dates: answer.dates, defaultKind: answer.defaultKind }
    actions.value = {}
    shown.value = PAGE
  } catch (error) {
    if (token === generation) fail(error)
  } finally {
    if (token === generation) busy.value = false
  }
}
async function pick(event) {
  const chosen = event.target.files?.[0]
  event.target.value = ''
  if (!chosen) return
  reset()
  if (chosen.size > MAX_BYTES) {
    problem.value = sheetProblem('sheet_too_large')
    return
  }
  const token = generation
  const base64 = await fileBase64(chosen)
  if (token !== generation) return
  file.value = { name: chosen.name, base64 }
  await read()
}
function setColumn(field, column) {
  const mapping = Object.fromEntries(Object.entries(options.value.mapping).filter(([key, value]) => key !== field && value !== Number(column)))
  if (Number(column) >= 0) mapping[field] = Number(column)
  read({ mapping })
}
async function save() {
  const token = ++generation
  const spaceId = Number(w.activeId.value)
  const work = batches(preview.value.rows, actions.value)
  const rejected = preview.value.rows.filter(row => row.status === 'invalid')
    .map(row => ({ row: row.row, title: row.title, result: 'rejected', error: row.errors[0].code, field: row.errors[0].field }))
  busy.value = true
  problem.value = ''
  progress.value = 0
  const done = []
  try {
    for (const [index, decisions] of work.entries()) {
      const answer = await financeApi('librefinance', spaceId, '/record-imports', 'POST',
        { kind: props.kind, fileBase64: file.value.base64, sha256: preview.value.sha256, ...options.value, decisions })
      done.push(...answer.results)
      if (token !== generation) return
      progress.value = Math.round((index + 1) * 100 / work.length)
    }
    results.value = [...rejected, ...done].sort((a, b) => a.row - b.row)
  } catch (error) {
    if (token !== generation) return
    fail(error)
    // What was saved stays saved: importing the same file again continues from here.
    if (done.length) problem.value += ' ' + t('librefinance', 'Some rows were already saved. Import the same file again to continue: nothing is created twice.')
  } finally {
    if (token === generation) busy.value = false
    if (done.some(row => ['created', 'updated'].includes(row.result))) emit('changed')
  }
}
const errorLine = error => (labels.value[error.field] ? labels.value[error.field] + ': ' : '') + rowProblem(error.code)
const matchLine = match => t('librefinance', '{name} ({reason})', { name: match.name, reason: by[match.by] }, { escape: false, sanitize: false })
</script>

<template>
  <NcDialog size="large" content-classes="lf-finance-dialog-content" :open="open" :no-close="busy"
    :name="contacts ? t('librefinance', 'Contacts spreadsheet') : t('librefinance', 'Products and services spreadsheet')"
    @update:open="!$event && emit('close')">
    <div class="lf-dialog-form" data-testid="record-import">
      <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>

      <template v-if="results">
        <p role="status" data-testid="record-import-result">
          <span v-for="item in resultCounts" :key="item.key" class="lf-import-count">{{ item.label }}: <strong>{{ item.count }}</strong></span>
        </p>
        <div class="lf-table-scroll lf-import-list">
          <table class="lf-data-table">
            <thead><tr><th>{{ t('librefinance', 'Row') }}</th><th>{{ t('librefinance', 'Name') }}</th><th>{{ t('librefinance', 'Result') }}</th></tr></thead>
            <tbody><tr v-for="row in results" :key="row.row">
              <td>{{ row.row }}</td><td>{{ row.title }}</td>
              <td>{{ resultText[row.result] }}<small v-if="row.error"> · {{ errorLine({ field: row.field, code: row.error }) }}</small></td>
            </tr></tbody>
          </table>
        </div>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="reset">{{ t('librefinance', 'Import another file') }}</NcButton>
          <NcButton variant="primary" @click="emit('close')">{{ t('librefinance', 'Done') }}</NcButton>
        </div>
      </template>

      <template v-else>
        <template v-if="!preview">
          <p>{{ contacts
            ? t('librefinance', 'Bring customers and suppliers from a CSV file, or save the ones you have to a file.')
            : t('librefinance', 'Bring products and services from a CSV file, or save the ones you have to a file.') }}</p>
          <p class="lf-muted">{{ t('librefinance', 'Using Excel or LibreOffice? Save the sheet as CSV first. Format documents and codes as text, so leading zeros are not lost.') }}</p>
          <div class="lf-import-start">
            <NcButton variant="secondary" :href="exportUrl(false)" data-testid="record-export">{{ t('librefinance', 'Export to CSV') }}</NcButton>
            <NcButton v-if="canImport" variant="secondary" :href="exportUrl(true)">{{ t('librefinance', 'Download the template') }}</NcButton>
            <NcButton v-if="canImport" variant="primary" :disabled="busy" @click="input.click()">
              <template v-if="busy" #icon><NcLoadingIcon :size="20" /></template>
              {{ t('librefinance', 'Choose a CSV file') }}
            </NcButton>
          </div>
        </template>

        <template v-else>
          <p><strong>{{ file.name }}</strong> · {{ t('librefinance', 'Nothing was saved yet. Check the rows and confirm.') }}</p>
          <p role="status" data-testid="record-import-totals">
            <span class="lf-import-count">{{ t('librefinance', 'New:') }} <strong>{{ preview.totals.new }}</strong></span>
            <span class="lf-import-count">{{ t('librefinance', 'Look like existing records:') }} <strong>{{ preview.totals.duplicate }}</strong></span>
            <span class="lf-import-count">{{ t('librefinance', 'Imported before:') }} <strong>{{ preview.totals.imported }}</strong></span>
            <span class="lf-import-count">{{ t('librefinance', 'With errors:') }} <strong>{{ preview.totals.invalid }}</strong></span>
          </p>
          <details :open="preview.fields.some(field => field.required && preview.mapping[field.field] === undefined)">
            <summary>{{ t('librefinance', 'Columns and formats') }}</summary>
            <div class="lf-import-fields">
              <LfSelect id="lf-import-decimal" :model-value="options.decimal" :options="decimals" :disabled="busy"
                :label="t('librefinance', 'Decimal separator')" @update:model-value="read({ decimal: $event })" />
              <LfSelect id="lf-import-dates" :model-value="options.dates" :options="dateOrders" :disabled="busy"
                :label="t('librefinance', 'Order of the dates')" @update:model-value="read({ dates: $event })" />
              <LfSelect id="lf-import-kind" :model-value="options.defaultKind" :options="kinds" :disabled="busy"
                :label="t('librefinance', 'Type of rows without one')" @update:model-value="read({ defaultKind: $event })" />
              <LfSelect v-for="field in preview.fields" :id="'lf-import-' + field.field.replace('.', '-')" :key="field.field"
                :model-value="preview.mapping[field.field] ?? -1" :options="columnChoices" :disabled="busy"
                :label="field.required ? t('librefinance', '{field} (required)', { field: field.label }, { escape: false, sanitize: false }) : field.label"
                @update:model-value="setColumn(field.field, $event)" />
            </div>
          </details>
          <template v-if="review.length">
            <div class="lf-section-heading">
              <h3 class="lf-dialog-section-heading">{{ t('librefinance', 'Rows to check') }}</h3>
              <NcButton v-if="updatable" variant="tertiary" :disabled="busy" @click="actions = updateAll(review, actions)">
                {{ t('librefinance', 'Update all look-alikes') }}
              </NcButton>
            </div>
            <ul class="lf-import-list lf-import-rows">
              <li v-for="row in review.slice(0, shown)" :key="row.row" :data-import-row="row.row">
                <div>
                  <strong>{{ t('librefinance', 'Row {number}', { number: row.row }) }}: {{ row.title || '—' }}</strong>
                  <small v-if="row.detail"> · {{ row.detail }}</small>
                  <small class="lf-import-line">{{ statusText[row.status] }}<template v-if="row.matches.length">: {{ row.matches.map(matchLine).join(', ') }}</template></small>
                  <small v-if="row.sameAsRow" class="lf-import-line">{{ t('librefinance', 'Looks like row {number} of the file', { number: row.sameAsRow }) }}</small>
                  <small v-for="error in row.errors" :key="error.field + error.code" class="lf-import-line lf-import-error">{{ errorLine(error) }}</small>
                  <small v-for="match in row.matches.filter(item => (actions[row.row] ?? '') === 'update:' + item.id)" :key="match.id" class="lf-import-line">
                    <span v-for="change in match.changes" :key="change.field" class="lf-import-line">
                      {{ labels[change.field] }}: <del v-if="change.from">{{ change.from }}</del> → {{ change.to }}</span>
                  </small>
                </div>
                <LfSelect v-if="rowActions(row, kind).length > 1" :id="'lf-import-action-' + row.row" hide-label class="lf-import-action"
                  :model-value="actions[row.row] ?? defaultAction(row)" :options="rowActions(row, kind)" :disabled="busy"
                  :label="t('librefinance', 'What to do with row {number}', { number: row.row })"
                  @update:model-value="actions = { ...actions, [row.row]: $event }" />
                <small v-else class="lf-muted">{{ t('librefinance', 'Not imported') }}</small>
              </li>
            </ul>
            <NcButton v-if="review.length > shown" variant="tertiary" @click="shown += PAGE">{{ t('librefinance', 'Show more rows') }}</NcButton>
          </template>
          <NcProgressBar v-if="busy && progress" :value="progress" size="medium" />
          <div class="lf-form-actions">
            <NcButton variant="tertiary" :disabled="busy" @click="reset">{{ t('librefinance', 'Choose another file') }}</NcButton>
            <NcButton variant="primary" :disabled="busy || !(planned.create + planned.update)" data-testid="record-import-confirm" @click="save">
              <template v-if="busy" #icon><NcLoadingIcon :size="20" /></template>
              {{ planned.update
                ? t('librefinance', 'Create {created} and update {updated}', { created: planned.create, updated: planned.update })
                : n('librefinance', 'Create %n record', 'Create %n records', planned.create) }}
            </NcButton>
          </div>
        </template>
      </template>
      <input ref="input" type="file" class="hidden-visually" tabindex="-1" aria-hidden="true" accept=".csv,text/csv"
        data-testid="record-import-file" @change="pick" />
    </div>
  </NcDialog>
</template>

<style scoped>
.lf-import-start { display: flex; flex-wrap: wrap; gap: 8px; }
.lf-import-count { display: inline-block; margin-inline-end: 16px; }
.lf-import-fields { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 12px; margin-block: 12px; }
.lf-import-list { max-height: 420px; overflow: auto; }
.lf-import-rows { display: grid; gap: 8px; margin: 0; padding: 0; list-style: none; }
.lf-import-rows li {
  display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px 16px; overflow-wrap: anywhere;
  padding: 9px 12px; border: 1px solid var(--color-border); border-radius: var(--border-radius-large);
}
.lf-import-rows li > div:first-child { flex: 1 1 260px; min-width: 0; }
.lf-import-action { flex: 0 1 300px; min-width: 0; max-width: 100%; }
.lf-import-action :deep(.v-select), .lf-import-action :deep(select) { min-width: 0; width: 100%; }
.lf-import-list th, .lf-import-list td, [data-testid='record-import-result'] th, [data-testid='record-import-result'] td { padding: 8px 12px 8px 0; text-align: start; }
.lf-import-line { display: block; color: var(--color-text-maxcontrast); }
.lf-import-error { color: var(--color-element-error, var(--color-error-text)); }
</style>
