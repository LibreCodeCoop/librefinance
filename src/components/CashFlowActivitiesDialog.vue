<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Activity of each account in the cash flow statement. Every change is saved at once.
import { computed, inject, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import LfSelect from './LfSelect.vue'
import { classifiableAccounts } from '../cashFlowStatement.js'
import { financeApi, financeError } from '../services/api.js'

const props = defineProps({ open: { type: Boolean, default: false } })
const emit = defineEmits(['close', 'changed'])
const w = inject('lfWorkspace')
const PAGE = 50
const search = ref('')
const busy = ref(false)
const error = ref('')
// Activities saved here; the loaded accounts are not reloaded behind this window.
const saved = ref({})
watch(w.activeId, () => { saved.value = {} })
watch(() => props.open, open => { if (open) { search.value = ''; error.value = '' } })

const options = [
  { value: 'operating', label: t('librefinance', 'Operating') },
  { value: 'investing', label: t('librefinance', 'Investing') },
  { value: 'financing', label: t('librefinance', 'Financing') },
]
const found = computed(() => {
  const text = search.value.trim().toLocaleLowerCase()
  return classifiableAccounts(w.accounts.value)
    .filter(account => !text || (account.code + ' ' + account.name).toLocaleLowerCase().includes(text))
})
const activity = account => saved.value[account.id] ?? account.cash_flow_activity ?? 'operating'
async function choose(account, value) {
  if (busy.value || value === activity(account)) return
  busy.value = true
  error.value = ''
  try {
    await financeApi('librefinance', Number(w.activeId.value), '/accounts/' + account.id + '/cash-flow-activity', 'PUT', { activity: value })
    saved.value = { ...saved.value, [account.id]: value }
    emit('changed')
  } catch (cause) { error.value = financeError(cause) } finally { busy.value = false }
}
</script>
<template>
  <NcDialog size="normal" content-classes="lf-finance-dialog-content" :open="open"
    :name="t('librefinance', 'Activity of the accounts')" @update:open="value => { if (!value) emit('close') }">
    <div class="lf-dialog-form">
      <p class="lf-muted">{{ t('librefinance', 'An account is operating until you change it. Use investing for fixed assets and long-term investments, and financing for loans and capital. Depreciation stays operating.') }}</p>
      <NcTextField v-model="search" :label="t('librefinance', 'Search account')" />
      <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
      <div v-for="account in found.slice(0, PAGE)" :key="account.id" :data-activity-account="account.code">
        <LfSelect :id="'lf-cash-flow-activity-' + account.id" :model-value="activity(account)" :options="options" :disabled="busy"
          :label="account.code + ' · ' + account.name" @update:model-value="value => choose(account, value)" />
      </div>
      <p v-if="!found.length" class="lf-muted">{{ t('librefinance', 'No account found') }}</p>
      <p v-else-if="found.length > PAGE" class="lf-muted">{{ t('librefinance', 'Showing {shown} of {total} accounts. Search to find the others.', { shown: PAGE, total: found.length }) }}</p>
    </div>
  </NcDialog>
</template>
