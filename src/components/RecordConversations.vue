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
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { formatInstant } from '../date.js'
import { financeApi, financeError } from '../services/api.js'
import { otherPeople } from '../recordLinks.js'

// The link of one record, and the Talk conversations about it. Works without Talk: only the link is shown.
const props = defineProps({ spaceId: { type: Number, required: true }, record: { type: String, required: true } })
const w = inject('lfWorkspace')
const state = ref(null)
const busy = ref(false)
const problem = ref('')
const copied = ref(false)
const choosing = ref(false)
const chosen = ref([])
const people = computed(() => otherPeople(w.members.value, getCurrentUser()?.uid))
const path = computed(() => '/records/' + props.record + '/conversations')
let sequence = 0

async function send(method, suffix = '', data) {
  const token = ++sequence
  busy.value = true
  problem.value = ''
  try {
    const result = await financeApi('librefinance', props.spaceId, path.value + suffix, method, data)
    if (token === sequence) { state.value = result; choosing.value = false; chosen.value = [] }
  } catch (error) {
    if (token === sequence) problem.value = talkProblem(error)
  } finally {
    if (token === sequence) busy.value = false
  }
}
function talkProblem(error) {
  const code = error?.response?.data?.error
  if (code === 'invalid_conversation_people') return t('librefinance', 'One of the chosen people has no access to this record.')
  if (code === 'talk_unavailable') return t('librefinance', 'You cannot start conversations in Talk.')
  return financeError(error)
}
watch(() => [props.spaceId, props.record], () => { state.value = null; copied.value = false; send('GET') }, { immediate: true })
const toggle = (uid, on) => { chosen.value = on ? [...chosen.value, uid] : chosen.value.filter(item => item !== uid) }
async function copy() {
  try {
    await navigator.clipboard.writeText(state.value.url)
    copied.value = true
  } catch {
    problem.value = t('librefinance', 'Could not copy. The link is: {url}', { url: state.value.url }, { escape: false, sanitize: false })
  }
}
</script>

<template>
  <div class="lf-record-links" data-testid="record-conversations" :aria-busy="busy">
    <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
    <template v-if="state">
      <p class="lf-muted">{{ t('librefinance', 'The link opens this record only for people with access to the workspace. In Talk they see its number, status and due date.') }}</p>
      <NcButton variant="secondary" @click="copy">{{ t('librefinance', 'Copy link') }}</NcButton>
      <p role="status" class="lf-muted">{{ copied ? t('librefinance', 'Link copied') : '' }}</p>
      <ul v-if="state.conversations.length" class="lf-detail-list">
        <li v-for="item in state.conversations" :key="item.id">
          <a :href="item.url">{{ t('librefinance', 'Open conversation in Talk') }}</a>
          <span class="lf-muted">{{ n('librefinance', '%n person, started by {user} on {date}', '%n people, started by {user} on {date}', item.people, { user: item.createdBy, date: formatInstant(item.createdAt) }, { escape: false, sanitize: false }) }}</span>
          <NcButton v-if="item.mine" variant="tertiary" :disabled="busy" @click="send('DELETE', '/' + item.id)">{{ t('librefinance', 'Remove link') }}</NcButton>
        </li>
      </ul>
      <template v-if="state.canStart">
        <form v-if="choosing" @submit.prevent="send('POST', '', { people: chosen })">
          <fieldset>
            <legend>{{ t('librefinance', 'Who takes part') }}</legend>
            <NcCheckboxRadioSwitch v-for="person in people" :key="person.uid" :model-value="chosen.includes(person.uid)" :disabled="busy"
              @update:model-value="toggle(person.uid, $event)">{{ person.name }}</NcCheckboxRadioSwitch>
          </fieldset>
          <NcNoteCard type="info">{{ t('librefinance', 'Everyone becomes a moderator and can add other people in Talk. A person who loses access to the workspace stays in the conversation until someone removes them there.') }}</NcNoteCard>
          <div class="lf-form-actions">
            <NcButton variant="tertiary" @click="choosing = false">{{ t('librefinance', 'Cancel') }}</NcButton>
            <NcButton type="submit" variant="primary" :disabled="busy || !chosen.length">{{ t('librefinance', 'Start conversation') }}</NcButton>
          </div>
        </form>
        <NcButton v-else-if="people.length" variant="secondary" :disabled="busy" @click="choosing = true">{{ t('librefinance', 'Start a conversation in Talk') }}</NcButton>
        <p v-else class="lf-muted">{{ t('librefinance', 'To start a conversation in Talk, first share the workspace with someone.') }}</p>
      </template>
    </template>
  </div>
</template>

<style scoped>
.lf-record-links { display: grid; gap: calc(2 * var(--default-grid-baseline)); justify-items: start; padding-block: calc(2 * var(--default-grid-baseline)); }
.lf-record-links form { display: grid; gap: calc(2 * var(--default-grid-baseline)); width: 100%; }
</style>
