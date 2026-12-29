<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed } from 'vue'
import { t } from '@nextcloud/l10n'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import LfColorDot from './LfColorDot.vue'
import { formatTaxId } from '../taxId.js'
import LfRecordLogo from './LfRecordLogo.vue'

const props = defineProps({
  modelValue: { type: [String, Number], default: '' },
  // [{ value, label, color?, account?, contact? }]
  options: { type: Array, default: () => [] },
  label: { type: String, required: true },
  id: { type: String, required: true },
  disabled: { type: Boolean, default: false },
  placeholder: { type: String, default: undefined },
  // The label stays available to assistive technology only (table-like forms).
  hideLabel: { type: Boolean, default: false },
})
// Options with a colour (categories), an account or a contact (its image) show it beside the name.
const decorated = computed(() => props.options.some(option => option.color || option.account || option.contact))
// What tells contacts with similar names apart.
const contactDetail = contact => [contact?.email, formatTaxId(contact?.tax_id)].filter(Boolean).join(' · ')
const emit = defineEmits(['update:modelValue'])
const selected = computed(() => props.options.find(option =>
  String(option.value) === String(props.modelValue)) ?? null)
function choose(item) {
  emit('update:modelValue', item ? item.value : '')
}
</script>
<template>
  <div class="lf-field">
    <label :class="hideLabel ? 'hidden-visually' : 'lf-field-label'" :for="id">{{ label }}</label>
    <NcSelect :input-id="id" :model-value="selected" :options="options"
      label="label" :searchable="options.length > 6"
      :clearable="false" :disabled="disabled" :placeholder="placeholder ?? t('librefinance', 'Select…')"
      :aria-label="label"
      @update:model-value="choose">
      <template v-if="decorated" #option="option">
        <span class="lf-select-colored" :title="option.label">
          <LfColorDot v-if="option.color" :color="option.color" />
          <LfRecordLogo v-if="option.account" :record="option.account" :size="20" />
          <LfRecordLogo v-else-if="option.contact" kind="contacts" :record="option.contact" :size="28" />
          <span class="lf-select-text">{{ option.label }}<small v-if="contactDetail(option.contact)">{{ contactDetail(option.contact) }}</small></span>
        </span>
      </template>
      <template v-if="decorated" #selected-option="option">
        <span class="lf-select-colored" :title="option.label">
          <LfColorDot v-if="option.color" :color="option.color" />
          <LfRecordLogo v-if="option.account" :record="option.account" :size="20" />
          <LfRecordLogo v-else-if="option.contact" kind="contacts" :record="option.contact" :size="20" /><span>{{ option.label }}</span>
        </span>
      </template>
    </NcSelect>
  </div>
</template>

<style>
.lf-select-colored { display: flex; align-items: center; gap: 8px; min-width: 0; max-width: 100%; }
.lf-select-colored > span:last-child { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.lf-select-text small { display: block; overflow: hidden; text-overflow: ellipsis; color: var(--color-text-maxcontrast); }
</style>
