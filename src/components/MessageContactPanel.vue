<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, onMounted, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import LfSelect from './LfSelect.vue'
import { financeError } from '../services/api.js'
import { addressLabel, channelName, lastMessage } from '../messageChannels.js'

// Reminders in the person's messaging app. Not shown when the administrator allows no channel.
const w = inject('lfWorkspace')
const state = ref(null)
const channel = ref('')
const address = ref('')
const code = ref('')
const busy = ref(false)
const problem = ref('')
const contact = computed(() => state.value?.contact || null)
const options = computed(() => (state.value?.channels || []).map(value => ({ value, label: channelName(value) })))

async function send(method, path = '', data) {
  if (busy.value) return
  busy.value = true
  problem.value = ''
  try {
    state.value = await w.call(method, '/api/messages/contact' + path, data)
    channel.value = state.value.channels.includes(channel.value) ? channel.value : state.value.channels[0] || ''
    address.value = ''
    code.value = ''
  } catch (error) {
    problem.value = financeError(error)
  } finally {
    busy.value = false
  }
}
onMounted(() => send('GET'))
</script>

<template>
  <section v-if="state && (state.channels.length || contact)" class="lf-surface" data-testid="message-contact" :aria-busy="busy">
    <div class="lf-section-heading">
      <div>
        <h2>{{ t('librefinance', 'Reminders in a messaging app') }}</h2>
        <p>{{ t('librefinance', 'Also receive the due date reminders that you turned on above, at most one message a day for each workspace that allows it. The message has no names or amounts, only a link that asks for your Nextcloud access. The number or address that you use for login codes is not used unless you type it here.') }}</p>
      </div>
    </div>
    <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
    <form v-if="!contact" class="lf-dialog-form" @submit.prevent="send('PUT', '', { channel, address })">
      <LfSelect id="lf-message-channel" v-model="channel" :options="options" :label="t('librefinance', 'Where to receive')" :disabled="busy" />
      <NcTextField v-model="address" :label="addressLabel(channel)" maxlength="200" autocomplete="off" required />
      <p class="lf-muted">{{ t('librefinance', 'By sending the code, you agree to receive reminders at this address. The messaging service sees the address and the text of the message. You can stop at any time.') }}</p>
      <div><NcButton type="submit" variant="primary" :disabled="busy || !address.trim()">{{ t('librefinance', 'Agree and send code') }}</NcButton></div>
    </form>
    <form v-else-if="!contact.confirmed" class="lf-dialog-form" @submit.prevent="send('POST', '/confirm', { code })">
      <p>{{ t('librefinance', 'Type the code sent to {address} by {channel}. It is valid for 10 minutes.', { address: contact.address, channel: channelName(contact.channel) }) }}</p>
      <NcTextField v-model="code" :label="t('librefinance', 'Code')" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required />
      <div class="lf-form-actions">
        <NcButton variant="tertiary" :disabled="busy" @click="send('DELETE')">{{ t('librefinance', 'Use another address') }}</NcButton>
        <NcButton type="submit" variant="primary" :disabled="busy || !/^\d{6}$/.test(code.trim())">{{ t('librefinance', 'Confirm') }}</NcButton>
      </div>
    </form>
    <template v-else>
      <p>{{ t('librefinance', 'Reminders go to {address} by {channel}.', { address: contact.address, channel: channelName(contact.channel) }) }}</p>
      <NcNoteCard v-if="!contact.working" type="warning">{{ t('librefinance', 'This channel is unavailable now, so no message is sent. Your reminders continue in the Nextcloud notifications.') }}</NcNoteCard>
      <p v-else-if="lastMessage(state.last)" class="lf-muted">{{ lastMessage(state.last) }}</p>
      <NcButton variant="secondary" :disabled="busy" @click="send('DELETE')">{{ t('librefinance', 'Stop messages and delete the address') }}</NcButton>
    </template>
  </section>
</template>
