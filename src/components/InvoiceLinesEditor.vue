<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Items of a sale or purchase as one table: item, quantity, price and amount. One tax is
// chosen for the whole invoice; the tax column appears only when some item needs another.
// Each line still carries its own rule, which is what the server stores and calculates.
// Taxes are calculated by the server when the draft is saved; the subtotal shown here
// is only quantity × price − discount, so nothing here anticipates tax rules.
import { computed, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { mdiPlus, mdiTrashCanOutline, mdiTuneVariant } from '@mdi/js'
import LfSelect from './LfSelect.vue'
import InvoiceTaxComponents from './InvoiceTaxComponents.vue'
import LfCustomFieldInput from './LfCustomFieldInput.vue'
import { applyInvoiceTax, invoiceLineAmount, invoiceTaxOf, toggleLineComponents } from '../invoiceLines.js'
import { clearLineValues, fieldSections, hasLineValues, valuesOf } from '../customFields.js'

const props = defineProps({
  title: { type: String, default: '' },
  idPrefix: { type: String, required: true },
  taxOptions: { type: Array, default: () => [] },
  // Rules offered as components; null hides the discount and several-taxes option.
  componentRules: { type: Array, default: null },
  disabled: { type: Boolean, default: false },
  moreTaxes: { type: Boolean, default: false },
  pricePlaceholder: { type: String, default: undefined },
  parsePrice: { type: Function, required: true },
  parseDiscount: { type: Function, default: () => 0 },
  formatAmount: { type: Function, required: true },
  // Fields of each item (module fields of invoice_line or bill_line): offered in an advanced mode.
  lineFields: { type: Array, default: () => [] },
})
const lines = defineModel({ type: Array, required: true })
const emit = defineEmits(['add', 'load-taxes'])

const amounts = computed(() => lines.value.map(line => invoiceLineAmount(line, props)))
const subtotal = computed(() => {
  const known = amounts.value.filter(amount => amount !== null)
  return known.length ? known.reduce((sum, amount) => sum + amount, 0) : null
})
const shown = amount => amount === null ? '—' : props.formatAmount(amount)
const number = index => ({ index: index + 1 })
const raw = { escape: false, sanitize: false }

const invoiceTax = ref(0)
const perLine = ref(false)
const perItemFields = ref(false)
const itemFields = computed(() => props.lineFields.filter(field => field.active))
const itemSections = computed(() => fieldSections(itemFields.value))
// Another document in the form (new array) brings its own taxes and item values; edits keep the array.
watch(lines, value => {
  const tax = invoiceTaxOf(value)
  invoiceTax.value = tax.rule
  perLine.value = tax.perLine
  perItemFields.value = hasLineValues(value)
}, { immediate: true })
// Turning the per-item mode off clears the item values: every item follows the document again.
function setPerItemFields(value) {
  perItemFields.value = value
  if (!value) clearLineValues(lines.value, itemFields.value)
}
function setLineValue(line, field, value) {
  line.customFields = { ...valuesOf(line.customFields), [String(field.id)]: value }
}
function setInvoiceTax(rule) {
  applyInvoiceTax(lines.value, Number(rule) || 0, perLine.value ? invoiceTax.value : null)
  invoiceTax.value = Number(rule) || 0
}
function setPerLine(value) {
  perLine.value = value
  if (!value) applyInvoiceTax(lines.value, invoiceTax.value)
}
function toggleComponents(index) {
  const line = toggleLineComponents(lines.value[index])
  if (!line.components && !perLine.value) line.taxRuleId = invoiceTax.value
  lines.value[index] = line
}
function addLine() {
  const count = lines.value.length
  emit('add')
  if (lines.value.length > count) applyInvoiceTax(lines.value.slice(count), invoiceTax.value)
}
</script>

<template>
  <section class="lf-invoice-items" :aria-label="title || t('librefinance', 'Items')">
    <h3 v-if="title">{{ title }}</h3>
    <div class="lf-invoice-items__tax">
      <LfSelect :id="idPrefix + '-tax'" :model-value="invoiceTax" :label="t('librefinance', 'Invoice tax')"
        :options="taxOptions" :disabled="disabled" @update:model-value="setInvoiceTax" />
      <NcCheckboxRadioSwitch v-if="lines.length > 1 || perLine" type="switch" :model-value="perLine"
        :disabled="disabled" @update:model-value="setPerLine">
        {{ t('librefinance', 'Different tax in some items') }}
      </NcCheckboxRadioSwitch>
      <NcCheckboxRadioSwitch v-if="itemFields.length" type="switch" :model-value="perItemFields"
        :disabled="disabled" data-testid="invoice-lines-fields" @update:model-value="setPerItemFields">
        {{ t('librefinance', 'Fields per item') }}
      </NcCheckboxRadioSwitch>
    </div>
    <div class="lf-invoice-items__table" :class="{ 'lf-invoice-items__table--taxes': perLine }">
      <div class="lf-invoice-items__row lf-invoice-items__head" aria-hidden="true">
        <span>{{ t('librefinance', 'Description') }}</span>
        <span class="lf-invoice-items__number">{{ t('librefinance', 'Quantity') }}</span>
        <span class="lf-invoice-items__number">{{ t('librefinance', 'Unit price') }}</span>
        <span v-if="perLine">{{ t('librefinance', 'Tax') }}</span>
        <span class="lf-invoice-items__number">{{ t('librefinance', 'Amount') }}</span>
        <span />
      </div>
      <div v-for="(line, index) in lines" :key="index" class="lf-invoice-items__line" role="group"
        :aria-label="t('librefinance', 'Line {index}', number(index), raw)">
        <div class="lf-invoice-items__row">
          <div class="lf-invoice-items__cell lf-invoice-items__cell--wide">
            <span class="lf-invoice-items__label" aria-hidden="true">{{ t('librefinance', 'Description') }}</span>
            <NcTextField v-model="line.description" label-outside maxlength="255" required :disabled="disabled"
              :aria-label="t('librefinance', 'Line {index} description', number(index), raw)" />
          </div>
          <div class="lf-invoice-items__cell">
            <span class="lf-invoice-items__label" aria-hidden="true">{{ t('librefinance', 'Quantity') }}</span>
            <NcTextField v-model="line.quantity" label-outside inputmode="numeric" required :disabled="disabled"
              input-class="lf-invoice-items__input-number" :aria-label="t('librefinance', 'Quantity')" />
          </div>
          <div class="lf-invoice-items__cell">
            <span class="lf-invoice-items__label" aria-hidden="true">{{ t('librefinance', 'Unit price') }}</span>
            <NcTextField v-model="line.price" label-outside inputmode="decimal" required :disabled="disabled"
              input-class="lf-invoice-items__input-number" :placeholder="pricePlaceholder"
              :aria-label="t('librefinance', 'Unit price')" />
          </div>
          <div v-if="perLine" class="lf-invoice-items__cell">
            <span class="lf-invoice-items__label" aria-hidden="true">{{ t('librefinance', 'Tax') }}</span>
            <LfSelect v-if="!line.components" :id="idPrefix + '-tax-' + index" v-model="line.taxRuleId" hide-label
              :label="t('librefinance', 'Tax')" :options="taxOptions" :disabled="disabled" />
            <span v-else class="lf-invoice-items__static">{{ line.taxRuleIds?.length
              ? t('librefinance', '{count} selected', { count: line.taxRuleIds.length }, raw)
              : t('librefinance', 'No tax') }}</span>
          </div>
          <div class="lf-invoice-items__cell lf-invoice-items__number">
            <span class="lf-invoice-items__label" aria-hidden="true">{{ t('librefinance', 'Amount') }}</span>
            <strong class="lf-invoice-items__static" data-testid="invoice-line-amount">{{ shown(amounts[index]) }}</strong>
          </div>
          <div class="lf-invoice-items__actions">
            <NcButton v-if="componentRules" variant="tertiary" :pressed="Boolean(line.components)" :disabled="disabled"
              :title="t('librefinance', 'Use discount and several tax components')"
              :aria-label="t('librefinance', 'Use discount and several tax components')"
              @click="toggleComponents(index)">
              <template #icon><NcIconSvgWrapper :path="mdiTuneVariant" :size="20" /></template>
            </NcButton>
            <NcButton variant="tertiary" :disabled="disabled || lines.length === 1"
              :title="t('librefinance', 'Remove line')" :aria-label="t('librefinance', 'Remove line')"
              @click="lines.splice(index, 1)">
              <template #icon><NcIconSvgWrapper :path="mdiTrashCanOutline" :size="20" /></template>
            </NcButton>
          </div>
        </div>
        <InvoiceTaxComponents v-if="componentRules && line.components" v-model="lines[index]" :index="index"
          :rule-options="componentRules" :disabled="disabled" :format-amount="formatAmount" />
        <div v-if="itemFields.length && perItemFields" class="lf-invoice-items__fields" data-testid="invoice-line-fields"
          role="group" :aria-label="t('librefinance', 'Line {index} fields', number(index), raw)">
          <template v-for="section in itemSections" :key="section.key">
            <LfCustomFieldInput v-for="field in section.fields" :id="idPrefix + '-field-' + field.id + '-' + index"
              :key="field.id" :field="field" :model-value="valuesOf(line.customFields)[String(field.id)] ?? null"
              :disabled="disabled" @update:model-value="value => setLineValue(line, field, value)" />
          </template>
        </div>
      </div>
    </div>
    <div class="lf-invoice-items__footer">
      <NcButton variant="tertiary" :disabled="disabled || lines.length >= 1000" @click="addLine">
        <template #icon><NcIconSvgWrapper :path="mdiPlus" :size="20" /></template>
        {{ t('librefinance', 'Add line') }}
      </NcButton>
      <NcButton v-if="moreTaxes" variant="tertiary" :disabled="disabled" @click="emit('load-taxes')">
        {{ t('librefinance', 'Load more rules') }}
      </NcButton>
      <dl class="lf-invoice-totals">
        <div><dt>{{ t('librefinance', 'Subtotal before taxes') }}</dt>
          <dd data-testid="invoice-lines-subtotal">{{ shown(subtotal) }}</dd></div>
      </dl>
    </div>
  </section>
</template>

<style>
/* Dialogs render outside the app root, so these rules are not scoped to it. */
.lf-invoice-items { display: grid; gap: 8px; min-width: 0; }
.lf-invoice-items h3, .lf-invoice-items h4 { margin: 4px 0 0; font-size: 15px; font-weight: 700; }
.lf-invoice-items__table { border-block: 1px solid var(--color-border); min-width: 0; }
.lf-invoice-items__row {
  display: grid; align-items: center; gap: 8px;
  grid-template-columns: minmax(0, 1fr) 76px 120px minmax(110px, max-content) 76px;
}
.lf-invoice-items__table--taxes .lf-invoice-items__row {
  grid-template-columns: minmax(0, 2fr) 76px 108px minmax(0, 1.5fr) minmax(96px, max-content) 76px;
}
.lf-invoice-items__tax { display: flex; flex-wrap: wrap; align-items: end; gap: 8px 20px; }
.lf-invoice-items__head {
  padding: 8px 0; border-bottom: 1px solid var(--color-border);
  color: var(--color-text-maxcontrast); font-size: 13px;
}
.lf-invoice-items__line { padding: 6px 0; }
.lf-invoice-items__line + .lf-invoice-items__line { border-top: 1px solid var(--color-border); }
.lf-invoice-items__cell { min-width: 0; }
.lf-invoice-items .lf-invoice-items__cell .v-select.select { min-width: 0 !important; width: 100%; margin: 0; }
.lf-invoice-items__cell .input-field { margin-block-start: 0; }
.lf-invoice-items__number { text-align: end; font-variant-numeric: tabular-nums; }
.lf-invoice-items__input-number { text-align: end; font-variant-numeric: tabular-nums; }
.lf-invoice-items__label { display: none; }
.lf-invoice-items__actions { display: flex; justify-content: flex-end; }
.lf-invoice-items__footer {
  display: flex; flex-wrap: wrap; align-items: center; gap: 8px;
}
.lf-invoice-items__footer .lf-invoice-totals { margin-inline-start: auto; }
.lf-invoice-items .lf-invoice-components { padding: 8px 0 8px 12px; margin-block-start: 6px;
  border-inline-start: 3px solid var(--color-border); }
.lf-invoice-items__fields { display: grid; gap: 6px; max-width: 420px; margin-block-start: 6px; }

.lf-invoice-totals { display: grid; gap: 6px; margin: 0; min-width: min(280px, 100%); }
.lf-invoice-totals > div { display: flex; justify-content: space-between; gap: 24px; }
.lf-invoice-totals dt, .lf-invoice-totals dd, .lf-invoice-components dt, .lf-invoice-components dd {
  display: block; width: auto; padding: 0; text-align: start;
}
.lf-invoice-totals dt { color: var(--color-text-maxcontrast); }
.lf-invoice-totals dd { margin: 0; font-variant-numeric: tabular-nums; white-space: nowrap; }
.lf-invoice-totals__total { padding-block-start: 6px; border-top: 1px solid var(--color-border); font-weight: 700; }
.lf-invoice-totals__total dt { color: var(--color-main-text); }

/* Read-only items of the document details. */
.lf-invoice-items__scroll { overflow-x: auto; }
.lf-invoice-items__view { width: 100%; border-collapse: collapse; }
.lf-invoice-items__view > thead th, .lf-invoice-items__view > tbody > tr > td {
  padding: 10px 8px; text-align: start; vertical-align: top; border-bottom: 1px solid var(--color-border);
}
.lf-invoice-items__view > thead th { color: var(--color-text-maxcontrast); font-size: 13px; font-weight: normal; }
.lf-invoice-items__view > thead th:first-child, .lf-invoice-items__view > tbody > tr > td:first-child { padding-inline-start: 0; }
.lf-invoice-items__view > thead th:last-child, .lf-invoice-items__view > tbody > tr > td:last-child { padding-inline-end: 0; }
.lf-invoice-items__view .lf-invoice-items__number { text-align: end; white-space: nowrap; }
.lf-invoice-items__description { white-space: pre-line; overflow-wrap: anywhere; }
.lf-invoice-items__tax-details { margin-block-start: 4px; color: var(--color-text-maxcontrast); font-size: 13px; }
.lf-invoice-items__tax-details summary { cursor: pointer; }
/* The details never widen the items table; they scroll on their own when narrow. */
.lf-invoice-items__tax-details .lf-invoice-components { overflow-x: auto; contain: inline-size; }

.lf-invoice-components dl { display: flex; flex-wrap: wrap; gap: 4px 20px; margin: 6px 0; }
.lf-invoice-components dl > div { display: flex; gap: 6px; }
.lf-invoice-components dd { margin: 0; font-variant-numeric: tabular-nums; }
.lf-invoice-components h4 { margin: 4px 0; font-size: 13px; }
.lf-invoice-components table { border-collapse: collapse; font-size: 13px; }
.lf-invoice-components th, .lf-invoice-components table td { padding: 4px 16px 4px 0; text-align: start; font-weight: normal; }
.lf-invoice-components th { color: var(--color-text-maxcontrast); }

@media (max-width: 760px) {
  .lf-invoice-items__head { display: none; }
  .lf-invoice-items__line { padding: 12px 0; }
  .lf-invoice-items__label { display: block; margin-block-end: 2px; color: var(--color-text-maxcontrast); font-size: 13px; }
  .lf-invoice-items__line .lf-invoice-items__row { grid-template-columns: repeat(2, minmax(0, 1fr)); align-items: end; }
  .lf-invoice-items__cell--wide, .lf-invoice-items__line .lf-invoice-items__actions { grid-column: 1 / -1; }
  .lf-invoice-items__footer .lf-invoice-totals { width: 100%; }
}
</style>
