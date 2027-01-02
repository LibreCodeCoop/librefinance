<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import LfContactSelect from './LfContactSelect.vue'
import LfDateField from './LfDateField.vue'
import { businessToday, formatInstant, formatLedgerDate } from '../date.js'
import { financeApi } from '../services/api.js'
import { claimKind, claimStatus, expenseError, expenseModule, itemWarnings } from '../expenses.js'

const props = defineProps({ initial: { type: Object, required: true } })
const emit = defineEmits(['close', 'changed', 'edit', 'copy'])
const w = inject('lfWorkspace')
const spaceId = Number(w.activeId.value)
const claim = ref(props.initial)
const root = '/expense-claims/' + claim.value.id
const busy = ref(false)
const error = ref('')
const asking = ref('') // approve, decline or close
const dueOn = ref(businessToday(7))
const contactId = ref(0)
const note = ref('')
const money = minor => w.money(minor)
const raw = { escape: false, sanitize: false }
const canClose = computed(() => claim.value.canReview && claim.value.kind === 'advance' && claim.value.status === 'approved'
  && claim.value.payable?.status === 'settled')
const receiptUrl = item => generateUrl('/apps/librefinance/api/spaces/' + spaceId + root + '/items/' + item.id + '/receipt')

async function run(action, data = {}) {
  if (busy.value) return
  busy.value = true
  error.value = ''
  try {
    claim.value = await financeApi(expenseModule, spaceId, root + '/' + action, 'POST',
      { expectedVersion: claim.value.version, ...data })
    asking.value = ''
    emit('changed')
  } catch (cause) {
    error.value = expenseError(cause)
    if (cause?.response?.data?.error === 'preview_changed') await reload()
  } finally {
    busy.value = false
  }
}
async function reload() {
  try {
    claim.value = await financeApi(expenseModule, spaceId, root)
  } catch {
    // The message of the refused decision stays; opening the claim again reads it.
  }
}
function decide() {
  const settlement = { dueOn: dueOn.value, contactId: Number(contactId.value) || null }
  if (asking.value === 'approve') return run('approve', { ...settlement, payableMinor: claim.value.payableMinor, note: note.value.trim() })
  if (asking.value === 'close') return run('close', { ...settlement, returnMinor: claim.value.availableMinor })
  return run('decline', { note: note.value.trim() })
}
</script>

<template>
  <NcDialog open size="large" content-classes="lf-finance-dialog-content" :name="claimKind(claim) + ' #' + claim.id"
    @update:open="!$event && !busy && emit('close')">
    <div class="lf-dialog-form" data-testid="expense-detail">
      <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
      <dl class="lf-invoice-view-grid">
        <div><dt>{{ t('librefinance', 'What the money is for') }}</dt><dd>{{ claim.title }}</dd></div>
        <div><dt>{{ t('librefinance', 'Asked by') }}</dt><dd>{{ claim.claimantName }}</dd></div>
        <div><dt>{{ t('librefinance', 'Status') }}</dt><dd data-testid="expense-status">{{ claimStatus(claim) }}</dd></div>
        <div v-if="claim.decidedAt"><dt>{{ t('librefinance', 'Decided by') }}</dt>
          <dd>{{ claim.decidedBy }} <small>{{ formatInstant(claim.decidedAt) }}</small></dd></div>
        <div v-if="claim.decisionNote" class="lf-invoice-view-grid__full"><dt>{{ t('librefinance', 'Note of the review') }}</dt>
          <dd class="lf-detail-notes">{{ claim.decisionNote }}</dd></div>
        <div v-if="claim.notes" class="lf-invoice-view-grid__full"><dt>{{ t('librefinance', 'Notes') }}</dt><dd class="lf-detail-notes">{{ claim.notes }}</dd></div>
      </dl>
      <div v-if="claim.items.length" class="lf-detail-table-scroll">
        <table class="lf-detail-table" data-testid="expense-items">
          <thead><tr>
            <th scope="col">{{ t('librefinance', 'Date') }}</th>
            <th scope="col">{{ t('librefinance', 'Description') }}</th>
            <th scope="col">{{ t('librefinance', 'Receipt file') }}</th>
            <th scope="col" class="lf-detail-number">{{ t('librefinance', 'Amount') }}</th>
          </tr></thead>
          <tbody><tr v-for="item in claim.items" :key="item.id">
            <td><time :datetime="item.spentOn">{{ formatLedgerDate(item.spentOn) }}</time></td>
            <td>{{ item.description }}</td>
            <td><a v-if="item.receiptName" :href="receiptUrl(item)" download>{{ item.receiptName }}</a>
              <div v-for="warning in itemWarnings(item)" :key="warning" class="lf-state-warning">{{ warning }}</div></td>
            <td class="lf-detail-number">{{ money(item.amountMinor) }}</td>
          </tr></tbody>
        </table>
      </div>
      <ul class="lf-detail-list" :aria-label="t('librefinance', 'Amounts')">
        <li><span>{{ t('librefinance', 'Total') }}</span><strong>{{ money(claim.totalMinor) }}</strong></li>
        <li v-if="claim.advanceId"><span>{{ t('librefinance', 'Covered by the advance {title}', { title: claim.advanceTitle }, raw) }}</span>
          <strong>{{ money(claim.coveredMinor) }}</strong></li>
        <li v-if="claim.kind === 'expense'"><span>{{ t('librefinance', 'To pay back') }}</span><strong data-testid="expense-payable">{{ money(claim.payableMinor) }}</strong></li>
        <template v-if="claim.kind === 'advance' && ['approved', 'settled'].includes(claim.status)">
          <li><span>{{ t('librefinance', 'Already accounted for') }}</span><strong>{{ money(claim.accountedMinor) }}</strong></li>
          <li v-if="claim.status === 'approved'"><span>{{ t('librefinance', 'Left of the advance') }}</span><strong>{{ money(claim.availableMinor) }}</strong></li>
          <li v-else><span>{{ t('librefinance', 'To be given back') }}</span><strong>{{ money(claim.returnedMinor) }}</strong></li>
        </template>
        <li v-if="claim.payable"><span>{{ t('librefinance', 'Paid of the bill due on {date}', { date: formatLedgerDate(claim.payable.dueOn) }, raw) }}</span>
          <strong>{{ money(claim.payable.paidMinor) }}</strong></li>
      </ul>
      <form v-if="asking" class="lf-dialog-form" data-testid="expense-decision" @submit.prevent="decide">
        <p v-if="asking === 'approve' && claim.payableMinor > 0">
          {{ t('librefinance', 'A bill of {amount} is created in the accounts payable.', { amount: money(claim.payableMinor) }, raw) }}</p>
        <p v-if="asking === 'approve' && claim.payableMinor === 0">{{ t('librefinance', 'The advance covers everything. No bill is created.') }}</p>
        <p v-if="asking === 'close'">{{ claim.availableMinor
          ? t('librefinance', 'An amount of {amount} to receive is created, to be given back.', { amount: money(claim.availableMinor) }, raw)
          : t('librefinance', 'Everything was accounted for. Nothing is given back.') }}</p>
        <div v-if="asking !== 'decline'" class="lf-form-grid">
          <LfContactSelect id="lf-expense-contact" v-model="contactId" :label="t('librefinance', 'Contact')" :none="t('librefinance', 'None')" :disabled="busy" />
          <LfDateField id="lf-expense-due" v-model="dueOn" :label="t('librefinance', 'Due date')" :disabled="busy" />
        </div>
        <NcTextField v-if="asking !== 'close'" v-model="note" maxlength="500" :required="asking === 'decline'"
          :label="asking === 'decline' ? t('librefinance', 'Reason') : t('librefinance', 'Note (optional)')" :disabled="busy" />
        <div class="lf-form-actions">
          <NcButton variant="tertiary" :disabled="busy" @click="asking = ''">{{ t('librefinance', 'Back') }}</NcButton>
          <NcButton type="submit" variant="primary" :disabled="busy || (asking === 'decline' && !note.trim())">{{ t('librefinance', 'Confirm') }}</NcButton>
        </div>
      </form>
      <div v-else class="lf-form-actions">
        <template v-if="claim.own && claim.status === 'draft'">
          <NcButton variant="tertiary" :disabled="busy" @click="run('cancel')">{{ t('librefinance', 'Discard') }}</NcButton>
          <NcButton variant="secondary" :disabled="busy" @click="emit('edit', claim)">{{ t('librefinance', 'Edit') }}</NcButton>
          <NcButton variant="primary" :disabled="busy" @click="run('submit')">{{ t('librefinance', 'Send for review') }}</NcButton>
        </template>
        <NcButton v-if="claim.own && claim.status === 'submitted'" variant="secondary" :disabled="busy" @click="run('withdraw')">{{ t('librefinance', 'Take back') }}</NcButton>
        <NcButton v-if="claim.own && claim.status === 'declined'" variant="secondary" :disabled="busy" @click="emit('copy', claim)">{{ t('librefinance', 'Correct in a new claim') }}</NcButton>
        <template v-if="claim.canReview && claim.status === 'submitted'">
          <NcButton variant="tertiary" :disabled="busy" @click="asking = 'decline'">{{ t('librefinance', 'Decline') }}</NcButton>
          <NcButton variant="primary" :disabled="busy" @click="asking = 'approve'">{{ t('librefinance', 'Approve') }}</NcButton>
        </template>
        <NcButton v-if="canClose" variant="primary" :disabled="busy" @click="asking = 'close'">{{ t('librefinance', 'Close the advance') }}</NcButton>
      </div>
    </div>
  </NcDialog>
</template>
