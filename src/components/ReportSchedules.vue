<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, ref, watch } from 'vue'
import { n, t } from '@nextcloud/l10n'
import { getCurrentUser } from '@nextcloud/auth'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import LfSelect from './LfSelect.vue'
import { formatLedgerDate } from '../date.js'
import { financeApi, financeError } from '../services/api.js'
import { deliveryProblem, hasProblem, scheduleReason } from '../reportSchedules.js'

// Weekly or monthly delivery of one saved report, for managers.
const props = defineProps({ spaceId: { type: Number, required: true }, reportId: { type: Number, required: true } })
const w = inject('lfWorkspace')
const all = ref([])
const timeZone = ref('')
const open = ref(false)
const busy = ref(false)
const problem = ref('')
const frequency = ref('monthly')
const channel = ref('email')
const recipients = ref([])
const schedules = computed(() => all.value.filter(item => item.reportId === props.reportId))
const people = computed(() => w.members.value.map(member => ({ uid: member.uid,
  name: member.displayName || member.display_name || member.uid })))
const frequencies = [
  { value: 'weekly', label: t('librefinance', 'Every Monday, for the week that ended') },
  { value: 'monthly', label: t('librefinance', 'On the first day of the month, for the month that ended') },
]
const channels = [
  { value: 'email', label: t('librefinance', 'E-mail with a link, without amounts') },
  { value: 'files', label: t('librefinance', 'CSV file in my Nextcloud Files') },
]
let sequence = 0

async function load() {
  const token = ++sequence
  try {
    const data = await financeApi('librefinance_reports', props.spaceId, '/report-schedules')
    if (token !== sequence) return
    all.value = data.schedules
    timeZone.value = data.timeZone
    problem.value = ''
  } catch (error) {
    if (token === sequence) { all.value = []; problem.value = financeError(error) }
  }
}
watch(() => props.spaceId, load, { immediate: true })

async function change(work) {
  if (busy.value) return
  busy.value = true
  problem.value = ''
  try {
    await work()
    await load()
  } catch (error) {
    problem.value = financeError(error)
  } finally {
    busy.value = false
  }
}
function start() {
  problem.value = ''
  recipients.value = [getCurrentUser()?.uid].filter(Boolean)
  open.value = true
}
const create = () => change(async () => {
  await financeApi('librefinance_reports', props.spaceId, '/report-schedules', 'POST', { reportId: props.reportId,
    frequency: frequency.value, channel: channel.value, recipients: channel.value === 'email' ? recipients.value : [] })
  open.value = false
})
const remove = id => change(() => financeApi('librefinance_reports', props.spaceId, '/report-schedules/' + id, 'DELETE'))
const summary = item => item.channel === 'files'
  ? t('librefinance', 'CSV file in the Files of {name}', { name: item.recipients[0].displayName }, { escape: false, sanitize: false })
  : n('librefinance', 'E-mail to %n person', 'E-mail to %n people', item.recipients.length)
</script>

<template>
  <section class="lf-report-schedules" data-testid="report-schedules" :aria-label="t('librefinance', 'Scheduled deliveries')">
    <NcNoteCard v-if="problem && !open" type="error">{{ problem }}</NcNoteCard>
    <ul v-if="schedules.length">
      <li v-for="item in schedules" :key="item.id">
        <NcNoteCard :type="hasProblem(item) ? 'warning' : 'info'">
          <strong>{{ item.frequency === 'weekly' ? t('librefinance', 'Every week') : t('librefinance', 'Every month') }}</strong>
          · {{ summary(item) }}
          <p v-if="item.stoppedReason">{{ t('librefinance', 'Stopped: {reason}. Remove this schedule and create another one if you still need it.', { reason: scheduleReason(item.stoppedReason) }) }}</p>
          <p v-else>{{ t('librefinance', 'Next: {date} ({zone})', { date: formatLedgerDate(item.nextOn), zone: timeZone }, { escape: false, sanitize: false }) }}</p>
          <p v-for="person in item.recipients.filter(p => deliveryProblem(p.last))" :key="person.uid" data-delivery-problem>
            {{ t('librefinance', 'Not delivered to {name} for {from} to {through}: {reason}.', { name: person.displayName,
              from: formatLedgerDate(person.last.from), through: formatLedgerDate(person.last.through), reason: deliveryProblem(person.last) }, { escape: false, sanitize: false }) }}</p>
          <NcButton variant="tertiary" :disabled="busy" @click="remove(item.id)">{{ t('librefinance', 'Remove schedule') }}</NcButton>
        </NcNoteCard>
      </li>
    </ul>
    <NcButton variant="secondary" :disabled="busy" @click="start">{{ t('librefinance', 'Schedule delivery') }}</NcButton>

    <NcDialog :open="open" :name="t('librefinance', 'Schedule delivery')" content-classes="lf-finance-dialog-content"
      size="normal" @update:open="open=$event">
      <form class="lf-dialog-form" @submit.prevent="create">
        <LfSelect id="lf-schedule-frequency" v-model="frequency" :label="t('librefinance', 'When')" :options="frequencies" />
        <LfSelect id="lf-schedule-channel" v-model="channel" :label="t('librefinance', 'How')" :options="channels" />
        <fieldset v-if="channel === 'email'" class="lf-schedule-people">
          <legend>{{ t('librefinance', 'Who receives it') }}</legend>
          <NcCheckboxRadioSwitch v-for="person in people" :key="person.uid" v-model="recipients" type="checkbox"
            name="lf-schedule-recipient" :value="person.uid">{{ person.name }}</NcCheckboxRadioSwitch>
        </fieldset>
        <p class="lf-muted">{{ t('librefinance', 'Each delivery covers the last complete week or month, in the time zone {zone}, instead of the dates saved in the report. Access is checked again every time: who left the workspace receives nothing.', { zone: timeZone }) }}</p>
        <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="open=false">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton variant="primary" type="submit" :disabled="busy || (channel === 'email' && !recipients.length)">{{ t('librefinance', 'Schedule') }}</NcButton>
        </div>
      </form>
    </NcDialog>
  </section>
</template>

<style scoped>
.lf-report-schedules ul { list-style: none; margin: 0; padding: 0; }
.lf-schedule-people { border: 0; margin: 0; padding: 0; }
.lf-schedule-people legend { font-weight: bold; }
</style>
