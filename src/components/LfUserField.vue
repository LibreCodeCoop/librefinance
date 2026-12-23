<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Choice of one Nextcloud account, with its photo. The people offered follow the server's
// own rules for finding accounts.
import { SEARCH_DELAY_MS } from '../searchDelay.js'
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { getCurrentUser } from '@nextcloud/auth'
import axios from '@nextcloud/axios'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import NcSelectUsers from '@nextcloud/vue/components/NcSelectUsers'

const props = defineProps({
  // Account id; empty without one.
  modelValue: { type: String, default: '' },
  id: { type: String, required: true },
  label: { type: String, required: true },
  help: { type: String, default: '' },
  // Offered before anything is typed (for example, the contact's e-mail).
  suggestion: { type: String, default: '' },
  disabled: { type: Boolean, default: false },
})
const emit = defineEmits(['update:modelValue'])
const known = ref(new Map())
const options = ref([])
const loading = ref(false)
let sequence = 0
let timer = null
let typed = ''

// The select filters by name and detail, so the detail has both the e-mail and the account id.
const account = (id, displayName, email) => ({ id, user: id, displayName: displayName || id,
  subname: [...new Set([email, id])].filter(Boolean).join(' · ') })
// The server leaves out who is searching, who may be the contact too.
const self = getCurrentUser()
const myself = self ? account(self.uid, self.displayName) : null
if (myself) known.value.set(myself.id, myself)

const selected = computed(() => props.modelValue
  ? known.value.get(props.modelValue) ?? account(props.modelValue) : null)

async function find(search) {
  const { data } = await axios.get(generateOcsUrl('core/autocomplete/get'), {
    params: { search, itemType: ' ', itemId: ' ', shareTypes: [0], limit: 20 },
  })
  const found = data.ocs.data.filter(row => row.source === 'users')
    .map(row => account(row.id, row.label, row.shareWithDisplayNameUnique))
  for (const user of found) known.value.set(user.id, user)
  return found
}
async function offer(search) {
  const token = ++sequence
  loading.value = true
  try {
    let found = await find(search || props.suggestion)
    if (!found.length && !search && props.suggestion) found = await find('')
    if (token === sequence) options.value = myself ? [myself, ...found] : found
  } catch {
    if (token === sequence) options.value = myself ? [myself] : []
  } finally { if (token === sequence) loading.value = false }
}
function search(text) {
  clearTimeout(timer)
  typed = text.trim()
  timer = setTimeout(() => offer(typed), SEARCH_DELAY_MS)
}
watch(() => props.suggestion, () => { if (!props.disabled && !typed) search('') })
onMounted(() => {
  if (!props.disabled) offer('')
  // The name of the account already chosen.
  if (props.modelValue && !known.value.has(props.modelValue)) find(props.modelValue).catch(() => {})
})
onBeforeUnmount(() => { ++sequence; clearTimeout(timer) })
</script>
<template>
  <div class="lf-field">
    <label class="lf-field-label" :for="id">{{ label }}</label>
    <NcSelectUsers :input-id="id" label-outside :model-value="selected" :options="options" :loading="loading"
      :disabled="disabled" :placeholder="t('librefinance', 'Search by name or email')"
      @search="search" @update:model-value="emit('update:modelValue', $event?.id ?? '')" />
    <small v-if="help" class="lf-muted">{{ help }}</small>
  </div>
</template>
