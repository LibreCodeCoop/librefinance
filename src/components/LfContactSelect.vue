<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// The contact field of every form and report. It opens with the contacts in
// use (the last used ones first); typing finds all of them, and "Show all"
// lists them. The parent only keeps the chosen id.
import { computed, inject, nextTick, ref, watch } from 'vue'
import { t, n } from '@nextcloud/l10n'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import LfRecordLogo from './LfRecordLogo.vue'
import { formatTaxId } from '../taxId.js'
import { contactOptions, contactRows } from '../contactChoices.js'

const props = defineProps({
  modelValue: { type: [String, Number], default: 0 },
  label: { type: String, required: true },
  id: { type: String, required: true },
  disabled: { type: Boolean, default: false },
  // Name of the choice without a contact (value 0), e.g. "No contact".
  none: { type: String, default: '' },
  // Reports about the past also offer archived contacts, marked as such.
  archived: { type: Boolean, default: false },
})
const emit = defineEmits(['update:modelValue'])
const { contacts, otherContacts, otherContactsRound, contactsLoading, contactNextAfterId, contactsSince, loadOtherContacts }
  = inject('lfWorkspace')

const search = ref('')
const all = ref(false)
const id = computed(() => Number(props.modelValue) || 0)
const options = computed(() => [...(props.none ? [{ value: 0, label: props.none }] : []),
  ...contactOptions([...contacts.value, ...otherContacts.value],
    { selected: id.value, since: contactsSince.value, archived: props.archived })])
const selected = computed(() => options.value.find(option => option.value === id.value)
  // A contact that could not be read keeps its place instead of looking empty.
  ?? (id.value ? { value: id.value, label: t('librefinance', 'Contact') + ' #' + id.value } : null))
const rows = computed(() => contactRows(options.value, { search: search.value, all: all.value, selected: id.value }))
const rowKey = row => row.heading ? 'heading-' + row.heading : row.showAll ? 'show-all' : 'contact-' + row.value

// The selected contact may be past the page loaded with the workspace.
watch(() => id.value && !options.value.some(option => option.value === id.value)
  && otherContactsRound.value + ':' + contactNextAfterId.value,
missing => { if (missing) loadOtherContacts() }, { immediate: true })

const detail = row => [row.contact?.email, formatTaxId(row.contact?.tax_id)].filter(Boolean).join(' · ')
const note = row => row.archived ? t('librefinance', 'Archived') : row.idle ? t('librefinance', 'Not used recently') : ''
async function choose(row) {
  if (row?.showAll) {
    all.value = true
    // Choosing a row closes the list: press the field to open it again, now with every contact.
    await nextTick()
    document.getElementById(props.id)?.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }))
    return
  }
  all.value = false
  emit('update:modelValue', row ? row.value : 0)
}
</script>

<template>
  <div class="lf-field">
    <label class="lf-field-label" :for="props.id">{{ label }}</label>
    <NcSelect :input-id="props.id" :model-value="selected" :options="rows" label="label"
      :filterable="false" :selectable="row => !row.heading" :get-option-key="rowKey"
      :clearable="false" :disabled="disabled" :loading="contactsLoading" :aria-label="label"
      :placeholder="t('librefinance', 'Select…')"
      @open="loadOtherContacts" @search="value => { search = value }" @search:blur="all = false" @update:model-value="choose">
      <template #option="row">
        <span v-if="row.heading" class="lf-contact-heading">{{ row.heading === 'recent'
          ? t('librefinance', 'Used recently') : t('librefinance', 'Other contacts') }}</span>
        <span v-else-if="row.showAll" class="lf-contact-all">{{ t('librefinance', 'Show all') }}
          <small>{{ n('librefinance', '%n contact not used recently', '%n contacts not used recently', row.showAll) }}</small></span>
        <span v-else class="lf-select-colored" :title="row.label">
          <LfRecordLogo v-if="row.contact" kind="contacts" :record="row.contact" :size="28" />
          <span class="lf-select-text">{{ row.label }}<small v-if="detail(row)">{{ detail(row) }}</small><small
            v-if="note(row)" class="lf-contact-note">{{ note(row) }}</small></span>
        </span>
      </template>
      <template #selected-option="row">
        <span class="lf-select-colored" :title="row.label">
          <LfRecordLogo v-if="row.contact" kind="contacts" :record="row.contact" :size="20" /><span>{{ row.label }}</span>
        </span>
      </template>
    </NcSelect>
  </div>
</template>

<style>
.lf-contact-heading { color: var(--color-text-maxcontrast); font-size: 12px; font-weight: bold; }
.lf-contact-all { font-weight: bold; }
.lf-contact-all small { display: block; font-weight: normal; color: var(--color-text-maxcontrast); }
.lf-contact-note { font-style: italic; }
</style>
