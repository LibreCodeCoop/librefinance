<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Prepares (or edits) a payment batch: bank connection, date and time,
// open payables picked in bulk or free payments, and how each payee is paid.
// Nothing is paid here: the batch is saved as a draft and must be approved.
import { computed, inject, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import LfContactName from './LfContactName.vue'
import LfDateField from './LfDateField.vue'
import LfSelect from './LfSelect.vue'
import { financeApi } from '../services/api.js'
import { formatLedgerMoney, formatMinorUnits, parseMinorUnits } from '../money.js'
import {
  ACCOUNT_TYPES, MAX_BATCH_ITEMS, PIX_KEY_TYPES, buildItem, createPaymentBatch, destinationForm,
  methodLabel, paymentError, scheduleParts, scheduleSeconds, updatePaymentBatch,
} from '../services/paymentBatches.js'

const props = defineProps({
  open: { type: Boolean, default: false },
  spaceId: { type: Number, required: true },
  connections: { type: Array, default: () => [] },
  batch: { type: Object, default: null }, // detail of the batch being edited, or null for a new one
  pickOnOpen: { type: Boolean, default: false },
})
const emit = defineEmits(['close', 'saved'])
const w = inject('lfWorkspace')

const busy = ref(false)
const error = ref('')
const connectionId = ref(0)
const description = ref('')
const date = ref('')
const time = ref('09:00')
const bankScheduling = ref(false)
const counterAccountId = ref(0)
const rows = ref([])
const picking = ref(false)
const payables = ref([])
const payablesLoading = ref(false)
const payablesError = ref('')
const chosen = ref({})
const search = ref('')
let rowSeq = 0
let generation = 0

const connectionOptions = computed(() => props.connections
  .filter(c => c.status === 'active')
  .map(c => ({ value: c.id, label: (w.accountNameById?.(c.bankAccountId) || '#' + c.bankAccountId) + ' · ' + c.providerId })))
const counterOptions = computed(() => w.accounts.value
  .filter(a => a.active && a.kind !== 'group' && !a.is_bank)
  .map(a => ({ value: a.id, label: [a.code, a.name].filter(Boolean).join(' · ') })))
const methodOptions = ['pix_key', 'pix_account', 'ted', 'internal'].map(value => ({ value, label: methodLabel(value) }))
const keyTypeOptions = computed(() => PIX_KEY_TYPES.map(value => ({ value, label: keyTypeLabel(value) })))
const accountTypeOptions = computed(() => ACCOUNT_TYPES.map(value => ({ value, label: accountTypeLabel(value) })))
const hasPayables = computed(() => rows.value.some(row => row.obligationId || row.invoiceId))
const totalCents = computed(() => rows.value.reduce((sum, row) => sum + (row.amountCents || row.openCents || 0), 0))
const scheduledAt = computed(() => scheduleSeconds(date.value, time.value))
const visiblePayables = computed(() => {
  const term = search.value.trim().toLowerCase()
  const taken = new Set(rows.value.map(row => row.key))
  return payables.value.filter(p => !taken.has(p.key)
    && (!term || (p.label + ' ' + p.contactName).toLowerCase().includes(term)))
})
const valid = computed(() => !busy.value && connectionId.value && scheduledAt.value > 0
  && description.value.trim() !== '' && description.value.trim().length <= 140
  && rows.value.length > 0 && rows.value.length <= MAX_BATCH_ITEMS
  && (!hasPayables.value || counterAccountId.value)
  && rows.value.every(row => row.amountCents >= 0 && (!row.openCents || row.amountCents <= row.openCents)
    && (row.obligationId || row.invoiceId || row.amountCents > 0)))

function keyTypeLabel(value) {
  return { cpf: 'CPF', cnpj: 'CNPJ', email: t('librefinance', 'E-mail'), phone: t('librefinance', 'Phone'),
    evp: t('librefinance', 'Random key') }[value] || value
}
function accountTypeLabel(value) {
  return { checking: t('librefinance', 'Checking account'), savings: t('librefinance', 'Savings account'),
    payment: t('librefinance', 'Payment account'), salary: t('librefinance', 'Salary account') }[value] || value
}
function money(cents) {
  return formatLedgerMoney(Math.max(0, Number(cents) || 0), 'BRL')
}
function contact(id) {
  return w.contacts.value.find(c => Number(c.id) === Number(id)) || null
}
/** A payee CPF/CNPJ suggests the Pix key of the same number; the bank confirms it exists. */
function suggestedDestination(taxId) {
  const digits = String(taxId || '').replace(/\D/g, '')
  const form = destinationForm()
  if (digits.length === 11 || digits.length === 14) {
    form.keyType = digits.length === 11 ? 'cpf' : 'cnpj'
    form.key = digits
  }
  return form
}
function newRow(extra = {}) {
  const payee = contact(extra.contactId)
  const taxId = String(payee?.tax_id || '').replace(/\D/g, '')
  return {
    id: ++rowSeq, key: '', contactId: extra.contactId || 0, payeeName: payee?.name || '',
    payeeTaxId: taxId, description: '', amount: '', amountCents: 0, openCents: 0,
    obligationId: 0, invoiceId: 0, label: '', destination: suggestedDestination(taxId), ...extra,
  }
}
function setAmount(row, value) {
  row.amount = value
  try {
    row.amountCents = value === '' ? 0 : parseMinorUnits(value)
  } catch {
    row.amountCents = -1
  }
}
function setContact(row, id) {
  row.contactId = Number(id) || 0
  const payee = contact(id)
  row.payeeName = payee?.name || ''
  const taxId = String(payee?.tax_id || '').replace(/\D/g, '')
  if (taxId) {
    row.payeeTaxId = taxId
    if (row.destination.method === 'pix_key' && !row.destination.key) row.destination = suggestedDestination(taxId)
  }
}

async function pages(app, route, key, limit = 20) {
  const found = []
  let after = 0
  for (let page = 0; page < limit; page++) {
    const data = await financeApi(app, props.spaceId, route + (route.includes('?') ? '&' : '?') + 'afterId=' + after)
    found.push(...(data[key] || []))
    if (!data.nextAfterId) break
    after = Number(data.nextAfterId)
  }
  return found
}
async function loadPayables() {
  const token = ++generation
  payablesLoading.value = true
  payablesError.value = ''
  chosen.value = {}
  try {
    const results = await Promise.allSettled([
      pages('librefinance_obligations', '/obligations?kind=payable&status=open', 'obligations'),
      pages('librefinance_obligations', '/obligations?kind=payable&status=partial', 'obligations'),
      pages('librefinance_invoicing', '/invoices?kind=bill&status=issued', 'invoices'),
      pages('librefinance_invoicing', '/invoices?kind=bill&status=partially_paid', 'invoices'),
    ])
    if (token !== generation) return
    const list = []
    for (const o of [...(results[0].value || []), ...(results[1].value || [])]) {
      // A payable tied to a bill is paid through the bill, listed below.
      if (o.linkedInvoiceId) continue
      list.push({ key: 'o' + o.id, obligationId: o.id, contactId: o.contact_id || 0,
        label: o.description || o.reference || '#' + o.id, dueOn: o.due_on,
        openCents: Number(o.amount_minor) - Number(o.paid_minor) })
    }
    for (const i of [...(results[2].value || []), ...(results[3].value || [])]) {
      list.push({ key: 'i' + i.id, invoiceId: i.id, contactId: i.contact_id || 0,
        label: t('librefinance', 'Bill {number}', { number: i.number || '#' + i.id }), dueOn: i.due_on,
        openCents: Number(i.total_minor) - Number(i.paid_minor) })
    }
    payables.value = list.filter(p => p.openCents > 0)
      .map(p => ({ ...p, contactName: contact(p.contactId)?.name || '' }))
      .sort((a, b) => String(a.dueOn).localeCompare(String(b.dueOn)))
    if (results[0].status === 'rejected' && results[2].status === 'rejected') {
      payablesError.value = paymentError(results[0].reason)
    }
  } finally {
    if (token === generation) payablesLoading.value = false
  }
}
function openPicker() {
  picking.value = true
  search.value = ''
  loadPayables()
}
function toggleAll(value) {
  const next = {}
  if (value) for (const p of visiblePayables.value) next[p.key] = true
  chosen.value = next
}
function addChosen() {
  const room = MAX_BATCH_ITEMS - rows.value.length
  const picked = payables.value.filter(p => chosen.value[p.key]).slice(0, Math.max(0, room))
  for (const p of picked) {
    rows.value.push(newRow({ key: p.key, contactId: p.contactId, obligationId: p.obligationId || 0,
      invoiceId: p.invoiceId || 0, label: p.label, openCents: p.openCents, description: p.label.slice(0, 140) }))
  }
  picking.value = false
  chosen.value = {}
}
function addFree() {
  if (rows.value.length < MAX_BATCH_ITEMS) rows.value.push(newRow())
}
function removeRow(row) {
  rows.value = rows.value.filter(r => r !== row)
}

function reset() {
  error.value = ''
  picking.value = false
  rowSeq = 0
  const batch = props.batch
  if (batch) {
    connectionId.value = batch.connectionId
    description.value = batch.description
    const parts = scheduleParts(batch.scheduledAt)
    date.value = parts.date
    time.value = parts.time
    bankScheduling.value = batch.bankScheduling
    counterAccountId.value = batch.items.find(i => i.counterAccountId)?.counterAccountId || 0
    rows.value = batch.items.map(item => {
      const row = newRow({ contactId: item.contactId || 0, obligationId: item.obligationId || 0,
        invoiceId: item.invoiceId || 0, key: item.obligationId ? 'o' + item.obligationId : item.invoiceId ? 'i' + item.invoiceId : '',
        label: item.description, description: item.description, payeeTaxId: item.payeeTaxId || '',
        destination: destinationForm(item.destination) })
      setAmount(row, formatMinorUnits(item.amountCents))
      return row
    })
  } else {
    connectionId.value = connectionOptions.value.length === 1 ? connectionOptions.value[0].value : 0
    description.value = ''
    date.value = scheduleParts(Math.floor(Date.now() / 1000)).date
    time.value = '09:00'
    bankScheduling.value = false
    counterAccountId.value = 0
    rows.value = []
  }
}
watch(() => [props.open, props.batch], () => {
  if (!props.open) return
  reset()
  if (props.pickOnOpen && !props.batch) openPicker()
}, { immediate: true })

async function save() {
  if (!valid.value) return
  busy.value = true
  error.value = ''
  const body = {
    connectionId: connectionId.value, description: description.value.trim(), scheduledAt: scheduledAt.value,
    bankScheduling: bankScheduling.value, items: rows.value.map(row => buildItem(row, counterAccountId.value)),
  }
  try {
    const result = props.batch
      ? await updatePaymentBatch(props.spaceId, props.batch.id, { ...body, expectedVersion: props.batch.version })
      : await createPaymentBatch(props.spaceId, body)
    emit('saved', result)
  } catch (cause) {
    error.value = paymentError(cause)
  } finally {
    busy.value = false
  }
}
function close() {
  if (!busy.value) emit('close')
}
</script>
<template>
  <NcDialog size="full" content-classes="lf-finance-dialog-content" :open="open" :no-close="busy"
    :name="batch ? t('librefinance', 'Edit payment batch') : t('librefinance', 'New payment batch')"
    @update:open="!$event && close()">
    <form class="lf-dialog-form" data-test="payment-batch-editor" @submit.prevent="save">
      <p class="lf-muted">
        {{ t('librefinance', 'The batch is saved as a draft. Nothing is paid until it is sent for approval, approved and its date arrives.') }}
      </p>
      <div class="lf-form-grid">
        <LfSelect id="lf-pay-connection" v-model="connectionId" :options="connectionOptions"
          :label="t('librefinance', 'Pay from (bank connection)')" :disabled="busy" />
        <NcTextField id="lf-pay-description" v-model="description" maxlength="140" :disabled="busy"
          :label="t('librefinance', 'Description')" />
        <LfDateField id="lf-pay-date" v-model="date" :label="t('librefinance', 'Payment date')" :disabled="busy" />
        <div class="lf-field">
          <label class="lf-field-label" for="lf-pay-time">{{ t('librefinance', 'Time (Brasília)') }}</label>
          <input id="lf-pay-time" v-model="time" type="time" required :disabled="busy">
        </div>
      </div>
      <NcCheckboxRadioSwitch v-model="bankScheduling" :disabled="busy">
        {{ t('librefinance', 'Schedule at the bank when the date is a future day (the time is then ignored)') }}
      </NcCheckboxRadioSwitch>
      <p v-if="!connectionOptions.length" class="lf-muted">
        {{ t('librefinance', 'Connect a bank account that can make payments before preparing a batch.') }}
      </p>

      <div class="lf-pay-toolbar">
        <h3>{{ t('librefinance', 'Payments ({count})', { count: rows.length }) }} · {{ money(totalCents) }}</h3>
        <div>
          <NcButton type="button" :disabled="busy" data-test="payment-batch-pick" @click="openPicker">
            {{ t('librefinance', 'Add open payables') }}
          </NcButton>
          <NcButton type="button" variant="tertiary" :disabled="busy" @click="addFree">
            {{ t('librefinance', 'Add other payment') }}
          </NcButton>
        </div>
      </div>
      <LfSelect v-if="hasPayables" id="lf-pay-counter" v-model="counterAccountId" :options="counterOptions"
        :label="t('librefinance', 'Expense account used to settle the payables')" :disabled="busy" />

      <section v-if="picking" class="lf-pay-picker" data-test="payment-batch-picker">
        <div class="lf-pay-toolbar">
          <NcTextField v-model="search" :label="t('librefinance', 'Search payables')" />
          <NcCheckboxRadioSwitch :model-value="visiblePayables.length > 0 && visiblePayables.every(p => chosen[p.key])"
            @update:model-value="toggleAll">
            {{ t('librefinance', 'Select all') }}
          </NcCheckboxRadioSwitch>
        </div>
        <NcNoteCard v-if="payablesError" type="error" role="alert">{{ payablesError }}</NcNoteCard>
        <NcLoadingIcon v-if="payablesLoading" />
        <p v-else-if="!visiblePayables.length" class="lf-muted">{{ t('librefinance', 'No open payables.') }}</p>
        <div v-else class="lf-table-scroll">
          <table class="lf-data-table">
            <thead><tr>
              <th />
              <th>{{ t('librefinance', 'Due') }}</th><th>{{ t('librefinance', 'Payable') }}</th>
              <th>{{ t('librefinance', 'Payee') }}</th><th>{{ t('librefinance', 'Open amount') }}</th>
            </tr></thead>
            <tbody>
              <tr v-for="p in visiblePayables" :key="p.key" :data-payable="p.key">
                <td><input v-model="chosen[p.key]" type="checkbox" :aria-label="p.label"></td>
                <td>{{ p.dueOn }}</td><td>{{ p.label }}</td>
                <td><LfContactName :id="p.contactId" :name="p.contactName" /></td><td>{{ money(p.openCents) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
        <div class="lf-form-actions">
          <NcButton type="button" variant="tertiary" @click="picking = false">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton type="button" variant="primary" :disabled="!Object.values(chosen).some(Boolean)" @click="addChosen">
            {{ t('librefinance', 'Add selected') }}
          </NcButton>
        </div>
      </section>

      <div v-for="(row, index) in rows" :key="row.id" class="lf-pay-row" :data-payment-row="index">
        <div class="lf-pay-toolbar">
          <strong>{{ index + 1 }}. {{ row.label || row.payeeName || t('librefinance', 'Other payment') }}</strong>
          <NcButton type="button" variant="tertiary" :disabled="busy" @click="removeRow(row)">
            {{ t('librefinance', 'Remove') }}
          </NcButton>
        </div>
        <div class="lf-form-grid">
          <LfSelect :id="'lf-pay-contact-' + row.id" :model-value="row.contactId"
            :options="w.contacts.value.map(c => ({ value: c.id, label: c.name, contact: c }))"
            :label="t('librefinance', 'Payee')" :disabled="busy" @update:model-value="setContact(row, $event)" />
          <NcTextField :model-value="row.amount" inputmode="decimal" :disabled="busy"
            :label="row.openCents ? t('librefinance', 'Amount (open: {amount})', { amount: money(row.openCents) }) : t('librefinance', 'Amount')"
            :error="row.amountCents < 0 || (row.openCents > 0 && row.amountCents > row.openCents)"
            @update:model-value="setAmount(row, $event)" />
          <LfSelect :id="'lf-pay-method-' + row.id" v-model="row.destination.method" :options="methodOptions"
            :label="t('librefinance', 'How to pay')" :disabled="busy" />
          <NcTextField v-model="row.payeeTaxId" inputmode="numeric" :disabled="busy"
            :label="t('librefinance', 'Payee CPF/CNPJ')" />
          <template v-if="row.destination.method === 'pix_key'">
            <LfSelect :id="'lf-pay-keytype-' + row.id" v-model="row.destination.keyType" :options="keyTypeOptions"
              :label="t('librefinance', 'Pix key type')" :disabled="busy" />
            <NcTextField v-model="row.destination.key" :disabled="busy" :label="t('librefinance', 'Pix key')" />
          </template>
          <template v-else>
            <NcTextField v-if="row.destination.method !== 'internal'" v-model="row.destination.ispb" inputmode="numeric"
              maxlength="8" :disabled="busy" :label="t('librefinance', 'Bank ISPB (8 digits)')" />
            <NcTextField v-if="row.destination.method === 'ted'" v-model="row.destination.bankCode" inputmode="numeric"
              maxlength="3" :disabled="busy" :label="t('librefinance', 'Bank code (3 digits)')" />
            <NcTextField v-model="row.destination.branch" inputmode="numeric" maxlength="4" :disabled="busy"
              :label="t('librefinance', 'Branch')" />
            <NcTextField v-model="row.destination.account" inputmode="numeric" maxlength="20" :disabled="busy"
              :label="t('librefinance', 'Account number')" />
            <NcTextField v-model="row.destination.accountDigit" maxlength="2" :disabled="busy"
              :label="t('librefinance', 'Account digit')" />
            <LfSelect :id="'lf-pay-accounttype-' + row.id" v-model="row.destination.accountType" :options="accountTypeOptions"
              :label="t('librefinance', 'Account type')" :disabled="busy" />
            <NcTextField v-model="row.destination.holderName" maxlength="140" :disabled="busy"
              :label="t('librefinance', 'Account holder name')" />
            <NcTextField v-model="row.destination.holderTaxId" inputmode="numeric" :disabled="busy"
              :label="t('librefinance', 'Account holder CPF/CNPJ')" />
          </template>
          <NcTextField v-model="row.description" maxlength="140" :disabled="busy"
            :label="t('librefinance', 'Description sent to the bank (optional)')" />
        </div>
      </div>

      <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
      <div class="lf-form-actions">
        <NcButton type="button" variant="tertiary" :disabled="busy" @click="close">{{ t('librefinance', 'Cancel') }}</NcButton>
        <NcButton type="submit" variant="primary" :disabled="!valid" data-test="payment-batch-save">
          {{ t('librefinance', 'Save draft') }}
        </NcButton>
      </div>
    </form>
  </NcDialog>
</template>
<style scoped>
.lf-pay-toolbar { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; justify-content: space-between; }
.lf-pay-toolbar h3 { margin: 0; }
.lf-pay-picker, .lf-pay-row { border: 1px solid var(--color-border); border-radius: var(--border-radius-large); padding: 12px; display: flex; flex-direction: column; gap: 10px; }
</style>
