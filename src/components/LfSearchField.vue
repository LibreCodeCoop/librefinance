<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// The search field of every list the server searches. It never locks while a
// search runs, so typing and focus are not interrupted: a spinner inside the
// field shows the search, and typing again drops the running one.
//
// 'typing' tells the parent to abandon the search in progress; 'search' always
// follows with the final text, also when it is the same as the applied one.
import { debounced } from '../searchDelay.js'
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
// NcTextField draws no icon in the clear button of a search field, so it would be invisible.
import NcInputField from '@nextcloud/vue/components/NcInputField'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { mdiClose } from '@mdi/js'

defineOptions({ inheritAttrs: false })
const props = defineProps({
  // The applied search; what is being typed stays in this component.
  modelValue: { type: String, default: '' },
  label: { type: String, required: true },
  placeholder: { type: String, default: '' },
  searching: { type: Boolean, default: false },
  // Only while the text cannot be used at all (e.g. saving), never while searching.
  disabled: { type: Boolean, default: false },
})
const emit = defineEmits(['typing', 'search'])

const field = ref(null)
const draft = ref(props.modelValue)
const waiting = ref(false)
let applied = props.modelValue
const searchLater = debounced(send)
function send() {
  waiting.value = false
  applied = draft.value.trim()
  emit('search', applied)
}
function onInput(value) {
  draft.value = value
  waiting.value = true
  emit('typing')
  searchLater.schedule()
}
function clear() {
  field.value?.focus()
  searchLater.cancel()
  draft.value = ''
  emit('typing')
  send()
}
function follow() {
  searchLater.cancel()
  waiting.value = false
  applied = props.modelValue
  draft.value = applied
}
// A value that did not come from this field (cleared filters, a link) replaces the text.
watch(() => props.modelValue, value => { if (value !== applied) follow() })
// Text typed for one workspace is never searched in another.
const workspace = inject('lfWorkspace', null)
watch(() => Number(workspace?.activeId?.value) || 0, follow, { flush: 'post' })
onBeforeUnmount(() => searchLater.cancel())

const busy = computed(() => waiting.value || props.searching)
</script>

<template>
  <div class="lf-search" :class="[$attrs.class, { 'lf-search--busy': busy, 'lf-search--filled': draft }]">
    <NcInputField ref="field" v-bind="{ ...$attrs, class: undefined }" :model-value="draft" :label="label" :placeholder="placeholder"
      type="search" maxlength="120" :disabled="disabled"
      :show-trailing-button="!!draft"
      :trailing-button-label="t('librefinance', 'Clear search')"
      @update:model-value="onInput" @trailing-button-click="clear"
      @keydown.enter.prevent="searchLater.flush()">
      <template #trailing-button-icon><NcIconSvgWrapper :path="mdiClose" /></template>
    </NcInputField>
    <span v-if="busy" class="lf-search__spinner" role="status">
      <NcLoadingIcon :size="18" />
      <span class="lf-search__status">{{ t('librefinance', 'Searching all records…') }}</span>
    </span>
  </div>
</template>

<style scoped>
.lf-search { position: relative; width: 100%; }
/* Beside the clear button when there is one; the text never runs under it. */
.lf-search__spinner {
  position: absolute; inset-block-end: 0; inset-inline-end: calc(var(--default-grid-baseline) * 2);
  display: flex; align-items: center; height: var(--default-clickable-area); pointer-events: none;
}
/* Own rule: dialogs render outside the app root, where the shared one does not reach. */
.lf-search__status { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }
.lf-search--filled .lf-search__spinner { inset-inline-end: var(--default-clickable-area); }
.lf-search--busy :deep(.input-field__input) {
  padding-inline-end: calc(var(--default-clickable-area) + 22px);
}
</style>
