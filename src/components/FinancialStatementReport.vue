<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Balance sheet at a date and income statement of a period, beside the previous year when asked.
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import LfDateField from './LfDateField.vue'
import { businessToday, formatLedgerDate } from '../date.js'
import { previousYearDate, statementCsv, statementLines, statementSheet } from '../financialStatements.js'
import { formatLedgerMoney } from '../money.js'
import { saveCsv, saveXlsx } from '../saveFile.js'
import { financeApi, financeError } from '../services/api.js'

const props = defineProps({
  kind: { type: String, required: true },
  // Filters to start from, when the person returns from the ledger of an account.
  initial: { type: Object, default: null },
})
const emit = defineEmits(['open-ledger'])
const { activeId } = inject('lfWorkspace')
const balance = computed(() => props.kind === 'balance_sheet')
const today = businessToday()
const from = ref(props.initial?.from ?? today.slice(0, 4) + '-01-01')
const to = ref(props.initial?.to ?? today)
const compare = ref(props.initial?.compare ?? false)
const shown = ref(null)
const busy = ref(false)
const error = ref('')
let generation = 0

const titles = {
  asset: t('librefinance', 'Assets'),
  totalAsset: t('librefinance', 'Total assets'),
  liability: t('librefinance', 'Liabilities'),
  totalLiability: t('librefinance', 'Total liabilities'),
  equity: t('librefinance', 'Equity'),
  unclosedResult: t('librefinance', 'Result not closed yet'),
  totalEquity: t('librefinance', 'Total equity'),
  liabilitiesAndEquity: t('librefinance', 'Total liabilities and equity'),
  memorandum: t('librefinance', 'Memorandum accounts (outside the totals)'),
  other: t('librefinance', 'Other accounts (outside the totals)'),
  revenue: t('librefinance', 'Revenue'),
  totalRevenue: t('librefinance', 'Total revenue'),
  expense: t('librefinance', 'Expenses'),
  totalExpense: t('librefinance', 'Total expenses'),
  netResult: t('librefinance', 'Result of the period'),
}
const valid = computed(() => Boolean(to.value) && (balance.value || (Boolean(from.value) && from.value <= to.value)))
const lines = computed(() => shown.value ? statementLines(shown.value.kind, shown.value.data, shown.value.other, titles) : [])
const hasAccounts = computed(() => lines.value.some(line => line.type === 'account'))
const periodLabel = period => period.from
  ? t('librefinance', '{start} to {end}', { start: formatLedgerDate(period.from), end: formatLedgerDate(period.to) }, { escape: false, sanitize: false })
  : formatLedgerDate(period.to)
const amount = value => formatLedgerMoney(value, shown.value.data.currency, undefined, shown.value.data.currencyPrecision)

function read(spaceId, period) {
  const query = new URLSearchParams(balance.value ? { date: period.to } : period)
  return financeApi('librefinance_reports', spaceId, (balance.value ? '/balance-sheet?' : '/income-statement?') + query)
}
async function load() {
  const spaceId = Number(activeId.value)
  if (!spaceId || !valid.value) return
  const token = ++generation
  const kind = props.kind
  const period = balance.value ? { to: to.value } : { from: from.value, to: to.value }
  const otherPeriod = compare.value
    ? Object.fromEntries(Object.entries(period).map(([key, date]) => [key, previousYearDate(date)])) : null
  busy.value = true
  error.value = ''
  try {
    const data = await read(spaceId, period)
    const other = otherPeriod ? await read(spaceId, otherPeriod) : null
    if (token === generation) shown.value = { kind, data, other, period, otherPeriod }
  } catch (cause) {
    if (token !== generation) return
    shown.value = null
    error.value = cause?.response?.data?.error === 'invalid_period'
      ? t('librefinance', 'Choose a period of up to ten years.') : financeError(cause)
  } finally {
    if (token === generation) busy.value = false
  }
}
watch([activeId, () => props.kind], () => {
  shown.value = null
  load()
}, { immediate: true })
onBeforeUnmount(() => { generation++ })

// The ledger opens with the applied period; a balance sheet has only its date, so the year up to it.
function openLedger(line) {
  const { kind, period, otherPeriod } = shown.value
  emit('open-ledger', { accountId: line.accountId, from: period.from ?? period.to.slice(0, 4) + '-01-01', through: period.to,
    statement: { kind, from: period.from ?? from.value, to: period.to, compare: Boolean(otherPeriod) } })
}

const periodCode = period => (period.from ? period.from + '/' : '') + period.to
function download(spreadsheet) {
  const { kind, data, period, otherPeriod } = shown.value
  const name = 'librefinance-' + kind.replace('_', '-') + '-' + periodCode(period).replace('/', '-')
  if (spreadsheet) {
    saveXlsx(name, statementSheet(lines.value, {
      title: kind === 'balance_sheet' ? t('librefinance', 'Balance sheet') : t('librefinance', 'Income statement'),
      currency: t('librefinance', 'Amounts in {currency}', { currency: data.currency }),
      code: t('librefinance', 'Code'), account: t('librefinance', 'Account'),
      periods: [period, otherPeriod].filter(Boolean).map(periodLabel),
    }, data.currencyPrecision))
    return
  }
  saveCsv(name, statementCsv(lines.value, { currency: data.currency, currencyPrecision: data.currencyPrecision,
    period: periodCode(period), otherPeriod: otherPeriod ? periodCode(otherPeriod) : '' }))
}
</script>
<template>
  <section data-testid="financial-statement">
    <form class="lf-filter-row lf-report-period" @submit.prevent="load">
      <LfDateField v-if="!balance" id="lf-statement-from" v-model="from" :label="t('librefinance', 'Starts on')" />
      <LfDateField id="lf-statement-to" v-model="to"
        :label="balance ? t('librefinance', 'Reference date') : t('librefinance', 'Ends on')" />
      <NcCheckboxRadioSwitch v-model="compare" type="switch">{{ t('librefinance', 'Compare with the previous year') }}</NcCheckboxRadioSwitch>
      <NcButton variant="secondary" type="submit" :disabled="busy || !valid">{{ t('librefinance', 'Apply') }}</NcButton>
      <NcButton v-if="shown && hasAccounts" variant="tertiary" :disabled="busy" @click="download(false)">{{ t('librefinance', 'Export CSV') }}</NcButton>
      <NcButton v-if="shown && hasAccounts" variant="tertiary" :disabled="busy" @click="download(true)">{{ t('librefinance', 'Export XLSX') }}</NcButton>
    </form>
    <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
    <div v-if="busy" class="lf-loading" role="status"><NcLoadingIcon :size="30" /><p>{{ t('librefinance', 'Calculating report…') }}</p></div>
    <template v-else-if="shown">
      <NcNoteCard v-if="balance && [shown.data, shown.other].some(item => item && !item.balanced)" type="error">
        {{ t('librefinance', 'Assets do not match liabilities and equity. Run the audit of inconsistencies.') }}
      </NcNoteCard>
      <NcEmptyContent v-if="!hasAccounts" :name="t('librefinance', 'No amounts in this period')" />
      <div v-else class="lf-table-scroll"><table class="lf-data-table">
        <thead><tr><th>{{ t('librefinance', 'Account') }}</th>
          <th class="lf-numeric">{{ periodLabel(shown.period) }}</th>
          <th v-if="shown.otherPeriod" class="lf-numeric">{{ periodLabel(shown.otherPeriod) }}</th></tr></thead>
        <tbody>
          <template v-for="line in lines" :key="line.type + line.key">
            <tr v-if="line.type === 'heading'"><th :colspan="shown.otherPeriod ? 3 : 2" scope="colgroup">{{ line.name }}</th></tr>
            <tr v-else :data-line="line.type === 'total' ? line.key : line.code">
              <td :style="line.depth ? { paddingInlineStart: 12 + line.depth * 18 + 'px' } : null">
                <NcButton v-if="line.type === 'account' && !line.group" variant="tertiary" size="small"
                  :title="t('librefinance', 'Show the entries of this account')" @click="openLedger(line)">{{ line.code }} · {{ line.name }}</NcButton>
                <component :is="line.type === 'total' || line.group ? 'strong' : 'span'" v-else>{{ line.code ? line.code + ' · ' + line.name : line.name }}</component></td>
              <td v-for="(value, index) in shown.otherPeriod ? [line.amountMinor, line.otherMinor] : [line.amountMinor]" :key="index" class="lf-numeric">
                <component :is="line.type === 'total' || line.group ? 'strong' : 'span'">{{ amount(value) }}</component></td>
            </tr>
          </template>
        </tbody>
      </table></div>
      <p v-if="!balance" class="lf-muted">{{ t('librefinance', 'The year-end closing entry is left out, so a closed year still shows its result.') }}</p>
    </template>
  </section>
</template>
