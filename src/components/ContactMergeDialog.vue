<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import LfRecordLogo from './LfRecordLogo.vue'
import LfSearchField from './LfSearchField.vue'
import { financeApi, financeError, financeRead } from '../services/api.js'
import { latestRequest } from '../latestRequest.js'
import { formatTaxId } from '../taxId.js'
import { accountConflict, mergeCandidates } from '../contactMerge.js'

const props = defineProps({
  open: { type: Boolean, default: false },
  spaceId: { type: Number, required: true },
  /** The contact that is kept: { id, name, kind, tax_id, user_id, ... } */
  contact: { type: Object, default: null },
  kindLabel: { type: Function, default: kind => kind },
})
const emit = defineEmits(['close', 'merged'])
const search = ref('')
const candidates = ref([])
const selected = ref([])
const loading = ref(false)
const busy = ref(false)
const error = ref('')
let generation = 0
const request = latestRequest()

async function load() {
  const token = ++generation
  const signal = request.start()
  loading.value = true
  error.value = ''
  try {
    const term = search.value.trim()
    const result = await financeRead('librefinance', props.spaceId,
      '/contacts?status=all' + (term ? '&search=' + encodeURIComponent(term) : ''), signal)
    if (token !== generation) return
    const list = mergeCandidates(props.contact, result.contacts)
    candidates.value = list
    // Selections survive a new search; likely duplicates of the first search start selected.
    if (!selected.value.length && term === (props.contact?.name || '').trim()) {
      selected.value = list.filter(c => c.likely && !accountConflict(props.contact, c.contact)).map(c => c.contact.id)
    }
  } catch (e) {
    if (token === generation) error.value = financeError(e)
  } finally {
    if (token === generation) loading.value = false
  }
}
// Typing again abandons the search in progress; the field always sends the final text next.
function interruptSearch() {
  if (!loading.value) return
  generation++
  request.stop()
}
function applySearch(value) {
  if (value === search.value && !loading.value) return
  search.value = value
  load()
}
onBeforeUnmount(() => { generation++; request.stop() })

watch(() => [props.open, props.contact?.id], ([open]) => {
  generation++
  request.stop()
  candidates.value = []
  selected.value = []
  error.value = ''
  busy.value = false
  search.value = props.contact?.name || ''
  if (open && props.contact) load()
}, { immediate: true })

const chosen = computed(() => candidates.value.filter(c => selected.value.includes(c.contact.id)))
function toggle(id, on) {
  selected.value = on ? [...new Set([...selected.value, id])] : selected.value.filter(value => value !== id)
}

async function merge() {
  if (busy.value || !selected.value.length || !props.contact) return
  const token = ++generation
  busy.value = true
  error.value = ''
  try {
    const result = await financeApi('librefinance', props.spaceId, '/contacts/' + props.contact.id + '/merge', 'POST',
      { contactIds: selected.value.map(Number) })
    if (token !== generation) return
    emit('merged', result)
  } catch (e) {
    if (token === generation) {
      error.value = financeError(e)
      busy.value = false
    }
  }
}
</script>

<template>
  <NcDialog size="normal" content-classes="lf-finance-dialog-content" :open="open"
    :name="t('librefinance', 'Merge duplicate contacts')" @update:open="!$event && !busy && emit('close')">
    <div class="lf-dialog-form" @keydown.esc.stop>
      <p>{{ t('librefinance', 'The selected contacts are merged into {name} and then deleted. Their invoices, bills, payments, portal access and other records move to {name}, and data {name} lacks is taken from them.', { name: contact?.name || '' }, { escape: false, sanitize: false }) }}</p>
      <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
      <LfSearchField :model-value="search" :disabled="busy" :searching="loading"
        :label="t('librefinance', 'Search contacts')" @typing="interruptSearch" @search="applySearch" />
      <NcLoadingIcon v-if="loading && !candidates.length" :size="24" />
      <p v-else-if="!candidates.length" class="lf-muted">{{ t('librefinance', 'No other contact found') }}</p>
      <ul v-else class="lf-merge-list" :class="{ 'lf-refreshing': loading }" :aria-busy="loading" :inert="loading" :aria-label="t('librefinance', 'Contacts to merge')">
        <li v-for="c in candidates" :key="c.contact.id">
          <NcCheckboxRadioSwitch type="checkbox" :model-value="selected.includes(c.contact.id)"
            :disabled="busy || accountConflict(contact, c.contact)"
            @update:model-value="on => toggle(c.contact.id, on)">
            <span class="lf-merge-row">
              <LfRecordLogo kind="contacts" :record="c.contact" :size="28" />
              <span>
                <strong>{{ c.contact.name }}</strong>
                <span class="lf-muted">
                  {{ [kindLabel(c.contact.kind), formatTaxId(c.contact.tax_id), c.contact.email,
                    c.contact.active ? '' : t('librefinance', 'Inactive')].filter(Boolean).join(' · ') }}
                </span>
                <span v-if="accountConflict(contact, c.contact)" class="lf-muted">
                  {{ t('librefinance', 'Linked to another Nextcloud account') }}
                </span>
              </span>
            </span>
          </NcCheckboxRadioSwitch>
        </li>
      </ul>
      <NcNoteCard v-if="chosen.length" type="warning">
        {{ t('librefinance', 'Contacts deleted after the merge: {count}. This cannot be undone.', { count: chosen.length }) }}
      </NcNoteCard>
      <div class="lf-form-actions">
        <NcButton variant="tertiary" :disabled="busy" @click="emit('close')">{{ t('librefinance', 'Cancel') }}</NcButton>
        <NcButton variant="error" :disabled="busy || !chosen.length" @click="merge">
          {{ busy ? t('librefinance', 'Merging…') : t('librefinance', 'Merge contacts') }}
        </NcButton>
      </div>
    </div>
  </NcDialog>
</template>

<style scoped>
.lf-merge-list { list-style: none; margin: 0; padding: 0; max-height: 50vh; overflow: auto; }
.lf-merge-row { display: inline-flex; align-items: center; gap: 10px; }
.lf-merge-row > span:last-child { display: flex; flex-direction: column; }
</style>
