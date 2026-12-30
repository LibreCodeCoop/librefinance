<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { inject, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import RecordCards from './RecordCards.vue'
import RecordConversations from './RecordConversations.vue'
import { formatLedgerDate } from '../date.js'
import { financeApi, financeError } from '../services/api.js'
import { recordKind, recordStatus } from '../recordLinks.js'

// A payable or receivable opened by its link.
const props = defineProps({ spaceId: { type: Number, required: true }, record: { type: String, required: true } })
defineEmits(['close'])
const w = inject('lfWorkspace')
const data = ref(null)
const problem = ref('')
watch(() => [props.spaceId, props.record], async () => {
  data.value = null
  problem.value = ''
  const missing = t('librefinance', 'This record does not exist or you have no access to it.')
  // The server did not list this workspace for the person, so another one is open.
  if (Number(w.activeId.value) !== props.spaceId) {
    problem.value = missing
    return
  }
  try {
    data.value = await financeApi('librefinance', props.spaceId, '/records/' + props.record)
  } catch (error) {
    problem.value = error?.response?.status === 404 ? missing : financeError(error)
  }
}, { immediate: true })
</script>

<template>
  <NcDialog open size="normal" content-classes="lf-finance-dialog-content" data-testid="record-dialog"
    :name="data ? recordKind(data.kind) + ' ' + data.number : t('librefinance', 'Financial record')" @update:open="!$event && $emit('close')">
    <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
    <NcLoadingIcon v-else-if="!data" :size="24" />
    <div v-else class="lf-dialog-form">
      <dl class="lf-invoice-view-grid">
        <div><dt>{{ t('librefinance', 'Status') }}</dt><dd>{{ recordStatus(data) }}</dd></div>
        <div><dt>{{ t('librefinance', 'Due date') }}</dt><dd><time :datetime="data.dueOn">{{ formatLedgerDate(data.dueOn) }}</time></dd></div>
      </dl>
      <RecordConversations :space-id="spaceId" :record="record" />
      <RecordCards :space-id="spaceId" :record="record" />
    </div>
  </NcDialog>
</template>
