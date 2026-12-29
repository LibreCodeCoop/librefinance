<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Cash flow of a period by the indirect method: from the result to the change in cash.
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import CashFlowActivitiesDialog from './CashFlowActivitiesDialog.vue'
import LfDateField from './LfDateField.vue'
import { cashFlowCsv, cashFlowLines, cashFlowSheet } from '../cashFlowStatement.js'
import { businessToday, formatLedgerDate } from '../date.js'
import { formatLedgerMoney } from '../money.js'
import { saveCsv, saveXlsx } from '../saveFile.js'
import { financeApi, financeError } from '../services/api.js'

const props = defineProps({
  // Filters to start from, when the person returns from the ledger of an account.
  initial: { type: Object, default: null },
})
const emit = defineEmits(['open-ledger'])
const { activeId, manager } = inject('lfWorkspace')
const today = businessToday()
const from = ref(props.initial?.from ?? today.slice(0, 4) + '-01-01')
const to = ref(props.initial?.to ?? today)
const shown = ref(null)
const busy = ref(false)
const error = ref('')
const choosing = ref(false)
let stale = false
let generation = 0

const titles = {
  operating: t('librefinance', 'Operating activities'),
  investing: t('librefinance', 'Investing activities'),
  financing: t('librefinance', 'Financing activities'),
  netResult: t('librefinance', 'Result of the period'),
  operatingTotal: t('librefinance', 'Cash from operating activities'),
  investingTotal: t('librefinance', 'Cash from investing activities'),
  financingTotal: t('librefinance', 'Cash from financing activities'),
  difference: t('librefinance', 'Not explained by the accounts above'),
  change: t('librefinance', 'Change in cash'),
  openingCash: t('librefinance', 'Cash at the start'),
  closingCash: t('librefinance', 'Cash at the end'),
}
const valid = computed(() => Boolean(from.value) && Boolean(to.value) && from.value <= to.value)
const lines = computed(() => shown.value ? cashFlowLines(shown.value, titles) : [])
const hasAmounts = computed(() => lines.value.some(line => line.type !== 'heading' && line.amountMinor !== 0))
const amount = value => formatLedgerMoney(value, shown.value.currency, undefined, shown.value.currencyPrecision)

async function load() {
  const spaceId = Number(activeId.value)
  if (!spaceId || !valid.value) return
  const token = ++generation
  busy.value = true
  error.value = ''
  try {
    const data = await financeApi('librefinance_reports', spaceId,
      '/cash-flow-statement?' + new URLSearchParams({ from: from.value, to: to.value }))
    if (token === generation) shown.value = data
  } catch (cause) {
    if (token !== generation) return
    shown.value = null
    error.value = cause?.response?.data?.error === 'invalid_period'
      ? t('librefinance', 'Choose a period of up to ten years.') : financeError(cause)
  } finally {
    if (token === generation) busy.value = false
  }
}
watch(activeId, () => {
  shown.value = null
  choosing.value = false
  stale = false
  load()
}, { immediate: true })
onBeforeUnmount(() => { generation++ })
function closeActivities() {
  choosing.value = false
  if (stale) load()
  stale = false
}

function openLedger(line) {
  const period = { from: shown.value.from, to: shown.value.to }
  emit('open-ledger', { accountId: line.accountId, from: period.from, through: period.to,
    statement: { kind: 'cash_flow_statement', ...period } })
}
const movedText = account => t('librefinance', '{account} (moved to another activity)', { account }, { escape: false, sanitize: false })
function download(spreadsheet) {
  const name = 'librefinance-cash-flow-statement-' + shown.value.from + '-' + shown.value.to
  if (!spreadsheet) {
    saveCsv(name, cashFlowCsv(lines.value, shown.value))
    return
  }
  saveXlsx(name, cashFlowSheet(lines.value, {
    title: t('librefinance', 'Cash flow statement'),
    period: t('librefinance', '{start} to {end}', { start: formatLedgerDate(shown.value.from), end: formatLedgerDate(shown.value.to) }, { escape: false, sanitize: false }),
    currency: t('librefinance', 'Amounts in {currency}', { currency: shown.value.currency }),
    code: t('librefinance', 'Code'), account: t('librefinance', 'Account'), amount: t('librefinance', 'Amount'), moved: movedText,
  }, shown.value.currencyPrecision))
}
</script>
<template>
  <section :aria-label="t('librefinance', 'Cash flow statement')">
    <form class="lf-filter-row lf-report-period" @submit.prevent="load">
      <LfDateField id="lf-cash-statement-from" v-model="from" :label="t('librefinance', 'Starts on')" />
      <LfDateField id="lf-cash-statement-to" v-model="to" :label="t('librefinance', 'Ends on')" />
      <NcButton variant="secondary" type="submit" :disabled="busy || !valid">{{ t('librefinance', 'Apply') }}</NcButton>
      <NcButton v-if="manager" variant="tertiary" @click="choosing = true">{{ t('librefinance', 'Activity of the accounts') }}</NcButton>
      <NcButton v-if="shown && hasAmounts" variant="tertiary" :disabled="busy" @click="download(false)">{{ t('librefinance', 'Export CSV') }}</NcButton>
      <NcButton v-if="shown && hasAmounts" variant="tertiary" :disabled="busy" @click="download(true)">{{ t('librefinance', 'Export XLSX') }}</NcButton>
    </form>
    <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
    <div v-if="busy" class="lf-loading" role="status"><NcLoadingIcon :size="30" /><p>{{ t('librefinance', 'Calculating report…') }}</p></div>
    <template v-else-if="shown">
      <NcNoteCard v-if="!shown.balanced" type="error">
        {{ t('librefinance', 'Part of the change in cash comes from memorandum or other accounts. Run the audit of inconsistencies.') }}
      </NcNoteCard>
      <NcEmptyContent v-if="!hasAmounts" :name="t('librefinance', 'No amounts in this period')" />
      <template v-else>
        <div class="lf-table-scroll"><table class="lf-data-table">
          <thead><tr><th>{{ t('librefinance', 'Account') }}</th><th class="lf-numeric">{{ t('librefinance', 'Amount') }}</th></tr></thead>
          <tbody><template v-for="line in lines" :key="line.type + line.key">
            <tr v-if="line.type === 'heading'"><th colspan="2" scope="colgroup">{{ line.name }}</th></tr>
            <tr v-else :data-line="line.key" :data-code="line.code">
              <td>
                <NcButton v-if="line.type === 'account'" variant="tertiary" size="small"
                  :title="t('librefinance', 'Show the entries of this account')" @click="openLedger(line)">{{ line.reclassified
                    ? movedText(line.code + ' · ' + line.name)
                    : line.code + ' · ' + line.name }}</NcButton>
                <strong v-else>{{ line.name }}</strong></td>
              <td class="lf-numeric"><component :is="line.type === 'total' ? 'strong' : 'span'">{{ amount(line.amountMinor) }}</component></td>
            </tr>
          </template></tbody>
        </table></div>
        <p class="lf-muted">{{ t('librefinance', 'A positive amount brings cash in. Cash is the total of the bank and cash accounts. An operation without cash, such as an asset bought with a loan, appears in both activities.') }}</p>
      </template>
    </template>
    <CashFlowActivitiesDialog :open="choosing" @close="closeActivities" @changed="stale = true" />
  </section>
</template>
