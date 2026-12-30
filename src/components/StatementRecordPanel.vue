<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { mdiPlus, mdiSwapHorizontal } from '@mdi/js'
import LfSearchField from './LfSearchField.vue'
import LfSelect from './LfSelect.vue'
import { categoryOptions, documentCounterparts } from '../categories.js'
import { formatLedgerDate } from '../date.js'
import { latestRequest } from '../latestRequest.js'
import { financeError, financeRead, recordStatementLine, statementRecordError } from '../services/api.js'
import { bankSuggestion } from '../services/bankRules.js'
import { nearAmountRange, openBillChoices, recordableCategory } from '../statementRecord.js'

// Records the money of a statement line that is not in LibreFinance yet and reviews the
// line in the same step. The host shows the line itself and ways to match existing entries.
const props = defineProps({
  // { id, accountId, amountMinor, date, description }
  line: { type: Object, required: true },
  disabled: { type: Boolean, default: false },
})
const emit = defineEmits(['recorded', 'step', 'busy', 'outdated'])
const w = inject('lfWorkspace')
const spaceId = computed(() => Number(w.activeId.value))
const incoming = computed(() => Number(props.line.amountMinor) > 0)
const amount = computed(() => Math.abs(Number(props.line.amountMinor)))
const canPay = computed(() => w.modulesLoadedFor.value === spaceId.value
  && w.modules.value.some(module => module.id === 'librefinance_obligations' && module.enabled))
let alive = true
const request = latestRequest()
onBeforeUnmount(() => { alive = false; request.stop() })

// '' (choose what it is), 'bill', 'entry' or 'transfer'.
const step = ref('')
const bill = ref(null)
const busy = ref(false)
const error = ref('')
watch(step, value => emit('step', value))
watch(busy, value => emit('busy', value))

// Open bills: near amounts first; a typed search looks at all of them.
const bills = ref([])
const billsLoading = ref(false)
const billsError = ref('')
const search = ref('')
let billsRequest = 0
const MAX_PAGES = 5
async function loadBills() {
  if (!canPay.value) return
  const token = ++billsRequest
  const signal = request.start()
  const term = search.value.trim()
  const query = new URLSearchParams({ state: 'planned', direction: incoming.value ? 'in' : 'out' })
  if (term) query.set('search', term)
  else {
    const near = nearAmountRange(amount.value)
    query.set('amountMin', String(near.min))
    query.set('amountMax', String(near.max))
  }
  billsLoading.value = true
  billsError.value = ''
  try {
    const items = []
    // The server sorts by date, so the closest amount may be beyond the first page.
    for (let page = 0; page < MAX_PAGES; page++) {
      const result = await financeRead('librefinance', spaceId.value, '/activity?' + query.toString(), signal)
      if (!alive || token !== billsRequest) return
      items.push(...result.items)
      if (!result.nextCursor) break
      query.set('cursor', result.nextCursor)
    }
    bills.value = openBillChoices(items, props.line.amountMinor, props.line.date)
  } catch (cause) {
    if (!alive || token !== billsRequest) return
    bills.value = []
    billsError.value = financeError(cause)
  } finally {
    if (alive && token === billsRequest) billsLoading.value = false
  }
}
// Typing again abandons the search in progress; the field always sends the final text next.
function interruptSearch() {
  if (!billsLoading.value) return
  billsRequest++
  request.stop()
}
function applySearch(value) {
  if (value === search.value && !billsLoading.value) return
  search.value = value
  loadBills()
}
watch(canPay, loadBills, { immediate: true })

// What a classification rule of the workspace suggests. Optional: without it the panel works as before.
const suggestion = ref(null)
bankSuggestion(spaceId.value, props.line.id).then(found => { if (alive) suggestion.value = found }, () => {})
const suggestedBill = computed(() => bills.value.find(item => suggestion.value?.obligationId
  && Number(item.obligationId) === suggestion.value.obligationId))
const suggestedCategory = computed(() => categoryChoices.value.find(option => suggestion.value?.categoryId
  && Number(option.value) === suggestion.value.categoryId))
function useSuggestedCategory() {
  choose('entry')
  categoryId.value = suggestedCategory.value.value
}
function billNote(item) {
  if (item.leftMinor === 0) return t('librefinance', 'Same amount')
  return item.leftMinor > 0
    ? t('librefinance', 'Partial payment: {amount} will stay open', { amount: w.money(item.leftMinor) }, { escape: false, sanitize: false })
    : t('librefinance', 'The statement has {amount} more than this bill', { amount: w.money(-item.leftMinor) }, { escape: false, sanitize: false })
}

const description = ref('')
const categoryId = ref(0)
const counterId = ref(0)
const otherBankId = ref(0)
const categoryChoices = computed(() => {
  const options = categoryOptions(w.categoryRecords.value, recordableCategory(w.categoryRecords.value, props.line.amountMinor))
  return options.length ? [...options, { value: 0, label: t('librefinance', 'No category') }] : []
})
const counterChoices = computed(() => documentCounterparts(w.accounts.value, w.categoryRecords.value,
  incoming.value ? 'income' : 'expense', step.value === 'bill' ? bill.value?.categoryId : null)
  .map(account => ({ value: Number(account.id), label: account.name })))
const otherBanks = computed(() => w.banks.value.filter(bank => bank.active !== false && Number(bank.id) !== Number(props.line.accountId))
  .map(bank => ({ value: Number(bank.id), label: bank.name, account: bank })))
// With a category the ledger account is already known; otherwise ask only when there is a choice.
const asksCounter = computed(() => counterChoices.value.length > 1
  && (step.value === 'bill' || (step.value === 'entry' && categoryId.value !== '' && !Number(categoryId.value))))
const soleCounter = () => counterChoices.value.length === 1 ? counterChoices.value[0].value : 0

function choose(next, item = null) {
  error.value = ''
  bill.value = item
  // The name the bank told says more than its standard text; both fit the 255 of an entry.
  description.value = [props.line.counterparty, props.line.description].filter(Boolean).join(' · ').slice(0, 255)
  categoryId.value = categoryChoices.value.length ? '' : 0
  otherBankId.value = otherBanks.value.length === 1 ? otherBanks.value[0].value : 0
  step.value = next
  // A bill suggests the account of its own category.
  const category = item?.categoryId ? w.categoryRecords.value.find(c => Number(c.id) === Number(item.categoryId)) : null
  const suggested = Number(category?.effective_account_id) || 0
  counterId.value = counterChoices.value.some(option => option.value === suggested) ? suggested : soleCounter()
}
const valid = computed(() => {
  if (step.value === 'transfer') return otherBanks.value.some(bank => bank.value === Number(otherBankId.value))
  if (step.value === 'entry') {
    if (!description.value.trim() || categoryId.value === '') return false
    if (Number(categoryId.value)) return true
  }
  return counterChoices.value.some(option => option.value === Number(counterId.value))
})

// One key per filled form: an unchanged retry after a lost answer never records twice.
let operationKey = ''
// The server found the other side of a transfer with this amount; only the user can tell it apart.
const maybeTransfer = ref(false)
watch([step, bill, description, categoryId, counterId, otherBankId], () => { operationKey = ''; maybeTransfer.value = false })
function newKey() {
  return 'stmt:' + Array.from(globalThis.crypto.getRandomValues(new Uint8Array(16)),
    byte => byte.toString(16).padStart(2, '0')).join('')
}
// Going back after a possible transfer looks for its entry, which may be newer than the search.
function back() {
  if (maybeTransfer.value) emit('outdated')
  step.value = ''
}
async function record(separateMoney = false) {
  if (!valid.value || busy.value || props.disabled || !w.writable.value) return
  operationKey ||= newKey()
  const data = { kind: { bill: 'payment', entry: 'entry', transfer: 'transfer' }[step.value], operationKey }
  if (step.value === 'bill') Object.assign(data, { obligationId: bill.value.obligationId, counterAccountId: Number(counterId.value) })
  else if (step.value === 'transfer') data.counterAccountId = Number(otherBankId.value)
  else {
    data.description = description.value.trim()
    if (Number(categoryId.value)) data.categoryId = Number(categoryId.value)
    else data.counterAccountId = Number(counterId.value)
  }
  if (separateMoney) data.separateMoney = true
  busy.value = true
  error.value = ''
  maybeTransfer.value = false
  try {
    const result = await recordStatementLine(spaceId.value, props.line.id, data)
    if (alive) emit('recorded', result)
  } catch (cause) {
    if (alive) {
      error.value = statementRecordError(cause)
      maybeTransfer.value = cause?.response?.data?.error === 'transfer_already_recorded'
    }
  } finally {
    if (alive) busy.value = false
  }
}
</script>

<template>
  <section class="lf-statement-record" data-testid="statement-record"
    :aria-label="t('librefinance', 'Record this movement')">
    <template v-if="!step">
      <p class="lf-dialog-help">
        {{ t('librefinance', 'Say what this money is. LibreFinance records it with the date, account and amount of the statement and marks the line as reviewed.') }}
      </p>
      <NcNoteCard v-if="suggestion" type="info" data-testid="statement-suggestion">
        <p>{{ t('librefinance', 'The rule “{rule}” suggests: {what}', { rule: suggestion.ruleName,
          what: [suggestion.categoryName, suggestion.contactName].filter(Boolean).join(' · ') }, { escape: false, sanitize: false }) }}</p>
        <div class="lf-statement-choices">
          <NcButton v-if="suggestedBill" variant="secondary" :disabled="disabled" data-testid="statement-suggested-bill"
            @click="choose('bill', suggestedBill)">
            {{ incoming ? t('librefinance', 'Receive {bill}', { bill: suggestedBill.description }, { escape: false, sanitize: false })
              : t('librefinance', 'Pay {bill}', { bill: suggestedBill.description }, { escape: false, sanitize: false }) }}
          </NcButton>
          <NcButton v-if="suggestedCategory" variant="secondary" :disabled="disabled" data-testid="statement-suggested-category"
            @click="useSuggestedCategory">
            {{ t('librefinance', 'Use the category {category}', { category: suggestion.categoryName }, { escape: false, sanitize: false }) }}
          </NcButton>
          <NcButton v-if="suggestion.contactName && canPay && !suggestedBill" variant="secondary" :disabled="disabled || billsLoading"
            @click="applySearch(suggestion.contactName)">
            {{ t('librefinance', 'Look for bills of {contact}', { contact: suggestion.contactName }, { escape: false, sanitize: false }) }}
          </NcButton>
        </div>
      </NcNoteCard>
      <template v-if="canPay">
        <h4 class="lf-dialog-section-heading">
          {{ search.trim()
            ? (incoming ? t('librefinance', 'Open bills to receive') : t('librefinance', 'Open bills to pay'))
            : (incoming ? t('librefinance', 'Open bills to receive with a similar amount') : t('librefinance', 'Open bills to pay with a similar amount')) }}
        </h4>
        <LfSearchField :model-value="search" :disabled="disabled" :searching="billsLoading"
          :label="t('librefinance', 'Search all open bills')" @typing="interruptSearch" @search="applySearch" />
        <NcNoteCard v-if="billsError" type="error" role="alert">{{ billsError }}</NcNoteCard>
        <NcLoadingIcon v-else-if="billsLoading && !bills.length" :size="24" />
        <p v-else-if="!bills.length" class="lf-dialog-help" role="status">
          {{ search.trim() ? t('librefinance', 'No open bill found.') : t('librefinance', 'No open bill has a similar amount.') }}
        </p>
        <ul v-else class="lf-statement-bills" :class="{ 'lf-refreshing': billsLoading }" :aria-busy="billsLoading" :inert="billsLoading">
          <li v-for="item in bills" :key="item.obligationId" :data-obligation-id="item.obligationId">
            <span>
              <strong>{{ item.description }}</strong>
              <small>{{ t('librefinance', 'Due on {date}', { date: formatLedgerDate(item.date) }) }} · {{ w.money(Math.abs(item.amountMinor)) }} · {{ billNote(item) }}</small>
            </span>
            <NcButton :variant="item.leftMinor === 0 ? 'primary' : 'secondary'" :disabled="disabled || item.leftMinor < 0"
              :aria-label="t('librefinance', 'Use this money in {bill}', { bill: item.description }, { escape: false, sanitize: false })"
              @click="choose('bill', item)">
              {{ incoming ? t('librefinance', 'Receive') : t('librefinance', 'Pay') }}
            </NcButton>
          </li>
        </ul>
        <h4 v-if="bills.length" class="lf-dialog-section-heading">{{ t('librefinance', 'It is not one of these bills') }}</h4>
      </template>
      <div class="lf-statement-choices">
        <NcButton :variant="bills.length || billsLoading ? 'secondary' : 'primary'" :disabled="disabled" data-testid="statement-record-entry" @click="choose('entry')">
          <template #icon><NcIconSvgWrapper :path="mdiPlus" :size="20" /></template>
          {{ incoming ? t('librefinance', 'Record as income') : t('librefinance', 'Record as expense') }}
        </NcButton>
        <NcButton v-if="otherBanks.length" variant="secondary" :disabled="disabled" data-testid="statement-record-transfer"
          @click="choose('transfer')">
          <template #icon><NcIconSvgWrapper :path="mdiSwapHorizontal" :size="20" /></template>
          {{ t('librefinance', 'It is a transfer between my accounts') }}
        </NcButton>
      </div>
    </template>

    <form v-else class="lf-dialog-form" @submit.prevent="record()">
      <h4 class="lf-dialog-section-heading">
        {{ step === 'transfer' ? t('librefinance', 'Transfer between my accounts')
          : step === 'bill' ? (incoming ? t('librefinance', 'Receive an open bill') : t('librefinance', 'Pay an open bill'))
            : incoming ? t('librefinance', 'New income') : t('librefinance', 'New expense') }}
      </h4>
      <NcNoteCard v-if="error" :type="maybeTransfer ? 'warning' : 'error'" role="alert">
        {{ error }}
        <NcButton v-if="maybeTransfer" variant="secondary" :disabled="busy" @click="record(true)">
          {{ t('librefinance', 'It is different money: record anyway') }}
        </NcButton>
      </NcNoteCard>
      <div v-if="step === 'bill'" class="lf-dialog-summary">
        <strong>{{ bill.description }}</strong>
        <small>{{ t('librefinance', 'Due on {date}', { date: formatLedgerDate(bill.date) }) }} · {{ w.money(Math.abs(bill.amountMinor)) }} · {{ billNote(bill) }}</small>
      </div>
      <template v-if="step === 'entry'">
        <NcTextField v-model="description" :label="t('librefinance', 'Description')" maxlength="255" required :disabled="busy" />
        <LfSelect v-if="categoryChoices.length" id="lf-statement-category" v-model="categoryId"
          :label="t('librefinance', 'Category')" :options="categoryChoices" :disabled="busy" />
      </template>
      <LfSelect v-if="step === 'transfer'" id="lf-statement-bank" v-model="otherBankId"
        :label="incoming ? t('librefinance', 'Account the money came from') : t('librefinance', 'Account the money went to')"
        :options="otherBanks" :disabled="busy" />
      <LfSelect v-if="asksCounter" id="lf-statement-counter" v-model="counterId"
        :label="incoming ? t('librefinance', 'Income account') : t('librefinance', 'Expense account')"
        :options="counterChoices" :disabled="busy" />
      <NcNoteCard v-if="step !== 'transfer' && !counterChoices.length" type="warning">
        {{ t('librefinance', 'An active financial account and compatible classification account must be registered in More tools → Chart of accounts.') }}
      </NcNoteCard>
      <p class="lf-dialog-help">{{ t('librefinance', 'Nothing is sent to the bank: this money already moved.') }}</p>
      <div class="lf-form-actions">
        <NcButton variant="tertiary" :disabled="busy" @click="back">{{ t('librefinance', 'Back') }}</NcButton>
        <NcButton variant="primary" type="submit" :disabled="busy || disabled || !valid">
          {{ busy ? t('librefinance', 'Recording…') : t('librefinance', 'Record and mark as reviewed') }}
        </NcButton>
      </div>
    </form>
  </section>
</template>

<style scoped>
.lf-statement-record { display: grid; gap: 12px; min-width: 0; }
.lf-statement-choices { display: flex; flex-wrap: wrap; gap: 9px; }
.lf-statement-bills { display: grid; gap: 8px; margin: 0; padding: 0; list-style: none; }
.lf-statement-bills li {
  display: flex; align-items: center; justify-content: space-between; gap: 12px;
  padding: 9px 12px; border: 1px solid var(--color-border); border-radius: var(--border-radius-large);
}
.lf-statement-bills li > span { display: grid; min-width: 0; overflow-wrap: anywhere; }
.lf-statement-bills li > :deep(.button-vue) { flex-shrink: 0; }
.lf-statement-record h4 { font-size: 0.95rem; }
.lf-statement-bills small { color: var(--color-text-maxcontrast); }
</style>
