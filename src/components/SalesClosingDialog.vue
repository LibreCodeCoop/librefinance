<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, onMounted, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import LfDateField from './LfDateField.vue'
import { categoryName, closingStatus, roleName, salesError } from '../dailySales.js'
import { businessToday, formatLedgerDate } from '../date.js'
import { financeApi } from '../services/api.js'

const props = defineProps({ initial: { type: Object, required: true } })
const emit = defineEmits(['close', 'changed', 'map'])
const w = inject('lfWorkspace')
const spaceId = Number(w.activeId.value)
const route = '/sales-closings/' + props.initial.id
const closing = ref(null)
const busy = ref(false)
const error = ref('')
// Asked only when the month of the sales is closed and this is a correction.
const postOn = ref('')
const entry = computed(() => closing.value?.entry)
const missing = computed(() => {
  const lists = entry.value?.missing
  return lists ? [...lists.roles.map(roleName), ...lists.methods, ...lists.categories.map(categoryName)] : []
})

async function run(work) {
  if (busy.value) return
  busy.value = true
  error.value = ''
  try {
    await work()
  } catch (cause) {
    error.value = salesError(cause)
    if (cause?.response?.data?.error === 'fiscal_period_closed' && entry.value?.adjusts) postOn.value ||= businessToday()
    if (['closing_preview_changed', 'closing_status_conflict'].includes(cause?.response?.data?.error)) {
      closing.value = await financeApi('librefinance', spaceId, route).catch(() => closing.value)
    }
  } finally {
    busy.value = false
  }
}
const load = () => run(async () => { closing.value = await financeApi('librefinance', spaceId, route) })
const post = () => run(async () => {
  closing.value = await financeApi('librefinance', spaceId, route + '/post', 'POST',
    { previewHash: entry.value.previewHash, postOn: postOn.value || null })
  emit('changed')
})
const discard = () => run(async () => {
  closing.value = await financeApi('librefinance', spaceId, route + '/discard', 'POST', {})
  emit('changed')
})
onMounted(load)
</script>

<template>
  <NcDialog open size="large" content-classes="lf-finance-dialog-content" :name="t('librefinance', 'Sales of {date}', { date: formatLedgerDate(initial.businessDate) })"
    @update:open="!$event && emit('close')">
    <div class="lf-dialog-form" data-testid="sales-closing">
      <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
      <NcLoadingIcon v-if="!closing && busy" :size="28" />
      <template v-if="closing">
        <div class="lf-invoice-view-grid">
          <div><span class="lf-muted">{{ t('librefinance', 'Store') }}</span><div>{{ closing.storeName }}</div></div>
          <div><span class="lf-muted">{{ t('librefinance', 'Status') }}</span><div>{{ closingStatus(closing.status) }}</div></div>
          <div><span class="lf-muted">{{ t('librefinance', 'Gross sales') }}</span><div>{{ w.money(closing.grossSalesMinor) }}</div></div>
          <div><span class="lf-muted">{{ t('librefinance', 'Paid by customers') }}</span><div>{{ w.money(closing.receivedMinor) }}</div></div>
        </div>
        <NcNoteCard v-if="entry?.adjusts" type="info">{{ t('librefinance', 'This corrects a day that was already posted. Only the difference is posted, in a new entry.') }}</NcNoteCard>
        <NcNoteCard v-if="entry?.otherClosings.length" type="warning">{{ t('librefinance', 'Another closing of this store has the same day: {names}. Check that these are not the same sales.', { names: entry.otherClosings.join(', ') }) }}</NcNoteCard>
        <NcNoteCard v-if="entry?.salesAlreadyPostedMinor > 0" type="warning">{{ t('librefinance', 'The sales accounts already have {amount} on this day from other records, such as invoices. Check that these are not the same sales.', { amount: w.money(entry.salesAlreadyPostedMinor) }) }}</NcNoteCard>
        <NcNoteCard v-if="missing.length" type="warning">{{ t('librefinance', 'Choose an account for: {names}', { names: missing.join(', ') }) }}</NcNoteCard>
        <div v-if="entry?.lines.length" class="lf-detail-table-scroll">
          <table class="lf-detail-table">
            <thead><tr><th scope="col">{{ t('librefinance', 'Account') }}</th><th scope="col" class="lf-detail-number">{{ t('librefinance', 'Debit') }}</th>
              <th scope="col" class="lf-detail-number">{{ t('librefinance', 'Credit') }}</th></tr></thead>
            <tbody><tr v-for="line in entry.lines" :key="line.accountId"><td>{{ w.accountNameById(line.accountId) }}</td>
              <td class="lf-detail-number">{{ line.amountMinor > 0 ? w.money(line.amountMinor) : '' }}</td>
              <td class="lf-detail-number">{{ line.amountMinor < 0 ? w.money(-line.amountMinor) : '' }}</td></tr></tbody>
          </table>
        </div>
        <p v-else-if="entry && !missing.length" class="lf-muted">{{ t('librefinance', 'This correction changes no amount.') }}</p>
        <details v-if="closing.content.payments.length" :open="!entry?.lines.length">
          <summary>{{ t('librefinance', 'Payments and deposits') }}</summary>
          <div class="lf-detail-table-scroll"><table class="lf-detail-table">
            <thead><tr><th scope="col">{{ t('librefinance', 'Payment method') }}</th><th scope="col" class="lf-detail-number">{{ t('librefinance', 'Paid by customers') }}</th>
              <th scope="col" class="lf-detail-number">{{ t('librefinance', 'Fees') }}</th><th scope="col">{{ t('librefinance', 'Expected on') }}</th></tr></thead>
            <tbody><tr v-for="(row, index) in closing.content.payments" :key="index"><td>{{ row.method }}</td>
              <td class="lf-detail-number">{{ w.money(row.amountMinor) }}</td><td class="lf-detail-number">{{ w.money(row.feeMinor + row.platformFeeMinor) }}</td>
              <td>{{ row.depositOn ? formatLedgerDate(row.depositOn) : '—' }}</td></tr></tbody>
          </table></div>
        </details>
        <LfDateField v-if="postOn && entry" id="lf-sales-post-on" v-model="postOn" :label="t('librefinance', 'Post the correction on')" />
        <div v-if="closing.status === 'received' && w.writable.value" class="lf-form-actions">
          <NcButton variant="tertiary" :disabled="busy" @click="discard">{{ t('librefinance', 'Discard') }}</NcButton>
          <NcButton v-if="missing.length" variant="primary" :disabled="busy || !w.manager.value" @click="emit('map', closing)">{{ t('librefinance', 'Choose accounts') }}</NcButton>
          <NcButton v-else variant="primary" :disabled="busy" @click="post">{{ t('librefinance', 'Post') }}</NcButton>
        </div>
      </template>
    </div>
  </NcDialog>
</template>
