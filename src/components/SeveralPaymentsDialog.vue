<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue'
import { n, t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import LfDateField from './LfDateField.vue'
import LfSelect from './LfSelect.vue'
import OpenBillsPicker from './OpenBillsPicker.vue'
import { useOpenBills } from '../composables/useOpenBills.js'
import { businessToday } from '../date.js'
import { financeApi, financeError, paymentRowError } from '../services/api.js'
import { paymentKeys } from '../severalPayments.js'

// Payments that already happened: each ticked bill is recorded or refused alone. What was
// refused stays ticked with its reason, so the user corrects it and sends only that again.
const emit = defineEmits(['close', 'recorded'])
const w = inject('lfWorkspace')
let alive = true
onBeforeUnmount(() => { alive = false })
const direction = ref('out')
const incoming = computed(() => direction.value === 'in')
const directions = [
  { value: 'out', label: t('librefinance', 'Bills to pay') },
  { value: 'in', label: t('librefinance', 'Bills to receive') },
]
const picker = useOpenBills(w, incoming)
const { chosen, minorOf, amountValid, counterOf, sum } = picker
const refused = ref({})
const done = ref(0)
watch(direction, () => {
  chosen.value = []
  refused.value = {}
  done.value = 0
  picker.load()
})
const banks = computed(() => w.accounts.value.filter(account => account.is_bank && account.active)
  .map(account => ({ value: Number(account.id), label: account.name })))
const bankId = ref(banks.value.length === 1 ? banks.value[0].value : 0)
const date = ref(businessToday())
const busy = ref(false)
const error = ref('')
const valid = computed(() => bankId.value > 0 && /^\d{4}-\d{2}-\d{2}$/.test(date.value) && chosen.value.length > 0
  && chosen.value.every(entry => amountValid(entry) && counterOf(entry.bill) > 0))
// An unchanged bill keeps its key, so sending again after a lost answer never pays it twice.
const keyOf = paymentKeys()
async function record() {
  if (!valid.value || busy.value || !w.writable.value) return
  const space = Number(w.activeId.value)
  busy.value = true
  error.value = ''
  done.value = 0
  refused.value = {}
  try {
    const result = await financeApi('librefinance', space, '/obligations/cash-payments', 'POST', {
      bankAccountId: Number(bankId.value), paidOn: date.value,
      payments: chosen.value.map(entry => {
        const row = { obligationId: entry.bill.obligationId, amountMinor: minorOf(entry), counterAccountId: counterOf(entry.bill) }
        return { ...row, operationKey: keyOf(row, bankId.value, date.value) }
      }),
    })
    if (!alive) return
    const failed = result.results.filter(row => !row.recorded)
    chosen.value = chosen.value.filter(entry => failed.some(row => row.obligationId === entry.bill.obligationId))
    refused.value = Object.fromEntries(failed.map(row => [row.obligationId, paymentRowError(row.error)]))
    done.value = result.recorded
    if (result.recorded) emit('recorded', result.recorded)
    if (!failed.length) emit('close')
    else picker.load()
  } catch (cause) {
    if (alive) error.value = financeError(cause)
  } finally {
    if (alive) busy.value = false
  }
}
function close() {
  if (!busy.value) emit('close')
}
watch(w.activeId, () => emit('close'))
</script>

<template>
  <NcDialog open content-classes="lf-finance-dialog-content" size="normal"
    :name="t('librefinance', 'Mark several as paid')" @update:open="close">
    <form class="lf-dialog-form" data-testid="several-payments" @submit.prevent="record">
      <p class="lf-dialog-help">
        {{ t('librefinance', 'For payments that already happened. Nothing is sent to the bank.') }}
      </p>
      <LfSelect id="lf-several-direction" v-model="direction" :label="t('librefinance', 'Bills')" :options="directions" :disabled="busy" />
      <LfSelect id="lf-several-bank" v-model="bankId" :label="t('librefinance', 'Bank or cash account')" :options="banks" :disabled="busy" />
      <LfDateField id="lf-several-date" v-model="date"
        :label="incoming ? t('librefinance', 'Receipt date') : t('librefinance', 'Payment date')" />
      <OpenBillsPicker :picker="picker" :incoming="incoming" :disabled="busy" :refused="refused" />
      <NcNoteCard v-if="done" type="success">
        {{ n('librefinance', '%n bill recorded.', '%n bills recorded.', done) }}
      </NcNoteCard>
      <NcNoteCard v-if="Object.keys(refused).length" type="warning" role="alert">
        {{ t('librefinance', 'Some bills were not recorded. The reason is next to each one.') }}
      </NcNoteCard>
      <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
      <p class="lf-several-total" role="status">
        {{ n('librefinance', '%n bill selected: {amount}', '%n bills selected: {amount}', chosen.length, { amount: w.money(sum) }, { escape: false, sanitize: false }) }}
      </p>
      <div class="lf-form-actions">
        <NcButton variant="tertiary" :disabled="busy" @click="close">{{ t('librefinance', 'Close') }}</NcButton>
        <NcButton variant="primary" type="submit" :disabled="busy || !valid">
          {{ busy ? t('librefinance', 'Recording…') : incoming ? t('librefinance', 'Record receipts') : t('librefinance', 'Record payments') }}
        </NcButton>
      </div>
    </form>
  </NcDialog>
</template>

<style scoped>
.lf-several-total { margin: 0; font-weight: 600; }
</style>
