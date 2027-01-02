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
import LfPageHeader from '../components/LfPageHeader.vue'
import LfSelect from '../components/LfSelect.vue'
import SalesClosingDialog from '../components/SalesClosingDialog.vue'
import SalesPayoutDialog from '../components/SalesPayoutDialog.vue'
import SalesStoreDialog from '../components/SalesStoreDialog.vue'
import { closingStatus, salesError } from '../dailySales.js'
import { formatInstantDate, formatLedgerDate } from '../date.js'
import { financeApi } from '../services/api.js'

const w = inject('lfWorkspace')
const target = Number(w.activeId.value)
const show = ref('closings')
const shows = [
  { value: 'closings', label: t('librefinance', 'Received days') },
  { value: 'deposits', label: t('librefinance', 'Money to arrive') },
  { value: 'stores', label: t('librefinance', 'Stores') },
]
const closings = ref([])
const next = ref(null)
const deposits = ref([])
const totalOpen = ref(0)
const stores = ref([])
const busy = ref(false)
const sending = ref(false)
const error = ref('')
const input = ref(null)
const open = ref(null) // closing
const editing = ref(null) // { store, missing }
const paying = ref(false)
let generation = 0
const rows = computed(() => ({ closings, deposits, stores }[show.value].value))

async function load(before = 0) {
  const token = ++generation
  busy.value = true
  error.value = ''
  try {
    const page = await financeApi('librefinance', target, { closings: '/sales-closings?beforeId=' + before,
      deposits: '/sales-deposits', stores: '/sales-stores' }[show.value])
    if (token !== generation) return
    if (page.closings) {
      closings.value = before ? [...closings.value, ...page.closings] : page.closings
      next.value = page.nextBeforeId
    } else if (page.deposits) {
      deposits.value = page.deposits
      totalOpen.value = page.totalOpenMinor
    } else {
      stores.value = page.stores
    }
  } catch (cause) {
    if (token === generation) error.value = salesError(cause)
  } finally {
    if (token === generation) busy.value = false
  }
}
async function upload(event) {
  const [file] = event.target.files
  event.target.value = ''
  // A list still loading must not swallow the file.
  if (!file || sending.value) return
  sending.value = true
  error.value = ''
  try {
    open.value = await financeApi('librefinance', target, '/sales-closings', 'POST', { content: await file.text() })
    show.value = 'closings'
    await load()
  } catch (cause) {
    error.value = salesError(cause)
  } finally {
    sending.value = false
  }
}
async function mapMissing(closing) {
  try {
    const { stores: all } = await financeApi('librefinance', target, '/sales-stores')
    editing.value = { store: all.find(store => store.id === closing.storeId), missing: closing.entry.missing, closing }
    open.value = null
  } catch (cause) {
    error.value = salesError(cause)
  }
}
async function savedStore() {
  const { closing } = editing.value
  editing.value = null
  // Back to the closing that was waiting for the accounts.
  if (closing) open.value = closing
  await load()
}
watch(show, () => load())
onMounted(() => load())
onBeforeUnmount(() => { ++generation })
</script>

<template>
  <div class="lf-view">
    <LfPageHeader :title="t('librefinance', 'Daily sales')" :eyebrow="t('librefinance', 'FINANCE')"
      :description="t('librefinance', 'Bring the sales of each day from your sales system. Nothing is posted before you check it.')">
      <template #actions>
        <NcButton v-if="w.manager.value" @click="editing = { store: null }">{{ t('librefinance', 'New store') }}</NcButton>
        <NcButton v-if="w.writable.value" variant="primary" :disabled="sending" @click="input.click()">{{ t('librefinance', 'Send a file') }}</NcButton>
        <input ref="input" type="file" class="hidden-visually" tabindex="-1" accept=".csv,.json,text/csv,application/json"
          :aria-label="t('librefinance', 'Daily sales file')" @change="upload">
      </template>
    </LfPageHeader>
    <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
    <section class="lf-surface">
      <div class="lf-form-grid">
        <LfSelect id="lf-sales-show" v-model="show" :options="shows" :label="t('librefinance', 'Show')" />
      </div>
      <NcLoadingIcon v-if="busy && !rows.length" :size="28" />
      <NcEmptyContent v-else-if="!rows.length && !error"
        :name="show === 'deposits' ? t('librefinance', 'No money to arrive') : show === 'stores' ? t('librefinance', 'No stores yet') : t('librefinance', 'No daily sales yet')"
        :description="show === 'deposits' ? t('librefinance', 'Card and platform deposits appear here after their day is posted.') : t('librefinance', 'Register the store first, then send the file of a day.')" />
      <div v-else-if="rows.length" class="lf-table-scroll">
        <table v-if="show === 'closings'" class="lf-data-table" :aria-busy="busy" data-testid="sales-closings">
          <thead><tr>
            <th scope="col">{{ t('librefinance', 'Day of the sales') }}</th><th scope="col">{{ t('librefinance', 'Store') }}</th>
            <th scope="col" class="lf-col-secondary">{{ t('librefinance', 'Received on') }}</th>
            <th scope="col" class="lf-numeric">{{ t('librefinance', 'Gross sales') }}</th><th scope="col">{{ t('librefinance', 'Status') }}</th>
          </tr></thead>
          <tbody><tr v-for="row in closings" :key="row.id">
            <td><a href="#" class="lf-record-link" @click.prevent="open = row">{{ formatLedgerDate(row.businessDate) }}</a>
              <div class="lf-muted">{{ row.closingId }}<template v-if="row.revision > 1"> · {{ t('librefinance', 'revision {number}', { number: row.revision }) }}</template></div></td>
            <td>{{ row.storeName }}</td><td class="lf-col-secondary">{{ formatInstantDate(row.receivedAt) }}</td>
            <td class="lf-numeric">{{ w.money(row.grossSalesMinor) }}</td>
            <td><span class="lf-state" :class="{ received: 'lf-state-warning', posted: 'lf-state-good' }[row.status]">{{ closingStatus(row.status) }}</span></td>
          </tr></tbody>
        </table>
        <table v-else-if="show === 'deposits'" class="lf-data-table" :aria-busy="busy" data-testid="sales-deposits">
          <thead><tr>
            <th scope="col">{{ t('librefinance', 'Expected on') }}</th><th scope="col">{{ t('librefinance', 'Payment method') }}</th>
            <th scope="col" class="lf-col-tablet">{{ t('librefinance', 'Store') }}</th><th scope="col" class="lf-col-secondary">{{ t('librefinance', 'Day of the sales') }}</th>
            <th scope="col" class="lf-numeric">{{ t('librefinance', 'Outstanding') }}</th>
          </tr></thead>
          <tbody><tr v-for="row in deposits" :key="row.id">
            <td>{{ row.expectedOn ? formatLedgerDate(row.expectedOn) : '—' }}</td><td>{{ row.method }}</td>
            <td class="lf-col-tablet">{{ row.storeName }}</td><td class="lf-col-secondary">{{ formatLedgerDate(row.businessDate) }}</td>
            <td class="lf-numeric">{{ w.money(row.openMinor) }}</td>
          </tr></tbody>
          <tfoot><tr><th scope="row">{{ t('librefinance', 'Total') }}</th><td /><td class="lf-col-tablet" /><td class="lf-col-secondary" />
            <td class="lf-numeric">{{ w.money(totalOpen) }}</td></tr></tfoot>
        </table>
        <table v-else class="lf-data-table" :aria-busy="busy" data-testid="sales-stores">
          <thead><tr><th scope="col">{{ t('librefinance', 'Store') }}</th><th scope="col">{{ t('librefinance', 'Code') }}</th>
            <th scope="col">{{ t('librefinance', 'Status') }}</th></tr></thead>
          <tbody><tr v-for="row in stores" :key="row.id">
            <td><a v-if="w.manager.value" href="#" class="lf-record-link" @click.prevent="editing = { store: row }">{{ row.name }}</a><template v-else>{{ row.name }}</template></td>
            <td>{{ row.code }}</td><td><span class="lf-state" :class="{ 'lf-state-good': row.active }">{{ row.active ? t('librefinance', 'Active') : t('librefinance', 'Inactive') }}</span></td>
          </tr></tbody>
        </table>
      </div>
      <div v-if="show === 'closings' && next" class="lf-table-footer">
        <NcButton :disabled="busy" @click="load(next)">{{ t('librefinance', 'Load more') }}</NcButton>
      </div>
      <div v-if="show === 'deposits' && deposits.length && w.writable.value" class="lf-table-footer">
        <NcButton variant="primary" @click="paying = true">{{ t('librefinance', 'Record a deposit from the statement') }}</NcButton>
      </div>
    </section>
    <SalesClosingDialog v-if="open" :key="open.id" :initial="open" @close="open = null" @changed="load()" @map="mapMissing" />
    <SalesStoreDialog v-if="editing" :store="editing.store" :missing="editing.missing" @close="editing = null" @saved="savedStore" @changed="load()" />
    <SalesPayoutDialog v-if="paying" :deposits="deposits" @close="paying = false" @saved="paying = false; load()" />
  </div>
</template>
