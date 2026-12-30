<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import LfSelect from './LfSelect.vue'
import { DOCUMENT_LANGUAGES, reminderDays } from '../customerDocuments.js'
import { approveReminders, mailError, mailKindLabel, mailReason, readMailSettings, saveMailSettings } from '../customerMails.js'

const { activeId, manager } = inject('lfWorkspace')
const settings = ref(null)
const form = ref(null)
const language = ref('pt_BR')
const problem = ref('')
const notice = ref('')
const busy = ref(false)
let sequence = 0
const kinds = ['invoice', 'before', 'after']
const fields = ['customer', 'issuer', 'number', 'due_date', 'amount', 'total'].map(name => '{' + name + '}').join(' ')
const payload = () => ({ expectedVersion: settings.value.version, before: reminderDays(form.value.before), after: reminderDays(form.value.after),
  limitPerContact: Number(form.value.limitPerContact), templates: form.value.templates })
const pristine = ref('')
const changed = computed(() => form.value !== null && JSON.stringify(form.value) !== pristine.value)

function show(data) {
  settings.value = data
  form.value = { before: data.before.join(', '), after: data.after.join(', '), limitPerContact: String(data.limitPerContact),
    templates: JSON.parse(JSON.stringify(data.templates)) }
  pristine.value = JSON.stringify(form.value)
}
async function run(task, message = '') {
  if (busy.value) return
  const token = sequence
  busy.value = true
  problem.value = ''
  notice.value = ''
  try {
    const data = await task(Number(activeId.value))
    if (token !== sequence || !data) return
    show(data)
    notice.value = message
  } catch (cause) { if (token === sequence) problem.value = mailError(cause) } finally {
    if (token === sequence) busy.value = false
  }
}
watch(activeId, () => {
  sequence++
  busy.value = false
  form.value = null
  if (Number(activeId.value)) run(readMailSettings)
}, { immediate: true })
function save() {
  const data = payload()
  if (!data.before || !data.after) {
    problem.value = mailReason('invalid_reminder_days')
    return
  }
  run(space => saveMailSettings(space, data), t('librefinance', 'Messages saved. Automatic reminders are off until they are approved.'))
}
const approve = enabled => run(space => approveReminders(space, enabled, settings.value.version),
  enabled ? t('librefinance', 'Automatic reminders are on.') : t('librefinance', 'Automatic reminders are off.'))
</script>

<template>
  <div data-testid="mail-settings">
    <div class="lf-section-heading"><div><h2>{{ t('librefinance', 'E-mails to customers') }}</h2>
      <p>{{ t('librefinance', 'Messages go through the e-mail server of this Nextcloud, only to the address registered for each customer.') }}</p></div></div>
    <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
    <NcNoteCard v-if="notice" type="success" role="status">{{ notice }}</NcNoteCard>
    <form v-if="form" class="lf-dialog-form" @submit.prevent="save">
      <h3>{{ t('librefinance', 'Automatic reminders') }}</h3>
      <div class="lf-form-grid">
        <NcTextField v-model="form.before" :label="t('librefinance', 'Days before the due date')" :disabled="!manager" maxlength="40"
          :helper-text="t('librefinance', 'Separate with commas; 0 is the due date.')" />
        <NcTextField v-model="form.after" :label="t('librefinance', 'Days after the due date')" :disabled="!manager" maxlength="40"
          :helper-text="t('librefinance', 'Separate with commas.')" />
        <NcTextField v-model="form.limitPerContact" type="number" min="1" max="20" :disabled="!manager"
          :label="t('librefinance', 'Most reminders to one customer in seven days')" />
      </div>
      <p data-testid="reminder-state">{{ settings.enabled
        ? t('librefinance', 'On, approved by {user}. Paid, cancelled, paused and disputed invoices get no reminder.', { user: settings.approvedBy }, undefined, { escape: false, sanitize: false })
        : t('librefinance', 'Off. Nothing is sent by itself.') }}</p>
      <h3>{{ t('librefinance', 'Messages') }}</h3>
      <LfSelect id="lf-mail-language" v-model="language" :label="t('librefinance', 'Language')" :options="DOCUMENT_LANGUAGES" />
      <p class="lf-muted">{{ t('librefinance', 'Fields you can use: {fields}. An empty text takes the original back. How to pay is added at the end.', { fields }, undefined, { escape: false, sanitize: false }) }}</p>
      <template v-for="kind in kinds" :key="language + kind">
        <h4>{{ mailKindLabel(kind) }}</h4>
        <NcTextField v-model="form.templates[language][kind].subject" :label="t('librefinance', 'Subject')" maxlength="150" :disabled="!manager" />
        <NcTextArea v-model="form.templates[language][kind].body" :label="t('librefinance', 'Text')" maxlength="4000" rows="6" :disabled="!manager" />
      </template>
      <div v-if="manager" class="lf-form-actions">
        <NcButton v-if="settings.enabled" variant="secondary" :disabled="busy" @click="approve(false)">
          {{ t('librefinance', 'Turn reminders off') }}</NcButton>
        <NcButton v-else-if="settings.version > 0" variant="secondary" :disabled="busy || changed" @click="approve(true)">
          {{ t('librefinance', 'Approve automatic reminders') }}</NcButton>
        <NcButton variant="primary" type="submit" :disabled="busy">{{ t('librefinance', 'Save') }}</NcButton>
      </div>
    </form>
  </div>
</template>
