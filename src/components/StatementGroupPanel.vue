<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import OpenBillsPicker from './OpenBillsPicker.vue'
import { useOpenBills } from '../composables/useOpenBills.js'
import { financeApi, recordStatementLine, statementRecordError } from '../services/api.js'
import { PASSAGE_CODE, passageAccount } from '../statementRecord.js'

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
let alive = true
onBeforeUnmount(() => { alive = false })
const picker = useOpenBills(w, incoming)
const { chosen, minorOf, amountValid, counterOf } = picker
const left = computed(() => total.value - picker.sum.value)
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
    <OpenBillsPicker :picker="picker" :incoming="incoming" :disabled="busy" />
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
.lf-statement-group-total { margin: 0; font-weight: 600; }
</style>
