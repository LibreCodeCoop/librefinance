<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import LfSelect from './LfSelect.vue'
import { formatInstantDate, formatLedgerDate } from '../date.js'
import { formatContextMoney } from '../money.js'
import { applyPaymentTerm, decideLateCharges, paymentTermError, readInvoiceTerms, readPaymentTerms } from '../paymentTermsApi.js'

const props = defineProps({
  invoice: { type: Object, required: true },
})
const emit = defineEmits(['changed'])
const { activeId, writable, manager, space } = inject('lfWorkspace')
const data = ref(null)
const terms = ref([])
const selected = ref(0)
const reason = ref('')
const problem = ref('')
const busy = ref(false)
let generation = 0
let alive = true
const draft = computed(() => props.invoice.status === 'draft')
const money = minor => formatContextMoney(Number(minor), space.value, props.invoice)
const pending = computed(() => (data.value?.late?.pendingFineMinor ?? 0) + (data.value?.late?.pendingInterestMinor ?? 0))
const options = computed(() => [{ value: 0, label: t('librefinance', 'None: the due date is typed') },
  ...terms.value.filter(term => term.active || term.id === data.value?.termId).map(term => ({ value: term.id, label: term.name }))])

async function run(task) {
  if (busy.value) return
  const token = ++generation
  busy.value = true
  problem.value = ''
  try { await task(() => alive && token === generation) } catch (cause) {
    if (alive && token === generation) problem.value = paymentTermError(cause)
  } finally { if (alive && token === generation) busy.value = false }
}
watch(() => [props.invoice.id, props.invoice.version, props.invoice.status], () => {
  busy.value = false
  return run(async current => {
    const id = Number(activeId.value)
    const [shown, list] = await Promise.all([readInvoiceTerms(id, props.invoice.id), draft.value ? readPaymentTerms(id) : { terms: [] }])
    if (!current()) return
    data.value = shown
    terms.value = list.terms
    selected.value = shown.termId ?? 0
  })
}, { immediate: true })
onBeforeUnmount(() => { alive = false })

const apply = () => run(async current => {
  await applyPaymentTerm(Number(activeId.value), props.invoice.id, selected.value, data.value.version)
  if (current()) emit('changed')
})
const decide = action => run(async current => {
  const shown = await decideLateCharges(Number(activeId.value), props.invoice.id,
    { action, on: data.value.on, expectedMinor: pending.value, reason: reason.value.trim() || null })
  if (!current()) return
  data.value = shown
  reason.value = ''
})
</script>

<template>
  <section v-if="data && (data.termId || (draft && writable && terms.length) || problem)" class="lf-invoice-terms" data-testid="invoice-terms">
    <h3>{{ t('librefinance', 'Payment terms') }}<template v-if="data.name"> · {{ data.name }}</template></h3>
    <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
    <form v-if="draft && writable" class="lf-form-grid" @submit.prevent="apply">
      <LfSelect id="lf-invoice-term" v-model="selected" :label="t('librefinance', 'Payment term')" :options="options" />
      <NcButton variant="secondary" type="submit" data-testid="invoice-term-apply" :disabled="busy || selected === (data.termId ?? 0)">
        {{ t('librefinance', 'Use this term') }}</NcButton>
    </form>
    <template v-if="data.termId">
      <p v-if="draft" class="lf-muted">{{ t('librefinance', 'The due date and the installments follow this term while the document is a draft.') }}</p>
      <ul class="lf-detail-list">
        <li v-for="row in data.installments" :key="row.position">
          <span>{{ row.position }} · {{ formatLedgerDate(row.dueOn) }}
            <template v-if="row.paidMinor === row.amountMinor && row.amountMinor > 0"> · {{ t('librefinance', 'Paid') }}</template>
            <template v-else-if="row.overdue"> · {{ t('librefinance', 'overdue') }}</template></span>
          <strong>{{ money(row.amountMinor) }}</strong>
        </li>
      </ul>
      <p v-if="data.discount">{{ t('librefinance', 'Discount of {amount} if paid in full by {date}. Agree on it with the customer: it is not applied by itself.',
        { amount: money(data.discount.discountMinor), date: formatLedgerDate(data.discount.until) }, { escape: false, sanitize: false }) }}</p>
      <template v-if="data.late">
        <template v-if="pending > 0">
          <NcNoteCard type="warning">{{ t('librefinance', 'Late charges up to {date}: fee {fee}, interest {interest}. Nothing was charged yet.',
            { date: formatLedgerDate(data.on), fee: money(data.late.pendingFineMinor), interest: money(data.late.pendingInterestMinor) }, { escape: false, sanitize: false }) }}</NcNoteCard>
          <template v-if="manager">
            <NcTextField v-model="reason" :label="t('librefinance', 'Reason (required to waive)')" maxlength="500" />
            <div class="lf-form-actions">
              <NcButton variant="secondary" :disabled="busy || !reason.trim()" data-testid="late-waive" @click="decide('waive')">{{ t('librefinance', 'Waive') }}</NcButton>
              <NcButton variant="primary" :disabled="busy" data-testid="late-charge" @click="decide('charge')">
                {{ t('librefinance', 'Create a receivable of {amount}', { amount: money(pending) }, { escape: false, sanitize: false }) }}</NcButton>
            </div>
          </template>
        </template>
        <ul v-if="data.late.decisions.length" class="lf-detail-list">
          <li v-for="item in data.late.decisions" :key="item.id">
            <span>{{ item.action === 'charge' ? t('librefinance', 'Late charges charged') : t('librefinance', 'Late charges waived') }}
              · {{ formatInstantDate(item.createdAt) }} · {{ item.actorUid }}<template v-if="item.reason"> · {{ item.reason }}</template></span>
            <strong>{{ money(item.fineMinor + item.interestMinor) }}</strong>
          </li>
        </ul>
      </template>
    </template>
  </section>
</template>
