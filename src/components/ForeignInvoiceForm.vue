<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import LfContactSelect from './LfContactSelect.vue'
import LfDateField from './LfDateField.vue'
import LfSelect from './LfSelect.vue'
import { businessToday, formatLedgerDate } from '../date.js'
import { FOREIGN_CURRENCIES, foreignError, foreignTotal, rateText } from '../foreignInvoices.js'
import { formatMinorUnits, parseMinorUnits } from '../money.js'
import { financeApi, financeError } from '../services/api.js'

// New sales invoice in USD or EUR, or the correction of a draft. The server converts it to reais.
const props = defineProps({
  invoice: { type: Object, default: null },
  terms: { type: Object, default: null },
})
const emit = defineEmits(['close', 'saved'])
const { activeId, manager, money } = inject('lfWorkspace')
const spaceId = Number(activeId.value)
const api = (path, method = 'GET', body) => financeApi('librefinance', spaceId, path, method, body)
const text = minor => formatMinorUnits(minor)
const empty = () => ({ description: '', quantity: '1', price: '' })
const form = ref({
  number: props.invoice?.number ?? '', contactId: props.invoice?.contact_id ?? 0, country: props.invoice?.country ?? 'BR', region: props.invoice?.region ?? '',
  issueOn: props.invoice?.issue_on ?? businessToday(), dueOn: props.invoice?.due_on ?? businessToday(),
  currency: props.terms?.currency ?? 'USD', rateId: props.terms?.rateId ?? 0,
  lines: props.terms?.lines.map(line => ({ description: line.description, quantity: String(line.quantity), price: text(line.unitPriceMinor) })) ?? [empty()],
})
const rates = ref([])
const adding = ref(false)
const newRate = ref({ rate: '', effectiveOn: '', sourceRef: '' })
const estimate = ref(null)
const busy = ref(false)
const error = ref('')
let alive = true
let round = 0

const total = computed(() => foreignTotal(form.value.lines, value => parseMinorUnits(value)))
const foreign = minor => money(minor, { currency: form.value.currency, currencyPrecision: 2, currencyMetadataVersion: 1 })
const rateOptions = computed(() => rates.value.map(rate => ({ value: rate.id, label: rate.rate + ' · ' + formatLedgerDate(rate.effectiveOn) + ' · ' + rate.sourceRef })))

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
/** Rates up to the date of issue, the newest first. */
async function loadRates() {
  const mine = ++round
  const found = []
  let afterId = 0
  while (afterId !== null) {
    const page = await api('/exchange-rates?' + new URLSearchParams({ sourceCurrency: form.value.currency, targetCurrency: 'BRL', asOf: form.value.issueOn, afterId }))
    if (!alive || mine !== round) return
    found.push(...page.rates)
    afterId = page.nextAfterId
  }
  rates.value = found.sort((a, b) => b.effectiveOn.localeCompare(a.effectiveOn) || b.id - a.id)
  if (!found.some(rate => rate.id === Number(form.value.rateId))) form.value.rateId = 0
}
watch(() => [form.value.currency, form.value.issueOn], () => { if (form.value.issueOn) run(loadRates) }, { immediate: true })
watch([total, () => form.value.rateId], async () => {
  estimate.value = null
  const [amount, rateId] = [total.value, Number(form.value.rateId)]
  if (!amount || !rateId) return
  const result = await api('/exchange-rates/' + rateId + '/preview?sourceMinor=' + amount).catch(() => null)
  if (alive && result && amount === total.value && rateId === Number(form.value.rateId)) estimate.value = result.targetMinor
})
const addRate = () => run(async () => {
  const rate = rateText(newRate.value.rate)
  if (rate === null) {
    error.value = t('librefinance', 'Enter how many reais one unit of the currency is worth, such as 5.25.')
    return
  }
  const { rate: stored } = await api('/exchange-rates', 'POST', { sourceCurrency: form.value.currency, targetCurrency: 'BRL', rate,
    effectiveOn: newRate.value.effectiveOn, sourceType: 'manual', sourceRef: newRate.value.sourceRef.trim() })
  await loadRates()
  if (!alive) return
  form.value.rateId = rates.value.some(item => item.id === stored.id) ? stored.id : 0
  adding.value = false
})
function beginRate() {
  newRate.value = { rate: '', effectiveOn: form.value.issueOn, sourceRef: '' }
  adding.value = true
}
const save = () => run(async () => {
  const f = form.value
  const body = { contactId: Number(f.contactId), issueOn: f.issueOn, dueOn: f.dueOn, currency: f.currency, rateId: Number(f.rateId),
    country: f.country.trim(), region: f.region.trim() || null,
    lines: f.lines.map(line => ({ description: line.description.trim(), quantity: Number(line.quantity), unitPriceMinor: parseMinorUnits(line.price) })) }
  const saved = props.invoice
    ? await api('/foreign-invoices/' + props.invoice.id, 'PUT', { ...body, expectedVersion: Number(props.invoice.version) })
    : await api('/foreign-invoices', 'POST', { ...body, number: f.number })
  if (alive) emit('saved', saved)
})
onBeforeUnmount(() => { alive = false })
</script>

<template>
  <NcDialog open size="large" content-classes="lf-finance-dialog-content" :name="invoice ? t('librefinance', 'Edit draft') : t('librefinance', 'New invoice in USD or EUR')" @update:open="emit('close')">
    <form class="lf-dialog-form" data-testid="foreign-invoice-form" @submit.prevent="save">
      <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
      <div class="lf-filter-row">
        <NcTextField v-model="form.number" :label="t('librefinance', 'Number')" required maxlength="80" :disabled="Boolean(invoice)" />
        <LfContactSelect id="lf-foreign-contact" v-model="form.contactId" :label="t('librefinance', 'Customer')" />
        <NcTextField v-model="form.country" :label="t('librefinance', 'Country (ISO 2, required)')" maxlength="2" required />
      </div>
      <div class="lf-filter-row">
        <LfDateField id="lf-foreign-issue" v-model="form.issueOn" :label="t('librefinance', 'Issue date')" required />
        <LfDateField id="lf-foreign-due" v-model="form.dueOn" :label="t('librefinance', 'Due date')" required />
        <LfSelect id="lf-foreign-currency" v-model="form.currency" :label="t('librefinance', 'Currency')" :options="FOREIGN_CURRENCIES.map(code => ({ value: code, label: code }))" />
      </div>
      <LfSelect id="lf-foreign-rate" v-model="form.rateId" :label="t('librefinance', 'Exchange rate of the invoice (reais for one unit)')" :options="rateOptions" />
      <p v-if="!rates.length && !busy" class="lf-muted">{{ t('librefinance', 'No exchange rate is recorded up to the date of issue. The invoice cannot be saved without one.') }}</p>
      <NcButton v-if="manager && !adding" variant="tertiary" data-testid="foreign-rate-add" @click="beginRate">{{ t('librefinance', 'Record a rate') }}</NcButton>
      <div v-if="adding" class="lf-filter-row" data-testid="foreign-rate-form">
        <NcTextField v-model="newRate.rate" :label="t('librefinance', 'Exchange rate')" inputmode="decimal" />
        <LfDateField id="lf-foreign-rate-date" v-model="newRate.effectiveOn" :label="t('librefinance', 'Date of the rate')" />
        <NcTextField v-model="newRate.sourceRef" :label="t('librefinance', 'Source, such as PTAX-venda')" maxlength="96" />
        <NcButton :disabled="busy || !newRate.rate || !newRate.sourceRef" data-testid="foreign-rate-save" @click="addRate">{{ t('librefinance', 'Save rate') }}</NcButton>
      </div>
      <fieldset v-for="(line, index) in form.lines" :key="index" class="lf-foreign-line">
        <legend>{{ t('librefinance', 'Item {number}', { number: index + 1 }, { escape: false, sanitize: false }) }}</legend>
        <div class="lf-filter-row">
          <NcTextField v-model="line.description" :label="t('librefinance', 'Description')" required maxlength="255" />
          <NcTextField v-model="line.quantity" :label="t('librefinance', 'Quantity')" inputmode="numeric" required />
          <NcTextField v-model="line.price" :label="t('librefinance', 'Unit price in {currency}', { currency: form.currency }, { escape: false, sanitize: false })" inputmode="decimal" required />
          <NcButton v-if="form.lines.length > 1" variant="tertiary" @click="form.lines.splice(index, 1)">{{ t('librefinance', 'Remove') }}</NcButton>
        </div>
      </fieldset>
      <NcButton variant="secondary" @click="form.lines.push(empty())">{{ t('librefinance', 'Add item') }}</NcButton>
      <p v-if="total" data-testid="foreign-total" aria-live="polite">{{ t('librefinance', 'Total') }}: <strong>{{ foreign(total) }}</strong>
        <template v-if="estimate !== null"> = {{ money(estimate, { currency: 'BRL' }) }}</template></p>
      <p class="lf-muted">{{ t('librefinance', 'Items have no taxes here. The books keep the amount in reais at this rate, and it does not change after the invoice is confirmed.') }}</p>
      <div class="lf-form-actions"><NcButton variant="primary" type="submit" data-testid="foreign-save" :disabled="busy || !total || !form.rateId || !form.contactId">{{ t('librefinance', 'Save draft') }}</NcButton></div>
    </form>
  </NcDialog>
</template>

<style scoped>
.lf-foreign-line { border: 0; padding: 0; margin: 0; }
</style>
