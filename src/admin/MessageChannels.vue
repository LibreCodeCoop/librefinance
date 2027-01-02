<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { onMounted, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { financeError } from '../services/api.js'
import { CHANNELS, channelName } from '../messageChannels.js'

// Channels of Two-Factor Gateway that LibreFinance may use. None by default.
const url = generateUrl('/apps/librefinance/api/admin/messages')
const state = ref(null)
const busy = ref(false)
const problem = ref('')
const saved = ref(false)

async function run(request) {
  busy.value = true
  problem.value = ''
  saved.value = false
  try {
    const { data } = await request()
    state.value = { ...data }
    return true
  } catch (error) {
    problem.value = financeError(error)
    return false
  } finally {
    busy.value = false
  }
}
onMounted(() => run(() => axios.get(url)))
const toggle = (channel, on) => { state.value.channels = CHANNELS.filter(item => item === channel ? on : state.value.channels.includes(item)) }
async function save() {
  const { channels, templateName, templateLanguage } = state.value
  saved.value = await run(() => axios.put(url, { channels, templateName: templateName.trim(), templateLanguage: templateLanguage.trim() }))
}
</script>

<template>
  <div class="lf-admin-card" data-testid="message-channels">
    <h3>{{ t('librefinance', 'Reminders in messaging apps') }}</h3>
    <p>{{ t('librefinance', 'LibreFinance can send due date reminders through the channels that you configured in the Two-Factor Gateway app. Each workspace and each person must also turn them on.') }}</p>
    <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
    <NcNoteCard v-if="saved" type="success" role="status">{{ t('librefinance', 'Saved') }}</NcNoteCard>
    <NcNoteCard v-if="state && !state.installed" type="info">{{ t('librefinance', 'The Two-Factor Gateway app is not enabled. Everything else in LibreFinance works without it.') }}</NcNoteCard>
    <form v-else-if="state" @submit.prevent="save">
      <NcNoteCard type="warning">{{ t('librefinance', 'The provider may charge for each message. The same gateway sends the login codes: check the limits of your provider, so that reminders do not use the quota of the codes.') }}</NcNoteCard>
      <NcCheckboxRadioSwitch v-for="channel in CHANNELS" :key="channel" :model-value="state.channels.includes(channel)"
        :disabled="busy || (!state.ready.includes(channel) && !state.channels.includes(channel))" @update:model-value="toggle(channel, $event)">
        {{ state.ready.includes(channel) ? channelName(channel, true) : t('librefinance', '{channel} (not configured)', { channel: channelName(channel, true) }) }}
      </NcCheckboxRadioSwitch>
      <NcNoteCard v-if="state.channels.includes('gowhatsapp')" type="warning">{{ t('librefinance', 'WhatsApp Web automates an ordinary account. It is not an official interface: WhatsApp can block the number, and your login codes would stop too. WhatsApp Business is the official way.') }}</NcNoteCard>
      <template v-if="state.channels.includes('whatsappbusiness')">
        <p>{{ t('librefinance', 'WhatsApp Business only sends approved templates. Create a utility template whose only variable is the link, and type its name and language here.') }}</p>
        <NcTextField v-model="state.templateName" :label="t('librefinance', 'Template name')" maxlength="256" />
        <NcTextField v-model="state.templateLanguage" :label="t('librefinance', 'Template language, such as pt_BR')" maxlength="6" />
      </template>
      <div><NcButton type="submit" variant="primary" :disabled="busy">{{ t('librefinance', 'Save') }}</NcButton></div>
    </form>
  </div>
</template>
