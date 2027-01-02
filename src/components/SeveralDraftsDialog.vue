<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Drafts to confirm, remove or give another due date together. Each one is done or refused alone; what was refused stays ticked.
import { computed, inject, onBeforeUnmount, ref } from 'vue'
import { n, t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import LfContactName from './LfContactName.vue'
import LfDateField from './LfDateField.vue'
import { formatLedgerDate } from '../date.js'
import { financeApi, financeError } from '../services/api.js'
import { MAX_DRAFTS, draftRefusal, draftRows } from '../severalDrafts.js'

const props = defineProps({
  // invoice, bill, or empty for both.
  kind: { type: String, default: '' },
  canIssue: { type: Boolean, default: false },
})
const emit = defineEmits(['close', 'changed'])
const w = inject('lfWorkspace')
const spaceId = Number(w.activeId.value)
let alive = true
onBeforeUnmount(() => { alive = false })
const drafts = ref([])
const cursor = ref(null)
const chosen = ref(new Set())
const refused = ref({})
const done = ref(0)
const removing = ref(false)
const dating = ref(false)
const dueOn = ref('')
const dueValid = ref(true)
const busy = ref(false)
const error = ref('')
const limit = computed(() => Math.min(MAX_DRAFTS, drafts.value.length))

const api = (path, method = 'GET', body) => financeApi('librefinance_invoicing', spaceId, path, method, body)
async function run(work) {
  if (busy.value) return
  busy.value = true
  error.value = ''
  try {
    await work()
  } catch (cause) {
    if (alive) error.value = financeError(cause)
  } finally {
    if (alive) busy.value = false
  }
}
async function read(more = false) {
  const page = await api('/invoices?status=draft&kind=' + props.kind + (more ? '&afterId=' + cursor.value : ''))
  if (!alive) return
  drafts.value = more ? [...drafts.value, ...page.invoices] : page.invoices
  cursor.value = page.nextAfterId
  const ids = new Set(drafts.value.map(draft => Number(draft.id)))
  chosen.value = new Set([...chosen.value].filter(id => ids.has(id)))
}
run(read)
function toggle(draft, on) {
  const next = new Set(chosen.value)
  if (on && next.size < MAX_DRAFTS) next.add(Number(draft.id))
  else next.delete(Number(draft.id))
  chosen.value = next
  removing.value = false
}
const toggleAll = on => {
  chosen.value = new Set(on ? drafts.value.slice(0, MAX_DRAFTS).map(draft => Number(draft.id)) : [])
  removing.value = false
}
const openDate = () => {
  removing.value = false
  dueOn.value = ''
  dueValid.value = true
  dating.value = true
}
const send = action => run(async () => {
  refused.value = {}
  done.value = 0
  removing.value = false
  const result = await api('/invoices/drafts', 'POST', {
    action, documents: draftRows(drafts.value, chosen.value), ...(action === 'due' ? { dueOn: dueOn.value } : {}),
  })
  if (!alive) return
  const failed = result.results.filter(row => !row.done)
  refused.value = Object.fromEntries(failed.map(row => [row.id, draftRefusal(row.error)]))
  chosen.value = new Set(failed.map(row => row.id))
  done.value = result.done
  dating.value = false
  emit('changed')
  await read()
})
</script>

<template>
  <NcDialog open size="normal" content-classes="lf-finance-dialog-content" :name="t('librefinance', 'Several drafts')"
    @update:open="emit('close')">
    <div class="lf-dialog-form" data-testid="several-drafts">
      <p class="lf-dialog-help">{{ t('librefinance', 'A confirmed document appears in the amounts to pay or receive.') }} {{ t('librefinance', 'Up to 50 drafts at a time.') }}</p>
      <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
      <NcNoteCard v-if="done" type="success" role="status">{{ n('librefinance', '%n draft done.', '%n drafts done.', done) }}</NcNoteCard>
      <NcNoteCard v-if="Object.keys(refused).length" type="warning" role="alert">{{ t('librefinance', 'Some drafts were not changed. The reason is next to each one.') }}</NcNoteCard>
      <NcLoadingIcon v-if="busy && !drafts.length" :size="24" />
      <p v-else-if="!drafts.length" role="status">{{ t('librefinance', 'No draft found.') }}</p>
      <template v-else>
        <NcCheckboxRadioSwitch type="checkbox" :model-value="chosen.size === limit" :disabled="busy" @update:model-value="toggleAll">
          {{ t('librefinance', 'Select all drafts') }}
        </NcCheckboxRadioSwitch>
        <ul class="lf-several-drafts" :aria-busy="busy">
          <li v-for="draft in drafts" :key="draft.id">
            <NcCheckboxRadioSwitch type="checkbox" :model-value="chosen.has(Number(draft.id))" :disabled="busy"
              @update:model-value="on => toggle(draft, on)">
              <span class="lf-several-draft"><strong>{{ draft.number }}</strong>
                <span v-if="draft.contact_id"><LfContactName :id="draft.contact_id" /></span>
                <small>{{ t('librefinance', 'Due on {date}', { date: formatLedgerDate(draft.due_on) }) }} · {{ w.money(draft.total_minor, draft) }}</small></span>
            </NcCheckboxRadioSwitch>
            <p v-if="refused[draft.id]" class="lf-several-refused">{{ refused[draft.id] }}</p>
          </li>
        </ul>
        <NcButton v-if="cursor" variant="tertiary" :disabled="busy" @click="run(() => read(true))">{{ t('librefinance', 'Load more') }}</NcButton>
      </template>
      <NcNoteCard v-if="removing" type="warning">{{ t('librefinance', 'Remove the selected drafts? Their numbers stay reserved.') }}</NcNoteCard>
      <form v-if="dating" class="lf-several-date" @submit.prevent="send('due')">
        <LfDateField id="lf-several-due" v-model="dueOn" :label="t('librefinance', 'New due date')" :disabled="busy"
          @validity-change="dueValid = $event" />
        <NcButton variant="tertiary" :disabled="busy" @click="dating = false">{{ t('librefinance', 'Cancel') }}</NcButton>
        <NcButton type="submit" variant="primary" :disabled="busy || !chosen.size || !dueOn || !dueValid"
          data-testid="drafts-due-save">{{ t('librefinance', 'Save due date') }}</NcButton>
      </form>
      <div class="lf-form-actions">
        <NcButton variant="tertiary" :disabled="busy" @click="emit('close')">{{ t('librefinance', 'Close') }}</NcButton>
        <NcButton :variant="removing ? 'error' : 'secondary'" :disabled="busy || !chosen.size" data-testid="drafts-remove"
          @click="removing ? send('remove') : (removing = true, dating = false)">{{ t('librefinance', 'Remove selected') }}</NcButton>
        <NcButton v-if="!dating" variant="secondary" :disabled="busy || !chosen.size" data-testid="drafts-due"
          @click="openDate">{{ t('librefinance', 'Change due date') }}</NcButton>
        <NcButton v-if="canIssue && !dating" variant="primary" :disabled="busy || !chosen.size" data-testid="drafts-issue" @click="send('issue')">{{ t('librefinance', 'Confirm selected') }}</NcButton>
      </div>
    </div>
  </NcDialog>
</template>

<style scoped>
.lf-several-drafts { display: grid; gap: 6px; margin: 0; padding: 0; list-style: none; max-height: 45vh; overflow-y: auto; }
.lf-several-drafts li { padding: 4px 12px; border: 1px solid var(--color-border); border-radius: var(--border-radius-large); }
.lf-several-draft { display: grid; min-width: 0; overflow-wrap: anywhere; }
.lf-several-draft small { color: var(--color-text-maxcontrast); }
.lf-several-date { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 8px; }
.lf-several-refused { margin: 0; color: var(--color-error-text); font-weight: 600; }
</style>
