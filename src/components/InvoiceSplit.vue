<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, onBeforeUnmount, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import LfSelect from './LfSelect.vue'
import { dimensionPages } from '../dimensionPages.js'
import { splitError, splitParts, splitRemainder } from '../documentSplit.js'
import { financeApi, financeError } from '../services/api.js'

const props = defineProps({ document: { type: Object, required: true } })
const emit = defineEmits(['changed'])
const { activeId, writable, money, parseMoney, amountInput } = inject('lfWorkspace')
const spaceId = Number(activeId.value)
const split = ref(null)
const definitions = ref([])
const definitionId = ref(0)
const values = ref([])
const rows = ref([])
const busy = ref(false)
const error = ref('')
let alive = true
let request = 0

const api = (path, method = 'GET', body) => financeApi('librefinance_invoicing', spaceId, path, method, body)
const core = path => financeApi('librefinance', spaceId, path)
const parse = text => parseMoney(text, props.document)
const rest = computed(() => split.value ? splitRemainder(split.value.totalMinor, rows.value, parse) : null)
const valueOptions = computed(() => values.value.map(value => ({ value: Number(value.id), label: value.label })))
const complete = computed(() => {
  const used = rows.value.filter(row => row.valueId || String(row.amount).trim())
  return used.length ? rest.value === 0 && used.every(row => row.valueId && String(row.amount).trim()) : rest.value !== null
})

async function run(work) {
  busy.value = true
  error.value = ''
  try {
    await work()
  } catch (cause) {
    if (alive) error.value = splitError(cause?.response?.data?.error) || financeError(cause)
  } finally {
    if (alive) busy.value = false
  }
}
const open = event => {
  if (!event.target.open || split.value) return
  run(async () => {
    const read = await api('/invoices/' + props.document.id + '/split')
    const found = await dimensionPages(core, '/dimensions', 'definitions', () => alive)
    if (!alive) return
    split.value = read
    definitions.value = found.filter(d => d.status === 'active')
    const first = read.parts[0]?.definitionId ?? Number(definitions.value[0]?.id ?? 0)
    if (first) await choose(first)
  })
}
async function choose(id) {
  const mine = ++request
  definitionId.value = Number(id)
  const saved = split.value.parts.filter(part => part.definitionId === Number(id))
  const found = await dimensionPages(core, '/dimensions/' + id + '/values', 'values', () => alive && mine === request)
  if (!alive || mine !== request) return
  // A value archived after it was used still shows its name.
  values.value = [...found, ...saved.filter(part => !found.some(value => Number(value.id) === part.valueId))
    .map(part => ({ id: part.valueId, label: part.label }))]
  rows.value = saved.map(part => ({ valueId: part.valueId, amount: amountInput(part.amountMinor, props.document) }))
  if (!rows.value.length) rows.value = [{ valueId: 0, amount: '' }]
}
const add = () => rows.value.push({ valueId: 0, amount: rest.value > 0 ? amountInput(rest.value, props.document) : '' })
const save = () => run(async () => {
  const saved = await api('/invoices/' + props.document.id + '/split', 'PUT', { definitionId: definitionId.value,
    expectedVersion: split.value.version, parts: splitParts(rows.value, parse) })
  if (!alive) return
  split.value = saved
  emit('changed')
})
onBeforeUnmount(() => { alive = false })
</script>

<template>
  <details class="lf-invoice-files" data-testid="invoice-split" @toggle="open">
    <summary>{{ t('librefinance', 'Projects and dimensions') }}</summary>
    <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
    <p v-if="split && !definitions.length" class="lf-muted">{{ t('librefinance', 'Create a dimension, such as Project, in Categories to divide documents.') }}</p>
    <form v-else-if="split && writable" class="lf-dialog-form" @submit.prevent="save">
      <LfSelect id="lf-split-dimension" :model-value="definitionId" :label="t('librefinance', 'Dimension')" :disabled="busy"
        :options="definitions.map(d => ({ value: Number(d.id), label: d.label }))" @update:model-value="id => run(() => choose(id))" />
      <div v-for="(row, i) in rows" :key="i" class="lf-filter-row">
        <LfSelect :id="'lf-split-value-' + i" v-model="row.valueId" :label="t('librefinance', 'Dimension value')" :options="valueOptions" :disabled="busy" />
        <NcTextField v-model="row.amount" inputmode="decimal" :label="t('librefinance', 'Amount')" :disabled="busy" />
        <NcButton variant="tertiary" :disabled="busy" @click="rows.splice(i, 1)">{{ t('librefinance', 'Remove') }}</NcButton>
      </div>
      <p class="lf-muted" role="status">
        {{ rest === null ? t('librefinance', 'Enter valid amounts.') : t('librefinance', 'Left to divide: {amount}', { amount: money(rest, document) }, { escape: false, sanitize: false }) }}
      </p>
      <div class="lf-form-actions">
        <NcButton variant="tertiary" :disabled="busy" @click="add">{{ t('librefinance', 'Add value') }}</NcButton>
        <NcButton variant="secondary" type="submit" data-testid="invoice-split-save" :disabled="busy || !complete">{{ t('librefinance', 'Save') }}</NcButton>
      </div>
    </form>
    <ul v-else-if="split && split.parts.length">
      <li v-for="part in split.parts" :key="part.definitionId + ':' + part.valueId">{{ part.label }}: {{ money(part.amountMinor, document) }}</li>
    </ul>
    <p v-else-if="split" class="lf-muted">{{ t('librefinance', 'Not divided') }}</p>
  </details>
</template>
