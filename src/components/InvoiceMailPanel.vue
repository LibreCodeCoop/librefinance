<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { inject, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import LfSelect from './LfSelect.vue'
import { DOCUMENT_LANGUAGES } from '../customerDocuments.js'
import { formatInstant } from '../date.js'
import { newChargeKey } from '../services/api.js'
import { holdInvoiceReminders, listInvoiceMails, mailError, mailKindLabel, mailReason, mailStatusLabel, pauseContactReminders,
  previewInvoiceMail, sendInvoiceMail } from '../customerMails.js'

const props = defineProps({
  invoice: { type: Object, required: true },
})
const { activeId, writable } = inject('lfWorkspace')
const state = ref(null)
const preview = ref(null)
const kind = ref('invoice')
const language = ref('')
const problem = ref('')
const notice = ref('')
const busy = ref(false)
let requestKey = ''
let generation = 0
let alive = true
const kinds = ['invoice', 'before', 'after'].map(value => ({ value, label: mailKindLabel(value) }))

async function run(task) {
  if (busy.value) return
  const token = ++generation
  const current = () => alive && token === generation
  busy.value = true
  problem.value = ''
  notice.value = ''
  try {
    await task(Number(activeId.value), current)
  } catch (cause) {
    if (current()) problem.value = mailError(cause)
  } finally {
    if (current()) busy.value = false
  }
}
async function read(space, current) {
  const data = await listInvoiceMails(space, props.invoice.id)
  if (current()) state.value = data
}
watch(() => [props.invoice.id, props.invoice.status], () => {
  busy.value = false
  preview.value = null
  run(read)
}, { immediate: true })
onBeforeUnmount(() => { alive = false })

const show = () => run(async (space, current) => {
  const data = await previewInvoiceMail(space, props.invoice.id, kind.value, language.value)
  if (!current()) return
  preview.value = data
  language.value = data.language
  requestKey = newChargeKey()
})
const changePreview = () => { if (preview.value) show() }
const send = () => run(async (space, current) => {
  const mail = await sendInvoiceMail(space, props.invoice.id, requestKey, language.value)
  if (!current()) return
  if (mail.status === 'sent') {
    preview.value = null
    notice.value = t('librefinance', 'Handed to the e-mail server. This does not mean that the customer read it.')
  } else {
    problem.value = mail.status === 'sending' ? mailStatusLabel('sending') : mailReason(mail.error)
    requestKey = newChargeKey()
  }
  await read(space, current)
})
const hold = reason => run(async (space, current) => {
  await holdInvoiceReminders(space, props.invoice.id, reason)
  await read(space, current)
})
const pause = paused => run(async (space, current) => {
  await pauseContactReminders(space, props.invoice.contact_id, paused)
  await read(space, current)
})
</script>

<template>
  <section class="lf-invoice-mail" data-testid="invoice-mail">
    <h4>{{ t('librefinance', 'E-mail to the customer') }}</h4>
    <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
    <NcNoteCard v-if="notice" type="success" role="status">{{ notice }}</NcNoteCard>
    <NcLoadingIcon v-if="busy && !state" :size="20" />
    <template v-if="state">
      <p class="lf-muted">{{ state.recipient
        ? t('librefinance', 'Goes only to the registered address: {address}', { address: state.recipient }, undefined, { escape: false, sanitize: false })
        : mailReason('mail_no_address') }}</p>
      <NcButton v-if="!preview" :disabled="busy" data-testid="invoice-mail-preview" @click="show">
        {{ t('librefinance', 'Preview message') }}
      </NcButton>
      <div v-else class="lf-invoice-mail__preview">
        <div class="lf-invoice-mail__choice">
          <LfSelect id="lf-invoice-mail-kind" v-model="kind" :label="t('librefinance', 'Message')" :options="kinds"
            @update:model-value="changePreview" />
          <LfSelect id="lf-invoice-mail-language" v-model="language" :label="t('librefinance', 'Document language')"
            :options="DOCUMENT_LANGUAGES" @update:model-value="changePreview" />
        </div>
        <NcNoteCard v-if="preview.problem" type="warning">{{ mailReason(preview.problem) }}</NcNoteCard>
        <strong data-testid="invoice-mail-subject">{{ preview.subject }}</strong>
        <p class="lf-invoice-mail__body" data-testid="invoice-mail-body">{{ preview.body }}</p>
        <p class="lf-muted">{{ preview.kind === 'invoice'
          ? t('librefinance', 'The PDF of the invoice goes attached.')
          : t('librefinance', 'Reminders are sent automatically, on the days approved in the settings.') }}</p>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="preview = null">{{ t('librefinance', 'Close') }}</NcButton>
          <NcButton v-if="writable && preview.kind === 'invoice'" variant="primary" :disabled="busy || Boolean(preview.problem)"
            data-testid="invoice-mail-send" @click="send">{{ t('librefinance', 'Send to the customer') }}</NcButton>
        </div>
      </div>
      <fieldset v-if="writable && ['issued', 'partially_paid'].includes(invoice.status)">
        <legend>{{ t('librefinance', 'Automatic reminders') }}
          <span v-if="!state.remindersEnabled" class="lf-muted">({{ t('librefinance', 'off in this workspace') }})</span></legend>
        <NcCheckboxRadioSwitch :model-value="state.hold === 'paused'" :disabled="busy"
          @update:model-value="hold($event ? 'paused' : null)">{{ t('librefinance', 'Pause for this invoice') }}</NcCheckboxRadioSwitch>
        <NcCheckboxRadioSwitch :model-value="state.hold === 'disputed'" :disabled="busy"
          @update:model-value="hold($event ? 'disputed' : null)">{{ t('librefinance', 'The customer disputes this invoice') }}</NcCheckboxRadioSwitch>
        <NcCheckboxRadioSwitch :model-value="state.contactPaused" :disabled="busy"
          @update:model-value="pause">{{ t('librefinance', 'Pause for every invoice of this customer') }}</NcCheckboxRadioSwitch>
      </fieldset>
      <ul v-if="state.mails.length" class="lf-detail-list">
        <li v-for="mail in state.mails" :key="mail.id" data-testid="invoice-mail-entry">
          <details>
            <summary>{{ formatInstant(mail.createdAt) }} · {{ mailKindLabel(mail.kind) }} · <strong>{{ mailStatusLabel(mail.status) }}</strong></summary>
            <p v-if="mail.error">{{ mailReason(mail.error) }}</p>
            <p v-if="mail.recipient" class="lf-muted">{{ mail.recipient }}</p>
            <p v-if="mail.subject"><strong>{{ mail.subject }}</strong></p>
            <p v-if="mail.body" class="lf-invoice-mail__body">{{ mail.body }}</p>
          </details>
        </li>
      </ul>
    </template>
  </section>
</template>

<style scoped>
.lf-invoice-mail__choice { display: flex; flex-wrap: wrap; gap: calc(var(--default-grid-baseline) * 2); }
.lf-invoice-mail__body { white-space: pre-wrap; overflow-wrap: anywhere; }
.lf-invoice-mail__preview { padding: calc(var(--default-grid-baseline) * 3); border: 1px solid var(--color-border); border-radius: var(--border-radius-large); }
</style>
