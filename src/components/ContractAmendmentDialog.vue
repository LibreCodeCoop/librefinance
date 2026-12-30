<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import InvoiceLinesEditor from './InvoiceLinesEditor.vue'
import LfDateField from './LfDateField.vue'
import LfSelect from './LfSelect.vue'
import { businessToday, formatLedgerDate } from '../date.js'
import { buildInvoiceLinePayload, financeApi } from '../services/api.js'
import { approval, contractError, contractModule, lineForm, percentInput } from '../contracts.js'

const props = defineProps({
  contract: { type: Object, required: true },
  taxes: { type: Array, default: () => [] },
})
const emit = defineEmits(['close', 'saved'])
const w = inject('lfWorkspace')
const spaceId = Number(w.activeId.value)
const route = '/contracts/' + props.contract.id + '/amendments'
const billed = Boolean(props.contract.terms)
const form = ref({
  what: billed ? 'percent' : 'end', effectiveOn: businessToday(), percent: '', indexName: '', reason: '',
  dueDays: props.contract.terms?.dueDays ?? 0, endsOn: props.contract.endsOn || '',
  lines: (props.contract.terms?.lines || []).map(line => lineForm(line, w.amountInput)),
})
const choices = computed(() => [
  ...(billed ? [
    { value: 'percent', label: t('librefinance', 'Adjust the prices by a percentage') },
    { value: 'lines', label: t('librefinance', 'Change the items, prices or payment term') },
  ] : []),
  { value: 'end', label: t('librefinance', 'Change the end date') },
])
const busy = ref(false)
const error = ref('')
const preview = ref(null)
// Approve exactly the terms that produced the reviewed preview.
let reviewed = null

function terms() {
  const f = form.value
  const base = { effectiveOn: f.effectiveOn }
  if (f.what === 'percent') return { ...base, percent: percentInput(f.percent) || f.percent }
  if (f.what === 'end') return { ...base, changeEnd: true, endsOn: f.endsOn || null }
  return { ...base, dueDays: Number(f.dueDays) || 0, lines: f.lines.map(line => buildInvoiceLinePayload(line, {
    parsePrice: w.parseMoney, parseDiscount: value => String(value ?? '').trim() ? w.parseMoney(value) : 0 })) }
}
async function run(work) {
  busy.value = true
  error.value = ''
  try {
    await work()
  } catch (cause) {
    error.value = contractError(cause)
    if (cause?.response?.data?.error === 'preview_changed') preview.value = null
  } finally {
    busy.value = false
  }
}
const review = () => run(async () => {
  const sent = terms()
  preview.value = await financeApi(contractModule, spaceId, route + '/preview', 'POST', sent)
  reviewed = sent
})
const approve = () => run(async () => {
  emit('saved', await financeApi(contractModule, spaceId, route, 'POST', {
    ...reviewed, ...approval(preview.value.changes), expectedVersion: props.contract.version,
    reason: form.value.reason.trim(), indexName: form.value.what === 'percent' ? form.value.indexName.trim() || null : null,
  }))
})
const money = minor => w.money(minor)
</script>

<template>
  <NcDialog open size="large" content-classes="lf-finance-dialog-content" :name="t('librefinance', 'Amend contract')"
    @update:open="!$event && !busy && emit('close')">
    <form v-if="!preview" class="lf-dialog-form" data-testid="contract-amendment" @submit.prevent="review">
      <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
      <NcNoteCard type="info">
        {{ t('librefinance', 'An amendment only changes the periods that have no document yet. Issued invoices and past entries stay as they are.') }}
      </NcNoteCard>
      <div class="lf-form-grid">
        <LfSelect id="lf-amend-what" v-model="form.what" :options="choices" :label="t('librefinance', 'What changes')" :disabled="busy" />
        <LfDateField id="lf-amend-date" v-model="form.effectiveOn" :label="t('librefinance', 'In effect from')" :disabled="busy" />
        <template v-if="form.what === 'percent'">
          <NcTextField v-model="form.percent" inputmode="decimal" required :label="t('librefinance', 'Percentage (for example 4.62)')" :disabled="busy" />
          <NcTextField v-model="form.indexName" maxlength="60" :label="t('librefinance', 'Index used (optional)')" :disabled="busy" />
        </template>
        <NcTextField v-if="form.what === 'lines'" v-model="form.dueDays" type="number" min="0" max="365" required
          :label="t('librefinance', 'Days until due')" :disabled="busy" />
        <LfDateField v-if="form.what === 'end'" id="lf-amend-end" v-model="form.endsOn"
          :label="t('librefinance', 'End date (empty when it has none)')" :disabled="busy" />
      </div>
      <InvoiceLinesEditor v-if="form.what === 'lines'" v-model="form.lines" id-prefix="lf-amend" :title="t('librefinance', 'Items')"
        :tax-options="taxes" :parse-price="w.parseMoney" :format-amount="money" :disabled="busy"
        @add="form.lines.push({ description: '', quantity: 1, price: '', taxRuleId: 0 })" />
      <NcTextField v-model="form.reason" maxlength="500" required :label="t('librefinance', 'Reason')" :disabled="busy" />
      <div class="lf-form-actions">
        <NcButton variant="tertiary" :disabled="busy" @click="emit('close')">{{ t('librefinance', 'Cancel') }}</NcButton>
        <NcButton type="submit" variant="primary" :disabled="busy || !form.reason.trim()">{{ t('librefinance', 'Preview the change') }}</NcButton>
      </div>
    </form>
    <div v-else class="lf-dialog-form">
      <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
      <NcNoteCard v-if="preview.alreadyCreated.length" type="warning">
        {{ t('librefinance', 'These dates already have a document and keep the old terms: {dates}',
          { dates: preview.alreadyCreated.map(row => formatLedgerDate(row.issueOn)).join(', ') }, { escape: false, sanitize: false }) }}
      </NcNoteCard>
      <div v-if="preview.changes.length" class="lf-detail-table-scroll">
        <table class="lf-detail-table" data-testid="contract-amendment-preview">
          <caption>{{ t('librefinance', 'Periods that change') }}</caption>
          <thead><tr>
            <th scope="col">{{ t('librefinance', 'Issue date') }}</th>
            <th scope="col">{{ t('librefinance', 'Due date') }}</th>
            <th scope="col" class="lf-detail-number">{{ t('librefinance', 'Before') }}</th>
            <th scope="col" class="lf-detail-number">{{ t('librefinance', 'After') }}</th>
          </tr></thead>
          <tbody><tr v-for="row in preview.changes" :key="row.index">
            <td><time :datetime="row.issueOn">{{ formatLedgerDate(row.issueOn) }}</time></td>
            <td><time :datetime="row.dueOn">{{ formatLedgerDate(row.dueOn) }}</time></td>
            <td class="lf-detail-number">{{ row.change === 'added' ? '—' : money(row.previousTotalMinor) }}</td>
            <td class="lf-detail-number">{{ row.change === 'cancelled' ? t('librefinance', 'Not billed') : money(row.totalMinor) }}</td>
          </tr></tbody>
        </table>
      </div>
      <p v-else>{{ t('librefinance', 'No scheduled period changes. The new terms are recorded in the contract.') }}</p>
      <div class="lf-form-actions">
        <NcButton variant="tertiary" :disabled="busy" @click="preview = null">{{ t('librefinance', 'Back') }}</NcButton>
        <NcButton variant="primary" :disabled="busy" @click="approve">{{ t('librefinance', 'Approve amendment') }}</NcButton>
      </div>
    </div>
  </NcDialog>
</template>
