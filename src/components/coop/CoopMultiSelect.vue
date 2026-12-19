<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Multiple choice of known options by value (contacts, categories).
import { computed } from 'vue'
import NcSelect from '@nextcloud/vue/components/NcSelect'

const props = defineProps({
  modelValue: { type: Array, default: () => [] },
  options: { type: Array, default: () => [] },
  label: { type: String, required: true },
  id: { type: String, required: true },
})
const emit = defineEmits(['update:modelValue'])
// Unknown IDs (inactive or not loaded) stay selected and visible by number.
const selected = computed(() => props.modelValue.map(value => props.options.find(o => o.value === value)
  ?? { value, label: '#' + value }))
</script>
<template>
  <div class="lf-field">
    <label class="lf-field-label" :for="id">{{ label }}</label>
    <NcSelect :input-id="id" :model-value="selected" :options="options" label="label" :multiple="true"
      :close-on-select="false" :aria-label="label" :label-outside="true"
      @update:model-value="emit('update:modelValue', ($event || []).map(o => o.value))" />
  </div>
</template>
