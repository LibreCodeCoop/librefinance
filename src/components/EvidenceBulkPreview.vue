<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'

// Read-only review of a server preview. Only entries the server classified as
// "ok" can be accepted; the exact accepted pairs and their expected-revision
// tokens are emitted unchanged. No file name, path or content is ever shown:
// the server never returns one and matching is by explicit file ID only.
const props = defineProps({
  preview: { type: Object, required: true },
  subjectLabel: { type: String, default: '' },
  busy: { type: Boolean, default: false },
})
const emit = defineEmits(['confirm', 'cancel'])

const statusLabels = {
  ok: () => t('librefinance', 'Ready to link'),
  missing: () => t('librefinance', 'Not found or not accessible to you'),
  ambiguous: () => t('librefinance', 'Ambiguous: the same file was selected more than once'),
  unavailable: () => t('librefinance', 'Unavailable: no exact version could be observed'),
}
function statusLabel(entry) {
  return (statusLabels[entry.status] || statusLabels.unavailable)()
}

const accepted = ref(new Set())
watch(() => props.preview, preview => {
  accepted.value = new Set((preview?.entries || [])
    .filter(entry => entry.status === 'ok').map(entry => entry.index))
}, { immediate: true })

const entries = computed(() => props.preview?.entries || [])
const summary = computed(() => props.preview?.summary || { ok: 0, missing: 0, ambiguous: 0, unavailable: 0 })
const acceptedEntries = computed(() => entries.value
  .filter(entry => entry.status === 'ok' && accepted.value.has(entry.index)))

function toggle(entry, checked) {
  const next = new Set(accepted.value)
  if (checked) next.add(entry.index)
  else next.delete(entry.index)
  accepted.value = next
}
function confirm() {
  if (props.busy || !acceptedEntries.value.length) return
  emit('confirm', acceptedEntries.value.map(entry => ({
    fileId: entry.fileId, subjectType: entry.subjectType, subjectId: entry.subjectId,
    expectedRevision: entry.expectedRevision,
  })))
}
</script>

<template>
  <section class="lf-evidence-preview" data-testid="evidence-preview"
    :aria-label="t('librefinance', 'Evidence link preview')">
    <p v-if="subjectLabel">
      <strong>{{ t('librefinance', 'Selected record') }}:</strong> {{ subjectLabel }}
    </p>
    <p class="lf-muted" role="status" data-testid="evidence-preview-summary">
      {{ t('librefinance', '{ok} ready, {missing} not found, {ambiguous} ambiguous, {unavailable} unavailable', {
        ok: summary.ok, missing: summary.missing, ambiguous: summary.ambiguous,
        unavailable: summary.unavailable,
      }, { escape: false, sanitize: false }) }}
    </p>
    <div class="lf-table-scroll">
      <table class="lf-data-table">
        <thead><tr>
          <th scope="col">{{ t('librefinance', 'Accept') }}</th>
          <th scope="col">{{ t('librefinance', 'File ID') }}</th>
          <th scope="col">{{ t('librefinance', 'Status') }}</th>
          <th scope="col">{{ t('librefinance', 'Version and SHA-256') }}</th>
        </tr></thead>
        <tbody>
          <tr v-for="entry in entries" :key="entry.index" :data-status="entry.status"
            data-testid="evidence-preview-row">
            <td>
              <NcCheckboxRadioSwitch v-if="entry.status === 'ok'" type="checkbox"
                :model-value="accepted.has(entry.index)" :disabled="busy"
                @update:model-value="toggle(entry, $event)">
                {{ t('librefinance', 'Link file {id}', { id: entry.fileId }, { escape: false, sanitize: false }) }}
              </NcCheckboxRadioSwitch>
              <span v-else class="lf-muted">—</span>
            </td>
            <td>{{ entry.fileId }}</td>
            <td>{{ statusLabel(entry) }}</td>
            <td>
              <template v-if="entry.status === 'ok'">
                <code>{{ entry.versionId }}</code><br>
                <code>{{ entry.sha256 }}</code>
              </template>
              <span v-else class="lf-muted">—</span>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <NcNoteCard v-if="summary.ambiguous" type="warning" role="status">
      {{ t('librefinance', 'Ambiguous selections are never linked automatically. Remove the duplicate and review again.') }}
    </NcNoteCard>
    <div class="lf-form-actions">
      <NcButton variant="tertiary" type="button" :disabled="busy" @click="emit('cancel')">
        {{ t('librefinance', 'Cancel') }}
      </NcButton>
      <NcButton variant="primary" type="button" data-testid="evidence-confirm"
        :disabled="busy || !acceptedEntries.length" @click="confirm">
        {{ t('librefinance', 'Link {count} accepted file(s)', { count: acceptedEntries.length }, { escape: false, sanitize: false }) }}
      </NcButton>
    </div>
  </section>
</template>
