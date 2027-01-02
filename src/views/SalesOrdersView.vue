<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { inject, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import InvoiceLinesEditor from '../components/InvoiceLinesEditor.vue'
import LfContactSelect from '../components/LfContactSelect.vue'
import LfDateField from '../components/LfDateField.vue'
import LfPageHeader from '../components/LfPageHeader.vue'
import LfSelect from '../components/LfSelect.vue'
import SalesOrderDetail from '../components/SalesOrderDetail.vue'
import { businessToday, formatLedgerDate } from '../date.js'
import { emptyQuoteLine } from '../quotes.js'
import { listOrders, orderError, orderStatuses, readOrder, saveOrder } from '../salesOrdersApi.js'
import { useSaleLines } from '../useSaleLines.js'

const { activeId, writable } = inject('lfWorkspace')
const orders = ref([])
const next = ref(null)
const filter = ref('pending')
const problem = ref('')
const formProblem = ref('')
const busy = ref(false)
const form = ref(null)
const chosen = ref(null)
const { rules, taxNext, loadTaxes, parsePrice, parseDiscount, money, taxOptions, catalog, addItem, addLine, formLines, payload } = useSaleLines(form)
let generation = 0
let alive = true
onBeforeUnmount(() => { alive = false })
const filters = [{ value: 'pending', label: t('librefinance', 'Still to deliver or invoice') }, { value: 'all', label: t('librefinance', 'All orders') },
  ...Object.entries(orderStatuses).map(([value, label]) => ({ value, label }))]

async function load(more = false) {
  const token = more ? generation : ++generation
  const id = Number(activeId.value)
  if (!id) return
  if (!more) { orders.value = []; next.value = null }
  problem.value = ''
  try {
    const data = await listOrders(id, filter.value, more ? next.value : 0)
    if (!alive || token !== generation) return
    orders.value = [...orders.value, ...data.orders]
    next.value = data.nextBeforeId
  } catch (cause) { if (alive && token === generation) problem.value = orderError(cause) }
}
watch(activeId, () => {
  form.value = null
  chosen.value = null
  load()
}, { immediate: true })
watch(filter, () => load())

function begin(order = null) {
  formProblem.value = ''
  form.value = order ? { id: order.id, revision: order.revision, number: order.number, contactId: order.contactId, orderedOn: order.orderedOn,
    deliverBy: order.deliverBy || '', country: order.country, region: order.region || '', note: order.note || '',
    lines: formLines(order.lines.map(line => ({ ...line.content, quantity: line.quantity }))) }
    : { id: 0, number: '', contactId: 0, orderedOn: businessToday(), deliverBy: '', country: 'BR', region: '', note: '', lines: [emptyQuoteLine()] }
  chosen.value = null
}
async function open(id) {
  const token = generation
  problem.value = ''
  try {
    const order = await readOrder(Number(activeId.value), id)
    if (alive && token === generation) chosen.value = order
  } catch (cause) { if (alive && token === generation) problem.value = orderError(cause) }
}
async function save() {
  if (busy.value) return
  const token = generation
  busy.value = true
  formProblem.value = ''
  try {
    const f = form.value
    const saved = await saveOrder(Number(activeId.value), f, { contactId: Number(f.contactId) || 0, orderedOn: f.orderedOn, deliverBy: f.deliverBy || null,
      country: f.country, region: f.region.trim() || null, note: f.note.trim() || null, lines: payload() })
    if (!alive || token !== generation) return
    form.value = null
    await load()
    chosen.value = saved
  } catch (cause) { if (alive && token === generation) formProblem.value = orderError(cause) } finally { busy.value = false }
}
function changed(order) {
  chosen.value = order
  load()
}
</script>

<template>
  <div class="lf-view">
    <LfPageHeader :title="t('librefinance', 'Orders')" :eyebrow="t('librefinance', 'FINANCE')"
      :description="t('librefinance', 'What was sold and is still to be delivered or invoiced. Orders do not change balances or stock.')">
      <template #actions>
        <NcButton v-if="writable" variant="primary" @click="begin()">{{ t('librefinance', 'New order') }}</NcButton>
      </template>
    </LfPageHeader>
    <section class="lf-surface">
      <LfSelect id="lf-order-filter" v-model="filter" :label="t('librefinance', 'Show')" :options="filters" />
      <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
      <div v-if="orders.length" class="lf-table-scroll"><table class="lf-data-table" data-testid="sales-orders">
        <thead><tr><th>{{ t('librefinance', 'Number') }}</th><th>{{ t('librefinance', 'Customer') }}</th><th>{{ t('librefinance', 'Status') }}</th>
          <th>{{ t('librefinance', 'Deliver by') }}</th><th class="lf-numeric">{{ t('librefinance', 'To deliver') }}</th>
          <th class="lf-numeric">{{ t('librefinance', 'To invoice') }}</th><th class="lf-numeric">{{ t('librefinance', 'Total') }}</th></tr></thead>
        <tbody><tr v-for="order in orders" :key="order.id">
          <td><NcButton variant="tertiary" @click="open(order.id)">{{ order.number }}</NcButton></td>
          <td>{{ order.contactName }}</td><td>{{ orderStatuses[order.status] }}</td>
          <td>{{ order.deliverBy ? formatLedgerDate(order.deliverBy) : '—' }}</td>
          <td class="lf-numeric">{{ order.toDeliver }}</td><td class="lf-numeric">{{ order.toInvoice }}</td>
          <td class="lf-numeric">{{ money(order.totalMinor) }}</td>
        </tr></tbody>
      </table></div>
      <NcEmptyContent v-else :name="t('librefinance', 'No orders here')" :description="t('librefinance', 'Create an order, or turn an accepted quote into one.')" />
      <div v-if="next" class="lf-table-footer"><NcButton variant="secondary" @click="load(true)">{{ t('librefinance', 'More results') }}</NcButton></div>
    </section>

    <NcDialog v-if="form" size="large" content-classes="lf-finance-dialog-content" :open="true"
      :name="form.id ? t('librefinance', 'Edit order') : t('librefinance', 'New order')" @update:open="!$event && (form = null)">
      <form class="lf-dialog-form" data-testid="order-form" @submit.prevent="save">
        <NcNoteCard v-if="formProblem" type="error" role="alert">{{ formProblem }}</NcNoteCard>
        <div class="lf-form-grid">
          <LfContactSelect id="lf-order-contact" v-model="form.contactId" :label="t('librefinance', 'Customer')" />
          <NcTextField v-if="!form.id" v-model="form.number" :label="t('librefinance', 'Number (empty takes the next one)')" maxlength="80" />
          <LfDateField id="lf-order-date" v-model="form.orderedOn" :label="t('librefinance', 'Date')" />
          <LfDateField id="lf-order-deliver" v-model="form.deliverBy" :label="t('librefinance', 'Deliver by')" />
          <NcTextField v-model="form.country" :label="t('librefinance', 'Country (ISO 2, required)')" maxlength="2" required />
          <NcTextField v-model="form.region" :label="t('librefinance', 'Region (optional)')" maxlength="32" />
        </div>
        <LfSelect v-if="catalog.length > 1" id="lf-order-item" :model-value="0" :label="t('librefinance', 'Products and services')" :options="catalog"
          @update:model-value="addItem" />
        <InvoiceLinesEditor v-model="form.lines" id-prefix="lf-order" :title="t('librefinance', 'Items')" :tax-options="taxOptions" :component-rules="rules"
          :disabled="busy" :more-taxes="Boolean(taxNext)" :parse-price="parsePrice" :parse-discount="parseDiscount" :format-amount="money"
          @add="addLine" @load-taxes="loadTaxes(true)" />
        <NcTextField v-model="form.note" :label="t('librefinance', 'Note (optional)')" maxlength="500" />
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="form = null">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton variant="primary" type="submit" :disabled="busy">{{ t('librefinance', 'Save order') }}</NcButton>
        </div>
      </form>
    </NcDialog>
    <SalesOrderDetail v-if="chosen" :key="activeId + ':' + chosen.id" :order="chosen" @close="chosen = null" @edit="begin(chosen)" @changed="changed" />
  </div>
</template>
