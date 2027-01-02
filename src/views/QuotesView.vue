<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { inject, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import InvoiceLinesEditor from '../components/InvoiceLinesEditor.vue'
import LfContactSelect from '../components/LfContactSelect.vue'
import LfDateField from '../components/LfDateField.vue'
import LfPageHeader from '../components/LfPageHeader.vue'
import LfSelect from '../components/LfSelect.vue'
import QuoteDetail from '../components/QuoteDetail.vue'
import { businessToday, formatLedgerDate } from '../date.js'
import { emptyQuoteLine } from '../quotes.js'
import { duplicateQuote, listQuotes, quoteError, quoteStates, readQuote, saveQuote } from '../quotesApi.js'
import { useSaleLines } from '../useSaleLines.js'

const { activeId, writable } = inject('lfWorkspace')
const quotes = ref([])
const next = ref(null)
const filter = ref('all')
const problem = ref('')
const formProblem = ref('')
const busy = ref(false)
const form = ref(null)
const chosen = ref(null)
const { rules, taxNext, loadTaxes, parsePrice, parseDiscount, money, taxOptions, catalog, addItem, addLine, formLines, payload } = useSaleLines(form)
let generation = 0
let alive = true
const filters = [{ value: 'all', label: t('librefinance', 'All quotes') }, { value: 'open', label: t('librefinance', 'Open quotes') },
  { value: 'expiring', label: t('librefinance', 'About to expire') }, ...Object.entries(quoteStates).map(([value, label]) => ({ value, label })),
  { value: 'template', label: t('librefinance', 'Templates') }]
async function load(more = false) {
  const token = more ? generation : ++generation
  const id = Number(activeId.value)
  if (!id) return
  if (!more) { quotes.value = []; next.value = null }
  problem.value = ''
  try {
    const data = await listQuotes(id, filter.value, more ? next.value : 0)
    if (!alive || token !== generation) return
    quotes.value = [...quotes.value, ...data.quotes]
    next.value = data.nextBeforeId
  } catch (cause) { if (alive && token === generation) problem.value = quoteError(cause) }
}
watch(activeId, () => {
  form.value = null
  chosen.value = null
  load()
}, { immediate: true })
watch(filter, () => load())
onBeforeUnmount(() => { alive = false })

const shift = (date, days) => new Date(Date.parse(date + 'T00:00:00Z') + days * 86400000).toISOString().slice(0, 10)
function begin(quote = null) {
  formProblem.value = ''
  form.value = quote ? { id: quote.id, revision: quote.revision, number: quote.number, isTemplate: quote.isTemplate, contactId: quote.contactId || 0,
    issueOn: quote.issueOn, validUntil: quote.validUntil, country: quote.country, region: quote.region || '', terms: quote.terms || '',
    lines: formLines(quote.lines) }
    : { id: 0, number: '', isTemplate: filter.value === 'template', contactId: 0, issueOn: businessToday(), validUntil: shift(businessToday(), 15), country: 'BR', region: '',
      terms: '', lines: [emptyQuoteLine()] }
  if (quote) chosen.value = null
}
async function open(id) {
  const token = generation
  problem.value = ''
  try {
    const quote = await readQuote(Number(activeId.value), id)
    if (alive && token === generation) chosen.value = quote
  } catch (cause) { if (alive && token === generation) problem.value = quoteError(cause) }
}
async function run(target, task) {
  if (busy.value) return
  const token = generation
  busy.value = true
  target.value = ''
  try {
    const result = await task()
    if (alive && token === generation) { await load(); chosen.value = result }
  } catch (cause) { if (alive && token === generation) target.value = quoteError(cause) } finally { busy.value = false }
}
function save() {
  return run(formProblem, async () => {
    const f = form.value
    const lines = payload()
    const saved = await saveQuote(Number(activeId.value), f, { contactId: Number(f.contactId) || null, issueOn: f.issueOn, validUntil: f.validUntil,
      country: f.country, region: f.region.trim() || null, terms: f.terms.trim() || null, lines })
    form.value = null
    return saved
  })
}
const duplicate = (quote, template) => run(problem, () => duplicateQuote(Number(activeId.value), quote.id, template))
function changed(quote) {
  chosen.value = quote
  load()
}
</script>

<template>
  <div class="lf-view">
    <LfPageHeader :title="t('librefinance', 'Quotes')" :eyebrow="t('librefinance', 'FINANCE')"
      :description="t('librefinance', 'Propose prices to customers and turn the accepted quotes into draft invoices. Quotes do not change balances.')">
      <template #actions>
        <NcButton v-if="writable" variant="primary" @click="begin()">
          {{ filter === 'template' ? t('librefinance', 'New template') : t('librefinance', 'New quote') }}</NcButton>
      </template>
    </LfPageHeader>
    <section class="lf-surface">
      <LfSelect id="lf-quote-filter" v-model="filter" :label="t('librefinance', 'Show')" :options="filters" />
      <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
      <div v-if="quotes.length" class="lf-table-scroll"><table class="lf-data-table" data-testid="quotes">
        <thead><tr><th>{{ t('librefinance', 'Number') }}</th><th>{{ t('librefinance', 'Customer') }}</th><th>{{ t('librefinance', 'Status') }}</th>
          <th>{{ t('librefinance', 'Valid until') }}</th><th class="lf-numeric">{{ t('librefinance', 'Total') }}</th></tr></thead>
        <tbody><tr v-for="quote in quotes" :key="quote.id">
          <td><NcButton variant="tertiary" @click="open(quote.id)">{{ quote.number }}</NcButton></td>
          <td>{{ quote.contactName || '—' }}</td>
          <td>{{ quote.isTemplate ? t('librefinance', 'Template') : quoteStates[quote.state] }}</td>
          <td>{{ quote.isTemplate ? '—' : formatLedgerDate(quote.validUntil) }}</td>
          <td class="lf-numeric">{{ money(quote.totalMinor) }}</td>
        </tr></tbody>
      </table></div>
      <NcEmptyContent v-else :name="t('librefinance', 'No quotes here')" :description="t('librefinance', 'New quotes start as drafts that you can edit until you send them.')" />
      <div v-if="next" class="lf-table-footer"><NcButton variant="secondary" @click="load(true)">{{ t('librefinance', 'More results') }}</NcButton></div>
    </section>

    <NcDialog v-if="form" size="large" content-classes="lf-finance-dialog-content" :open="true"
      :name="form.id ? t('librefinance', 'Edit draft') : form.isTemplate ? t('librefinance', 'New template') : t('librefinance', 'New quote')"
      @update:open="!$event && (form = null)">
      <form class="lf-dialog-form" data-testid="quote-form" @submit.prevent="save">
        <NcNoteCard v-if="formProblem" type="error" role="alert">{{ formProblem }}</NcNoteCard>
        <div class="lf-form-grid">
          <LfContactSelect id="lf-quote-contact" v-model="form.contactId" :label="t('librefinance', 'Customer')"
            :none="form.isTemplate ? t('librefinance', 'No customer') : ''" />
          <NcTextField v-if="!form.id" v-model="form.number" :label="t('librefinance', 'Number (empty takes the next one)')" maxlength="80" />
          <LfDateField id="lf-quote-date" v-model="form.issueOn" :label="t('librefinance', 'Date')" />
          <LfDateField id="lf-quote-valid" v-model="form.validUntil" :label="t('librefinance', 'Valid until')" />
          <NcTextField v-model="form.country" :label="t('librefinance', 'Country (ISO 2, required)')" maxlength="2" required />
          <NcTextField v-model="form.region" :label="t('librefinance', 'Region (optional)')" maxlength="32" />
        </div>
        <LfSelect v-if="catalog.length > 1" id="lf-quote-item" :model-value="0" :label="t('librefinance', 'Products and services')" :options="catalog"
          @update:model-value="addItem" />
        <InvoiceLinesEditor v-model="form.lines" id-prefix="lf-quote" :title="t('librefinance', 'Items')" :tax-options="taxOptions" :component-rules="rules"
          :disabled="busy" :more-taxes="Boolean(taxNext)" :parse-price="parsePrice" :parse-discount="parseDiscount" :format-amount="money"
          @add="addLine" @load-taxes="loadTaxes(true)" />
        <NcTextArea v-model="form.terms" :label="t('librefinance', 'Terms shown to the customer (optional)')" maxlength="4000" />
        <NcCheckboxRadioSwitch v-if="!form.id" v-model="form.isTemplate">{{ t('librefinance', 'Save as a template to reuse') }}</NcCheckboxRadioSwitch>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="form = null">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton variant="primary" type="submit" :disabled="busy">{{ t('librefinance', 'Save draft') }}</NcButton>
        </div>
      </form>
    </NcDialog>
    <QuoteDetail v-if="chosen" :key="activeId + ':' + chosen.id" :quote="chosen" :busy="busy" @close="chosen = null" @edit="begin(chosen)"
      @duplicate="template => duplicate(chosen, template)" @changed="changed" />
  </div>
</template>
