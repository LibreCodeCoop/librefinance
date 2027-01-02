<!-- SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
// Quantities of the products. The server keeps the balance as the sum of the movements and checks every rule.
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import LfDateField from '../components/LfDateField.vue'
import LfPageHeader from '../components/LfPageHeader.vue'
import LfSearchField from '../components/LfSearchField.vue'
import LfSelect from '../components/LfSelect.vue'
import StockCountsPanel from '../components/StockCountsPanel.vue'
import StockValuePanel from '../components/StockValuePanel.vue'
import { businessToday, formatLedgerDate } from '../date.js'
import { parseContextMoney } from '../money.js'
import { financeRead } from '../services/api.js'
import { correctStock, recordStock, saveStockSettings, stockError, stockList, stockMovements, trackStock } from '../services/stock.js'
import { formatQuantity, kindNames, movementKinds, parseQuantity, reasonNames, stockRequestKey } from '../stock.js'

const w = inject('lfWorkspace')
const manager = computed(() => Boolean(w.manager.value) && w.writable.value)
const writable = computed(() => w.writable.value)
const panel = ref('products') // products | counts | value
const valued = ref(false)
const products = ref([])
const nextAfterId = ref(null)
const allowNegative = ref(false)
const search = ref('')
const onlyBelow = ref(false)
const loading = ref(false)
const problem = ref('')
const notice = ref('')
const dialog = ref('') // track | choose | move | history | correct | settings
const product = ref(null)
const busy = ref(false)
const formProblem = ref('')
const found = ref([])
const finding = ref(false)
const term = ref('')
const history = ref({ movements: [], nextBeforeId: null })
const form = ref({})
const names = kindNames()
const reasons = reasonNames()
const kinds = movementKinds()
let generation = 0
let requestKey = ''

const unit = row => (row.unit ? ' ' + row.unit : '')
const quantity = (value, row) => formatQuantity(value) + unit(row)
const kindOptions = computed(() => Object.entries(kinds).filter(([key, kind]) => (!kind.manager || manager.value)
  && (key !== 'opening' || form.value.canOpen)).map(([value, kind]) => ({ value, label: kind.label })))
const reasonOptions = computed(() => (kinds[form.value.kind]?.reasons ?? []).map(value => ({ value, label: reasons[value] })))
const amount = computed(() => (product.value ? parseQuantity(form.value.quantity ?? '', product.value.decimals) : null))
const movable = computed(() => priced.value && amount.value !== null && (Number(amount.value) !== 0 || form.value.kind === 'opening')
  && Boolean(form.value.date) && form.value.date <= businessToday() && Boolean(form.value.reason)
  && (form.value.reason !== 'other' || Boolean(form.value.note.trim())))
// With the stock value on: what comes in needs its cost, and a sale can say how much it was.
const needsCost = computed(() => valued.value && ['in', 'opening'].includes(form.value.kind) && form.value.reason !== 'customer_return')
const takesSale = computed(() => valued.value && ['sale', 'customer_return'].includes(form.value.reason))
function money(text) {
  if (!String(text ?? '').trim()) return null
  try { return parseContextMoney(text, w.space.value, [], { allowZero: true }) } catch { return undefined }
}
const cost = computed(() => (needsCost.value ? money(form.value.cost) : null))
const extraCost = computed(() => (needsCost.value ? money(form.value.extraCost) : null))
const sale = computed(() => (takesSale.value ? money(form.value.sale) : null))
const priced = computed(() => (!needsCost.value || Number.isInteger(cost.value)) && extraCost.value !== undefined && sale.value !== undefined)
const minimumText = computed(() => (String(form.value.minimum ?? '').trim() === '' ? null
  : parseQuantity(form.value.minimum, Number(form.value.decimals)) ?? undefined))

async function load(append = false) {
  const token = ++generation
  loading.value = true
  problem.value = ''
  try {
    const page = await stockList(Number(w.activeId.value), { search: search.value, belowMinimum: onlyBelow.value,
      afterId: append ? nextAfterId.value : 0 })
    if (token !== generation) return
    products.value = append ? [...products.value, ...page.products] : page.products
    nextAfterId.value = page.nextAfterId
    allowNegative.value = page.allowNegative
    valued.value = page.valued
  } catch (error) {
    if (token === generation) problem.value = stockError(error)
  } finally {
    if (token === generation) loading.value = false
  }
}
watch(() => Number(w.activeId.value), () => {
  dialog.value = ''
  products.value = []
  search.value = notice.value = ''
  onlyBelow.value = false
  load()
}, { immediate: true })
watch([search, onlyBelow], () => load())
onBeforeUnmount(() => { ++generation })

function open(name, row = null) {
  product.value = row
  formProblem.value = ''
  busy.value = false
  requestKey = stockRequestKey()
  dialog.value = name
}
// One request at a time; a failed one keeps the form, and the same key makes a retry safe.
async function submit(work, done) {
  if (busy.value) return
  const spaceId = Number(w.activeId.value)
  busy.value = true
  formProblem.value = ''
  try {
    await work(spaceId)
    if (spaceId !== Number(w.activeId.value)) return
    notice.value = done
    dialog.value = ''
    await load()
  } catch (error) {
    if (spaceId === Number(w.activeId.value)) formProblem.value = stockError(error)
  } finally {
    busy.value = false
  }
}
async function find(text) {
  term.value = text
  finding.value = true
  try {
    const page = await financeRead('librefinance', Number(w.activeId.value), '/items?' + new URLSearchParams({ search: text }))
    if (term.value === text) found.value = page.items.filter(item => item.kind === 'product')
  } catch (error) {
    formProblem.value = stockError(error)
  } finally {
    finding.value = false
  }
}
function choose() {
  open('choose')
  find('')
}
function setup(row) {
  open('track', { decimals: 0, tracked: true, unit: row.unit_label || row.unit_code || null, ...row, itemId: row.itemId ?? row.id })
  form.value = { decimals: product.value.decimals, minimum: row.minimum ? formatQuantity(row.minimum) : '', tracked: product.value.tracked }
}
const track = () => submit(spaceId => trackStock(spaceId, product.value.itemId,
  { tracked: form.value.tracked, decimals: Number(form.value.decimals), minimum: minimumText.value }),
form.value.tracked ? t('librefinance', 'Product saved.') : t('librefinance', 'This product no longer tracks stock. Its history was kept.'))
async function move(row, kind) {
  open('move', row)
  form.value = { kind, quantity: '', date: businessToday(), reason: kinds[kind].reasons[0], note: '', cost: '', extraCost: '', sale: '', canOpen: false }
  // The opening quantity is only offered before the first movement.
  try {
    const page = await stockMovements(Number(w.activeId.value), row.itemId)
    if (dialog.value === 'move' && product.value === row && !page.movements.length && manager.value) {
      form.value = { ...form.value, canOpen: true, ...(kind === 'in' ? { kind: 'opening', reason: 'opening' } : {}) }
    }
  } catch { /* the server still checks */ }
}
function setKind(kind) {
  form.value = { ...form.value, kind, reason: kinds[kind].reasons[0] }
}
const record = () => submit(spaceId => recordStock(spaceId, product.value.itemId, { kind: kinds[form.value.kind].kind,
  quantity: (amount.value === '0' ? '' : kinds[form.value.kind].sign) + amount.value, date: form.value.date,
  reason: form.value.reason, note: form.value.note.trim() || null,
  ...(needsCost.value ? { costMinor: cost.value + (extraCost.value ?? 0) } : {}), ...(sale.value === null ? {} : { saleMinor: sale.value }), requestKey }),
valued.value ? t('librefinance', 'Movement recorded, with its cost in the ledger.') : t('librefinance', 'Movement recorded. No accounting entry was created.'))
async function showHistory(row, append = false) {
  if (!append) {
    open('history', row)
    history.value = { movements: [], nextBeforeId: null }
  }
  busy.value = true
  try {
    const page = await stockMovements(Number(w.activeId.value), row.itemId, append ? history.value.nextBeforeId : 0)
    if (product.value?.itemId !== row.itemId) return
    history.value = { movements: [...history.value.movements, ...page.movements], nextBeforeId: page.nextBeforeId }
  } catch (error) {
    formProblem.value = stockError(error)
  } finally {
    busy.value = false
  }
}
const correctable = row => writable.value && !row.correctsId && !row.correctedById && product.value.tracked
  && (manager.value || ['in', 'out'].includes(row.kind))
function startCorrection(row) {
  open('correct', product.value)
  form.value = { movement: row, date: businessToday(), note: '' }
}
const correct = () => submit(spaceId => correctStock(spaceId, form.value.movement.id,
  { date: form.value.date, note: form.value.note.trim(), requestKey }), t('librefinance', 'Movement corrected with a new one. Both stay in the history.'))
const saveSettings = value => submit(spaceId => saveStockSettings(spaceId, value), t('librefinance', 'Stock settings saved.'))
const title = computed(() => ({
  choose: t('librefinance', 'Track a product'), track: product.value?.name, move: t('librefinance', 'Record stock'),
  history: t('librefinance', 'Stock history'), correct: t('librefinance', 'Correct a movement'), settings: t('librefinance', 'Stock settings'),
}[dialog.value] ?? ''))
</script>
<template>
  <div class="lf-view" data-testid="stock-view">
    <LfPageHeader :title="t('librefinance', 'Stock')" :eyebrow="t('librefinance', 'RECORDS')"
      :description="t('librefinance', 'How many units of each product you have and why.')">
      <template #actions>
        <NcButton v-if="panel !== 'products'" variant="secondary" data-testid="stock-products-open" @click="panel = 'products'">{{ t('librefinance', 'Products in stock') }}</NcButton>
        <NcButton v-if="panel !== 'counts'" variant="secondary" data-testid="stock-counts-open" @click="panel = 'counts'">{{ t('librefinance', 'Stock counts') }}</NcButton>
        <NcButton v-if="panel !== 'value'" variant="secondary" data-testid="stock-value-open" @click="panel = 'value'">{{ t('librefinance', 'Stock value') }}</NcButton>
        <NcButton v-if="manager" variant="tertiary" data-testid="stock-settings" @click="open('settings')">{{ t('librefinance', 'Stock settings') }}</NcButton>
        <NcButton v-if="manager" variant="primary" data-testid="stock-choose" @click="choose">{{ t('librefinance', 'Track a product') }}</NcButton>
      </template>
    </LfPageHeader>
    <NcNoteCard v-if="notice" type="success" role="status">{{ notice }}</NcNoteCard>
    <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
    <StockCountsPanel v-if="panel === 'counts'" @changed="load()" />
    <StockValuePanel v-else-if="panel === 'value'" @changed="load()" />
    <section v-else class="lf-surface">
      <div class="lf-section-heading">
        <h2>{{ t('librefinance', 'Products in stock') }}</h2>
        <NcCheckboxRadioSwitch v-model="onlyBelow" type="switch">{{ t('librefinance', 'Only below the minimum') }}</NcCheckboxRadioSwitch>
        <LfSearchField :model-value="search" :searching="loading" class="lf-search-field" :label="t('librefinance', 'Search by name, code or barcode')"
          :placeholder="t('librefinance', 'Name, code or barcode')" @search="search = $event.trim()" />
      </div>
      <div v-if="products.length" class="lf-table-scroll">
        <table class="lf-data-table" :aria-busy="loading" data-testid="stock-table">
          <thead><tr>
            <th class="lf-col-detail">{{ t('librefinance', 'Code') }}</th><th>{{ t('librefinance', 'Name') }}</th>
            <th class="lf-numeric">{{ t('librefinance', 'In stock') }}</th><th class="lf-numeric lf-col-secondary">{{ t('librefinance', 'Minimum') }}</th>
            <th>{{ t('librefinance', 'Actions') }}</th>
          </tr></thead>
          <tbody><tr v-for="row in products" :key="row.itemId" :data-stock-sku="row.sku">
            <td class="lf-code lf-col-detail">{{ row.sku }}</td>
            <td><strong>{{ row.name }}</strong><small v-if="!row.active"> · {{ t('librefinance', 'Inactive') }}</small></td>
            <td class="lf-numeric"><strong>{{ quantity(row.balance, row) }}</strong>
              <span v-if="row.balance.startsWith('-')" class="lf-state lf-state-warning">{{ t('librefinance', 'Negative') }}</span>
              <span v-else-if="row.belowMinimum" class="lf-state lf-state-warning">{{ t('librefinance', 'Below the minimum') }}</span></td>
            <td class="lf-numeric lf-col-secondary">{{ row.minimum === null ? '—' : quantity(row.minimum, row) }}</td>
            <td><div class="lf-stock-actions">
              <NcButton v-if="writable" size="small" variant="secondary" :aria-label="t('librefinance', 'Stock in: {name}', { name: row.name }, { escape: false, sanitize: false })"
                @click="move(row, 'in')">{{ t('librefinance', 'In') }}</NcButton>
              <NcButton v-if="writable" size="small" variant="secondary" :aria-label="t('librefinance', 'Stock out: {name}', { name: row.name }, { escape: false, sanitize: false })"
                @click="move(row, 'out')">{{ t('librefinance', 'Out') }}</NcButton>
              <NcButton size="small" variant="tertiary" :aria-label="t('librefinance', 'History of {name}', { name: row.name }, { escape: false, sanitize: false })"
                @click="showHistory(row)">{{ t('librefinance', 'History') }}</NcButton>
              <NcButton v-if="manager" size="small" variant="tertiary" :aria-label="t('librefinance', 'Stock settings of {name}', { name: row.name }, { escape: false, sanitize: false })"
                @click="setup(row)">{{ t('librefinance', 'Edit') }}</NcButton>
            </div></td>
          </tr></tbody>
        </table>
      </div>
      <NcLoadingIcon v-else-if="loading" :size="28" />
      <NcEmptyContent v-else-if="!problem" :name="search || onlyBelow ? t('librefinance', 'No product found') : t('librefinance', 'No product tracks stock yet')"
        :description="search || onlyBelow ? '' : t('librefinance', 'Choose the products of your catalog you want to count. Services never have stock.')" />
      <div v-if="nextAfterId" class="lf-table-footer">
        <NcButton variant="secondary" :disabled="loading" @click="load(true)">{{ t('librefinance', 'More products') }}</NcButton>
      </div>
    </section>

    <NcDialog v-if="dialog" :key="dialog" size="normal" content-classes="lf-finance-dialog-content" :open="true" :name="title" :no-close="busy"
      @update:open="!$event && (dialog = '')">
      <div class="lf-dialog-form" data-testid="stock-dialog">
        <NcNoteCard v-if="formProblem" type="error" role="alert">{{ formProblem }}</NcNoteCard>

        <template v-if="dialog === 'choose'">
          <LfSearchField :model-value="term" :searching="finding" :label="t('librefinance', 'Search by name or barcode')" @search="find($event.trim())" />
          <ul class="lf-stock-list">
            <li v-for="item in found" :key="item.id"><span><strong>{{ item.name }}</strong> <small class="lf-code">{{ item.sku }}</small></span>
              <NcButton v-if="products.some(row => row.itemId === item.id)" variant="tertiary" disabled>{{ t('librefinance', 'Already tracked') }}</NcButton>
              <NcButton v-else variant="secondary" :aria-label="t('librefinance', 'Track {name}', { name: item.name }, { escape: false, sanitize: false })"
                @click="setup(item)">{{ t('librefinance', 'Choose') }}</NcButton></li>
          </ul>
          <p v-if="!found.length && !finding" class="lf-muted">{{ t('librefinance', 'No product found. Add it in Products and services first.') }}</p>
        </template>

        <form v-else-if="dialog === 'track'" class="lf-dialog-form" @submit.prevent="track">
          <LfSelect id="lf-stock-decimals" v-model="form.decimals" :label="t('librefinance', 'Decimal places of the quantity')" :disabled="busy"
            :options="[0, 1, 2, 3].map(value => ({ value, label: value ? String(value) : t('librefinance', '0 (whole units)') }))" />
          <NcTextField id="lf-stock-minimum" v-model="form.minimum" inputmode="decimal" :error="minimumText === undefined" :disabled="busy"
            :label="t('librefinance', 'Minimum quantity (optional)')" />
          <NcCheckboxRadioSwitch v-if="products.some(row => row.itemId === product.itemId)" v-model="form.tracked" type="switch" :disabled="busy">
            {{ t('librefinance', 'Track the stock of this product') }}</NcCheckboxRadioSwitch>
          <div class="lf-form-actions">
            <NcButton variant="tertiary" type="button" :disabled="busy" @click="dialog = ''">{{ t('librefinance', 'Cancel') }}</NcButton>
            <NcButton variant="primary" type="submit" :disabled="busy || minimumText === undefined">{{ t('librefinance', 'Save') }}</NcButton>
          </div>
        </form>

        <form v-else-if="dialog === 'move'" class="lf-dialog-form" @submit.prevent="record">
          <p><strong>{{ product.name }}</strong> · {{ t('librefinance', 'In stock: {quantity}', { quantity: quantity(product.balance, product) }, { escape: false, sanitize: false }) }}</p>
          <LfSelect id="lf-stock-kind" :model-value="form.kind" :label="t('librefinance', 'What happened')" :options="kindOptions" :disabled="busy" @update:model-value="setKind" />
          <NcTextField id="lf-stock-quantity" v-model="form.quantity" inputmode="decimal" required :disabled="busy" :error="Boolean(form.quantity) && amount === null"
            :label="t('librefinance', 'Quantity')" />
          <LfDateField id="lf-stock-date" v-model="form.date" :label="t('librefinance', 'Date')" :disabled="busy" />
          <LfSelect v-if="form.kind !== 'opening'" id="lf-stock-reason" v-model="form.reason" :label="t('librefinance', 'Reason')" :options="reasonOptions" :disabled="busy" />
          <template v-if="needsCost">
            <NcTextField id="lf-stock-cost" v-model="form.cost" inputmode="decimal" required :disabled="busy" :error="cost === undefined" :label="t('librefinance', 'Total cost of these units')" />
            <NcTextField id="lf-stock-extra-cost" v-model="form.extraCost" inputmode="decimal" :disabled="busy" :error="extraCost === undefined"
              :label="t('librefinance', 'Freight and other costs of this purchase (optional)')" />
          </template>
          <NcTextField v-if="takesSale" id="lf-stock-sale" v-model="form.sale" inputmode="decimal" :disabled="busy" :error="sale === undefined"
            :label="t('librefinance', 'Amount of the sale, without taxes (optional, for the margin)')" />
          <NcTextField id="lf-stock-note" v-model="form.note" maxlength="500" :disabled="busy"
            :label="form.reason === 'other' ? t('librefinance', 'Note (required)') : t('librefinance', 'Note (optional)')" />
          <p class="lf-muted">{{ valued ? t('librefinance', 'The cost of these units is posted to the ledger. No bill, invoice or payment is created.')
            : t('librefinance', 'This changes only the quantity. It creates no accounting entry, bill or payment.') }}</p>
          <div class="lf-form-actions">
            <NcButton variant="tertiary" type="button" :disabled="busy" @click="dialog = ''">{{ t('librefinance', 'Cancel') }}</NcButton>
            <NcButton variant="primary" type="submit" :disabled="busy || !movable">{{ t('librefinance', 'Record') }}</NcButton>
          </div>
        </form>

        <template v-else-if="dialog === 'history'">
          <p><strong>{{ product.name }}</strong> · {{ t('librefinance', 'In stock: {quantity}', { quantity: quantity(product.balance, product) }, { escape: false, sanitize: false }) }}</p>
          <ul class="lf-stock-list" data-testid="stock-history">
            <li v-for="row in history.movements" :key="row.id" :data-movement="row.id">
              <span>{{ formatLedgerDate(row.date) }} · <strong>{{ row.quantity.startsWith('-') ? '' : '+' }}{{ quantity(row.quantity, product) }}</strong>
                · {{ names[row.kind] }}<template v-if="reasons[row.reason] !== names[row.kind]"> · {{ reasons[row.reason] }}</template>
                <small v-if="row.note" class="lf-stock-line">{{ row.note }}</small>
                <small class="lf-stock-line">{{ t('librefinance', 'By {user}', { user: row.createdBy }, { escape: false, sanitize: false }) }}
                  <template v-if="row.correctedById"> · {{ t('librefinance', 'Corrected') }}</template></small></span>
              <NcButton v-if="correctable(row)" size="small" variant="tertiary" @click="startCorrection(row)">{{ t('librefinance', 'Correct') }}</NcButton>
            </li>
          </ul>
          <p v-if="!busy && !history.movements.length" class="lf-muted">{{ t('librefinance', 'No movement yet.') }}</p>
          <NcButton v-if="history.nextBeforeId" variant="secondary" :disabled="busy" @click="showHistory(product, true)">{{ t('librefinance', 'Older movements') }}</NcButton>
        </template>

        <form v-else-if="dialog === 'correct'" class="lf-dialog-form" @submit.prevent="correct">
          <p>{{ t('librefinance', 'A new movement of {quantity} is recorded and linked to the wrong one, which stays as it is. Then record the right one.',
            { quantity: quantity(form.movement.quantity.startsWith('-') ? form.movement.quantity.slice(1) : '-' + form.movement.quantity, product) }, { escape: false, sanitize: false }) }}</p>
          <LfDateField id="lf-stock-date" v-model="form.date" :label="t('librefinance', 'Date')" :disabled="busy" />
          <NcTextField id="lf-stock-note" v-model="form.note" maxlength="500" required :disabled="busy" :label="t('librefinance', 'What was wrong')" />
          <div class="lf-form-actions">
            <NcButton variant="tertiary" type="button" :disabled="busy" @click="dialog = ''">{{ t('librefinance', 'Cancel') }}</NcButton>
            <NcButton variant="primary" type="submit" :disabled="busy || !form.note.trim() || !form.date">{{ t('librefinance', 'Correct') }}</NcButton>
          </div>
        </form>

        <template v-else-if="dialog === 'settings'">
          <NcCheckboxRadioSwitch :model-value="allowNegative" type="switch" :disabled="busy || valued" @update:model-value="saveSettings">
            {{ t('librefinance', 'Allow negative balances') }}</NcCheckboxRadioSwitch>
          <p class="lf-muted">{{ t('librefinance', 'When off, stock out beyond the balance is refused. When on, it is recorded and the balance is marked as negative.') }}</p>
        </template>
      </div>
    </NcDialog>
  </div>
</template>

<style scoped>
.lf-stock-actions { display: flex; flex-wrap: wrap; gap: 4px; }
.lf-stock-list { display: grid; gap: 8px; margin: 0; padding: 0; list-style: none; }
.lf-stock-list li {
  display: flex; align-items: center; justify-content: space-between; gap: 12px; overflow-wrap: anywhere;
  padding: 9px 12px; border: 1px solid var(--color-border); border-radius: var(--border-radius-large);
}
.lf-stock-line { display: block; color: var(--color-text-maxcontrast); }
</style>
