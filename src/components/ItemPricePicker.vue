<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Adds a registered product or service to a sale with its price for the customer, and says which rule set it.
import { computed, inject, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import LfSelect from './LfSelect.vue'
import { latestRequest } from '../latestRequest.js'
import { bpsToPercent } from '../priceLists.js'
import { priceListError, readItemPrice } from '../priceListsApi.js'

const props = defineProps({
  idPrefix: { type: String, required: true },
  contactId: { type: Number, default: 0 },
  on: { type: String, default: '' },
  disabled: { type: Boolean, default: false },
})
const emit = defineEmits(['add'])
const { activeId, items, money, amountInput } = inject('lfWorkspace')
const itemId = ref(0)
const quantity = ref('1')
const price = ref(null)
const problem = ref('')
const requests = latestRequest()
const raw = { escape: false, sanitize: false }
const options = computed(() => [{ value: 0, label: t('librefinance', 'Select…') }, ...items.value.filter(item => item.active).map(item => ({ value: item.id, label: item.name }))])

watch([itemId, quantity, () => props.contactId, () => props.on, activeId], async () => {
  const signal = requests.start()
  price.value = null
  problem.value = ''
  if (!itemId.value || !/^[1-9]\d{0,6}$/.test(String(quantity.value).trim()) || !props.on) return
  try {
    const found = await readItemPrice(Number(activeId.value), { itemId: itemId.value, contactId: props.contactId, quantity: Number(quantity.value), on: props.on })
    if (!signal.aborted) price.value = found
  } catch (cause) { if (!signal.aborted) problem.value = priceListError(cause) }
})
const reason = computed(() => {
  const rule = price.value?.rule
  if (!rule) return t('librefinance', 'Price of the catalogue.')
  const value = rule.mode === 'percent' ? t('librefinance', '{share} off', { share: bpsToPercent(rule.value) + '%' }, raw)
    : rule.mode === 'fixed' ? t('librefinance', '{amount} off', { amount: money(rule.value) }, raw) : t('librefinance', 'fixed price')
  return t('librefinance', 'Set by the list {name}: {value}, from quantity {min}. Catalogue: {catalog}.',
    { name: rule.listName, value, min: rule.minQuantity, catalog: money(price.value.catalogPriceMinor) }, raw)
})
function add() {
  emit('add', { description: price.value.name, quantity: Number(quantity.value), price: amountInput(price.value.unitPriceMinor) })
  itemId.value = 0
  quantity.value = '1'
}
</script>

<template>
  <div v-if="options.length > 1" class="lf-item-price" data-testid="item-price">
    <div class="lf-form-grid">
      <LfSelect :id="idPrefix + '-item'" v-model="itemId" :label="t('librefinance', 'Add a registered product or service')" :options="options" :disabled="disabled" />
      <NcTextField v-if="itemId" v-model="quantity" :label="t('librefinance', 'Quantity of the item')" inputmode="numeric" :disabled="disabled" />
    </div>
    <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
    <div v-if="price" class="lf-form-actions">
      <span role="status"><strong>{{ money(price.unitPriceMinor) }}</strong> · {{ reason }}</span>
      <NcButton variant="secondary" :disabled="disabled" @click="add">{{ t('librefinance', 'Add item') }}</NcButton>
    </div>
  </div>
</template>
