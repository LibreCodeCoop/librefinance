<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, onBeforeUnmount, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import LfDateField from './LfDateField.vue'
import { businessToday, formatLedgerDate } from '../date.js'
import { formatContextMoney } from '../money.js'
import { exceeds, partsForm, partsPayload } from '../salesOrders.js'
import { acceptExcess, moveOrder, orderError, orderStatuses, readOrder } from '../salesOrdersApi.js'

const props = defineProps({ order: { type: Object, required: true } })
const emit = defineEmits(['close', 'edit', 'changed'])
const { activeId, writable, space } = inject('lfWorkspace')
const working = ref(false)
const problem = ref('')
const notice = ref('')
/** The open form: deliveries, invoices, finish or excess. */
const form = ref(null)
let alive = true
onBeforeUnmount(() => { alive = false })
const money = minor => formatContextMoney(Number(minor), space.value)
const raw = { escape: false, sanitize: false }
const id = () => Number(activeId.value)
const moving = computed(() => ['deliveries', 'invoices'].includes(form.value?.action))
const untouched = computed(() => !props.order.events.some(event => event.counts))
const actions = computed(() => writable.value && props.order.status === 'open')

async function run(task) {
  if (working.value) return
  working.value = true
  problem.value = ''
  notice.value = ''
  try {
    const changed = await task()
    if (alive) { form.value = null; emit('changed', changed) }
  } catch (cause) {
    if (!alive) return
    problem.value = orderError(cause)
    // The form keeps what was typed, over the current state.
    if (cause?.response?.status === 409) { try { emit('changed', await readOrder(id(), props.order.id)) } catch { /* the first problem stays */ } }
  } finally { working.value = false }
}
function begin(action, extra = {}) {
  problem.value = ''
  notice.value = ''
  form.value = { action, on: businessToday(), dueOn: businessToday(), number: '', text: '', requestKey: crypto.randomUUID(),
    rows: partsForm(props.order.lines, action === 'invoices' ? 'invoiced' : 'delivered'), ...extra }
}
function submit() {
  const f = form.value
  const reason = f.text.trim() || null
  if (f.action === 'excess') return run(() => acceptExcess(id(), props.order.id, f.invoiceId, reason || ''))
  if (f.action === 'finish') return run(() => moveOrder(id(), props.order, 'finish', { status: f.status, reason: reason || '' }))
  const parts = partsPayload(f.rows)
  if (!parts) { problem.value = t('librefinance', 'Enter whole quantities, at least one above zero.'); return }
  if (f.action === 'deliveries') return run(() => moveOrder(id(), props.order, 'deliveries', { requestKey: f.requestKey, on: f.on, parts, note: reason }))
  return run(async () => {
    const made = await moveOrder(id(), props.order, 'invoices', { requestKey: f.requestKey, number: f.number, issueOn: f.on, dueOn: f.dueOn, parts,
      excessReason: exceeds(f.rows) ? reason : null })
    notice.value = t('librefinance', 'Draft invoice created. Review it in Invoices before issuing it.')
    return made.order
  })
}
const undo = event => run(() => moveOrder(id(), props.order, 'deliveries/' + event.id + '/undo'))
const summary = event => event.parts.map(part => part.quantity + ' × ' + (props.order.lines.find(line => line.id === part.lineId)?.description || '')).join(', ')
</script>

<template>
  <NcDialog size="large" content-classes="lf-finance-dialog-content" :open="true" :name="t('librefinance', 'Order {number}', { number: order.number }, raw)" @update:open="!$event && emit('close')">
    <div class="lf-dialog-form" data-testid="order-detail">
      <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
      <NcNoteCard v-if="notice" type="success" role="status">{{ notice }}</NcNoteCard>
      <p><strong data-testid="order-status">{{ orderStatuses[order.status] }}</strong> · {{ order.contactName }} · {{ formatLedgerDate(order.orderedOn) }}
        <template v-if="order.deliverBy"> · {{ t('librefinance', 'Deliver by {date}', { date: formatLedgerDate(order.deliverBy) }, raw) }}</template></p>
      <p v-if="order.note">{{ order.note }}</p>
      <p v-if="order.closeReason">{{ order.closeReason }}</p>
      <div class="lf-detail-table-scroll"><table class="lf-detail-table" data-testid="order-lines">
        <thead><tr><th>{{ t('librefinance', 'Description') }}</th><th class="lf-detail-number">{{ t('librefinance', 'Ordered') }}</th>
          <th class="lf-detail-number">{{ t('librefinance', 'Delivered') }}</th><th class="lf-detail-number">{{ t('librefinance', 'Invoiced') }}</th>
          <th class="lf-detail-number">{{ t('librefinance', 'Total') }}</th></tr></thead>
        <tbody><tr v-for="line in order.lines" :key="line.id"><td>{{ line.description }}</td><td class="lf-detail-number">{{ line.quantity }}</td>
          <td class="lf-detail-number">{{ line.delivered }}</td><td class="lf-detail-number">{{ line.invoiced }}</td><td class="lf-detail-number">{{ money(line.totalMinor) }}</td></tr></tbody>
      </table></div>

      <template v-if="order.events.length">
        <h3>{{ t('librefinance', 'Deliveries and invoices') }}</h3>
        <ul class="lf-detail-list"><li v-for="event in order.events" :key="event.id">
          <span>{{ event.kind === 'delivery' ? t('librefinance', 'Delivery') : t('librefinance', 'Invoice {number}', { number: event.invoiceNumber }, raw) }} · {{ formatLedgerDate(event.on) }} · {{ summary(event) }}
            <template v-if="!event.counts"> · {{ t('librefinance', 'does not count: undone or cancelled') }}</template>
            <template v-if="event.excessReason"> · {{ t('librefinance', 'more than the order, accepted by {user}: {reason}', { user: event.excessBy, reason: event.excessReason }, raw) }}</template>
            <template v-if="event.note"> · {{ event.note }}</template></span>
          <NcButton v-if="actions && event.kind === 'delivery' && event.counts" variant="tertiary" :disabled="working" @click="undo(event)">{{ t('librefinance', 'Undo') }}</NcButton>
          <NcButton v-if="writable && event.kind === 'invoice' && event.invoiceStatus === 'draft' && !event.excessReason" variant="tertiary" :disabled="working"
            @click="begin('excess', { invoiceId: event.invoiceId })">{{ t('librefinance', 'Accept more than the order') }}</NcButton>
        </li></ul>
      </template>

      <form v-if="form" class="lf-dialog-form" data-testid="order-move" @submit.prevent="submit">
        <div v-if="moving" class="lf-form-grid">
          <NcTextField v-for="row in form.rows" :key="row.lineId" v-model="row.quantity" inputmode="numeric"
            :label="t('librefinance', '{item}: quantity, {left} left', { item: row.description, left: row.left }, raw)" />
        </div>
        <div class="lf-form-grid">
          <NcTextField v-if="form.action === 'invoices'" v-model="form.number" :label="t('librefinance', 'Invoice number')" maxlength="80" required />
          <LfDateField v-if="moving" id="lf-order-move-date" v-model="form.on" :label="form.action === 'invoices' ? t('librefinance', 'Issue date') : t('librefinance', 'Date')" />
          <LfDateField v-if="form.action === 'invoices'" id="lf-order-move-due" v-model="form.dueOn" :label="t('librefinance', 'Due date')" />
          <NcTextField v-if="form.action === 'deliveries'" v-model="form.text" :label="t('librefinance', 'Note (optional)')" maxlength="500" />
          <NcTextField v-else-if="form.action !== 'invoices' || exceeds(form.rows)" v-model="form.text" maxlength="500" required
            :label="form.action === 'finish' ? t('librefinance', 'Reason') : t('librefinance', 'Reason to invoice more than the order')" />
        </div>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="form = null">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton variant="primary" type="submit" :disabled="working">{{ form.action === 'invoices' ? t('librefinance', 'Create draft invoice') : t('librefinance', 'Confirm') }}</NcButton>
        </div>
      </form>
      <div v-else-if="actions" class="lf-form-actions">
        <NcButton v-if="untouched" variant="tertiary" @click="begin('finish', { status: 'cancelled' })">{{ t('librefinance', 'Cancel order') }}</NcButton>
        <NcButton v-else variant="tertiary" @click="begin('finish', { status: 'closed' })">{{ t('librefinance', 'Close order') }}</NcButton>
        <NcButton v-if="!order.events.length" variant="secondary" @click="emit('edit')">{{ t('librefinance', 'Edit order') }}</NcButton>
        <NcButton v-if="order.toDeliver" variant="secondary" data-testid="order-deliver" @click="begin('deliveries')">{{ t('librefinance', 'Record delivery') }}</NcButton>
        <NcButton variant="primary" data-testid="order-invoice" @click="begin('invoices')">{{ t('librefinance', 'Invoice the order') }}</NcButton>
      </div>
    </div>
  </NcDialog>
</template>
