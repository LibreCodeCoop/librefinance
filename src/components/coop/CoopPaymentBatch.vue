<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Payment batch of a published run: preview each member's open production
// bill and payment destination (masked), then let the module create a DRAFT
// LibreFinance batch. Nothing is paid here: the batch is submitted and
// approved on the payments screen.
import { computed, inject, onBeforeUnmount, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import LfDateField from '../LfDateField.vue'
import LfSelect from '../LfSelect.vue'
import { listBankConnections } from '../../services/api.js'
import { coopProductionError, membersWithoutDestination } from '../../services/coopProductionApi.js'
import { methodLabel, scheduleParts, scheduleSeconds } from '../../services/paymentBatches.js'

const props = defineProps({ run: { type: Object, required: true } })
const emit = defineEmits(['close'])
const { api, spaceId, money } = inject('lfCoop')
const w = inject('lfWorkspace')
const navigate = inject('lfNavigate', () => {})
const focus = inject('lfPaymentBatchFocus', ref(0))

const preview = ref(null)
const connections = ref([])
const connectionId = ref(0)
const counterAccountId = ref(0)
const date = ref('')
const time = ref('09:00')
const description = ref('')
const bankScheduling = ref(false)
const exclude = ref(false)
const again = ref(false)
const busy = ref(false)
const error = ref('')
const refused = ref([])
const result = ref(null)
let generation = 0

const connectionOptions = computed(() => connections.value
  .filter(c => c.status === 'active')
  .map(c => ({ value: c.id, label: (w.accountNameById?.(c.bankAccountId) || '#' + c.bankAccountId) + ' · ' + c.providerId })))
const counterOptions = computed(() => w.accounts.value
  .filter(a => a.active && a.kind !== 'group' && !a.is_bank)
  .map(a => ({ value: a.id, label: [a.code, a.name].filter(Boolean).join(' · ') })))
const members = computed(() => preview.value?.members ?? [])
const withoutDestination = computed(() => members.value.filter(m => m.payable && !m.destination))
const existing = computed(() => preview.value?.batch?.status === 'created' ? preview.value.batch : null)
const scheduledAt = computed(() => scheduleSeconds(date.value, time.value))
const valid = computed(() => !busy.value && preview.value && connectionId.value && counterAccountId.value
  && scheduledAt.value > 0 && preview.value.totalCents > 0
  && (withoutDestination.value.length === 0 || exclude.value) && (!existing.value || again.value))

function memberName(m) {
  return m.name || '#' + m.contactId
}
function billStatus(m) {
  if (m.payable) return m.billStatus === 'partially_paid' ? t('librefinance', 'Partially paid') : t('librefinance', 'Open')
  if (m.billStatus === 'paid') return t('librefinance', 'Paid')
  if (m.billStatus === 'cancelled') return t('librefinance', 'Cancelled')
  return t('librefinance', 'Not payable')
}

async function load() {
  const token = ++generation
  busy.value = true
  error.value = ''
  try {
    const [data] = await Promise.all([api.paymentBatchPreview(props.run.id), loadConnections()])
    if (token !== generation) return
    preview.value = data
    const due = data.members.find(m => m.payable)
    if (!date.value) date.value = scheduleParts(Date.now() / 1000).date
    if (due === undefined && !data.batch) error.value = t('librefinance', 'No production bill of this run is open.')
  } catch (cause) {
    if (token === generation) error.value = coopProductionError(cause)
  } finally {
    if (token === generation) busy.value = false
  }
}
async function loadConnections() {
  const found = []
  let after = 0
  for (let page = 0; page < 10; page++) {
    const data = await listBankConnections(spaceId, after)
    found.push(...(data.connections || []))
    if (!data.nextAfterId) break
    after = Number(data.nextAfterId)
  }
  connections.value = found
}
async function create() {
  if (!valid.value) return
  const token = ++generation
  busy.value = true
  error.value = ''
  refused.value = []
  try {
    const data = await api.createPaymentBatch(props.run.id, {
      connectionId: Number(connectionId.value), counterAccountId: Number(counterAccountId.value),
      scheduledAt: scheduledAt.value, description: description.value, bankScheduling: bankScheduling.value,
      excludeWithoutDestination: exclude.value, again: again.value,
    })
    if (token !== generation) return
    result.value = data.batch
  } catch (cause) {
    if (token !== generation) return
    refused.value = membersWithoutDestination(cause)
    error.value = coopProductionError(cause)
    if (refused.value.length) await refreshPreview(token)
  } finally {
    if (token === generation) busy.value = false
  }
}
// A refusal listing members without a destination: show the current destinations (and the option to
// leave them out), keeping the refusal visible.
async function refreshPreview(token) {
  try {
    const data = await api.paymentBatchPreview(props.run.id)
    if (token === generation) preview.value = data
  } catch {
    // The refusal already explains what to do; a failed refresh keeps the previous preview.
  }
}
function openBatch(batchId) {
  focus.value = Number(batchId)
  emit('close')
  navigate('payments')
}
load()
onBeforeUnmount(() => { ++generation })
</script>
<template>
  <NcDialog :open="true" size="large" content-classes="lf-finance-dialog-content" :no-close="busy"
    :name="t('librefinance', 'Payment batch of run #{id}', { id: run.id })" @update:open="$event || emit('close')">
    <div class="lf-dialog-form" data-testid="coop-payment-batch">
      <NcNoteCard type="info">
        {{ t('librefinance', 'A draft batch pays the open production bill of each member to their Pix key or bank account. Nothing is paid until someone sends it for approval on the payments screen, it is approved and its date arrives.') }}
      </NcNoteCard>
      <NcNoteCard v-if="error" type="error" role="alert">
        {{ error }}
        <ul v-if="refused.length">
          <li v-for="m in refused" :key="m.memberId">{{ memberName(m) }}</li>
        </ul>
      </NcNoteCard>

      <template v-if="result">
        <NcNoteCard type="success" role="status">
          {{ t('librefinance', 'Draft batch #{id} created: {count} payments, {total}.', { id: result.batchId, count: result.itemCount, total: money(result.totalCents) }) }}
        </NcNoteCard>
        <p v-if="result.excluded.length" class="lf-muted">
          {{ t('librefinance', 'Left out without a payment destination: {names}', { names: result.excluded.map(memberName).join(', ') }) }}
        </p>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="emit('close')">{{ t('librefinance', 'Close') }}</NcButton>
          <NcButton variant="primary" @click="openBatch(result.batchId)">{{ t('librefinance', 'Open in Payments') }}</NcButton>
        </div>
      </template>

      <template v-else-if="preview">
        <NcNoteCard v-if="existing" type="warning">
          {{ t('librefinance', 'Batch #{id} was already prepared for this run ({count} payments, {total}).', { id: existing.batchId, count: existing.itemCount, total: money(existing.totalCents) }) }}
          <NcButton variant="tertiary" :disabled="busy" @click="openBatch(existing.batchId)">{{ t('librefinance', 'Open in Payments') }}</NcButton>
          <NcCheckboxRadioSwitch v-model="again" type="checkbox" :disabled="busy">
            {{ t('librefinance', 'It was cancelled: prepare a new batch') }}
          </NcCheckboxRadioSwitch>
        </NcNoteCard>
        <div class="lf-table-scroll">
          <table class="lf-data-table">
            <thead><tr>
              <th>{{ t('librefinance', 'Member') }}</th>
              <th>{{ t('librefinance', 'Bill') }}</th>
              <th>{{ t('librefinance', 'Status') }}</th>
              <th class="lf-num">{{ t('librefinance', 'To pay') }}</th>
              <th>{{ t('librefinance', 'Payment destination') }}</th>
            </tr></thead>
            <tbody>
              <tr v-for="m in members" :key="m.invoiceId" :class="{ 'lf-muted': !m.payable }">
                <td>{{ memberName(m) }}</td>
                <td class="lf-code">{{ m.number }}</td>
                <td>{{ billStatus(m) }}</td>
                <td class="lf-num">{{ m.payable ? money(m.openCents) : '—' }}</td>
                <td>
                  <span v-if="m.destination">{{ methodLabel(m.destination.method) }} · {{ m.destination.masked }}</span>
                  <span v-else-if="m.payable" class="lf-state lf-state-bad">{{ t('librefinance', 'No Pix key or bank account') }}</span>
                  <span v-else>—</span>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        <p>
          {{ t('librefinance', '{count} payments with a destination, {total}.', { count: preview.payableCount - preview.withoutDestinationCount, total: money(preview.totalCents) }) }}
        </p>
        <NcCheckboxRadioSwitch v-if="withoutDestination.length" v-model="exclude" type="checkbox" :disabled="busy">
          {{ t('librefinance', 'Leave out the {count} members without a payment destination', { count: withoutDestination.length }) }}
        </NcCheckboxRadioSwitch>
        <form class="lf-form-grid" @submit.prevent="create">
          <LfSelect id="lf-coop-pay-connection" v-model="connectionId" :options="connectionOptions"
            :label="t('librefinance', 'Pay from (bank connection)')" :disabled="busy" />
          <LfSelect id="lf-coop-pay-counter" v-model="counterAccountId" :options="counterOptions"
            :label="t('librefinance', 'Expense account used to settle the payables')" :disabled="busy" />
          <LfDateField id="lf-coop-pay-date" v-model="date" :label="t('librefinance', 'Payment date')" :disabled="busy" />
          <div class="lf-field">
            <label class="lf-field-label" for="lf-coop-pay-time">{{ t('librefinance', 'Time (Brasília)') }}</label>
            <input id="lf-coop-pay-time" v-model="time" type="time" required :disabled="busy">
          </div>
          <NcTextField id="lf-coop-pay-description" v-model="description" maxlength="140" :disabled="busy"
            :label="t('librefinance', 'Description')" />
          <NcCheckboxRadioSwitch v-model="bankScheduling" :disabled="busy">
            {{ t('librefinance', 'Schedule at the bank when the date is a future day (the time is then ignored)') }}
          </NcCheckboxRadioSwitch>
          <p v-if="!connectionOptions.length" class="lf-muted">
            {{ t('librefinance', 'Connect a bank account that can make payments before preparing a batch.') }}
          </p>
          <div class="lf-form-actions">
            <NcButton variant="tertiary" type="button" :disabled="busy" @click="emit('close')">{{ t('librefinance', 'Cancel') }}</NcButton>
            <NcButton variant="primary" type="submit" :disabled="!valid" data-testid="coop-payment-batch-create">
              {{ t('librefinance', 'Create draft batch') }}
            </NcButton>
          </div>
        </form>
      </template>
    </div>
  </NcDialog>
</template>
