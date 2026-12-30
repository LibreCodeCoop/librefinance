<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, onBeforeUnmount, onMounted, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import LfContactSelect from './LfContactSelect.vue'
import LfDateField from './LfDateField.vue'
import LfSelect from './LfSelect.vue'
import { formatLedgerDate } from '../date.js'
import { parseContextMoney } from '../money.js'
import { bpsToPercent, emptyRule, percentToBps, rulePayload } from '../priceLists.js'
import { priceListError, readPriceLists, saveDiscountLimits, savePriceList } from '../priceListsApi.js'

const emit = defineEmits(['close'])
const { activeId, manager, space, items, contacts, otherContacts, amountInput } = inject('lfWorkspace')
const lists = ref([])
const limits = ref({ operator: '', manager: '' })
const form = ref(null)
const problem = ref('')
const notice = ref('')
const busy = ref(false)
let alive = true
onBeforeUnmount(() => { alive = false })
const owner = computed(() => space.value?.role === 'owner')
const raw = { escape: false, sanitize: false }
const modes = [{ value: 'percent', label: t('librefinance', 'Percentage off (%)') }, { value: 'fixed', label: t('librefinance', 'Amount off') },
  { value: 'price', label: t('librefinance', 'Fixed price') }]
const scopes = [{ value: 'everyone', label: t('librefinance', 'All customers') }, { value: 'customers', label: t('librefinance', 'Chosen customers') }]
const itemOptions = computed(() => {
  const known = items.value.filter(item => item.active).map(item => ({ value: item.id, label: item.name }))
  for (const rule of form.value?.rules || []) if (rule.itemId && !known.some(item => item.value === rule.itemId)) known.push({ value: rule.itemId, label: rule.itemName || '#' + rule.itemId })
  return [{ value: 0, label: t('librefinance', 'Select…') }, ...known]
})
const parsePrice = price => parseContextMoney(price, space.value, [], { allowZero: true })

function show(data) {
  lists.value = data.lists
  limits.value = { operator: '', manager: '', ...Object.fromEntries(data.limits.map(limit => [limit.role, bpsToPercent(limit.maxBps)])) }
}
async function run(task) {
  if (busy.value) return
  busy.value = true
  problem.value = ''
  notice.value = ''
  try { await task() } catch (cause) { if (alive) problem.value = priceListError(cause) } finally { busy.value = false }
}
onMounted(() => run(async () => { const data = await readPriceLists(Number(activeId.value)); if (alive) show(data) }))

function begin(list = null) {
  problem.value = ''
  notice.value = ''
  form.value = list ? { ...list, validFrom: list.validFrom || '', validThrough: list.validThrough || '', customers: [...list.customers],
    rules: list.rules.map(rule => ({ ...rule, minQuantity: String(rule.minQuantity), value: rule.mode === 'percent' ? bpsToPercent(rule.value) : amountInput(rule.value) })) }
    : { id: 0, name: '', scope: 'everyone', active: true, validFrom: '', validThrough: '', customers: [], rules: [emptyRule()] }
}
function addCustomer(id) {
  const contact = [...contacts.value, ...otherContacts.value].find(entry => Number(entry.id) === Number(id))
  if (contact && !form.value.customers.some(entry => entry.id === Number(id))) form.value.customers.push({ id: Number(id), name: contact.name })
}
const save = () => {
  const f = form.value
  const rules = f.rules.map(rule => rulePayload(rule, parsePrice))
  if (rules.includes(null)) { problem.value = t('librefinance', 'Review the prices: each item needs a quantity and a value, once per quantity.'); return }
  return run(async () => {
    const data = await savePriceList(Number(activeId.value), f, { name: f.name.trim(), scope: f.scope, active: f.active, validFrom: f.validFrom || null,
      validThrough: f.validThrough || null, rules, customerIds: f.scope === 'customers' ? f.customers.map(customer => customer.id) : [] })
    if (alive) { show(data); form.value = null }
  })
}
const saveLimits = () => {
  const values = ['operator', 'manager'].map(role => ({ role, maxBps: limits.value[role].trim() === '' ? null : percentToBps(limits.value[role]) }))
  if (values.some(({ role, maxBps }) => maxBps === null && limits.value[role].trim() !== '')) { problem.value = t('librefinance', 'Enter a percentage from 0 to 100.'); return }
  return run(async () => {
    const data = await saveDiscountLimits(Number(activeId.value), values)
    if (alive) { show(data); notice.value = t('librefinance', 'Limits saved.') }
  })
}
const period = list => list.validFrom && list.validThrough ? formatLedgerDate(list.validFrom) + ' – ' + formatLedgerDate(list.validThrough)
  : list.validFrom ? t('librefinance', 'from {date}', { date: formatLedgerDate(list.validFrom) }, raw)
    : list.validThrough ? t('librefinance', 'until {date}', { date: formatLedgerDate(list.validThrough) }, raw) : t('librefinance', 'always')
</script>

<template>
  <NcDialog size="large" content-classes="lf-finance-dialog-content" :open="true" :name="t('librefinance', 'Price lists')" @update:open="!$event && emit('close')">
    <div class="lf-dialog-form" data-testid="price-lists">
      <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
      <NcNoteCard v-if="notice" type="success" role="status">{{ notice }}</NcNoteCard>
      <form v-if="form" class="lf-dialog-form" data-testid="price-list-form" @submit.prevent="save">
        <div class="lf-form-grid">
          <NcTextField v-model="form.name" :label="t('librefinance', 'Name')" maxlength="120" required />
          <LfSelect id="lf-price-scope" v-model="form.scope" :label="t('librefinance', 'Customers')" :options="scopes" />
          <LfDateField id="lf-price-from" v-model="form.validFrom" :label="t('librefinance', 'Valid from')" />
          <LfDateField id="lf-price-through" v-model="form.validThrough" :label="t('librefinance', 'Valid until')" />
        </div>
        <template v-if="form.scope === 'customers'">
          <LfContactSelect id="lf-price-customer" :model-value="0" :label="t('librefinance', 'Add a customer')" @update:model-value="addCustomer" />
          <ul class="lf-detail-list"><li v-for="(customer, index) in form.customers" :key="customer.id"><span>{{ customer.name }}</span>
            <NcButton variant="tertiary" @click="form.customers.splice(index, 1)">{{ t('librefinance', 'Remove') }}</NcButton></li></ul>
        </template>
        <h3>{{ t('librefinance', 'Prices') }}</h3>
        <div v-for="(rule, index) in form.rules" :key="index" class="lf-form-grid" role="group" :aria-label="t('librefinance', 'Price {index}', { index: index + 1 }, raw)">
          <LfSelect :id="'lf-price-item-' + index" v-model="rule.itemId" :label="t('librefinance', 'Product or service')" :options="itemOptions" />
          <NcTextField v-model="rule.minQuantity" :label="t('librefinance', 'From quantity')" inputmode="numeric" />
          <LfSelect :id="'lf-price-mode-' + index" v-model="rule.mode" :label="t('librefinance', 'Kind of price')" :options="modes" />
          <NcTextField v-model="rule.value" :label="t('librefinance', 'Price or discount')" inputmode="decimal" />
          <NcButton v-if="form.rules.length > 1" variant="tertiary" @click="form.rules.splice(index, 1)">{{ t('librefinance', 'Remove') }}</NcButton>
        </div>
        <NcButton variant="secondary" @click="form.rules.push(emptyRule())">{{ t('librefinance', 'Add price') }}</NcButton>
        <NcCheckboxRadioSwitch v-model="form.active">{{ t('librefinance', 'Active') }}</NcCheckboxRadioSwitch>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="form = null">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton variant="primary" type="submit" :disabled="busy">{{ t('librefinance', 'Save price list') }}</NcButton>
        </div>
      </form>
      <template v-else>
        <p class="lf-muted">{{ t('librefinance', 'A list for chosen customers wins over a list for all. Between two lists of the same kind, the lowest price applies. Saved documents keep their prices.') }}</p>
        <ul class="lf-detail-list"><li v-for="list in lists" :key="list.id">
          <span><strong>{{ list.name }}</strong> · {{ list.scope === 'everyone' ? t('librefinance', 'All customers') : list.customers.map(customer => customer.name).join(', ') }} · {{ period(list) }}
            <template v-if="!list.active"> · {{ t('librefinance', 'Inactive') }}</template></span>
          <NcButton v-if="manager" variant="tertiary" @click="begin(list)">{{ t('librefinance', 'Edit') }}</NcButton></li></ul>
        <div v-if="manager" class="lf-form-actions"><NcButton variant="primary" @click="begin()">{{ t('librefinance', 'New price list') }}</NcButton></div>
        <form v-if="owner" class="lf-dialog-form" data-testid="discount-limits" @submit.prevent="saveLimits">
          <h3>{{ t('librefinance', 'Largest discount by role') }}</h3>
          <p class="lf-muted">{{ t('librefinance', 'Counted from the price the lists set. Leave empty for no limit. The owner has none.') }}</p>
          <div class="lf-form-grid">
            <NcTextField v-model="limits.operator" :label="t('librefinance', 'Operator (%)')" inputmode="decimal" />
            <NcTextField v-model="limits.manager" :label="t('librefinance', 'Manager (%)')" inputmode="decimal" />
          </div>
          <div class="lf-form-actions"><NcButton variant="secondary" type="submit" :disabled="busy">{{ t('librefinance', 'Save limits') }}</NcButton></div>
        </form>
      </template>
    </div>
  </NcDialog>
</template>
