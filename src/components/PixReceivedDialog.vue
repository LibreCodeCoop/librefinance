<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import LfDateField from './LfDateField.vue'
import { financeError, listLivePix, listReceivedPix, newPixRefundKey, pollLivePix, refreshPixRefund, refundPix } from '../services/api.js'
import { formatLedgerMoney, formatMinorUnits, parseMinorUnits } from '../money.js'

const props = defineProps({
  open: { type: Boolean, default: false },
  spaceId: { type: Number, required: true },
  connectionId: { type: Number, default: 0 },
  accountName: { type: String, default: '' },
  canRefund: { type: Boolean, default: false },
})
const emit = defineEmits(['close', 'live'])

/** Brasília calendar date (YYYY-MM-DD) offset by whole days from today. */
function brasiliaDate(offsetDays = 0) {
  const now = new Date(Date.now() + offsetDays * 86400000)
  return new Intl.DateTimeFormat('en-CA', { timeZone: 'America/Sao_Paulo', year: 'numeric', month: '2-digit', day: '2-digit' }).format(now)
}

const from = ref(brasiliaDate(-1))
const to = ref(brasiliaDate(0))
const items = ref([])
const loading = ref(false)
const error = ref('')
const notice = ref('')
const outcomeError = ref('')
const selected = ref(null)
const amount = ref('')
const reason = ref('')
const confirmed = ref(false)
const busy = ref(false)
let requestKey = ''
const live = ref(null)
const liveBusy = ref(false)
const liveError = ref('')
let generation = 0
// Live reads have their own token: a period reload must not drop them.
let liveGeneration = 0

const refundCents = computed(() => {
  try {
    return parseMinorUnits(amount.value)
  } catch {
    return 0
  }
})
const canSubmit = computed(() => !busy.value && selected.value && confirmed.value
  && refundCents.value > 0 && refundCents.value <= selected.value.refundableCents
  && reason.value.trim() !== '' && reason.value.trim().length <= 140)

function money(cents) {
  return formatLedgerMoney(cents, 'BRL')
}
function when(seconds) {
  return new Intl.DateTimeFormat(undefined, { dateStyle: 'short', timeStyle: 'short', timeZone: 'America/Sao_Paulo' })
    .format(new Date(seconds * 1000))
}
function statusLabel(status) {
  if (status === 'refunded') return t('librefinance', 'Refunded')
  if (status === 'failed') return t('librefinance', 'Not refunded')
  return t('librefinance', 'Processing')
}

async function load() {
  if (!props.open || props.connectionId < 1) return
  const token = ++generation
  loading.value = true
  error.value = ''
  try {
    const result = await listReceivedPix(props.spaceId, props.connectionId, from.value, to.value)
    if (token !== generation) return
    items.value = result.items ?? []
  } catch (cause) {
    if (token === generation) {
      items.value = []
      error.value = financeError(cause)
    }
  } finally {
    if (token === generation) loading.value = false
  }
}

async function loadLive(poll = false) {
  if (!props.open || props.connectionId < 1) return
  const token = ++liveGeneration
  liveBusy.value = poll
  liveError.value = ''
  try {
    const result = poll ? await pollLivePix(props.spaceId, props.connectionId) : await listLivePix(props.spaceId, props.connectionId)
    if (token !== liveGeneration) return
    live.value = result
    emit('live', result)
  } catch (cause) {
    if (token === liveGeneration) liveError.value = financeError(cause)
  } finally {
    if (token === liveGeneration) liveBusy.value = false
  }
}

function startRefund(pix) {
  outcomeError.value = ''
  selected.value = pix
  amount.value = formatMinorUnits(pix.refundableCents)
  reason.value = ''
  confirmed.value = false
  requestKey = newPixRefundKey()
  error.value = ''
  notice.value = ''
}

function cancelRefund() {
  if (busy.value) return
  selected.value = null
}

async function submitRefund() {
  if (!canSubmit.value) return
  busy.value = true
  error.value = ''
  try {
    const refund = await refundPix(props.spaceId, props.connectionId, selected.value.endToEndId,
      { amountCents: refundCents.value, description: reason.value.trim(), requestKey })
    if (refund.status === 'failed') {
      outcomeError.value = t('librefinance', 'The refund was not made. No money left the account.')
    } else {
      notice.value = refund.status === 'refunded'
        ? t('librefinance', 'The bank confirmed the refund.')
        : t('librefinance', 'The refund was sent. The bank has not confirmed it yet: check its status again in a moment.')
    }
    selected.value = null
    await load()
  } catch (cause) {
    // Keep the same key so a retry of this attempt never refunds twice.
    error.value = financeError(cause)
  } finally {
    busy.value = false
  }
}

async function refresh(refund) {
  if (busy.value || !refund.id) return
  busy.value = true
  error.value = ''
  try {
    const checked = await refreshPixRefund(props.spaceId, props.connectionId, refund.id)
    notice.value = ''
    outcomeError.value = checked.status === 'failed'
      ? t('librefinance', 'The refund was not made. No money left the account.')
      : ''
    if (checked.status === 'refunded') notice.value = t('librefinance', 'The bank confirmed the refund.')
    await load()
  } catch (cause) {
    error.value = financeError(cause)
  } finally {
    busy.value = false
  }
}

watch(() => [props.open, props.connectionId], () => {
  generation++
  liveGeneration++
  items.value = []
  error.value = ''
  notice.value = ''
  outcomeError.value = ''
  selected.value = null
  busy.value = false
  from.value = brasiliaDate(-1)
  to.value = brasiliaDate(0)
  live.value = null
  liveError.value = ''
  liveBusy.value = false
  load()
  loadLive()
}, { immediate: true })
</script>
<template>
  <NcDialog size="large" content-classes="lf-finance-dialog-content" :open="open"
    :name="t('librefinance', 'Pix received')" :no-close="busy"
    @update:open="!$event && emit('close')">
    <div class="lf-dialog-form" data-test="pix-received-dialog">
      <p class="lf-muted">{{ accountName }}</p>
      <section data-test="pix-live">
        <h3>{{ t('librefinance', 'Not in the statement yet') }}</h3>
        <p class="lf-muted">{{ t('librefinance', 'Pix the bank already reported but the statement does not show yet. They are not counted in balances and are matched to the statement line automatically when it arrives.') }}</p>
        <p v-if="live?.lastSuccessAt" class="lf-muted">{{ t('librefinance', 'Last checked: {when}', { when: when(live.lastSuccessAt) }) }}</p>
        <NcNoteCard v-if="liveError" type="error" role="alert">{{ liveError }}</NcNoteCard>
        <NcNoteCard v-else-if="live?.lastFailureCode" type="warning">{{ t('librefinance', 'The last automatic check failed. Use "Check now" to try again.') }}</NcNoteCard>
        <ul v-if="live?.pending?.length">
          <li v-for="pix in live.pending" :key="pix.endToEndId" :data-pix-live="pix.endToEndId">
            {{ when(pix.receivedAt) }} · {{ pix.payerName || t('librefinance', 'Not informed') }} · <strong>{{ money(pix.amountCents) }}</strong>
            <span v-if="pix.overdue" class="lf-state lf-state-warning">{{ t('librefinance', 'Still not in the statement after 3 days') }}</span>
          </li>
        </ul>
        <p v-else-if="live?.lastSuccessAt" class="lf-muted">{{ t('librefinance', 'No Pix waiting for the statement.') }}</p>
        <p v-else-if="live" class="lf-muted">{{ t('librefinance', 'Not checked with the bank yet.') }}</p>
        <NcButton variant="secondary" :disabled="liveBusy || busy" data-test="pix-live-poll" @click="loadLive(true)">{{ t('librefinance', 'Check now') }}</NcButton>
      </section>
      <h3>{{ t('librefinance', 'Pix received by period') }}</h3>
      <p class="lf-muted">{{ t('librefinance', 'Read directly from the bank, including Pix that are not in the statement yet. Up to 7 days at a time.') }}</p>
      <form class="lf-filter-row" @submit.prevent="load">
        <LfDateField id="lf-pix-from" v-model="from" :label="t('librefinance', 'From')" :disabled="loading || busy" />
        <LfDateField id="lf-pix-to" v-model="to" :label="t('librefinance', 'To')" :disabled="loading || busy" />
        <NcButton type="submit" :disabled="loading || busy">{{ t('librefinance', 'Show') }}</NcButton>
      </form>
      <NcNoteCard v-if="outcomeError" type="error" role="alert">{{ outcomeError }}</NcNoteCard>
      <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
      <NcNoteCard v-if="notice" type="success">{{ notice }}</NcNoteCard>
      <NcLoadingIcon v-if="loading" />
      <NcEmptyContent v-else-if="!items.length && !error" :name="t('librefinance', 'No Pix received in this period')" />
      <div v-else-if="items.length" class="lf-table-scroll">
        <table class="lf-data-table">
          <thead><tr>
            <th>{{ t('librefinance', 'Received at') }}</th><th>{{ t('librefinance', 'Payer') }}</th>
            <th>{{ t('librefinance', 'Amount') }}</th><th>{{ t('librefinance', 'Refunds') }}</th>
            <th v-if="canRefund">{{ t('librefinance', 'Actions') }}</th>
          </tr></thead>
          <tbody><tr v-for="pix in items" :key="pix.endToEndId" :data-pix="pix.endToEndId">
            <td>{{ when(pix.receivedAt) }}</td>
            <td>{{ pix.payerName || t('librefinance', 'Not informed') }}
              <div class="lf-muted">{{ pix.endToEndId }}</div></td>
            <td>{{ money(pix.amountCents) }}</td>
            <td>
              <div v-for="refund in pix.refunds" :key="refund.refundId" :data-pix-refund="refund.refundId">
                {{ money(refund.amountCents) }} · <span class="lf-state" :data-status="refund.status">{{ statusLabel(refund.status) }}</span>
                <span v-if="refund.requestedBy" class="lf-muted"> · {{ refund.requestedBy }}</span>
                <NcButton v-if="canRefund && ['requested', 'processing'].includes(refund.status) && refund.id" variant="tertiary" :disabled="busy"
                  @click="refresh(refund)">{{ t('librefinance', 'Check status') }}</NcButton>
              </div>
              <span v-if="!pix.refunds.length" class="lf-muted">{{ t('librefinance', 'None') }}</span>
            </td>
            <td v-if="canRefund">
              <NcButton v-if="pix.refundableCents > 0" variant="tertiary" :disabled="busy" :data-pix-refund-start="pix.endToEndId"
                @click="startRefund(pix)">{{ t('librefinance', 'Refund') }}</NcButton>
            </td>
          </tr></tbody>
        </table>
      </div>
      <form v-if="selected" class="lf-dialog-form" data-test="pix-refund-form" @submit.prevent="submitRefund">
        <h3>{{ t('librefinance', 'Refund Pix') }}</h3>
        <p>{{ t('librefinance', 'This sends money back to the payer through the bank. It cannot be undone.') }}</p>
        <p class="lf-muted">{{ t('librefinance', 'Up to {amount} can be refunded.', { amount: money(selected.refundableCents) }) }}</p>
        <NcTextField id="lf-pix-refund-amount" v-model="amount" inputmode="decimal" :label="t('librefinance', 'Amount to refund')"
          :error="refundCents < 1 || refundCents > selected.refundableCents" :disabled="busy" />
        <NcTextField id="lf-pix-refund-reason" v-model="reason" maxlength="140" :label="t('librefinance', 'Reason (sent to the bank)')"
          :disabled="busy" />
        <NcCheckboxRadioSwitch v-model="confirmed" :disabled="busy">
          {{ t('librefinance', 'I confirm the refund of {amount} to {payer}.', { amount: money(refundCents), payer: selected.payerName || t('librefinance', 'the payer') }) }}
        </NcCheckboxRadioSwitch>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" type="button" :disabled="busy" @click="cancelRefund">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton variant="primary" type="submit" :disabled="!canSubmit">{{ t('librefinance', 'Refund') }}</NcButton>
        </div>
      </form>
    </div>
  </NcDialog>
</template>
