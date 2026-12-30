<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Purchase orders: decide before spending, then compare what arrived and what was billed with what was ordered.
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import LfContactSelect from '../components/LfContactSelect.vue'
import LfDateField from '../components/LfDateField.vue'
import LfPageHeader from '../components/LfPageHeader.vue'
import LfSearchField from '../components/LfSearchField.vue'
import LfSelect from '../components/LfSelect.vue'
import { businessToday, formatInstant, formatLedgerDate } from '../date.js'
import { formatContextInput, parseContextMoney } from '../money.js'
import { financeRead } from '../services/api.js'
import { billPurchaseOrder, decidePurchaseOrder, purchaseError, purchaseOrder, purchaseOrders, purchaseSettings, receivePurchaseOrder,
  savePurchaseOrder, savePurchaseSettings, undoPurchaseReceipt } from '../services/purchaseOrders.js'
import { eventNames, exceeds, orderActions, progressNames, proposed, purchaseRequestKey, statusNames, wholeQuantity } from '../purchaseOrders.js'

const w = inject('lfWorkspace')
const writable = computed(() => w.writable.value)
const owner = computed(() => w.space.value?.role === 'owner' && writable.value)
const orders = ref([])
const nextBeforeId = ref(null)
const status = ref('')
const detail = ref(null)
const dialog = ref('') // edit | take | decide | undo | settings
const form = ref({})
const found = ref([])
const term = ref('')
const busy = ref(false)
const problem = ref('')
const notice = ref('')
let generation = 0

const statuses = statusNames()
const progress = progressNames()
const events = eventNames()
const statusOptions = [{ value: '', label: t('librefinance', 'All orders') }, ...Object.entries(statuses).map(([value, label]) => ({ value, label }))]
const order = computed(() => detail.value?.order)
const actions = computed(() => (order.value && writable.value ? orderActions(order.value) : []))
const labels = { request: t('librefinance', 'Request approval'), approve: t('librefinance', 'Approve'), reject: t('librefinance', 'Refuse'), close: t('librefinance', 'Close the order'),
  reopen: t('librefinance', 'Reopen the order'), cancel: t('librefinance', 'Cancel the order') }
const noteNeeded = computed(() => ['reject', 'cancel'].includes(form.value.action))
function money(text) {
  try { return parseContextMoney(text, w.space.value, [], { allowZero: true }) } catch { return null }
}
const editLines = computed(() => (form.value.lines ?? []).map(line => ({ ...(line.id ? { id: line.id } : {}), itemId: line.itemId,
  description: line.description.trim(), quantity: wholeQuantity(line.quantity), unitPriceMinor: money(line.price) })))
const editTotal = computed(() => (editLines.value.every(line => line.quantity !== null && line.unitPriceMinor !== null)
  ? editLines.value.reduce((sum, line) => sum + line.quantity * line.unitPriceMinor, 0) : null))
const editable = computed(() => Number(form.value.contactId) > 0 && editLines.value.length > 0 && editTotal.value !== null && editLines.value.every(line => line.description))
// A line left empty is not part of this receipt or bill.
const takeLines = computed(() => (form.value.lines ?? []).filter(line => String(line.quantity).trim() !== '' && String(line.quantity).trim() !== '0')
  .map(line => ({ line: line.line, lineId: line.line.id, quantity: wholeQuantity(line.quantity),
    ...(form.value.kind === 'bill' ? { unitPriceMinor: money(line.price) } : {}) })))
const excess = computed(() => takeLines.value.some(row => row.quantity !== null && exceeds(row.line, form.value.kind, row.quantity, row.unitPriceMinor ?? row.line.unitPriceMinor)))
const takeable = computed(() => takeLines.value.length > 0 && takeLines.value.every(row => row.quantity !== null && row.unitPriceMinor !== null)
  && Boolean(form.value.date) && (!excess.value || (form.value.allowExcess && form.value.note.trim()))
  && (form.value.kind === 'receipt' || (form.value.number.trim().length > 1 && form.value.dueOn && /^[A-Za-z]{2}$/.test(form.value.country.trim()))))

async function run(work) {
  if (busy.value) return null
  const token = ++generation
  const spaceId = Number(w.activeId.value)
  busy.value = true
  problem.value = ''
  try {
    const result = await work(spaceId)
    return token === generation ? result : null
  } catch (error) {
    if (token === generation) problem.value = purchaseError(error)
    return null
  } finally {
    if (token === generation) busy.value = false
  }
}
async function load(append = false) {
  const page = await run(spaceId => purchaseOrders(spaceId, { beforeId: append ? nextBeforeId.value : 0, status: status.value }))
  if (!page) return
  orders.value = append ? [...orders.value, ...page.orders] : page.orders
  nextBeforeId.value = page.nextBeforeId
}
function reset() {
  generation++
  busy.value = false
  dialog.value = notice.value = ''
  detail.value = null
}
watch(() => Number(w.activeId.value), () => { reset(); orders.value = []; load() }, { immediate: true })
watch(status, () => load())
onBeforeUnmount(() => { generation++ })

async function show(id) {
  notice.value = ''
  const result = await run(spaceId => purchaseOrder(spaceId, id))
  if (result) detail.value = result
}
async function back() {
  reset()
  await load()
}
function open(name, values) {
  problem.value = ''
  form.value = values
  dialog.value = name
}
async function save(work, done) {
  const result = await run(work)
  if (!result) return
  dialog.value = ''
  detail.value = result
  notice.value = done
}
const priceText = minor => (minor === null || minor === undefined ? '' : formatContextInput(minor, w.space.value))
const blank = () => ({ id: null, itemId: null, description: '', quantity: '1', price: '' })
function edit() {
  found.value = []
  const current = detail.value
  open('edit', current ? { id: current.order.id, version: current.order.version, contactId: current.order.contactId, expectedOn: current.order.expectedOn ?? '', note: current.order.note ?? '',
    lines: current.lines.map(line => ({ id: line.id, itemId: line.itemId, description: line.description, quantity: String(line.quantity), price: priceText(line.unitPriceMinor) })) }
    : { id: 0, contactId: 0, expectedOn: '', note: '', lines: [blank()] })
}
const saveOrder = () => save(spaceId => savePurchaseOrder(spaceId, form.value.id, { contactId: Number(form.value.contactId), expectedOn: form.value.expectedOn || null,
  note: form.value.note.trim() || null, lines: editLines.value, ...(form.value.id ? { expectedVersion: form.value.version } : {}) }),
t('librefinance', 'Order saved. It still needs an approval.'))
async function find(text) {
  term.value = text
  if (!text) { found.value = []; return }
  try {
    const page = await financeRead('librefinance', Number(w.activeId.value), '/items?' + new URLSearchParams({ search: text }))
    if (term.value === text) found.value = page.items.slice(0, 8)
  } catch (error) { problem.value = purchaseError(error) }
}
function addItem(item) {
  const line = { ...blank(), itemId: item.id, description: item.name, price: priceText(item.purchase_price_minor) }
  const lines = form.value.lines
  const last = lines.at(-1)
  form.value.lines = last && !last.description.trim() && !last.price ? [...lines.slice(0, -1), line] : [...lines, line]
  found.value = []
  term.value = ''
}
function start(action) {
  if (action === 'edit') edit()
  else if (action === 'receive' || action === 'bill') {
    const kind = action === 'bill' ? 'bill' : 'receipt'
    open('take', { kind, date: businessToday(), dueOn: businessToday(), number: '', country: 'BR', note: '', allowExcess: false, requestKey: purchaseRequestKey(),
      lines: detail.value.lines.map(line => ({ line, quantity: String(proposed(line, kind)), price: priceText(line.unitPriceMinor) })) })
  } else if (action === 'request' || action === 'reopen') decide(action, null)
  else open('decide', { action, note: '' })
}
const decide = (action, note) => save(spaceId => decidePurchaseOrder(spaceId, order.value.id, { expectedVersion: order.value.version, action, note }), t('librefinance', 'Order updated.'))
function take() {
  const { kind, date, dueOn, number, country, note, allowExcess, requestKey } = form.value
  const data = { lines: takeLines.value.map(({ line, ...row }) => row), note: note.trim() || null, allowExcess: excess.value && allowExcess, requestKey }
  return save(spaceId => (kind === 'receipt' ? receivePurchaseOrder(spaceId, order.value.id, { ...data, receivedOn: date })
    : billPurchaseOrder(spaceId, order.value.id, { ...data, number: number.trim(), issueOn: date, dueOn, country: country.trim().toUpperCase() })),
  kind === 'receipt' ? t('librefinance', 'Receipt recorded. No accounting entry was created.') : t('librefinance', 'Draft bill created. Review and issue it in Invoices.'))
}
const undo = () => save(spaceId => undoPurchaseReceipt(spaceId, order.value.id, form.value.receiptId, form.value.note.trim()), t('librefinance', 'Receipt undone. Both stay in the order.'))
async function settings() {
  const rules = await run(purchaseSettings)
  if (rules) open('settings', { otherApprover: rules.otherApprover, operator: priceText(rules.operatorLimitMinor), manager: priceText(rules.managerLimitMinor) })
}
const limits = computed(() => ({ operator: form.value.operator ? money(form.value.operator) : 0, manager: form.value.manager ? money(form.value.manager) : undefined }))
async function saveRules() {
  const result = await run(spaceId => savePurchaseSettings(spaceId, { otherApprover: form.value.otherApprover, operatorLimitMinor: limits.value.operator,
    managerLimitMinor: limits.value.manager ?? null }))
  if (!result) return
  dialog.value = ''
  notice.value = t('librefinance', 'Approval rules saved.')
}
const lineName = id => detail.value.lines.find(line => line.id === id)?.description ?? ''
const billStatus = { draft: t('librefinance', 'Draft bill'), cancelled: t('librefinance', 'Cancelled bill'), removed: t('librefinance', 'Removed draft') }
const title = computed(() => ({ edit: form.value.id ? t('librefinance', 'Change the order') : t('librefinance', 'New purchase order'), settings: t('librefinance', 'Who may approve'),
  undo: t('librefinance', 'Undo the receipt'), decide: labels[form.value.action],
  take: form.value.kind === 'bill' ? t('librefinance', 'Create the draft bill') : t('librefinance', 'Record what arrived') }[dialog.value] ?? ''))
</script>

<template>
  <div class="lf-view" data-testid="purchase-orders">
    <LfPageHeader :title="order ? t('librefinance', 'Purchase order #{number}', { number: order.number }) : t('librefinance', 'Purchase orders')" :eyebrow="t('librefinance', 'FINANCE')"
      :description="t('librefinance', 'Decide before spending, then check what arrived and what was billed. An order creates no accounting entry and no payable.')">
      <template #actions>
        <NcButton v-if="order" variant="tertiary" :disabled="busy" @click="back">{{ t('librefinance', 'Back to the orders') }}</NcButton>
        <template v-else>
          <NcButton v-if="owner" variant="tertiary" :disabled="busy" data-testid="purchase-settings" @click="settings">{{ t('librefinance', 'Who may approve') }}</NcButton>
          <NcButton v-if="writable" variant="primary" :disabled="busy" data-testid="purchase-new" @click="edit">{{ t('librefinance', 'New purchase order') }}</NcButton>
        </template>
      </template>
    </LfPageHeader>
    <NcNoteCard v-if="notice" type="success" role="status">{{ notice }}</NcNoteCard>
    <NcNoteCard v-if="problem && !dialog" type="error" role="alert">{{ problem }}</NcNoteCard>

    <section v-if="!order" class="lf-surface">
      <div class="lf-section-heading"><LfSelect id="lf-purchase-status" v-model="status" class="lf-purchase-status" :label="t('librefinance', 'Status')" :options="statusOptions" /></div>
      <div v-if="orders.length" class="lf-table-scroll">
        <table class="lf-data-table" :aria-busy="busy">
          <thead><tr><th>#</th><th>{{ t('librefinance', 'Supplier') }}</th><th>{{ t('librefinance', 'Status') }}</th><th class="lf-col-detail">{{ t('librefinance', 'Received') }}</th>
            <th class="lf-col-detail">{{ t('librefinance', 'Billed') }}</th><th class="lf-numeric">{{ t('librefinance', 'Total') }}</th><th>{{ t('librefinance', 'Actions') }}</th></tr></thead>
          <tbody><tr v-for="row in orders" :key="row.id" :data-order="row.number">
            <td>{{ row.number }}</td><td><strong>{{ row.contactName }}</strong><small v-if="row.expectedOn" class="lf-purchase-line">{{ t('librefinance', 'Expected on {date}', { date: formatLedgerDate(row.expectedOn) }) }}</small></td>
            <td>{{ statuses[row.status] }}</td><td class="lf-col-detail">{{ progress[row.received] }}</td><td class="lf-col-detail">{{ progress[row.billed] }}</td>
            <td class="lf-numeric">{{ w.money(row.totalMinor) }}</td>
            <td><NcButton size="small" variant="secondary" :disabled="busy" :aria-label="t('librefinance', 'Open order {number}', { number: row.number })" @click="show(row.id)">{{ t('librefinance', 'Open') }}</NcButton></td>
          </tr></tbody>
        </table>
      </div>
      <NcLoadingIcon v-else-if="busy" :size="28" />
      <NcEmptyContent v-else-if="!problem" :name="t('librefinance', 'No purchase order')" :description="t('librefinance', 'Write what you want to buy and ask for an approval.')" />
      <NcButton v-if="nextBeforeId" variant="secondary" :disabled="busy" @click="load(true)">{{ t('librefinance', 'Older orders') }}</NcButton>
    </section>

    <template v-else>
      <section class="lf-surface" data-testid="purchase-order">
        <div class="lf-section-heading"><h2>{{ order.contactName }} · {{ statuses[order.status] }}</h2><strong>{{ w.money(order.totalMinor) }}</strong></div>
        <p v-if="order.expectedOn">{{ t('librefinance', 'Expected on {date}', { date: formatLedgerDate(order.expectedOn) }) }}</p>
        <p v-if="order.note">{{ order.note }}</p>
        <div class="lf-table-scroll"><table class="lf-data-table" data-testid="purchase-lines">
          <thead><tr><th>{{ t('librefinance', 'Item') }}</th><th class="lf-numeric">{{ t('librefinance', 'Ordered') }}</th><th class="lf-numeric">{{ t('librefinance', 'Received') }}</th>
            <th class="lf-numeric">{{ t('librefinance', 'Billed') }}</th><th class="lf-numeric">{{ t('librefinance', 'Unit price') }}</th></tr></thead>
          <tbody><tr v-for="line in detail.lines" :key="line.id"><td>{{ line.description }}</td><td class="lf-numeric">{{ line.quantity }}</td>
            <td class="lf-numeric">{{ line.received }} <span v-if="line.received > line.quantity" class="lf-state lf-state-warning">{{ t('librefinance', 'More than ordered') }}</span></td>
            <td class="lf-numeric">{{ line.billed }} <span v-if="line.billed > line.received" class="lf-state lf-state-warning">{{ t('librefinance', 'More than received') }}</span></td>
            <td class="lf-numeric">{{ w.money(line.unitPriceMinor) }}</td></tr></tbody>
        </table></div>
        <div v-if="actions.length" class="lf-purchase-actions">
          <NcButton v-if="actions.includes('receive')" variant="primary" :disabled="busy" @click="start('receive')">{{ t('librefinance', 'Record what arrived') }}</NcButton>
          <NcButton v-if="actions.includes('bill')" variant="secondary" :disabled="busy" @click="start('bill')">{{ t('librefinance', 'Create the draft bill') }}</NcButton>
          <template v-for="action in ['request', 'approve', 'reject', 'close', 'reopen']" :key="action">
            <NcButton v-if="actions.includes(action)" :variant="['request', 'approve'].includes(action) ? 'primary' : 'secondary'" :disabled="busy" @click="start(action)">{{ labels[action] }}</NcButton></template>
          <NcButton v-if="actions.includes('edit')" variant="tertiary" :disabled="busy" @click="start('edit')">{{ t('librefinance', 'Change the order') }}</NcButton>
          <NcButton v-if="actions.includes('cancel')" variant="tertiary" :disabled="busy" @click="start('cancel')">{{ labels.cancel }}</NcButton>
        </div>
      </section>
      <section v-if="detail.receipts.length" class="lf-surface">
        <h2>{{ t('librefinance', 'Receipts') }}</h2>
        <ul class="lf-purchase-list"><li v-for="row in detail.receipts" :key="row.id"><span>{{ formatLedgerDate(row.date) }} ·
          <template v-for="(line, index) in row.lines" :key="line.lineId">{{ index ? ', ' : '' }}{{ line.quantity }} × {{ lineName(line.lineId) }}</template>
          <small class="lf-purchase-line">{{ row.createdBy }}<template v-if="row.note"> · {{ row.note }}</template><template v-if="row.undone"> · {{ t('librefinance', 'Undone') }}</template></small></span>
          <NcButton v-if="writable && order.status === 'approved' && !row.undone && !row.undoesId" size="small" variant="tertiary" :disabled="busy"
            @click="open('undo', { receiptId: row.id, note: '' })">{{ t('librefinance', 'Undo') }}</NcButton></li></ul>
      </section>
      <section v-if="detail.bills.length" class="lf-surface" data-testid="purchase-bills">
        <h2>{{ t('librefinance', 'Bills') }}</h2>
        <ul class="lf-purchase-list"><li v-for="row in detail.bills" :key="row.id"><span>{{ row.number ?? t('librefinance', 'Bill') }} · {{ billStatus[row.status] ?? t('librefinance', 'Issued bill') }} · {{ w.money(row.billedMinor) }}
          <small v-if="row.billedMinor !== row.orderedMinor && row.invoiceId" class="lf-purchase-line lf-purchase-warning">{{ t('librefinance', 'It was made with {amount} and changed later.', { amount: w.money(row.orderedMinor) }, { escape: false, sanitize: false }) }}</small>
          <small v-if="row.excess" class="lf-purchase-line lf-purchase-warning">{{ t('librefinance', 'Beyond the order: {note}', { note: row.note }, { escape: false, sanitize: false }) }}</small></span></li></ul>
      </section>
      <section class="lf-surface"><details data-testid="purchase-history"><summary>{{ t('librefinance', 'History of the order') }}</summary>
        <ul class="lf-purchase-list"><li v-for="row in detail.history" :key="row.id"><span><strong>{{ events[row.action] }}</strong> · {{ formatInstant(row.at) }} · {{ row.by }}
          <small v-if="row.note" class="lf-purchase-line">{{ row.note }}</small>
          <small v-if="row.content" class="lf-purchase-line">{{ row.content.contactName }} · {{ w.money(row.content.totalMinor) }} ·
            <template v-for="(line, index) in row.content.lines" :key="index">{{ index ? ', ' : '' }}{{ line.quantity }} × {{ line.description }}</template></small></span></li></ul></details></section>
    </template>

    <NcDialog v-if="dialog" :key="dialog" :size="['edit', 'take'].includes(dialog) ? 'large' : 'normal'" content-classes="lf-finance-dialog-content" :open="true" :no-close="busy" :name="title" @update:open="!$event && (dialog = '')">
      <div class="lf-dialog-form" data-testid="purchase-dialog">
        <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
        <form v-if="dialog === 'edit'" class="lf-dialog-form" @submit.prevent="saveOrder">
          <NcNoteCard v-if="order && ['approved', 'pending'].includes(order.status)" type="warning">{{ t('librefinance', 'After this change the order needs a new approval.') }}</NcNoteCard>
          <LfContactSelect id="lf-purchase-contact" v-model="form.contactId" :label="t('librefinance', 'Supplier')" :disabled="busy" />
          <LfDateField id="lf-purchase-expected" v-model="form.expectedOn" :label="t('librefinance', 'Expected on (optional)')" :disabled="busy" />
          <LfSearchField :model-value="term" :label="t('librefinance', 'Add a product or service of the catalog')" @search="find($event.trim())" />
          <ul v-if="found.length" class="lf-purchase-list"><li v-for="item in found" :key="item.id"><span>{{ item.name }} <small class="lf-code">{{ item.sku }}</small></span>
            <NcButton size="small" variant="secondary" :aria-label="t('librefinance', 'Add {name}', { name: item.name }, { escape: false, sanitize: false })" @click="addItem(item)">{{ t('librefinance', 'Add') }}</NcButton></li></ul>
          <fieldset v-for="(line, index) in form.lines" :key="index" class="lf-purchase-edit">
            <legend>{{ t('librefinance', 'Line {number}', { number: index + 1 }) }}</legend>
            <NcTextField :id="'lf-purchase-description-' + index" v-model="line.description" maxlength="255" :label="t('librefinance', 'Description')" :disabled="busy" />
            <NcTextField :id="'lf-purchase-quantity-' + index" v-model="line.quantity" inputmode="numeric" :label="t('librefinance', 'Quantity')" :disabled="busy" :error="wholeQuantity(line.quantity) === null" />
            <NcTextField :id="'lf-purchase-price-' + index" v-model="line.price" inputmode="decimal" :label="t('librefinance', 'Unit price')" :disabled="busy" :error="Boolean(line.price) && money(line.price) === null" />
            <NcButton v-if="form.lines.length > 1" variant="tertiary" :disabled="busy" :aria-label="t('librefinance', 'Remove line {number}', { number: index + 1 })" @click="form.lines.splice(index, 1)">{{ t('librefinance', 'Remove') }}</NcButton>
          </fieldset>
          <NcButton variant="secondary" type="button" :disabled="busy" @click="form.lines.push(blank())">{{ t('librefinance', 'Add a line') }}</NcButton>
          <NcTextField id="lf-purchase-note" v-model="form.note" maxlength="1000" :label="t('librefinance', 'Note (optional)')" :disabled="busy" />
          <p><strong>{{ t('librefinance', 'Total') }}: {{ editTotal === null ? '—' : w.money(editTotal) }}</strong></p>
          <div class="lf-form-actions"><NcButton variant="primary" type="submit" :disabled="busy || !editable">{{ t('librefinance', 'Save') }}</NcButton></div>
        </form>

        <form v-else-if="dialog === 'take'" class="lf-dialog-form" @submit.prevent="take">
          <template v-if="form.kind === 'bill'">
            <NcTextField id="lf-purchase-number" v-model="form.number" maxlength="80" required :label="t('librefinance', 'Number of the bill')" :disabled="busy" />
            <NcTextField id="lf-purchase-country" v-model="form.country" maxlength="2" required :label="t('librefinance', 'Country (ISO 2, required)')" :disabled="busy" />
          </template>
          <LfDateField id="lf-purchase-date" v-model="form.date" :label="form.kind === 'bill' ? t('librefinance', 'Issue date') : t('librefinance', 'Date')" :disabled="busy" />
          <LfDateField v-if="form.kind === 'bill'" id="lf-purchase-due" v-model="form.dueOn" :label="t('librefinance', 'Due date')" :disabled="busy" />
          <fieldset v-for="(row, index) in form.lines" :key="row.line.id" class="lf-purchase-edit">
            <legend>{{ row.line.description }} · {{ t('librefinance', 'ordered {ordered}, received {received}, billed {billed}', { ordered: row.line.quantity, received: row.line.received, billed: row.line.billed }) }}</legend>
            <NcTextField :id="'lf-purchase-take-' + index" v-model="row.quantity" inputmode="numeric" :label="t('librefinance', 'Quantity')" :disabled="busy" />
            <NcTextField v-if="form.kind === 'bill'" :id="'lf-purchase-take-price-' + index" v-model="row.price" inputmode="decimal" :label="t('librefinance', 'Unit price')" :disabled="busy" />
          </fieldset>
          <NcCheckboxRadioSwitch v-if="excess" v-model="form.allowExcess" type="checkbox" :disabled="busy">{{ t('librefinance', 'This goes beyond the order and I accept it') }}</NcCheckboxRadioSwitch>
          <NcTextField id="lf-purchase-take-note" v-model="form.note" maxlength="500" :label="excess ? t('librefinance', 'Note (required)') : t('librefinance', 'Note (optional)')" :disabled="busy" />
          <p class="lf-muted">{{ form.kind === 'bill' ? t('librefinance', 'The bill is a draft: it becomes a payable only when someone issues it.') : t('librefinance', 'A receipt changes only this order.') }}</p>
          <div class="lf-form-actions"><NcButton variant="primary" type="submit" :disabled="busy || !takeable">{{ form.kind === 'bill' ? t('librefinance', 'Create the draft bill') : t('librefinance', 'Record') }}</NcButton></div>
        </form>

        <form v-else-if="dialog === 'settings'" class="lf-dialog-form" @submit.prevent="saveRules">
          <NcCheckboxRadioSwitch v-model="form.otherApprover" type="switch" :disabled="busy">{{ t('librefinance', 'Who requested or changed an order may not approve it') }}</NcCheckboxRadioSwitch>
          <NcTextField id="lf-purchase-operator" v-model="form.operator" inputmode="decimal" :label="t('librefinance', 'An operator approves up to (zero for none)')" :disabled="busy" :error="limits.operator === null" />
          <NcTextField id="lf-purchase-manager" v-model="form.manager" inputmode="decimal" :label="t('librefinance', 'A manager approves up to (empty for no limit)')" :disabled="busy" :error="limits.manager === null" />
          <p class="lf-muted">{{ t('librefinance', 'An owner has no limit.') }}</p>
          <div class="lf-form-actions"><NcButton variant="primary" type="submit" :disabled="busy || limits.operator === null || limits.manager === null">{{ t('librefinance', 'Save') }}</NcButton></div>
        </form>

        <form v-else class="lf-dialog-form" @submit.prevent="dialog === 'undo' ? undo() : decide(form.action, form.note.trim() || null)">
          <p v-if="dialog === 'undo'">{{ t('librefinance', 'An opposite receipt is recorded and both stay in the order.') }}</p>
          <p v-else><strong>{{ order.contactName }}</strong> · {{ w.money(order.totalMinor) }}</p>
          <NcTextField id="lf-purchase-reason" v-model="form.note" maxlength="500" :label="dialog === 'undo' || noteNeeded ? t('librefinance', 'Note (required)') : t('librefinance', 'Note (optional)')" :disabled="busy" />
          <div class="lf-form-actions"><NcButton variant="primary" type="submit" :disabled="busy || ((dialog === 'undo' || noteNeeded) && !form.note.trim())">{{ title }}</NcButton></div>
        </form>
      </div>
    </NcDialog>
  </div>
</template>

<style scoped>
.lf-purchase-status { max-width: 280px; }
.lf-purchase-actions { display: flex; flex-wrap: wrap; gap: 8px; margin-block-start: 16px; }
.lf-purchase-list { display: grid; gap: 8px; margin: 8px 0; padding: 0; list-style: none; }
.lf-purchase-list li {
  display: flex; align-items: center; justify-content: space-between; gap: 12px; overflow-wrap: anywhere;
  padding: 9px 12px; border: 1px solid var(--color-border); border-radius: var(--border-radius-large);
}
.lf-purchase-line { display: block; color: var(--color-text-maxcontrast); }
.lf-purchase-warning { color: var(--color-element-warning, var(--color-warning-text)); }
.lf-purchase-edit { display: grid; grid-template-columns: minmax(180px, 3fr) repeat(auto-fit, minmax(110px, 1fr)); gap: 8px; align-items: end; border: 0; margin: 0; padding: 0; }
</style>
