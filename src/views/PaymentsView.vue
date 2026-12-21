<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Payment batches: prepare, approve and follow payments made through the
// bank connection. The server decides who may do what; the buttons only
// follow the role so nobody is offered an action that would be refused.
import { businessTimeZone, formatInstant } from '../date.js'
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import { PasswordConfirmationCancelledError, confirmPassword } from '@nextcloud/password-confirmation'
import '@nextcloud/password-confirmation/style.css'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import LfContactName from '../components/LfContactName.vue'
import LfPageHeader from '../components/LfPageHeader.vue'
import PaymentBatchEditor from '../components/PaymentBatchEditor.vue'
import PaymentApprovalRules from '../components/PaymentApprovalRules.vue'
import { listBankConnections } from '../services/api.js'
import { formatLedgerMoney } from '../money.js'
import { useUrlFilters } from '../composables/useUrlFilters.js'
import { oneOf } from '../urlFilters.js'
import {
  approvePaymentBatch, batchStatusLabel, changePaymentBatch, itemCounts, itemStatusLabel,
  listPaymentBatches, methodLabel, paymentCodeMessage, paymentError, refreshPaymentBatch, showPaymentBatch,
} from '../services/paymentBatches.js'

const w = inject('lfWorkspace')
const spaceId = Number(w.activeId.value)
const role = computed(() => w.space.value?.role)
const canPrepare = computed(() => ['owner', 'manager', 'operator'].includes(role.value))
const canManageRules = computed(() => role.value === 'owner')

const filters = [
  { id: '', label: t('librefinance', 'All') },
  { id: 'draft', label: batchStatusLabel('draft') },
  { id: 'pending_approval', label: batchStatusLabel('pending_approval') },
  { id: 'approved', label: t('librefinance', 'Approved') },
  { id: 'executing', label: batchStatusLabel('executing') },
  { id: 'completed', label: batchStatusLabel('completed') },
  { id: 'completed_with_failures', label: batchStatusLabel('completed_with_failures') },
  { id: 'cancelled', label: batchStatusLabel('cancelled') },
]
const filter = ref('')
// The batch status filter stays in the URL (reload and shared links keep it).
useUrlFilters({ status: { default: '', parse: oneOf(filters.map(item => item.id).filter(Boolean)) } },
  { status: filter })
const batches = ref([])
const nextAfterId = ref(null)
const loading = ref(false)
const error = ref('')
const connections = ref([])
const detail = ref(null)
const detailLoading = ref(false)
const actionError = ref('')
const notice = ref('')
const busy = ref(false)
const confirmApprove = ref(false)
const editorOpen = ref(false)
const editing = ref(null)
const pickOnOpen = ref(false)
const rulesOpen = ref(false)
const startRequest = inject('lfPaymentBatchStart', ref(false))
let listToken = 0
let detailToken = 0
let poll = 0

function money(cents) {
  return formatLedgerMoney(Number(cents) || 0, 'BRL')
}
function when(seconds) {
  if (!seconds) return '—'
  return formatInstant(seconds, { dateStyle: 'short', timeStyle: 'short', timeZone: businessTimeZone() })
}
function connectionName(id) {
  const c = connections.value.find(item => Number(item.id) === Number(id))
  return c ? w.accountNameById(c.bankAccountId) + ' · ' + c.providerId : '#' + id
}
function contactName(id) {
  if (!id) return ''
  return w.contacts.value.find(c => Number(c.id) === Number(id))?.name || '#' + id
}

async function loadConnections() {
  try {
    const found = []
    let after = 0
    for (let page = 0; page < 10; page++) {
      const data = await listBankConnections(spaceId, after)
      found.push(...(data.connections || []))
      if (!data.nextAfterId) break
      after = Number(data.nextAfterId)
    }
    connections.value = found
  } catch {
    connections.value = []
  }
}
async function load(more = false) {
  const token = ++listToken
  loading.value = true
  error.value = ''
  try {
    const data = await listPaymentBatches(spaceId, { status: filter.value, afterId: more ? nextAfterId.value : 0 })
    if (token !== listToken) return
    batches.value = more ? [...batches.value, ...data.batches] : data.batches
    nextAfterId.value = data.nextAfterId
  } catch (cause) {
    if (token === listToken) error.value = paymentError(cause)
  } finally {
    if (token === listToken) loading.value = false
  }
}
function replaceInList(batch) {
  const index = batches.value.findIndex(b => b.id === batch.id)
  const { items, approvals, rule, requiredApprovals, canApprove, ...summary } = batch
  if (index >= 0) batches.value.splice(index, 1, summary)
  else batches.value.unshift(summary)
}
function schedulePoll() {
  clearTimeout(poll)
  // While the bank works on a batch, read it again now and then (no bank call: refresh is explicit).
  if (detail.value && ['approved', 'executing'].includes(detail.value.status)) {
    poll = setTimeout(() => open(detail.value.id, true), 30000)
  }
}
async function open(batchId, quiet = false) {
  const token = ++detailToken
  if (!quiet) {
    detailLoading.value = true
    actionError.value = ''
    notice.value = ''
    confirmApprove.value = false
  }
  try {
    const data = await showPaymentBatch(spaceId, batchId)
    if (token !== detailToken) return
    detail.value = data
    replaceInList(data)
  } catch (cause) {
    if (token === detailToken && !quiet) actionError.value = paymentError(cause)
  } finally {
    if (token === detailToken) {
      detailLoading.value = false
      schedulePoll()
    }
  }
}
function closeDetail() {
  ++detailToken
  clearTimeout(poll)
  detail.value = null
}
async function act(run, success) {
  if (busy.value || !detail.value) return
  busy.value = true
  actionError.value = ''
  notice.value = ''
  try {
    const data = await run(detail.value)
    detail.value = data
    replaceInList(data)
    notice.value = success
    confirmApprove.value = false
  } catch (cause) {
    if (cause instanceof PasswordConfirmationCancelledError) return
    actionError.value = paymentError(cause)
    if (cause?.response?.status === 409) await open(detail.value.id, true)
  } finally {
    busy.value = false
    schedulePoll()
  }
}
const submit = () => act(b => changePaymentBatch(spaceId, b.id, 'submit', b.version),
  t('librefinance', 'Batch sent for approval.'))
// Approving moves money: Nextcloud asks for the password again (the server refuses without a recent confirmation).
const approve = () => act(async b => {
  await confirmPassword()
  return approvePaymentBatch(spaceId, b.id, b.contentHash)
},
  t('librefinance', 'Approval recorded.'))
const toDraft = () => act(b => changePaymentBatch(spaceId, b.id, 'return-to-draft', b.version),
  t('librefinance', 'Batch returned to draft.'))
const cancel = () => act(b => changePaymentBatch(spaceId, b.id, 'cancel', b.version),
  t('librefinance', 'Batch cancelled. Payments already sent to the bank are not undone.'))
const refresh = () => act(b => refreshPaymentBatch(spaceId, b.id),
  t('librefinance', 'Status checked with the bank.'))

function newBatch() {
  editing.value = null
  pickOnOpen.value = false
  editorOpen.value = true
}
function edit() {
  editing.value = detail.value
  editorOpen.value = true
}
function saved(batch) {
  editorOpen.value = false
  detail.value = batch
  replaceInList(batch)
  notice.value = t('librefinance', 'Draft saved. Send it for approval when it is ready.')
}

const counts = computed(() => itemCounts(detail.value?.items || []))
const editable = computed(() => ['draft', 'pending_approval', 'approved'].includes(detail.value?.status))
const cancellable = computed(() => ['draft', 'pending_approval', 'approved', 'executing'].includes(detail.value?.status))
const ruleText = computed(() => {
  const rule = detail.value?.rule
  if (!rule) return ''
  const parts = [detail.value.requiredApprovals === 1
    ? t('librefinance', 'Needs one approval')
    : t('librefinance', 'Needs two approvals')]
  if (!rule.preparerMayApprove) parts.push(t('librefinance', 'not from whoever prepared it'))
  if (rule.exemptUserIds.length) {
    parts.push(t('librefinance', '{users} may approve alone', { users: rule.exemptUserIds.join(', ') }))
  }
  return parts.join(' · ')
})

watch(filter, () => load())
// Opened from a cooperative production run: show the draft batch it created.
const focusRequest = inject('lfPaymentBatchFocus', ref(0))
if (Number(focusRequest.value) > 0) {
  const batchId = Number(focusRequest.value)
  focusRequest.value = 0
  // Without the detail section its error would not show: report a failed load at the top.
  open(batchId).then(() => {
    if (!detail.value && actionError.value) error.value = actionError.value
  })
}
// Opened from "Pay in batch": start a new batch with the payable picker open.
if (startRequest.value) {
  startRequest.value = false
  if (canPrepare.value) {
    editing.value = null
    editorOpen.value = true
    pickOnOpen.value = true
  }
}
loadConnections()
load()
onBeforeUnmount(() => clearTimeout(poll))
</script>
<template>
  <div class="lf-view lf-payments">
    <LfPageHeader :title="t('librefinance', 'Payments')" :eyebrow="t('librefinance', 'FINANCE')"
      :description="t('librefinance', 'Pay suppliers and cooperative members in batches by Pix or transfer, with approval and a scheduled date.')">
      <template #actions>
        <NcButton v-if="canManageRules" variant="tertiary" data-test="payment-rules-open" @click="rulesOpen = true">
          {{ t('librefinance', 'Approval rules') }}
        </NcButton>
        <NcButton v-if="canPrepare" variant="primary" data-test="payment-batch-new" @click="newBatch">
          {{ t('librefinance', 'New payment batch') }}
        </NcButton>
      </template>
    </LfPageHeader>

    <nav class="lf-pay-filters" :aria-label="t('librefinance', 'Batch status')">
      <NcButton v-for="item in filters" :key="item.id" :variant="filter === item.id ? 'primary' : 'tertiary'"
        :aria-pressed="filter === item.id" @click="filter = item.id">
        {{ item.label }}
      </NcButton>
    </nav>
    <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
    <NcNoteCard v-if="notice && !detail" type="success">{{ notice }}</NcNoteCard>

    <div class="lf-pay-layout">
      <section class="lf-pay-list">
        <NcLoadingIcon v-if="loading && !batches.length" />
        <NcEmptyContent v-else-if="!batches.length && !error" :name="t('librefinance', 'No payment batches')"
          :description="t('librefinance', 'Prepare a batch to pay several payables at once.')" />
        <div v-else class="lf-table-scroll">
          <table class="lf-data-table">
            <thead><tr>
              <th>{{ t('librefinance', 'Date') }}</th><th>{{ t('librefinance', 'Description') }}</th>
              <th>{{ t('librefinance', 'Payments') }}</th><th>{{ t('librefinance', 'Total') }}</th>
              <th>{{ t('librefinance', 'Status') }}</th>
            </tr></thead>
            <tbody>
              <tr v-for="batch in batches" :key="batch.id" :data-payment-batch="batch.id"
                :class="{ 'lf-pay-selected': detail?.id === batch.id }">
                <td>{{ when(batch.scheduledAt) }}</td>
                <td><a href="#" @click.prevent="open(batch.id)">{{ batch.description }}</a></td>
                <td>{{ batch.itemCount }}</td>
                <td>{{ money(batch.totalCents) }}</td>
                <td><span class="lf-state" :data-status="batch.status">{{ batchStatusLabel(batch.status) }}</span></td>
              </tr>
            </tbody>
          </table>
        </div>
        <NcButton v-if="nextAfterId" variant="tertiary" :disabled="loading" @click="load(true)">
          {{ t('librefinance', 'Load more') }}
        </NcButton>
      </section>

      <section v-if="detail || detailLoading" class="lf-pay-detail" data-test="payment-batch-detail">
        <NcLoadingIcon v-if="detailLoading && !detail" />
        <template v-else-if="detail">
          <div class="lf-pay-detail-head">
            <div>
              <h2>{{ detail.description }}</h2>
              <p class="lf-muted">
                {{ connectionName(detail.connectionId) }} · {{ when(detail.scheduledAt) }}
                <template v-if="detail.bankScheduling"> · {{ t('librefinance', 'scheduled at the bank') }}</template>
              </p>
              <p>
                <span class="lf-state" :data-status="detail.status">{{ batchStatusLabel(detail.status) }}</span>
                · {{ t('librefinance', '{count} payments', { count: detail.itemCount }) }} · <strong>{{ money(detail.totalCents) }}</strong>
              </p>
              <p v-if="detail.items.length && !['draft', 'pending_approval'].includes(detail.status)" class="lf-muted">
                {{ t('librefinance', 'Paid: {paid} · Not paid: {failed} · Cancelled: {cancelled} · In progress: {open}', counts) }}
              </p>
            </div>
            <NcButton variant="tertiary" @click="closeDetail">{{ t('librefinance', 'Close') }}</NcButton>
          </div>

          <NcNoteCard v-if="detail.lastError && paymentCodeMessage(detail.lastError)" type="warning">
            {{ paymentCodeMessage(detail.lastError) }}
          </NcNoteCard>
          <p class="lf-muted">{{ ruleText }}</p>
          <p v-if="detail.status !== 'draft'" class="lf-muted">
            {{ t('librefinance', 'Prepared by {user}.', { user: detail.preparedBy }) }}
            <template v-if="detail.approvals.length">
              {{ t('librefinance', 'Approved by {users}.', { users: detail.approvals.map(a => a.userId).join(', ') }) }}
            </template>
          </p>

          <NcNoteCard v-if="actionError" type="error" role="alert">{{ actionError }}</NcNoteCard>
          <NcNoteCard v-if="notice" type="success">{{ notice }}</NcNoteCard>

          <div v-if="detail.status === 'pending_approval' && detail.canApprove" class="lf-pay-approve">
            <NcCheckboxRadioSwitch v-model="confirmApprove" :disabled="busy" data-test="payment-batch-confirm">
              {{ t('librefinance', 'I checked the {count} payments of {amount} and authorize them on {date}.', { count: detail.itemCount, amount: money(detail.totalCents), date: when(detail.scheduledAt) }) }}
            </NcCheckboxRadioSwitch>
            <NcButton variant="primary" :disabled="busy || !confirmApprove" data-test="payment-batch-approve" @click="approve">
              {{ t('librefinance', 'Approve payments') }}
            </NcButton>
          </div>
          <div class="lf-pay-actions">
            <NcButton v-if="canPrepare && detail.status === 'draft'" variant="primary" :disabled="busy" data-test="payment-batch-submit"
              @click="submit">
              {{ t('librefinance', 'Send for approval') }}
            </NcButton>
            <NcButton v-if="canPrepare && editable" :disabled="busy" @click="edit">{{ t('librefinance', 'Edit') }}</NcButton>
            <NcButton v-if="canPrepare && ['pending_approval', 'approved'].includes(detail.status)" variant="tertiary" :disabled="busy"
              @click="toDraft">
              {{ t('librefinance', 'Return to draft') }}
            </NcButton>
            <NcButton v-if="canPrepare && ['approved', 'executing', 'completed_with_failures'].includes(detail.status)" variant="tertiary"
              :disabled="busy" @click="refresh">
              {{ t('librefinance', 'Check status with the bank') }}
            </NcButton>
            <NcButton v-if="canPrepare && cancellable" variant="error" :disabled="busy" data-test="payment-batch-cancel" @click="cancel">
              {{ t('librefinance', 'Cancel batch') }}
            </NcButton>
          </div>

          <div class="lf-table-scroll">
            <table class="lf-data-table">
              <thead><tr>
                <th>#</th><th>{{ t('librefinance', 'Payee') }}</th><th>{{ t('librefinance', 'How to pay') }}</th>
                <th>{{ t('librefinance', 'Amount') }}</th><th>{{ t('librefinance', 'Status') }}</th>
              </tr></thead>
              <tbody>
                <tr v-for="item in detail.items" :key="item.id" :data-payment-item="item.id">
                  <td>{{ item.position }}</td>
                  <td>
                    <LfContactName :id="item.contactId || 0" :name="contactName(item.contactId) || item.destination.holderName || '—'" />
                    <div class="lf-muted">{{ item.description }}</div>
                  </td>
                  <td>{{ methodLabel(item.destination.method) }}<div class="lf-muted">{{ item.destinationMasked }}</div></td>
                  <td>{{ money(item.amountCents) }}</td>
                  <td>
                    <span class="lf-state" :data-status="item.status">{{ itemStatusLabel(item.status) }}</span>
                    <div v-if="item.paidAt" class="lf-muted">{{ when(item.paidAt) }}</div>
                    <div v-if="item.failureCode" class="lf-muted">{{ paymentCodeMessage(item.failureCode) || item.failureCode }}</div>
                    <div v-if="item.settledJournalId" class="lf-muted">{{ t('librefinance', 'Recorded in the books') }}</div>
                    <div v-else-if="item.settlementError" class="lf-muted">
                      {{ t('librefinance', 'Paid, but not recorded in the books automatically. Record the payment by hand.') }}
                    </div>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </template>
      </section>
    </div>

    <PaymentBatchEditor :open="editorOpen" :space-id="spaceId" :connections="connections" :batch="editing"
      :pick-on-open="pickOnOpen" @close="editorOpen = false" @saved="saved" />
    <PaymentApprovalRules v-if="canManageRules" :open="rulesOpen" :space-id="spaceId" :connections="connections"
      @close="rulesOpen = false" />
  </div>
</template>
<style scoped>
.lf-pay-filters { display: flex; flex-wrap: wrap; gap: 4px; margin-bottom: 12px; }
.lf-pay-layout { display: grid; grid-template-columns: minmax(0, 1fr); gap: 16px; }
@media (min-width: 1200px) {
  .lf-pay-layout:has(.lf-pay-detail) { grid-template-columns: minmax(0, 2fr) minmax(0, 3fr); }
}
.lf-pay-detail { border: 1px solid var(--color-border); border-radius: var(--border-radius-large); padding: 12px 16px; display: flex; flex-direction: column; gap: 8px; }
.lf-pay-detail-head { display: flex; justify-content: space-between; gap: 8px; align-items: start; }
.lf-pay-detail-head h2 { margin: 0 0 4px; }
.lf-pay-detail p { margin: 0; }
.lf-pay-actions, .lf-pay-approve { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
.lf-pay-selected { background: var(--color-primary-element-light); }
</style>
