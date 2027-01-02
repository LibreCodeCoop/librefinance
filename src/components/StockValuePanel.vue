<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// What the stock is worth, beside the ledger, and the margin of what was sold.
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue'
import { t, n } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import LfDateField from './LfDateField.vue'
import LfSelect from './LfSelect.vue'
import { accrualAccountOptions } from '../accruals.js'
import { businessToday } from '../date.js'
import { formatContextInput, parseContextMoney } from '../money.js'
import { saveStockValueSettings, setStockValue, stockError, stockValue, stockValueSettings } from '../services/stock.js'
import { formatQuantity } from '../stock.js'

const emit = defineEmits(['changed'])
const w = inject('lfWorkspace')
const manager = computed(() => Boolean(w.manager.value) && w.writable.value)
const settings = ref(null)
const report = ref(null)
const from = ref(businessToday().slice(0, 8) + '01')
const to = ref(businessToday())
const accounts = ref({})
const product = ref(null) // whose value is being set
const form = ref({ value: '', date: '', note: '' })
const busy = ref(false)
const problem = ref('')
let generation = 0

const on = computed(() => Boolean(settings.value?.inventoryAccountId))
const options = classes => classes.flatMap(name => accrualAccountOptions(w.accounts.value, name, '')).filter(option => option.value)
const fields = computed(() => [
  { key: 'inventoryAccountId', classes: ['asset'], label: t('librefinance', 'Stock (asset)') },
  { key: 'purchasesAccountId', classes: ['expense', 'liability'], label: t('librefinance', 'Purchases: where the bills of these goods are recorded') },
  { key: 'costAccountId', classes: ['expense'], label: t('librefinance', 'Cost of goods sold (expense)') },
  { key: 'adjustmentsAccountId', classes: ['expense'], label: t('librefinance', 'Losses, own use, counts and rounding (expense)') },
  { key: 'openingAccountId', classes: ['equity'], label: t('librefinance', 'Stock that already existed (equity)') },
].map(field => ({ ...field, options: options(field.classes) })))
const chosen = computed(() => fields.value.map(field => Number(accounts.value[field.key]) || 0))
const complete = computed(() => chosen.value.every(Boolean) && new Set(chosen.value).size === chosen.value.length)
const minor = computed(() => {
  try { return parseContextMoney(form.value.value, w.space.value, [], { allowZero: true }) } catch { return null }
})
const quantity = row => formatQuantity(row.quantity) + (row.unit ? ' ' + row.unit : '')

async function run(work) {
  const token = ++generation
  const spaceId = Number(w.activeId.value)
  busy.value = true
  problem.value = ''
  try {
    const result = await work(spaceId)
    return token === generation && spaceId === Number(w.activeId.value) ? result : null
  } catch (error) {
    if (token === generation) problem.value = stockError(error)
    return null
  } finally {
    if (token === generation) busy.value = false
  }
}
async function load() {
  const result = await run(async spaceId => {
    const saved = await stockValueSettings(spaceId)
    return { saved, report: saved.inventoryAccountId ? await stockValue(spaceId, from.value, to.value) : null }
  })
  if (!result) return
  settings.value = result.saved
  report.value = result.report
}
watch(() => Number(w.activeId.value), () => {
  settings.value = report.value = product.value = null
  accounts.value = {}
  load()
}, { immediate: true })
watch([from, to], () => { if (on.value && from.value && to.value && from.value <= to.value) load() })
onBeforeUnmount(() => { generation++ })

async function save() {
  const result = await run(spaceId => saveStockValueSettings(spaceId, Object.fromEntries(fields.value.map((field, index) => [field.key, chosen.value[index]]))))
  if (!result) return
  emit('changed')
  await load()
}
function edit(row) {
  problem.value = ''
  form.value = { value: row.valueMinor === null ? '' : formatContextInput(row.valueMinor, w.space.value), date: businessToday(), note: '' }
  product.value = row
}
async function saveValue() {
  const row = product.value
  const result = await run(spaceId => setStockValue(spaceId, row.itemId,
    { valueMinor: minor.value, currentMinor: row.valueMinor ?? 0, date: form.value.date, note: form.value.note.trim() }))
  if (!result) return
  product.value = null
  await load()
}
</script>

<template>
  <section class="lf-surface" data-testid="stock-value">
    <div class="lf-section-heading"><h2>{{ t('librefinance', 'Stock value') }}</h2><NcLoadingIcon v-if="busy" :size="20" /></div>
    <NcNoteCard v-if="problem && !product" type="error" role="alert">{{ problem }}</NcNoteCard>
    <template v-if="settings && !on">
      <p>{{ t('librefinance', 'The stock value is off. When it is on, every stock movement also posts its cost to the ledger, by the moving weighted average.') }}</p>
      <form v-if="manager" class="lf-dialog-form lf-stock-value-form" @submit.prevent="save">
        <NcNoteCard type="warning">{{ t('librefinance', 'Choose the accounts with your accountant. They cannot be changed after the first entry.') }}</NcNoteCard>
        <LfSelect v-for="field in fields" :id="'lf-stock-' + field.key" :key="field.key" v-model="accounts[field.key]" :label="field.label" :options="field.options" :disabled="busy" />
        <div class="lf-form-actions"><NcButton variant="primary" type="submit" :disabled="busy || !complete">{{ t('librefinance', 'Turn on the stock value') }}</NcButton></div>
      </form>
    </template>
    <template v-if="report">
      <dl class="lf-stock-totals">
        <div><dt>{{ t('librefinance', 'Stock value') }}</dt><dd data-testid="stock-value-total">{{ w.money(report.totalMinor) }}</dd></div>
        <div><dt>{{ t('librefinance', 'Balance of the stock account') }}</dt><dd>{{ w.money(report.ledgerMinor) }}</dd></div>
      </dl>
      <NcNoteCard v-if="report.differenceMinor" type="warning">{{ t('librefinance', 'The account differs by {amount}: something else was posted to it.', { amount: w.money(report.differenceMinor) }, { escape: false, sanitize: false }) }}</NcNoteCard>
      <NcNoteCard v-if="report.withoutValue" type="info">
        {{ n('librefinance', '%n product already had stock and needs a value before its next movement.', '%n products already had stock and need a value before their next movement.', report.withoutValue) }}</NcNoteCard>
      <div v-if="report.products.length" class="lf-table-scroll">
        <table class="lf-data-table">
          <thead><tr><th>{{ t('librefinance', 'Name') }}</th><th class="lf-numeric">{{ t('librefinance', 'In stock') }}</th>
            <th class="lf-numeric">{{ t('librefinance', 'Value') }}</th><th v-if="manager">{{ t('librefinance', 'Actions') }}</th></tr></thead>
          <tbody><tr v-for="row in report.products" :key="row.itemId" :data-value-sku="row.sku">
            <td><strong>{{ row.name }}</strong> <small class="lf-code">{{ row.sku }}</small></td><td class="lf-numeric">{{ quantity(row) }}</td>
            <td class="lf-numeric">{{ row.valueMinor === null ? t('librefinance', 'No value yet') : w.money(row.valueMinor) }}</td>
            <td v-if="manager"><NcButton size="small" variant="tertiary" :disabled="busy" :aria-label="t('librefinance', 'Set the value of {name}', { name: row.name }, { escape: false, sanitize: false })"
              @click="edit(row)">{{ t('librefinance', 'Set value') }}</NcButton></td>
          </tr></tbody>
        </table>
      </div>
      <h3>{{ t('librefinance', 'Margin of what was sold') }}</h3>
      <div class="lf-stock-period"><LfDateField id="lf-stock-from" v-model="from" :label="t('librefinance', 'From')" /><LfDateField id="lf-stock-to" v-model="to" :label="t('librefinance', 'To')" /></div>
      <div v-if="report.margins.length" class="lf-table-scroll">
        <table class="lf-data-table" data-testid="stock-margins">
          <thead><tr><th>{{ t('librefinance', 'Name') }}</th><th class="lf-numeric">{{ t('librefinance', 'Sold') }}</th><th class="lf-numeric">{{ t('librefinance', 'Sales') }}</th>
            <th class="lf-numeric">{{ t('librefinance', 'Cost') }}</th><th class="lf-numeric">{{ t('librefinance', 'Margin') }}</th></tr></thead>
          <tbody><tr v-for="row in report.margins" :key="row.itemId"><td>{{ row.name }}</td><td class="lf-numeric">{{ quantity(row) }}</td>
            <td class="lf-numeric">{{ w.money(row.saleMinor) }}</td><td class="lf-numeric">{{ w.money(row.costMinor) }}</td>
            <td class="lf-numeric"><strong v-if="row.marginMinor !== null">{{ w.money(row.marginMinor) }}</strong>
              <small v-else>{{ n('librefinance', 'Unknown: %n movement without the sale amount', 'Unknown: %n movements without the sale amount', row.unpriced) }}</small></td></tr></tbody>
        </table>
      </div>
      <p v-else class="lf-muted">{{ t('librefinance', 'Nothing was sold in this period.') }}</p>
    </template>

    <NcDialog v-if="product" size="normal" content-classes="lf-finance-dialog-content" :open="true" :no-close="busy" :name="t('librefinance', 'Value of the stock')" @update:open="!$event && (product = null)">
      <form class="lf-dialog-form" @submit.prevent="saveValue">
        <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
        <p><strong>{{ product.name }}</strong> · {{ quantity(product) }}</p>
        <NcTextField id="lf-stock-value" v-model="form.value" inputmode="decimal" required :disabled="busy" :error="Boolean(form.value) && minor === null" :label="t('librefinance', 'Total value of these units')" />
        <LfDateField id="lf-stock-value-date" v-model="form.date" :label="t('librefinance', 'Date')" :disabled="busy" />
        <NcTextField id="lf-stock-value-note" v-model="form.note" maxlength="500" required :disabled="busy" :label="t('librefinance', 'Where this value comes from')" />
        <p class="lf-muted">{{ t('librefinance', 'The difference is posted to the ledger as a new entry.') }}</p>
        <div class="lf-form-actions"><NcButton variant="primary" type="submit" :disabled="busy || minor === null || !form.date || !form.note.trim()">{{ t('librefinance', 'Save') }}</NcButton></div>
      </form>
    </NcDialog>
  </section>
</template>

<style scoped>
.lf-stock-value-form { max-width: 560px; }
.lf-stock-totals, .lf-stock-period { display: flex; flex-wrap: wrap; gap: 12px 32px; margin-block: 12px; }
.lf-stock-totals dd { margin: 0; font-size: 1.4em; font-weight: bold; }
</style>
