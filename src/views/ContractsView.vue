<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { inject, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import ContractAmendmentDialog from '../components/ContractAmendmentDialog.vue'
import ContractDetailDialog from '../components/ContractDetailDialog.vue'
import ContractFormDialog from '../components/ContractFormDialog.vue'
import LfPageHeader from '../components/LfPageHeader.vue'
import LfSelect from '../components/LfSelect.vue'
import { formatLedgerDate } from '../date.js'
import { financeApi } from '../services/api.js'
import { attentionLabel, contractError, contractModule, kindOptions, statusLabel } from '../contracts.js'

const w = inject('lfWorkspace')
const target = Number(w.activeId.value)
const rows = ref([])
const next = ref(null)
const busy = ref(false)
const error = ref('')
const show = ref('')
const kind = ref('')
const taxes = ref([{ value: 0, label: t('librefinance', 'No tax') }])
const openId = ref(0)
const editing = ref(null) // { contract } while the form is open
const amending = ref(null)
let generation = 0

const shows = [
  { value: '', label: t('librefinance', 'All contracts') },
  { value: 'expiring', label: t('librefinance', 'Needing attention') },
  ...['draft', 'active', 'suspended', 'ended'].map(value => ({ value, label: statusLabel(value) })),
]
const kinds = [{ value: '', label: t('librefinance', 'Customers and suppliers') }, ...kindOptions()]
const raw = { escape: false, sanitize: false }

async function load(after = 0) {
  const token = ++generation
  busy.value = true
  error.value = ''
  const query = new URLSearchParams({ kind: kind.value, afterId: String(after) })
  if (show.value === 'expiring') query.set('expiring', '1')
  else query.set('status', show.value)
  try {
    const page = await financeApi(contractModule, target, '/contracts?' + query)
    if (token !== generation) return
    rows.value = after ? [...rows.value, ...page.contracts] : page.contracts
    next.value = page.nextAfterId
  } catch (cause) {
    if (token !== generation) return
    rows.value = []
    next.value = null
    error.value = contractError(cause)
  } finally {
    if (token === generation) busy.value = false
  }
}
async function loadTaxes() {
  try {
    for (let after = 0; after !== null;) {
      const page = await financeApi(contractModule, target, '/tax-rules?afterId=' + after)
      taxes.value = [...taxes.value, ...page.rules.map(rule => ({ value: rule.id, label: rule.label }))]
      after = page.nextAfterId
    }
  } catch {
    // The items can still be registered without a tax; the server checks every rule.
  }
}
function saved(detail) {
  editing.value = null
  amending.value = null
  openId.value = detail.contract.id
  load()
}
watch([show, kind], () => load())
onMounted(() => {
  load()
  loadTaxes()
})
onBeforeUnmount(() => { ++generation })
</script>

<template>
  <div class="lf-view">
    <LfPageHeader :title="t('librefinance', 'Contracts')" :eyebrow="t('librefinance', 'FINANCE')"
      :description="t('librefinance', 'What was agreed with customers and suppliers, what each contract bills and when it needs attention.')">
      <template #actions>
        <NcButton v-if="w.writable.value" variant="primary" @click="editing = { contract: null }">
          {{ t('librefinance', 'New contract') }}
        </NcButton>
      </template>
    </LfPageHeader>
    <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
    <section class="lf-surface">
      <div class="lf-form-grid">
        <LfSelect id="lf-contracts-show" v-model="show" :options="shows" :label="t('librefinance', 'Show')" />
        <LfSelect id="lf-contracts-kind" v-model="kind" :options="kinds" :label="t('librefinance', 'Type')" />
      </div>
      <div v-if="rows.length" class="lf-table-scroll">
        <table class="lf-data-table" :aria-busy="busy" data-testid="contract-list">
          <thead><tr>
            <th scope="col">{{ t('librefinance', 'Contract') }}</th>
            <th scope="col" class="lf-col-tablet">{{ t('librefinance', 'Customer or supplier') }}</th>
            <th scope="col" class="lf-col-secondary">{{ t('librefinance', 'End date') }}</th>
            <th scope="col" class="lf-col-extra">{{ t('librefinance', 'Next billing') }}</th>
            <th scope="col" class="lf-numeric lf-col-extra">{{ t('librefinance', 'Per period') }}</th>
            <th scope="col" class="lf-numeric">{{ t('librefinance', 'Still open') }}</th>
            <th scope="col">{{ t('librefinance', 'Status') }}</th>
          </tr></thead>
          <tbody><tr v-for="row in rows" :key="row.id">
            <td><a href="#" class="lf-record-link" :aria-label="t('librefinance', 'Open contract {number}', { number: row.number }, raw)"
              @click.prevent="openId = row.id">{{ row.number }}</a><div class="lf-muted">{{ row.title }}</div></td>
            <td class="lf-col-tablet">{{ row.contactName }}</td>
            <td class="lf-col-secondary"><time v-if="row.endsOn" :datetime="row.endsOn">{{ formatLedgerDate(row.endsOn) }}</time><template v-else>—</template></td>
            <td class="lf-col-extra"><time v-if="row.status === 'active' && row.totals.nextIssueOn" :datetime="row.totals.nextIssueOn">{{ formatLedgerDate(row.totals.nextIssueOn) }}</time><template v-else>—</template></td>
            <td class="lf-numeric lf-col-extra">{{ row.totals.periodMinor === null ? '—' : w.money(row.totals.periodMinor) }}</td>
            <td class="lf-numeric">{{ w.money(row.totals.openMinor) }}</td>
            <td><span class="lf-state" :class="attentionLabel(row) ? 'lf-state-warning' : row.status === 'active' ? 'lf-state-good' : ''">
              {{ attentionLabel(row) || statusLabel(row.status) }}</span></td>
          </tr></tbody>
        </table>
      </div>
      <NcLoadingIcon v-else-if="busy" :size="28" />
      <NcEmptyContent v-else-if="!error"
        :name="show || kind ? t('librefinance', 'No contract found') : t('librefinance', 'No contracts yet')"
        :description="show || kind ? t('librefinance', 'Change the filters to see other contracts.')
          : t('librefinance', 'Register a contract to follow what it bills and when it ends.')" />
      <div v-if="next" class="lf-table-footer">
        <NcButton :disabled="busy" @click="load(next)">{{ t('librefinance', 'Load more') }}</NcButton>
      </div>
    </section>
    <ContractDetailDialog v-if="openId && !editing && !amending" :key="openId" :contract-id="openId"
      @close="openId = 0" @changed="load()" @edit="editing = { contract: $event }" @amend="amending = $event" />
    <ContractFormDialog v-if="editing" :contract="editing.contract" :taxes="taxes" @close="editing = null" @saved="saved" />
    <ContractAmendmentDialog v-if="amending" :contract="amending" :taxes="taxes" @close="amending = null" @saved="saved" />
  </div>
</template>
