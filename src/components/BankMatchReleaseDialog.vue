<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import { bankMatchReleaseError, releaseBankMatch } from '../services/api.js'

const props = defineProps({
  open: { type: Boolean, default: false },
  spaceId: { type: Number, required: true },
  transactionId: { type: Number, default: 0 },
  expectedJournalId: { type: Number, default: 0 },
  description: { type: String, default: '' },
})
const emit = defineEmits(['close', 'released'])
const reason = ref('')
const busy = ref(false)
const error = ref('')
let generation = 0

watch(() => [props.open, props.spaceId, props.transactionId], () => {
  generation++
  reason.value = ''
  error.value = ''
  busy.value = false
}, { flush: 'sync' })

async function confirm() {
  if (busy.value || reason.value.trim() === '' || props.transactionId < 1 || props.expectedJournalId < 1) {
    if (reason.value.trim() === '') error.value = t('librefinance', 'Enter a reason of up to 500 characters.')
    return
  }
  const token = ++generation
  busy.value = true
  error.value = ''
  try {
    await releaseBankMatch(props.spaceId, props.transactionId, reason.value, props.expectedJournalId)
    if (token !== generation) return
    emit('released', props.transactionId)
  } catch (cause) {
    if (token === generation) error.value = bankMatchReleaseError(cause)
  } finally {
    if (token === generation) busy.value = false
  }
}
</script>
<template>
  <NcDialog size="normal" content-classes="lf-finance-dialog-content" :open="open"
    :name="t('librefinance', 'Release reconciliation')" :no-close="busy"
    @update:open="!$event && emit('close')">
    <form class="lf-dialog-form" data-test="bank-match-release-dialog" @submit.prevent="confirm">
      <p>{{ t('librefinance', 'The movement returns to pending so it can be matched to the correct journal entry. No journal entry, amount or balance is changed.') }}</p>
      <p v-if="description"><strong>{{ description }}</strong></p>
      <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
      <NcTextArea v-model="reason" :label="t('librefinance', 'Reason for releasing')"
        :disabled="busy" required maxlength="500" />
      <div class="lf-form-actions">
        <NcButton variant="tertiary" type="button" :disabled="busy" @click="emit('close')">
          {{ t('librefinance', 'Cancel') }}
        </NcButton>
        <NcButton variant="primary" type="submit" :disabled="busy || reason.trim() === ''">
          {{ t('librefinance', 'Release reconciliation') }}
        </NcButton>
      </div>
    </form>
  </NcDialog>
</template>
