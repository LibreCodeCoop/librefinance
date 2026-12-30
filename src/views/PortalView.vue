<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import LfSelect from '../components/LfSelect.vue'
import PortalPaymentDetails from '../components/PortalPaymentDetails.vue'
import { formatLedgerMoney } from '../money.js'
import { businessToday, formatInstantDate, formatLedgerDate } from '../date.js'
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
// Files of each document, loaded only when asked for: { [documentId]: { request, loading, error, downloadable, files } }.
const files = ref({})
let fileRequest = 0
const sending = ref(0)
const sendMessage = ref('')
const reviewLabels = {
  pending: t('librefinance', 'Waiting for review'),
  accepted: t('librefinance', 'Accepted'),
}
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
  return businessToday()
}

function documentBase(grant, documentId) {
  return '/apps/librefinance/api/portal/spaces/' + Number(grant.spaceId) + '/contacts/' + Number(grant.contactId)
    + '/documents/' + Number(documentId) + '/files'
}
function downloadUrl(documentId, evidenceId) {
  return generateUrl(documentBase(current.value, documentId) + '/' + encodeURIComponent(evidenceId))
}
function pdfUrl(documentId) {
  return generateUrl(documentBase(current.value, documentId).replace(/files$/, 'pdf'))
}
async function toggleFiles(doc) {
  if (files.value[doc.id]) {
    const next = { ...files.value }
    delete next[doc.id]
    files.value = next
    return
  }
  const grant = current.value
  const request = ++fileRequest
  const settle = entry => {
    // Only the latest request of this document, while it is still shown, may fill it.
    if (files.value[doc.id]?.request !== request) return
    files.value = { ...files.value, [doc.id]: { request, loading: false, ...entry } }
  }
  files.value = { ...files.value, [doc.id]: { request, loading: true, error: false, downloadable: false, files: [] } }
  try {
    const { data } = await axios.get(generateUrl(documentBase(grant, doc.id)))
    settle({ error: false, downloadable: data.downloadable, files: data.files })
  } catch {
    settle({ error: true, downloadable: false, files: [] })
  }
}

// A file sent for a document goes to the finance team for review; the list then shows it.
async function send(doc, event) {
  const file = event.target.files?.[0]
  event.target.value = ''
  if (!file) return
  const grant = current.value
  const token = sequence
  sending.value = doc.id
  sendMessage.value = ''
  try {
    const form = new FormData()
    form.append('file', file)
    await axios.post(generateUrl(documentBase(grant, doc.id)), form)
    if (token !== sequence) return
    sendMessage.value = t('librefinance', 'File sent. The finance team will review it.')
    const next = { ...files.value }
    delete next[doc.id]
    files.value = next
    await toggleFiles(doc)
  } catch (e) {
    if (token !== sequence) return
    const code = e?.response?.data?.error
    sendMessage.value = code === 'invalid_file_type'
      ? t('librefinance', 'Send a PDF, image or XML file.')
      : code === 'evidence_too_large' ? t('librefinance', 'The file is too large.')
        : code === 'portal_upload_limit' ? t('librefinance', 'This document already has many files waiting for review.')
        : t('librefinance', 'The file could not be sent. Try again later or ask the finance team.')
  } finally {
    if (token === sequence) sending.value = 0
  }
}

async function load() {
  const grant = current.value
  if (!grant) return
  const token = ++sequence
  loading.value = true
  problem.value = ''
  files.value = {}
  sendMessage.value = ''
  sending.value = 0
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
    <NcNoteCard v-if="sendMessage" type="info" role="status">{{ sendMessage }}</NcNoteCard>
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
        <PortalPaymentDetails v-else-if="widget.id === 'portalPayment' && current" :grant="current" />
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
                <th v-if="widget.id === 'portalHistory'">{{ t('librefinance', 'Files') }}</th>
              </tr>
            </thead>
            <tbody>
              <template v-for="doc in (widget.id === 'portalOpen' ? open : documents)" :key="doc.id">
                <tr>
                  <td>{{ kindLabels[doc.kind] || doc.kind }} {{ doc.number }}</td>
                  <td>{{ formatLedgerDate(doc.issueOn) }}</td>
                  <td>{{ formatLedgerDate(doc.dueOn) }}</td>
                  <td>{{ money(widget.id === 'portalOpen' ? doc.remainingMinor : doc.totalMinor, doc.currency, doc.currencyPrecision) }}</td>
                  <td v-if="widget.id === 'portalHistory'">{{ statusLabels[doc.status] || doc.status }}</td>
                  <td v-if="widget.id === 'portalHistory'">
                    <NcButton variant="tertiary" :aria-expanded="files[doc.id] ? 'true' : 'false'" @click="toggleFiles(doc)">
                      {{ files[doc.id] ? t('librefinance', 'Hide files') : t('librefinance', 'Show files') }}
                    </NcButton>
                    <a v-if="doc.pdfVersion" :href="pdfUrl(doc.id)" download class="lf-portal__send">{{ t('librefinance', 'Download PDF') }}</a>
                    <label v-if="doc.status !== 'cancelled'" class="lf-portal__send">
                      <NcLoadingIcon v-if="sending === doc.id" :size="20" />
                      <span v-else>{{ t('librefinance', 'Send file') }}</span>
                      <input type="file" class="hidden-visually" accept=".pdf,.png,.jpg,.jpeg,.webp,.xml"
                        :disabled="sending !== 0" @change="send(doc, $event)">
                    </label>
                  </td>
                </tr>
                <tr v-if="widget.id === 'portalHistory' && files[doc.id]" class="lf-portal__files">
                  <td colspan="6">
                    <NcLoadingIcon v-if="files[doc.id].loading" :size="20" />
                    <p v-else-if="files[doc.id].error" class="lf-muted">{{ t('librefinance', 'The files could not be loaded.') }}</p>
                    <p v-else-if="!files[doc.id].files.length" class="lf-muted">{{ t('librefinance', 'No files for this document.') }}</p>
                    <ul v-else>
                      <li v-for="file in files[doc.id].files" :key="file.evidenceId">
                        <a v-if="files[doc.id].downloadable && file.name" :href="downloadUrl(doc.id, file.evidenceId)" download>
                          {{ file.name || t('librefinance', 'File') }}
                        </a>
                        <span v-else>{{ file.name || t('librefinance', 'File') }}</span>
                        <span class="lf-muted"> · {{ formatInstantDate(file.createdAt) }}</span>
                        <span v-if="file.review" class="lf-muted"> · {{ reviewLabels[file.review] || file.review }}</span>
                      </li>
                    </ul>
                    <p v-if="!files[doc.id].loading && !files[doc.id].error && files[doc.id].files.length && !files[doc.id].downloadable"
                      class="lf-muted">
                      {{ t('librefinance', 'Downloads are not available yet. Ask the finance team.') }}
                    </p>
                  </td>
                </tr>
              </template>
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
.lf-portal__send { cursor: pointer; text-decoration: underline; margin-inline-start: var(--default-grid-baseline); }
.lf-portal__files ul { margin: 0; padding-inline-start: 1.2em; list-style: disc; }
</style>
