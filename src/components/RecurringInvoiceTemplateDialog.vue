<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { businessToday } from '../date.js'
import { computed, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import LfSelect from './LfSelect.vue'
import LfDateField from './LfDateField.vue'
import { approveRecurringInvoice, previewRecurringInvoice, recurringInvoiceError } from '../services/api.js'
import { blankRule, describeRule, endOptions, frequencyOptions, ruleParams, ruleProblem } from '../recurrenceRule.js'

const props = defineProps({
  open: { type: Boolean, default: false },
  spaceId: { type: Number, required: true },
  contacts: { type: Array, default: () => [] },
  taxes: { type: Array, default: () => [] },
  parseMoney: { type: Function, required: true },
  formatMoney: { type: Function, required: true },
})
const emit = defineEmits(['close', 'approved'])

const blank = () => ({
  kind: 'invoice', contactId: 0, country: '', region: '', startOn: businessToday(),
  ...blankRule(), dueDays: 30, numberPrefix: 'REC', autoIssue: false,
  lines: [{ description: '', quantity: 1, price: '', taxRuleId: 0 }],
})
const form = ref(blank())
const step = ref('form')
const preview = ref(null)
const error = ref('')
const busy = ref(false)
// One key per reviewed preview: a retried approval returns the stored template.
const requestKey = ref('')
// Snapshot of the specification that was sent for the displayed preview.
let reviewedSpec = null

const kinds = computed(() => [
  { value: 'invoice', label: t('librefinance', 'Sale') },
  { value: 'bill', label: t('librefinance', 'Purchase') },
])
const frequencies = computed(() => frequencyOptions())
const ends = computed(() => endOptions())
const monthEnds = computed(() => [
  { value: 'clamp', label: t('librefinance', 'Use the last day of shorter months') },
  { value: 'reject', label: t('librefinance', 'Refuse days that do not exist') },
])

watch(() => props.open, open => {
  if (open) {
    form.value = blank()
    step.value = 'form'
    preview.value = null
    error.value = ''
  }
})

function spec() {
  const f = form.value
  return {
    kind: f.kind, contactId: Number(f.contactId), country: f.country.trim(), region: f.region.trim() || null,
    lines: f.lines.map(line => ({
      description: line.description.trim(), quantity: Number(line.quantity),
      unitPriceMinor: props.parseMoney(line.price), taxRuleId: Number(line.taxRuleId) || null,
    })),
    startOn: f.startOn, ...ruleParams(f), autoIssue: Boolean(f.autoIssue),
    dueDays: Number(f.dueDays), numberPrefix: f.numberPrefix.trim(),
  }
}

async function review() {
  error.value = ''
  const problem = ruleProblem(form.value)
  if (problem) {
    error.value = problem
    return
  }
  if (form.value.lines.some(l => !l.description.trim() || !Number.isSafeInteger(Number(l.quantity)) || Number(l.quantity) < 1)) {
    error.value = t('librefinance', 'Review line descriptions and quantities.')
    return
  }
  busy.value = true
  try {
    const submitted = spec()
    preview.value = await previewRecurringInvoice(props.spaceId, submitted)
    reviewedSpec = submitted
    requestKey.value = 'rec-' + (globalThis.crypto?.randomUUID?.() ?? String(Date.now()) + Math.random().toString(16).slice(2))
    step.value = 'preview'
  } catch (e) {
    error.value = recurringInvoiceError(e)
  } finally {
    busy.value = false
  }
}

async function approve() {
  error.value = ''
  busy.value = true
  try {
    // Approve exactly the specification that produced the reviewed preview.
    const template = await approveRecurringInvoice(props.spaceId, requestKey.value, reviewedSpec, preview.value)
    emit('approved', template)
  } catch (e) {
    error.value = recurringInvoiceError(e)
    if (e?.response?.data?.error === 'preview_changed') {
      step.value = 'form'
    }
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <NcDialog content-classes="lf-finance-dialog-content" :open="open" size="large"
    :name="t('librefinance', 'New recurrence')" @update:open="!$event && emit('close')">
    <div class="lf-dialog-form">
      <div role="alert" aria-live="assertive" data-testid="recurrence-error">
        <NcNoteCard v-if="error" type="error">{{ error }}</NcNoteCard>
      </div>
      <form v-if="step === 'form'" class="lf-dialog-form" @submit.prevent="review">
        <div class="lf-form-grid">
          <LfSelect id="lf-rec-kind" v-model="form.kind" :options="kinds" :label="t('librefinance', 'Type')" />
          <LfSelect id="lf-rec-contact" v-model="form.contactId" :options="contacts"
            :label="t('librefinance', 'Customer or supplier')" />
          <NcTextField v-model="form.country" :label="t('librefinance', 'Country (ISO 2, required)')" maxlength="2" required />
          <NcTextField v-model="form.region" :label="t('librefinance', 'Region (optional)')" maxlength="32" />
          <LfDateField id="lf-rec-start" v-model="form.startOn" :label="t('librefinance', 'First issue date')" />
          <LfSelect id="lf-rec-frequency" v-model="form.frequency" :options="frequencies" :label="t('librefinance', 'Repeats')" />
          <NcTextField v-model="form.interval" :label="t('librefinance', 'Every how many (days, weeks, months or years)')" type="number" min="1" required />
          <LfSelect id="lf-rec-end" v-model="form.limitBy" :options="ends" :label="t('librefinance', 'Ends')" />
          <NcTextField v-if="form.limitBy === 'count'" v-model="form.count" :label="t('librefinance', 'Number of occurrences')" type="number" min="1" max="999" required />
          <LfDateField v-if="form.limitBy === 'until'" id="lf-rec-until" v-model="form.untilOn" :label="t('librefinance', 'Last possible date')" />
          <LfSelect v-if="form.frequency === 'monthly' || form.frequency === 'yearly'" id="lf-rec-eom" v-model="form.endOfMonth" :options="monthEnds" :label="t('librefinance', 'Month-end rule')" />
          <NcTextField v-model="form.leadDays" :label="t('librefinance', 'Create how many days before the issue date')" type="number" min="0" max="365" />
          <NcTextField v-model="form.dueDays" :label="t('librefinance', 'Days until due')" type="number" required />
          <NcTextField v-model="form.numberPrefix" :label="t('librefinance', 'Number prefix')" maxlength="16" required />
        </div>
        <NcCheckboxRadioSwitch v-model="form.autoIssue" type="switch">
          {{ t('librefinance', 'Issue each document automatically on its issue date') }}
        </NcCheckboxRadioSwitch>
        <div v-for="(line, index) in form.lines" :key="index" class="lf-invoice-line">
          <NcTextField v-model="line.description"
            :label="t('librefinance', 'Line {index} description', { index: index + 1 }, { escape: false, sanitize: false })"
            maxlength="255" required />
          <NcTextField v-model="line.quantity" :label="t('librefinance', 'Quantity')" type="number" required />
          <NcTextField v-model="line.price" :label="t('librefinance', 'Unit price')" inputmode="decimal" required />
          <LfSelect :id="'lf-rec-tax-' + index" v-model="line.taxRuleId" :label="t('librefinance', 'Tax')" :options="taxes" />
          <NcButton variant="tertiary" :disabled="form.lines.length === 1" @click="form.lines.splice(index, 1)">
            {{ t('librefinance', 'Remove line') }}
          </NcButton>
        </div>
        <NcButton variant="secondary" :disabled="form.lines.length >= 1000"
          @click="form.lines.push({ description: '', quantity: 1, price: '', taxRuleId: 0 })">
          {{ t('librefinance', 'Add line') }}
        </NcButton>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="emit('close')">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton type="submit" variant="primary" :disabled="busy">{{ t('librefinance', 'Preview dates and amounts') }}</NcButton>
        </div>
      </form>
      <div v-else class="lf-dialog-form">
        <NcNoteCard v-if="!preview.autoIssue" type="info">
          {{ t('librefinance', 'Approving only creates drafts on the dates below. Nothing is issued, posted or paid automatically.') }}
        </NcNoteCard>
        <NcNoteCard v-else type="warning">
          {{ t('librefinance', 'Each draft will be issued automatically on its issue date, with your permission at that time. Nothing is posted or paid automatically. If issuing fails, the draft stays and you are notified.') }}
        </NcNoteCard>
        <p data-testid="recurrence-rule">{{ describeRule(preview.rule) }}</p>
        <NcNoteCard v-if="preview.complete === false" type="info">
          {{ t('librefinance', 'The rule continues after the dates below; the next ones are scheduled automatically as time goes by.') }}
        </NcNoteCard>
        <div class="lf-table-scroll">
          <table class="lf-data-table" data-testid="recurrence-preview">
            <caption>{{ t('librefinance', 'Preview of the generated drafts') }}</caption>
            <thead><tr>
              <th scope="col">{{ t('librefinance', 'Issue date') }}</th>
              <th v-if="preview.rule?.leadDays > 0" scope="col">{{ t('librefinance', 'Created on') }}</th>
              <th scope="col">{{ t('librefinance', 'Due date') }}</th>
              <th scope="col" class="lf-numeric">{{ t('librefinance', 'Tax') }}</th>
              <th scope="col" class="lf-numeric">{{ t('librefinance', 'Total') }}</th>
            </tr></thead>
            <tbody><tr v-for="o in preview.occurrences" :key="o.index">
              <td><time :datetime="o.issueOn">{{ o.issueOn }}</time></td>
              <td v-if="preview.rule?.leadDays > 0"><time :datetime="o.generateOn">{{ o.generateOn }}</time></td>
              <td><time :datetime="o.dueOn">{{ o.dueOn }}</time></td>
              <td class="lf-numeric">{{ formatMoney(o.taxMinor, preview) }}</td>
              <td class="lf-numeric">{{ formatMoney(o.totalMinor, preview) }}</td>
            </tr></tbody>
          </table>
        </div>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="step = 'form'">{{ t('librefinance', 'Back') }}</NcButton>
          <NcButton variant="primary" :disabled="busy" @click="approve">{{ t('librefinance', 'Approve recurrence') }}</NcButton>
        </div>
      </div>
    </div>
  </NcDialog>
</template>
