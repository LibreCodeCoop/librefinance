<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { inject, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { financeError, invoicePartySnapshot } from '../services/api.js'
import { formatLedgerDate } from '../date.js'

const props = defineProps({
  invoiceId: { type: Number, required: true },
  status: { type: String, default: '' },
})
const w = inject('lfWorkspace')
const result = ref(null)
const error = ref('')
const busy = ref(false)
let generation = 0
let alive = true

function addressLine(address) {
  if (!address) return ''
  return [address.line1, address.line2, address.city, address.region, address.postalCode, address.country]
    .filter(part => part).join(', ')
}
async function load() {
  const token = ++generation
  const spaceId = Number(w.activeId.value)
  result.value = null
  error.value = ''
  // A draft has no issue-time identity yet; its live contact is not a snapshot.
  if (props.invoiceId < 1 || props.status === 'draft') return
  busy.value = true
  try {
    const data = await invoicePartySnapshot(spaceId, props.invoiceId)
    if (!alive || token !== generation || Number(w.activeId.value) !== spaceId) return
    if (!['verified', 'unknown'].includes(data.status)) {
      throw new Error(t('librefinance', 'Unsupported party snapshot version.'))
    }
    result.value = data
  } catch (cause) {
    if (!alive || token !== generation) return
    error.value = financeError(cause)
  } finally {
    if (alive && token === generation) busy.value = false
  }
}
watch(() => [props.invoiceId, props.status], load, { immediate: true })
onBeforeUnmount(() => { alive = false })
</script>

<template>
  <section v-if="status !== 'draft'" :aria-label="t('librefinance', 'Party identity at issue')" data-party-snapshot>
    <h4>{{ t('librefinance', 'Party identity at issue') }}</h4>
    <NcLoadingIcon v-if="busy" :size="24" />
    <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
    <NcNoteCard v-else-if="result?.status === 'unknown'" type="info" role="status" data-party-snapshot-status="unknown">
      {{ t('librefinance', 'Unknown: no verified party identity was captured when this document was issued. Current contact data is not used to fill it in.') }}
    </NcNoteCard>
    <div v-else-if="result?.snapshot" data-party-snapshot-status="verified">
      <p class="lf-muted">
        {{ t('librefinance', 'Immutable record captured when the document was issued. Later edits or archiving of the contact do not change it.') }}
      </p>
      <dl class="lf-party-snapshot">
        <dt>{{ t('librefinance', 'Name') }}</dt>
        <dd data-snapshot-name>{{ result.snapshot.name }}</dd>
        <dt>{{ t('librefinance', 'Contact reference') }}</dt>
        <dd>#{{ result.snapshot.contactId }}</dd>
        <dt>{{ t('librefinance', 'Tax ID') }}</dt>
        <dd data-snapshot-tax-id>{{ result.snapshot.taxId || '—' }}</dd>
        <dt>{{ t('librefinance', 'Email') }}</dt>
        <dd data-snapshot-email>{{ result.snapshot.email || '—' }}</dd>
        <dt>{{ t('librefinance', 'Billing address') }}</dt>
        <dd>{{ addressLine(result.snapshot.profile?.billingAddress) || '—' }}</dd>
        <dt>{{ t('librefinance', 'Captured') }}</dt>
        <dd>{{ formatLedgerDate(new Date(result.snapshot.capturedAt * 1000).toISOString().slice(0, 10)) }}
          · {{ result.snapshot.capturedBy }}</dd>
      </dl>
    </div>
  </section>
</template>

<style scoped>
.lf-party-snapshot { display: grid; grid-template-columns: max-content 1fr; gap: 4px 12px; overflow-wrap: anywhere; }
.lf-party-snapshot dd { margin: 0; }
</style>
