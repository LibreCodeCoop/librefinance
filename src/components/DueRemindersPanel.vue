<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { inject, onMounted, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import LfSelect from './LfSelect.vue'
import { financeError } from '../services/api.js'
import { daysBeforeOptions, dueReminderPayload, reminderKindOptions } from '../dueReminders.js'

// Reminders of open payables and receivables, off until this person turns them on.
const w = inject('lfWorkspace')
const reminders = ref([])
const loading = ref(false)
const busy = ref(false)
const problem = ref('')
const notice = ref('')

async function load() {
  loading.value = true
  try {
    reminders.value = (await w.call('GET', '/api/due-reminders')).reminders
  } catch (error) {
    problem.value = financeError(error)
  } finally {
    loading.value = false
  }
}

async function save(reminder, change) {
  if (busy.value) return
  busy.value = true
  problem.value = ''
  notice.value = ''
  let saved = reminder
  try {
    saved = await w.call('PUT', '/api/spaces/' + Number(reminder.spaceId) + '/due-reminders',
      dueReminderPayload(reminder, change))
    notice.value = t('librefinance', 'Reminders of {name} updated.', { name: reminder.name }, { escape: false, sanitize: false })
  } catch (error) {
    problem.value = financeError(error)
  } finally {
    // After a failure this shows again what is really saved.
    reminders.value = reminders.value.map(r => r.spaceId === reminder.spaceId ? { ...r, ...saved } : r)
    busy.value = false
  }
}

onMounted(load)
</script>

<template>
  <section class="lf-surface" data-testid="due-reminders" :aria-busy="loading || busy">
    <div class="lf-section-heading">
      <div>
        <h2>{{ t('librefinance', 'Due date reminders') }}</h2>
        <p>{{ t('librefinance', 'Get a Nextcloud notification before open payables and receivables are due, on the due date and when they become overdue. Only you see your choice.') }}</p>
      </div>
    </div>
    <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
    <NcNoteCard v-if="notice" type="success" role="status">{{ notice }}</NcNoteCard>
    <ul class="lf-due-reminders">
      <li v-for="r in reminders" :key="r.spaceId" role="group" :aria-label="r.name">
        <h3>{{ r.name }}</h3>
        <NcCheckboxRadioSwitch type="switch" :model-value="r.notifications" :disabled="busy"
          @update:model-value="save(r, { notifications: $event })">
          {{ t('librefinance', 'Notify me about due dates') }}
        </NcCheckboxRadioSwitch>
        <NcCheckboxRadioSwitch type="switch" :model-value="r.calendarAlarms" :disabled="busy"
          @update:model-value="save(r, { calendarAlarms: $event })">
          {{ t('librefinance', 'Add alarms to the due dates in my calendars') }}
        </NcCheckboxRadioSwitch>
        <template v-if="r.notifications || r.calendarAlarms">
          <p v-if="r.calendarAlarms" class="lf-muted">
            {{ r.notifications
              ? t('librefinance', 'With both on, you are reminded twice: by the notification and by the calendar. Calendar alarms show the name and amount of the item.')
              : t('librefinance', 'Alarms need the financial dates shown in your calendars, in the section above. They show the name and amount of the item.') }}
          </p>
          <div class="lf-due-reminder-options">
            <LfSelect :id="'lf-due-reminder-kinds-' + r.spaceId" :model-value="r.kinds" :options="reminderKindOptions()"
              :label="t('librefinance', 'Remind me about')" :disabled="busy" @update:model-value="save(r, { kinds: $event })" />
            <LfSelect :id="'lf-due-reminder-days-' + r.spaceId" :model-value="r.daysBefore" :options="daysBeforeOptions(r.daysBefore)"
              :label="t('librefinance', 'When to remind')" :disabled="busy" @update:model-value="save(r, { daysBefore: $event })" />
          </div>
          <NcCheckboxRadioSwitch v-if="r.notifications" type="switch" :model-value="r.showDetails" :disabled="busy"
            @update:model-value="save(r, { showDetails: $event })">
            {{ t('librefinance', 'Show names and amounts in the notification (they can appear on a locked screen)') }}
          </NcCheckboxRadioSwitch>
        </template>
      </li>
    </ul>
  </section>
</template>

<style scoped>
.lf-due-reminders { list-style: none; margin: 0; padding: 0; display: grid; gap: calc(4 * var(--default-grid-baseline)); }
.lf-due-reminders h3 { margin: 0; }
.lf-due-reminder-options { display: flex; flex-wrap: wrap; gap: calc(2 * var(--default-grid-baseline)); }
.lf-due-reminder-options > * { min-width: min(100%, 26rem); }
</style>
