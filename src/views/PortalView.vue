<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import LfSelect from '../components/LfSelect.vue'
import { formatLedgerMoney } from '../money.js'
import { formatLedgerDate } from '../date.js'
import { portalDefaultWidgets, portalWidgetLabels } from '../portalWidgets.js'

const props = defineProps({
  grants: { type: Array, required: true },
})
const labels = portalWidgetLabels()
const statusLabels = {
  issued: t('librefinance', 'Open'),
  partially_paid: t('librefinance', 'Partially paid'),
  paid: t('librefinance', 'Paid'),
  cancelled: t('librefinance', 'Cancelled'),
}
const kindLabels = { invoice: t('librefinance', 'Sale'), bill: t('librefinance', 'Purchase') }
const selected = ref('')
const widgets = ref(portalDefaultWidgets.map(item => ({ ...item })))
const documents = ref([])
const loading = ref(false)
const problem = ref('')
let sequence = 0

const options = computed(() => props.grants.map(g => ({
  value: g.spaceId + ':' + g.contactId,
  label: props.grants.some(o => o.spaceId !== g.spaceId) ? g.contactName + ' (' + g.spaceName + ')' : g.contactName,
})))
const current = computed(() => props.grants.find(g => g.spaceId + ':' + g.contactId === selected.value) || null)
const open = computed(() => documents.value.filter(d => d.remainingMinor > 0))
const openTotals = computed(() => {
  const totals = {}
  for (const d of open.value) totals[d.currency] = (totals[d.currency] || 0) + d.remainingMinor
  return Object.entries(totals)
})
const overdue = computed(() => {
  const today = localToday()
  return open.value.filter(d => d.dueOn < today).length
})
const visibleWidgets = computed(() => widgets.value.filter(w => w.visible))
const precisionOf = currency => documents.value.find(d => d.currency === currency)?.currencyPrecision
// Amounts follow the currency's own decimals; an unknown currency shows its raw minor units, never a guess.
function money(minor, currency, precision) {
  return Number.isInteger(precision) ? formatLedgerMoney(minor, currency, undefined, precision) : minor + ' ' + currency
}
function localToday() {
  const now = new Date()
  return now.getFullYear() + '-' + String(now.getMonth() + 1).padStart(2, '0') + '-' + String(now.getDate()).padStart(2, '0')
}

async function load() {
  const grant = current.value
  if (!grant) return
  const token = ++sequence
  loading.value = true
  problem.value = ''
  try {
    const base = '/apps/librefinance/api/portal/spaces/' + Number(grant.spaceId)
    const [layout, docs] = await Promise.allSettled([
      axios.get(generateUrl(base + '/layout')),
      axios.get(generateUrl(base + '/contacts/' + Number(grant.contactId) + '/documents')),
    ])
    if (token !== sequence) return
    // Without the layout the documents still show, in the default order.
    widgets.value = layout.status === 'fulfilled' ? layout.value.data.widgets : portalDefaultWidgets.map(item => ({ ...item }))
    if (docs.status === 'rejected') throw docs.reason
    documents.value = docs.value.data.documents
  } catch {
    if (token === sequence) {
      documents.value = []
      problem.value = t('librefinance', 'The portal could not be loaded. Try again later.')
    }
  } finally {
    if (token === sequence) loading.value = false
  }
}
watch(selected, load)
watch(() => props.grants, () => {
  if (!current.value) selected.value = options.value[0]?.value || ''
}, { immediate: true })
onMounted(() => { if (current.value && !loading.value) load() })
</script>

<template>
  <div class="lf-view lf-portal">
    <div class="lf-section-heading">
      <h2>{{ t('librefinance', 'Portal') }}</h2>
      <p>{{ t('librefinance', 'Documents shared with you.') }}</p>
    </div>
    <LfSelect v-if="options.length > 1" id="lf-portal-contact-select" v-model="selected" :options="options"
      :label="t('librefinance', 'Contact')" />
    <p v-else-if="current" class="lf-portal__contact">{{ current.contactName }}</p>
    <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
    <div v-if="loading" class="lf-loading" role="status">
      <NcLoadingIcon :size="44" />
      <p>{{ t('librefinance', 'Loading financial data…') }}</p>
    </div>
    <div v-else class="lf-widget-grid">
      <section v-for="widget in visibleWidgets" :key="widget.id" class="lf-widget-slot lf-surface"
        :class="{ 'lf-widget-slot--wide': widget.width === 2 }" :data-widget-id="widget.id">
        <h3>{{ labels[widget.id] }}</h3>
        <template v-if="widget.id === 'portalSummary'">
          <p v-if="!openTotals.length" class="lf-muted">{{ t('librefinance', 'Nothing open.') }}</p>
          <p v-for="[currency, total] in openTotals" :key="currency" class="lf-portal__total">
            {{ money(total, currency, precisionOf(currency)) }}
          </p>
          <p class="lf-muted">
            {{ t('librefinance', '{open} open, {overdue} overdue', { open: open.length, overdue }) }}
          </p>
        </template>
        <template v-else>
          <NcEmptyContent v-if="!(widget.id === 'portalOpen' ? open : documents).length"
            :name="widget.id === 'portalOpen' ? t('librefinance', 'Nothing open.') : t('librefinance', 'No documents yet.')" />
          <table v-else class="lf-table">
            <thead>
              <tr>
                <th>{{ t('librefinance', 'Document') }}</th>
                <th>{{ t('librefinance', 'Issued') }}</th>
                <th>{{ t('librefinance', 'Due') }}</th>
                <th>{{ widget.id === 'portalOpen' ? t('librefinance', 'Open amount') : t('librefinance', 'Total') }}</th>
                <th v-if="widget.id === 'portalHistory'">{{ t('librefinance', 'Status') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="doc in (widget.id === 'portalOpen' ? open : documents)" :key="doc.id">
                <td>{{ kindLabels[doc.kind] || doc.kind }} {{ doc.number }}</td>
                <td>{{ formatLedgerDate(doc.issueOn) }}</td>
                <td>{{ formatLedgerDate(doc.dueOn) }}</td>
                <td>{{ money(widget.id === 'portalOpen' ? doc.remainingMinor : doc.totalMinor, doc.currency, doc.currencyPrecision) }}</td>
                <td v-if="widget.id === 'portalHistory'">{{ statusLabels[doc.status] || doc.status }}</td>
              </tr>
            </tbody>
          </table>
        </template>
      </section>
    </div>
  </div>
</template>

<style scoped>
.lf-portal { display: flex; flex-direction: column; gap: calc(var(--default-grid-baseline) * 4); }
.lf-portal__contact { font-weight: bold; }
.lf-portal__total { font-size: 1.6em; font-weight: bold; margin: 0; }
</style>
