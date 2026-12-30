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
import LfDateField from './LfDateField.vue'
import LfSelect from './LfSelect.vue'
import { accrualAccountOptions } from '../accruals.js'
import { businessToday, formatLedgerDate } from '../date.js'
import { exchangeDifference, foreignError } from '../foreignInvoices.js'
import { parseMinorUnits } from '../money.js'
import { financeApi, financeError } from '../services/api.js'

// What the customer sees of an invoice in USD or EUR, its payments, and the form that records one.
const props = defineProps({ record: { type: Object, required: true } })
const emit = defineEmits(['changed', 'edit'])
const { activeId, manager, writable, money, accounts } = inject('lfWorkspace')
const spaceId = Number(activeId.value)
const api = (path, method = 'GET', body) => financeApi('librefinance', spaceId, path, method, body)
const data = ref(null)
const settings = ref(null)
const mode = ref('') // pay or accounts
const form = ref({})
const busy = ref(false)
const error = ref('')
let alive = true

const foreign = minor => money(minor, { currency: data.value.currency, currencyPrecision: 2, currencyMetadataVersion: 1 })
const book = minor => money(minor, props.record)
const banks = computed(() => (accounts.value || []).filter(a => a.active && a.is_bank).map(a => ({ value: Number(a.id), label: a.name })))
const minor = value => { try { return Number(parseMinorUnits(value)) } catch { return NaN } }
const outcome = computed(() => mode.value === 'pay' && data.value
  ? exchangeDifference(data.value, minor(form.value.foreign), minor(form.value.received), minor(form.value.fee)) : null)
const missingAccounts = computed(() => settings.value && !(settings.value.gainAccountId && settings.value.lossAccountId && settings.value.feeAccountId))

async function run(work) {
  busy.value = true
  error.value = ''
  try {
    await work()
  } catch (cause) {
    if (alive) error.value = foreignError(cause?.response?.data?.error) || financeError(cause)
  } finally {
    if (alive) busy.value = false
  }
}
watch(() => [props.record.id, props.record.version], () => run(async () => {
  const [terms, chosen] = await Promise.all([api('/foreign-invoices/' + props.record.id), api('/foreign-invoice-settings')])
  if (!alive) return
  data.value = terms
  settings.value = chosen
}), { immediate: true })
function begin(kind) {
  error.value = ''
  form.value = kind === 'pay'
    ? { foreign: '', received: '', fee: '', bankAccountId: banks.value[0]?.value ?? 0, paidOn: businessToday(), operationKey: 'foreign:' + crypto.randomUUID() }
    : { gain: settings.value.gainAccountId ?? 0, loss: settings.value.lossAccountId ?? 0, fee: settings.value.feeAccountId ?? 0 }
  mode.value = kind
}
const pay = () => run(async () => {
  const f = form.value
  const paid = await api('/foreign-invoices/' + props.record.id + '/payments', 'POST', { foreignMinor: minor(f.foreign), receivedMinor: minor(f.received),
    feeMinor: minor(f.fee), bankAccountId: Number(f.bankAccountId), paidOn: f.paidOn, operationKey: f.operationKey })
  if (!alive) return
  data.value = paid
  mode.value = ''
  emit('changed')
})
const saveAccounts = () => run(async () => {
  const f = form.value
  const saved = await api('/foreign-invoice-settings', 'PUT', { gainAccountId: Number(f.gain) || null, lossAccountId: Number(f.loss) || null,
    feeAccountId: Number(f.fee) || null, expectedVersion: settings.value.version })
  if (!alive) return
  settings.value = saved
  mode.value = ''
})
onBeforeUnmount(() => { alive = false })
</script>

<template>
  <section class="lf-detail-section" data-testid="foreign-invoice">
    <h4>{{ t('librefinance', 'In {currency}', { currency: record.foreign.currency }, { escape: false, sanitize: false }) }}</h4>
    <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
    <template v-if="data">
      <p>{{ foreign(data.totalMinor) }} × {{ data.rate }} = {{ book(data.bookTotalMinor) }}
        <span class="lf-muted">· {{ formatLedgerDate(data.rateOn) }} · {{ data.rateSourceRef }}</span></p>
      <ul><li v-for="line in data.lines" :key="line.number">{{ line.description }}: {{ line.quantity }} × {{ foreign(line.unitPriceMinor) }} = {{ foreign(line.totalMinor) }}</li></ul>
      <p v-if="data.status !== 'draft'" data-testid="foreign-open">{{ t('librefinance', 'Outstanding') }}: <strong>{{ foreign(data.openMinor) }}</strong></p>
      <div v-if="data.payments.length" class="lf-table-scroll"><table class="lf-data-table">
        <thead><tr><th>{{ t('librefinance', 'Paid on') }}</th><th class="lf-numeric">{{ data.currency }}</th><th class="lf-numeric">{{ t('librefinance', 'Received') }}</th>
          <th class="lf-numeric">{{ t('librefinance', 'Bank fee') }}</th><th class="lf-numeric">{{ t('librefinance', 'Gain or loss') }}</th></tr></thead>
        <tbody><tr v-for="payment in data.payments" :key="payment.allocationId" data-testid="foreign-payment">
          <td>{{ formatLedgerDate(payment.paidOn) }}</td><td class="lf-numeric">{{ foreign(payment.foreignMinor) }}</td><td class="lf-numeric">{{ book(payment.receivedMinor) }}</td>
          <td class="lf-numeric">{{ book(payment.feeMinor) }}</td><td class="lf-numeric">{{ book(payment.differenceMinor) }}</td>
        </tr></tbody>
      </table></div>
      <NcButton v-if="writable && data.status === 'draft'" variant="secondary" :disabled="busy" data-testid="foreign-edit" @click="emit('edit', data)">{{ t('librefinance', 'Edit draft') }}</NcButton>
      <div v-else-if="!mode" class="lf-form-actions">
        <NcButton v-if="writable && ['issued', 'partially_paid'].includes(data.status)" variant="primary" :disabled="busy" data-testid="foreign-pay" @click="begin('pay')">{{ t('librefinance', 'Record receipt') }}</NcButton>
        <NcButton v-if="manager" :variant="missingAccounts ? 'secondary' : 'tertiary'" :disabled="busy" data-testid="foreign-accounts" @click="begin('accounts')">{{ t('librefinance', 'Accounts for exchange differences') }}</NcButton>
      </div>
      <form v-if="mode === 'pay'" class="lf-dialog-form" data-testid="foreign-pay-form" @submit.prevent="pay">
        <NcTextField v-model="form.foreign" :label="t('librefinance', 'How much of the invoice was paid, in {currency}', { currency: data.currency }, { escape: false, sanitize: false })" inputmode="decimal" required />
        <NcTextField v-model="form.received" :label="t('librefinance', 'Received in the bank account, in reais')" inputmode="decimal" required />
        <NcTextField v-model="form.fee" :label="t('librefinance', 'Bank fees already taken from it, in reais')" inputmode="decimal" />
        <LfSelect id="lf-foreign-bank" v-model="form.bankAccountId" :label="t('librefinance', 'Bank account')" :options="banks" />
        <LfDateField id="lf-foreign-paid" v-model="form.paidOn" :label="t('librefinance', 'Paid on')" required />
        <p v-if="outcome" data-testid="foreign-outcome" aria-live="polite">{{ outcome.differenceMinor < 0
          ? t('librefinance', 'This settles {settled} of the invoice, with an exchange loss of {difference}.', { settled: book(outcome.settledMinor), difference: book(-outcome.differenceMinor) }, { escape: false, sanitize: false })
          : t('librefinance', 'This settles {settled} of the invoice, with an exchange gain of {difference}.', { settled: book(outcome.settledMinor), difference: book(outcome.differenceMinor) }, { escape: false, sanitize: false }) }}</p>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" :disabled="busy" @click="mode = ''">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton variant="primary" type="submit" data-testid="foreign-pay-confirm" :disabled="busy || !outcome || !form.bankAccountId">{{ t('librefinance', 'Confirm') }}</NcButton>
        </div>
      </form>
      <form v-if="mode === 'accounts'" class="lf-dialog-form" data-testid="foreign-accounts-form" @submit.prevent="saveAccounts">
        <LfSelect id="lf-foreign-gain" v-model="form.gain" :label="t('librefinance', 'Exchange gains')" :options="accrualAccountOptions(accounts, 'revenue')" />
        <LfSelect id="lf-foreign-loss" v-model="form.loss" :label="t('librefinance', 'Exchange losses')" :options="accrualAccountOptions(accounts, 'expense')" />
        <LfSelect id="lf-foreign-fee" v-model="form.fee" :label="t('librefinance', 'Bank fees')" :options="accrualAccountOptions(accounts, 'expense')" />
        <div class="lf-form-actions">
          <NcButton variant="tertiary" :disabled="busy" @click="mode = ''">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton variant="primary" type="submit" data-testid="foreign-accounts-save" :disabled="busy || !form.gain || !form.loss || !form.fee">{{ t('librefinance', 'Save') }}</NcButton>
        </div>
      </form>
    </template>
  </section>
</template>
<style scoped>
/* A dialog lives outside the app container, where the shared table styles do not reach. */
table { width: 100%; border-collapse: collapse; }
:is(th, td) { padding: 6px 10px; border-bottom: 1px solid var(--color-border); text-align: start; }
.lf-numeric { text-align: end; font-variant-numeric: tabular-nums; }
</style>
