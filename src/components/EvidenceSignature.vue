<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, ref, watch } from 'vue'
import { getCurrentUser } from '@nextcloud/auth'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { financeApi, financeError } from '../services/api.js'
import { cancelRequest, readRequest, refusal, requestSignatures, signer, wasRefused } from '../services/libresign.js'

// The signature request of one linked file. The status is always the answer of LibreSign: nothing
// here says that a document is signed on its own.
const props = defineProps({
  spaceId: { type: Number, required: true },
  file: { type: Object, required: true },
  request: { type: Object, default: null },
  available: { type: Boolean, default: false },
  canRequest: { type: Boolean, default: false },
})
const emit = defineEmits(['changed'])
const w = inject('lfWorkspace', null)
const self = getCurrentUser()?.uid || ''
const people = computed(() => (w?.members?.value || []).map(member => ({ uid: member.uid, name: member.displayName || member.display_name || member.uid })))
const found = ref(undefined)
const busy = ref(false)
const problem = ref('')
const notice = ref('')
const open = ref(false)
const cancelling = ref(false)
const name = ref('')
const chosen = ref([])
const emails = ref('')
const addresses = computed(() => [...new Set(emails.value.split(/[\s,;]+/).filter(Boolean))])
const ready = computed(() => name.value.trim() && (chosen.value.length || addresses.value.length)
  && addresses.value.every(address => /^[^@\s]+@[^@\s]+$/.test(address)))
const api = (method, suffix = '', data) => financeApi('librefinance', props.spaceId, '/signatures' + suffix, method, data)
let sequence = 0

async function load() {
  const token = ++sequence
  found.value = undefined
  if (!props.available || !props.request?.requestId) return
  try {
    const result = await readRequest(props.request)
    if (token === sequence) found.value = result
  } catch {
    if (token === sequence) problem.value = t('librefinance', 'LibreSign did not answer. The status is not known now.')
  }
}
watch(() => [props.available, props.request?.requestId], load, { immediate: true })

function begin() {
  problem.value = ''
  name.value = t('librefinance', 'Document to sign')
  chosen.value = []
  emails.value = ''
  open.value = true
}
async function send() {
  busy.value = true
  problem.value = ''
  notice.value = ''
  let reserved = null
  try {
    reserved = await api('POST', '', { evidenceId: props.file.evidenceId })
    const result = await requestSignatures({ fileId: props.file.fileId, name: name.value.trim(), self,
      signers: [...chosen.value.map(uid => signer({ uid })), ...addresses.value.map(email => signer({ email }))] })
    await api('PUT', '/' + reserved.id, { requestId: result.requestId })
    open.value = false
    if (result.found) notice.value = t('librefinance', 'You already had an open request for this file in LibreSign. It is shown here, and no other request was sent.')
    emit('changed')
  } catch (error) {
    if (reserved && wasRefused(error) && error.config?.url?.includes('/apps/libresign/')) {
      await api('DELETE', '/' + reserved.id).catch(() => {})
      problem.value = [t('librefinance', 'LibreSign did not accept the request.'), refusal(error)].filter(Boolean).join(' ')
    } else if (reserved) {
      problem.value = t('librefinance', 'There was no answer. Try again: a request that was already sent is not repeated.')
    } else {
      const code = error?.response?.data?.error
      problem.value = code === 'signature_already_requested' ? t('librefinance', 'This file already has a signature request.')
        : code === 'signature_file_unavailable' ? t('librefinance', 'The file changed after it was linked. Link its current version first.') : financeError(error)
      if (code) emit('changed')
    }
  } finally {
    busy.value = false
  }
}
async function run(work) {
  busy.value = true
  problem.value = ''
  try {
    await work()
    cancelling.value = false
    emit('changed')
  } catch (error) {
    problem.value = error?.config?.url?.includes('/apps/libresign/')
      ? [t('librefinance', 'LibreSign did not cancel the request.'), refusal(error)].filter(Boolean).join(' ') : financeError(error)
  } finally {
    busy.value = false
  }
}
const cancel = () => run(async () => {
  await cancelRequest(props.request.requestId)
  await api('DELETE', '/' + props.request.id)
})
const forget = () => run(() => api('DELETE', '/' + props.request.id))
const toggle = (uid, on) => { chosen.value = on ? [...chosen.value, uid] : chosen.value.filter(item => item !== uid) }
</script>

<template>
  <div v-if="request || (available && canRequest)" class="lf-signature" data-testid="evidence-signature" :aria-busy="busy">
    <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
    <NcNoteCard v-if="notice" type="info" role="status">{{ notice }}</NcNoteCard>
    <NcNoteCard v-if="request?.requestId && request.changed" type="warning">
      {{ t('librefinance', 'The file changed after the signature request. What is signed may not be the linked version.') }}
    </NcNoteCard>
    <template v-if="request?.requestId">
      <p v-if="!available">{{ t('librefinance', 'This file has a signature request, but LibreSign is not available to you.') }}</p>
      <template v-else-if="found">
        <p><strong>{{ t('librefinance', 'Status in LibreSign: {status}', { status: found.status }, undefined, { escape: false }) }}</strong></p>
        <ul class="lf-detail-list">
          <li v-for="person in found.signers" :key="person.id">{{ person.name }}: {{ person.status }}<template v-if="person.comment"> ({{ person.comment }})</template></li>
        </ul>
        <p v-if="found.signed" class="lf-muted">{{ t('librefinance', 'LibreSign saved the signed file next to the original. To keep it in this record, choose it in Files above.') }}</p>
        <template v-if="found.open && found.requestedBy === self">
          <NcButton v-if="!cancelling" variant="tertiary" size="small" :disabled="busy" @click="cancelling = true">{{ t('librefinance', 'Cancel signature request') }}</NcButton>
          <div v-else>
            <p>{{ t('librefinance', 'The signers can no longer sign, and LibreSign deletes the request with the signatures it already has. The file stays.') }}</p>
            <div class="lf-form-actions">
              <NcButton variant="tertiary" :disabled="busy" @click="cancelling = false">{{ t('librefinance', 'Keep request') }}</NcButton>
              <NcButton variant="error" :disabled="busy" @click="cancel">{{ t('librefinance', 'Cancel and delete') }}</NcButton>
            </div>
          </div>
        </template>
      </template>
      <template v-else-if="found === null">
        <p>{{ request.mine ? t('librefinance', 'This request is no longer in LibreSign.')
          : t('librefinance', 'Signatures were requested for this file. LibreSign shows the request only to who made it and to the signers.') }}</p>
        <NcButton v-if="request.removable" variant="tertiary" size="small" :disabled="busy" @click="forget">{{ t('librefinance', 'Remove from this record') }}</NcButton>
      </template>
    </template>
    <p v-else-if="request && !request.mine">{{ t('librefinance', 'Another person is requesting signatures for this file.') }}</p>
    <NcButton v-else-if="available && canRequest && !open" variant="tertiary" size="small" @click="begin">
      {{ request ? t('librefinance', 'Finish the signature request') : t('librefinance', 'Request signatures') }}
    </NcButton>
    <form v-if="open && !request?.requestId" @submit.prevent="send">
      <NcTextField v-model="name" :label="t('librefinance', 'Name of the document')" maxlength="200" required />
      <fieldset v-if="people.length">
        <legend>{{ t('librefinance', 'Members who sign') }}</legend>
        <NcCheckboxRadioSwitch v-for="person in people" :key="person.uid" :model-value="chosen.includes(person.uid)" :disabled="busy"
          @update:model-value="toggle(person.uid, $event)">{{ person.name }}</NcCheckboxRadioSwitch>
      </fieldset>
      <NcTextField v-model="emails" :label="t('librefinance', 'E-mails of other signers, separated by commas')" />
      <p class="lf-muted">{{ t('librefinance', 'LibreSign sends the invitations and the file to the signers. The deadline is the one set in LibreSign, and an expired request still appears there as waiting.') }}</p>
      <div class="lf-form-actions">
        <NcButton variant="tertiary" :disabled="busy" @click="open = false">{{ t('librefinance', 'Cancel') }}</NcButton>
        <NcButton type="submit" variant="primary" :disabled="busy || !ready">{{ t('librefinance', 'Send request') }}</NcButton>
      </div>
    </form>
  </div>
</template>

<style scoped>
.lf-signature, .lf-signature form { display: grid; justify-items: start; gap: calc(2 * var(--default-grid-baseline)); }
.lf-signature form > * { width: 100%; }
</style>
