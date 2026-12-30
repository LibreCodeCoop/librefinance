<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { inject, onMounted, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import LfSelect from './LfSelect.vue'
import { financeError } from '../services/api.js'
import { dashboardTasksPayload, daysAheadOptions } from '../dashboardTasks.js'

// What the "Financial tasks" widget of the Nextcloud dashboard shows to this person.
const w = inject('lfWorkspace')
const settings = ref(null)
const busy = ref(false)
const problem = ref('')
const notice = ref('')
const dashboardUrl = generateUrl('/apps/dashboard/')

async function load() {
  try {
    settings.value = await w.call('GET', '/api/dashboard-tasks')
  } catch (error) {
    problem.value = financeError(error)
  }
}

async function save(change) {
  if (busy.value) return
  busy.value = true
  problem.value = ''
  notice.value = ''
  try {
    settings.value = await w.call('PUT', '/api/dashboard-tasks', dashboardTasksPayload(settings.value, change))
    notice.value = t('librefinance', 'Dashboard widget updated.')
  } catch (error) {
    problem.value = financeError(error)
    // Show again what is really saved.
    settings.value = { ...settings.value }
  } finally {
    busy.value = false
  }
}

onMounted(load)
</script>

<template>
  <section class="lf-surface" data-testid="dashboard-tasks" :aria-busy="busy || !settings">
    <div class="lf-section-heading">
      <div>
        <h2>{{ t('librefinance', 'Financial tasks on the Nextcloud dashboard') }}</h2>
        <p>{{ t('librefinance', 'Choose the workspaces whose overdue items, items due soon and payments awaiting your approval appear in the "Financial tasks" widget. Only you see your choice. Add the widget in the dashboard itself.') }}</p>
      </div>
      <div class="lf-header-actions">
        <NcButton variant="tertiary" :href="dashboardUrl">{{ t('librefinance', 'Open the dashboard') }}</NcButton>
      </div>
    </div>
    <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
    <NcNoteCard v-if="notice" type="success" role="status">{{ notice }}</NcNoteCard>
    <div v-if="settings" class="lf-dashboard-tasks">
      <NcCheckboxRadioSwitch v-for="space in settings.spaces" :key="space.spaceId" type="switch"
        :model-value="space.enabled" :disabled="busy"
        @update:model-value="save({ spaceId: space.spaceId, enabled: $event })">
        {{ space.name }}
      </NcCheckboxRadioSwitch>
      <LfSelect id="lf-dashboard-tasks-days" :model-value="settings.daysAhead" :options="daysAheadOptions()"
        :label="t('librefinance', 'Items due soon')" :disabled="busy" @update:model-value="save({ daysAhead: $event })" />
      <NcCheckboxRadioSwitch type="switch" :model-value="settings.showAmounts" :disabled="busy"
        @update:model-value="save({ showAmounts: $event })">
        {{ t('librefinance', 'Show amounts on the dashboard') }}
      </NcCheckboxRadioSwitch>
    </div>
  </section>
</template>

<style scoped>
.lf-dashboard-tasks { display: grid; gap: var(--default-grid-baseline); justify-items: start; }
</style>
