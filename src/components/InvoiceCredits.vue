<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import LfDateField from './LfDateField.vue'
import LfSelect from './LfSelect.vue'
import { defaultCounterpart, documentCounterparts } from '../categories.js'
import { creditError, creditNeedsAccount, creditTargets } from '../credits.js'
import { documentOpen } from '../movementLinks.js'
import { businessToday, formatLedgerDate } from '../date.js'
import { financeApi, financeError } from '../services/api.js'

// Credit notes of one issued document. A note settles what is open of this document first; the rest can
// settle another document of the contact or be refunded. Nothing here sends money or a fiscal document.
const props = defineProps({
  record: { type: Object, required: true },
  canIssue: { type: Boolean, default: false },
  canUse: { type: Boolean, default: false },
  money: { type: Function, required: true },
})
const emit = defineEmits(['changed'])
const w = inject('lfWorkspace')
const data = ref(null)
const mode = ref('') // note, apply, refund, reverse or void
const credit = ref(null)
const use = ref(null)
const busy = ref(false)
const error = ref('')
const loadError = ref('')
const amount = ref('')
const date = ref('')
const reason = ref('')
const number = ref('')
const bankId = ref(0)
const counterId = ref(0)
const targets = ref([])
const targetId = ref(0)
const target = ref(null)
let operationKey = ''
let request = 0

const purchase = computed(() => props.record.kind === 'bill')
const issued = computed(() => ['issued', 'partially_paid', 'paid'].includes(props.record.status))
const notes = computed(() => data.value?.notes ?? [])
const minor = computed(() => {
  try { return w.parseMoney(amount.value, props.record) } catch { return 0 }
})
const bankOptions = computed(() => w.accounts.value.filter(account => account.is_bank && account.active)
  .map(account => ({ value: account.id, label: account.name })))
const targetOptions = computed(() => targets.value.map(invoice => ({ value: Number(invoice.id),
  label: invoice.number + ' · ' + props.money(documentOpen(invoice), invoice) })))
const needsAccount = computed(() => mode.value === 'refund' ? creditNeedsAccount(credit.value, null)
  : mode.value === 'apply' && target.value !== null && creditNeedsAccount(credit.value, target.value))
// The result account belongs to the document that is not in the ledger since its issue.
const loose = computed(() => mode.value === 'apply' && credit.value?.journalId !== null
  ? target.value?.invoice : props.record)
const counterOptions = computed(() => documentCounterparts(w.accounts.value, w.categoryRecords.value,
  purchase.value ? 'expense' : 'income', loose.value?.category_id)
  .map(account => ({ value: account.id, label: account.name })))
const reasoned = computed(() => ['note', 'reverse', 'void'].includes(mode.value))
const valued = computed(() => ['note', 'apply', 'refund'].includes(mode.value))
const valid = computed(() => !busy.value && (!reasoned.value || reason.value.trim() !== '')
  && (!valued.value || (minor.value > 0 && /^\d{4}-\d{2}-\d{2}$/.test(date.value)))
  && (mode.value !== 'refund' || bankId.value) && (mode.value !== 'apply' || target.value)
  && (!needsAccount.value || counterId.value))
const title = computed(() => ({
  note: t('librefinance', 'New credit note'),
  apply: t('librefinance', 'Use credit in another document'),
  refund: t('librefinance', 'Record refund'),
  reverse: t('librefinance', 'Undo this use of the credit'),
  void: t('librefinance', 'Void credit note'),
}[mode.value] ?? ''))
const describe = item => item.kind === 'refund'
  ? t('librefinance', 'Refund of {amount}', { amount: props.money(item.amountMinor, props.record) }, { escape: false, sanitize: false })
  : t('librefinance', '{amount} settled in {number}', { amount: props.money(item.amountMinor, props.record), number: item.invoiceNumber }, { escape: false, sanitize: false })
// The settlement of the document itself is undone only by voiding the note.
const undoable = (note, item) => !item.reversed && (item.kind === 'refund' || item.invoiceId !== note.invoiceId)
const voidable = note => note.status === 'issued' && !note.uses.some(item => undoable(note, item))

async function load() {
  const token = ++request
  loadError.value = ''
  if (!issued.value) { data.value = null; return }
  try {
    const result = await financeApi('librefinance', Number(w.activeId.value), '/invoices/' + Number(props.record.id) + '/credit-notes')
    if (token === request) data.value = result
  } catch (cause) {
    if (token === request) { data.value = null; loadError.value = financeError(cause) }
  }
}
watch(() => [props.record.id, props.record.version, props.record.status], (now, before) => {
  if (now[0] !== before?.[0]) { data.value = null; close() }
  load()
}, { immediate: true })

function newKey() { operationKey = 'credit:' + crypto.randomUUID() }
watch([amount, date, reason, number, bankId, counterId, targetId], () => { if (!busy.value) newKey() })

async function begin(name, note = null, item = null) {
  if (busy.value) return
  mode.value = name
  credit.value = note
  use.value = item
  error.value = ''
  reason.value = ''
  number.value = ''
  date.value = businessToday()
  targetId.value = 0
  target.value = null
  targets.value = []
  bankId.value = bankOptions.value.length === 1 ? Number(bankOptions.value[0].value) : 0
  amount.value = w.amountInput(name === 'note' ? data.value.creditableMinor : note?.availableMinor ?? 0, props.record)
  counterId.value = defaultCounterpart(counterOptions.value, w.categoryRecords.value, loose.value?.category_id)
  newKey()
  if (name === 'apply') await loadTargets(note)
}
async function loadTargets(note) {
  try {
    const query = status => '/invoices?contactId=' + Number(note.contactId) + '&kind=' + note.kind + '&status=' + status + '&order=due_asc'
    const pages = await Promise.all(['issued', 'partially_paid'].map(status => financeApi('librefinance', Number(w.activeId.value), query(status))))
    if (credit.value === note) targets.value = creditTargets(pages.flatMap(page => page.invoices), note)
  } catch (cause) {
    if (credit.value === note) error.value = financeError(cause)
  }
}
watch(targetId, async id => {
  target.value = null
  if (!id) return
  try {
    const detail = await financeApi('librefinance', Number(w.activeId.value), '/invoices/' + Number(id))
    if (id !== targetId.value || mode.value !== 'apply') return
    target.value = detail
    amount.value = w.amountInput(Math.min(credit.value.availableMinor, Number(detail.invoice.remaining_minor)), props.record)
    counterId.value = defaultCounterpart(counterOptions.value, w.categoryRecords.value, loose.value?.category_id)
  } catch (cause) {
    if (id === targetId.value) error.value = financeError(cause)
  }
})
function close() {
  if (busy.value) return
  mode.value = ''
  credit.value = null
  use.value = null
  error.value = ''
}
async function send() {
  if (!valid.value) return
  const space = Number(w.activeId.value)
  const base = '/credits/' + Number(credit.value?.id)
  const counterAccountId = needsAccount.value ? Number(counterId.value) : 0
  const why = reason.value.trim()
  const [path, body] = {
    note: () => ['/invoices/' + Number(props.record.id) + '/credit-notes',
      { amountMinor: minor.value, issueOn: date.value, reason: why, number: number.value.trim(), operationKey }],
    apply: () => [base + '/applications',
      { invoiceId: Number(targetId.value), amountMinor: minor.value, usedOn: date.value, counterAccountId, operationKey }],
    refund: () => [base + '/refunds',
      { bankAccountId: Number(bankId.value), amountMinor: minor.value, paidOn: date.value, counterAccountId, operationKey }],
    reverse: () => [base + '/uses/' + Number(use.value.id) + '/reverse', { reason: why }],
    void: () => [base + '/void', { reason: why }],
  }[mode.value]()
  busy.value = true
  error.value = ''
  try {
    await financeApi('librefinance', space, path, 'POST', body)
    busy.value = false
    if (space !== Number(w.activeId.value)) return
    close()
    emit('changed')
    await load()
  } catch (cause) {
    if (space === Number(w.activeId.value)) error.value = creditError(cause?.response?.data?.error) || financeError(cause)
  } finally {
    busy.value = false
  }
}
</script>
<template>
  <section v-if="issued && (notes.length || canIssue || loadError)" class="lf-detail-section" data-testid="invoice-credits">
    <h4>{{ t('librefinance', 'Credit notes') }}</h4>
    <NcNoteCard v-if="loadError" type="error" role="alert">{{ loadError }}</NcNoteCard>
    <ul v-if="notes.length" class="lf-detail-list">
      <li v-for="note in notes" :key="note.id" data-testid="invoice-credit">
        <div>
          <span>{{ note.number }} · {{ formatLedgerDate(note.issueOn) }} · {{ note.reason }}</span>
          <p v-if="note.status === 'void'" class="lf-muted">
            {{ t('librefinance', 'Voided: {reason}', { reason: note.voidReason }, { escape: false, sanitize: false }) }}
          </p>
          <p v-for="item in note.uses" :key="item.id" class="lf-muted" data-testid="invoice-credit-use">
            {{ formatLedgerDate(item.usedOn) }} — {{ describe(item) }}
            <template v-if="item.reversed">· {{ t('librefinance', 'Undone: {reason}', { reason: item.reversalReason }, { escape: false, sanitize: false }) }}</template>
            <NcButton v-if="canIssue && !mode && undoable(note, item)" variant="tertiary" data-testid="invoice-credit-undo"
              @click="begin('reverse', note, item)">{{ t('librefinance', 'Undo') }}</NcButton>
          </p>
          <p v-if="note.availableMinor > 0" data-testid="invoice-credit-available">
            {{ t('librefinance', 'Available credit: {amount}', { amount: money(note.availableMinor, record) }, { escape: false, sanitize: false }) }}
          </p>
          <div v-if="!mode" class="lf-form-actions">
            <NcButton v-if="canUse && note.availableMinor > 0" variant="tertiary" data-testid="invoice-credit-apply" @click="begin('apply', note)">
              {{ t('librefinance', 'Use in another document') }}
            </NcButton>
            <NcButton v-if="canUse && note.availableMinor > 0" variant="tertiary" data-testid="invoice-credit-refund" @click="begin('refund', note)">
              {{ t('librefinance', 'Record refund') }}
            </NcButton>
            <NcButton v-if="canIssue && voidable(note)" variant="tertiary" data-testid="invoice-credit-void" @click="begin('void', note)">
              {{ t('librefinance', 'Void') }}
            </NcButton>
          </div>
        </div>
        <strong>{{ money(note.totalMinor, record) }}</strong>
      </li>
    </ul>
    <div v-if="canIssue && !mode && data?.creditableMinor > 0">
      <NcButton variant="secondary" data-testid="invoice-credit-new" @click="begin('note')">
        {{ t('librefinance', 'New credit note') }}
      </NcButton>
    </div>
    <form v-if="mode" class="lf-dialog-form" data-testid="invoice-credit-form" @submit.prevent="send">
      <h4>{{ title }}</h4>
      <p class="lf-muted">
        <template v-if="mode === 'note'">{{ t('librefinance', 'Settles what is open in this document first. The rest stays as credit of the contact. It does not cancel a fiscal document.') }}</template>
        <template v-else-if="mode === 'refund'">{{ t('librefinance', 'Records a refund that already happened. Nothing is sent to the bank.') }}</template>
        <template v-else-if="mode === 'reverse'">{{ t('librefinance', 'The amount is available again, and its journal entry is reversed today. The history stays.') }}</template>
        <template v-else-if="mode === 'void'">{{ t('librefinance', 'What it settled in this document is open again, and its journal entry is reversed today. The history stays.') }}</template>
        <template v-else>{{ t('librefinance', 'Settles part of another open document of the same contact. No money moves.') }}</template>
      </p>
      <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
      <LfSelect v-if="mode === 'apply' && targetOptions.length" id="lf-credit-target" v-model="targetId"
        :label="t('librefinance', 'Document')" :options="targetOptions" :disabled="busy" />
      <NcNoteCard v-else-if="mode === 'apply'" type="info">{{ t('librefinance', 'This contact has no other open document.') }}</NcNoteCard>
      <template v-if="valued">
        <NcTextField v-model="amount" :label="t('librefinance', 'Amount')" inputmode="decimal" required :disabled="busy" />
        <LfDateField id="lf-credit-date" v-model="date" :label="t('librefinance', 'Date')" />
      </template>
      <NcTextField v-if="mode === 'note'" v-model="number" :label="t('librefinance', 'Number (optional)')" maxlength="80" :disabled="busy" />
      <LfSelect v-if="mode === 'refund'" id="lf-credit-bank" v-model="bankId"
        :label="t('librefinance', 'Bank or cash account')" :options="bankOptions" :disabled="busy" />
      <LfSelect v-if="needsAccount" id="lf-credit-counter" v-model="counterId"
        :label="t('librefinance', 'Income or expense account')" :options="counterOptions" :disabled="busy" />
      <NcTextField v-if="reasoned" v-model="reason" :label="t('librefinance', 'Reason')" required maxlength="255" :disabled="busy" />
      <div class="lf-form-actions">
        <NcButton variant="tertiary" :disabled="busy" @click="close">{{ t('librefinance', 'Cancel') }}</NcButton>
        <NcButton variant="primary" type="submit" data-testid="invoice-credit-confirm" :disabled="!valid">
          {{ busy ? t('librefinance', 'Recording…') : t('librefinance', 'Confirm') }}
        </NcButton>
      </div>
    </form>
  </section>
</template>
