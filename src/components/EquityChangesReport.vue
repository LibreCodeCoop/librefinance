<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Every equity account from its opening to its closing balance in a period.
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import LfDateField from './LfDateField.vue'
import { businessToday, formatLedgerDate } from '../date.js'
import { equityColumns, equityCsv, equityLines, equitySheet } from '../equityChanges.js'
import { formatLedgerMoney } from '../money.js'
import { saveCsv, saveXlsx } from '../saveFile.js'
import { financeApi, financeError } from '../services/api.js'

const props = defineProps({
  // Filters to start from, when the person returns from the ledger of an account.
  initial: { type: Object, default: null },
})
const emit = defineEmits(['open-ledger'])
const { activeId } = inject('lfWorkspace')
const today = businessToday()
const from = ref(props.initial?.from ?? today.slice(0, 4) + '-01-01')
const to = ref(props.initial?.to ?? today)
const shown = ref(null)
const busy = ref(false)
const error = ref('')
let generation = 0

const titles = {
  unclosedResult: t('librefinance', 'Result not closed yet'),
  totals: t('librefinance', 'Total equity'),
}
const columns = {
  openingMinor: t('librefinance', 'Opening balance'),
  resultMinor: t('librefinance', 'Result of the period'),
  transferredMinor: t('librefinance', 'Year-end closing'),
  otherMinor: t('librefinance', 'Other movements'),
  closingMinor: t('librefinance', 'Closing balance'),
}
const valid = computed(() => Boolean(from.value) && Boolean(to.value) && from.value <= to.value)
const lines = computed(() => shown.value ? equityLines(shown.value, titles) : [])
const hasAmounts = computed(() => lines.value.some(line => equityColumns.some(column => line[column] !== 0)))
const amount = value => formatLedgerMoney(value, shown.value.currency, undefined, shown.value.currencyPrecision)

async function load() {
  const spaceId = Number(activeId.value)
  if (!spaceId || !valid.value) return
  const token = ++generation
  busy.value = true
  error.value = ''
  try {
    const data = await financeApi('librefinance_reports', spaceId,
      '/equity-changes?' + new URLSearchParams({ from: from.value, to: to.value }))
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
  load()
}, { immediate: true })
onBeforeUnmount(() => { generation++ })

function openLedger(line) {
  const period = { from: shown.value.from, to: shown.value.to }
  emit('open-ledger', { accountId: line.accountId, from: period.from, through: period.to,
    statement: { kind: 'equity_changes', ...period } })
}
function download(spreadsheet) {
  const name = 'librefinance-equity-changes-' + shown.value.from + '-' + shown.value.to
  if (!spreadsheet) {
    saveCsv(name, equityCsv(lines.value, shown.value))
    return
  }
  saveXlsx(name, equitySheet(lines.value, {
    title: t('librefinance', 'Statement of changes in equity'),
    period: t('librefinance', '{start} to {end}', { start: formatLedgerDate(shown.value.from), end: formatLedgerDate(shown.value.to) }, { escape: false, sanitize: false }),
    currency: t('librefinance', 'Amounts in {currency}', { currency: shown.value.currency }),
    code: t('librefinance', 'Code'), account: t('librefinance', 'Account'), columns,
  }, shown.value.currencyPrecision))
}
</script>
<template>
  <section :aria-label="t('librefinance', 'Statement of changes in equity')">
    <form class="lf-filter-row lf-report-period" @submit.prevent="load">
      <LfDateField id="lf-equity-from" v-model="from" :label="t('librefinance', 'Starts on')" />
      <LfDateField id="lf-equity-to" v-model="to" :label="t('librefinance', 'Ends on')" />
      <NcButton variant="secondary" type="submit" :disabled="busy || !valid">{{ t('librefinance', 'Apply') }}</NcButton>
      <NcButton v-if="shown && hasAmounts" variant="tertiary" :disabled="busy" @click="download(false)">{{ t('librefinance', 'Export CSV') }}</NcButton>
      <NcButton v-if="shown && hasAmounts" variant="tertiary" :disabled="busy" @click="download(true)">{{ t('librefinance', 'Export XLSX') }}</NcButton>
    </form>
    <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
    <div v-if="busy" class="lf-loading" role="status"><NcLoadingIcon :size="30" /><p>{{ t('librefinance', 'Calculating report…') }}</p></div>
    <template v-else-if="shown">
      <NcEmptyContent v-if="!hasAmounts" :name="t('librefinance', 'No amounts in this period')" />
      <template v-else>
        <div class="lf-table-scroll"><table class="lf-data-table">
          <thead><tr><th>{{ t('librefinance', 'Account') }}</th>
            <th v-for="column in equityColumns" :key="column" class="lf-numeric">{{ columns[column] }}</th></tr></thead>
          <tbody>
            <tr v-for="line in lines" :key="line.type + line.key" :data-line="line.code ?? line.key">
              <td :style="line.depth ? { paddingInlineStart: 12 + line.depth * 18 + 'px' } : null">
                <NcButton v-if="line.type === 'account' && !line.group" variant="tertiary" size="small"
                  :title="t('librefinance', 'Show the entries of this account')" @click="openLedger(line)">{{ line.code }} · {{ line.name }}</NcButton>
                <strong v-else>{{ line.code ? line.code + ' · ' + line.name : line.name }}</strong></td>
              <td v-for="column in equityColumns" :key="column" class="lf-numeric">
                <component :is="line.type === 'total' || line.group ? 'strong' : 'span'">{{ amount(line[column]) }}</component></td>
            </tr>
          </tbody>
        </table></div>
        <p class="lf-muted">{{ t('librefinance', 'The totals match the equity of the balance sheet at the start and at the end of the period.') }}</p>
      </template>
    </template>
  </section>
</template>
<style scoped>
/* Column titles wrap between words only; a narrow screen scrolls the table. */
th { overflow-wrap: normal; word-break: normal; }
</style>
