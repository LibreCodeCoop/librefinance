<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { formatInstantDate } from '../date.js'
import { inject, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { financeApi, financeError } from '../services/api.js'

// Recorded payments of one document and their reversals (estornos). A reversal posts the inverse
// journal today and opens the document again for that amount; it never refunds money at the bank.
const props = defineProps({
  record: { type: Object, required: true },
  allocations: { type: Array, default: () => [] },
  reversals: { type: Array, default: () => [] },
  canReverse: { type: Boolean, default: false },
  money: { type: Function, required: true },
})
const emit = defineEmits(['reversed'])
const w = inject('lfWorkspace')
const target = ref(null)
const reason = ref('')
const busy = ref(false)
const error = ref('')
let operationKey = ''

const errors = () => ({
  fiscal_period_closed: t('librefinance', 'The payment is in a closed period. Reopen the period before reversing it.'),
  journal_claimed: t('librefinance', 'Another module still uses this movement. Undo that link first.'),
  invoice_concurrent_change: t('librefinance', 'The document changed meanwhile. Close and open it again.'),
  allocation_not_found: t('librefinance', 'This payment is no longer recorded on the document.'),
  invalid_reason: t('librefinance', 'Give a reason of up to 255 characters.'),
})
const purchase = () => props.record?.kind === 'bill'
const when = seconds => formatInstantDate(seconds)

watch(() => props.record?.id, () => close())
function begin(allocation) {
  if (busy.value) return
  target.value = allocation
  reason.value = ''
  error.value = ''
  operationKey = 'reverse:' + crypto.randomUUID()
}
function close() {
  if (busy.value) return
  target.value = null
  reason.value = ''
  error.value = ''
}
async function confirm() {
  const allocation = target.value
  const why = reason.value.trim()
  if (!allocation || busy.value || !why) return
  if (why.length > 255) { error.value = errors().invalid_reason; return }
  const space = Number(w.activeId.value)
  busy.value = true
  error.value = ''
  try {
    const result = await financeApi('librefinance', space, '/invoices/' + Number(props.record.id)
      + '/allocations/' + Number(allocation.id) + '/reverse', 'POST', { reason: why, operationKey })
    if (space !== Number(w.activeId.value)) return
    busy.value = false
    close()
    emit('reversed', result)
  } catch (cause) {
    if (space === Number(w.activeId.value)) {
      const code = cause?.response?.data?.error
      error.value = errors()[code] || financeError(cause)
    }
  } finally {
    busy.value = false
  }
}
</script>
<template>
  <section v-if="allocations.length || reversals.length" class="lf-muted" data-testid="invoice-payments">
    <h4>{{ purchase() ? t('librefinance', 'Recorded payments') : t('librefinance', 'Recorded receipts') }}</h4>
    <ul>
      <li v-for="a in allocations" :key="'a' + a.id" data-testid="invoice-payment">
        {{ when(a.created_at) }} — {{ money(a.amount_minor, record) }}
        · {{ t('librefinance', 'Journal entry #{id}', { id: a.journal_id }, { escape: false, sanitize: false }) }}
        <NcButton v-if="canReverse && !target" variant="tertiary" data-testid="invoice-payment-reverse"
          @click="begin(a)">
          {{ t('librefinance', 'Reverse') }}
        </NcButton>
      </li>
    </ul>
    <form v-if="target" class="lf-dialog-form" data-testid="invoice-payment-reverse-form" @submit.prevent="confirm">
      <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
      <NcNoteCard type="warning">
        {{ t('librefinance', 'Reverse the payment of {amount} (journal entry #{id})? An inverse journal entry is posted today and the document is open again for that amount. Nothing is refunded at the bank: refund a Pix from Received Pix in Banking.', { amount: money(target.amount_minor, record), id: target.journal_id }, { escape: false, sanitize: false }) }}
      </NcNoteCard>
      <NcTextField v-model="reason" :label="t('librefinance', 'Reversal reason')" required maxlength="255" />
      <div class="lf-form-actions">
        <NcButton variant="tertiary" :disabled="busy" @click="close">{{ t('librefinance', 'Keep payment') }}</NcButton>
        <NcButton variant="error" type="submit" data-testid="invoice-payment-reverse-confirm"
          :disabled="busy || !reason.trim()">
          {{ t('librefinance', 'Confirm reversal') }}
        </NcButton>
      </div>
    </form>
    <template v-if="reversals.length">
      <h4>{{ t('librefinance', 'Reversed payments') }}</h4>
      <ul>
        <li v-for="r in reversals" :key="'r' + r.id" data-testid="invoice-payment-reversal">
          {{ when(r.created_at) }} — {{ money(r.amount_minor, record) }}
          · {{ t('librefinance', 'Journal entry #{id} reversed by #{reversal}', { id: r.journal_id, reversal: r.reversal_journal_id }, { escape: false, sanitize: false }) }}
          · {{ t('librefinance', 'Reason: {reason}', { reason: r.reason }, { escape: false, sanitize: false }) }}
        </li>
      </ul>
    </template>
  </section>
</template>
