<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, onMounted, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import LfSelect from './LfSelect.vue'
import { salesError, suggestDeposits } from '../dailySales.js'
import { formatLedgerDate } from '../date.js'
import { financeApi } from '../services/api.js'

const props = defineProps({ deposits: { type: Array, required: true } })
const emit = defineEmits(['close', 'saved'])
const w = inject('lfWorkspace')
const spaceId = Number(w.activeId.value)
const storeId = ref(props.deposits[0].storeId)
const stores = [...new Map(props.deposits.map(row => [row.storeId, { value: row.storeId, label: row.storeName }])).values()]
const lines = ref([])
const lineId = ref('')
const rows = ref([])
const fee = ref('')
const busy = ref(false)
const error = ref('')
const line = computed(() => lines.value.find(row => row.id === lineId.value))
const lineOptions = computed(() => lines.value.map(row => ({ value: row.id,
  label: formatLedgerDate(row.booking_date) + ' · ' + w.money(row.amount_minor) + ' · ' + row.description })))
const minor = value => {
  try {
    return value.trim() ? w.parseMoney(value) : 0
  } catch {
    return NaN
  }
}
const difference = computed(() => (line.value?.amount_minor || 0) + minor(fee.value)
  - rows.value.filter(row => row.chosen).reduce((sum, row) => sum + minor(row.amount), 0))

watch([storeId, lineId], () => {
  const open = props.deposits.filter(row => row.storeId === storeId.value)
  const suggested = line.value ? suggestDeposits(open, Number(line.value.amount_minor)) : []
  rows.value = open.map(row => ({ ...row, chosen: suggested.includes(row.id), amount: w.amountInput(row.openMinor) }))
}, { immediate: true })
async function run(work) {
  busy.value = true
  error.value = ''
  try {
    await work()
  } catch (cause) {
    error.value = salesError(cause)
  } finally {
    busy.value = false
  }
}
const save = () => run(async () => {
  await financeApi('librefinance', spaceId, '/sales-payouts', 'POST', { transactionId: line.value.id, feeMinor: minor(fee.value),
    items: rows.value.filter(row => row.chosen).map(row => ({ depositId: row.id, amountMinor: minor(row.amount) })) })
  emit('saved')
})
onMounted(() => run(async () => {
  lines.value = (await financeApi('librefinance_banking', spaceId, '/transactions?status=pending')).transactions
}))
</script>

<template>
  <NcDialog open size="large" content-classes="lf-finance-dialog-content" :name="t('librefinance', 'Deposit of sales')"
    @update:open="!$event && emit('close')">
    <form class="lf-dialog-form" data-testid="sales-payout" @submit.prevent="save">
      <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
      <NcNoteCard v-if="!busy && !error && !lines.length" type="info">{{ t('librefinance', 'No bank entry is waiting. Import the statement first.') }}</NcNoteCard>
      <div class="lf-form-grid">
        <LfSelect v-if="stores.length > 1" id="lf-payout-store" v-model="storeId" :options="stores" :label="t('librefinance', 'Store')" />
        <LfSelect id="lf-payout-line" v-model="lineId" :options="lineOptions" :label="t('librefinance', 'Bank entry')" />
      </div>
      <div v-if="line" class="lf-detail-table-scroll"><table class="lf-detail-table">
        <thead><tr><th scope="col">{{ t('librefinance', 'What it paid') }}</th><th scope="col">{{ t('librefinance', 'Expected on') }}</th>
          <th scope="col" class="lf-detail-number">{{ t('librefinance', 'Open') }}</th><th scope="col">{{ t('librefinance', 'Amount in this deposit') }}</th></tr></thead>
        <tbody><tr v-for="row in rows" :key="row.id">
          <td><NcCheckboxRadioSwitch v-model="row.chosen">{{ row.method }} · {{ formatLedgerDate(row.businessDate) }}</NcCheckboxRadioSwitch></td>
          <td>{{ row.expectedOn ? formatLedgerDate(row.expectedOn) : '—' }}</td>
          <td class="lf-detail-number">{{ w.money(row.openMinor) }}</td>
          <td><NcTextField v-if="row.chosen" v-model="row.amount" :label="t('librefinance', 'Amount')" /></td>
        </tr></tbody>
      </table></div>
      <NcTextField v-if="line" v-model="fee" :label="t('librefinance', 'Extra fee kept by the payment company (optional)')" />
      <p v-if="line" role="status">{{ difference === 0 ? t('librefinance', 'The deposits match the bank entry.')
        : t('librefinance', 'Difference: {amount}', { amount: Number.isFinite(difference) ? w.money(difference) : '—' }) }}</p>
      <div class="lf-form-actions">
        <NcButton variant="tertiary" @click="emit('close')">{{ t('librefinance', 'Cancel') }}</NcButton>
        <NcButton type="submit" variant="primary" :disabled="busy || !line || difference !== 0 || !rows.some(row => row.chosen)">{{ t('librefinance', 'Post and reconcile') }}</NcButton>
      </div>
    </form>
  </NcDialog>
</template>
