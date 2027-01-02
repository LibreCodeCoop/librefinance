<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { businessToday, formatInstant } from '../date.js'
import { computed, inject, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import LfDateField from './LfDateField.vue'
import LfSelect from './LfSelect.vue'
import { cancelInvoiceCharge, createInvoiceCharge, financeError, listBankConnections, listInvoiceCharges,
  newChargeKey, refreshInvoiceCharge } from '../services/api.js'
import { defaultCounterpart, documentCounterparts } from '../categories.js'
import { formatLedgerMoney } from '../money.js'

const props = defineProps({
  open: { type: Boolean, default: false },
  record: { type: Object, default: null },
})
const emit = defineEmits(['update:open', 'changed'])
const w = inject('lfWorkspace')
const charges = ref([])
const connections = ref([])
const loading = ref(false)
const busy = ref(false)
const error = ref('')
const notice = ref('')
const connectionId = ref(0)
const method = ref('pix')
const dueOn = ref('')
const counterId = ref(0)
let requestKey = ''
let generation = 0

function brasiliaToday() {
  return businessToday()
}
const methodOptions = [
  { value: 'pix', label: t('librefinance', 'Pix (QR code / copy and paste)') },
  { value: 'boleto', label: t('librefinance', 'Boleto') },
]
const connectionOptions = computed(() => connections.value.filter(c => c.status === 'active')
  .map(c => ({ value: Number(c.id), label: (w.accountById(c.bankAccountId)?.name ?? '#' + c.bankAccountId) + ' · ' + c.providerName })))
const counterOptions = computed(() => documentCounterparts(w.accounts.value, w.categoryRecords.value, 'income', props.record?.category_id)
  .map(a => ({ value: a.id, label: a.name })))
const live = computed(() => charges.value.find(c => ['requested', 'open'].includes(c.status)) ?? null)
const outstanding = computed(() => Number(props.record?.total_minor ?? 0) - Number(props.record?.paid_minor ?? 0))
const valid = computed(() => !busy.value && !live.value && connectionId.value && counterId.value && outstanding.value > 0
  && (method.value === 'pix' || /^\d{4}-\d{2}-\d{2}$/.test(dueOn.value))
  && (!dueOn.value || dueOn.value >= brasiliaToday()))

function money(cents) {
  return formatLedgerMoney(Number(cents), 'BRL')
}
function when(seconds) {
  return formatInstant(seconds)
}
function statusLabel(c) {
  switch (c.status) {
  case 'requested': return t('librefinance', 'Waiting for the bank')
  case 'open': return t('librefinance', 'Open')
  case 'paid': return c.settlement === 'settled' ? t('librefinance', 'Paid and settled')
    : c.settlement === 'manual' ? t('librefinance', 'Paid; record the receipt manually')
      : c.settlement === 'reversed' ? t('librefinance', 'Paid; the receipt was reversed') : t('librefinance', 'Paid')
  case 'cancelled': return t('librefinance', 'Cancelled')
  case 'expired': return t('librefinance', 'Expired')
  default: return t('librefinance', 'Not created')
  }
}

async function load() {
  if (!props.open || !props.record?.id) return
  const token = ++generation
  const space = Number(w.activeId.value)
  loading.value = true
  try {
    const [list, conns] = await Promise.all([listInvoiceCharges(space, props.record.id),
      listBankConnections(space).catch(() => ({ connections: [] }))])
    if (token !== generation) return
    charges.value = list.charges ?? []
    connections.value = conns.connections ?? []
    if (!connectionId.value && connectionOptions.value.length === 1) connectionId.value = Number(connectionOptions.value[0].value)
  } catch (cause) {
    if (token === generation) error.value = financeError(cause)
  } finally {
    if (token === generation) loading.value = false
  }
}

watch(() => props.open, opened => {
  if (!opened) return
  error.value = ''
  notice.value = ''
  busy.value = false
  charges.value = []
  connectionId.value = 0
  method.value = 'pix'
  const due = String(props.record?.due_on ?? '')
  dueOn.value = due >= brasiliaToday() ? due : ''
  counterId.value = defaultCounterpart(counterOptions.value, w.categoryRecords.value, props.record?.category_id)
  requestKey = newChargeKey()
  load()
}, { immediate: true })
watch([connectionId, method, dueOn, counterId], () => {
  if (!busy.value) requestKey = newChargeKey()
})

function close() {
  if (!busy.value) emit('update:open', false)
}

async function issue() {
  if (!valid.value || !w.writable.value) return
  busy.value = true
  error.value = ''
  notice.value = ''
  try {
    const created = await createInvoiceCharge(Number(w.activeId.value), props.record.id, {
      connectionId: connectionId.value, method: method.value, dueOn: dueOn.value || null,
      counterAccountId: counterId.value, requestKey,
    })
    if (created.status === 'failed') {
      error.value = t('librefinance', 'The bank did not create the charge. Nothing was charged.')
    } else if (created.status === 'requested') {
      notice.value = t('librefinance', 'The request was sent but the bank has not confirmed it yet. Check it again in a moment.')
    } else {
      notice.value = t('librefinance', 'Charge created. Send the code below to the customer.')
    }
    requestKey = newChargeKey()
    await load()
  } catch (cause) {
    // Keep the same key so a retry of this attempt never creates a second charge.
    error.value = financeError(cause)
  } finally {
    busy.value = false
  }
}

async function act(charge, action) {
  if (busy.value) return
  busy.value = true
  error.value = ''
  notice.value = ''
  try {
    const space = Number(w.activeId.value)
    const after = action === 'cancel' ? await cancelInvoiceCharge(space, charge.id) : await refreshInvoiceCharge(space, charge.id)
    if (charge.settlement !== 'settled' && after.settlement === 'settled') {
      notice.value = t('librefinance', 'The bank confirmed the payment and the invoice was settled.')
      emit('changed')
    }
    await load()
  } catch (cause) {
    error.value = financeError(cause)
  } finally {
    busy.value = false
  }
}

async function copy(text) {
  try {
    await navigator.clipboard.writeText(text)
    notice.value = t('librefinance', 'Copied.')
  } catch {
    notice.value = ''
  }
}
</script>
<template>
  <NcDialog :open="open" content-classes="lf-finance-dialog-content" size="normal"
    :name="t('librefinance', 'Charge by Pix or boleto')" @update:open="close">
    <div class="lf-dialog-form">
      <NcNoteCard type="info">
        {{ t('librefinance', 'The bank creates a Pix or boleto for what is still open on this invoice. When the bank reports it paid, the invoice is settled automatically. No money leaves the account.') }}
      </NcNoteCard>
      <p v-if="record"><strong>{{ record.number }}</strong> ·
        {{ t('librefinance', 'Outstanding: {amount}', { amount: money(outstanding) }, { escape: false, sanitize: false }) }}</p>
      <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
      <NcNoteCard v-if="notice" type="success">{{ notice }}</NcNoteCard>
      <NcLoadingIcon v-if="loading" />

      <ul v-if="charges.length" class="lf-charge-list">
        <li v-for="c in charges" :key="c.id" class="lf-charge">
          <p>
            <strong>{{ c.method === 'boleto' ? t('librefinance', 'Boleto') : t('librefinance', 'Pix') }}</strong>
            · {{ money(c.amountCents) }} · {{ statusLabel(c) }}
            <span v-if="c.dueOn"> · {{ t('librefinance', 'Due {date}', { date: c.dueOn }) }}</span>
          </p>
          <template v-if="c.status === 'open'">
            <div v-if="c.pixCopyPaste" class="lf-charge-code">
              <code>{{ c.pixCopyPaste }}</code>
              <NcButton variant="secondary" @click="copy(c.pixCopyPaste)">{{ t('librefinance', 'Copy Pix code') }}</NcButton>
            </div>
            <div v-if="c.boletoLine" class="lf-charge-code">
              <code>{{ c.boletoLine }}</code>
              <NcButton variant="secondary" @click="copy(c.boletoLine)">{{ t('librefinance', 'Copy boleto line') }}</NcButton>
            </div>
          </template>
          <p v-if="c.status === 'paid' && c.paidAt" class="lf-muted">
            {{ t('librefinance', 'Paid {amount} on {date}', { amount: money(c.paidCents), date: when(c.paidAt) }, { escape: false, sanitize: false }) }}
          </p>
          <NcNoteCard v-if="c.settlement === 'manual'" type="warning">
            {{ t('librefinance', 'The bank received this payment but the invoice could not be settled automatically. Record the receipt or link the movement from the invoice.') }}
          </NcNoteCard>
          <p v-if="c.refundedCents > 0" class="lf-muted">
            {{ t('librefinance', 'Returned to the customer: {amount}', { amount: money(c.refundedCents) }, { escape: false, sanitize: false }) }}
          </p>
          <NcNoteCard v-if="c.dispute === 'open' || c.dispute === 'lost'" type="warning">
            {{ c.dispute === 'open'
              ? t('librefinance', 'The customer disputed this payment. The money may be taken back.')
              : t('librefinance', 'The dispute was lost and the money was taken back.') }}
          </NcNoteCard>
          <NcNoteCard v-if="c.needsReview" type="warning">
            {{ t('librefinance', 'The invoice is still recorded as received. Check the statement and reverse the receipt if the money was returned.') }}
          </NcNoteCard>
          <div class="lf-form-actions">
            <NcButton v-if="['requested', 'open', 'paid'].includes(c.status)"
              variant="tertiary" :disabled="busy" @click="act(c, 'refresh')">
              {{ t('librefinance', 'Check with the bank') }}
            </NcButton>
            <NcButton v-if="c.status === 'open' && w.writable.value" variant="error" :disabled="busy" @click="act(c, 'cancel')">
              {{ t('librefinance', 'Cancel charge') }}
            </NcButton>
          </div>
        </li>
      </ul>

      <form v-if="!live && outstanding > 0 && w.writable.value" class="lf-dialog-form" @submit.prevent="issue">
        <LfSelect id="lf-charge-connection" v-model="connectionId" :label="t('librefinance', 'Bank connection')"
          :options="connectionOptions" :disabled="busy" />
        <NcNoteCard v-if="!loading && !connectionOptions.length" type="warning">
          {{ t('librefinance', 'No active bank connection. Connect the bank account in Banking first.') }}
        </NcNoteCard>
        <LfSelect id="lf-charge-method" v-model="method" :label="t('librefinance', 'Method')" :options="methodOptions" :disabled="busy" />
        <LfDateField id="lf-charge-due" v-model="dueOn"
          :label="method === 'boleto' ? t('librefinance', 'Due date') : t('librefinance', 'Due date (optional)')" />
        <LfSelect id="lf-charge-counter" v-model="counterId" :label="t('librefinance', 'Ledger account for the receipt')"
          :options="counterOptions" :disabled="busy" />
        <div class="lf-form-actions">
          <NcButton variant="tertiary" :disabled="busy" @click="close">{{ t('librefinance', 'Close') }}</NcButton>
          <NcButton variant="primary" type="submit" :disabled="!valid">
            {{ busy ? t('librefinance', 'Sending…') : t('librefinance', 'Create charge') }}
          </NcButton>
        </div>
      </form>
    </div>
  </NcDialog>
</template>
<style scoped>
.lf-charge-list { list-style: none; padding: 0; display: grid; gap: 12px; }
.lf-charge { border: 1px solid var(--color-border); border-radius: var(--border-radius-large); padding: 8px 12px; }
.lf-charge-code { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
.lf-charge-code code { word-break: break-all; font-size: 0.85em; }
</style>
