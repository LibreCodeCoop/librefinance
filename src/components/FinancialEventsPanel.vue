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

// Which events this workspace offers to Nextcloud Flow and webhooks. None by default.
const props = defineProps({ spaceId: { type: Number, required: true } })
const settings = ref(null)
const busy = ref(false)
const problem = ref('')
const labels = {
  'invoice.issued': t('librefinance', 'Invoice issued'),
  'invoice.cancelled': t('librefinance', 'Invoice cancelled'),
  'payment.recorded': t('librefinance', 'Payment recorded'),
  'payment.reversed': t('librefinance', 'Payment reversed'),
  'item.overdue': t('librefinance', 'Item overdue'),
  'import.completed': t('librefinance', 'Import completed'),
}
let sequence = 0

async function send(method, data) {
  const token = ++sequence
  busy.value = true
  problem.value = ''
  try {
    const result = await financeApi('librefinance', props.spaceId, '/events', method, data)
    if (token === sequence) settings.value = result
  } catch (error) {
    if (token === sequence) problem.value = financeError(error)
  } finally {
    if (token === sequence) busy.value = false
  }
}
watch(() => props.spaceId, () => { settings.value = null; send('GET') }, { immediate: true })
const toggle = (type, on) => send('PUT', { events: settings.value.available
  .filter(item => item === type ? on : settings.value.enabled.includes(item)) })
</script>

<template>
  <section class="lf-section" data-testid="financial-events" aria-labelledby="lf-events-heading">
    <h3 id="lf-events-heading">{{ t('librefinance', 'Automation events') }}</h3>
    <p class="lf-muted">{{ t('librefinance', 'Choose what rules of Nextcloud Flow and webhooks may know about this workspace. They receive what happened and a link that checks access, never amounts, names or documents. In conditions, use workspace number {id}.', { id: spaceId }) }}</p>
    <NcNoteCard type="info">{{ t('librefinance', 'Rules and webhooks that the Nextcloud administrator creates also receive these events, even if the administrator has no access to this workspace.') }}</NcNoteCard>
    <NcNoteCard v-if="problem" type="error">{{ problem }}</NcNoteCard>
    <template v-if="settings">
      <NcCheckboxRadioSwitch v-for="type in settings.available" :key="type" type="switch" :disabled="busy"
        :model-value="settings.enabled.includes(type)" @update:model-value="toggle(type, $event)">{{ labels[type] || type }}</NcCheckboxRadioSwitch>
    </template>
  </section>
</template>
