<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { getCanonicalLocale, t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import { mdiPlus, mdiChartLine, mdiCashMultiple, mdiTableLarge, mdiPencilOutline, mdiArchiveOutline, mdiDeleteOutline } from '@mdi/js'
import LfPageHeader from '../components/LfPageHeader.vue'
import LfDateField from '../components/LfDateField.vue'
import LfSelect from '../components/LfSelect.vue'
import LfContactSelect from '../components/LfContactSelect.vue'
import CashFlowStatementReport from '../components/CashFlowStatementReport.vue'
import EquityChangesReport from '../components/EquityChangesReport.vue'
import FinancialStatementReport from '../components/FinancialStatementReport.vue'
import GeneralLedgerReport from '../components/GeneralLedgerReport.vue'
import JournalBookReport from '../components/JournalBookReport.vue'
import ProjectedCashFlowReport from '../components/ProjectedCashFlowReport.vue'
import { businessToday, formatLedgerDate } from '../date.js'
import { categoryFilterOptions } from '../listFilterOptions.js'
import { auditAmountLabel, auditFindingLabel, auditRecordLabel } from '../auditFindings.js'
import { projectedMonthLabel } from '../projectedCashFlow.js'
import CategoryBreakdown from '../components/CategoryBreakdown.vue'
import LfContactName from '../components/LfContactName.vue'
import { formatGeneralLedgerAmount, retryLedgerExportPage } from '../generalLedger.js'
import { auditInconsistenciesCsv, cashFlowCsv, financialSummaryCsv } from '../reportCsv.js'
import { ageingDetail, ageingExportPage, ageingSummary, auditInconsistencies, financeApi, financeError,
  financialSummary, financialSummaryDetail, financialSummaryExportPage } from '../services/api.js'
const w = inject('lfWorkspace')
const { activeId, money, manager } = w
const today = businessToday()
const startYear = today.slice(0, 4) + '-01-01'
const reportKinds = [
  { value: 'profit_loss', label: t('librefinance', 'Profit and loss for the period'), help: t('librefinance', 'Income, expenses and result by period'), icon: mdiChartLine },
  { value: 'cash_flow', label: t('librefinance', 'Actual cash flow'), help: t('librefinance', 'Cash inflows, outflows and ledger balance'), icon: mdiCashMultiple },
  { value: 'projected_cash_flow', label: t('librefinance', 'Projected cash flow'), help: t('librefinance', 'What comes in and goes out by month, from open receivables, payables and drafts'), icon: mdiCashMultiple },
  { value: 'income_statement', label: t('librefinance', 'Income statement'), help: t('librefinance', 'Revenue, expenses and result of a period by ledger account'), icon: mdiChartLine },
  { value: 'balance_sheet', label: t('librefinance', 'Balance sheet'), help: t('librefinance', 'Assets, liabilities and equity at a date'), icon: mdiTableLarge },
  { value: 'equity_changes', label: t('librefinance', 'Statement of changes in equity'), help: t('librefinance', 'Opening balance, result, closing and other movements of equity in a period'), icon: mdiTableLarge },
  { value: 'cash_flow_statement', label: t('librefinance', 'Cash flow statement'), help: t('librefinance', 'From the result to the change in cash, by operating, investing and financing activity'), icon: mdiCashMultiple },
  { value: 'trial_balance', label: t('librefinance', 'Trial balance'), help: t('librefinance', 'Ledger balance by account and class'), icon: mdiTableLarge },
  { value: 'general_ledger', label: t('librefinance', 'General ledger'), help: t('librefinance', 'Posted movements and running balance by account'), icon: mdiTableLarge },
  { value: 'journal_book', label: t('librefinance', 'Journal book'), help: t('librefinance', 'Every entry of a period in date order, with debits and credits'), icon: mdiTableLarge },
  { value: 'ageing', label: t('librefinance', 'Ageing of payables and receivables'), help: t('librefinance', 'Outstanding balances by days past due at a cutoff date'), icon: mdiTableLarge },
  { value: 'member_equity', label: t('librefinance', 'Member capital and reserve'), help: t('librefinance', 'Capital and reserve by member and competence month from explicit attribution evidence'), icon: mdiTableLarge },
  { value: 'financial_summary', label: t('librefinance', 'Income, expense and tax summaries'), help: t('librefinance', 'Summaries by basis, currency and category with drill-down and export'), icon: mdiChartLine },
  { value: 'audit', label: t('librefinance', 'Audit of inconsistencies'), help: t('librefinance', 'Read-only checks of categories, documents, settlements, fiscal periods and bank lines'), icon: mdiTableLarge },
]
// Live, non-saveable views: they read their own endpoints with their own filters.
const liveReportKinds = ['journal_book', 'income_statement', 'balance_sheet', 'equity_changes', 'cash_flow_statement', 'general_ledger', 'projected_cash_flow', 'ageing', 'member_equity', 'financial_summary', 'audit']
const savedReportKinds = reportKinds.filter(item => !liveReportKinds.includes(item.value))

// Ageing report: read-only management view; no collection, reminder or posting.
const ageingBucketLabels = {
  not_due: t('librefinance', 'Not due'),
  days_1_30: t('librefinance', '1-30 days past due'),
  days_31_60: t('librefinance', '31-60 days past due'),
  days_61_90: t('librefinance', '61-90 days past due'),
  over_90: t('librefinance', 'Over 90 days past due'),
}
const ageingStateLabels = {
  outstanding: t('librefinance', 'Outstanding'),
  verified_zero: t('librefinance', 'Verified zero balance'),
  verified_cancelled: t('librefinance', 'Verified cancellation'),
  evidence_unavailable: t('librefinance', 'Evidence unavailable'),
}
const ageingReasonLabels = {
  cancelled_without_effective_date: t('librefinance', 'Cancelled; the cancellation has no effective date, so the balance at the cutoff cannot be proven.'),
  cancelled_without_verified_evidence: t('librefinance', 'Cancelled; the recorded cancellation evidence is duplicated or contradictory, so the balance at the cutoff cannot be proven.'),
  settlement_history_incomplete: t('librefinance', 'The dated settlements do not add up to the recorded payments, so the balance at the cutoff cannot be proven.'),
}
const ageingAsOf = ref(today)
const ageingDirection = ref('receivable')
const ageingCurrency = ref('')
const ageingPartyId = ref(0)
const ageingSummaryData = ref(null)
const ageingRows = ref([])
const ageingNext = ref(null)
const ageingBusy = ref(false)
const ageingOpenOnly = ref(true)
const ageingExporting = ref(false)
const ageingError = ref('')
let ageingGeneration = 0
let ageingApplied = null
const ageingDirectionOptions = [
  { value: 'receivable', label: t('librefinance', 'Receivables') },
  { value: 'payable', label: t('librefinance', 'Payables') },
]
const ageingAmount = (minor, currency) => money(minor, { currency })
/** Oldest due date first: who has been late the longest comes on top. */
const ageingSortedRows = computed(() => [...ageingRows.value].sort((a, b) =>
  a.dueOn.localeCompare(b.dueOn) || a.id - b.id))
const ageingDetailScope = scope => ({ ...scope, openOnly: ageingOpenOnly.value })
function ageingScope() {
  return { asOf: ageingAsOf.value, direction: ageingDirection.value,
    partyId: Number(ageingPartyId.value) || 0, currency: ageingCurrency.value.trim().toUpperCase() }
}
function resetAgeing() {
  ageingGeneration++
  ageingSummaryData.value = null
  ageingRows.value = []
  ageingNext.value = null
  ageingBusy.value = false
  ageingExporting.value = false
  ageingError.value = ''
  ageingApplied = null
}
async function applyAgeing() {
  if (ageingBusy.value || !/^\d{4}-\d{2}-\d{2}$/.test(ageingAsOf.value)) return
  resetAgeing()
  const token = ageingGeneration
  const spaceId = Number(activeId.value)
  const scope = ageingScope()
  ageingBusy.value = true
  try {
    // Sequential: concurrent reads of one workspace compete for the report budget and can be refused as busy.
    const summary = await ageingSummary(spaceId, scope)
    const page = await ageingDetail(spaceId, ageingDetailScope(scope))
    if (token !== ageingGeneration) return
    ageingApplied = { spaceId, scope }
    ageingSummaryData.value = summary
    ageingRows.value = page.items
    ageingNext.value = page.nextAfterId
  } catch (e) { if (token === ageingGeneration) ageingError.value = financeError(e) }
  finally { if (token === ageingGeneration) ageingBusy.value = false }
}
async function moreAgeing() {
  if (!ageingApplied || !ageingNext.value || ageingBusy.value || ageingApplied.spaceId !== Number(activeId.value)) return
  const token = ageingGeneration
  ageingBusy.value = true
  try {
    // The cursor continues the SAME applied scope and cutoff, never the form.
    const page = await ageingDetail(ageingApplied.spaceId, ageingDetailScope(ageingApplied.scope), ageingNext.value)
    if (token !== ageingGeneration) return
    ageingRows.value = [...ageingRows.value, ...page.items]
    ageingNext.value = page.nextAfterId
  } catch (e) { if (token === ageingGeneration) ageingError.value = financeError(e) }
  finally { if (token === ageingGeneration) ageingBusy.value = false }
}
function csvCell(value) {
  let text = value === null || value === undefined ? '' : String(value)
  // Neutralize spreadsheet formulas in free text.
  if (/^[=+\-@\t\r]/.test(text) && !/^-?\d+$/.test(text)) text = "'" + text
  return '"' + text.replace(/"/g, '""') + '"'
}
async function exportAgeing() {
  if (!ageingApplied || ageingBusy.value || ageingExporting.value || ageingApplied.spaceId !== Number(activeId.value)) return
  const token = ageingGeneration
  const { spaceId, scope } = ageingApplied
  ageingExporting.value = true
  ageingError.value = ''
  try {
    const header = ['id', 'reference', 'party', 'linked_invoice', 'currency', 'issued_on', 'due_on',
      'original_minor', 'settled_by_cutoff_minor', 'outstanding_minor', 'days_past_due', 'bucket', 'state']
    const lines = [header.join(',')]
    let next = 0
    do {
      const page = await ageingExportPage(spaceId, scope, next)
      if (token !== ageingGeneration) return
      for (const row of page.items) {
        lines.push([row.id, row.reference, row.partyId, row.linkedInvoiceId, row.currency, row.issuedOn,
          row.dueOn, row.amountMinor, row.settledByCutoffMinor, row.outstandingMinor, row.daysPastDue,
          row.bucket, row.state].map(csvCell).join(','))
      }
      next = page.nextAfterId
    } while (next !== null)
    lines.push(csvCell('# as_of=' + scope.asOf + ' direction=' + scope.direction))
    const blob = new Blob([lines.join('\r\n') + '\r\n'], { type: 'text/csv;charset=utf-8' })
    const url = URL.createObjectURL(blob)
    try {
      const anchor = document.createElement('a')
      anchor.href = url
      anchor.download = 'librefinance-ageing-' + scope.direction + '-' + scope.asOf + '.csv'
      document.body.appendChild(anchor)
      anchor.click()
      anchor.remove()
    } finally { URL.revokeObjectURL(url) }
  } catch (e) { if (token === ageingGeneration) ageingError.value = financeError(e) }
  finally { if (token === ageingGeneration) ageingExporting.value = false }
}
watch([activeId, ageingAsOf, ageingDirection, ageingCurrency, ageingPartyId], resetAgeing, { flush: 'sync' })
watch(ageingOpenOnly, () => {
  if (!ageingApplied) return
  resetAgeing()
  applyAgeing()
})

// Financial summaries: read-only; ledger and invoice sources are never added together.
const summaryReportOptions = [
  { value: 'income', label: t('librefinance', 'Income summary') },
  { value: 'expense', label: t('librefinance', 'Expense summary') },
  { value: 'income_expense', label: t('librefinance', 'Income and expense summary') },
  { value: 'profit_loss', label: t('librefinance', 'Profit and loss') },
  { value: 'tax', label: t('librefinance', 'Tax summary') },
]
const summaryBasisOptions = [
  { value: 'accrual', label: t('librefinance', 'Accrual basis') },
  { value: 'cash', label: t('librefinance', 'Cash basis') },
]
const summarySourceOptions = [
  { value: 'ledger', label: t('librefinance', 'Posted ledger') },
  { value: 'invoices', label: t('librefinance', 'Invoices and bills') },
]
const summaryLimitationLabels = {
  ledger_source_has_no_discount_tax_or_withholding: t('librefinance', 'The ledger source carries no discount, tax or withholding detail.'),
  cash_basis_is_journals_with_bank_posting: t('librefinance', 'Cash basis counts journals that move a bank account.'),
  undated_historical_settlements_not_included: t('librefinance', 'Undated historical settlements are not included on cash basis.'),
  partial_settlement_components_omitted: t('librefinance', 'Partially settled documents report only the exact cash settled; their components are omitted.'),
  evidence_unavailable_values_omitted: t('librefinance', 'Some documents lack complete evidence; their values are omitted, never shown as zero.'),
  cancelled_documents_excluded: t('librefinance', 'Cancelled documents are excluded.'),
}
// Counts stay as they are; decimal amounts follow the user's locale.
const auditAmount = value => /^-?\d+\.\d+$/.test(String(value))
  ? new Intl.NumberFormat(getCanonicalLocale(), { minimumFractionDigits: String(value).split('.')[1].length }).format(value)
  : value ?? '—'
const summaryEvidenceLabels = {
  complete: t('librefinance', 'Complete'),
  partial_settlement: t('librefinance', 'Partially settled'),
  evidence_unavailable: t('librefinance', 'Evidence unavailable'),
}
const summaryReport = ref('income')
const summaryBasis = ref('accrual')
const summarySource = ref('ledger')
const summaryCurrency = ref('')
const summaryCategoryId = ref(0)
const summaryCategoryOptions = computed(() => categoryFilterOptions(w.categoryRecords?.value))
const summaryData = ref(null)
const summaryRows = ref([])
const summaryNext = ref(null)
const summaryBusy = ref(false)
const summaryExporting = ref(false)
const summaryError = ref('')
let summaryGeneration = 0
let summaryApplied = null
// Exact BigInt-safe formatting from the string, using each currency's own precision
// from the response (works above 2^53 and for currencies other than the workspace's).
function summaryAmount(minor, currency) {
  if (minor === null || minor === undefined) return '—'
  const precision = (summaryData.value?.currencies ?? []).find(entry => entry.currency === currency)?.currencyPrecision
  try {
    return formatGeneralLedgerAmount(String(minor), currency, precision)
  } catch {
    // Never print an approximated value: fall back to the exact digits.
    return currency + ' ' + String(minor)
  }
}
function summaryScope() {
  const source = summaryReport.value === 'tax' ? 'invoices' : summarySource.value
  // The category control exists only for ledger scopes; a hidden stale value must not be sent.
  return { report: summaryReport.value, from: from.value, through: through.value, basis: summaryBasis.value,
    source,
    categoryId: source === 'ledger' ? Number(summaryCategoryId.value) || 0 : 0,
    currency: summaryCurrency.value.trim().toUpperCase() }
}
function resetSummary() {
  summaryGeneration++
  summaryData.value = null
  summaryRows.value = []
  summaryNext.value = null
  summaryBusy.value = false
  summaryExporting.value = false
  summaryError.value = ''
  summaryApplied = null
}
async function applySummary() {
  if (summaryBusy.value) return
  resetSummary()
  const token = summaryGeneration
  const spaceId = Number(activeId.value)
  const scope = summaryScope()
  summaryBusy.value = true
  try {
    // Sequential: concurrent reads of one workspace compete for the report budget.
    const data = await financialSummary(spaceId, scope)
    // A changed scope while the overview was pending must not spend another report slot.
    if (token !== summaryGeneration) return
    const page = await financialSummaryDetail(spaceId, scope, data.snapshot)
    if (token !== summaryGeneration) return
    summaryApplied = { spaceId, scope, snapshot: data.snapshot }
    summaryData.value = data
    summaryRows.value = page.rows
    summaryNext.value = page.nextAfterId
  } catch (e) { if (token === summaryGeneration) summaryError.value = financeError(e) }
  finally { if (token === summaryGeneration) summaryBusy.value = false }
}
async function moreSummary() {
  if (!summaryApplied || !summaryNext.value || summaryBusy.value || summaryApplied.spaceId !== Number(activeId.value)) return
  const token = summaryGeneration
  summaryBusy.value = true
  summaryError.value = ''
  try {
    const page = await financialSummaryDetail(summaryApplied.spaceId, summaryApplied.scope, summaryApplied.snapshot, summaryNext.value)
    if (token !== summaryGeneration) return
    summaryRows.value = [...summaryRows.value, ...page.rows]
    summaryNext.value = page.nextAfterId
  } catch (e) { if (token === summaryGeneration) summaryError.value = financeError(e) }
  finally { if (token === summaryGeneration) summaryBusy.value = false }
}
async function exportSummary() {
  if (!summaryApplied || summaryBusy.value || summaryExporting.value || summaryApplied.spaceId !== Number(activeId.value)) return
  const token = summaryGeneration
  const { spaceId, scope, snapshot } = summaryApplied
  summaryExporting.value = true
  summaryError.value = ''
  try {
    const all = []
    let next = 0
    do {
      // Same cursor and snapshot on a busy workspace; 409 and 403 are never retried.
      const page = await retryLedgerExportPage(
        () => financialSummaryExportPage(spaceId, scope, snapshot, next),
        () => token === summaryGeneration)
      if (!page || token !== summaryGeneration) return
      all.push(...page.rows)
      next = page.nextAfterId
    } while (next !== null)
    const blob = new Blob([financialSummaryCsv(all, scope)], { type: 'text/csv;charset=utf-8' })
    const url = URL.createObjectURL(blob)
    try {
      const anchor = document.createElement('a')
      anchor.href = url
      anchor.download = 'librefinance-' + scope.report + '-' + scope.from + '-' + scope.through + '.csv'
      document.body.appendChild(anchor)
      anchor.click()
      anchor.remove()
    } finally { URL.revokeObjectURL(url) }
  } catch (e) { if (token === summaryGeneration) summaryError.value = financeError(e) }
  finally { if (token === summaryGeneration) summaryExporting.value = false }
}

// Audit of inconsistencies: read-only; it never repairs, posts or hides a finding.
const auditCheckLabels = {
  categories: t('librefinance', 'Categories'),
  documents: t('librefinance', 'Documents and journals'),
  settlements: t('librefinance', 'Settlements'),
  fiscal_periods: t('librefinance', 'Fiscal periods'),
  fiscal_tax_postings: t('librefinance', 'Tax totals against postings'),
  bank_lines: t('librefinance', 'Bank lines'),
  bank_statement_balance: t('librefinance', 'Statement balance'),
  member_capital: t('librefinance', 'Member capital'),
  annual_reserve: t('librefinance', 'Annual reserve'),
}
const auditStatusLabels = {
  checked: t('librefinance', 'Checked'),
  unverified: t('librefinance', 'Unverified'),
  unsupported: t('librefinance', 'Unsupported'),
}
const auditReasonLabels = {
  permission_restricted: t('librefinance', 'You cannot read every record type this check covers, so it cannot be confirmed clean.'),
  unknown_currency_precision: t('librefinance', 'The currency scale is unknown, so amounts cannot be compared.'),
  money_overflow: t('librefinance', 'An amount exceeds the exact range, so the check is incomplete.'),
  scope_too_large: t('librefinance', 'There are too many records for one read, so the check is incomplete.'),
  no_tax_posting_policy: t('librefinance', 'No tax posting policy is defined in this application.'),
  no_persisted_statement_balance: t('librefinance', 'Statement balances are not persisted, so there is nothing to compare.'),
  no_member_capital_source: t('librefinance', 'No member capital source is defined in this application.'),
  no_annual_reserve_source: t('librefinance', 'No annual reserve source is defined in this application.'),
}
const auditSeverityLabels = {
  error: t('librefinance', 'Error'),
  warning: t('librefinance', 'Warning'),
  info: t('librefinance', 'Information'),
}
const auditData = ref(null)
const auditBusy = ref(false)
const auditError = ref('')
const auditJournal = ref(null)
const auditJournalError = ref('')
let auditGeneration = 0
let auditJournalSeq = 0
function resetAudit() {
  auditGeneration++
  auditJournalSeq++
  auditData.value = null
  auditBusy.value = false
  auditError.value = ''
  auditJournal.value = null
  auditJournalError.value = ''
}
async function runAudit() {
  if (auditBusy.value) return
  resetAudit()
  const token = auditGeneration
  auditBusy.value = true
  try {
    const response = await auditInconsistencies(Number(activeId.value))
    if (token === auditGeneration) auditData.value = response
  } catch (e) { if (token === auditGeneration) auditError.value = financeError(e) }
  finally { if (token === auditGeneration) auditBusy.value = false }
}
async function openAuditJournal(finding) {
  const spaceId = Number(activeId.value)
  const token = auditGeneration
  const seq = ++auditJournalSeq
  auditJournal.value = null
  auditJournalError.value = ''
  try {
    // The existing ledger route re-checks reports.read and ledger.read for the caller.
    const journal = await financeApi('librefinance_reports', spaceId,
      '/general-ledger/journals/' + Number(finding.drilldown.id))
    if (token === auditGeneration && seq === auditJournalSeq && spaceId === Number(activeId.value)) auditJournal.value = journal
  } catch (e) { if (token === auditGeneration && seq === auditJournalSeq) auditJournalError.value = financeError(e) }
}
function exportAudit() {
  if (!auditData.value) return
  auditError.value = ''
  try {
    const blob = new Blob([auditInconsistenciesCsv(auditData.value)], { type: 'text/csv;charset=utf-8' })
    const url = URL.createObjectURL(blob)
    try {
      const anchor = document.createElement('a')
      anchor.href = url
      anchor.download = 'librefinance-audit-inconsistencies.csv'
      document.body.appendChild(anchor)
      anchor.click()
      anchor.remove()
    } finally { URL.revokeObjectURL(url) }
  } catch (e) { auditError.value = financeError(e) }
}
watch(activeId, resetAudit, { flush: 'sync' })
const catalog = ref([])
const catalogNext = ref(null)
const selected = ref('profit_loss')
const from = ref(startYear)
const through = ref(today)
const bankAccountId = ref(0)
watch([activeId, summaryReport, summaryBasis, summarySource, summaryCurrency, summaryCategoryId, from, through],
  resetSummary, { flush: 'sync' })
const bankOptions = computed(() => [
  { value: 0, label: t('librefinance', 'All accounts') },
  ...w.accounts.value.filter(account => account.is_bank).map(account => ({
    value: Number(account.id), label: account.name, account,
  })),
])
const result = ref(null)
const trial = ref([])
const trialNext = ref(null)
// The server pages by record; a trial balance is read by account code.
const orderedTrial = computed(() => [...trial.value].sort((a, b) =>
  String(a.code).localeCompare(String(b.code), undefined, { numeric: true })))
const amountTone = minor => ({ 1: 'lf-amount-in', '-1': 'lf-amount-out' })[Math.sign(Number(minor))] || ''
// Income and expenses of the same period by category, below the totals.
const profitByCategory = ref(null)
const busy = ref(false)
const catalogBusy = ref(false)
const catalogFetching = ref(false)
const catalogFailed = ref(false)
const catalogLoaded = ref(false)
// Catalog failures are tracked apart from calculation failures so that one
// recovery never hides the other. The failed cursor is retried, not page one.
const catalogError = ref('')
const catalogRetryAfter = ref(null)
const error = ref('')
const modalError = ref('')
const notice = ref('')
const editorOpen = ref(false)
const archiveTarget = ref(null)
const deleteTarget = ref(null)
const draft = ref({ id: 0, name: '', kind: 'profit_loss', from: startYear, through: today })
let generation = 0
let appliedQuery = null
const currentSaved = computed(() => selected.value.startsWith('saved:')
  ? catalog.value.find(row => row.id === Number(selected.value.slice(6))) ?? null : null)
const currentKind = computed(() => currentSaved.value?.kind ?? selected.value)
const currentType = computed(() => reportKinds.find(item => item.value === currentKind.value) ?? reportKinds[0])
const currentTitle = computed(() => currentSaved.value?.name ?? currentType.value.label)
const canUsePeriod = computed(() => currentKind.value !== 'trial_balance')
const classes = { asset: t('librefinance', 'Asset'), liability: t('librefinance', 'Liability'), equity: t('librefinance', 'Equity'),
  revenue: t('librefinance', 'Revenue'), expense: t('librefinance', 'Expense') }
const balanceColumns = [
  { id: 'code', label: t('librefinance', 'Accounting code') },
  { id: 'name', label: t('librefinance', 'Account name') },
  { id: 'class', label: t('librefinance', 'Account nature') },
  { id: 'balanceMinor', label: t('librefinance', 'Ledger balance') },
]
const defaultBalanceColumns = balanceColumns.map(column => column.id)
const classOptions = [
  { value: '', label: t('librefinance', 'All classes') },
  ...Object.entries(classes).map(([value,label]) => ({ value, label })),
]
const activeBalanceColumns = computed(() => currentSaved.value?.columns?.length
  ? currentSaved.value.columns : defaultBalanceColumns)
const activeAccountClass = computed(() => currentSaved.value?.accountClass || '')
function setReportColumn(column, checked) {
  const current = draft.value.columns ?? [...defaultBalanceColumns]
  draft.value.columns = checked
    ? [...current.filter(c => c !== column), column]
    : current.filter(c => c !== column)
}
watch(() => draft.value.kind, kind => {
  draft.value.columns = kind === 'trial_balance' ? [...defaultBalanceColumns] : []
  draft.value.accountClass = ''
})

function currentPath() {
  const filters = new URLSearchParams({ through: through.value })
  if (canUsePeriod.value) filters.set('from', from.value)
  if (currentKind.value === 'cash_flow' && Number(bankAccountId.value) > 0)
    filters.set('bankAccountId', String(bankAccountId.value))
  if (currentKind.value === 'trial_balance' && activeAccountClass.value)
    filters.set('accountClass', activeAccountClass.value)
  const route = currentKind.value === 'profit_loss' ? '/profit-loss'
    : (currentKind.value === 'cash_flow' ? '/cash-flow' : '/trial-balance')
  return route + '?' + filters.toString()
}
async function exportCashFlow() {
  if (!result.value || appliedQuery?.kind !== 'cash_flow' || appliedQuery?.spaceId !== Number(activeId.value)) return
  error.value = ''
  try {
    const csvText = cashFlowCsv(result.value)
    const blob = new Blob([csvText], { type: 'text/csv;charset=utf-8' })
    const url = URL.createObjectURL(blob)
    const anchor = document.createElement('a')
    anchor.href = url
    anchor.download = 'librefinance-cash-flow.csv'
    document.body.appendChild(anchor)
    anchor.click()
    document.body.removeChild(anchor)
    URL.revokeObjectURL(url)
  } catch (e) {
    error.value = financeError(e)
  }
}

async function execute() {
  const token = ++generation
  const query = { spaceId: Number(activeId.value), path: currentPath(), kind: currentKind.value }
  appliedQuery = null
  if (liveReportKinds.includes(query.kind)) {
    busy.value = false
    error.value = ''
    result.value = null
    trial.value = []
    trialNext.value = null
    return
  }
  busy.value = true
  error.value = ''
  result.value = null
  profitByCategory.value = null
  trial.value = []
  trialNext.value = null
  try {
    const response = await financeApi('librefinance_reports', query.spaceId, query.path)
    if (token !== generation) return
    appliedQuery = query
    result.value = response
    if (query.kind === 'trial_balance') {
      trial.value = response.accounts
      trialNext.value = response.nextAfterId
    } else if (query.kind === 'profit_loss') {
      // Optional detail: the totals stay on screen when it cannot be read.
      financialSummary(query.spaceId, { report: 'profit_loss', from: response.from ?? from.value,
        through: response.through ?? through.value, basis: 'accrual', source: 'ledger', categoryId: 0, currency: '' })
        .then(data => { if (token === generation) profitByCategory.value = data }).catch(() => {})
    }
  } catch (e) { if (token === generation) error.value = financeError(e) }
  finally { if (token === generation) busy.value = false }
}
async function loadMore() {
  const query = appliedQuery
  if (busy.value || !trialNext.value || !query || query.spaceId !== Number(activeId.value)) return
  const token = generation
  busy.value = true
  try {
    const response = await financeApi('librefinance_reports', query.spaceId,
      query.path + '&afterId=' + trialNext.value)
    if (token !== generation) return
    trial.value = [...trial.value, ...response.accounts]
    trialNext.value = response.nextAfterId
  } catch (e) { if (token === generation) error.value = financeError(e) }
  finally { if (token === generation) busy.value = false }
}
async function loadSaved(afterId = null) {
  if (catalogBusy.value) return
  catalogBusy.value = true
  catalogFetching.value = true
  try {
    const response = await financeApi('librefinance_reports', Number(activeId.value),
      '/saved-reports' + (afterId ? '?afterId=' + afterId : ''))
    if (afterId) {
      const known = new Set(catalog.value.map(row => row.id))
      catalog.value = [...catalog.value, ...response.reports.filter(row => !known.has(row.id))]
    } else {
      // Keep the selected saved report when page one does not contain it, so the
      // selection never points to a report missing from the catalog.
      const kept = selected.value.startsWith('saved:')
        ? catalog.value.find(row => row.id === Number(selected.value.slice(6))) : null
      catalog.value = kept && !response.reports.some(row => row.id === kept.id)
        ? [...response.reports, kept] : response.reports
    }
    catalogNext.value = response.nextAfterId
    catalogFailed.value = false
    catalogLoaded.value = true
    catalogError.value = ''
    catalogRetryAfter.value = null
  } catch (e) {
    catalogFailed.value = true
    catalogRetryAfter.value = afterId
    catalogError.value = financeError(e)
  } finally { catalogBusy.value = false; catalogFetching.value = false }
}
// From an amount of a statement to the entries of its account, and back to the same statement.
const ledgerStart = ref(null)
const statementStart = ref(null)
function openLedger(start) {
  selectReport('general_ledger')
  ledgerStart.value = start
}
function backToStatement() {
  const { statement } = ledgerStart.value
  selectReport(statement.kind)
  statementStart.value = statement
}
function selectReport(key) {
  ledgerStart.value = null
  statementStart.value = null
  bankAccountId.value = 0
  selected.value = key
  const saved = key.startsWith('saved:')
    ? catalog.value.find(row => row.id === Number(key.slice(6))) : null
  from.value = saved?.from ?? startYear
  through.value = saved?.through ?? today
  notice.value = ''
  execute()
  // The person chose a report: show it, instead of an empty form waiting for a button.
  if (key === 'ageing') applyAgeing()
  else if (key === 'financial_summary') applySummary()
}
function beginCreate() {
  modalError.value = ''
  draft.value = { id: 0, name: '', kind: liveReportKinds.includes(currentKind.value) ? 'profit_loss' : currentKind.value, from: from.value,
    through: through.value, columns: currentKind.value === 'trial_balance'
      ? [...defaultBalanceColumns] : [], accountClass: '' }
  editorOpen.value = true
}
function beginEdit() {
  if (!currentSaved.value) return
  modalError.value = ''
  draft.value = { ...currentSaved.value,
    columns: [...(currentSaved.value.columns || [])] }
  editorOpen.value = true
}
async function saveReport() {
  if (catalogBusy.value) return
  modalError.value = ''
  if (!draft.value.name.trim()) { modalError.value = t('librefinance', 'Enter a name for the report.'); return }
  catalogBusy.value = true
  try {
    const payload = { name: draft.value.name.trim(), kind: draft.value.kind,
      from: draft.value.kind === 'trial_balance' ? null : draft.value.from,
      through: draft.value.through,
      columns: draft.value.kind === 'trial_balance' ? draft.value.columns : [],
      accountClass: draft.value.kind === 'trial_balance'
        ? (draft.value.accountClass || null) : null }
    const id = draft.value.id
    const response = await financeApi('librefinance_reports', Number(activeId.value),
      '/saved-reports' + (id ? '/' + id : ''), id ? 'PUT' : 'POST', payload)
    if (id) catalog.value = catalog.value.map(row => row.id === id
      ? { ...row, ...response } : row)
    else catalog.value = [...catalog.value, response]
    bankAccountId.value = 0
    selected.value = 'saved:' + response.id
    from.value = response.from ?? startYear
    through.value = response.through
    editorOpen.value = false
    notice.value = id ? t('librefinance', 'Report updated.') : t('librefinance', 'Report registered in this workspace.')
    execute()
  } catch (e) { modalError.value = financeError(e) }
  finally { catalogBusy.value = false }
}
async function archiveReport() {
  if (!archiveTarget.value || catalogBusy.value) return
  catalogBusy.value = true
  try {
    const id = archiveTarget.value.id
    await financeApi('librefinance_reports', Number(activeId.value), '/saved-reports/' + id, 'DELETE')
    catalog.value = catalog.value.filter(row => row.id !== id)
    archiveTarget.value = null
    notice.value = t('librefinance', 'Report archived; no ledger entries were deleted.')
    if (selected.value === 'saved:' + id) selectReport('profit_loss')
  } catch (e) { error.value = financeError(e) }
  finally { catalogBusy.value = false }
}
async function deleteReport() {
  if (!deleteTarget.value || catalogBusy.value) return
  catalogBusy.value = true
  try {
    const id = deleteTarget.value.id
    await financeApi('librefinance_reports', Number(activeId.value),
      '/saved-reports/' + id + '/permanent', 'DELETE')
    catalog.value = catalog.value.filter(row => row.id !== id)
    deleteTarget.value = null
    if (selected.value === 'saved:' + id) selectReport('profit_loss')
    notice.value = t('librefinance', 'Configuration deleted. No ledger entries were changed.')
  } catch (e) { error.value = financeError(e) }
  finally { catalogBusy.value = false }
}
onMounted(async () => { await Promise.all([loadSaved(), execute()]) })
onBeforeUnmount(() => { ++generation; resetAgeing(); resetAudit() })
</script>
<template>
  <div class="lf-view lf-report-workspace">
    <LfPageHeader :title="t('librefinance', 'Reports')" :eyebrow="t('librefinance', 'FINANCIAL ANALYSIS')"
      :description="t('librefinance', 'Choose a report, adjust its period and save configurations for future use.')">
      <template #actions>
        <NcButton v-if="manager" variant="primary" @click="beginCreate">
          <template #icon><NcIconSvgWrapper :path="mdiPlus" :size="20" /></template>
          {{ t('librefinance', 'New report') }}
        </NcButton>
      </template>
    </LfPageHeader>
    <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
    <NcButton v-if="error && !result && !busy && !liveReportKinds.includes(currentKind)"
      variant="secondary" @click="execute">{{ t('librefinance', 'Try again') }}</NcButton>
    <NcNoteCard v-if="catalogError" type="error" role="alert">{{ catalogError }}</NcNoteCard>
    <NcButton v-if="catalogFailed" variant="secondary" :disabled="catalogBusy"
      @click="loadSaved(catalogRetryAfter)">{{ t('librefinance', 'Try loading saved reports again') }}</NcButton>
    <NcNoteCard v-if="notice" type="success" role="status">{{ notice }}</NcNoteCard>
    <div class="lf-report-layout">
      <section class="lf-surface lf-report-catalog" :aria-label="t('librefinance', 'Report catalog')">
        <h2>{{ t('librefinance', 'Available templates') }}</h2>
        <p class="lf-muted">{{ t('librefinance', 'Reports based on posted accounting data.') }}</p>
        <div class="lf-report-choices">
          <button v-for="type in reportKinds" :key="type.value" type="button"
            :aria-pressed="selected === type.value" :class="{ active: selected === type.value }"
            @click="selectReport(type.value)">
            <NcIconSvgWrapper :path="type.icon" :size="20" aria-hidden="true" />
            <span><strong>{{ type.label }}</strong><small>{{ type.help }}</small></span>
          </button>
        </div>
        <div class="lf-report-catalog-heading"><h3>{{ t('librefinance', 'My reports') }}</h3>
          <NcButton v-if="manager" variant="tertiary" @click="beginCreate">{{ t('librefinance', 'Add') }}</NcButton></div>
        <p v-if="catalogFetching" role="status" class="lf-muted">{{ t('librefinance', 'Loading saved reports…') }}</p>
        <p v-if="!catalog.length && catalogLoaded && !catalogFailed && !catalogBusy" class="lf-muted">{{ t('librefinance', 'No custom report has been registered.') }}</p>
        <div class="lf-report-choices">
          <button v-for="saved in catalog" :key="saved.id" type="button"
            :aria-pressed="selected === 'saved:' + saved.id"
            :class="{ active: selected === 'saved:' + saved.id }"
            @click="selectReport('saved:' + saved.id)">
            <NcIconSvgWrapper :path="reportKinds.find(item => item.value === saved.kind)?.icon" :size="20" aria-hidden="true" />
            <span><strong>{{ saved.name }}</strong><small>{{ reportKinds.find(item => item.value === saved.kind)?.label }}</small></span>
          </button>
        </div>
        <NcButton v-if="catalogNext" variant="tertiary" :disabled="catalogBusy"
          @click="loadSaved(catalogNext)">{{ t('librefinance', 'Load more templates') }}</NcButton>
      </section>
      <section class="lf-surface lf-report-preview">
        <div class="lf-section-heading"><div>
          <h2>{{ currentTitle }}</h2><p>{{ currentType.help }}</p></div>
          <div v-if="manager && currentSaved" class="lf-row-actions">
            <NcButton variant="tertiary" @click="beginEdit">
              <template #icon><NcIconSvgWrapper :path="mdiPencilOutline" :size="18" /></template>{{ t('librefinance', 'Edit') }}
            </NcButton>
            <NcButton variant="tertiary" @click="archiveTarget = currentSaved">
              <template #icon><NcIconSvgWrapper :path="mdiArchiveOutline" :size="18" /></template>{{ t('librefinance', 'Archive') }}
            </NcButton>
            <NcButton variant="tertiary" @click="deleteTarget = currentSaved">
              <template #icon><NcIconSvgWrapper :path="mdiDeleteOutline" :size="18" /></template>{{ t('librefinance', 'Delete') }}
            </NcButton>
          </div>
        </div>
        <template v-if="currentKind === 'general_ledger'">
          <NcButton v-if="ledgerStart" variant="tertiary" data-testid="back-to-statement" @click="backToStatement">
            {{ t('librefinance', 'Back to {report}', { report: reportKinds.find(item => item.value === ledgerStart.statement.kind).label }, { escape: false, sanitize: false }) }}
          </NcButton>
          <GeneralLedgerReport :key="ledgerStart ? 'from-statement' : 'ledger'" :initial="ledgerStart" />
        </template>
        <GeneralLedgerReport v-else-if="currentKind === 'member_equity'" view="member_equity" />
        <FinancialStatementReport v-else-if="['income_statement', 'balance_sheet'].includes(currentKind)" :kind="currentKind"
          :initial="statementStart" @open-ledger="openLedger" />
        <CashFlowStatementReport v-else-if="currentKind === 'cash_flow_statement'" :initial="statementStart" @open-ledger="openLedger" />
        <EquityChangesReport v-else-if="currentKind === 'equity_changes'" :initial="statementStart" @open-ledger="openLedger" />
        <JournalBookReport v-else-if="currentKind === 'journal_book'" />
        <ProjectedCashFlowReport v-else-if="currentKind === 'projected_cash_flow'" />
        <section v-else-if="currentKind === 'audit'" class="lf-audit-report" :aria-label="t('librefinance', 'Audit of inconsistencies')">
          <NcNoteCard type="info">
            <p>{{ t('librefinance', 'This audit is read-only. It never changes, repairs or hides a financial record. A check that is unverified or unsupported is not a clean result.') }}</p>
          </NcNoteCard>
          <div class="lf-report-actions">
            <NcButton id="lf-audit-run" variant="secondary" :disabled="auditBusy" @click="runAudit">{{ t('librefinance', 'Run audit') }}</NcButton>
            <NcButton v-if="auditData" id="lf-audit-export" :disabled="auditBusy" @click="exportAudit">{{ t('librefinance', 'Export CSV') }}</NcButton>
          </div>
          <NcNoteCard v-if="auditError" type="error" role="alert">{{ auditError }}</NcNoteCard>
          <div v-if="auditBusy" class="lf-loading" role="status"><NcLoadingIcon :size="30" /><p>{{ t('librefinance', 'Calculating report…') }}</p></div>
          <template v-if="auditData">
            <div class="lf-table-scroll"><table class="lf-data-table" data-audit-checks>
              <thead><tr>
                <th>{{ t('librefinance', 'Check') }}</th>
                <th>{{ t('librefinance', 'Status') }}</th>
                <th>{{ t('librefinance', 'Reason') }}</th>
                <th>{{ t('librefinance', 'Omitted findings') }}</th>
              </tr></thead>
              <tbody><tr v-for="check in auditData.checks" :key="check.check" :data-check="check.check" :data-status="check.status">
                <td>{{ auditCheckLabels[check.check] ?? check.check }}</td>
                <td>{{ auditStatusLabels[check.status] ?? check.status }}</td>
                <td>{{ check.reason ? (auditReasonLabels[check.reason] ?? check.reason) : '—' }}</td>
                <td>{{ check.omitted ?? 0 }}</td>
              </tr></tbody>
            </table></div>
            <NcNoteCard v-if="auditData.findingsTruncated" type="warning">{{ t('librefinance', 'Only the first findings are shown; the list is incomplete.') }}</NcNoteCard>
            <NcEmptyContent v-if="!auditData.findings.length" :name="t('librefinance', 'No findings in the checks that could be verified')" />
            <div v-else class="lf-table-scroll"><table class="lf-data-table" data-audit-findings>
              <thead><tr>
                <th>{{ t('librefinance', 'Severity') }}</th>
                <th>{{ t('librefinance', 'What was found') }}</th>
                <th>{{ t('librefinance', 'Affected record') }}</th>
                <th>{{ t('librefinance', 'Evidence') }}</th>
                <th>{{ t('librefinance', 'Drill-down') }}</th>
              </tr></thead>
              <tbody><tr v-for="(finding, index) in auditData.findings" :key="index" :data-code="finding.code">
                <td>{{ auditSeverityLabels[finding.severity] ?? finding.severity }}</td>
                <td :title="finding.code"><strong>{{ auditFindingLabel(finding.code) }}</strong></td>
                <td>{{ auditRecordLabel(finding.entity.type) }} #{{ finding.entity.id }}</td>
                <td><span v-for="(amount, name) in finding.evidence.amounts" :key="name" class="lf-audit-amount">{{ auditAmountLabel(name) }}: {{ name === 'bankAccountId' ? w.accountNameById(amount) : auditAmount(amount) }}</span>
                  <small v-for="record in finding.evidence.records" :key="record.type + record.id">{{ record.type === 'bank_account' ? w.accountNameById(record.id) : auditRecordLabel(record.type) + ' #' + record.id }} </small></td>
                <td><NcButton v-if="finding.drilldown.type === 'journal' && finding.drilldown.available !== false" variant="tertiary"
                  @click="openAuditJournal(finding)">{{ t('librefinance', 'Open journal') }}</NcButton>
                  <small v-else-if="finding.drilldown.available === false">{{ auditRecordLabel(finding.drilldown.type) }} #{{ finding.drilldown.id }} · {{ finding.drilldown.reason === 'ledger_currency_mismatch' ? t('librefinance', 'Detail unavailable: mixed currencies') : t('librefinance', 'Record not found') }}</small>
                  <template v-else>—</template></td>
              </tr></tbody>
            </table></div>
          </template>
          <NcNoteCard v-if="auditJournalError" type="error" role="alert">{{ auditJournalError }}</NcNoteCard>
          <div v-if="auditJournal" class="lf-audit-journal" data-audit-journal>
            <h3>{{ t('librefinance', 'Journal #{id}', { id: auditJournal.id }, { escape: false, sanitize: false }) }}</h3>
            <p class="lf-muted"><time :datetime="auditJournal.date">{{ formatLedgerDate(auditJournal.date) }}</time> · {{ auditJournal.memo }}</p>
            <ul><li v-for="(posting, index) in auditJournal.postings" :key="index">{{ posting.code }} · {{ posting.name }}: {{ ageingAmount(posting.amountMinor, posting.currency) }}</li></ul>
          </div>
        </section>
        <section v-else-if="currentKind === 'ageing'" class="lf-ageing-report" :aria-label="t('librefinance', 'Ageing of payables and receivables')">
          <form class="lf-filter-row lf-report-period" @submit.prevent="applyAgeing">
            <LfDateField id="lf-ageing-as-of" v-model="ageingAsOf" :label="t('librefinance', 'Cutoff date')" />
            <LfSelect id="lf-ageing-direction" v-model="ageingDirection" :label="t('librefinance', 'Direction')" :options="ageingDirectionOptions" />
            <LfContactSelect id="lf-ageing-party" v-model="ageingPartyId" :label="t('librefinance', 'Party')"
              :none="t('librefinance', 'All parties')" archived />
            <NcTextField id="lf-ageing-currency" v-model="ageingCurrency" :label="t('librefinance', 'Currency (optional)')" maxlength="3" />
            <NcButton variant="secondary" type="submit" :disabled="ageingBusy">{{ t('librefinance', 'Apply cutoff') }}</NcButton>
          </form>
          <details class="lf-finance-explanation">
            <summary>{{ t('librefinance', 'How is this report calculated?') }}</summary>
            <p>{{ t('librefinance', 'Only obligations issued on or before the cutoff are included. The outstanding balance is the original amount minus the settlements paid on or before the cutoff; today’s paid amount is never used for a past date.') }}</p>
            <p>{{ t('librefinance', 'Buckets count days past due at the cutoff, with inclusive limits: not due (0 days or less), 1-30, 31-60, 61-90 and over 90 days. Currencies are never converted or added together.') }}</p>
            <p>{{ t('librefinance', 'A title cancelled in LibreFinance on or before the cutoff day (UTC) is a verified cancellation with no balance; one cancelled after it was still open. Imported or otherwise unproven cancellations and titles whose dated settlements cannot be proven are shown as evidence unavailable, never as a verified zero balance. This report is read-only: it does not collect, remind or post.') }}</p>
          </details>
          <NcNoteCard v-if="ageingError" type="error" role="alert">{{ ageingError }}</NcNoteCard>
          <div v-if="ageingBusy && !ageingSummaryData" class="lf-loading" role="status"><NcLoadingIcon :size="30" /><p>{{ t('librefinance', 'Calculating report…') }}</p></div>
          <template v-if="ageingSummaryData">
            <p class="lf-muted">{{ t('librefinance', 'Cutoff date') }}: <time :datetime="ageingSummaryData.asOf">{{ formatLedgerDate(ageingSummaryData.asOf) }}</time></p>
            <NcEmptyContent v-if="!ageingSummaryData.currencies.length" :name="t('librefinance', 'No obligations effective at this cutoff')" />
            <div v-for="entry in ageingSummaryData.currencies" :key="entry.currency" class="lf-table-scroll lf-ageing-currency">
              <h3>{{ entry.currency }}</h3>
              <table class="lf-data-table">
                <thead><tr>
                  <th>{{ t('librefinance', 'Bucket') }}</th>
                  <th class="lf-numeric">{{ t('librefinance', 'Titles') }}</th>
                  <th class="lf-numeric">{{ t('librefinance', 'Outstanding') }}</th>
                </tr></thead>
                <tbody>
                  <tr v-for="bucket in entry.buckets" :key="bucket.key" :data-bucket="bucket.key">
                    <td>{{ ageingBucketLabels[bucket.key] }}</td>
                    <td class="lf-numeric">{{ bucket.count }}</td>
                    <td class="lf-numeric">{{ ageingAmount(bucket.outstandingMinor, entry.currency) }}</td>
                  </tr>
                  <tr class="lf-ageing-total">
                    <th>{{ t('librefinance', 'Total outstanding') }}</th>
                    <th class="lf-numeric">{{ entry.buckets.reduce((sum, bucket) => sum + bucket.count, 0) }}</th>
                    <th class="lf-numeric" data-total>{{ ageingAmount(entry.outstandingMinor, entry.currency) }}</th>
                  </tr>
                </tbody>
              </table>
              <p class="lf-muted" data-verified-zero :data-count="entry.verifiedZeroCount">{{ t('librefinance', 'Verified zero balance: {count} titles', { count: String(entry.verifiedZeroCount) }, { escape: false, sanitize: false }) }}</p>
              <p class="lf-muted" data-verified-cancelled :data-count="entry.verifiedCancelledCount">{{ t('librefinance', 'Verified cancellation: {count} titles', { count: String(entry.verifiedCancelledCount) }, { escape: false, sanitize: false }) }}</p>
              <p v-if="entry.evidenceUnavailable.count" class="lf-muted" data-unavailable>{{ t('librefinance', 'Evidence unavailable: {count} titles, original amount {amount}. Their balance at the cutoff is not included above.', { count: entry.evidenceUnavailable.count, amount: ageingAmount(entry.evidenceUnavailable.originalAmountMinor, entry.currency) }, { escape: false, sanitize: false }) }}</p>
            </div>
            <div class="lf-report-actions">
              <NcButton :disabled="ageingBusy || ageingExporting" @click="exportAgeing">{{ t('librefinance', 'Export CSV') }}</NcButton>
            </div>
            <h3>{{ t('librefinance', 'Titles at the cutoff') }}</h3>
            <NcCheckboxRadioSwitch v-model="ageingOpenOnly" type="switch">{{ t('librefinance', 'Only open titles') }}</NcCheckboxRadioSwitch>
            <div v-if="ageingRows.length" class="lf-table-scroll"><table class="lf-data-table">
              <thead><tr>
                <th>{{ t('librefinance', 'Reference') }}</th>
                <th>{{ t('librefinance', 'Due date') }}</th>
                <th>{{ t('librefinance', 'Currency') }}</th>
                <th class="lf-numeric">{{ t('librefinance', 'Original amount') }}</th>
                <th class="lf-numeric">{{ t('librefinance', 'Outstanding') }}</th>
                <th>{{ t('librefinance', 'Bucket') }}</th>
                <th>{{ t('librefinance', 'Status') }}</th>
              </tr></thead>
              <tbody><tr v-for="row in ageingSortedRows" :key="row.id" :data-state="row.state">
                <td><strong>{{ row.description || row.reference }}</strong><small v-if="row.partyId" class="lf-activity-sub"><LfContactName :id="row.partyId" /></small></td>
                <td><time :datetime="row.dueOn">{{ formatLedgerDate(row.dueOn) }}</time></td>
                <td>{{ row.currency }}</td>
                <td class="lf-numeric">{{ ageingAmount(row.amountMinor, row.currency) }}</td>
                <td class="lf-numeric">{{ row.outstandingMinor === null ? '—' : ageingAmount(row.outstandingMinor, row.currency) }}</td>
                <td>{{ row.bucket ? ageingBucketLabels[row.bucket] : '—' }}</td>
                <td>{{ ageingStateLabels[row.state] }}<small v-if="row.unavailableReason"> {{ ageingReasonLabels[row.unavailableReason] }}</small></td>
              </tr></tbody>
            </table></div>
            <NcEmptyContent v-else :name="ageingOpenOnly ? t('librefinance', 'No open titles at this cutoff') : t('librefinance', 'No obligations effective at this cutoff')" />
            <div v-if="ageingNext" class="lf-table-footer"><NcButton :disabled="ageingBusy" @click="moreAgeing">{{ t('librefinance', 'More titles') }}</NcButton></div>
          </template>
        </section>
        <section v-else-if="currentKind === 'financial_summary'" class="lf-financial-summary" :aria-label="t('librefinance', 'Income, expense and tax summaries')">
          <form class="lf-filter-row lf-report-period" @submit.prevent="applySummary">
            <LfSelect id="lf-summary-report" v-model="summaryReport" :label="t('librefinance', 'Summary')" :options="summaryReportOptions" />
            <LfDateField id="lf-summary-from" v-model="from" :label="t('librefinance', 'From')" />
            <LfDateField id="lf-summary-through" v-model="through" :label="t('librefinance', 'Through')" />
            <LfSelect id="lf-summary-basis" v-model="summaryBasis" :label="t('librefinance', 'Basis')" :options="summaryBasisOptions" />
            <LfSelect v-if="summaryReport !== 'tax'" id="lf-summary-source" v-model="summarySource" :label="t('librefinance', 'Source')" :options="summarySourceOptions" />
            <NcTextField id="lf-summary-currency" v-model="summaryCurrency" :label="t('librefinance', 'Currency (optional)')" maxlength="3" />
            <LfSelect v-if="summaryReport !== 'tax' && summarySource === 'ledger'" id="lf-summary-category" v-model="summaryCategoryId" :label="t('librefinance', 'Category')" :options="summaryCategoryOptions" />
            <NcButton variant="secondary" type="submit" :disabled="summaryBusy">{{ t('librefinance', 'Apply period') }}</NcButton>
          </form>
          <details class="lf-finance-explanation">
            <summary>{{ t('librefinance', 'How is this report calculated?') }}</summary>
            <p>{{ t('librefinance', 'Amounts come from authoritative posted records in exact minor units. Ledger and invoice sources are never added together and currencies are never converted or mixed. A reversal carries the opposite sign.') }}</p>
            <p>{{ t('librefinance', 'Where evidence is incomplete the value is omitted and flagged, never shown as zero. Equivalence with any other product is not claimed.') }}</p>
          </details>
          <NcNoteCard v-if="summaryError" type="error" role="alert">{{ summaryError }}</NcNoteCard>
          <div v-if="summaryBusy && !summaryData" class="lf-loading" role="status"><NcLoadingIcon :size="30" /><p>{{ t('librefinance', 'Calculating report…') }}</p></div>
          <template v-if="summaryData">
            <NcNoteCard v-if="summaryData.limited" type="warning">
              <p v-for="code in summaryData.limitations" :key="code">{{ summaryLimitationLabels[code] ?? code }}</p>
            </NcNoteCard>
            <NcEmptyContent v-if="!summaryData.currencies.length" :name="t('librefinance', 'No records in this period')" />
            <div v-for="entry in summaryData.currencies" :key="entry.currency" class="lf-report-metrics" :data-currency="entry.currency">
              <div v-if="summaryData.currencies.length > 1"><span>{{ t('librefinance', 'Currency') }}</span><strong>{{ entry.currency }}</strong></div>
              <div v-if="entry.incomeMinor !== undefined"><span>{{ t('librefinance', 'Income') }}</span><strong>{{ summaryAmount(entry.incomeMinor, entry.currency) }}</strong></div>
              <div v-if="entry.expenseMinor !== undefined"><span>{{ t('librefinance', 'Expenses') }}</span><strong>{{ summaryAmount(entry.expenseMinor, entry.currency) }}</strong></div>
              <div v-if="entry.resultMinor !== undefined"><span>{{ t('librefinance', 'Result') }}</span><strong>{{ summaryAmount(entry.resultMinor, entry.currency) }}</strong></div>
              <div v-if="entry.outputTaxMinor !== undefined"><span>{{ t('librefinance', 'Tax on sales') }}</span><strong>{{ summaryAmount(entry.outputTaxMinor, entry.currency) }}</strong></div>
              <div v-if="entry.inputTaxMinor !== undefined"><span>{{ t('librefinance', 'Tax on purchases') }}</span><strong>{{ summaryAmount(entry.inputTaxMinor, entry.currency) }}</strong></div>
              <div v-if="entry.netTaxMinor !== undefined"><span>{{ t('librefinance', 'Net tax') }}</span><strong>{{ summaryAmount(entry.netTaxMinor, entry.currency) }}</strong></div>
              <div v-if="entry.withholdingOnSalesMinor !== undefined"><span>{{ t('librefinance', 'Withheld on sales') }}</span><strong>{{ summaryAmount(entry.withholdingOnSalesMinor, entry.currency) }}</strong></div>
              <div v-if="entry.withholdingOnPurchasesMinor !== undefined"><span>{{ t('librefinance', 'Withheld on purchases') }}</span><strong>{{ summaryAmount(entry.withholdingOnPurchasesMinor, entry.currency) }}</strong></div>
              <div v-if="entry.settledMinor !== undefined"><span>{{ t('librefinance', 'Settled in the period') }}</span><strong>{{ summaryAmount(entry.settledMinor, entry.currency) }}</strong></div>
              <div v-if="entry.unavailableCount"><span>{{ t('librefinance', 'Evidence unavailable') }}</span><strong>{{ entry.unavailableCount }}</strong></div>
              <div v-if="entry.partialCount"><span>{{ t('librefinance', 'Partially settled') }}</span><strong>{{ entry.partialCount }}</strong></div>
            </div>
            <div class="lf-report-actions">
              <NcButton :disabled="summaryBusy || summaryExporting" @click="exportSummary">{{ t('librefinance', 'Export CSV') }}</NcButton>
            </div>
            <CategoryBreakdown v-if="summaryData.breakdown?.length" :rows="summaryData.breakdown" :currencies="summaryData.currencies" />
            <h3>{{ t('librefinance', 'Contributing records') }}</h3>
            <div v-if="summaryRows.length" class="lf-table-scroll"><table class="lf-data-table">
              <thead><tr>
                <th>{{ t('librefinance', 'Date') }}</th>
                <th>{{ t('librefinance', 'Reference') }}</th>
                <th>{{ t('librefinance', 'Currency') }}</th>
                <th class="lf-numeric">{{ t('librefinance', 'Amount') }}</th>
                <th class="lf-numeric">{{ t('librefinance', 'Total') }}</th>
                <th>{{ t('librefinance', 'Status') }}</th>
              </tr></thead>
              <tbody><tr v-for="row in summaryRows" :key="row.kind + row.id" :data-evidence="row.evidence">
                <td><time :datetime="row.date">{{ formatLedgerDate(row.date) }}</time></td>
                <td><strong>{{ row.memo || row.documentNumber || row.id }}</strong></td>
                <td>{{ row.currency }}</td>
                <td class="lf-numeric">{{ summaryAmount(row.amountMinor, row.currency) }}</td>
                <td class="lf-numeric">{{ summaryAmount(row.totalMinor ?? row.settledMinor, row.currency) }}</td>
                <td>{{ summaryEvidenceLabels[row.evidence] ?? row.evidence }}<small v-if="row.unavailableReason"> {{ row.unavailableReason }}</small></td>
              </tr></tbody>
            </table></div>
            <NcEmptyContent v-else :name="t('librefinance', 'No records in this period')" />
            <div v-if="summaryNext" class="lf-table-footer"><NcButton :disabled="summaryBusy" @click="moreSummary">{{ t('librefinance', 'More records') }}</NcButton></div>
          </template>
        </section>
        <template v-else>
        <form class="lf-filter-row lf-report-period" @submit.prevent="execute">
          <LfDateField v-if="canUsePeriod" id="lf-report-from" v-model="from" :label="t('librefinance', 'From')" />
          <LfDateField id="lf-report-through" v-model="through" :label="canUsePeriod ? t('librefinance', 'Through') : t('librefinance', 'Reference date')" />
          <LfSelect v-if="currentKind === 'cash_flow'" id="lf-report-bank"
            v-model="bankAccountId" :label="t('librefinance', 'Account')" :options="bankOptions" />
          <NcButton variant="secondary" type="submit" :disabled="busy">{{ t('librefinance', 'Apply period') }}</NcButton>
        </form>
        <p v-if="currentSaved" class="lf-muted">{{ t('librefinance', 'Saved template with an initial period. You can view other dates without changing the template.') }}</p>
        <div v-if="busy && !result" class="lf-loading" role="status"><NcLoadingIcon :size="30" /><p>{{ t('librefinance', 'Calculating report…') }}</p></div>
        <template v-if="result && currentKind === 'profit_loss'">
          <div class="lf-report-metrics">
            <div><span>{{ t('librefinance', 'Income') }}</span><strong>{{ money(result.revenueMinor, result) }}</strong></div>
            <div><span>{{ t('librefinance', 'Expenses') }}</span><strong>{{ money(result.expenseMinor, result) }}</strong></div>
            <div><span>{{ t('librefinance', 'Result') }}</span><strong :class="amountTone(result.resultMinor)">{{ money(result.resultMinor, result) }}</strong></div>
          </div>
          <CategoryBreakdown v-if="profitByCategory" :rows="profitByCategory.breakdown" :currencies="profitByCategory.currencies" />
          <p class="lf-muted">{{ t('librefinance', 'Actual result for the period. Excludes forecasts and pending bank statements.') }}</p>
        </template>
        <template v-if="result && currentKind === 'cash_flow'">
          <div class="lf-report-actions" style="margin-bottom: 1rem;">
            <NcButton :disabled="busy" @click="exportCashFlow">
              {{ t('librefinance', 'Export CSV') }}
            </NcButton>
          </div>
          <p class="lf-muted">{{ t('librefinance', 'Account') }}:
            {{ bankOptions.find(option => option.value === (result.bankAccountId ?? 0))?.label ?? result.bankAccountId }}
          </p>
          <div class="lf-report-metrics">
            <div><span>{{ t('librefinance', 'Opening balance') }}</span><strong>{{ money(result.openingMinor, result) }}</strong></div>
            <div><span>{{ t('librefinance', 'Change') }}</span><strong>{{ money(result.netMinor, result) }}</strong></div>
            <div><span>{{ t('librefinance', 'Closing balance') }}</span><strong>{{ money(result.closingMinor, result) }}</strong></div>
          </div>
          <h3>{{ t('librefinance', 'Movements by month') }}</h3>
          <div v-if="result.months.length" class="lf-table-scroll"><table class="lf-data-table">
            <thead><tr>
              <th>{{ t('librefinance', 'Month') }}</th>
              <th class="lf-numeric">{{ t('librefinance', 'Net change') }}</th>
            </tr></thead>
            <tbody><tr v-for="month in result.months" :key="month.month">
              <td>{{ projectedMonthLabel(month.month) }}</td><td class="lf-numeric"><span :class="amountTone(month.netMinor)">{{ money(month.netMinor, result) }}</span></td>
            </tr></tbody>
          </table></div>
          <NcEmptyContent v-else :name="t('librefinance', 'No movements in this period')" />
        </template>
        <template v-if="result && currentKind === 'trial_balance'">
          <p class="lf-muted">{{ t('librefinance', 'Reference date') }}: <time :datetime="result.through">{{ formatLedgerDate(result.through) }}</time></p>
          <p v-if="activeAccountClass" class="lf-muted">{{ t('librefinance', 'Filtered by class: {class}. The filter is applied on the server before pagination.', { class: classes[activeAccountClass] }, { escape: false, sanitize: false }) }}</p>
          <div v-if="trial.length" class="lf-table-scroll"><table class="lf-data-table">
            <thead><tr><th v-for="column in activeBalanceColumns" :key="column"
              :class="{ 'lf-numeric': column === 'balanceMinor' }">
              {{ balanceColumns.find(field => field.id === column)?.label }}</th></tr></thead>
            <tbody><tr v-for="account in orderedTrial" :key="account.id">
              <td v-for="column in activeBalanceColumns" :key="column"
                :class="{ 'lf-numeric': column === 'balanceMinor', 'lf-code': column === 'code' }">
                <strong v-if="column === 'name'">{{ account.name }}</strong>
                <template v-else-if="column === 'balanceMinor'">{{ money(account.balanceMinor, account) }}</template>
                <template v-else-if="column === 'class'">{{ classes[account.class] || account.class }}</template>
                <template v-else>{{ account.code }}</template>
              </td>
            </tr></tbody>
          </table></div>
          <NcEmptyContent v-else :name="t('librefinance', 'No account found')" />
          <div v-if="trialNext" class="lf-table-footer"><NcButton :disabled="busy" @click="loadMore">{{ t('librefinance', 'More accounts') }}</NcButton></div>
        </template>
        </template>
        <details class="lf-finance-explanation">
          <summary>{{ t('librefinance', 'How are these numbers calculated?') }}</summary>
          <p>{{ t('librefinance', 'Reports use only posted entries in the workspace. They exclude pending statements, projections and unposted tax data. New accounting models still require their own calculation services and formal validation.') }}</p>
        </details>
      </section>
    </div>
    <NcDialog size="normal" content-classes="lf-finance-dialog-content" :open="editorOpen"
      :name="draft.id ? t('librefinance', 'Edit report') : t('librefinance', 'New report')" @update:open="editorOpen = $event">
      <form class="lf-dialog-form" @submit.prevent="saveReport">
        <p>{{ t('librefinance', 'Register a report configuration from an existing report. Creating entirely new accounting reports is a future capability.') }}</p>
        <NcNoteCard v-if="modalError" type="error" role="alert">{{ modalError }}</NcNoteCard>
        <NcTextField v-model="draft.name" :label="t('librefinance', 'Report name')" required maxlength="120" />
        <LfSelect id="lf-saved-report-kind" v-model="draft.kind" :label="t('librefinance', 'Base template')"
          :options="savedReportKinds.map(item => ({value:item.value,label:item.label}))" />
        <div class="lf-form-grid">
          <LfDateField v-if="draft.kind !== 'trial_balance'" id="lf-saved-report-from" v-model="draft.from" :label="t('librefinance', 'From')" />
          <LfDateField id="lf-saved-report-through" v-model="draft.through"
            :label="draft.kind === 'trial_balance' ? t('librefinance', 'Reference date') : t('librefinance', 'Through')" />
        </div>
        <section v-if="draft.kind === 'trial_balance'" class="lf-report-builder">
          <h3>{{ t('librefinance', 'Customize the table') }}</h3>
          <p class="lf-muted">{{ t('librefinance', 'Choose columns, their order and the account class. Accounting calculations do not change.') }}</p>
          <div class="lf-report-column-options">
            <NcCheckboxRadioSwitch v-for="column in balanceColumns" :key="column.id"
              :model-value="draft.columns?.includes(column.id)" type="checkbox"
              @update:model-value="setReportColumn(column.id, $event)">
              {{ column.label }}</NcCheckboxRadioSwitch>
          </div>
          <LfSelect id="lf-saved-report-account-class" v-model="draft.accountClass"
            :label="t('librefinance', 'Show only accounts of class')" :options="classOptions" />
          <NcNoteCard type="info">{{ t('librefinance', 'This version configures the trial balance presentation and class filter; it does not create custom formulas or financial statements.') }}</NcNoteCard>
        </section>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="editorOpen=false">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton variant="primary" type="submit" :disabled="catalogBusy">{{ t('librefinance', 'Save report') }}</NcButton>
        </div>
      </form>
    </NcDialog>
    <NcDialog size="normal" content-classes="lf-finance-dialog-content" :open="Boolean(deleteTarget)"
      :name="t('librefinance', 'Permanently delete report')" @update:open="!$event && (deleteTarget = null)">
      <div class="lf-dialog-form">
        <NcNoteCard type="warning">{{ t('librefinance', 'This action permanently deletes the report configuration, even if it is archived. It does not remove accounting information.') }}</NcNoteCard>
        <p>{{ t('librefinance', 'Delete {name}?', { name: deleteTarget?.name }, { escape: false, sanitize: false }) }}</p>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="deleteTarget=null">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton variant="primary" :disabled="catalogBusy" @click="deleteReport">
            {{ t('librefinance', 'Delete configuration') }}
          </NcButton>
        </div>
      </div>
    </NcDialog>
    <NcDialog size="normal" content-classes="lf-finance-dialog-content" :open="Boolean(archiveTarget)"
      :name="t('librefinance', 'Archive report')" @update:open="!$event && (archiveTarget = null)">
      <div class="lf-dialog-form">
        <p>{{ t('librefinance', 'Archive {name}? The template will no longer appear in the catalog. Ledger entries and accounting data will remain intact.', { name: archiveTarget?.name }, { escape: false, sanitize: false }) }}</p>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="archiveTarget=null">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton variant="primary" :disabled="catalogBusy" @click="archiveReport">{{ t('librefinance', 'Archive template') }}</NcButton>
        </div>
      </div>
    </NcDialog>
  </div>
</template>
