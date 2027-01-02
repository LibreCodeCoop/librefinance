<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { n, t } from '@nextcloud/l10n'
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcFilePicker from '@nextcloud/vue/components/NcFilePicker'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import { mdiPlus, mdiRefresh, mdiBankOutline, mdiFileUploadOutline, mdiFileDelimitedOutline, mdiFileCodeOutline,
  mdiInformationOutline, mdiCashCheck, mdiCheckDecagramOutline, mdiFileDocumentOutline, mdiPaperclip, mdiRepeat,
  mdiSwapVertical, mdiCheckCircleOutline, mdiCalendarRange, mdiShapeOutline, mdiAccountOutline, mdiCashMultiple, mdiLinkVariant } from '@mdi/js'
import LfAccountName from '../components/LfAccountName.vue'
import LfPageHeader from '../components/LfPageHeader.vue'
import LfDateField from '../components/LfDateField.vue'
import LfFilterBar from '../components/LfFilterBar.vue'
import LfSelect from '../components/LfSelect.vue'
import StatementReviewDialog from '../components/StatementReviewDialog.vue'
import CashPaymentDialog from '../components/CashPaymentDialog.vue'
import SeveralPaymentsDialog from '../components/SeveralPaymentsDialog.vue'
import StatementImportPreview from '../components/StatementImportPreview.vue'
import { useStatementImportPreview } from '../composables/useStatementImportPreview.js'
import CustomFieldsPanel from '../components/CustomFieldsPanel.vue'
import EvidenceLinkPanel from '../components/EvidenceLinkPanel.vue'
import LinkInvoiceDialog from '../components/LinkInvoiceDialog.vue'
import MovementDetailsDialog from '../components/MovementDetailsDialog.vue'
import { bothSidesReviewed, approveRecurrence, changeRecurrence, financeApi, financeError, financeRead, recurrenceOccurrences,
  recurrenceTemplates, reviseRecurrence } from '../services/api.js'
import { describeRule, endOptions, frequencyOptions, ruleParams, ruleProblem } from '../recurrenceRule.js'
import { categoryOptions as categoryChoiceOptions, movementCounterparts } from '../categories.js'
import { recordableCategory } from '../statementRecord.js'
import { businessToday, formatLedgerDate, zonedDateTimeParts } from '../date.js'
import { useUrlFilters } from '../composables/useUrlFilters.js'
import { isoDate, oneOf, positiveId, text } from '../urlFilters.js'
import { latestRequest } from '../latestRequest.js'
import { useKeptVisible } from '../composables/useKeptVisible.js'
import { amountParser, categoryFilterOptions, contactFilterOptions } from '../listFilterOptions.js'
import { AMOUNT_OPERATORS, PERIOD_OPERATORS, exclusionList, exclusionParam, negatedFromList } from '../filterOperators.js'
import LfCategory from '../components/LfCategory.vue'
import LfDataTable from '../components/LfDataTable.vue'
import { useListTable } from '../composables/useListTable.js'
import { useCustomFieldList } from '../composables/useCustomFieldList.js'
import LfCustomFieldCell from '../components/LfCustomFieldCell.vue'
import { fieldFiltersParam, parseFieldFilters, serializeFieldFilters } from '../customFields.js'

const w = inject('lfWorkspace')
const amountPlaceholder = computed(() => w.amountInput(0))
const navigate = inject('lfNavigate', () => {})
const focusedInvoice = inject('lfFocusedInvoice', ref(null))
const directionHint = inject('lfFinanceDirectionHint', ref('all'))
const bankContext = inject('lfBankContext', ref(0))
const rows = ref([])
const nextCursor = ref(null)
// The paginated list sorts on the server: by date or by the amount shown.
const tableColumns = [
  { key: 'date', label: t('librefinance', 'Date'), sortable: true, firstDirection: 'desc' },
  { key: 'description', label: t('librefinance', 'Description'), required: true, class: 'lf-col-clip lf-col-main' },
  { key: 'type', label: t('librefinance', 'Type'), class: 'lf-col-extra' },
  { key: 'category', label: t('librefinance', 'Category'), class: 'lf-col-clip lf-col-category lf-col-detail' },
  { key: 'account', label: t('librefinance', 'Account'), class: 'lf-col-clip lf-col-account lf-col-secondary',
    title: row => row.accountId ? w.accountNameById(row.accountId) : '' },
  { key: 'status', label: t('librefinance', 'Status'), class: 'lf-col-secondary' },
  { key: 'amount', label: t('librefinance', 'Amount'), sortable: true, firstDirection: 'desc', required: true,
    class: 'lf-numeric' },
]
const table = useListTable('activity', tableColumns,
  { sortKey: 'date', sortDirection: 'desc', spaceId: () => w.activeId.value })
const order = computed(() => (table.sortKey.value || 'date') + '_' + table.sortDirection.value)
// Custom fields of the movements (journal entries): optional columns and one filter each.
const fieldList = useCustomFieldList(w, () => ['journal'])
const listColumns = computed(() => [...tableColumns, ...fieldList.columns.value])
watch(listColumns, columns => table.setColumns(columns))
const cellSlot = column => 'cell-' + column.key
const loading = ref(false)
// The whole list is being read again (not one more page of it).
const refreshing = ref(false)
const error = ref('')
const moreFailed = ref(false)
const success = ref('')
const everHadRows = ref(false)
const accountFilter = ref(Number(bankContext.value) || 0)
// Applied filters are restored only for the same workspace; the shell clears
// them when the selected workspace changes.
const restored = w.activityFilters?.value?.spaceId === Number(w.activeId.value)
  ? w.activityFilters.value : null
const directionFilter = ref(restored?.direction ?? 'all')
const statusFilter = ref(restored?.state ?? 'all')
const search = ref(restored?.search ?? '')
const period = ref({ from: restored?.from ?? '', through: restored?.through ?? '', op: restored?.periodOp ?? 'between' })
const categoryFilter = ref(restored?.categoryId ?? 0)
const contactFilter = ref(restored?.contactId ?? 0)
const amountRange = ref({ min: restored?.amountMin ?? 0, max: restored?.amountMax ?? 0, op: restored?.amountOp ?? 'between' })
// Choice filters inverted to "is not".
const negatable = ['category', 'contact']
const negated = ref(negatedFromList(restored?.exclude, negatable))
if (restored?.fields) fieldList.filters.value = parseFieldFilters(restored.fields)
const exclude = computed(() => exclusionParam(negated.value,
  { category: categoryFilter.value, contact: contactFilter.value }, amountRange.value))
watch([directionFilter, statusFilter, search, period, categoryFilter, contactFilter, amountRange, negated,
  fieldList.filters], () => {
  if (!w.activityFilters || !w.activeId.value) return
  w.activityFilters.value = {
    spaceId: Number(w.activeId.value), direction: directionFilter.value,
    state: statusFilter.value, search: search.value,
    from: period.value.from, through: period.value.through,
    categoryId: categoryFilter.value, contactId: contactFilter.value,
    amountMin: amountRange.value.min, amountMax: amountRange.value.max,
    periodOp: period.value.op, amountOp: amountRange.value.op,
    exclude: negatable.filter(name => negated.value[name]).join(','),
    fields: serializeFieldFilters(fieldList.filters.value),
  }
})
// Applied filters also live in the URL: a reload keeps them and a copied
// link opens the same filtered list (the server still authorizes each read).
useUrlFilters({
  direction: { default: 'all', parse: oneOf(['all', 'in', 'out']) },
  state: { default: 'all', parse: oneOf(['all', 'posted', 'planned', 'pending']) },
  accountId: { default: 0, parse: positiveId },
  search: { default: '', parse: text },
  from: { default: '', parse: isoDate },
  through: { default: '', parse: isoDate },
  categoryId: { default: 0, parse: positiveId },
  contactId: { default: 0, parse: positiveId },
  amountMin: { default: 0, parse: positiveId },
  amountMax: { default: 0, parse: positiveId },
  periodOp: { default: 'between', parse: oneOf(PERIOD_OPERATORS) },
  amountOp: { default: 'between', parse: oneOf(AMOUNT_OPERATORS) },
  not: { default: '', parse: exclusionList(negatable) },
  fields: { default: '', parse: fieldFiltersParam },
}, {
  direction: directionFilter,
  state: statusFilter,
  accountId: { get: () => Number(accountFilter.value) || 0,
    set: id => { accountFilter.value = id; bankContext.value = id } },
  search: { get: () => search.value, set: value => { search.value = value } },
  from: { get: () => period.value.from,
    set: value => { period.value = { ...period.value, from: value } } },
  through: { get: () => period.value.through,
    set: value => { period.value = { ...period.value, through: value } } },
  categoryId: categoryFilter,
  contactId: contactFilter,
  amountMin: { get: () => amountRange.value.min, set: value => { amountRange.value = { ...amountRange.value, min: value } } },
  amountMax: { get: () => amountRange.value.max, set: value => { amountRange.value = { ...amountRange.value, max: value } } },
  periodOp: { get: () => period.value.op, set: value => { period.value = { ...period.value, op: value } } },
  amountOp: { get: () => amountRange.value.op, set: value => { amountRange.value = { ...amountRange.value, op: value } } },
  not: { get: () => negatable.filter(name => negated.value[name]).join(','),
    set: value => { negated.value = negatedFromList(value, negatable) } },
  fields: { get: () => serializeFieldFilters(fieldList.filters.value),
    set: value => { fieldList.filters.value = parseFieldFilters(value) } },
}, { ranges: [['from', 'through'], ['amountMin', 'amountMax']],
  // Filters kept in this session win over the saved ones.
  saved: restored ? '' : table.savedFilters(), onWrite: table.rememberFilters })
const hasPeriod = computed(() => Boolean(period.value.from || period.value.through))
let requestVersion = 0
const selectedBank = computed(() => w.banks.value.find(a => Number(a.id) === Number(accountFilter.value)))
const banks = computed(() => w.banks.value)
const showFilters = computed(() => everHadRows.value || rows.value.length > 0
  || !!search.value || directionFilter.value !== 'all'
  || statusFilter.value !== 'all' || !!accountFilter.value || hasPeriod.value
  || !!categoryFilter.value || !!contactFilter.value || !!amountRange.value.min || !!amountRange.value.max
  || fieldList.active.value)
const filterBarShown = useKeptVisible(showFilters, () => w.activeId.value)
const filterOptions = [
  { value:'all', label:t('librefinance', 'All') }, {value:'in',label:t('librefinance', 'Inflows')},
  {value:'out',label:t('librefinance', 'Outflows')},
]
const stateOptions = [
  {value:'all',label:t('librefinance', 'All')}, {value:'posted',label:t('librefinance', 'Posted movements')},
  {value:'planned',label:t('librefinance', 'Planned movements')}, {value:'pending',label:t('librefinance', 'Pending review')},
]
function enabled(moduleId) {
  return w.modulesLoadedFor.value === Number(w.activeId.value)
    && w.modules.value.some(m => m.id === moduleId && m.enabled)
}
const canPlan = computed(() => enabled('librefinance_obligations'))
const canReviewBank = computed(() => enabled('librefinance_banking'))
const paymentBatchStart = inject('lfPaymentBatchStart', ref(false))
function payInBatch() {
  paymentBatchStart.value = true
  navigate('payments')
}
const canInvoice = computed(() => enabled('librefinance_invoicing'))
function query(cursor = '') {
  const query = new URLSearchParams({
    direction:directionFilter.value, state:statusFilter.value,
    accountId:String(accountFilter.value), search:search.value,
  })
  if (period.value.from) query.set('from', period.value.from)
  if (period.value.through) query.set('through', period.value.through)
  if (categoryFilter.value) query.set('categoryId', String(categoryFilter.value))
  if (contactFilter.value) query.set('contactId', String(contactFilter.value))
  if (amountRange.value.min) query.set('amountMin', String(amountRange.value.min))
  if (amountRange.value.max) query.set('amountMax', String(amountRange.value.max))
  if (exclude.value) query.set('exclude', exclude.value)
  fieldList.apply(query)
  if (order.value !== 'date_desc') query.set('order', order.value)
  if (cursor) query.set('cursor', cursor)
  return '/activity?' + query.toString()
}
const request = latestRequest()
let rowsSpace = 0
async function load() {
  const token = ++requestVersion
  const signal = request.start()
  // The rows stay, dimmed, until the new ones arrive; never those of another workspace.
  if (rowsSpace !== Number(w.activeId.value)) rows.value = []
  nextCursor.value = null
  error.value = ''
  moreFailed.value = false
  if (!w.activeId.value || w.modulesLoadedFor.value !== Number(w.activeId.value)) {
    rows.value = []
    loading.value = false
    refreshing.value = false
    return
  }
  const spaceId = Number(w.activeId.value)
  rowsSpace = spaceId
  loading.value = true
  refreshing.value = true
  try {
    const result = await financeRead('librefinance', spaceId, query(), signal)
    if (token !== requestVersion || spaceId !== Number(w.activeId.value)) return
    rows.value = result.items || []
    nextCursor.value = result.nextCursor || null
    if (rows.value.length) everHadRows.value = true
  } catch (cause) {
    if (token === requestVersion) {
      rows.value = []
      error.value = financeError(cause)
    }
  } finally {
    if (token === requestVersion) loading.value = refreshing.value = false
  }
}
// Typing again abandons the search in progress; the field always sends the final text next.
function interruptSearch() {
  if (!refreshing.value) return
  requestVersion++
  request.stop()
}
function applySearch(value) {
  if (value !== search.value) search.value = value
  else if (refreshing.value) load()
}
async function more() {
  if (!nextCursor.value || loading.value) return
  const token = requestVersion
  const spaceId = Number(w.activeId.value)
  const cursor = nextCursor.value
  loading.value = true
  error.value = ''
  moreFailed.value = false
  try {
    const result = await financeApi('librefinance', spaceId, query(cursor))
    if (token !== requestVersion || spaceId !== Number(w.activeId.value)) return
    rows.value = [...rows.value, ...(result.items || [])]
    nextCursor.value = result.nextCursor || null
  } catch (cause) {
    if (token === requestVersion) {
      error.value = financeError(cause)
      moreFailed.value = true
    }
  } finally {
    if (token === requestVersion) loading.value = false
  }
}
function setAccount(id) {
  const chosen = Number(id)
  accountFilter.value = chosen
  bankContext.value = chosen
}
// A bank statement is evidence inside the same activity feed. The bank
// extension is used only for scoped import/match operations, never as a
// second user-facing register.
const importOpen = ref(false)
const importFormat = ref('csv')
const allowedBankFormats = ref([])
const bankFormatsLoading = ref(true)
let bankFormatSequence = 0
const importAccount = ref(0)
const importFile = ref(null)
const csvExample = 'data:text/csv;charset=utf-8,' + encodeURIComponent(
  'id,date,amount,description\nexemplo-001,2026-11-22,-25.90,Pagamento de exemplo\n'
  + 'exemplo-002,2026-11-22,150.00,Recebimento de exemplo\n')
const importError = ref('')
const reconcileRow = ref(null)
async function loadAllowedBankFormats() {
  const token = ++bankFormatSequence
  const spaceId = Number(w.activeId.value)
  bankFormatsLoading.value = true
  allowedBankFormats.value = []
  if (!spaceId || Number(w.space.value?.id) !== spaceId) {
    bankFormatsLoading.value = false
    return
  }
  if (w.space.value.saasManaged !== true) {
    allowedBankFormats.value = ['csv', 'ofx']
    bankFormatsLoading.value = false
    return
  }
  try {
    const path = generateUrl('/apps/librefinance/api/saas/v1/workspaces/'
      + spaceId + '/policies/banking.allowedImportFormats')
    const response = await axios.get(path)
    if (token !== bankFormatSequence || Number(w.activeId.value) !== spaceId) return
    const actual = response.data.effectiveValue
    allowedBankFormats.value = Array.isArray(actual)
      ? ['csv', 'ofx'].filter(format => actual.includes(format)) : []
  } catch {
    if (token === bankFormatSequence) allowedBankFormats.value = []
  } finally {
    if (token === bankFormatSequence) bankFormatsLoading.value = false
  }
}
function openImport(format = 'csv') {
  if (!allowedBankFormats.value.includes(format) || bankFormatsLoading.value
    || !w.writable.value
    || !canReviewBank.value || !banks.value.length) return
  importFormat.value=format
  importError.value=''
  importFile.value=null
  importAccount.value = Number(accountFilter.value)
    || (banks.value.length===1 ? Number(banks.value[0].id) : 0)
  importOpen.value=true
}
function closeImport() {
  if (importing.value) return
  importOpen.value=false
  importFile.value=null
  importError.value=''
}
function chooseImportFile(files) {
  resetImportPreview()
  if (!Array.isArray(files) || files.length !== 1) {
    importFile.value=null
    importError.value=t('librefinance', 'Select only one file.')
    return
  }
  const file=files[0]
  if (!file.name.toLowerCase().endsWith('.'+importFormat.value)) {
    importFile.value=null
    importError.value=t('librefinance', 'Select a {format} file.', { format: importFormat.value.toUpperCase() }, { escape: false, sanitize: false })
    return
  }
  if(file.size>262144 || file.size===0) {
    importFile.value=null
    importError.value=t('librefinance', 'The file must not be empty or exceed 256 KiB.')
    return
  }
  importFile.value=file
}
const importAllowed = computed(() => w.writable.value && canReviewBank.value
  && Number(w.space.value?.id) === Number(w.activeId.value)
  && !bankFormatsLoading.value && allowedBankFormats.value.includes(importFormat.value)
  && banks.value.some(bank => Number(bank.id) === Number(importAccount.value)))
const { preview: importPreview, previewing, confirming: importing, canConfirm: canConfirmImport,
  reset: resetImportPreview, review: reviewStatementImport, confirm: importStatement } =
  useStatementImportPreview({
    spaceId: w.activeId, account: importAccount, file: importFile, format: importFormat,
    allowed: importAllowed, open: importOpen, error: importError,
    async onConfirmed(result, bankId) {
      closeImport()
      success.value = t('librefinance', 'Imported movements: {imported}; already present: {skipped}. Review pending items in the list.', {
        imported: result.imported, skipped: result.skipped,
      })
      if (accountFilter.value !== bankId) setAccount(bankId)
      else await load()
    },
  })
function reviewStatement(row) {
  if (!w.writable.value || !canReviewBank.value
    || row.source!=='statement' || row.state!=='pending'
    || !banks.value.some(bank=>Number(bank.id)===Number(row.accountId))) return
  reconcileRow.value={...row}
}
async function onReviewed({ recorded, bothSides }) {
  reconcileRow.value=null
  success.value=bothSides ? bothSidesReviewed()
    : recorded ? t('librefinance', 'Movement recorded and reviewed.')
      : t('librefinance', 'Movement reviewed. No new payment was recorded.')
  await w.refreshCurrent({preserveView:true})
  await load()
}
// Money in or out that pays nothing yet: a posted movement or a bank line still to be reviewed.
function canLinkInvoice(row) {
  return canInvoice.value && w.writable.value && ['in', 'out'].includes(row.kind) && !row.invoiceId
    && Number(row.accountId) > 0 && !row.reversal
    && (row.source === 'journal' || (row.source === 'statement' && canReviewBank.value))
}
const linkRow = ref(null)
function linkInvoice(row) {
  detailsRow.value = null
  linkRow.value = { ...row }
}
async function onLinkClosed(changed) {
  linkRow.value = null
  if (changed) await load()
}
async function onInvoiceLinked(document) {
  linkRow.value = null
  await w.refreshCurrent({ preserveView: true })
  await load()
  success.value = t('librefinance', 'Movement linked to {number}. No money was moved.', { number: document.number }, { escape: false, sanitize: false })
}
function viewInvoice(row) {
  if (!row.invoiceId || !canInvoice.value) return
  directionHint.value = row.kind === 'out' ? 'payable' : 'receivable'
  focusedInvoice.value = {
    spaceId:Number(w.activeId.value),
    id:Number(row.invoiceId),
    kind:row.kind === 'out' ? 'bill' : 'invoice',
  }
  navigate('documents', { preserveDirection:true })
}
// The activity feed is scoped by the server. The preview endpoint also
// rechecks the current workspace capability and the live obligation state.
function canPreviewRecurrence(row) {
  return canPlan.value && row.source === 'obligation' && row.state === 'planned'
    && Number.isSafeInteger(row.obligationId) && row.obligationId > 0
    && row.invoiceId === null && row.paidMinor === 0
}
// Management (pause, resume, stop) stays reachable for a source that already has a
// live template, even when the source was paid and can no longer be previewed.
function canManageRecurrence(row) {
  return canPlan.value && row.source === 'obligation'
    && Number.isSafeInteger(row.obligationId) && row.obligationId > 0
    && liveRecurrenceSources.value.has(row.obligationId)
}

// Evidence links use an explicit stable record identity (feed source and ID),
// never a description or file name. The server enforces every capability.
const evidenceRow = ref(null)
const evidenceBusy = ref(false)
const evidenceSubjectId = computed(() => evidenceRow.value
  ? String(evidenceRow.value.source) + ':' + String(evidenceRow.value.sourceId) : '')
// Revoking evidence is a manager/owner capability; operators may only read and link.
const canRevokeEvidence = computed(() => {
  const space = (w.spaces?.value || []).find(item => String(item.id) === String(w.activeId.value))
  return ['owner', 'manager'].includes(space?.role)
})
// Inspecting saved evidence is separate from linking it (auditors may read); the server
// enforces both capabilities, and the panel only offers the picker when linking is allowed.
function canOpenEvidence(row) {
  return /^[A-Za-z0-9][A-Za-z0-9_.-]{0,40}$/.test(String(row.source))
    && /^[A-Za-z0-9][A-Za-z0-9_.-]{0,40}$/.test(String(row.sourceId))
}
// Details are read-only: they never change the row or its source record.
const detailsRow = ref(null)
function openDetails(row) { detailsRow.value = row }
function openEvidence(row) {
  if (canOpenEvidence(row)) evidenceRow.value = row
}
// A workspace change closes the dialog and drops every selection and token.
watch(() => w.activeId.value, () => { evidenceRow.value = null; evidenceBusy.value = false })
watch(evidenceRow, value => { if (!value) evidenceBusy.value = false })

const recurrenceRow = ref(null)
const recurrenceLoading = ref(false)
const recurrenceError = ref('')
const recurrenceResult = ref(null)
const recurrenceCount = ref(2)
const recurrenceStepMonths = ref(1)
const recurrencePolicy = ref('clamp')
const recurrenceFrequency = ref('monthly')
const recurrenceLimitBy = ref('count')
const recurrenceUntil = ref('')
const recurrenceLead = ref(0)
const recurrenceFrequencyOptions = frequencyOptions()
const recurrenceEndOptions = endOptions()
// The rule form; recurrenceStepMonths holds "every N" for any frequency.
const recurrenceRuleForm = () => ({
  frequency: recurrenceFrequency.value, interval: Number(recurrenceStepMonths.value),
  limitBy: recurrenceLimitBy.value, count: Number(recurrenceCount.value), untilOn: recurrenceUntil.value,
  leadDays: Number(recurrenceLead.value), endOfMonth: recurrencePolicy.value,
})
const recurrencePolicyOptions = [
  { value: 'clamp', label: t('librefinance', 'Use last day of month') },
  { value: 'reject', label: t('librefinance', 'Reject unavailable day') },
]
let recurrenceGeneration = 0
let recurrenceTrigger = null
function invalidateRecurrence() {
  ++recurrenceGeneration
  recurrenceLoading.value = false
  recurrenceError.value = ''
  recurrenceResult.value = null
}
function closeRecurrence(restoreFocus = false) {
  const trigger = recurrenceTrigger
  const spaceId = Number(w.activeId.value)
  recurrenceTrigger = null
  invalidateRecurrence()
  recurrenceRow.value = null
  recurrenceTemplate.value = null
  recurrenceOccurrenceRows.value = []
  recurrenceBusy.value = false
  recurrenceNotice.value = ''
  recurrenceActionFailure.value = ''
  const generation = recurrenceGeneration
  // The dialog is unmounted when it closes. Restore focus only after its
  // focus trap is removed, and never to a previous workspace or dialog.
  if (restoreFocus && trigger) {
    nextTick(() => {
      if (generation === recurrenceGeneration && spaceId === Number(w.activeId.value)
        && !recurrenceRow.value && trigger.isConnected) trigger.focus()
    })
  }
}
function rowActionsToggle(row) {
  const key = String(row.source) + ':' + String(row.sourceId)
  return [...document.querySelectorAll('td[data-actions-for]')]
    .find(cell => cell.dataset.actionsFor === key)?.querySelector('button') || null
}
function openRecurrence(row, event) {
  if (!canPreviewRecurrence(row) && !canManageRecurrence(row)) return
  closeRecurrence()
  const clicked = event?.target instanceof Element ? event.target.closest('button') : null
  // A row action lives in a menu that closes on click: return focus to that row's menu toggle.
  recurrenceTrigger = clicked?.getAttribute('role') === 'menuitem' ? rowActionsToggle(row) : clicked
  recurrenceCount.value = 2
  recurrenceStepMonths.value = 1
  recurrencePolicy.value = 'clamp'
  recurrenceFrequency.value = 'monthly'
  recurrenceLimitBy.value = 'count'
  recurrenceUntil.value = ''
  recurrenceLead.value = 0
  recurrenceRow.value = row
  if (canPreviewRecurrence(row)) loadRecurrence()
  loadRecurrenceTemplate()
}
function recurrenceErrorMessage(cause) {
  switch (cause.response?.data?.error) {
    case 'recurrence_day_unavailable':
      return t('librefinance', 'A day is unavailable in a selected month. Adjust the interval or end-of-month policy.')
    case 'invalid_recurrence_template':
      return t('librefinance', 'This obligation is no longer eligible for recurrence preview.')
    case 'invalid_recurrence':
    case 'due_before_issue':
      return t('librefinance', 'Invalid recurrence options or dates.')
    default:
      return t('librefinance', 'Financial operation failed')
  }
}
async function loadRecurrence() {
  const row = recurrenceRow.value
  if (!row || !canPreviewRecurrence(row) || recurrenceLoading.value) return
  invalidateRecurrence()
  const rule = recurrenceRuleForm()
  const problem = ruleProblem(rule)
  if (problem || !['clamp', 'reject'].includes(rule.endOfMonth)) {
    recurrenceError.value = problem || t('librefinance', 'Invalid recurrence options or dates.')
    return
  }
  const spaceId = Number(w.activeId.value)
  const generation = recurrenceGeneration
  const current = () => generation === recurrenceGeneration
    && spaceId === Number(w.activeId.value) && recurrenceRow.value === row && canPlan.value
  recurrenceLoading.value = true
  try {
    const query = new URLSearchParams(Object.fromEntries(
      Object.entries(ruleParams(rule)).map(([key, value]) => [key, String(value)])))
    const data = await financeApi('librefinance_obligations', spaceId,
      '/obligations/' + row.obligationId + '/recurrence-preview?' + query.toString())
    if (current()) recurrenceResult.value = data
  } catch (cause) {
    if (current()) recurrenceError.value = recurrenceErrorMessage(cause)
  } finally {
    if (current()) recurrenceLoading.value = false
  }
}
// Generation lifecycle. Previewing creates nothing; enabling approves the exact
// previewed dates and amount; the server creates each obligation later through
// a Nextcloud background job. Neither step settles, posts or instructs a bank.
const recurrenceTemplate = ref(null)
const recurrenceOccurrenceRows = ref([])
const recurrenceBusy = ref(false)
const recurrenceNotice = ref('')
const recurrenceActionFailure = ref('')
const recurrenceStatusLabels = {
  pending: t('librefinance', 'Pending'),
  created: t('librefinance', 'Created'),
  blocked: t('librefinance', 'Blocked'),
  cancelled: t('librefinance', 'Cancelled'),
}
const recurrenceReasonLabels = {
  actor_unavailable: t('librefinance', 'The approving user is unavailable'),
  permission_denied: t('librefinance', 'The approving user no longer has permission'),
  space_not_found: t('librefinance', 'The approving user no longer has access to the workspace'),
  obligation_currency_mismatch: t('librefinance', 'The workspace currency changed'),
  obligation_not_found: t('librefinance', 'The source obligation was not found'),
  occurrence_outside_period: t('librefinance', 'The date is outside the template period'),
}
// Translated label when known; the raw server code is the fallback.
const recurrenceReasonLabel = code => recurrenceReasonLabels[code] ?? code
const recurrenceLive = computed(() => recurrenceTemplate.value?.status === 'active')
function recurrenceActionMessage(cause) {
  switch (cause.response?.data?.error) {
    case 'preview_changed':
      return t('librefinance', 'The preview changed. Preview again before enabling generation.')
    case 'recurrence_already_enabled':
      return t('librefinance', 'Generation is already enabled for this obligation.')
    case 'recurrence_not_future':
      return t('librefinance', 'No future occurrence remains to be generated.')
    case 'recurrence_stopped':
      return t('librefinance', 'This recurrence was stopped.')
    default:
      return recurrenceErrorMessage(cause)
  }
}
const recurrencePreviewable = computed(() => Boolean(recurrenceRow.value) && canPreviewRecurrence(recurrenceRow.value))
// Live templates of the workspace, newest first. They back both the per-row action and a
// standalone list, so a template stays manageable when its source has left the activity feed
// (fully paid, outside the loaded window) or can no longer be previewed.
const liveRecurrenceTemplates = ref([])
const liveRecurrenceSources = computed(() => new Set(liveRecurrenceTemplates.value.map(item => item.sourceObligationId)))
function manageRecurrenceTemplate(template, event) {
  openRecurrence({
    source: 'obligation', obligationId: template.sourceObligationId, state: 'template',
    description: template.description, totalMinor: template.amountMinor, currency: template.currency,
    invoiceId: null, paidMinor: 0,
  }, event)
}
let recurrenceSourcesToken = 0
// Source obligations with a live template, read page by page (bounded) so the
// management action is offered even after the source can no longer be previewed.
// Remaining cursor when the bounded scan stopped before the oldest template; the list then
// offers "Load more recurrences" so older live templates stay reachable.
const liveRecurrenceCursor = ref(0)
async function scanRecurrenceTemplates(token, spaceId, startBefore, live) {
  let beforeId = startBefore
  for (let page = 0; page < 20; page++) {
    const data = await recurrenceTemplates(spaceId, { beforeId })
    if (token !== recurrenceSourcesToken) return false
    for (const item of data.templates) if (item.status === 'active') live.push(item)
    if (!data.nextBeforeId) { liveRecurrenceCursor.value = 0; return true }
    beforeId = data.nextBeforeId
  }
  liveRecurrenceCursor.value = beforeId
  return true
}
async function refreshRecurrenceSources() {
  const token = ++recurrenceSourcesToken
  const spaceId = Number(w.activeId.value)
  if (!canPlan.value || !Number.isSafeInteger(spaceId) || spaceId < 1) {
    liveRecurrenceTemplates.value = []
    liveRecurrenceCursor.value = 0
    return
  }
  const live = []
  try {
    if (await scanRecurrenceTemplates(token, spaceId, 0, live)) liveRecurrenceTemplates.value = live
  } catch {
    if (token === recurrenceSourcesToken) { liveRecurrenceTemplates.value = []; liveRecurrenceCursor.value = 0 }
  }
}
async function moreRecurrenceSources() {
  const token = ++recurrenceSourcesToken
  const spaceId = Number(w.activeId.value)
  if (!canPlan.value || !liveRecurrenceCursor.value) return
  const live = [...liveRecurrenceTemplates.value]
  try {
    if (await scanRecurrenceTemplates(token, spaceId, liveRecurrenceCursor.value, live)) {
      liveRecurrenceTemplates.value = live
    }
  } catch { /* keep the templates already listed and the cursor for a retry */ }
}
// Follow the occurrence cursor until exhausted, with a bounded page count.
async function allRecurrenceOccurrences(spaceId, templateId) {
  const all = []
  let afterId = 0
  for (let page = 0; page < 40; page++) {
    const data = await recurrenceOccurrences(spaceId, templateId, afterId)
    all.push(...data.occurrences)
    if (!data.nextAfterId) break
    afterId = data.nextAfterId
  }
  return all
}
watch([() => w.activeId.value, canPlan], refreshRecurrenceSources, { immediate: true })
function recurrenceCurrent(row, spaceId) {
  return recurrenceRow.value === row && spaceId === Number(w.activeId.value) && canPlan.value
}
async function loadRecurrenceTemplate() {
  const row = recurrenceRow.value
  if (!row) return
  const spaceId = Number(w.activeId.value)
  try {
    // Server-side lookup by source: independent of how many newer templates exist.
    const list = await recurrenceTemplates(spaceId, { sourceObligationId: row.obligationId })
    if (!recurrenceCurrent(row, spaceId)) return
    const mine = list.templates.filter(item => item.sourceObligationId === row.obligationId)
    const found = mine.find(item => item.status === 'active') ?? mine[0] ?? null
    const occurrences = found ? await allRecurrenceOccurrences(spaceId, found.id) : []
    if (!recurrenceCurrent(row, spaceId)) return
    recurrenceTemplate.value = found
    recurrenceOccurrenceRows.value = occurrences
  } catch (cause) {
    if (recurrenceCurrent(row, spaceId)) recurrenceActionFailure.value = recurrenceActionMessage(cause)
  }
}
async function enableRecurrence() {
  const row = recurrenceRow.value
  const preview = recurrenceResult.value
  if (!row || !preview || recurrenceBusy.value || !canPlan.value) return
  const spaceId = Number(w.activeId.value)
  const payload = {
    ...ruleParams(recurrenceRuleForm()),
    approvedIssuedOn: preview.occurrences.map(item => item.issuedOn),
    approvedAmountMinor: preview.amountMinor,
  }
  const existing = recurrenceLive.value ? recurrenceTemplate.value : null
  recurrenceBusy.value = true
  recurrenceActionFailure.value = ''
  recurrenceNotice.value = ''
  try {
    const data = existing
      ? await reviseRecurrence(spaceId, existing.id, payload)
      : await approveRecurrence(spaceId, row.obligationId, payload)
    // The server changed: refresh the workspace list whether or not this dialog is still open.
    refreshRecurrenceSources()
    if (!recurrenceCurrent(row, spaceId)) return
    const occurrences = await allRecurrenceOccurrences(spaceId, data.template.id)
    if (!recurrenceCurrent(row, spaceId)) return
    recurrenceTemplate.value = data.template
    recurrenceOccurrenceRows.value = occurrences
    recurrenceNotice.value = existing
      ? t('librefinance', 'New version applied. Created obligations were kept.')
      : t('librefinance', 'Generation enabled. Obligations are created on their issue dates.')
  } catch (cause) {
    if (recurrenceCurrent(row, spaceId)) recurrenceActionFailure.value = recurrenceActionMessage(cause)
  } finally {
    if (recurrenceRow.value === row) recurrenceBusy.value = false
  }
}
async function changeRecurrenceState(action) {
  const row = recurrenceRow.value
  const template = recurrenceTemplate.value
  if (!row || !template || recurrenceBusy.value || !canPlan.value) return
  const spaceId = Number(w.activeId.value)
  recurrenceBusy.value = true
  recurrenceActionFailure.value = ''
  recurrenceNotice.value = ''
  try {
    const data = await changeRecurrence(spaceId, template.id, action)
    refreshRecurrenceSources()
    if (!recurrenceCurrent(row, spaceId)) return
    const occurrences = await allRecurrenceOccurrences(spaceId, template.id)
    if (!recurrenceCurrent(row, spaceId)) return
    recurrenceTemplate.value = data.template
    recurrenceOccurrenceRows.value = occurrences
    recurrenceNotice.value = action === 'stop'
      ? t('librefinance', 'Generation stopped. Existing obligations were kept.')
      : action === 'pause'
        ? t('librefinance', 'Generation paused.')
        : t('librefinance', 'Generation resumed.')
  } catch (cause) {
    if (recurrenceCurrent(row, spaceId)) recurrenceActionFailure.value = recurrenceActionMessage(cause)
  } finally {
    if (recurrenceRow.value === row) recurrenceBusy.value = false
  }
}
watch([recurrenceCount, recurrenceStepMonths, recurrencePolicy, recurrenceFrequency, recurrenceLimitBy,
  recurrenceUntil, recurrenceLead], invalidateRecurrence, { flush: 'sync' })
watch(canPlan, available => { if (!available) closeRecurrence() })

const payment = ref(null)
const paymentError = ref('')
async function pay(row) {
  paymentError.value = ''
  if (!row.obligationId || !w.writable.value) return
  if (row.invoiceId && canInvoice.value) {
    try {
      const spaceId = Number(w.activeId.value)
      const data = await financeApi('librefinance', spaceId, '/invoices/' + row.invoiceId)
      if (spaceId !== Number(w.activeId.value)) return
      payment.value = {source:'invoice', kind:row.kind==='in'?'receivable':'payable',
        record:data.invoice}
    } catch (cause) { paymentError.value = financeError(cause) }
    return
  }
  payment.value = {
    source:'obligation',kind:row.kind==='in'?'receivable':'payable',
    record:{id:row.obligationId,description:row.description,
      amount_minor:row.totalMinor,paid_minor:row.paidMinor},
  }
}
async function onPaid() {
  success.value = t('librefinance', 'Movement recorded.')
  await w.refreshCurrent({ preserveView:true })
  load()
}
const severalOpen = ref(false)
async function onSeveralRecorded(count) {
  success.value = n('librefinance', '%n bill recorded.', '%n bills recorded.', count)
  await w.refreshCurrent({ preserveView: true })
  load()
}
const formOpen = ref(false)
const formSaving = ref(false)
const formError = ref('')
const kind = ref('out')
const timing = ref('planned')
const today = () => businessToday()
const form = ref({ description:'', amount:'', date:today(), dueOn:today(),
  accountId:0, categoryId:0, counterId:0, customFields:{} })
const bankOptions = computed(() => banks.value.map(a => ({value:a.id,label:a.name,account:a})))
const counterpartOptions = computed(() => movementCounterparts(w.accounts.value,
  w.categoryRecords.value, kind.value==='in' ? 'income' : 'expense')
  .map(a => ({value:a.id,label:a.name})))
const formCategoryOptions = computed(() => {
  const options = categoryChoiceOptions(w.categoryRecords.value,
    recordableCategory(w.categoryRecords.value, kind.value==='in' ? 1 : -1))
  return options.length ? [...options, {value:0,label:t('librefinance', 'No category')}] : []
})
// A category already leads to its ledger account; the account is asked only without one,
// and only when there is a choice.
const asksCounterpart = computed(() => counterpartOptions.value.length > 1
  && form.value.categoryId !== '' && !Number(form.value.categoryId))
const counterpartId = computed(() => {
  if (form.value.categoryId === '') return 0
  if (Number(form.value.categoryId)) {
    return Number(w.categoryRecords.value.find(record =>
      Number(record.id) === Number(form.value.categoryId))?.effective_account_id) || 0
  }
  return Number(form.value.counterId) || 0
})
// Without categories the choice is made; with them the person must choose, even "No category".
const firstCategory = () => formCategoryOptions.value.length ? '' : 0
const soleCounterpart = () => counterpartOptions.value.length === 1
  ? Number(counterpartOptions.value[0].value) : 0
function start() {
  kind.value = 'out'
  timing.value = canPlan.value ? 'planned' : 'posted'
  form.value = {
    description:'', amount:'', date:today(), dueOn:today(),
    accountId:accountFilter.value || (banks.value.length===1?banks.value[0].id:0),
    categoryId:firstCategory(),
    counterId:soleCounterpart(),
    customFields:{},
  }
  formError.value = ''
  formOpen.value = true
}
watch(counterpartOptions, options => {
  if (!options.some(option => Number(option.value)===Number(form.value.counterId))) {
    form.value.counterId = soleCounterpart()
  }
}, { immediate:true })
watch(formCategoryOptions, options => {
  if (!options.some(option => option.value === form.value.categoryId)) {
    form.value.categoryId = firstCategory()
  }
})
// A deliberate direction change starts a new classification choice; a refresh
// of the existing direction never substitutes another account.
watch(kind, () => {
  form.value.categoryId = firstCategory()
  form.value.counterId = soleCounterpart()
}, { flush: 'sync' })
async function save() {
  if (!w.writable.value || formSaving.value) return
  formError.value = ''
  const spaceId = Number(w.activeId.value)
  let amountMinor
  try {
    amountMinor = w.parseMoney(form.value.amount, ...(timing.value === 'posted'
      ? [w.accountById(form.value.accountId), w.accountById(counterpartId.value)] : []))
  } catch (cause) { formError.value = cause.message; return }
  if (!form.value.description.trim() || !amountMinor || amountMinor <= 0) {
    formError.value = t('librefinance', 'Enter a description and an amount greater than zero.')
    return
  }
  if (timing.value === 'posted' && (!form.value.accountId || !counterpartId.value)) {
    formError.value = t('librefinance', 'Select where the money was received or paid and the category.')
    return
  }
  if (timing.value === 'planned' && !canPlan.value) {
    formError.value = t('librefinance', 'Scheduling is not available in this workspace.')
    return
  }
  formSaving.value = true
  try {
    if (timing.value === 'planned') {
      await financeApi('librefinance', spaceId, '/obligations', 'POST', {
        kind:kind.value==='in'?'receivable':'payable',
        description:form.value.description.trim(),
        amountMinor, issuedOn:today(), dueOn:form.value.dueOn,
      })
    } else {
      await financeApi('librefinance', spaceId, '/journals', 'POST', {
        debitId:Number(kind.value==='in'?form.value.accountId:counterpartId.value),
        creditId:Number(kind.value==='in'?counterpartId.value:form.value.accountId),
        ...(Number(form.value.categoryId) ? {categoryId:Number(form.value.categoryId)} : {}),
        amountMinor, memo:form.value.description.trim(), date:form.value.date,
        externalKey:'activity:'+crypto.randomUUID(),
        customFields:form.value.customFields,
      })
    }
    if (spaceId !== Number(w.activeId.value)) return
    formOpen.value = false
    success.value = t('librefinance', 'Movement recorded.')
    await w.refreshCurrent({ preserveView:true })
    load()
  } catch (cause) {
    if (spaceId === Number(w.activeId.value)) formError.value = financeError(cause)
  } finally { formSaving.value = false }
}
// A transfer is a single balanced journal between the user's own liquid
// accounts. It is never revenue or expense and does not instruct the bank.
const transferOpen = ref(false)
const transferSaving = ref(false)
const transferError = ref('')
const transferForm = ref({ fromId:0, toId:0, amount:'', date:today(), note:'' })
const transferKey = ref('')
function startTransfer() {
  if (!w.writable.value || banks.value.length < 2) return
  const fromId = Number(accountFilter.value) || Number(banks.value[0].id)
  const other = banks.value.find(account => Number(account.id) !== fromId)
  transferForm.value = { fromId, toId:Number(other?.id || 0), amount:'',
    date:today(), note:t('librefinance', 'Transfer between my accounts') }
  transferError.value = ''
  transferKey.value = 'transfer:' + crypto.randomUUID()
  transferOpen.value = true
}
async function saveTransfer() {
  if (transferSaving.value || !w.writable.value) return
  transferError.value = ''
  const current = Number(w.activeId.value)
  const {fromId,toId,note,date} = transferForm.value
  let amountMinor
  try { amountMinor = w.parseMoney(transferForm.value.amount, w.accountById(fromId), w.accountById(toId)) }
  catch (cause) { transferError.value = cause.message; return }
  if (!amountMinor || amountMinor <= 0
    || Number(fromId) === Number(toId)
    || !banks.value.some(a => Number(a.id) === Number(fromId))
    || !banks.value.some(a => Number(a.id) === Number(toId))) {
    transferError.value = t('librefinance', 'Choose two different accounts and enter the amount.')
    return
  }
  transferSaving.value = true
  try {
    await financeApi('librefinance',current,'/journals','POST',{
      debitId:Number(toId),creditId:Number(fromId),
      amountMinor,date,memo:note.trim()||t('librefinance', 'Transfer between my accounts'),
      externalKey:transferKey.value,
    })
    if (current !== Number(w.activeId.value)) return
    transferOpen.value = false
    success.value = t('librefinance', 'Transfer recorded between your accounts. No operation was sent to the bank.')
    await w.refreshCurrent({preserveView:true})
    load()
  } catch (cause) {
    if (current === Number(w.activeId.value)) transferError.value=financeError(cause)
  } finally { transferSaving.value=false }
}
function clearFilters() {
  setAccount(0)
  directionFilter.value = 'all'
  statusFilter.value = 'all'
  search.value = ''
  if (hasPeriod.value || period.value.op !== 'between') period.value = { from: '', through: '', op: 'between' }
  categoryFilter.value = 0
  contactFilter.value = 0
  if (amountRange.value.min || amountRange.value.max || amountRange.value.op !== 'between') {
    amountRange.value = { min: 0, max: 0, op: 'between' }
  }
  if (negatable.some(name => negated.value[name])) negated.value = negatedFromList('', negatable)
  fieldList.clear()
}
// Filter bar: one search field that opens these filters, applied filters shown as chips.
const categoryOptions = computed(() => categoryFilterOptions(w.categoryRecords?.value))
const contactOptions = computed(() => contactFilterOptions(w.contacts?.value, contactFilter.value, w.otherContacts?.value,
  w.contactsSince?.value))
// The workspace loads its first page of contacts; the filter needs all of them.
function openFilter(id) { if (id === 'contact') w.loadOtherContacts?.() }
watch(contactFilter, id => {
  if (Number(id) && !contactOptions.value.some(option => option.value === Number(id))) w.loadOtherContacts?.()
}, { immediate: true })
const parseAmount = amountParser(text => w.parseMoney(text))
const filterDescriptors = computed(() => [
  { id: 'direction', label: t('librefinance', 'Type'), icon: mdiSwapVertical, type: 'choice',
    options: filterOptions, value: directionFilter.value, defaultValue: 'all' },
  { id: 'status', label: t('librefinance', 'Status'), icon: mdiCheckCircleOutline, type: 'choice',
    options: stateOptions, value: statusFilter.value, defaultValue: 'all' },
  ...(banks.value.length ? [{ id: 'bank', label: t('librefinance', 'Account'), icon: mdiBankOutline, type: 'choice',
    options: [{ value: 0, label: t('librefinance', 'All accounts') },
      ...banks.value.map(bank => ({ value: Number(bank.id), label: bank.name, account: bank }))],
    value: Number(accountFilter.value) || 0, defaultValue: 0 }] : []),
  { id: 'period', label: t('librefinance', 'Period'), icon: mdiCalendarRange, type: 'period',
    value: { ...period.value }, defaultValue: { from: '', through: '' } },
  { id: 'category', label: t('librefinance', 'Category'), icon: mdiShapeOutline, type: 'choice',
    searchable: true, searchLabel: t('librefinance', 'Search categories'),
    options: categoryOptions.value, value: Number(categoryFilter.value) || 0, defaultValue: 0,
    negatable: true, negated: negated.value.category },
  { id: 'contact', label: t('librefinance', 'Contact'), icon: mdiAccountOutline, type: 'choice',
    searchable: true, searchLabel: t('librefinance', 'Search contacts'),
    contacts: true, options: contactOptions.value, value: Number(contactFilter.value) || 0, defaultValue: 0,
    negatable: true, negated: negated.value.contact },
  { id: 'amount', label: t('librefinance', 'Amount'), icon: mdiCashMultiple, type: 'amount',
    value: { ...amountRange.value }, defaultValue: { min: 0, max: 0 },
    parse: parseAmount, format: minor => w.amountInput(minor) },
  ...fieldList.descriptors.value,
])
function updateFilter(id, value) {
  if (fieldList.update(id, value)) return
  if (id === 'direction') directionFilter.value = value
  else if (id === 'status') statusFilter.value = value
  else if (id === 'bank') setAccount(value)
  else if (id === 'period') {
    const next = { from: value.from || '', through: value.through || '', op: value.op || 'between' }
    if (JSON.stringify(next) !== JSON.stringify(period.value)) period.value = next
  } else if (id === 'category') categoryFilter.value = Number(value) || 0
  else if (id === 'contact') contactFilter.value = Number(value) || 0
  else if (id === 'amount') amountRange.value = { min: value.min || 0, max: value.max || 0, op: value.op || 'between' }
}
function negateFilter(id, value) {
  negated.value = { ...negated.value, [id]: value }
}
watch([w.activeId,w.modulesLoadedFor], () => {
  importOpen.value=false
  importFile.value=null
  importError.value=''
  resetImportPreview()
  reconcileRow.value=null
  formOpen.value = false
  transferOpen.value = false
  closeRecurrence()
  payment.value = null
  everHadRows.value = false
})
// Only a workspace switch resets applied filters; module refreshes and
// navigating away and back keep them.
watch(w.activeId, () => clearFilters())
// A remembered account from another workspace must never scope this list.
// Preserve the ID while accounts are still loading; once loading completed,
// clear it when absent, including when no active bank remains.
watch([banks, w.modulesLoadedFor, w.activeId], ([list]) => {
  if (!accountFilter.value) return
  const accountsLoaded = w.modulesLoadedFor.value === Number(w.activeId.value)
  if (!accountsLoaded) return
  if (!list.some(a => Number(a.id) === Number(accountFilter.value))) setAccount(0)
}, { immediate: true })
watch(() => [Number(w.activeId.value), w.space.value?.saasManaged],
  loadAllowedBankFormats, { immediate: true })
watch([w.activeId,w.modulesLoadedFor,accountFilter,directionFilter,statusFilter,search,period,
  categoryFilter,contactFilter,amountRange,exclude,order,fieldList.filters], load,
  {immediate:true})
onBeforeUnmount(() => {
  closeRecurrence()
  requestVersion++
  request.stop()
  ++bankFormatSequence
})
const overdue = row => row.state === 'planned' && row.date < today()
const stateLabel = row => ({
  planned:overdue(row)?t('librefinance', 'Overdue'):t('librefinance', 'Planned movement'),posted:row.reversal?t('librefinance', 'Reversal'):t('librefinance', 'Posted movement'),
  pending:t('librefinance', 'Pending review'),
})[row.state] || row.state
const directionLabel = row => row.kind==='transfer'?t('librefinance', 'Transfer'):
  row.kind==='in'?t('librefinance', 'Inflow'):t('librefinance', 'Outflow')
const currency = row => w.money(row.amountMinor, row)
const stateClass = row => overdue(row) ? 'lf-state-error' : ({ pending: 'lf-state-warning', posted: 'lf-state-good' })[row.state] || ''
</script>

<template>
  <div class="lf-view lf-activity-view">
    <LfPageHeader :title="t('librefinance', 'Financial movements')" :eyebrow="t('librefinance', 'FINANCE')"
      :description="t('librefinance', 'All expected and completed inflows and outflows in one list. Bank entries requiring review are identified.')">
      <template #actions>
        <NcActions v-if="w.writable.value && canReviewBank && banks.length && allowedBankFormats.length && !bankFormatsLoading"
          id="lf-import-menu" :menu-name="t('librefinance', 'Import statement')"
          :aria-label="t('librefinance', 'Import bank statement')"
          variant="secondary" force-menu>
          <template #icon><NcIconSvgWrapper :path="mdiFileUploadOutline" :size="20" /></template>
          <NcActionButton v-if="allowedBankFormats.includes('csv')" close-after-click @click="openImport('csv')">
            <template #icon><NcIconSvgWrapper :path="mdiFileDelimitedOutline" :size="20" /></template>
            {{ t('librefinance', 'CSV file') }}
          </NcActionButton>
          <NcActionButton v-if="allowedBankFormats.includes('ofx')" close-after-click @click="openImport('ofx')">
            <template #icon><NcIconSvgWrapper :path="mdiFileCodeOutline" :size="20" /></template>
            {{ t('librefinance', 'OFX file') }}
          </NcActionButton>
        </NcActions>
        <NcButton v-if="w.writable.value && banks.length>1" variant="secondary" @click="startTransfer">
          {{ t('librefinance', 'Transfer between accounts') }}
        </NcButton>
        <NcButton v-if="w.writable.value && canPlan && banks.length" variant="secondary" @click="severalOpen = true">
          {{ t('librefinance', 'Mark several as paid') }}
        </NcButton>
        <NcButton v-if="w.writable.value && canReviewBank" variant="secondary" data-test="pay-in-batch" @click="payInBatch">
          {{ t('librefinance', 'Pay in batch') }}
        </NcButton>
        <NcButton v-if="w.writable.value" variant="primary" @click="start">
          <template #icon><NcIconSvgWrapper :path="mdiPlus" :size="20" /></template>
          {{ t('librefinance', 'Record') }}
        </NcButton>
      </template>
    </LfPageHeader>
    <NcNoteCard v-if="error" type="error" role="alert">{{error}}</NcNoteCard>
    <NcButton v-if="error" variant="secondary" :disabled="loading" @click="moreFailed && nextCursor ? more() : load()">
      {{ t('librefinance', 'Try again') }}
    </NcButton>
    <NcNoteCard v-if="paymentError" type="error" role="alert">{{paymentError}}</NcNoteCard>
    <NcNoteCard v-if="success" type="success" role="status">{{success}}</NcNoteCard>

    <div v-if="!banks.length" class="lf-activity-first-account">
      <NcButton variant="secondary" @click="navigate('bankAccounts')">
        <template #icon><NcIconSvgWrapper :path="mdiPlus" :size="18" /></template>
        {{ t('librefinance', 'Add bank or cash account') }}
      </NcButton>
    </div>

    <LfFilterBar v-if="filterBarShown" id="lf-activity" :search="search"
      :search-label="t('librefinance', 'Search movements')"
      :placeholder="t('librefinance', 'Search by description')"
      :filters="filterDescriptors" :searching="refreshing"
      @typing="interruptSearch" @update:search="applySearch"
      @open-filter="openFilter"
      @update="updateFilter" @negate="negateFilter" @clear="clearFilters" />
    <p v-if="showFilters && selectedBank && !error" class="lf-muted lf-activity-balance">
      {{ t('librefinance', 'Recorded balance in {account}:', { account: selectedBank.name }, { escape: false, sanitize: false }) }}
      <strong>{{w.money(selectedBank.balance_minor, selectedBank)}}</strong>
    </p>

    <div v-if="loading && !rows.length" role="status" class="lf-loading">
      <NcLoadingIcon :size="32" /> {{ t('librefinance', 'Loading movements…') }}
    </div>
    <NcEmptyContent v-else-if="!error && !rows.length"
      :name="showFilters ? t('librefinance', 'No movements match these filters') : t('librefinance', 'No movements recorded')"
      :description="showFilters
        ? t('librefinance', 'Change the filters to view other movements.')
        : t('librefinance', 'Record your first actual or planned movement.')"/>
    <LfDataTable v-else-if="rows.length" id="lf-activity-table" class="lf-activity-table"
      :refreshing="refreshing"
      :columns="listColumns" :rows="rows" :row-key="row => row.source + ':' + row.sourceId"
      :layout="table.layout.value" :sort-key="table.sortKey.value" :sort-direction="table.sortDirection.value"
      :actions-attrs="row => ({ 'data-actions-for': row.source + ':' + row.sourceId })"
      @update:layout="value => { table.layout.value = value }" @sort="table.sort">
      <template v-for="column in fieldList.columns.value" :key="column.key" #[cellSlot(column)]="{ row }">
        <LfCustomFieldCell :field="column.field" :value="fieldList.value(column.field, row)" /></template>
      <template #cell-date="{ row }">
        <time :datetime="row.date">{{ formatLedgerDate(row.date) }}</time>
        <!-- The time only where the bank told the moment (a Pix, a paid charge, a sent payment). -->
        <small v-if="row.occurredAt" class="lf-cell-time">
          <time :datetime="new Date(row.occurredAt * 1000).toISOString()">{{ zonedDateTimeParts(row.occurredAt).time }}</time>
        </small>
      </template>
      <template #cell-description="{ row }">
        <a href="#" class="lf-activity-description" data-testid="movement-description"
          :title="row.description" @click.prevent="openDetails(row)"><strong class="lf-clamp">{{row.description}}</strong></a>
        <span v-if="row.counterparty" class="lf-activity-sub" data-testid="movement-counterparty">{{ row.counterparty }}</span>
        <span v-if="row.source==='statement'" class="lf-muted lf-activity-sub">
          {{ t('librefinance', 'Statement not yet reviewed; does not change the balance.') }}
        </span>
        <span v-if="row.kind==='transfer'" class="lf-muted lf-activity-sub" data-testid="movement-transfer">
          <template v-if="row.fromAccountId && row.toAccountId">{{ t('librefinance', 'From {from} to {to}', { from: w.accountNameById(row.fromAccountId), to: w.accountNameById(row.toAccountId) }, { escape: false, sanitize: false }) }}</template>
          <template v-else>{{ t('librefinance', 'Between own accounts · neither income nor expense') }}</template>
        </span>
      </template>
      <template #cell-type="{ row }">{{directionLabel(row)}}</template>
      <template #cell-category="{ row }"><LfCategory :category-id="row.categoryId" /></template>
      <template #cell-account="{ row }"><LfAccountName v-if="row.accountId" :id="row.accountId" /><template v-else>—</template></template>
      <template #cell-status="{ row }"><span :class="['lf-state', stateClass(row)]">{{stateLabel(row)}}</span></template>
      <template #cell-amount="{ row }"><strong
        :class="row.kind==='in'?'lf-amount-in':row.kind==='out'?'lf-amount-out':''">
        {{currency(row)}}
      </strong><span class="lf-narrow-only"><span :class="['lf-state', stateClass(row)]">{{stateLabel(row)}}</span></span></template>
      <template #actions="{ row }">
          <NcActions force-menu :aria-label="t('librefinance', 'Actions for {movement}', { movement: row.description }, { escape: false, sanitize: false })"
            data-testid="movement-actions">
            <NcActionButton close-after-click data-testid="movement-details-open" @click="openDetails(row)">
              <template #icon><NcIconSvgWrapper :path="mdiInformationOutline" :size="20" /></template>
              {{ t('librefinance', 'View details') }}
            </NcActionButton>
            <NcActionButton v-if="row.state==='planned' && w.writable.value" close-after-click @click="pay(row)">
              <template #icon><NcIconSvgWrapper :path="mdiCashCheck" :size="20" /></template>
              {{row.kind==='in'?t('librefinance', 'Receive'):t('librefinance', 'Pay')}}
            </NcActionButton>
            <NcActionButton v-if="row.state==='pending' && canReviewBank && w.writable.value" close-after-click
              @click="reviewStatement(row)">
              <template #icon><NcIconSvgWrapper :path="mdiCheckDecagramOutline" :size="20" /></template>
              {{ t('librefinance', 'Review') }}
            </NcActionButton>
            <NcActionButton v-if="canLinkInvoice(row)" close-after-click data-testid="movement-link-open" @click="linkInvoice(row)">
              <template #icon><NcIconSvgWrapper :path="mdiLinkVariant" :size="20" /></template>
              {{ t('librefinance', 'Link to an invoice') }}
            </NcActionButton>
            <NcActionButton v-if="row.invoiceId && canInvoice" close-after-click @click="viewInvoice(row)">
              <template #icon><NcIconSvgWrapper :path="mdiFileDocumentOutline" :size="20" /></template>
              {{ t('librefinance', 'Open invoice') }}
            </NcActionButton>
            <NcActionButton v-if="canOpenEvidence(row)" close-after-click data-testid="evidence-open"
              @click="openEvidence(row)">
              <template #icon><NcIconSvgWrapper :path="mdiPaperclip" :size="20" /></template>
              {{ t('librefinance', 'Evidence files') }}
            </NcActionButton>
            <NcActionButton v-if="canPreviewRecurrence(row)" close-after-click
              @click="openRecurrence(row, $event)">
              <template #icon><NcIconSvgWrapper :path="mdiRepeat" :size="20" /></template>
              {{ t('librefinance', 'Preview recurrence') }}
            </NcActionButton>
            <NcActionButton v-else-if="canManageRecurrence(row)" close-after-click
              data-testid="recurrence-manage" @click="openRecurrence(row, $event)">
              <template #icon><NcIconSvgWrapper :path="mdiRepeat" :size="20" /></template>
              {{ t('librefinance', 'Manage recurrence') }}
            </NcActionButton>
          </NcActions>
      </template>
    </LfDataTable>
    <div v-if="loading && !refreshing && rows.length" role="status" class="lf-loading lf-pagination-loading">
      <NcLoadingIcon :size="20" /> {{ t('librefinance', 'Loading movements…') }}
    </div>
    <div v-if="nextCursor" class="lf-table-footer">
      <NcButton variant="tertiary" :disabled="loading" @click="more">{{ t('librefinance', 'Load more movements') }}</NcButton>
    </div>
    <NcButton v-if="rows.length" variant="tertiary" size="small" @click="load">
      <template #icon><NcIconSvgWrapper :path="mdiRefresh" :size="18" /></template>
      {{ t('librefinance', 'Refresh') }}
    </NcButton>

    <section v-if="liveRecurrenceTemplates.length" class="lf-recurrence-live" data-testid="recurrence-live-list"
      :aria-label="t('librefinance', 'Active recurrences')">
      <h3>{{ t('librefinance', 'Active recurrences') }}</h3>
      <ul>
        <li v-for="item in liveRecurrenceTemplates" :key="item.id">
          <span>{{ item.description }} · {{ w.money(item.amountMinor, item) }}
            · {{ item.paused ? t('librefinance', 'Paused') : t('librefinance', 'Active') }}</span>
          <NcButton variant="tertiary" size="small" data-testid="recurrence-live-manage"
            @click="manageRecurrenceTemplate(item, $event)">{{ t('librefinance', 'Manage recurrence') }}</NcButton>
        </li>
      </ul>
      <NcButton v-if="liveRecurrenceCursor" variant="tertiary" size="small" data-testid="recurrence-live-more"
        @click="moreRecurrenceSources">{{ t('librefinance', 'Load more recurrences') }}</NcButton>
    </section>

    <NcDialog :open="importOpen" size="normal"
      content-classes="lf-finance-dialog-content" :name="t('librefinance', 'Import {format} statement', { format: importFormat.toUpperCase() }, { escape: false, sanitize: false })"
      @update:open="!$event && closeImport()">
      <form class="lf-dialog-form" @submit.prevent="reviewStatementImport">
        <p v-if="!importPreview">{{ t('librefinance', 'Import the {format} bank statement. Movements will appear here as Pending review, without duplicating payments.', { format: importFormat.toUpperCase() }, { escape: false, sanitize: false }) }}</p>
        <NcNoteCard v-if="importError" type="error" role="alert">{{importError}}</NcNoteCard>
        <LfSelect v-if="banks.length>1" id="lf-import-bank"
          v-model="importAccount" :label="t('librefinance', 'Statement account')"
          :options="bankOptions" :disabled="importing" />
        <p v-else-if="banks.length===1" class="lf-muted">
          {{ t('librefinance', 'Account: {account}', { account: banks[0].name }, { escape: false, sanitize: false }) }}
        </p>
        <NcFilePicker :key="importFormat" :disabled="importing"
          :label="t('librefinance', 'Select {format} file', { format: importFormat.toUpperCase() }, { escape: false, sanitize: false })" variant="secondary"
          :accept="importFormat==='csv'?['.csv','text/csv']:['.ofx','application/x-ofx']"
          @pick="chooseImportFile" />
        <p class="lf-muted" role="status">{{importFile?.name||t('librefinance', 'No file selected')}}</p>
        <template v-if="!importPreview">
          <template v-if="importFormat==='csv'">
            <p class="lf-muted">{{ t('librefinance', 'CSV: columns {columns}, with a decimal point and negative amounts for outflows.', { columns: 'id,date,amount,description' }, { escape: false, sanitize: false }) }}</p>
            <NcButton variant="tertiary" :href="csvExample" download="exemplo-extrato.csv">
              {{ t('librefinance', 'Download CSV example') }}
            </NcButton>
          </template>
          <p v-else class="lf-muted">{{ t('librefinance', 'OFX: bank statement with FITID identifiers, date and amount. OFX 1.x and 2.x are accepted, one statement per file.') }}</p>
          <p class="lf-muted">{{ t('librefinance', 'The file is read only for import; it is not stored in Files. Limit: 256 KiB and 500 movements.') }}</p>
        </template>
        <StatementImportPreview v-if="importPreview" :preview="importPreview" />
        <div class="lf-form-actions">
          <NcButton variant="tertiary" type="button" :disabled="importing"
            @click="closeImport">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton :variant="canConfirmImport ? 'secondary' : 'primary'" type="submit"
            :disabled="importing || previewing || !importAllowed || !importFile">
            {{ previewing ? t('librefinance', 'Reviewing statement…') : t('librefinance', 'Preview statement') }}
          </NcButton>
          <NcButton v-if="importPreview?.ready" variant="primary" type="button"
            :disabled="!canConfirmImport" @click="importStatement">
            {{ t('librefinance', 'Confirm import') }}
          </NcButton>
        </div>
      </form>
    </NcDialog>

    <StatementReviewDialog :row="reconcileRow" @close="reconcileRow = null" @reviewed="onReviewed" />

    <MovementDetailsDialog :row="detailsRow" :type-label="detailsRow ? directionLabel(detailsRow) : ''"
      :state-label="detailsRow ? stateLabel(detailsRow) : ''" :state-class="detailsRow ? stateClass(detailsRow) : ''" @close="detailsRow = null" @changed="load"
      :linkable="Boolean(detailsRow) && canLinkInvoice(detailsRow)" :can-open-invoice="canInvoice"
      @link="linkInvoice" @open-invoice="row => { detailsRow = null; viewInvoice(row) }" />
    <LinkInvoiceDialog :row="linkRow" @close="onLinkClosed" @linked="onInvoiceLinked" />

    <NcDialog :open="Boolean(evidenceRow)" size="large" content-classes="lf-finance-dialog-content"
      :name="t('librefinance', 'Evidence files')" :close-on-click-outside="!evidenceBusy"
      @update:open="!$event && !evidenceBusy && (evidenceRow = null)">
      <EvidenceLinkPanel v-if="evidenceRow" :key="w.activeId.value + ':' + evidenceSubjectId"
        @update:busy="evidenceBusy = $event"
        :space-id="Number(w.activeId.value)" subject-type="movement"
        :subject-id="evidenceSubjectId" :subject-label="evidenceRow.description"
        :can-link="w.writable.value" :can-revoke="canRevokeEvidence"
        :upload-kind="evidenceRow.source === 'journal' ? 'receipt' : ''" />
    </NcDialog>

    <NcDialog :open="Boolean(recurrenceRow)" size="normal" content-classes="lf-finance-dialog-content"
      :name="t('librefinance', 'Recurrence preview')" :set-return-focus="false"
      @update:open="!$event && closeRecurrence(true)">
      <form v-if="recurrenceRow" class="lf-dialog-form" @submit.prevent="loadRecurrence">
        <NcNoteCard v-if="recurrencePreviewable" type="info">
          {{ t('librefinance', 'This is only a preview. No obligations or payments are created.') }}
        </NcNoteCard>
        <NcNoteCard v-else type="info">
          {{ t('librefinance', 'This obligation is no longer eligible for a new preview. You can still pause, resume or stop its generation.') }}
        </NcNoteCard>
        <p>{{ recurrenceRow.description }}</p>
        <p><strong>{{ t('librefinance', 'Template amount') }}:</strong>
          {{ w.money(recurrenceResult?.amountMinor ?? recurrenceRow.totalMinor, recurrenceResult ?? recurrenceRow) }}</p>
        <template v-if="recurrencePreviewable">
          <LfSelect id="lf-recurrence-frequency" v-model="recurrenceFrequency"
            :label="t('librefinance', 'Repeats')" :options="recurrenceFrequencyOptions" />
          <NcTextField id="lf-recurrence-interval" v-model="recurrenceStepMonths" type="number" min="1"
            :label="t('librefinance', 'Every how many (days, weeks, months or years)')" />
          <LfSelect id="lf-recurrence-end" v-model="recurrenceLimitBy"
            :label="t('librefinance', 'Ends')" :options="recurrenceEndOptions" />
          <NcTextField v-if="recurrenceLimitBy === 'count'" id="lf-recurrence-count" v-model="recurrenceCount"
            type="number" min="1" max="999" :label="t('librefinance', 'Occurrences')" />
          <LfDateField v-if="recurrenceLimitBy === 'until'" id="lf-recurrence-until" v-model="recurrenceUntil"
            :label="t('librefinance', 'Last possible date')" />
          <LfSelect v-if="recurrenceFrequency === 'monthly' || recurrenceFrequency === 'yearly'"
            id="lf-recurrence-policy" v-model="recurrencePolicy"
            :label="t('librefinance', 'End of month')" :options="recurrencePolicyOptions" />
          <NcTextField id="lf-recurrence-lead" v-model="recurrenceLead" type="number" min="0" max="365"
            :label="t('librefinance', 'Create how many days before the issue date')" />
        </template>
        <NcNoteCard v-if="recurrenceError" type="error" role="alert">{{ recurrenceError }}</NcNoteCard>
        <p v-if="recurrenceLoading" role="status">{{ t('librefinance', 'Loading preview…') }}</p>
        <p v-if="recurrenceResult?.rule" data-testid="recurrence-rule">{{ describeRule(recurrenceResult.rule) }}</p>
        <NcNoteCard v-if="recurrenceResult && recurrenceResult.complete === false" type="info">
          {{ t('librefinance', 'The rule continues after the dates below; the next ones are scheduled automatically as time goes by.') }}
        </NcNoteCard>
        <div v-if="recurrenceResult" class="lf-table-scroll">
          <table class="lf-data-table">
            <thead><tr>
              <th scope="col">{{ t('librefinance', 'Issue date') }}</th>
              <th scope="col">{{ t('librefinance', 'Due date') }}</th>
            </tr></thead>
            <tbody>
              <tr v-for="occurrence in recurrenceResult.occurrences" :key="occurrence.dueOn">
                <td><time :datetime="occurrence.issuedOn">{{ formatLedgerDate(occurrence.issuedOn) }}</time></td>
                <td><time :datetime="occurrence.dueOn">{{ formatLedgerDate(occurrence.dueOn) }}</time></td>
              </tr>
            </tbody>
          </table>
        </div>
        <NcNoteCard v-if="recurrenceActionFailure" type="error" role="alert">{{ recurrenceActionFailure }}</NcNoteCard>
        <NcNoteCard v-if="recurrenceNotice" type="success" role="status">{{ recurrenceNotice }}</NcNoteCard>
        <section v-if="recurrenceTemplate" id="lf-recurrence-generation" class="lf-recurrence-generation"
          :aria-label="t('librefinance', 'Generation')">
          <h3>{{ t('librefinance', 'Generation') }}</h3>
          <p>
            <strong>{{ recurrenceTemplate.status === 'stopped'
              ? t('librefinance', 'Stopped')
              : recurrenceTemplate.paused ? t('librefinance', 'Paused') : t('librefinance', 'Active') }}</strong>
            · {{ t('librefinance', 'Version {version}', { version: recurrenceTemplate.version }) }}
            <template v-if="recurrenceTemplate.rule">· {{ describeRule(recurrenceTemplate.rule) }}</template>
            · {{ t('librefinance', 'Created: {created}, pending: {pending}, blocked: {blocked}', {
              created: recurrenceTemplate.counts.created, pending: recurrenceTemplate.counts.pending,
              blocked: recurrenceTemplate.counts.blocked }) }}
          </p>
          <div v-if="recurrenceOccurrenceRows.length" class="lf-table-scroll">
            <table class="lf-data-table">
              <thead><tr>
                <th scope="col">{{ t('librefinance', 'Issue date') }}</th>
                <th scope="col">{{ t('librefinance', 'Due date') }}</th>
                <th scope="col">{{ t('librefinance', 'Status') }}</th>
              </tr></thead>
              <tbody>
                <tr v-for="item in recurrenceOccurrenceRows" :key="item.id">
                  <td><time :datetime="item.issuedOn">{{ formatLedgerDate(item.issuedOn) }}</time></td>
                  <td><time :datetime="item.dueOn">{{ formatLedgerDate(item.dueOn) }}</time></td>
                  <td>{{ recurrenceStatusLabels[item.status] ?? item.status }}
                    <span v-if="item.status === 'blocked' && item.blockedReason" class="lf-muted"
                      data-testid="recurrence-blocked-reason">— {{ recurrenceReasonLabel(item.blockedReason) }}</span></td>
                </tr>
              </tbody>
            </table>
          </div>
          <div v-if="recurrenceLive" class="lf-form-actions">
            <NcButton v-if="!recurrenceTemplate.paused" variant="secondary" type="button" :disabled="recurrenceBusy"
              @click="changeRecurrenceState('pause')">{{ t('librefinance', 'Pause generation') }}</NcButton>
            <NcButton v-else variant="secondary" type="button" :disabled="recurrenceBusy"
              @click="changeRecurrenceState('resume')">{{ t('librefinance', 'Resume generation') }}</NcButton>
            <NcButton variant="error" type="button" :disabled="recurrenceBusy"
              @click="changeRecurrenceState('stop')">{{ t('librefinance', 'Stop generation') }}</NcButton>
          </div>
        </section>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" type="button" @click="closeRecurrence(true)">{{ t('librefinance', 'Close') }}</NcButton>
          <NcButton v-if="recurrencePreviewable && recurrenceResult" variant="secondary" type="button"
            :disabled="recurrenceLoading || recurrenceBusy" @click="enableRecurrence">
            {{ recurrenceLive ? t('librefinance', 'Apply as new version') : t('librefinance', 'Approve and enable generation') }}
          </NcButton>
          <NcButton v-if="recurrencePreviewable" variant="primary" type="submit" :disabled="recurrenceLoading">
            {{ t('librefinance', 'Preview recurrence') }}
          </NcButton>
        </div>
      </form>
    </NcDialog>

    <NcDialog :open="formOpen" size="normal" content-classes="lf-finance-dialog-content"
      :name="t('librefinance', 'Record movement')" @update:open="!$event && (formOpen=false)">
      <form class="lf-dialog-form lf-activity-entry" @submit.prevent="save">
        <NcNoteCard v-if="formError" type="error" role="alert">{{formError}}</NcNoteCard>
        <fieldset class="lf-entry-direction">
          <legend>{{ t('librefinance', 'Will money come in or go out?') }}</legend>
          <div class="lf-entry-direction-options">
            <button type="button" :class="{selected:kind==='in'}" :aria-pressed="kind==='in'"
              @click="kind='in'">
              <span><strong>{{ t('librefinance', 'Inflow') }}</strong>
                <small>{{ t('librefinance', 'Money I receive') }}</small></span>
            </button>
            <button type="button" :class="{selected:kind==='out'}" :aria-pressed="kind==='out'"
              @click="kind='out'">
              <span><strong>{{ t('librefinance', 'Outflow') }}</strong>
                <small>{{ t('librefinance', 'Money I pay') }}</small></span>
            </button>
          </div>
        </fieldset>
        <fieldset class="lf-entry-direction">
          <legend>{{ t('librefinance', 'When?') }}</legend>
          <div class="lf-entry-direction-options">
            <button type="button" :class="{selected:timing==='posted'}"
              :aria-pressed="timing==='posted'" @click="timing='posted'">
              <span><strong>{{ t('librefinance', 'Already happened') }}</strong>
                <small>{{ t('librefinance', 'I recorded the money') }}</small></span>
            </button>
            <button v-if="canPlan" type="button" :class="{selected:timing==='planned'}"
              :aria-pressed="timing==='planned'" @click="timing='planned'">
              <span><strong>{{ t('librefinance', 'Will happen') }}</strong>
                <small>{{ t('librefinance', 'I will pay or receive') }}</small></span>
            </button>
          </div>
        </fieldset>
        <NcTextField v-model="form.description" :label="t('librefinance', 'Description')" maxlength="255"
          required :placeholder="t('librefinance', 'E.g. electricity bill or customer payment')"/>
        <NcTextField v-model="form.amount" :label="t('librefinance', 'Amount')" inputmode="decimal"
          :placeholder="amountPlaceholder" required />
        <LfDateField v-if="timing==='planned'" id="lf-activity-due"
          v-model="form.dueOn" :label="t('librefinance', 'When is it due?')" />
        <template v-else>
          <LfDateField id="lf-activity-date" v-model="form.date" :label="t('librefinance', 'When did it happen?')" />
          <LfSelect v-if="bankOptions.length" id="lf-activity-payment-account"
            v-model="form.accountId" :options="bankOptions" :label="t('librefinance', 'Which account?')" />
          <NcNoteCard v-else type="info">
            {{ t('librefinance', 'First register the bank or cash account where the money was received or paid.') }}
            <NcButton variant="tertiary" @click="formOpen=false;navigate('bankAccounts')">
              {{ t('librefinance', 'Add account') }}
            </NcButton>
          </NcNoteCard>
          <LfSelect v-if="formCategoryOptions.length" id="lf-activity-category"
            v-model="form.categoryId" :options="formCategoryOptions" :label="t('librefinance', 'Category')" />
          <LfSelect v-if="asksCounterpart" id="lf-activity-counterpart"
            v-model="form.counterId" :options="counterpartOptions"
            :label="kind==='in' ? t('librefinance', 'Income account') : t('librefinance', 'Expense account')" />
          <NcNoteCard v-if="!counterpartOptions.length" type="warning">
            {{ kind === 'in' ? t('librefinance', 'No income category is configured yet. Configure one in Manage to record this movement.') : t('librefinance', 'No expense category is configured yet. Configure one in Manage to record this movement.') }}
          </NcNoteCard>
          <CustomFieldsPanel :key="w.activeId.value+':'+formOpen" v-model="form.customFields"
            entity-kind="journal" :direction="kind" />
        </template>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" :disabled="formSaving" @click="formOpen=false">
            {{ t('librefinance', 'Cancel') }}
          </NcButton>
          <NcButton variant="primary" type="submit" :disabled="formSaving
            || (timing==='posted'&&(!form.accountId||!counterpartId))">
            {{formSaving?t('librefinance', 'Saving…'):t('librefinance', 'Save')}}
          </NcButton>
        </div>
      </form>
    </NcDialog>
    <NcDialog :open="transferOpen" size="normal"
      content-classes="lf-finance-dialog-content" :name="t('librefinance', 'Transfer between accounts')"
      @update:open="!$event && !transferSaving && (transferOpen=false)">
      <form class="lf-dialog-form" @submit.prevent="saveTransfer">
        <NcNoteCard v-if="transferError" type="error" role="alert">{{transferError}}</NcNoteCard>
        <p class="lf-muted">{{ t('librefinance', 'Record a transfer you made between your accounts. No money will be sent by the application.') }}</p>
        <LfSelect id="lf-transfer-from" v-model="transferForm.fromId"
          :label="t('librefinance', 'From account')" :options="bankOptions" :disabled="transferSaving" />
        <LfSelect id="lf-transfer-to" v-model="transferForm.toId"
          :label="t('librefinance', 'To account')" :options="bankOptions" :disabled="transferSaving" />
        <NcTextField v-model="transferForm.amount" :label="t('librefinance', 'Amount')" inputmode="decimal"
          :disabled="transferSaving" required/>
        <LfDateField id="lf-transfer-date" v-model="transferForm.date"
          :label="t('librefinance', 'When?')" />
        <NcTextField v-model="transferForm.note" :label="t('librefinance', 'Description')"
          :disabled="transferSaving" maxlength="255"/>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" :disabled="transferSaving"
            @click="transferOpen=false">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton variant="primary" type="submit"
            :disabled="transferSaving||!transferForm.fromId||!transferForm.toId
              ||transferForm.fromId===transferForm.toId">
            {{transferSaving?t('librefinance', 'Saving…'):t('librefinance', 'Record transfer')}}
          </NcButton>
        </div>
      </form>
    </NcDialog>
    <CashPaymentDialog :open="Boolean(payment)" :source="payment?.source||'obligation'"
      :record="payment?.record" :kind="payment?.kind||'payable'"
      @update:open="!$event && (payment=null)" @paid="onPaid" />
    <SeveralPaymentsDialog v-if="severalOpen" @close="severalOpen = false" @recorded="onSeveralRecorded" />
  </div>
</template>
