<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import LfSearchField from './LfSearchField.vue'
import LfSelect from './LfSelect.vue'
import { documentCounterparts } from '../categories.js'
import { formatLedgerDate } from '../date.js'
import { latestRequest } from '../latestRequest.js'
import { financeApi, financeError, financeRead, recordStatementLine, statementRecordError } from '../services/api.js'
import { MAX_GROUP, PASSAGE_CODE, groupBillChoices, groupCounterpart, passageAccount } from '../statementRecord.js'

// One statement line that paid or received several open bills: the user ticks them until
// the amounts add up to the line. Each bill keeps its own payment.
const props = defineProps({
  // { id, accountId, amountMinor, date }
  line: { type: Object, required: true },
  disabled: { type: Boolean, default: false },
})
const emit = defineEmits(['recorded', 'back', 'busy'])
const w = inject('lfWorkspace')
const spaceId = computed(() => Number(w.activeId.value))
const incoming = computed(() => Number(props.line.amountMinor) > 0)
const total = computed(() => Math.abs(Number(props.line.amountMinor)))
const direction = computed(() => incoming.value ? 'income' : 'expense')
let alive = true
const request = latestRequest()
onBeforeUnmount(() => { alive = false; request.stop() })

const bills = ref([])
const loading = ref(false)
const loadError = ref('')
const search = ref('')
const more = ref(false)
let generation = 0
const MAX_PAGES = 5
async function load() {
  const token = ++generation
  const signal = request.start()
  const query = new URLSearchParams({ state: 'planned', direction: incoming.value ? 'in' : 'out' })
  if (search.value.trim()) query.set('search', search.value.trim())
  loading.value = true
  loadError.value = ''
  try {
    const items = []
    let cursor = null
    for (let page = 0; page < MAX_PAGES; page++) {
      const result = await financeRead('librefinance', spaceId.value, '/activity?' + query.toString(), signal)
      if (!alive || token !== generation) return
      items.push(...result.items)
      cursor = result.nextCursor
      if (!cursor) break
      query.set('cursor', cursor)
    }
    bills.value = groupBillChoices(items, props.line.amountMinor)
    more.value = Boolean(cursor)
  } catch (cause) {
    if (!alive || token !== generation) return
    bills.value = []
    loadError.value = financeError(cause)
  } finally {
    if (alive && token === generation) loading.value = false
  }
}
load()
function interruptSearch() {
  if (!loading.value) return
  generation++
  request.stop()
}
function applySearch(value) {
  if (value === search.value && !loading.value) return
  search.value = value
  load()
}

// Ticked bills stay while another search is shown: { bill, text }.
const chosen = ref([])
const entryOf = bill => chosen.value.find(entry => entry.bill.obligationId === bill.obligationId)
const shown = computed(() => [...chosen.value.map(entry => entry.bill),
  ...bills.value.filter(bill => !entryOf(bill))])
function toggle(bill, on) {
  if (!on) chosen.value = chosen.value.filter(entry => entry.bill.obligationId !== bill.obligationId)
  else if (!entryOf(bill) && chosen.value.length < MAX_GROUP) {
    chosen.value = [...chosen.value, { bill, text: w.amountInput(Math.abs(Number(bill.amountMinor))) }]
  }
}
function minorOf(entry) {
  try { return w.parseMoney(entry.text) } catch { return 0 }
}
const amountValid = entry => minorOf(entry) > 0 && minorOf(entry) <= Math.abs(Number(entry.bill.amountMinor))
const sum = computed(() => chosen.value.reduce((value, entry) => value + minorOf(entry), 0))
const left = computed(() => total.value - sum.value)

const counterId = ref(0)
const counterChoices = computed(() => documentCounterparts(w.accounts.value, w.categoryRecords.value, direction.value, null)
  .map(account => ({ value: Number(account.id), label: account.name })))
watch(counterChoices, options => {
  if (!options.some(option => option.value === Number(counterId.value))) {
    counterId.value = options.length === 1 ? options[0].value : 0
  }
}, { immediate: true })
const ownCounter = bill => groupCounterpart(bill, w.accounts.value, w.categoryRecords.value, direction.value)
// Asked once, for the bills whose category does not tell the account.
const asksCounter = computed(() => counterChoices.value.length > 1 && chosen.value.some(entry => !ownCounter(entry.bill)))
const counterOf = bill => ownCounter(bill) || Number(counterId.value)
const busy = ref(false)
const error = ref('')
watch(busy, value => emit('busy', value))
const valid = computed(() => chosen.value.length > 0 && left.value === 0
  && chosen.value.every(entry => amountValid(entry) && counterOf(entry.bill) > 0))

// One key per filled form: an unchanged retry after a lost answer never records twice.
let operationKey = ''
const payments = computed(() => chosen.value.map(entry => ({ obligationId: entry.bill.obligationId,
  amountMinor: minorOf(entry), counterAccountId: counterOf(entry.bill) })))
watch(payments, () => { operationKey = '' })
const newKey = () => Array.from(globalThis.crypto.getRandomValues(new Uint8Array(16)),
  byte => byte.toString(16).padStart(2, '0')).join('')
const accountRequest = 'grouped-' + newKey()
// Created by the first group of the workspace; its balance goes back to zero after each one.
let createdPassage = 0
async function passage() {
  const existing = passageAccount(w.accounts.value, props.line.accountId)
  if (existing) return Number(existing.id)
  createdPassage ||= Number((await financeApi('librefinance', spaceId.value, '/accounts', 'POST', {
    code: PASSAGE_CODE, name: t('librefinance', 'Grouped payments'), class: 'asset', isBank: true,
    clientRequestId: accountRequest,
  })).id)
  return createdPassage
}
async function record() {
  if (!valid.value || busy.value || props.disabled || !w.writable.value) return
  operationKey ||= 'stmt:' + newKey()
  const data = { kind: 'payments', operationKey, payments: payments.value }
  busy.value = true
  error.value = ''
  try {
    data.counterAccountId = await passage()
    const result = await recordStatementLine(spaceId.value, props.line.id, data)
    if (alive) emit('recorded', result)
  } catch (cause) {
    if (alive) error.value = statementRecordError(cause)
  } finally {
    if (alive) busy.value = false
  }
}
</script>

<template>
  <form class="lf-dialog-form lf-statement-group" data-testid="statement-group" @submit.prevent="record">
    <h4 class="lf-dialog-section-heading">
      {{ incoming ? t('librefinance', 'Receive several bills') : t('librefinance', 'Pay several bills') }}
    </h4>
    <p class="lf-dialog-help">
      {{ t('librefinance', 'Select the bills in this movement until the amounts add up to {amount}.', { amount: w.money(total) }, { escape: false, sanitize: false }) }}
    </p>
    <LfSearchField :model-value="search" :disabled="busy" :searching="loading"
      :label="t('librefinance', 'Search all open bills')" @typing="interruptSearch" @search="applySearch" />
    <NcNoteCard v-if="loadError" type="error" role="alert">{{ loadError }}</NcNoteCard>
    <NcLoadingIcon v-else-if="loading && !shown.length" :size="24" />
    <p v-else-if="!shown.length" class="lf-dialog-help" role="status">{{ t('librefinance', 'No open bill found.') }}</p>
    <ul v-if="shown.length" class="lf-statement-group-list" :aria-busy="loading">
      <li v-for="bill in shown" :key="bill.obligationId" :data-obligation-id="bill.obligationId">
        <NcCheckboxRadioSwitch type="checkbox" :model-value="Boolean(entryOf(bill))" :disabled="busy"
          @update:model-value="on => toggle(bill, on)">
          <span class="lf-statement-group-bill">
            <strong>{{ bill.description }}</strong>
            <small>{{ t('librefinance', 'Due on {date}', { date: formatLedgerDate(bill.date) }) }} · {{ w.money(Math.abs(bill.amountMinor)) }}</small>
          </span>
        </NcCheckboxRadioSwitch>
        <NcTextField v-if="entryOf(bill)" v-model="entryOf(bill).text" inputmode="decimal" :disabled="busy"
          :label="t('librefinance', 'Amount')" :error="!amountValid(entryOf(bill))"
          :helper-text="amountValid(entryOf(bill)) ? '' : t('librefinance', 'Up to {amount}', { amount: w.money(Math.abs(bill.amountMinor)) }, { escape: false, sanitize: false })" />
      </li>
    </ul>
    <p v-if="more" class="lf-dialog-help">{{ t('librefinance', 'There are more open bills. Use the search to find them.') }}</p>
    <LfSelect v-if="asksCounter" id="lf-statement-group-counter" v-model="counterId"
      :label="incoming ? t('librefinance', 'Income account of bills without a category') : t('librefinance', 'Expense account of bills without a category')"
      :options="counterChoices" :disabled="busy" />
    <p class="lf-statement-group-total" role="status" data-testid="statement-group-total">
      <template v-if="left === 0">{{ t('librefinance', 'The amounts add up to this movement.') }}</template>
      <template v-else-if="left > 0">{{ t('librefinance', '{amount} left to select', { amount: w.money(left) }, { escape: false, sanitize: false }) }}</template>
      <template v-else>{{ t('librefinance', '{amount} more than this movement', { amount: w.money(-left) }, { escape: false, sanitize: false }) }}</template>
    </p>
    <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
    <p class="lf-dialog-help">
      {{ t('librefinance', 'Each bill gets its own payment, through the account “Grouped payments”, which LibreFinance creates the first time. Nothing is sent to the bank: this money already moved.') }}
    </p>
    <div class="lf-form-actions">
      <NcButton variant="tertiary" :disabled="busy" @click="emit('back')">{{ t('librefinance', 'Back') }}</NcButton>
      <NcButton variant="primary" type="submit" :disabled="busy || disabled || !valid">
        {{ busy ? t('librefinance', 'Recording…') : t('librefinance', 'Record and mark as reviewed') }}
      </NcButton>
    </div>
  </form>
</template>

<style scoped>
.lf-statement-group-list { display: grid; gap: 8px; margin: 0; padding: 0; list-style: none; max-height: 45vh; overflow-y: auto; }
.lf-statement-group-list li {
  display: grid; grid-template-columns: minmax(0, 1fr); gap: 6px; padding: 6px 12px;
  border: 1px solid var(--color-border); border-radius: var(--border-radius-large);
}
.lf-statement-group-bill { display: grid; min-width: 0; overflow-wrap: anywhere; }
.lf-statement-group-bill small { color: var(--color-text-maxcontrast); }
.lf-statement-group-total { margin: 0; font-weight: 600; }
</style>
