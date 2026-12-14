<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed } from 'vue'
import { t } from '@nextcloud/l10n'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { ledgerLocale } from '../money.js'

// Must match TaxCalculator::MAX_COMPONENTS; the server remains authoritative.
const MAX_COMPONENTS = 10

const props = defineProps({
  // Form line: { components, taxRuleId, taxRuleIds, discount, persisted }.
  modelValue: { type: Object, required: true },
  index: { type: Number, default: 0 },
  idPrefix: { type: String, default: 'lf-line' },
  ruleOptions: { type: Array, default: () => [] },
  disabled: { type: Boolean, default: false },
  // Read-only presentation of the persisted server amounts only.
  readonly: { type: Boolean, default: false },
  formatAmount: { type: Function, default: value => String(value) },
})
const emit = defineEmits(['update:modelValue'])

const line = computed(() => props.modelValue)
const selected = computed(() => (line.value.taxRuleIds || []).map(Number))
const persisted = computed(() => line.value.persisted || null)
const percent = bps => new Intl.NumberFormat(ledgerLocale(), {
  style: 'percent', minimumFractionDigits: 2, maximumFractionDigits: 2,
}).format(Number(bps) / 10000)
const kinds = () => ({
  vat: t('librefinance', 'VAT'), sales: t('librefinance', 'Sales tax'),
  withholding: t('librefinance', 'Withholding'), other: t('librefinance', 'Other tax'),
})
const kindLabel = kind => kinds()[kind] || kind

function patch(change) {
  emit('update:modelValue', { ...props.modelValue, ...change })
}
function toggleComponents(on) {
  if (on) {
    const legacy = Number(line.value.taxRuleId) || 0
    patch({ components: true, taxRuleIds: legacy > 0 ? [legacy] : [], taxRuleId: 0 })
    return
  }
  const only = selected.value.length === 1 ? selected.value[0] : 0
  patch({ components: false, taxRuleId: only, taxRuleIds: [], discount: '', persisted: null })
}
function toggleRule(id, checked) {
  const rest = selected.value.filter(value => value !== Number(id))
  patch({ taxRuleIds: checked ? [...rest, Number(id)] : rest })
}
</script>

<template>
  <div class="lf-invoice-components">
    <template v-if="!readonly">
      <NcCheckboxRadioSwitch type="checkbox" :model-value="Boolean(line.components)" :disabled="disabled"
        @update:model-value="toggleComponents">
        {{ t('librefinance', 'Use discount and several tax components') }}
      </NcCheckboxRadioSwitch>
      <template v-if="line.components">
        <NcTextField :model-value="line.discount"
          :label="t('librefinance', 'Line {index} discount', { index: index + 1 }, { escape: false, sanitize: false })"
          inputmode="decimal" :disabled="disabled"
          @update:model-value="patch({ discount: $event })" />
        <fieldset class="lf-invoice-rules" :disabled="disabled" style="border:0;margin:0;padding:0;min-width:0">
          <legend>{{ t('librefinance', 'Tax and withholding rules') }}</legend>
          <NcCheckboxRadioSwitch v-for="option in ruleOptions" :key="option.value" type="checkbox"
            :model-value="selected.includes(Number(option.value))"
            :disabled="disabled || (!selected.includes(Number(option.value)) && selected.length >= MAX_COMPONENTS)"
            @update:model-value="toggleRule(option.value, $event)">
            {{ option.label }}
          </NcCheckboxRadioSwitch>
        </fieldset>
      </template>
    </template>
    <section v-if="persisted" class="lf-muted" data-testid="invoice-line-components">
      <h4>{{ persisted.recordedWithholdings ? t('librefinance', 'Withholding') : t('librefinance', 'Calculated by the server') }}</h4>
      <dl>
        <dt>{{ t('librefinance', 'Gross') }}</dt>
        <dd data-testid="component-gross">{{ formatAmount(persisted.grossMinor) }}</dd>
        <dt>{{ t('librefinance', 'Discount') }}</dt>
        <dd data-testid="component-discount">{{ formatAmount(persisted.discountMinor) }}</dd>
        <dt>{{ t('librefinance', 'Base') }}</dt>
        <dd data-testid="component-base">{{ formatAmount(persisted.baseMinor) }}</dd>
      </dl>
      <table v-if="readonly && persisted.recordedWithholdings?.length">
        <thead>
          <tr>
            <th scope="col">{{ t('librefinance', 'Source reference') }}</th>
            <th scope="col">{{ t('librefinance', 'Code') }}</th>
            <th scope="col">{{ t('librefinance', 'Label') }}</th>
            <th scope="col">{{ t('librefinance', 'Rate') }}</th>
            <th scope="col">{{ t('librefinance', 'Amount') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="item in persisted.recordedWithholdings" :key="item.source_id" data-testid="recorded-withholding-row">
            <td>{{ item.source_id }}</td>
            <td>{{ item.tax_id }}</td>
            <td>{{ item.label }}</td>
            <td>{{ percent(item.rate_bps) }}</td>
            <td>{{ formatAmount(item.amount_minor) }}</td>
          </tr>
        </tbody>
      </table>
      <table v-else-if="persisted.components.length">
        <thead>
          <tr>
            <th scope="col">{{ t('librefinance', 'Nature') }}</th>
            <th scope="col">{{ t('librefinance', 'Code') }}</th>
            <th scope="col">{{ t('librefinance', 'Rate') }}</th>
            <th scope="col">{{ t('librefinance', 'Included in price') }}</th>
            <th scope="col">{{ t('librefinance', 'Taxable base') }}</th>
            <th scope="col">{{ t('librefinance', 'Amount') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="(item, position) in persisted.components" :key="item.position ?? position"
            data-testid="component-row">
            <td>{{ kindLabel(item.kind) }}</td>
            <td>{{ item.code ?? '—' }}</td>
            <td>{{ percent(item.rateBps) }}</td>
            <td>{{ item.inclusive ? t('librefinance', 'Yes') : t('librefinance', 'No') }}</td>
            <td>{{ formatAmount(item.taxableBaseMinor) }}</td>
            <td>{{ formatAmount(item.amountMinor) }}</td>
          </tr>
        </tbody>
      </table>
    </section>
  </div>
</template>
