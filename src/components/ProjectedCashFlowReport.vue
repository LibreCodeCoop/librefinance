<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import LfContactName from './LfContactName.vue'
import LfSelect from './LfSelect.vue'
import { formatLedgerDate } from '../date.js'
import { financeError, projectedCashFlow } from '../services/api.js'
import { projectedMonthLabel } from '../projectedCashFlow.js'

const w = inject('lfWorkspace')
const { activeId, money } = w
const months = ref(6)
const includeDrafts = ref(true)
const data = ref(null)
const busy = ref(false)
const error = ref('')
const period = ref('')
let generation = 0

const monthOptions = [3, 6, 12, 24].map(value => ({
  value, label: t('librefinance', 'Next {count} months', { count: value }, { escape: false, sanitize: false }),
}))
const amount = minor => money(minor, data.value)
const items = computed(() => (data.value?.items ?? []).filter(item => item.period === period.value))
const periodLabel = computed(() => period.value === 'overdue'
  ? t('librefinance', 'Overdue') : projectedMonthLabel(period.value))
// Two more columns only when there is something to show in them.
const hasDrafts = computed(() => (data.value?.months ?? []).some(m => m.draftReceivableMinor || m.draftPayableMinor))
const overdueTotal = computed(() => {
  const o = data.value?.overdue
  return o ? { in: o.receivableMinor + o.draftReceivableMinor, out: o.payableMinor + o.draftPayableMinor, count: o.count } : null
})

async function load() {
  const spaceId = Number(activeId.value)
  if (!spaceId || busy.value) return
  const token = ++generation
  busy.value = true
  error.value = ''
  try {
    const result = await projectedCashFlow(spaceId, { months: months.value, includeDrafts: includeDrafts.value })
    if (token !== generation) return
    data.value = result
    if (!period.value || (period.value !== 'overdue' && !result.months.some(m => m.month === period.value))) {
      period.value = result.months[0]?.month ?? ''
    }
  } catch (e) {
    if (token === generation) {
      data.value = null
      error.value = financeError(e)
    }
  } finally {
    if (token === generation) busy.value = false
  }
}
function reset() {
  generation++
  busy.value = false
  data.value = null
  period.value = ''
}
watch(activeId, () => { reset(); load() })
watch([months, includeDrafts], () => { busy.value = false; generation++; load() })
load()
onBeforeUnmount(() => { generation++ })
</script>

<template>
  <section class="lf-projected-cash-flow" :aria-label="t('librefinance', 'Projected cash flow')">
    <form class="lf-filter-row lf-report-period" @submit.prevent="load">
      <LfSelect id="lf-projection-months" v-model="months" :label="t('librefinance', 'Horizon')" :options="monthOptions" />
      <NcCheckboxRadioSwitch v-model="includeDrafts" type="switch">
        {{ t('librefinance', 'Include draft documents') }}
      </NcCheckboxRadioSwitch>
      <NcButton variant="secondary" type="submit" :disabled="busy">{{ t('librefinance', 'Refresh') }}</NcButton>
    </form>
    <details class="lf-finance-explanation">
      <summary>{{ t('librefinance', 'How is this report calculated?') }}</summary>
      <p>{{ t('librefinance', 'Forecast from today on: open receivables and payables count on their due date for the amount still open. Draft sales and purchases (not confirmed yet) are shown in their own columns, so you can plan with future invoices and bills before issuing them.') }}</p>
      <p>{{ t('librefinance', 'The starting point is the current balance of the bank accounts. Items already past due are listed apart and are not part of the projected balance, because it is unknown when they will be paid.') }}</p>
    </details>
    <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
    <NcNoteCard v-if="data && data.includeDrafts && !data.draftsAvailable" type="warning">
      {{ t('librefinance', 'Draft documents are not available in this workspace; the forecast uses confirmed receivables and payables only.') }}
    </NcNoteCard>
    <div v-if="busy && !data" class="lf-loading" role="status"><NcLoadingIcon :size="30" /><p>{{ t('librefinance', 'Calculating report…') }}</p></div>
    <template v-if="data">
      <div class="lf-report-metrics">
        <div><span>{{ t('librefinance', 'Bank balance today') }}</span><strong data-opening>{{ amount(data.openingMinor) }}</strong></div>
        <div><span>{{ t('librefinance', 'Expected in') }}</span><strong data-inflow>{{ amount(data.inflowMinor) }}</strong></div>
        <div><span>{{ t('librefinance', 'Expected out') }}</span><strong data-outflow>{{ amount(data.outflowMinor) }}</strong></div>
        <div><span>{{ t('librefinance', 'Projected balance on {date}', { date: formatLedgerDate(data.through) }, { escape: false, sanitize: false }) }}</span><strong data-closing>{{ amount(data.closingMinor) }}</strong></div>
      </div>
      <NcNoteCard v-if="overdueTotal && overdueTotal.count" type="warning">
        <p>{{ t('librefinance', 'Overdue and not included above: {count} items, {in} to receive and {out} to pay.', { count: overdueTotal.count, in: amount(overdueTotal.in), out: amount(overdueTotal.out) }, { escape: false, sanitize: false }) }}</p>
        <NcButton variant="tertiary" @click="period = 'overdue'">{{ t('librefinance', 'Show overdue items') }}</NcButton>
      </NcNoteCard>
      <p v-if="data.otherCurrencyCount" class="lf-muted">{{ t('librefinance', '{count} items in another currency are not included.', { count: data.otherCurrencyCount }, { escape: false, sanitize: false }) }}</p>
      <h3>{{ t('librefinance', 'By month') }}</h3>
      <div class="lf-table-scroll"><table class="lf-data-table">
        <thead><tr>
          <th>{{ t('librefinance', 'Month') }}</th>
          <th class="lf-numeric">{{ t('librefinance', 'To receive') }}</th>
          <th class="lf-numeric">{{ t('librefinance', 'To pay') }}</th>
          <th v-if="hasDrafts" class="lf-numeric">{{ t('librefinance', 'Draft sales') }}</th>
          <th v-if="hasDrafts" class="lf-numeric">{{ t('librefinance', 'Draft purchases') }}</th>
          <th class="lf-numeric">{{ t('librefinance', 'Net') }}</th>
          <th class="lf-numeric">{{ t('librefinance', 'Projected balance') }}</th>
        </tr></thead>
        <tbody><tr v-for="m in data.months" :key="m.month" :data-month="m.month" :class="{ 'lf-row-selected': period === m.month }">
          <td>{{ projectedMonthLabel(m.month) }}
            <NcButton v-if="m.count" variant="tertiary" size="small" @click="period = m.month">
              {{ t('librefinance', 'Items ({count})', { count: m.count }, { escape: false, sanitize: false }) }}
            </NcButton></td>
          <td class="lf-numeric">{{ amount(m.receivableMinor) }}</td>
          <td class="lf-numeric">{{ amount(m.payableMinor) }}</td>
          <td v-if="hasDrafts" class="lf-numeric">{{ amount(m.draftReceivableMinor) }}</td>
          <td v-if="hasDrafts" class="lf-numeric">{{ amount(m.draftPayableMinor) }}</td>
          <td class="lf-numeric">{{ amount(m.netMinor) }}</td>
          <td class="lf-numeric"><strong>{{ amount(m.balanceMinor) }}</strong></td>
        </tr></tbody>
      </table></div>
      <template v-if="period">
        <h3>{{ periodLabel }}</h3>
        <div v-if="items.length" class="lf-table-scroll"><table class="lf-data-table">
          <thead><tr>
            <th>{{ t('librefinance', 'Due date') }}</th>
            <th>{{ t('librefinance', 'Type') }}</th>
            <th>{{ t('librefinance', 'Reference') }}</th>
            <th>{{ t('librefinance', 'Contact') }}</th>
            <th class="lf-numeric">{{ t('librefinance', 'Open amount') }}</th>
          </tr></thead>
          <tbody><tr v-for="item in items" :key="item.source + item.id" :data-source="item.source">
            <td><time :datetime="item.dueOn">{{ formatLedgerDate(item.dueOn) }}</time></td>
            <td>
              {{ item.direction === 'receivable' ? t('librefinance', 'To receive') : t('librefinance', 'To pay') }}
              <small v-if="item.source === 'draft'" class="lf-state lf-state-warning">{{ t('librefinance', 'Draft') }}</small>
            </td>
            <td><strong>{{ item.description || item.reference }}</strong></td>
            <td><LfContactName :id="item.contactId ?? 0" :name="item.contactName ?? ''" /></td>
            <td class="lf-numeric"><span :class="item.direction === 'payable' ? 'lf-amount-out' : 'lf-amount-in'">{{ amount(item.direction === 'payable' ? -item.openMinor : item.openMinor) }}</span></td>
          </tr></tbody>
        </table></div>
        <NcEmptyContent v-else :name="t('librefinance', 'Nothing expected in this period')" />
        <p v-if="period === 'overdue' && data.overdueItemsTruncated" class="lf-muted">{{ t('librefinance', 'Only the most recent overdue items are listed; the totals above include all of them.') }}</p>
      </template>
    </template>
  </section>
</template>
