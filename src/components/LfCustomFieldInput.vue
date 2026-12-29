<!-- SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
// The input of one custom field, by its type. A field with help text shows a "(?)" beside it.
import { t } from '@nextcloud/l10n'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import LfDateField from './LfDateField.vue'
import LfSelect from './LfSelect.vue'
import LfContactSelect from './LfContactSelect.vue'
import LfFieldHelp from './LfFieldHelp.vue'

const props = defineProps({
  field: { type: Object, required: true },
  modelValue: { type: [String, Number, Boolean], default: null },
  id: { type: String, required: true },
  disabled: { type: Boolean, default: false },
})
const emit = defineEmits(['update:modelValue'])
const set = value => emit('update:modelValue', value)
// A contact field keeps the contact id; "none" clears it.
const setContact = value => set(Number(value) > 0 ? Number(value) : null)
</script>
<template>
  <div class="lf-custom-field-input">
    <NcCheckboxRadioSwitch v-if="field.type === 'boolean'" :model-value="modelValue ?? false" type="checkbox"
      :disabled="disabled" @update:model-value="set">
      {{ field.label }}
    </NcCheckboxRadioSwitch>
    <LfSelect v-else-if="field.type === 'select'" :id="id" :label="field.label" :model-value="modelValue ?? ''"
      :options="field.options.map(value => ({ value, label: value }))" :disabled="disabled"
      @update:model-value="set" />
    <LfContactSelect v-else-if="field.type === 'contact'" :id="id" :label="field.label"
      :model-value="Number(modelValue) || 0" :none="t('librefinance', 'None')" :disabled="disabled"
      @update:model-value="setContact" />
    <LfDateField v-else-if="field.type === 'date'" :id="id" :label="field.label" :model-value="modelValue || ''"
      :disabled="disabled" @update:model-value="set" />
    <NcTextArea v-else-if="field.type === 'textarea'" :model-value="modelValue ?? ''" :label="field.label"
      maxlength="2000" :required="field.required" :disabled="disabled" @update:model-value="set" />
    <NcTextField v-else :model-value="modelValue ?? ''" :label="field.label" :required="field.required"
      :type="field.type === 'email' ? 'email' : field.type === 'url' ? 'url' : 'text'"
      :inputmode="['integer', 'number'].includes(field.type) ? 'decimal' : 'text'"
      :maxlength="field.type === 'text' ? 500 : 400" :disabled="disabled" @update:model-value="set" />
    <LfFieldHelp v-if="field.help && field.ownerApp" :field="field.label" :text="field.help" />
  </div>
</template>
<style scoped>
.lf-custom-field-input { display: flex; align-items: flex-end; gap: 4px; min-width: 0; }
.lf-custom-field-input > :first-child { flex: 1 1 auto; min-width: 0; }
</style>
