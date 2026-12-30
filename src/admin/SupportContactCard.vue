<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { onMounted, ref } from 'vue'
import axios from '@nextcloud/axios'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'

const EMPTY = { name: '', url: '', email: '', phone: '', notes: '' }
const contact = ref({ ...EMPTY })
const busy = ref(true)
const notice = ref('')
const problem = ref('')

onMounted(async () => {
  try {
    const { data } = await axios.get(generateUrl('/apps/librefinance/api/about'))
    contact.value = { ...EMPTY, ...data.support }
  } catch {
    problem.value = t('librefinance', 'Could not load the support contact.')
  } finally {
    busy.value = false
  }
})

async function save() {
  busy.value = true
  notice.value = ''
  problem.value = ''
  try {
    const { data } = await axios.put(generateUrl('/apps/librefinance/api/about/support'), contact.value)
    contact.value = { ...EMPTY, ...data.support }
    notice.value = data.support ? t('librefinance', 'Support contact saved.') : t('librefinance', 'Support contact removed.')
  } catch (error) {
    problem.value = error.response?.data?.error === 'invalid_support_contact'
      ? t('librefinance', 'Enter a name and at least one valid way to get help. The page must start with http:// or https://.')
      : t('librefinance', 'Could not save the support contact.')
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="lf-admin-card" data-testid="support-contact">
    <h3>{{ t('librefinance', 'Support in your organization') }}</h3>
    <p>{{ t('librefinance', 'Shown first on the "About and help" page of every user. Leave all fields empty to remove it.') }}</p>
    <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
    <NcNoteCard v-if="notice" type="success" role="status">{{ notice }}</NcNoteCard>
    <form @submit.prevent="save">
      <NcTextField v-model="contact.name" :label="t('librefinance', 'Who answers')" maxlength="120" />
      <NcTextField v-model="contact.url" type="url" :label="t('librefinance', 'Support page')" maxlength="500" />
      <NcTextField v-model="contact.email" type="email" :label="t('librefinance', 'E-mail')" maxlength="254" />
      <NcTextField v-model="contact.phone" type="tel" :label="t('librefinance', 'Telephone')" maxlength="40" />
      <NcTextArea v-model="contact.notes" :label="t('librefinance', 'Opening hours or instructions')" maxlength="500" />
      <NcButton type="submit" variant="primary" :disabled="busy">{{ t('librefinance', 'Save') }}</NcButton>
    </form>
  </div>
</template>
