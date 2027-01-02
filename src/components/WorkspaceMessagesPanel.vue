<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { financeApi, financeError } from '../services/api.js'

// Whether the reminders of this workspace may leave Nextcloud. Not shown when no channel exists.
const props = defineProps({ spaceId: { type: Number, required: true } })
const state = ref(null)
const busy = ref(false)
const problem = ref('')
let sequence = 0

async function send(method, data) {
  const token = ++sequence
  busy.value = true
  problem.value = ''
  try {
    const result = await financeApi('librefinance', props.spaceId, '/messages', method, data)
    if (token === sequence) state.value = result
  } catch (error) {
    if (token === sequence) problem.value = financeError(error)
  } finally {
    if (token === sequence) busy.value = false
  }
}
watch(() => props.spaceId, () => { state.value = null; send('GET') }, { immediate: true })
</script>

<template>
  <section v-if="problem || state?.enabled || state?.channels.length" class="lf-section" data-testid="workspace-messages" aria-labelledby="lf-messages-heading">
    <h3 id="lf-messages-heading">{{ t('librefinance', 'Reminders in messaging apps') }}</h3>
    <NcNoteCard v-if="problem" type="error">{{ problem }}</NcNoteCard>
    <NcCheckboxRadioSwitch v-if="state" type="switch" :disabled="busy" :model-value="state.enabled"
      @update:model-value="send('PUT', { enabled: $event })">{{ t('librefinance', 'Members may receive due date reminders in their messaging app') }}</NcCheckboxRadioSwitch>
    <p class="lf-muted">{{ t('librefinance', 'Each member still chooses the channel, confirms the address and turns reminders on. Messages have no names or amounts. Your provider may charge for each one.') }}</p>
  </section>
</template>
