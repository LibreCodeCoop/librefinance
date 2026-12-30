<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, ref, watch } from 'vue'
import { n, t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import LfSelect from './LfSelect.vue'
import { financeApi, financeError } from '../services/api.js'
import { boards, cardFromUrl, cardPage, createCard, readCard, stacks } from '../services/deck.js'

// Deck cards of one record. Nothing is shown when the person cannot use Deck and no card is linked.
const props = defineProps({ spaceId: { type: Number, required: true }, record: { type: String, required: true } })
const w = inject('lfWorkspace')
const state = ref(null)
const cards = ref([])
const hidden = computed(() => cards.value.filter(card => !card.data))
const busy = ref(false)
const problem = ref('')
const notice = ref('')
const mode = ref('')
const boardOptions = ref([])
const stackOptions = ref([])
const boardId = ref(0)
const stackId = ref(0)
const title = ref('')
const dueOn = ref('')
const assignTo = ref('')
const address = ref('')
const people = computed(() => [{ value: '', label: t('librefinance', 'Nobody') },
  ...w.members.value.map(member => ({ value: member.uid, label: member.displayName || member.display_name || member.uid }))])
let sequence = 0

const api = (method, suffix = '', data) => financeApi('librefinance', props.spaceId, '/records/' + props.record + '/cards' + suffix, method, data)
async function show(result, token) {
  const read = result.available
    ? await Promise.all(result.cards.map(async card => ({ ...card, data: await readCard(card) }))) : result.cards.map(card => ({ ...card, data: null }))
  if (token !== sequence) return
  state.value = result
  cards.value = read
}
async function run(work) {
  const token = ++sequence
  busy.value = true
  problem.value = ''
  notice.value = ''
  try {
    await work(token)
  } catch (error) {
    if (token === sequence) problem.value = error?.config?.url?.includes('/apps/deck/')
      ? t('librefinance', 'Deck did not accept the request. Nothing changed in LibreFinance. You can try again.') : financeError(error)
  } finally {
    if (token === sequence) busy.value = false
  }
}
watch(() => [props.spaceId, props.record], () => {
  state.value = null
  cards.value = []
  mode.value = ''
  run(async token => show(await api('GET'), token))
}, { immediate: true })

const openCreate = () => run(async token => {
  const found = await boards()
  if (token !== sequence) return
  boardOptions.value = found.map(board => ({ value: board.id, label: board.title }))
  boardId.value = found[0]?.id || 0
  // Only the type: people of the board may have no access to the workspace.
  title.value = props.record.startsWith('invoice-') ? t('librefinance', 'Invoice to follow up') : t('librefinance', 'Financial item to follow up')
  dueOn.value = ''
  assignTo.value = ''
  mode.value = 'create'
})
watch(boardId, async id => {
  stackOptions.value = []
  stackId.value = 0
  if (!id) return
  try {
    const found = await stacks(id)
    if (id !== boardId.value) return
    stackOptions.value = found.map(stack => ({ value: stack.id, label: stack.title }))
    stackId.value = found[0]?.id || 0
  } catch {
    problem.value = t('librefinance', 'The lists of this board could not be read.')
  }
})
const create = () => run(async token => {
  const card = await createCard({ boardId: boardId.value, stackId: stackId.value, title: title.value.trim(), dueOn: dueOn.value,
    assignTo: assignTo.value, url: state.value.url, linkedCardIds: state.value.cards.map(item => item.cardId) })
  await show(await api('POST', '', { boardId: card.boardId, stackId: card.stackId, cardId: card.cardId }), token)
  mode.value = ''
  notice.value = card.found ? t('librefinance', 'This board already had a card with the link of this record. It was linked, and no other card was created.')
    : card.assigned === false ? t('librefinance', 'The card was created, but Deck did not accept the assignee. That person may not have access to the board.') : ''
})
const link = () => run(async token => {
  const wanted = cardFromUrl(address.value)
  const stack = wanted && (await stacks(wanted.boardId)).find(item => item.cards.some(card => Number(card.id) === wanted.cardId))
  if (!stack) {
    problem.value = t('librefinance', 'Paste the address of a card that you can open in Deck.')
    return
  }
  await show(await api('POST', '', { ...wanted, stackId: stack.id }), token)
  address.value = ''
  mode.value = ''
})
const unlink = card => run(async token => show(await api('DELETE', '/' + card.id), token))
</script>

<template>
  <div v-if="problem || state?.available || cards.length" class="lf-record-cards" data-testid="record-cards" :aria-busy="busy">
    <h4>{{ t('librefinance', 'Deck cards') }}</h4>
    <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
    <NcNoteCard v-if="notice" type="info" role="status">{{ notice }}</NcNoteCard>
    <ul v-if="cards.length > hidden.length" class="lf-detail-list">
      <template v-for="card in cards" :key="card.id">
        <li v-if="card.data">
          <a :href="cardPage(card)">{{ card.data.title }}</a>
          <span class="lf-muted">{{ card.data.archived ? t('librefinance', 'Archived') : card.data.done ? t('librefinance', 'Done') : t('librefinance', 'To do') }}</span>
          <NcButton v-if="card.removable" variant="tertiary" :disabled="busy" @click="unlink(card)">{{ t('librefinance', 'Remove link') }}</NcButton>
        </li>
      </template>
    </ul>
    <p v-if="state && !state.available && cards.length" class="lf-muted">{{ t('librefinance', 'There are linked cards, but Deck is not available to you.') }}</p>
    <div v-else-if="hidden.length" class="lf-muted">
      {{ n('librefinance', '%n linked card was deleted or is on a board that you cannot open.', '%n linked cards were deleted or are on boards that you cannot open.', hidden.length) }}
      <NcButton v-if="hidden.some(card => card.removable)" variant="tertiary" :disabled="busy"
        @click="unlink(hidden.find(card => card.removable))">{{ t('librefinance', 'Remove one of these links') }}</NcButton>
    </div>
    <template v-if="state?.available">
      <div v-if="!mode" class="lf-record-cards-actions">
        <NcButton variant="secondary" :disabled="busy" @click="openCreate">{{ t('librefinance', 'Create a card in Deck') }}</NcButton>
        <NcButton variant="tertiary" :disabled="busy" @click="mode = 'link'">{{ t('librefinance', 'Link an existing card') }}</NcButton>
      </div>
      <form v-else-if="mode === 'create'" @submit.prevent="create">
        <p v-if="!boardOptions.length">{{ t('librefinance', 'You have no board in Deck where you can create cards.') }}</p>
        <template v-else>
          <LfSelect id="lf-card-board" v-model="boardId" :options="boardOptions" :label="t('librefinance', 'Board')" :disabled="busy" />
          <LfSelect id="lf-card-stack" v-model="stackId" :options="stackOptions" :label="t('librefinance', 'List')" :disabled="busy" />
          <NcTextField v-model="title" :label="t('librefinance', 'Title')" maxlength="255" required />
          <NcNoteCard type="warning">{{ t('librefinance', 'Everyone on the board reads the title, also people without access to this workspace. Do not write amounts or names in it. The link in the card opens only for those with access.') }}</NcNoteCard>
          <NcTextField v-model="dueOn" type="date" :label="t('librefinance', 'Due date of the card (optional)')" />
          <LfSelect id="lf-card-person" v-model="assignTo" :options="people" :label="t('librefinance', 'Assign to')" :disabled="busy" />
        </template>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" :disabled="busy" @click="mode = ''">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton v-if="boardOptions.length" type="submit" variant="primary" :disabled="busy || !stackId || !title.trim()">{{ t('librefinance', 'Create card') }}</NcButton>
        </div>
      </form>
      <form v-else @submit.prevent="link">
        <NcTextField v-model="address" type="url" :label="t('librefinance', 'Address of the card in Deck')" required />
        <div class="lf-form-actions">
          <NcButton variant="tertiary" :disabled="busy" @click="mode = ''">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton type="submit" variant="primary" :disabled="busy || !address.trim()">{{ t('librefinance', 'Link card') }}</NcButton>
        </div>
      </form>
    </template>
  </div>
</template>

<style scoped>
.lf-record-cards, .lf-record-cards form { display: grid; gap: calc(2 * var(--default-grid-baseline)); }
.lf-record-cards h4 { margin: 0; }
.lf-record-cards-actions { display: flex; flex-wrap: wrap; gap: calc(2 * var(--default-grid-baseline)); }
</style>
