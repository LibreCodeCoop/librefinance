<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, onBeforeUnmount, onMounted, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import LfDateField from './LfDateField.vue'
import LfSelect from './LfSelect.vue'
import { businessToday, formatLedgerDate } from '../date.js'
import { groupLabel, groupingFields, salesByFieldCsv } from '../salesByField.js'
import { financeApi, financeError } from '../services/api.js'

const w = inject('lfWorkspace')
const spaceId = Number(w.activeId.value)
const today = businessToday()
const fields = ref(null)
const fieldId = ref('')
const from = ref(today.slice(0, 8) + '01')
const through = ref(today)
const report = ref(null)
const selected = ref(null) // the group whose invoices are listed
const items = ref([])
const next = ref(null)
const busy = ref(false)
const error = ref('')
let mounted = true

const query = (extra = {}) => new URLSearchParams({ fieldId: report.value.fieldId, from: report.value.from, through: report.value.through, ...extra })
const amount = (minor, row) => w.money(minor, { currency: row.currency })
const columns = [
  ['invoicedMinor', t('librefinance', 'Invoiced')], ['receivedMinor', t('librefinance', 'Received')],
  ['openMinor', t('librefinance', 'Outstanding')], ['overdueMinor', t('librefinance', 'Overdue')], ['cancelledMinor', t('librefinance', 'Verified cancellation')],
]
const invoiceUrl = item => generateUrl('/apps/librefinance') + '?' + new URLSearchParams({ spaceId, view: 'documents', search: item.number })
const listed = computed(() => selected.value ? groupLabel(selected.value) : '')

async function run(work) {
  if (busy.value) return
  busy.value = true
  error.value = ''
  try {
    await work()
  } catch (cause) {
    if (mounted) error.value = financeError(cause)
  } finally {
    busy.value = false
  }
}
const load = () => run(async () => {
  selected.value = null
  report.value = await financeApi('librefinance_reports', spaceId, '/sales-by-field?'
    + new URLSearchParams({ fieldId: fieldId.value, from: from.value, through: through.value }))
})
const list = (group, more = false) => run(async () => {
  const page = await financeApi('librefinance_reports', spaceId, '/sales-by-field/detail?'
    + query({ value: JSON.stringify(group.value), afterId: more ? next.value : 0 }))
  selected.value = group
  items.value = more ? [...items.value, ...page.items] : page.items
  next.value = page.nextAfterId
})
const download = () => run(async () => {
  const all = []
  let afterId = 0
  do {
    const page = await financeApi('librefinance_reports', spaceId, '/sales-by-field/export?' + query({ afterId }))
    all.push(...page.items)
    afterId = page.nextAfterId
  } while (afterId)
  const link = document.createElement('a')
  link.href = URL.createObjectURL(new Blob(['\uFEFF' + salesByFieldCsv(report.value.fieldLabel, all)], { type: 'text/csv;charset=utf-8' }))
  link.download = 'sales-' + report.value.from + '-' + report.value.through + '.csv'
  link.click()
  setTimeout(() => URL.revokeObjectURL(link.href), 1000)
})
onMounted(async () => {
  await run(async () => {
    fields.value = groupingFields((await financeApi('librefinance', spaceId, '/custom-fields/invoice')).fields)
    fieldId.value = fields.value[0]?.value ?? ''
  })
  if (mounted && fieldId.value) load()
})
onBeforeUnmount(() => { mounted = false })
</script>

<template>
  <section :aria-label="t('librefinance', 'Sales by salesperson or other field')" data-testid="sales-by-field">
    <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
    <NcEmptyContent v-if="fields && !fields.length" :name="t('librefinance', 'No field to group by yet')"
      :description="t('librefinance', 'In Custom fields, add a list field to sales invoices, for example Salesperson, and choose a value on each invoice.')" />
    <template v-else-if="fields">
      <form class="lf-filter-row lf-report-period" @submit.prevent="load">
        <LfSelect id="lf-sales-field" v-model="fieldId" :options="fields" :label="t('librefinance', 'Group by')" />
        <LfDateField id="lf-sales-from" v-model="from" :label="t('librefinance', 'From')" />
        <LfDateField id="lf-sales-through" v-model="through" :label="t('librefinance', 'Through')" />
        <NcButton variant="primary" type="submit" :disabled="busy || !fieldId">{{ t('librefinance', 'Show') }}</NcButton>
        <NcButton v-if="report?.groups.length" :disabled="busy" @click="download">{{ t('librefinance', 'Export CSV') }}</NcButton>
      </form>
      <p class="lf-muted">{{ t('librefinance', 'Received amounts count on the day of each payment, also for invoices of earlier periods. The other amounts count on the issue date.') }}</p>
      <div v-if="report?.groups.length" class="lf-table-scroll"><table class="lf-data-table" :aria-busy="busy">
        <thead><tr><th scope="col">{{ report.fieldLabel }}</th><th scope="col" class="lf-numeric">{{ t('librefinance', 'Invoices') }}</th>
          <th v-for="[key, label] in columns" :key="key" scope="col" class="lf-numeric">{{ label }}</th></tr></thead>
        <tbody><tr v-for="group in report.groups" :key="JSON.stringify([group.value, group.currency])">
          <td><a href="#" class="lf-record-link" @click.prevent="list(group)">{{ groupLabel(group) }}</a></td>
          <td class="lf-numeric">{{ group.invoiceCount }}</td>
          <td v-for="[key] in columns" :key="key" class="lf-numeric">{{ amount(group[key], group) }}</td>
        </tr></tbody>
      </table></div>
      <NcEmptyContent v-else-if="report" :name="t('librefinance', 'No sales in this period')" />
      <template v-if="selected">
        <h3>{{ listed }}</h3>
        <div class="lf-table-scroll"><table class="lf-data-table" data-testid="sales-by-field-invoices">
          <thead><tr><th scope="col">{{ t('librefinance', 'Invoice') }}</th><th scope="col">{{ t('librefinance', 'Customer') }}</th><th scope="col">{{ t('librefinance', 'Issue date') }}</th>
            <th v-for="[key, label] in columns" :key="key" scope="col" class="lf-numeric">{{ label }}</th></tr></thead>
          <tbody><tr v-for="item in items" :key="item.invoiceId">
            <td><a :href="invoiceUrl(item)" class="lf-record-link">{{ item.number }}</a></td><td>{{ item.contactName || '—' }}</td><td>{{ formatLedgerDate(item.issueOn) }}</td>
            <td v-for="[key] in columns" :key="key" class="lf-numeric">{{ amount(item[key], item) }}</td>
          </tr></tbody>
        </table></div>
        <div v-if="next" class="lf-table-footer"><NcButton :disabled="busy" @click="list(selected, true)">{{ t('librefinance', 'Load more') }}</NcButton></div>
      </template>
    </template>
  </section>
</template>
