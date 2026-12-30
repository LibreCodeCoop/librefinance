<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import LfDateField from './LfDateField.vue'
import LfSelect from './LfSelect.vue'
import { businessToday } from '../date.js'
import { dimensionPages } from '../dimensionPages.js'
import { financeApi, financeError } from '../services/api.js'

const { activeId, money } = inject('lfWorkspace')
const definitions = ref([])
const definitionId = ref(0)
const from = ref(businessToday().slice(0, 4) + '-01-01')
const through = ref(businessToday())
const data = ref(null)
const busy = ref(false)
const loaded = ref(false)
const error = ref('')
let generation = 0

const rows = computed(() => data.value ? [...data.value.values.map(row => ({ ...row, key: row.valueId })),
  { ...data.value.unassigned, key: 'none', label: t('librefinance', 'Unassigned') }] : [])
const amount = minor => money(minor, data.value)
async function load(first = false) {
  const token = ++generation
  const spaceId = Number(activeId.value)
  const current = () => token === generation
  busy.value = true
  error.value = ''
  try {
    if (first) {
      const found = await dimensionPages(path => financeApi('librefinance_reports', spaceId, path), '/dimensions', 'definitions', current)
      if (!current()) return
      definitions.value = found
      definitionId.value = Number(found[0]?.id ?? 0)
      loaded.value = true
    }
    if (!definitionId.value) return
    const read = await financeApi('librefinance_reports', spaceId, '/dimensions/' + definitionId.value + '/margins?'
      + new URLSearchParams({ from: from.value, through: through.value }))
    if (current()) data.value = read
  } catch (cause) {
    if (current()) { data.value = null; error.value = financeError(cause) }
  } finally {
    if (current()) busy.value = false
  }
}
watch(activeId, () => { data.value = null; definitions.value = []; definitionId.value = 0; loaded.value = false; load(true) })
load(true)
onBeforeUnmount(() => { generation++ })
</script>

<template>
  <section data-testid="project-margin-report" :aria-label="t('librefinance', 'Margin by project')">
    <form v-if="definitions.length" class="lf-filter-row" @submit.prevent="load()">
      <LfSelect id="lf-margin-dimension" v-model="definitionId" :label="t('librefinance', 'Dimension')"
        :options="definitions.map(d => ({ value: Number(d.id), label: d.label }))" />
      <LfDateField id="lf-margin-from" v-model="from" :label="t('librefinance', 'From')" required />
      <LfDateField id="lf-margin-through" v-model="through" :label="t('librefinance', 'Through')" required />
      <NcButton variant="secondary" type="submit" :disabled="busy">{{ t('librefinance', 'Refresh') }}</NcButton>
    </form>
    <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
    <div v-if="busy && !data" class="lf-loading" role="status"><NcLoadingIcon :size="30" /><p>{{ t('librefinance', 'Calculating report…') }}</p></div>
    <NcEmptyContent v-else-if="loaded && !definitions.length" :name="t('librefinance', 'No dimension yet')"
      :description="t('librefinance', 'Create a dimension, such as Project, in Categories to divide documents.')" />
    <template v-if="data">
      <NcNoteCard v-if="data.otherCurrencies.length" type="info">
        {{ t('librefinance', 'Entries in {currencies} are not part of this comparison.', { currencies: data.otherCurrencies.join(', ') }, { escape: false, sanitize: false }) }}
      </NcNoteCard>
      <div class="lf-table-scroll"><table class="lf-data-table">
        <thead><tr>
          <th>{{ definitions.find(d => Number(d.id) === data.definitionId)?.label }}</th>
          <th v-if="data.documentsAvailable" class="lf-numeric">{{ t('librefinance', 'Invoiced') }}</th>
          <th v-if="data.documentsAvailable" class="lf-numeric">{{ t('librefinance', 'Received') }}</th>
          <th class="lf-numeric">{{ t('librefinance', 'Revenue') }}</th>
          <th class="lf-numeric">{{ t('librefinance', 'Spent') }}</th>
          <th class="lf-numeric">{{ t('librefinance', 'Margin') }}</th>
        </tr></thead>
        <tbody>
          <tr v-for="row in [...rows, { ...data.total, key: 'total', label: t('librefinance', 'Total') }]" :key="row.key" data-testid="project-margin-row">
            <th v-if="row.key === 'total'" scope="row">{{ row.label }}</th><td v-else>{{ row.label }}</td>
            <td v-if="data.documentsAvailable" class="lf-numeric">{{ amount(row.invoicedMinor) }}</td>
            <td v-if="data.documentsAvailable" class="lf-numeric">{{ amount(row.receivedMinor) }}</td>
            <td class="lf-numeric">{{ amount(row.revenueMinor) }}</td>
            <template v-if="row.expenseMinor === null">
              <td class="lf-numeric"><small class="lf-state lf-state-warning">{{ t('librefinance', 'No cost recorded') }}</small></td>
              <td class="lf-numeric">—</td>
            </template>
            <template v-else>
              <td class="lf-numeric">{{ amount(row.expenseMinor) }}</td>
              <td class="lf-numeric"><strong>{{ amount(row.marginMinor) }}</strong></td>
            </template>
          </tr>
        </tbody>
      </table></div>
      <p class="lf-muted">{{ t('librefinance', 'Revenue, expenses and margin follow the dates of the entries and add up to the income and expense summary. Invoiced is the total of the sales issued in the period, taxes included.') }}</p>
    </template>
  </section>
</template>
