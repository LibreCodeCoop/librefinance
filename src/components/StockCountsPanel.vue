<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Stock counts. Every entry is saved when typed, so an interrupted count continues where it stopped.
import { computed, inject, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { t, n } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { formatInstant } from '../date.js'
import { changeStockCount, createStockCount, enterStockCount, stockCount, stockCounts, stockError, stockList } from '../services/stock.js'
import { formatQuantity, parseQuantity } from '../stock.js'

const emit = defineEmits(['changed'])
const w = inject('lfWorkspace')
const manager = computed(() => Boolean(w.manager.value) && w.writable.value)
const writable = computed(() => w.writable.value)
const counts = ref([])
const nextBeforeId = ref(null)
const detail = ref(null)
const starting = ref(false)
const approving = ref(false)
const form = ref({ name: '', whole: false, blind: false, twice: false })
const approval = ref({ reason: '', acceptMissing: false })
const code = ref('')
const amount = ref('')
const chosen = ref(null)
const choices = ref([])
const busy = ref(false)
const problem = ref('')
let generation = 0

const statusNames = { open: t('librefinance', 'Counting'), review: t('librefinance', 'To approve'), approved: t('librefinance', 'Approved'), cancelled: t('librefinance', 'Cancelled') }
const count = computed(() => detail.value?.count)
const open = computed(() => count.value?.status === 'open')
const parsed = computed(() => (chosen.value ? parseQuantity(amount.value, chosen.value.decimals) : null))
const differences = computed(() => (detail.value?.lines ?? []).filter(line => line.difference && line.difference !== '0'))
const quantity = (value, row) => (value === null ? '—' : formatQuantity(value) + (row.unit ? ' ' + row.unit : ''))
const signed = value => (value === null || value === '0' || value.startsWith('-') ? value : '+' + value)

async function run(work) {
  if (busy.value) return null
  const token = ++generation
  busy.value = true
  problem.value = ''
  try {
    const result = await work(Number(w.activeId.value))
    return token === generation ? result : null
  } catch (error) {
    if (token === generation) problem.value = stockError(error)
    return null
  } finally {
    if (token === generation) busy.value = false
  }
}
async function load(append = false) {
  const page = await run(spaceId => stockCounts(spaceId, append ? nextBeforeId.value : 0))
  if (!page) return
  counts.value = append ? [...counts.value, ...page.counts] : page.counts
  nextBeforeId.value = page.nextBeforeId
}
watch(() => Number(w.activeId.value), () => {
  generation++
  busy.value = false
  detail.value = null
  counts.value = []
  load()
}, { immediate: true })
onBeforeUnmount(() => { generation++ })

async function show(id) {
  const result = await run(spaceId => stockCount(spaceId, id))
  if (result) detail.value = result
}
async function start() {
  const result = await run(spaceId => createStockCount(spaceId, { ...form.value, name: form.value.name.trim() }))
  if (!result) return
  starting.value = false
  detail.value = result
}
function clearEntry() {
  code.value = amount.value = ''
  chosen.value = null
  choices.value = []
  nextTick(() => document.getElementById('lf-count-code')?.focus())
}
function choose(row) {
  chosen.value = row
  choices.value = []
  amount.value = ''
  nextTick(() => document.getElementById('lf-count-quantity')?.focus())
}
// A barcode reader types the code and Enter: an exact code or barcode is chosen at once.
async function find() {
  const text = code.value.trim()
  if (!text) return
  const page = await run(spaceId => stockList(spaceId, { search: text }))
  if (!page) return
  const exact = page.products.filter(row => row.barcode === text || row.sku === text.toUpperCase())
  if (exact.length === 1 || page.products.length === 1) choose(exact[0] ?? page.products[0])
  else {
    choices.value = page.products
    if (!page.products.length) problem.value = t('librefinance', 'No product that tracks stock was found.')
  }
}
async function enter() {
  if (parsed.value === null) return
  const result = await run(spaceId => enterStockCount(spaceId, count.value.id, chosen.value.itemId, parsed.value))
  if (!result) return
  detail.value = result
  clearEntry()
}
async function takeBack(line) {
  const result = await run(spaceId => enterStockCount(spaceId, count.value.id, line.itemId, null))
  if (result) detail.value = result
}
async function change(action, data) {
  const result = await run(spaceId => changeStockCount(spaceId, count.value.id, action, data))
  if (!result) return
  detail.value = result
  approving.value = false
  if (action === 'approve') emit('changed')
}
function back() {
  detail.value = null
  problem.value = ''
  load()
}
</script>

<template>
  <section class="lf-surface" data-testid="stock-counts">
    <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
    <template v-if="!detail">
      <div class="lf-section-heading">
        <h2>{{ t('librefinance', 'Stock counts') }}</h2>
        <NcButton v-if="writable" variant="primary" data-testid="stock-count-new"
          @click="form = { name: '', whole: false, blind: false, twice: false }; starting = true">{{ t('librefinance', 'Start a count') }}</NcButton>
      </div>
      <ul v-if="counts.length" class="lf-count-list">
        <li v-for="row in counts" :key="row.id"><span><strong>{{ row.name }}</strong> · {{ statusNames[row.status] }}
          <small class="lf-count-line">{{ formatInstant(row.createdAt) }} · {{ row.createdBy }}</small></span>
          <NcButton variant="secondary" :disabled="busy" :aria-label="t('librefinance', 'Open the count {name}', { name: row.name }, { escape: false, sanitize: false })"
            @click="show(row.id)">{{ row.status === 'open' && writable ? t('librefinance', 'Continue') : t('librefinance', 'Open') }}</NcButton></li>
      </ul>
      <NcLoadingIcon v-else-if="busy" :size="28" />
      <NcEmptyContent v-else :name="t('librefinance', 'No count yet')" :description="t('librefinance', 'Count what is on the shelf and approve the differences. Stock only changes after the approval.')" />
      <NcButton v-if="nextBeforeId" variant="secondary" :disabled="busy" @click="load(true)">{{ t('librefinance', 'Older counts') }}</NcButton>
    </template>

    <template v-else>
      <div class="lf-section-heading">
        <h2>{{ count.name }} · {{ statusNames[count.status] }}</h2>
        <NcButton variant="tertiary" :disabled="busy" @click="back">{{ t('librefinance', 'Back to the counts') }}</NcButton>
      </div>
      <NcNoteCard v-if="open && count.round === 2" type="info">{{ t('librefinance', 'Second count: count again only the products marked below.') }}</NcNoteCard>
      <p v-if="open && count.blind" class="lf-muted">{{ t('librefinance', 'Blind count: the recorded balance appears after the counting ends.') }}</p>
      <p v-if="count.reason"><strong>{{ t('librefinance', 'Reason') }}:</strong> {{ count.reason }} · {{ count.closedBy }}</p>

      <div v-if="open && writable" class="lf-count-entry">
        <form v-if="!chosen" @submit.prevent="find">
          <NcTextField id="lf-count-code" v-model="code" :label="t('librefinance', 'Barcode, code or name')" :disabled="busy" autocomplete="off" />
          <NcButton variant="secondary" type="submit" :disabled="busy || !code.trim()">{{ t('librefinance', 'Find') }}</NcButton>
        </form>
        <form v-else @submit.prevent="enter">
          <strong>{{ chosen.name }}</strong>
          <NcTextField id="lf-count-quantity" v-model="amount" inputmode="decimal" :label="t('librefinance', 'Quantity counted')" :disabled="busy"
            :error="Boolean(amount) && parsed === null" autocomplete="off" />
          <NcButton variant="primary" type="submit" :disabled="busy || parsed === null">{{ t('librefinance', 'Save') }}</NcButton>
          <NcButton variant="tertiary" type="button" :disabled="busy" @click="clearEntry">{{ t('librefinance', 'Cancel') }}</NcButton>
        </form>
        <ul v-if="choices.length" class="lf-count-list">
          <li v-for="row in choices" :key="row.itemId"><span>{{ row.name }} <small class="lf-code">{{ row.sku }}</small></span>
            <NcButton variant="secondary" @click="choose(row)">{{ t('librefinance', 'Count') }}</NcButton></li>
        </ul>
      </div>

      <div v-if="detail.lines.length" class="lf-table-scroll">
        <table class="lf-data-table" data-testid="stock-count-lines">
          <thead><tr><th>{{ t('librefinance', 'Name') }}</th><th class="lf-numeric">{{ t('librefinance', 'Counted') }}</th>
            <th class="lf-numeric">{{ t('librefinance', 'Recorded') }}</th><th class="lf-numeric">{{ t('librefinance', 'Difference') }}</th><th>{{ t('librefinance', 'Actions') }}</th></tr></thead>
          <tbody><tr v-for="line in detail.lines" :key="line.itemId" :data-count-sku="line.sku">
            <td><strong>{{ line.name }}</strong> <small class="lf-code">{{ line.sku }}</small>
              <small class="lf-count-line">{{ line.countedBy }}<template v-if="line.firstCount !== null"> · {{ t('librefinance', 'First count: {quantity}', { quantity: quantity(line.firstCount, line) }, { escape: false, sanitize: false }) }}</template>
                <template v-if="line.movedSince"> · {{ n('librefinance', '%n movement after the count, already considered', '%n movements after the count, already considered', line.movedSince) }}</template></small></td>
            <td class="lf-numeric">{{ quantity(line.counted, line) }}</td><td class="lf-numeric">{{ quantity(line.expected, line) }}</td>
            <td class="lf-numeric"><strong>{{ quantity(signed(line.difference), line) }}</strong></td>
            <td><span v-if="line.countAgain" class="lf-state lf-state-warning">{{ t('librefinance', 'Count again') }}</span>
              <NcButton v-if="open && writable && (count.round === 1 || line.countAgain || line.firstCount !== null)" size="small" variant="tertiary" :disabled="busy"
                :aria-label="t('librefinance', 'Count {name} again', { name: line.name }, { escape: false, sanitize: false })" @click="choose(line)">{{ t('librefinance', 'Count') }}</NcButton>
              <NcButton v-if="open && writable && count.round === 1" size="small" variant="tertiary" :disabled="busy"
                :aria-label="t('librefinance', 'Remove {name} from the count', { name: line.name }, { escape: false, sanitize: false })" @click="takeBack(line)">{{ t('librefinance', 'Remove') }}</NcButton></td>
          </tr></tbody>
        </table>
      </div>
      <details v-if="detail.missingTotal" :open="count.whole">
        <summary>{{ n('librefinance', '%n product not counted: its balance does not change', '%n products not counted: their balances do not change', detail.missingTotal) }}</summary>
        <ul class="lf-count-list"><li v-for="row in detail.missing" :key="row.itemId"><span>{{ row.name }} <small class="lf-code">{{ row.sku }}</small></span>
          <NcButton v-if="open && writable && count.round === 1" size="small" variant="tertiary" @click="choose(row)">{{ t('librefinance', 'Count') }}</NcButton></li></ul>
        <p v-if="detail.missingTotal > detail.missing.length" class="lf-muted">{{ t('librefinance', 'Showing the first {count}.', { count: detail.missing.length }) }}</p>
      </details>
      <div class="lf-form-actions">
        <NcButton v-if="manager && ['open', 'review'].includes(count.status)" variant="tertiary" :disabled="busy" @click="change('cancel')">{{ t('librefinance', 'Cancel the count') }}</NcButton>
        <NcButton v-if="manager && count.status === 'review'" variant="secondary" :disabled="busy" @click="change('reopen')">{{ t('librefinance', 'Continue counting') }}</NcButton>
        <NcButton v-if="open && writable" variant="primary" :disabled="busy || !detail.lines.length" data-testid="stock-count-finish" @click="change('finish')">{{ t('librefinance', 'Finish counting') }}</NcButton>
        <NcButton v-if="manager && count.status === 'review'" variant="primary" :disabled="busy" data-testid="stock-count-approve"
          @click="approval = { reason: '', acceptMissing: false }; approving = true">{{ t('librefinance', 'Approve') }}</NcButton>
      </div>
    </template>

    <NcDialog v-if="starting" size="normal" content-classes="lf-finance-dialog-content" :open="true" :name="t('librefinance', 'Start a count')" @update:open="!$event && (starting = false)">
      <form class="lf-dialog-form" @submit.prevent="start">
        <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
        <NcTextField id="lf-count-name" v-model="form.name" maxlength="120" :label="t('librefinance', 'Name of the count')" :disabled="busy" />
        <NcCheckboxRadioSwitch v-model="form.whole" type="switch">{{ t('librefinance', 'Count every product') }}</NcCheckboxRadioSwitch>
        <NcCheckboxRadioSwitch v-model="form.blind" type="switch">{{ t('librefinance', 'Hide the recorded balance while counting') }}</NcCheckboxRadioSwitch>
        <NcCheckboxRadioSwitch v-model="form.twice" type="switch">{{ t('librefinance', 'Count a second time what differs') }}</NcCheckboxRadioSwitch>
        <div class="lf-form-actions"><NcButton variant="primary" type="submit" :disabled="busy || !form.name.trim()">{{ t('librefinance', 'Start counting') }}</NcButton></div>
      </form>
    </NcDialog>
    <NcDialog v-if="approving" size="normal" content-classes="lf-finance-dialog-content" :open="true" :name="t('librefinance', 'Approve the count')" @update:open="!$event && (approving = false)">
      <form class="lf-dialog-form" @submit.prevent="change('approve', approval)">
        <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
        <p>{{ n('librefinance', '%n product gets an adjustment.', '%n products get an adjustment.', differences.length) }}</p>
        <p class="lf-muted">{{ t('librefinance', 'If the stock value is on, the cost of the differences is posted to the ledger.') }}</p>
        <NcTextField id="lf-count-reason" v-model="approval.reason" maxlength="300" required :label="t('librefinance', 'Reason of the differences')" :disabled="busy" />
        <NcCheckboxRadioSwitch v-if="count.whole && detail.missingTotal" v-model="approval.acceptMissing" type="checkbox">
          {{ n('librefinance', 'I know that %n product was not counted and keeps its balance', 'I know that %n products were not counted and keep their balances', detail.missingTotal) }}</NcCheckboxRadioSwitch>
        <div class="lf-form-actions"><NcButton variant="primary" type="submit"
          :disabled="busy || !approval.reason.trim() || (count.whole && detail.missingTotal > 0 && !approval.acceptMissing)">{{ t('librefinance', 'Approve') }}</NcButton></div>
      </form>
    </NcDialog>
  </section>
</template>

<style scoped>
.lf-count-list { display: grid; gap: 8px; margin: 8px 0; padding: 0; list-style: none; }
.lf-count-list li {
  display: flex; align-items: center; justify-content: space-between; gap: 12px; overflow-wrap: anywhere;
  padding: 9px 12px; border: 1px solid var(--color-border); border-radius: var(--border-radius-large);
}
.lf-count-line { display: block; color: var(--color-text-maxcontrast); }
.lf-count-entry form { display: flex; flex-wrap: wrap; align-items: end; gap: 8px; max-width: 640px; margin-block: 12px; }
</style>
