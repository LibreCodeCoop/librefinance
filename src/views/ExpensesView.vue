<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import ExpenseDetailDialog from '../components/ExpenseDetailDialog.vue'
import ExpenseFormDialog from '../components/ExpenseFormDialog.vue'
import LfPageHeader from '../components/LfPageHeader.vue'
import LfSelect from '../components/LfSelect.vue'
import { formatInstantDate } from '../date.js'
import { financeApi } from '../services/api.js'
import { canReadAll, canSubmit, claimKind, claimStatus, expenseError, expenseModule, itemWarnings } from '../expenses.js'

const w = inject('lfWorkspace')
const target = Number(w.activeId.value)
const role = computed(() => w.space.value?.role)
const show = ref(canReadAll(role.value) ? 'review' : 'mine')
const shows = [
  ...(canReadAll(role.value) ? [
    { value: 'review', label: t('librefinance', 'Waiting for review') },
    { value: 'all', label: t('librefinance', 'All claims') },
  ] : []),
  { value: 'mine', label: t('librefinance', 'My claims') },
]
const rows = ref([])
const next = ref(null)
const busy = ref(false)
const error = ref('')
const open = ref(null)
const editing = ref(null) // { claim, copy } while the form is open
const advances = ref([])
let generation = 0

async function load(before = 0) {
  const token = ++generation
  busy.value = true
  error.value = ''
  const query = new URLSearchParams({ scope: show.value === 'mine' ? 'mine' : 'all',
    status: show.value === 'review' ? 'submitted' : '', beforeId: String(before) })
  try {
    const page = await financeApi(expenseModule, target, '/expense-claims?' + query)
    if (token !== generation) return
    rows.value = before ? [...rows.value, ...page.claims] : page.claims
    next.value = page.nextBeforeId
  } catch (cause) {
    if (token !== generation) return
    rows.value = []
    next.value = null
    error.value = expenseError(cause)
  } finally {
    if (token === generation) busy.value = false
  }
}
async function edit(claim = null, copy = false) {
  open.value = null
  try {
    const page = await financeApi(expenseModule, target, '/expense-claims?scope=mine&status=approved')
    advances.value = page.claims.filter(row => row.kind === 'advance')
  } catch {
    advances.value = []
  }
  editing.value = { claim, copy }
}
function saved(claim) {
  editing.value = null
  open.value = claim
  if (show.value === 'review') show.value = 'mine'
  else load()
}
const flagged = claim => claim.status === 'submitted' && claim.items.some(item => itemWarnings(item).length)
watch(show, () => load())
onMounted(() => load())
onBeforeUnmount(() => { ++generation })
</script>

<template>
  <div class="lf-view">
    <LfPageHeader :title="t('librefinance', 'Reimbursements')" :eyebrow="t('librefinance', 'FINANCE')"
      :description="t('librefinance', 'Ask for the money you spent for the team, with the receipt, or for an advance. Somebody else approves it.')">
      <template #actions>
        <NcButton v-if="canSubmit(role)" variant="primary" @click="edit()">{{ t('librefinance', 'New claim') }}</NcButton>
      </template>
    </LfPageHeader>
    <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
    <section class="lf-surface">
      <div v-if="shows.length > 1" class="lf-form-grid">
        <LfSelect id="lf-expenses-show" v-model="show" :options="shows" :label="t('librefinance', 'Show')" />
      </div>
      <div v-if="rows.length" class="lf-table-scroll">
        <table class="lf-data-table" :aria-busy="busy" data-testid="expense-list">
          <thead><tr>
            <th scope="col">{{ t('librefinance', 'What the money is for') }}</th>
            <th scope="col" class="lf-col-tablet">{{ t('librefinance', 'Asked by') }}</th>
            <th scope="col" class="lf-col-secondary">{{ t('librefinance', 'Created') }}</th>
            <th scope="col" class="lf-numeric">{{ t('librefinance', 'Total') }}</th>
            <th scope="col">{{ t('librefinance', 'Status') }}</th>
          </tr></thead>
          <tbody><tr v-for="row in rows" :key="row.id">
            <td><a href="#" class="lf-record-link" @click.prevent="open = row">{{ row.title }}</a>
              <div class="lf-muted">{{ claimKind(row) }} #{{ row.id }}</div></td>
            <td class="lf-col-tablet">{{ row.claimantName }}</td>
            <td class="lf-col-secondary">{{ formatInstantDate(row.createdAt) }}</td>
            <td class="lf-numeric">{{ w.money(row.totalMinor) }}</td>
            <td><span class="lf-state" :class="flagged(row) ? 'lf-state-warning' : row.status === 'approved' ? 'lf-state-good' : ''">
              {{ flagged(row) ? t('librefinance', 'Check the receipts') : claimStatus(row) }}</span></td>
          </tr></tbody>
        </table>
      </div>
      <NcLoadingIcon v-else-if="busy" :size="28" />
      <NcEmptyContent v-else-if="!error"
        :name="show === 'review' ? t('librefinance', 'Nothing waiting for review') : t('librefinance', 'No claims yet')"
        :description="t('librefinance', 'Claims appear here as soon as they are sent.')" />
      <div v-if="next" class="lf-table-footer">
        <NcButton :disabled="busy" @click="load(next)">{{ t('librefinance', 'Load more') }}</NcButton>
      </div>
    </section>
    <ExpenseDetailDialog v-if="open" :key="open.id" :initial="open" @close="open = null" @changed="load()"
      @edit="edit($event)" @copy="edit($event, true)" />
    <ExpenseFormDialog v-if="editing" :claim="editing.claim" :copy="editing.copy" :advances="advances"
      @close="editing = null" @saved="saved" />
  </div>
</template>
