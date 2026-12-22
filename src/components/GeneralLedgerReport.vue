<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import LfContactName from './LfContactName.vue'
import LfDateField from './LfDateField.vue'
import LfSelect from './LfSelect.vue'
import { financeApi, financeError, memberCapitalPositions, memberEquityExportPage, memberEquityPostings, memberEquitySummary } from '../services/api.js'
import { memberEquityCsv } from '../reportCsv.js'
import { businessToday, formatLedgerDate } from '../date.js'
import { createGeneralLedgerExport, formatGeneralLedgerAmount, retryLedgerExportPage } from '../generalLedger.js'

const w = inject('lfWorkspace')
const today = businessToday()
const from = ref(today.slice(0, 4) + '-01-01')
const through = ref(today)
const accountId = ref(0)
const fromValid = ref(true)
const throughValid = ref(true)
const accountOptions = computed(() => w.accounts.value.map(a => ({ value: a.id, label: a.code + ' · ' + a.name })))
const authorized = computed(() => Number(w.space.value?.id) === Number(w.activeId.value)
  && w.modulesLoadedFor.value === Number(w.activeId.value)
  && w.modules.value.some(m => m.id === 'librefinance_reports' && m.enabled))
const exportAllowed = computed(() => authorized.value && ['auditor', 'operator', 'manager', 'owner'].includes(w.space.value?.role))
const valid = computed(() => authorized.value && accountOptions.value.some(a => a.value === accountId.value)
  && fromValid.value && throughValid.value && !!from.value && !!through.value && from.value <= through.value)
const report = ref(null)
const rows = ref([])
const cursor = ref(null)
const busy = ref(false)
const exporting = ref(false)
const error = ref('')
const journalOpen = ref(false)
const journal = ref(null)
const journalError = ref('')
let generation = 0
let journalGeneration = 0

function closeJournal() {
  journalGeneration++
  journalOpen.value = false
  journal.value = null
  journalError.value = ''
}
function clear() {
  generation++
  report.value = null
  rows.value = []
  cursor.value = null
  busy.value = false
  exporting.value = false
  error.value = ''
  closeJournal()
}
watch([w.activeId, authorized, () => w.space.value?.role], () => {
  clear()
  accountId.value = 0
}, { flush: 'sync' })
watch([accountId, from, through, fromValid, throughValid], clear, { flush: 'sync' })
onBeforeUnmount(clear)

function path(route, query, next = null) {
  const filters = new URLSearchParams({ accountId: String(query.account.id), from: query.from, through: query.through })
  if (query.snapshot) filters.set('snapshot', query.snapshot)
  if (next) {
    filters.set('afterDate', next.afterDate)
    filters.set('afterId', String(next.afterId))
  }
  return route + '?' + filters
}
function message(e) {
  if (e.response?.data?.error === 'ledger_report_changed') return t('librefinance', 'The ledger changed. Apply the report again before continuing.')
  if (e.response?.data?.error === 'ledger_report_busy') return t('librefinance', 'The ledger is busy. Try again in a moment.')
  return financeError(e)
}
function failure(e) {
  if (e.response?.data?.error !== 'ledger_report_busy') clear()
  error.value = message(e)
}
async function apply() {
  if (!valid.value || busy.value) return
  clear()
  const token = generation
  const target = Number(w.activeId.value)
  const query = { account: { id: accountId.value }, from: from.value, through: through.value }
  busy.value = true
  try {
    const page = await financeApi('librefinance_reports', target, path('/general-ledger', query))
    if (token !== generation) return
    report.value = page
    rows.value = page.rows
    cursor.value = page.nextCursor
  } catch (e) { if (token === generation) failure(e) }
  finally { if (token === generation) busy.value = false }
}
async function more() {
  if (!report.value || !cursor.value || busy.value || exporting.value || !authorized.value) return
  const token = generation
  const target = Number(w.activeId.value)
  busy.value = true
  error.value = ''
  try {
    const page = await financeApi('librefinance_reports', target, path('/general-ledger', report.value, cursor.value))
    if (token !== generation) return
    rows.value = [...rows.value, ...page.rows]
    cursor.value = page.nextCursor
  } catch (e) { if (token === generation) failure(e) }
  finally { if (token === generation) busy.value = false }
}
async function exportCsv() {
  if (!report.value || busy.value || exporting.value || !exportAllowed.value) return
  const token = generation
  const target = Number(w.activeId.value)
  const applied = report.value
  exporting.value = true
  error.value = ''
  try {
    const csv = createGeneralLedgerExport(applied)
    let next = null
    do {
      const url = path('/general-ledger/export', applied, next)
      const page = await retryLedgerExportPage(
        () => financeApi('librefinance_reports', target, url),
        () => token === generation && exportAllowed.value)
      if (!page || token !== generation || !exportAllowed.value) return
      csv.append(page)
      next = page.nextCursor
    } while (next !== null)
    const blob = new Blob(csv.finish(), { type: 'text/csv;charset=utf-8' })
    const url = URL.createObjectURL(blob)
    try {
      const anchor = document.createElement('a')
      anchor.href = url
      anchor.download = 'librefinance-general-ledger.csv'
      document.body.appendChild(anchor)
      anchor.click()
      anchor.remove()
    } finally { URL.revokeObjectURL(url) }
  } catch (e) { if (token === generation) failure(e) }
  finally { if (token === generation) exporting.value = false }
}
async function inspectJournal(id) {
  if (!authorized.value || !report.value) return
  const token = ++journalGeneration
  const target = Number(w.activeId.value)
  journalOpen.value = true
  journal.value = null
  journalError.value = ''
  try {
    const detail = await financeApi('librefinance_reports', target, '/general-ledger/journals/' + id)
    if (token === journalGeneration && authorized.value) journal.value = detail
  } catch (e) {
    if (token !== journalGeneration) return
    if ([403, 404].includes(e.response?.status)) failure(e)
    else journalError.value = message(e)
  }
}
const money = value => formatGeneralLedgerAmount(value, report.value.currency, report.value.currencyPrecision)

// Member capital and reserve view (#403): explicit attribution evidence only.
defineProps({ view: { type: String, default: 'ledger' } })
const meYear = ref(Number(today.slice(0, 4)))
const meContactId = ref(0)
const meDrillContactId = ref(0)
const meDrillMonth = ref(0)
const meDrillClass = ref('')
const meSummary = ref(null)
const meRows = ref([])
const meNext = ref(null)
const meDrillApplied = ref(null)
const meBusy = ref(false)
const meExporting = ref(false)
const meError = ref('')
let meGeneration = 0
let meApplied = null
// The full range accepted by the server (2000 to 2100); the current year stays the default.
const meYearOptions = computed(() => Array.from({ length: 101 }, (_, i) => ({ value: 2100 - i, label: String(2100 - i) })))
const meMemberOptions = computed(() => [
  { value: 0, label: t('librefinance', 'All members') },
  ...(w.contacts?.value ?? []).map(c => ({ value: Number(c.id), label: c.name, contact: c })),
])
const meDrillMemberOptions = computed(() => [
  { value: 0, label: t('librefinance', 'All members') },
  ...(meSummary.value?.members ?? []).map(m => ({ value: m.contactId, label: m.name,
    contact: w.contacts?.value.find(c => Number(c.id) === Number(m.contactId)) ?? { name: m.name } })),
])
const meMonthOptions = computed(() => [
  { value: 0, label: t('librefinance', 'All months') },
  ...Array.from({ length: 12 }, (_, i) => ({ value: i + 1, label: String(i + 1).padStart(2, '0') })),
])
const meClassOptions = computed(() => [
  { value: '', label: t('librefinance', 'Capital and reserve') },
  { value: 'capital', label: t('librefinance', 'Capital') },
  { value: 'reserve', label: t('librefinance', 'Reserve') },
])
const meReasons = {
  unattributed: t('librefinance', 'No attribution evidence'),
  posting_unavailable: t('librefinance', 'Ledger posting unavailable'),
  not_equity_account: t('librefinance', 'Posting is not on an equity account'),
  currency_mismatch: t('librefinance', 'Currency differs from the workspace currency'),
  contact_unavailable: t('librefinance', 'Member contact unavailable'),
  evidence_unavailable: t('librefinance', 'Source evidence unavailable or revoked'),
  invalid_attribution: t('librefinance', 'Invalid attribution'),
}
// An unknown currency scale is shown as unavailable; a precision is never guessed.
const meMoney = value => value === null || value === undefined || meSummary.value?.currencyPrecision == null
  ? t('librefinance', 'Unavailable')
  : formatGeneralLedgerAmount(value, meSummary.value.currency, meSummary.value.currencyPrecision)
function meClassLabel(classification) {
  if (classification === 'capital') return t('librefinance', 'Capital')
  return t('librefinance', 'Reserve')
}
function meCountedLabel(row) {
  if (row.counted) return t('librefinance', 'Yes')
  if (row.problem) return meReasons[row.problem] || row.problem
  return t('librefinance', 'Superseded by production')
}
// Imported member capital positions (cota parte): subscribed, paid in and unpaid per member.
const mcp = ref(null)
const mcpRows = ref([])
const mcpBusy = ref(false)
const mcpError = ref('')
let mcpGeneration = 0
const mcpMoney = value => value === null || value === undefined || mcp.value?.currencyPrecision == null
  ? t('librefinance', 'Unavailable')
  : formatGeneralLedgerAmount(value, mcp.value.currency, mcp.value.currencyPrecision)
function mcpReset() {
  mcpGeneration++
  mcp.value = null
  mcpRows.value = []
  mcpBusy.value = false
  mcpError.value = ''
}
watch([w.activeId, authorized, () => w.space.value?.role], mcpReset, { flush: 'sync' })
async function mcpLoad(more = false) {
  if (!authorized.value || mcpBusy.value || (more && !mcp.value?.nextCursor)) return
  const token = mcpGeneration
  const spaceId = Number(w.activeId.value)
  mcpBusy.value = true
  mcpError.value = ''
  try {
    const page = await memberCapitalPositions(spaceId, more ? mcp.value.nextCursor : 0)
    if (token !== mcpGeneration) return
    mcpRows.value = more ? [...mcpRows.value, ...page.positions] : page.positions
    mcp.value = page
  } catch (e) { if (token === mcpGeneration) mcpError.value = message(e) }
  finally { if (token === mcpGeneration) mcpBusy.value = false }
}
function meReset() {
  meGeneration++
  meSummary.value = null
  meRows.value = []
  meNext.value = null
  meDrillApplied.value = null
  meBusy.value = false
  meExporting.value = false
  meError.value = ''
  meApplied = null
}
function meFailure(e) {
  if (e.response?.data?.error !== 'ledger_report_busy') meReset()
  meError.value = message(e)
}
watch([w.activeId, authorized, () => w.space.value?.role], meReset, { flush: 'sync' })
watch([meYear, meContactId], meReset, { flush: 'sync' })
async function meApply() {
  if (!authorized.value || meBusy.value) return
  meReset()
  const token = meGeneration
  const spaceId = Number(w.activeId.value)
  const scope = { year: meYear.value, contactId: meContactId.value }
  meBusy.value = true
  try {
    const summary = await memberEquitySummary(spaceId, scope)
    if (token !== meGeneration) return
    meApplied = { spaceId, scope }
    meSummary.value = summary
    meDrillContactId.value = meContactId.value
  } catch (e) { if (token === meGeneration) meFailure(e) }
  finally { if (token === meGeneration) meBusy.value = false }
}
function meDrillScope() {
  return { year: meApplied.scope.year, contactId: meDrillContactId.value, month: meDrillMonth.value,
    classification: meDrillClass.value }
}
async function meDrill() {
  if (!meApplied || meBusy.value || meApplied.spaceId !== Number(w.activeId.value)) return
  const token = meGeneration
  const scope = meDrillScope()
  meBusy.value = true
  meError.value = ''
  try {
    const page = await memberEquityPostings(meApplied.spaceId, scope)
    if (token !== meGeneration) return
    meDrillApplied.value = { ...scope, snapshot: page.snapshot }
    meRows.value = page.items
    meNext.value = page.nextAfterId
  } catch (e) { if (token === meGeneration) meFailure(e) }
  finally { if (token === meGeneration) meBusy.value = false }
}
async function meMore() {
  if (!meApplied || !meDrillApplied.value || !meNext.value || meBusy.value || meExporting.value) return
  const token = meGeneration
  meBusy.value = true
  try {
    const page = await memberEquityPostings(meApplied.spaceId, meDrillApplied.value, meNext.value)
    if (token !== meGeneration) return
    meRows.value = [...meRows.value, ...page.items]
    meNext.value = page.nextAfterId
  } catch (e) { if (token === meGeneration) meFailure(e) }
  finally { if (token === meGeneration) meBusy.value = false }
}
async function meExport() {
  if (!meApplied || meBusy.value || meExporting.value || !exportAllowed.value) return
  const token = meGeneration
  const scope = meDrillApplied.value ?? { year: meApplied.scope.year, contactId: meApplied.scope.contactId, month: 0, classification: '' }
  meExporting.value = true
  meError.value = ''
  try {
    const items = []
    let next = 0
    let snapshot = ''
    do {
      // Every continuation carries the first page's fingerprint: a changed attribution or
      // evidence state is refused (409) and the partial export is discarded.
      const page = await memberEquityExportPage(meApplied.spaceId, { ...scope, snapshot }, next)
      if (token !== meGeneration || !exportAllowed.value) return
      snapshot = page.snapshot
      items.push(...page.items)
      next = page.nextAfterId
    } while (next !== null)
    const blob = new Blob([memberEquityCsv(items)], { type: 'text/csv;charset=utf-8' })
    const url = URL.createObjectURL(blob)
    try {
      const anchor = document.createElement('a')
      anchor.href = url
      anchor.download = 'librefinance-member-equity-' + scope.year + '.csv'
      document.body.appendChild(anchor)
      anchor.click()
      anchor.remove()
    } finally { URL.revokeObjectURL(url) }
  } catch (e) { if (token === meGeneration) meFailure(e) }
  finally { if (token === meGeneration) meExporting.value = false }
}
</script>
<template>
  <section v-if="view === 'member_equity'" class="lf-general-ledger lf-member-equity" :aria-label="t('librefinance', 'Member capital and reserve')">
    <form class="lf-filter-row lf-report-period lf-ledger-period" @submit.prevent="meApply">
      <LfSelect id="lf-member-equity-year" v-model="meYear" :label="t('librefinance', 'Competence year')" :options="meYearOptions" />
      <LfSelect id="lf-member-equity-member" v-model="meContactId" :label="t('librefinance', 'Member')" :options="meMemberOptions" />
      <NcButton v-if="w.contactNextAfterId?.value" id="lf-member-equity-more-contacts" variant="tertiary"
        @click="w.loadMoreCatalog('contacts')">{{ t('librefinance', 'Load more contacts') }}</NcButton>
      <NcButton variant="secondary" type="submit" :disabled="!authorized || meBusy">{{ t('librefinance', 'Apply year') }}</NcButton>
    </form>
    <p class="lf-muted">{{ t('librefinance', 'Built only from explicit attribution evidence. Nothing is inferred from a description, payment date or ledger category. A refund reduces the balance; postings without attribution are listed as unresolved and are never counted or shown as zero.') }}</p>
    <NcNoteCard v-if="meError" type="error" role="alert">{{ meError }}</NcNoteCard>
    <div v-if="meBusy && !meSummary" class="lf-loading"><NcLoadingIcon :size="30" /><p>{{ t('librefinance', 'Calculating report…') }}</p></div>
    <template v-if="meSummary">
      <div class="lf-report-metrics lf-ledger-metrics">
        <div><span>{{ t('librefinance', 'Capital') }}</span><strong>{{ meMoney(meSummary.capitalMinor) }}</strong></div>
        <div><span>{{ t('librefinance', 'Reserve') }}</span><strong>{{ meMoney(meSummary.reserveMinor) }}</strong></div>
      </div>
      <NcNoteCard v-if="meSummary.supersededAnnualCount > 0" type="info">
        {{ t('librefinance', '{count} annual supplement rows were not counted because production evidence covers the same member and month.', { count: meSummary.supersededAnnualCount }) }}
      </NcNoteCard>
      <NcNoteCard v-if="meSummary.unresolvedCount > 0" type="warning" role="status">
        {{ t('librefinance', '{count} equity postings have no verified attribution and are not included in the totals.', { count: meSummary.unresolvedCount }) }}
      </NcNoteCard>
      <div v-if="meSummary.members.length" class="lf-table-scroll"><table class="lf-data-table lf-ledger-table">
        <thead><tr><th>{{ t('librefinance', 'Member') }}</th>
          <th class="lf-numeric">{{ t('librefinance', 'Capital') }}</th>
          <th class="lf-numeric">{{ t('librefinance', 'Reserve') }}</th></tr></thead>
        <tbody><tr v-for="member in meSummary.members" :key="member.contactId">
          <td>{{ member.name }}</td><td class="lf-numeric">{{ meMoney(member.capitalMinor) }}</td>
          <td class="lf-numeric">{{ meMoney(member.reserveMinor) }}</td>
        </tr></tbody>
      </table></div>
      <NcEmptyContent v-else :name="t('librefinance', 'No attributed member movements in this year')" />
      <div class="lf-table-scroll"><table class="lf-data-table lf-ledger-table">
        <thead><tr><th>{{ t('librefinance', 'Month') }}</th>
          <th class="lf-numeric">{{ t('librefinance', 'Capital') }}</th>
          <th class="lf-numeric">{{ t('librefinance', 'Reserve') }}</th></tr></thead>
        <tbody><tr v-for="row in meSummary.months" :key="row.month">
          <td>{{ String(row.month).padStart(2, '0') }}</td><td class="lf-numeric">{{ meMoney(row.capitalMinor) }}</td>
          <td class="lf-numeric">{{ meMoney(row.reserveMinor) }}</td>
        </tr></tbody>
      </table></div>
      <h3>{{ t('librefinance', 'Unresolved attribution') }}</h3>
      <div v-if="meSummary.unresolved.length" class="lf-table-scroll"><table class="lf-data-table lf-ledger-table">
        <thead><tr>
          <th>{{ t('librefinance', 'Date') }}</th>
          <th>{{ t('librefinance', 'Journal') }}</th>
          <th>{{ t('librefinance', 'Description') }}</th>
          <th class="lf-numeric">{{ t('librefinance', 'Signed amount') }}</th>
          <th>{{ t('librefinance', 'Reason') }}</th>
        </tr></thead>
        <tbody><tr v-for="row in meSummary.unresolved" :key="row.postingId">
          <td><time v-if="row.date" :datetime="row.date">{{ formatLedgerDate(row.date) }}</time></td>
          <td>#{{ row.journalId }}</td><td>{{ row.memo }}</td>
          <td class="lf-numeric">{{ meMoney(row.amountMinor) }}</td>
          <td>{{ meReasons[row.reason] || row.reason }}</td>
        </tr></tbody>
      </table></div>
      <p v-else class="lf-muted">{{ t('librefinance', 'No unresolved attribution in this year.') }}</p>
      <h3>{{ t('librefinance', 'Source postings') }}</h3>
      <form class="lf-filter-row lf-report-period lf-ledger-period" @submit.prevent="meDrill">
        <LfSelect id="lf-member-equity-drill-member" v-model="meDrillContactId" :label="t('librefinance', 'Member')" :options="meDrillMemberOptions" />
        <LfSelect id="lf-member-equity-drill-month" v-model="meDrillMonth" :label="t('librefinance', 'Month')" :options="meMonthOptions" />
        <LfSelect id="lf-member-equity-drill-class" v-model="meDrillClass" :label="t('librefinance', 'Classification')" :options="meClassOptions" />
        <NcButton variant="secondary" type="submit" :disabled="meBusy || meExporting">{{ t('librefinance', 'Show source postings') }}</NcButton>
      </form>
      <div class="lf-report-actions lf-ledger-actions">
        <NcButton v-if="exportAllowed" :disabled="meBusy || meExporting" @click="meExport">
          {{ meExporting ? t('librefinance', 'Exporting complete ledger…') : t('librefinance', 'Export CSV') }}
        </NcButton>
      </div>
      <div v-if="meRows.length" class="lf-table-scroll"><table class="lf-data-table lf-ledger-table">
        <thead><tr>
          <th>{{ t('librefinance', 'Date') }}</th>
          <th>{{ t('librefinance', 'Member') }}</th>
          <th>{{ t('librefinance', 'Month') }}</th>
          <th>{{ t('librefinance', 'Classification') }}</th>
          <th>{{ t('librefinance', 'Journal') }}</th>
          <th>{{ t('librefinance', 'Posting') }}</th>
          <th>{{ t('librefinance', 'Evidence') }}</th>
          <th class="lf-numeric">{{ t('librefinance', 'Signed amount') }}</th>
          <th>{{ t('librefinance', 'Counted') }}</th>
        </tr></thead>
        <tbody><tr v-for="row in meRows" :key="row.attributionId">
          <td><time v-if="row.date" :datetime="row.date">{{ formatLedgerDate(row.date) }}</time></td>
          <td><LfContactName :id="row.contactId" :name="row.contactName" /></td><td>{{ String(row.month).padStart(2, '0') }}</td>
          <td>{{ meClassLabel(row.classification) }}</td>
          <td>#{{ row.journalId }}</td><td>#{{ row.postingId }}</td><td>{{ row.evidenceId }}</td>
          <td class="lf-numeric">{{ meMoney(row.equityMinor) }}</td>
          <td>{{ meCountedLabel(row) }}</td>
        </tr></tbody>
      </table></div>
      <div v-if="meNext" class="lf-table-footer"><NcButton :disabled="meBusy || meExporting" @click="meMore">{{ t('librefinance', 'Load more') }}</NcButton></div>
    </template>
    <h3>{{ t('librefinance', 'Imported capital subscriptions') }}</h3>
    <p class="lf-muted">{{ t('librefinance', 'Subscribed and paid-in member capital imported from the source system, posted to the ledger and attributed to each member.') }}</p>
    <NcButton id="lf-member-capital-load" variant="secondary" :disabled="!authorized || mcpBusy" @click="mcpLoad(false)">{{ t('librefinance', 'Show capital subscriptions') }}</NcButton>
    <NcNoteCard v-if="mcpError" type="error" role="alert">{{ mcpError }}</NcNoteCard>
    <template v-if="mcp">
      <div class="lf-report-metrics lf-ledger-metrics">
        <div><span>{{ t('librefinance', 'Members') }}</span><strong>{{ mcp.totals.count }}</strong></div>
        <div><span>{{ t('librefinance', 'Subscribed') }}</span><strong>{{ mcpMoney(mcp.totals.subscribedMinor) }}</strong></div>
        <div><span>{{ t('librefinance', 'Paid in') }}</span><strong>{{ mcpMoney(mcp.totals.paidInMinor) }}</strong></div>
        <div><span>{{ t('librefinance', 'Unpaid') }}</span><strong>{{ mcpMoney(mcp.totals.unpaidMinor) }}</strong></div>
      </div>
      <div v-if="mcpRows.length" class="lf-table-scroll"><table class="lf-data-table lf-ledger-table lf-member-capital-table">
        <thead><tr>
          <th>{{ t('librefinance', 'Member') }}</th>
          <th>{{ t('librefinance', 'Date') }}</th>
          <th class="lf-numeric">{{ t('librefinance', 'Subscribed') }}</th>
          <th class="lf-numeric">{{ t('librefinance', 'Paid in') }}</th>
          <th class="lf-numeric">{{ t('librefinance', 'Unpaid') }}</th>
          <th>{{ t('librefinance', 'Journal') }}</th>
        </tr></thead>
        <tbody><tr v-for="row in mcpRows" :key="row.id">
          <td><LfContactName v-if="row.contactName" :id="row.contactId" :name="row.contactName" /><template v-else>{{ t('librefinance', 'Member contact unavailable') }}</template></td>
          <td><time :datetime="row.asOf">{{ formatLedgerDate(row.asOf) }}</time></td>
          <td class="lf-numeric">{{ mcpMoney(row.subscribedMinor) }}</td>
          <td class="lf-numeric">{{ mcpMoney(row.paidInMinor) }}</td>
          <td class="lf-numeric">{{ mcpMoney(row.unpaidMinor) }}</td>
          <td>#{{ row.journalId }}</td>
        </tr></tbody>
      </table></div>
      <NcEmptyContent v-else :name="t('librefinance', 'No imported capital subscriptions')" />
      <div v-if="mcp.hasMore" class="lf-table-footer"><NcButton :disabled="mcpBusy" @click="mcpLoad(true)">{{ t('librefinance', 'Load more') }}</NcButton></div>
    </template>
  </section>
  <section v-else class="lf-general-ledger" :aria-label="t('librefinance', 'General ledger')">
    <form class="lf-filter-row lf-report-period lf-ledger-period" @submit.prevent="apply">
      <LfSelect id="lf-ledger-account" v-model="accountId" :label="t('librefinance', 'Account')"
        :options="[{ value: 0, label: t('librefinance', 'Select an account') }, ...accountOptions]" />
      <LfDateField id="lf-ledger-from" v-model="from" @validity-change="fromValid = $event" :label="t('librefinance', 'From')" />
      <LfDateField id="lf-ledger-through" v-model="through" @validity-change="throughValid = $event" :label="t('librefinance', 'Through')" />
      <NcButton variant="secondary" type="submit" :disabled="!valid || busy">{{ t('librefinance', 'Apply period') }}</NcButton>
    </form>
    <p class="lf-muted">{{ t('librefinance', 'Posted ledger only. Debits increase the signed balance and credits decrease it. No cash or accrual conversion is performed.') }}</p>
    <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
    <div v-if="busy && !report" class="lf-loading"><NcLoadingIcon :size="30" /><p>{{ t('librefinance', 'Calculating report…') }}</p></div>
    <template v-if="report">
      <p class="lf-muted">{{ report.account.code }} · {{ report.account.name }} · {{ report.currency }} ·
        <time :datetime="report.from">{{ formatLedgerDate(report.from) }}</time> –
        <time :datetime="report.through">{{ formatLedgerDate(report.through) }}</time>
      </p>
      <div class="lf-report-metrics lf-ledger-metrics">
        <div><span>{{ t('librefinance', 'Opening balance') }}</span><strong>{{ money(report.openingMinor) }}</strong></div>
        <div><span>{{ t('librefinance', 'Closing balance') }}</span><strong>{{ money(report.closingMinor) }}</strong></div>
      </div>
      <div class="lf-report-actions lf-ledger-actions">
        <p class="lf-muted">{{ t('librefinance', 'Showing {loaded} of {total} posted rows.', { loaded: rows.length, total: report.rowCount }) }}</p>
        <NcButton v-if="exportAllowed" :disabled="busy || exporting" @click="exportCsv">
          {{ exporting ? t('librefinance', 'Exporting complete ledger…') : t('librefinance', 'Export CSV') }}
        </NcButton>
      </div>
      <p v-if="exportAllowed" class="lf-muted">{{ t('librefinance', 'The CSV includes every row of the applied period in exact minor units. Import the integer columns as text to preserve all digits in spreadsheets.') }}</p>
      <div v-if="rows.length" class="lf-table-scroll"><table class="lf-data-table lf-ledger-table">
        <thead><tr><th>{{ t('librefinance', 'Date') }}</th>
          <th>{{ t('librefinance', 'Journal') }}</th>
          <th>{{ t('librefinance', 'Description') }}</th>
          <th class="lf-numeric">{{ t('librefinance', 'Debit') }}</th>
          <th class="lf-numeric">{{ t('librefinance', 'Credit') }}</th>
          <th class="lf-numeric">{{ t('librefinance', 'Running balance') }}</th></tr></thead>
        <tbody><tr v-for="row in rows" :key="row.postingId">
          <td><time :datetime="row.date">{{ formatLedgerDate(row.date) }}</time></td>
          <td><NcButton variant="tertiary" @click="inspectJournal(row.journalId)">#{{ row.journalId }}</NcButton>
            <NcButton v-if="row.reversedJournalId" variant="tertiary" @click="inspectJournal(row.reversedJournalId)">
              {{ t('librefinance', 'Reversal of #{id}', { id: row.reversedJournalId }) }}
            </NcButton></td>
          <td>{{ row.memo }}</td><td class="lf-numeric">{{ money(row.debitMinor) }}</td>
          <td class="lf-numeric">{{ money(row.creditMinor) }}</td><td class="lf-numeric">{{ money(row.runningMinor) }}</td>
        </tr></tbody>
      </table></div>
      <NcEmptyContent v-else :name="t('librefinance', 'No movements in this period')" />
      <div v-if="cursor" class="lf-table-footer"><NcButton :disabled="busy || exporting" @click="more">{{ t('librefinance', 'Load more') }}</NcButton></div>
    </template>
    <NcDialog :open="journalOpen" :name="t('librefinance', 'Posted journal')" size="normal" content-classes="lf-finance-dialog-content"
      @update:open="!$event && closeJournal()">
      <NcNoteCard v-if="journalError" type="error" role="alert">{{ journalError }}</NcNoteCard>
      <div v-else-if="!journal" class="lf-loading"><NcLoadingIcon :size="30" /></div>
      <template v-else>
        <h3>#{{ journal.id }} · {{ formatLedgerDate(journal.date) }}</h3><p>{{ journal.memo }}</p>
        <NcButton v-if="journal.reversedJournalId" variant="tertiary" @click="inspectJournal(journal.reversedJournalId)">
          {{ t('librefinance', 'Reversal of #{id}', { id: journal.reversedJournalId }) }}
        </NcButton>
        <div class="lf-table-scroll"><table class="lf-data-table lf-ledger-journal-table">
          <thead><tr><th>{{ t('librefinance', 'Account') }}</th>
          <th class="lf-numeric">{{ t('librefinance', 'Signed amount') }}</th></tr></thead>
          <tbody><tr v-for="(posting, index) in journal.postings" :key="index">
            <td>{{ posting.code }} · {{ posting.name }}</td>
            <td class="lf-numeric">{{ formatGeneralLedgerAmount(posting.amountMinor, posting.currency, report.currencyPrecision) }}</td>
          </tr></tbody>
        </table></div>
      </template>
    </NcDialog>
  </section>
</template>

<style scoped>
#librefinance-app .lf-ledger-period {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  align-items: end;
}
#librefinance-app .lf-ledger-period > :deep(.lf-field) {
  grid-column: 1 / -1;
  min-width: 0;
  max-width: none;
}
#librefinance-app .lf-ledger-period > :deep(*) { min-width: 0; }
#librefinance-app .lf-ledger-period > :deep(button[type="submit"]) { justify-self: start; }
#librefinance-app .lf-ledger-metrics { grid-template-columns: repeat(2, minmax(0, 1fr)); }
.lf-ledger-actions { display: flex; gap: 8px; flex-wrap: wrap; justify-content: space-between; align-items: center; }
#librefinance-app .lf-ledger-table :is(th, td) { padding-inline: 7px; }
.lf-ledger-table td:nth-child(3) { overflow-wrap: anywhere; min-width: 90px; }
.lf-ledger-journal-table { width: 100%; }
.lf-ledger-journal-table :is(th, td) { padding: 8px; text-align: start; border-bottom: 1px solid var(--color-border); }
.lf-ledger-journal-table .lf-numeric { text-align: end; font-variant-numeric: tabular-nums; }
@media (max-width: 670px) {
  #librefinance-app .lf-ledger-period, #librefinance-app .lf-ledger-metrics {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
