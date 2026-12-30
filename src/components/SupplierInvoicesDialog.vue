<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Invoices received from suppliers as XML. Importing keeps the file; a person reads it and asks for the draft bill.
import { computed, inject, onBeforeUnmount, onMounted, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import LfContactSelect from './LfContactSelect.vue'
import LfDateField from './LfDateField.vue'
import { formatLedgerDate } from '../date.js'
import { formatTaxId } from '../taxId.js'
import { financeApi } from '../services/api.js'
import { billSupplierInvoice, importSupplierInvoice, originalUrl, supplierInvoice, supplierInvoiceError, supplierInvoices } from '../services/supplierInvoices.js'

const emit = defineEmits(['close', 'billed'])
const w = inject('lfWorkspace')
const spaceId = Number(w.activeId.value)
const writable = computed(() => w.writable.value)
const rows = ref([])
const nextBeforeId = ref(null)
const chosen = ref(null)
const form = ref({ contactId: 0, number: '', dueOn: '' })
const input = ref(null)
const busy = ref(false)
const problem = ref('')
const notice = ref('')
let alive = true
onBeforeUnmount(() => { alive = false })

const open = computed(() => chosen.value && !chosen.value.cancelled && [null, 'cancelled'].includes(chosen.value.invoiceStatus))
const ready = computed(() => Number(form.value.contactId) > 0 && form.value.number.trim().length > 1 && Boolean(form.value.dueOn))
const billState = row => {
  if (row.cancelled) return t('librefinance', 'Cancelled by the supplier')
  if (row.invoiceStatus === null) return t('librefinance', 'To review')
  return row.invoiceStatus === 'draft' ? t('librefinance', 'Draft bill') : row.invoiceStatus === 'cancelled' ? t('librefinance', 'Cancelled bill') : t('librefinance', 'Issued bill')
}

async function run(work) {
  if (busy.value) return null
  busy.value = true
  problem.value = ''
  try {
    const result = await work()
    return alive ? result : null
  } catch (error) {
    if (alive) problem.value = supplierInvoiceError(error)
    return null
  } finally { busy.value = false }
}
async function load(append = false) {
  const page = await run(() => supplierInvoices(spaceId, append ? nextBeforeId.value : 0))
  if (!page) return
  rows.value = append ? [...rows.value, ...page.supplierInvoices] : page.supplierInvoices
  nextBeforeId.value = page.nextBeforeId
}
onMounted(() => load())
function choose(detail) {
  chosen.value = detail
  form.value = { contactId: detail.contactId ?? 0, number: detail.number + '/' + detail.series + ' ' + detail.issuerTaxId, dueOn: detail.installments[0]?.dueOn ?? '' }
}
async function show(id) {
  notice.value = ''
  const detail = await run(() => supplierInvoice(spaceId, id))
  if (detail) choose(detail)
}
async function upload(event) {
  const file = event.target.files?.[0]
  event.target.value = ''
  if (!file) return
  notice.value = ''
  const answer = await run(() => importSupplierInvoice(spaceId, file))
  if (!answer) return
  notice.value = { imported: t('librefinance', 'Invoice imported. Check it before creating the bill.'), existing: t('librefinance', 'This invoice was already imported.'),
    cancelled: t('librefinance', 'The invoice is now marked as cancelled by the supplier.') }[answer.result]
  choose(answer.supplierInvoice)
}
async function createSupplier() {
  const contact = await run(() => financeApi('librefinance', spaceId, '/contacts', 'POST',
    { name: chosen.value.issuerName, kind: 'vendor', taxId: chosen.value.issuerTaxId }))
  if (!contact) return
  w.otherContacts.value = [...w.otherContacts.value, contact]
  form.value.contactId = contact.id
}
async function bill() {
  const detail = await run(() => billSupplierInvoice(spaceId, chosen.value.id, { contactId: Number(form.value.contactId), number: form.value.number.trim(), dueOn: form.value.dueOn }))
  if (!detail) return
  choose(detail)
  notice.value = t('librefinance', 'Draft bill created. Review and issue it in Invoices.')
  emit('billed')
}
function back() {
  chosen.value = null
  notice.value = problem.value = ''
  load()
}
</script>

<template>
  <NcDialog size="large" content-classes="lf-finance-dialog-content" :open="true" :no-close="busy" :name="t('librefinance', 'Invoices from suppliers')" @update:open="!$event && emit('close')">
    <div class="lf-dialog-form" data-testid="supplier-invoices">
      <NcNoteCard v-if="notice" type="success" role="status">{{ notice }}</NcNoteCard>
      <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>

      <template v-if="!chosen">
        <p>{{ t('librefinance', 'Import the XML of an NF-e or NFC-e, or the XML of its cancellation. The file is kept, and nothing is recorded until you create and issue the bill.') }}</p>
        <div v-if="writable">
          <NcButton variant="primary" :disabled="busy" @click="input.click()">{{ t('librefinance', 'Import an XML file') }}</NcButton>
          <input ref="input" type="file" accept=".xml,text/xml,application/xml" class="hidden-visually" tabindex="-1" :aria-label="t('librefinance', 'Import an XML file')" data-testid="supplier-invoice-file" @change="upload">
        </div>
        <div v-if="rows.length" class="lf-table-scroll">
          <table class="lf-dialog-table" :aria-busy="busy">
            <thead><tr><th>{{ t('librefinance', 'Supplier') }}</th><th>{{ t('librefinance', 'Number') }}</th><th class="lf-col-detail">{{ t('librefinance', 'Issue date') }}</th>
              <th class="lf-numeric">{{ t('librefinance', 'Total') }}</th><th>{{ t('librefinance', 'Status') }}</th><th>{{ t('librefinance', 'Actions') }}</th></tr></thead>
            <tbody><tr v-for="row in rows" :key="row.id"><td>{{ row.issuerName }}</td><td>{{ row.number }}/{{ row.series }}</td><td class="lf-col-detail">{{ formatLedgerDate(row.issuedOn) }}</td>
              <td class="lf-numeric">{{ w.money(row.totalMinor) }}</td><td><span :class="['lf-state', { 'lf-state-warning': row.cancelled }]">{{ billState(row) }}</span></td>
              <td><NcButton size="small" variant="secondary" :disabled="busy" :aria-label="t('librefinance', 'Open invoice {number}', { number: row.number })" @click="show(row.id)">{{ t('librefinance', 'Open') }}</NcButton></td></tr></tbody>
          </table>
        </div>
        <NcEmptyContent v-else-if="!busy && !problem" :name="t('librefinance', 'No invoice received yet')" />
        <NcButton v-if="nextBeforeId" variant="secondary" :disabled="busy" @click="load(true)">{{ t('librefinance', 'Load more') }}</NcButton>
      </template>

      <template v-else>
        <NcNoteCard v-if="chosen.cancelled" type="warning">{{ chosen.invoiceStatus && chosen.invoiceStatus !== 'cancelled'
          ? t('librefinance', 'The supplier cancelled this invoice. Remove or cancel the bill {number}.', { number: chosen.invoiceNumber }, { escape: false, sanitize: false })
          : t('librefinance', 'The supplier cancelled this invoice.') }}</NcNoteCard>
        <NcNoteCard v-if="chosen.forThisWorkspace === false" type="warning">{{ t('librefinance', 'This invoice names another buyer ({taxId}), not a company of this workspace.', { taxId: formatTaxId(chosen.recipientTaxId) }) }}</NcNoteCard>
        <div class="lf-section-heading"><h3>{{ chosen.issuerName }} · {{ chosen.number }}/{{ chosen.series }}</h3><strong>{{ w.money(chosen.totalMinor) }}</strong></div>
        <p>{{ formatTaxId(chosen.issuerTaxId) }} · {{ formatLedgerDate(chosen.issuedOn) }} · {{ billState(chosen) }}<template v-if="chosen.invoiceNumber"> · {{ chosen.invoiceNumber }}</template><br>
          <small class="lf-code">{{ chosen.accessKey }}</small></p>
        <div class="lf-table-scroll"><table class="lf-dialog-table" data-testid="supplier-invoice-lines">
          <thead><tr><th>{{ t('librefinance', 'Lines of the bill') }}</th><th class="lf-numeric">{{ t('librefinance', 'Quantity') }}</th><th class="lf-numeric">{{ t('librefinance', 'Unit price') }}</th></tr></thead>
          <tbody><tr v-for="(line, index) in chosen.lines" :key="index"><td>{{ line.description }}</td><td class="lf-numeric">{{ line.quantity }}</td><td class="lf-numeric">{{ w.money(line.unitPriceMinor) }}</td></tr></tbody>
        </table></div>
        <p v-if="chosen.installments.length">{{ t('librefinance', 'Installments in the invoice:') }}
          <template v-for="(part, index) in chosen.installments" :key="index">{{ index ? '; ' : ' ' }}{{ formatLedgerDate(part.dueOn) }} {{ w.money(part.minor) }}</template></p>
        <p class="lf-muted">{{ t('librefinance', 'The digital signature is not verified and the tax authority is not consulted. Check the invoice with the supplier or on the official website.') }}</p>
        <form v-if="open && writable" class="lf-dialog-form" @submit.prevent="bill">
          <LfContactSelect id="lf-supplier-contact" v-model="form.contactId" :label="t('librefinance', 'Supplier')" :disabled="busy" />
          <NcButton v-if="!form.contactId" type="button" variant="secondary" :disabled="busy" @click="createSupplier">{{ t('librefinance', 'Register {name} as a supplier', { name: chosen.issuerName }, { escape: false, sanitize: false }) }}</NcButton>
          <NcTextField id="lf-supplier-number" v-model="form.number" maxlength="80" :label="t('librefinance', 'Number of the bill')" :disabled="busy" />
          <LfDateField id="lf-supplier-due" v-model="form.dueOn" :label="t('librefinance', 'Due date')" :disabled="busy" />
          <p v-if="chosen.installments.length > 1">{{ t('librefinance', 'The bill has one due date and the whole total. Review the installments before issuing it.') }}</p>
          <div class="lf-form-actions"><NcButton variant="primary" type="submit" :disabled="busy || !ready">{{ t('librefinance', 'Create the draft bill') }}</NcButton></div>
        </form>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" :disabled="busy" @click="back">{{ t('librefinance', 'Back to the list') }}</NcButton>
          <NcButton variant="tertiary" :href="originalUrl(spaceId, chosen.id)" download>{{ t('librefinance', 'Download the original XML') }}</NcButton>
        </div>
      </template>
    </div>
  </NcDialog>
</template>
