<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed } from 'vue'
import { t } from '@nextcloud/l10n'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import LfColorDot from './LfColorDot.vue'

const props = defineProps({
  modelValue: { type: [String, Number], default: '' },
  options: { type: Array, default: () => [] },
  label: { type: String, required: true },
  id: { type: String, required: true },
  disabled: { type: Boolean, default: false },
  placeholder: { type: String, default: undefined },
  // The label stays available to assistive technology only (table-like forms).
  hideLabel: { type: Boolean, default: false },
})
// Options with a colour (categories) show it beside the name.
const colored = computed(() => props.options.some(option => option.color))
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
      <template v-if="colored" #option="option">
        <span class="lf-select-colored" :title="option.label">
          <LfColorDot v-if="option.color" :color="option.color" /><span>{{ option.label }}</span>
        </span>
      </template>
      <template v-if="colored" #selected-option="option">
        <span class="lf-select-colored" :title="option.label">
          <LfColorDot v-if="option.color" :color="option.color" /><span>{{ option.label }}</span>
        </span>
      </template>
    </NcSelect>
  </div>
</template>

<style>
.lf-select-colored { display: flex; align-items: center; gap: 8px; min-width: 0; max-width: 100%; }
.lf-select-colored > span:last-child { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
</style>
