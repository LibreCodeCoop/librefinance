<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// The invoice or bill that one movement pays, in whole or in part.
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import LfAccountName from './LfAccountName.vue'
import LfContactName from './LfContactName.vue'
import LfSearchField from './LfSearchField.vue'
import LfSelect from './LfSelect.vue'
import { defaultCounterpart, documentCounterparts } from '../categories.js'
import { formatLedgerDate } from '../date.js'
import { documentChoices } from '../movementLinks.js'
import { latestRequest } from '../latestRequest.js'
import { financeError, financeRead } from '../services/api.js'
import { createMovementLinker, movementLinkError, openDocument } from '../services/movementLinks.js'

const props = defineProps({
  // A row of the movements list; null keeps the dialog closed.
  row: { type: Object, default: null },
})
const emit = defineEmits(['close', 'linked'])
const w = inject('lfWorkspace')

const records = ref([])
const more = ref(false)
const chosenId = ref(0)
const search = ref('')
const loading = ref(false)
const saving = ref(false)
const error = ref('')
const counterId = ref(0)
// A draft was confirmed: the lists behind are out of date even when nothing was linked.
const confirmed = ref(false)
let generation = 0
const request = latestRequest()
let link = createMovementLinker()

const outgoing = computed(() => props.row?.kind === 'out')
const amount = computed(() => Math.abs(Number(props.row?.amountMinor || 0)))
const contactNameOf = id => [...w.contacts.value, ...(w.otherContacts?.value || [])]
  .find(contact => Number(contact.id) === Number(id))?.name || ''
const choices = computed(() => props.row ? documentChoices(records.value, props.row, contactNameOf) : [])
const chosen = computed(() => choices.value.find(record => record.id === Number(chosenId.value)) || null)
const counterChoices = computed(() => documentCounterparts(w.accounts.value, w.categoryRecords.value,
  outgoing.value ? 'expense' : 'income', chosen.value?.category_id)
  .map(account => ({ value: Number(account.id), label: account.name })))
const needsCounter = computed(() => props.row?.source === 'statement' && chosen.value)
// By document, not by object: a refresh of the list keeps the account that was chosen.
watch(() => chosen.value?.id, () => {
  counterId.value = defaultCounterpart(counterChoices.value, w.categoryRecords.value, chosen.value?.category_id)
})
const valid = computed(() => Boolean(chosen.value)
  && (!needsCounter.value || counterChoices.value.some(option => option.value === Number(counterId.value))))
const money = minor => w.money(minor, props.row)

async function look() {
  if (!props.row) return
  const token = ++generation
  const signal = request.start()
  const spaceId = Number(w.activeId.value)
  const term = search.value.trim()
  loading.value = true
  error.value = ''
  try {
    // Confirming a draft is a manager's decision, so only managers may link to one.
    const statuses = ['issued', 'partially_paid', ...(w.manager.value ? ['draft'] : [])]
    const pages = await Promise.all(statuses.map(status => {
      const query = new URLSearchParams({ kind: outgoing.value ? 'bill' : 'invoice', status,
        amountMin: String(amount.value), order: 'due_desc' })
      if (term) query.set('search', term)
      return financeRead('librefinance_invoicing', spaceId, '/invoices?' + query.toString(), signal)
    }))
    if (token !== generation) return
    records.value = pages.flatMap(page => page.invoices)
    more.value = pages.some(page => page.nextAfterId)
  } catch (cause) {
    if (token === generation) error.value = financeError(cause)
  } finally {
    if (token === generation) loading.value = false
  }
}
// Typing again abandons the search in progress; the field always sends the final text next.
function interruptSearch() {
  if (!loading.value) return
  generation++
  request.stop()
}
function applySearch(value) {
  if (value === search.value && !loading.value) return
  search.value = value
  look()
}
watch(() => [Number(w.activeId.value), props.row], () => {
  generation++
  request.stop()
  link = createMovementLinker()
  records.value = []
  more.value = false
  chosenId.value = 0
  confirmed.value = false
  search.value = ''
  loading.value = false
  saving.value = false
  error.value = ''
  look()
}, { immediate: true })
onBeforeUnmount(() => { generation++; request.stop() })

function note(record) {
  return record.leftMinor === 0 ? t('librefinance', 'Same amount')
    : t('librefinance', 'Partial payment: {amount} will stay open', { amount: money(record.leftMinor) }, { escape: false, sanitize: false })
}
function close() {
  if (!saving.value) emit('close', confirmed.value)
}
async function submit() {
  if (!valid.value || saving.value || !w.writable.value) return
  const spaceId = Number(w.activeId.value)
  const token = ++generation
  loading.value = false
  saving.value = true
  error.value = ''
  try {
    const target = chosen.value
    const detail = await openDocument(spaceId, target, target.status === 'draft', props.row.source === 'statement')
    if (token !== generation) return
    if (target.status !== detail.invoice.status) confirmed.value = true
    // A retry finds the document as it is now, already confirmed.
    records.value = records.value.map(record => record.id === target.id ? { ...record, ...detail.invoice } : record)
    await link(spaceId, detail, props.row, counterId.value)
    if (token !== generation) return
    saving.value = false
    emit('linked', target)
  } catch (cause) {
    if (token === generation) error.value = movementLinkError(cause)
  } finally {
    if (token === generation) saving.value = false
  }
}
</script>

<template>
  <NcDialog v-if="row" :open="true" size="normal" content-classes="lf-finance-dialog-content"
    :name="t('librefinance', 'Link to an invoice')" :no-close="saving" @update:open="!$event && close()">
    <form class="lf-dialog-form" data-testid="link-invoice" @submit.prevent="submit">
      <p>{{ outgoing
        ? t('librefinance', 'Choose the purchase this money paid. It can be a partial payment: link the other movements to the same purchase.')
        : t('librefinance', 'Choose the sale this money paid. It can be a partial payment: link the other movements to the same sale.') }}</p>
      <div class="lf-dialog-summary">
        <strong>{{ row.counterparty || row.description }}</strong>
        <span v-if="row.counterparty">{{ row.description }}</span>
        <span>{{ formatLedgerDate(row.date) }} · <LfAccountName :id="row.accountId" /> ·
          <strong :class="outgoing ? 'lf-amount-out' : 'lf-amount-in'">{{ money(amount) }}</strong></span>
        <span v-if="row.source === 'statement'">{{ t('librefinance', 'From the bank, not reviewed yet: it will be recorded as this payment.') }}</span>
      </div>
      <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
      <LfSearchField :model-value="search" :disabled="saving" :searching="loading"
        :label="t('librefinance', 'Search by number or contact')" @typing="interruptSearch" @search="applySearch" />
      <NcLoadingIcon v-if="loading && !choices.length" :size="24" />
      <div v-else :class="{ 'lf-refreshing': loading }" :aria-busy="loading" :inert="loading">
        <p v-if="!choices.length" class="lf-dialog-help" role="status">
          {{ t('librefinance', 'No open document has room for this amount.') }}
        </p>
        <div v-else class="lf-link-list" role="radiogroup" :aria-label="t('librefinance', 'Open documents')">
          <NcCheckboxRadioSwitch v-for="record in choices" :key="record.id" v-model="chosenId" type="radio"
            name="lf-link-invoice" :value="record.id" :disabled="saving">
            <span class="lf-link-row" :data-invoice="record.id">
              <span>
                <LfContactName :id="record.contact_id" />
                <strong>{{ record.number }}</strong>
                <small>{{ t('librefinance', 'Due on {date}', { date: formatLedgerDate(record.due_on) }) }} · {{ note(record) }}</small>
                <small v-if="record.status === 'draft'">{{ t('librefinance', 'Draft: it will be confirmed before linking.') }}</small>
              </span>
              <strong>{{ money(amount + record.leftMinor) }}</strong>
            </span>
          </NcCheckboxRadioSwitch>
        </div>
        <p v-if="more" class="lf-dialog-help">{{ t('librefinance', 'There are more documents. Search by number or contact to find another one.') }}</p>
      </div>
      <LfSelect v-if="needsCounter && counterChoices.length > 1" id="lf-link-invoice-counter" v-model="counterId"
        :label="outgoing ? t('librefinance', 'Expense account') : t('librefinance', 'Income account')"
        :options="counterChoices" :disabled="saving" />
      <div class="lf-form-actions">
        <NcButton variant="tertiary" :disabled="saving" @click="close">{{ t('librefinance', 'Cancel') }}</NcButton>
        <NcButton variant="primary" type="submit" data-testid="link-confirm" :disabled="saving || !valid">
          {{ saving ? t('librefinance', 'Linking…')
            : chosen?.status === 'draft' ? t('librefinance', 'Confirm and link') : t('librefinance', 'Link') }}
        </NcButton>
      </div>
    </form>
  </NcDialog>
</template>

<style scoped>
.lf-link-list { display: grid; gap: 2px; max-height: 340px; overflow: auto; }
.lf-link-list :deep(.checkbox-content) { width: 100%; max-width: none; }
.lf-link-list :deep(.checkbox-content__wrapper), .lf-link-list :deep(.checkbox-content__text) { flex: 1; min-width: 0; }
.lf-link-row { display: flex; align-items: center; justify-content: space-between; gap: 12px; width: 100%; }
.lf-link-row > span { display: grid; flex: 1; min-width: 0; overflow-wrap: anywhere; }
.lf-link-row > strong { flex-shrink: 0; white-space: nowrap; }
.lf-link-row small { color: var(--color-text-maxcontrast); }
</style>
