<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcFilePicker from '@nextcloud/vue/components/NcFilePicker'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import { mdiFileUploadOutline, mdiRefresh, mdiLinkVariant, mdiBankOutline, mdiCheckCircleOutline, mdiSwapVertical,
  mdiCalendarRange, mdiCashMultiple } from '@mdi/js'
import LfAccountName from '../components/LfAccountName.vue'
import LfRecordLogo from '../components/LfRecordLogo.vue'
import LfPageHeader from '../components/LfPageHeader.vue'
import LfSortableHeader from '../components/LfSortableHeader.vue'
import { useLoadedSort } from '../composables/useLoadedSort.js'
import LfSelect from '../components/LfSelect.vue'
import StatementImportPreview from '../components/StatementImportPreview.vue'
import { useStatementImportPreview } from '../composables/useStatementImportPreview.js'
import ReconciliationSuggestions from '../components/ReconciliationSuggestions.vue'
import BankRulesDialog from '../components/BankRulesDialog.vue'
import StatementRecordPanel from '../components/StatementRecordPanel.vue'
import BankMatchReleaseDialog from '../components/BankMatchReleaseDialog.vue'
import PixReceivedDialog from '../components/PixReceivedDialog.vue'
import LfDateField from '../components/LfDateField.vue'
import { bothSidesReviewed, bankSyncFailureMessage, setBankConnectionAutoSync, bankSyncStatus, changeBankConnection, createBankConnection, downloadDerivedOfx, financeApi, financeError, financeRead,
  listBankConnections, listLivePix, loadBankBalance, loadStatementBalance, loadStatementClosings, runBankSync } from '../services/api.js'
import { formatGeneralLedgerAmount } from '../generalLedger.js'
import { businessToday, formatInstant, formatLedgerDate } from '../date.js'
import { formatLedgerMoney, parseContextMoney } from '../money.js'
import { useUrlFilters } from '../composables/useUrlFilters.js'
import { isoDate, oneOf, positiveId, text } from '../urlFilters.js'
import { latestRequest } from '../latestRequest.js'
import { useKeptVisible } from '../composables/useKeptVisible.js'
import LfFilterBar from '../components/LfFilterBar.vue'
import { amountParser } from '../listFilterOptions.js'
import { AMOUNT_OPERATORS, PERIOD_OPERATORS, exclusionParam } from '../filterOperators.js'
const props=defineProps({ embedded:{type:Boolean,default:false} })
const w=inject('lfWorkspace')
const navigate=inject('lfNavigate')
const focusedBank=inject('lfBankFocus',ref(null))
const bankContext=inject('lfBankContext',ref(0))
const { activeId, accounts, journals, nextBeforeId,
  loadMore: loadMoreJournals, money, writable } = w
const chosenAccount=ref(0)
const filter=ref('all')
const period=ref({from:'',through:''})
const search=ref('')
const direction=ref('all')
const amountRange=ref({min:0,max:0})
const hasFilters=computed(()=>chosenAccount.value!==0 || filter.value!=='all'
  || Boolean(period.value.from || period.value.through) || Boolean(search.value)
  || direction.value!=='all' || Boolean(amountRange.value.min || amountRange.value.max))
const transfers=ref([])
const transferCursor=ref(null)
const rows=ref([])
const localSort=useLoadedSort('')
const orderedRows=computed(()=>localSort.order(rows.value,{
  bank_account_id:row=>bankName(row.bank_account_id),
}))
const transferSort=useLoadedSort('')
const orderedTransfers=computed(()=>transferSort.order(transfers.value,{
  booking_date:row=>row.bookingDate,
  fromAccountId:row=>bankName(row.fromAccountId),
  toAccountId:row=>bankName(row.toAccountId),
  amount_minor:row=>Number(row.amountMinor),
}))
const next=ref(null)
const providers=ref([])
const busy=ref(false)
const error=ref('')
const success=ref('')
const importDialog=ref(false)
const rulesDialog=ref(false)
const importError=ref('')
const importAccount=ref(0)
const statementFile=ref(null)
const importFormat=ref('csv')
const csvDescription = (description) => /[",\r\n]/.test(description)
  ? '"' + description.replaceAll('"', '""') + '"' : description
const csvExample='data:text/csv;charset=utf-8,'+encodeURIComponent(
  'id,date,amount,description\n'
  + 'exemplo-001,2026-11-22,-25.90,' + csvDescription(t('librefinance', 'Example payment')) + '\n'
  + 'exemplo-002,2026-11-22,150.00,' + csvDescription(t('librefinance', 'Example receipt')) + '\n')
const allowedFormats=ref([])
const formatPolicyLoading=ref(true)
let formatPolicySequence=0
const reconcile=ref(null)
const journalId=ref(0)
const suggestedJournal=ref(null)
function clearSuggestedJournal() {
  if (suggestedJournal.value?.value === Number(journalId.value)) journalId.value = 0
  suggestedJournal.value = null
}
function chooseSuggestedJournal(selection) {
  if (busy.value || !writable.value || !reconcile.value || selection.spaceId !== Number(activeId.value)
    || selection.transactionId !== Number(reconcile.value.id)) return
  suggestedJournal.value = selection.option
  journalId.value = selection.option.value
}
const reconciliationError=ref('')
// Batch review of reviewed unique pairs (explicit confirmation, never automatic).
const BATCH_LIMIT=25
const batch=ref([])
const batchOpen=ref(false)
const batchBusy=ref(false)
const batchError=ref('')
const batchResults=ref(null)
let batchGeneration=0
function queueBatch(entry) {
  if (busy.value || batchBusy.value || !writable.value || !reconcile.value
    || entry.spaceId !== Number(activeId.value) || entry.transactionId !== Number(reconcile.value.id)) return
  const row = reconcile.value
  batchResults.value = null
  batchError.value = ''
  const remaining = batch.value.filter(item => item.transactionId !== entry.transactionId && item.journalId !== entry.journalId)
  if (remaining.some(item => item.windowDays !== entry.windowDays)) {
    reconciliationError.value = t('librefinance', 'All pairs in a batch must be reviewed with the same date window.')
    return
  }
  if (remaining.length >= BATCH_LIMIT) {
    reconciliationError.value = t('librefinance', 'A batch holds at most {max} pairs.', { max: BATCH_LIMIT })
    return
  }
  batch.value = [...remaining, {
    transactionId: entry.transactionId, journalId: entry.journalId, windowDays: entry.windowDays,
    description: String(row.description), amountMinor: row.amount_minor, row,
    journalLabel: entry.label,
  }]
  closeReconciliation()
  batchOpen.value = true
}
function removeFromBatch(transactionId) {
  if (batchBusy.value) return
  batch.value = batch.value.filter(item => item.transactionId !== transactionId)
  batchResults.value = null
  if (batch.value.length === 0) batchOpen.value = false
}
function closeBatch() {
  if (batchBusy.value) return
  batchGeneration++
  dropCompletedPairs()
  batchOpen.value = false
  batchResults.value = null
  batchError.value = ''
}
function outcomeLabel(outcome) {
  return ({
    matched: t('librefinance', 'Reconciled'),
    already_matched_by_this_request: t('librefinance', 'Already reconciled by this request'),
    stale: t('librefinance', 'Out of date: search again'),
    ambiguous: t('librefinance', 'Several candidates: review individually'),
    no_candidate: t('librefinance', 'No candidate found'),
    wrong_account: t('librefinance', 'Different financial account'),
    wrong_currency: t('librefinance', 'Different currency'),
    wrong_amount: t('librefinance', 'Different amount or direction'),
    foreign_workspace: t('librefinance', 'Not in this workspace'),
    reversed: t('librefinance', 'Journal entry was reversed'),
    closed_period: t('librefinance', 'Fiscal period is closed'),
    denied: t('librefinance', 'Not allowed'),
    competing_claim: t('librefinance', 'Already linked by another reconciliation'),
    unknown_commit: t('librefinance', 'Check state: may already be applied'),
    not_attempted: t('librefinance', 'Not attempted: check state and retry'),
  })[outcome] ?? outcome
}
async function confirmBatch() {
  if (batchBusy.value || busy.value || !writable.value || batch.value.length === 0 || batchResults.value) return
  const token = ++batchGeneration
  const space = Number(activeId.value)
  const sent = batch.value.map(item => ({ transactionId: item.transactionId, journalId: item.journalId }))
  const windows = [...new Set(batch.value.map(item => item.windowDays))]
  batchBusy.value = true
  batchError.value = ''
  try {
    const out = await financeApi('librefinance_banking', space, '/reconciliation-matches/batch', 'POST',
      { pairs: sent, windowDays: windows[0] })
    // A response for another workspace or an abandoned review is stale.
    if (token !== batchGeneration || space !== Number(activeId.value)) return
    if (out.contractVersion !== 1 || !Array.isArray(out.results)
      || out.results.length !== sent.length
      || !out.results.every(r => sent.some(s => s.transactionId === r.transactionId && s.journalId === r.journalId))) {
      throw new Error(t('librefinance', 'Unsupported reconciliation batch response.'))
    }
    batchResults.value = out.results
    // Keep only the rows that still need attention; completed ones leave the batch.
    const done = new Set(out.results.filter(r => r.outcome === 'matched'
      || r.outcome === 'already_matched_by_this_request').map(r => r.transactionId))
    if (done.size > 0) {
      success.value = t('librefinance', 'Reconciled movements: {count}.', { count: done.size })
    }
    // Reload whenever any row is not a confirmed rejection: an unknown commit may already be applied.
    if (done.size > 0 || out.results.some(r => r.outcome === 'unknown_commit' || r.outcome === 'not_attempted')) {
      await load()
    }
  } catch (e) {
    if (token === batchGeneration) {
      batchError.value = financeError(e)
      // Some pairs may have committed before the failure: reload authoritative state.
      if (space === Number(activeId.value)) {
        try { await load() } catch { /* the batch error is already shown */ }
      }
    }
  } finally {
    if (token === batchGeneration) batchBusy.value = false
  }
}
function dropCompletedPairs() {
  const done = new Set((batchResults.value ?? []).filter(r => r.outcome === 'matched'
    || r.outcome === 'already_matched_by_this_request').map(r => r.transactionId))
  batch.value = batch.value.filter(item => !done.has(item.transactionId))
}
function finishBatch() {
  if (batchBusy.value) return
  dropCompletedPairs()
  batchResults.value = null
  batchOpen.value = batch.value.length > 0
}
watch(activeId, () => {
  batchGeneration++
  batch.value = []
  batchOpen.value = false
  batchBusy.value = false
  batchResults.value = null
  batchError.value = ''
}, { flush: 'sync' })
let generation=0
const banks=computed(()=>accounts.value.filter(a=>a.is_bank && a.active))
const canImport = computed(() => Number(activeId.value) > 0
  && Number(w.space.value?.id) === Number(activeId.value)
  && writable.value && banks.value.length > 0
  && !formatPolicyLoading.value && allowedFormats.value.length > 0)
const journalCandidates=computed(()=>{
  if (!reconcile.value) return []
  const target = reconcile.value
  const choices = journals.value.filter(entry => entry.postings?.some(post =>
    Number(post.accountId) === Number(target.bank_account_id)
      && Number(post.amountMinor) === Number(target.amount_minor)))
    .map(entry => ({ value: entry.id,
      label: t('librefinance', '{date} · {description} (#{id})', {
        date: formatLedgerDate(entry.effective_on), description: String(entry.memo), id: entry.id,
      }, { escape: false, sanitize: false }) }))
  if (suggestedJournal.value && !choices.some(choice => choice.value === suggestedJournal.value.value)) {
    choices.push(suggestedJournal.value)
  }
  return choices
})
const bankChoices=computed(()=>[{value:0,label:t('librefinance', 'All accounts')},
  ...banks.value.map(a=>({value:a.id,label:a.name,account:a}))])
const importChoices=computed(()=>banks.value.map(a=>({value:a.id,label:a.name,account:a})))
const formatChoices=computed(()=>allowedFormats.value.map(value=>({
  value, label:value === 'ofx' ? t('librefinance', 'OFX (Open Financial Exchange)') : t('librefinance', 'CSV (comma-separated values)'),
})))
const statuses=[
  {value:'all',label:t('librefinance', 'All statuses')},
  {value:'pending',label:t('librefinance', 'Pending review')},
  {value:'matched',label:t('librefinance', 'Reviewed')},
]
// The statement's account, status and applied period live in the URL, so a
// reload keeps them and the link can be shared (the server authorizes reads).
useUrlFilters({
  accountId:{default:0,parse:positiveId},
  status:{default:'all',parse:oneOf(statuses.map(option=>option.value))},
  from:{default:'',parse:isoDate},
  through:{default:'',parse:isoDate},
  search:{default:'',parse:text},
  direction:{default:'all',parse:oneOf(['all','in','out'])},
  periodOp:{default:'between',parse:oneOf(PERIOD_OPERATORS)},
  amountOp:{default:'between',parse:oneOf(AMOUNT_OPERATORS)},
  amountMin:{default:0,parse:positiveId},
  amountMax:{default:0,parse:positiveId},
},{
  accountId:{get:()=>Number(chosenAccount.value)||0,set:id=>{chosenAccount.value=id;bankContext.value=id}},
  status:filter,
  from:{get:()=>period.value.from,set:value=>{period.value={...period.value,from:value}}},
  through:{get:()=>period.value.through,set:value=>{period.value={...period.value,through:value}}},
  search,
  direction,
  periodOp:{get:()=>period.value.op||'between',set:value=>{period.value={...period.value,op:value}}},
  amountOp:{get:()=>amountRange.value.op||'between',set:value=>{amountRange.value={...amountRange.value,op:value}}},
  amountMin:{get:()=>amountRange.value.min,set:value=>{amountRange.value={...amountRange.value,min:value}}},
  amountMax:{get:()=>amountRange.value.max,set:value=>{amountRange.value={...amountRange.value,max:value}}},
},{ranges:[['from','through'],['amountMin','amountMax']]})
const parseFilterAmount=amountParser(value=>w.parseMoney(value))
const filterDescriptors=computed(()=>[
  {id:'account',label:t('librefinance', 'Account'),icon:mdiBankOutline,type:'choice',
    options:bankChoices.value.map(choice=>({...choice,value:Number(choice.value)})),
    value:Number(chosenAccount.value)||0,defaultValue:0},
  {id:'status',label:t('librefinance', 'Status'),icon:mdiCheckCircleOutline,type:'choice',
    options:statuses,value:filter.value,defaultValue:'all'},
  {id:'direction',label:t('librefinance', 'Type'),icon:mdiSwapVertical,type:'choice',
    options:[{value:'all',label:t('librefinance', 'All')},{value:'in',label:t('librefinance', 'Inflows')},
      {value:'out',label:t('librefinance', 'Outflows')}],value:direction.value,defaultValue:'all'},
  {id:'period',label:t('librefinance', 'Period'),icon:mdiCalendarRange,type:'period',
    value:{...period.value},defaultValue:{from:'',through:''}},
  {id:'amount',label:t('librefinance', 'Amount'),icon:mdiCashMultiple,type:'amount',
    value:{...amountRange.value},defaultValue:{min:0,max:0},
    parse:parseFilterAmount,format:minor=>w.amountInput(minor)},
])
function updateFilter(id,value){
  if(id==='account')chosenAccount.value=Number(value)||0
  else if(id==='status')filter.value=value
  else if(id==='direction')direction.value=value
  else if(id==='period')period.value={...value}
  else if(id==='amount')amountRange.value={min:value.min||0,max:value.max||0,op:value.op||'between'}
}
function bankName(id) {
  return banks.value.find(a=>a.id===Number(id))?.name
    || t('librefinance', 'Account #{id}', { id: String(id) }, { escape: false, sanitize: false })
}
// The line can also be recorded right here when the ledger does not have it yet.
const recording = ref(false)
const recordingBusy = ref(false)
const recordingStep = ref('')
async function statementRecorded(result) {
  closeReconciliation()
  success.value = result.otherSideId ? bothSidesReviewed() : t('librefinance', 'Movement recorded and reviewed.')
  await w.refreshCurrent({ preserveView: true })
  await load()
}
function chooseReconciliation(row) {
  clearSuggestedJournal()
  reconcile.value = row
  journalId.value = 0
  reconciliationError.value = ''
}
function closeReconciliation() {
  recording.value = false
  recordingBusy.value = false
  recordingStep.value = ''
  clearSuggestedJournal()
  reconcile.value = null
  journalId.value = 0
  reconciliationError.value = ''
}
// Undo an incorrect match: the dialog requires a reason; ledger entries stay unchanged.
const releaseRow = ref(null)
function openRelease(row) {
  releaseRow.value = row
}
function closeRelease() {
  releaseRow.value = null
}
async function matchReleased() {
  closeRelease()
  invalidateReview()
  error.value = ''
  success.value = t('librefinance', 'Reconciliation released. The movement is pending again.')
  await load()
}
watch(activeId, closeRelease, { flush: 'sync' })

async function loadFormatPolicy() {
  const token = ++formatPolicySequence
  const id = Number(activeId.value)
  const currentSpace = w.space.value
  formatPolicyLoading.value = true
  allowedFormats.value = []
  if (!id || !currentSpace || Number(currentSpace.id) !== id) {
    formatPolicyLoading.value = false
    return
  }
  if (currentSpace.saasManaged !== true) {
    allowedFormats.value = ['csv', 'ofx']
    formatPolicyLoading.value = false
    return
  }
  try {
    const url = generateUrl('/apps/librefinance/api/saas/v1/workspaces/'
      + id + '/policies/banking.allowedImportFormats')
    const response = await axios.get(url)
    if (token !== formatPolicySequence || Number(activeId.value) !== id) return
    const values = response.data.effectiveValue
    allowedFormats.value = Array.isArray(values)
      ? ['csv', 'ofx'].filter(format => values.includes(format)) : []
    if (!allowedFormats.value.includes(importFormat.value)) {
      importFormat.value = allowedFormats.value[0] || 'csv'
    }
  } catch {
    // Fail closed in the UI until the server can resolve effective policy;
    // server-side banking import authorization always remains authoritative.
    if (token === formatPolicySequence) allowedFormats.value = []
  } finally {
    if (token === formatPolicySequence) formatPolicyLoading.value = false
  }
}

function transactionQuery(afterId = 0) {
  const params = new URLSearchParams({
    status: filter.value, bankAccountId: String(chosenAccount.value),
  })
  if (period.value.from) params.set('from', period.value.from)
  if (period.value.through) params.set('through', period.value.through)
  if (search.value) params.set('search', search.value)
  if (direction.value !== 'all') params.set('direction', direction.value)
  if (amountRange.value.min) params.set('amountMin', String(amountRange.value.min))
  if (amountRange.value.max) params.set('amountMax', String(amountRange.value.max))
  const exclude = exclusionParam({}, {}, amountRange.value)
  if (exclude) params.set('exclude', exclude)
  if (afterId) params.set('afterId', String(afterId))
  return '/transactions?' + params.toString()
}
// Offered only for one selected account and a closed applied period, so the
// server always receives a complete scope. The server enforces bank.read.
const canExport = computed(() => Number(chosenAccount.value) > 0
  && Boolean(period.value.from && period.value.through))
const requireVerified = ref(false)
const exporting = ref(false)
const exportError = ref('')
// The original file is a column only when some listed movement came with one.
const anyOriginal = computed(() => rows.value.some(row => row.source_status === 'preserved'))
// Recorded originals of the loaded movements, keyed by source ID.
const sources = ref({})
function rememberSources(list) {
  const known = { ...sources.value }
  for (const source of Array.isArray(list) ? list : []) known[source.sourceId] = source
  sources.value = known
}
function originalOf(row) {
  return row.source_status === 'preserved' ? sources.value[row.source_id] ?? null : null
}
async function exportDerived() {
  if (!canExport.value || exporting.value) return
  exporting.value = true
  exportError.value = ''
  try {
    const out = await downloadDerivedOfx(activeId.value, {
      bankAccountId: Number(chosenAccount.value), from: period.value.from,
      through: period.value.through, requireVerified: requireVerified.value,
    })
    const url = URL.createObjectURL(out.blob)
    const link = document.createElement('a')
    link.href = url
    link.download = out.filename
    document.body.appendChild(link)
    link.click()
    link.remove()
    URL.revokeObjectURL(url)
  } catch (e) {
    // Only the stable refusal code is shown; never a server message or row data.
    exportError.value = e?.exportCode
      ? t('librefinance', 'Export failed: {code}', { code: e.exportCode }, { escape: false, sanitize: false })
      : financeError(e)
  } finally {
    exporting.value = false
  }
}
function clearFilters() {
  chosenAccount.value=0
  filter.value='all'
  search.value=''
  direction.value='all'
  if (period.value.from || period.value.through || period.value.op) period.value={from:'',through:''}
  if (amountRange.value.min || amountRange.value.max || amountRange.value.op) amountRange.value={min:0,max:0}
}
const request=latestRequest()
// The statement is being read again (not one more page, nor another operation).
const refreshing=ref(false)
// The shown rows belong to the previous filters: they go away if the new read fails.
let outdated=false
const filterBarShown=useKeptVisible(computed(()=>rows.value.length>0||!!next.value||hasFilters.value),()=>activeId.value)
async function load() {
  const token=++generation
  const signal=request.start()
  busy.value=true
  refreshing.value=true
  error.value=''
  try {
    const query=transactionQuery()
    const [entryResult,providerResult,transferResult]=await Promise.allSettled([
      financeRead('librefinance_banking',activeId.value,query,signal),
      financeRead('librefinance_banking',activeId.value,'/providers',signal),
      financeRead('librefinance_banking',activeId.value,'/transfers',signal),
    ])
    if(token!==generation||signal.aborted)return
    if (entryResult.status==='rejected') throw entryResult.reason
    rows.value=entryResult.value.transactions
    outdated=false
    sources.value={}
    rememberSources(entryResult.value.sources)
    next.value=entryResult.value.nextAfterId
    providers.value=providerResult.status==='fulfilled' ? providerResult.value.providers : []
    transfers.value=transferResult.status==='fulfilled' ? transferResult.value.transfers : []
    transferCursor.value=transferResult.status==='fulfilled' ? transferResult.value.nextAfterId : null
    if (providerResult.status==='rejected' || transferResult.status==='rejected') {
      error.value=t('librefinance', 'Some banking queries are unavailable. Loaded statements remain visible.')
    }
  }catch(e){
    if(token===generation&&!signal.aborted){
      if(outdated)rows.value=[]
      error.value=financeError(e)
    }
  }finally{
    if(token===generation){
      busy.value=false
      if(!signal.aborted)refreshing.value=false
    }
  }
}
// Typing again abandons the search in progress; the field always sends the final text next.
function interruptSearch() {
  if(refreshing.value)request.stop()
}
function applySearch(value) {
  if(value!==search.value)search.value=value
  else if(refreshing.value)load()
}
async function more() {
  if (!next.value || busy.value) return
  const token=generation
  busy.value=true
  try {
    const result=await financeApi('librefinance_banking',activeId.value,
      transactionQuery(next.value))
    if(token!==generation)return
    rows.value=[...rows.value,...result.transactions];next.value=result.nextAfterId
    rememberSources(result.sources)
  }catch(e){if(token===generation)error.value=financeError(e)}
  finally{if(token===generation)busy.value=false}
}
async function moreTransfers() {
  if (!transferCursor.value || busy.value) return
  const token=generation
  busy.value=true
  try {
    const result=await financeApi('librefinance_banking',activeId.value,
      '/transfers?afterId='+transferCursor.value)
    if(token!==generation)return
    transfers.value=[...transfers.value,...result.transfers]
    transferCursor.value=result.nextAfterId
  }catch(e){if(token===generation)error.value=financeError(e)}
  finally{if(token===generation)busy.value=false}
}
function openImportDialog() {
  if (!canImport.value) return
  importError.value = ''
  statementFile.value = null
  importFormat.value = allowedFormats.value[0]
  // Never silently import into the first account when several are present.
  // Use the explicitly selected account or require a choice.
  importAccount.value = chosenAccount.value > 0
    ? Number(chosenAccount.value)
    : banks.value.length === 1 ? Number(banks.value[0].id) : 0
  importDialog.value = true
}
function closeImportDialog() {
  importDialog.value = false
  statementFile.value = null
  importError.value = ''
}
function pickFile(files) {
  resetImportPreview()
  if (!Array.isArray(files) || files.length !== 1) {
    statementFile.value = null
    importError.value = t('librefinance', 'Select only one file.')
    return
  }
  const file = files[0]
  if (!file.name.toLowerCase().endsWith('.' + importFormat.value)) {
    statementFile.value = null
    importError.value = t('librefinance', 'Select a {format} file.', { format: importFormat.value.toUpperCase() }, { escape: false, sanitize: false })
    return
  }
  if (!file.size || file.size > 262144) {
    statementFile.value = null
    importError.value = t('librefinance', 'The file must not be empty or exceed 256 KiB.')
    return
  }
  statementFile.value = file
}
const importAllowed = computed(() => canImport.value && allowedFormats.value.includes(importFormat.value)
  && banks.value.some(bank => Number(bank.id) === Number(importAccount.value)))
const { preview: importPreview, previewing, confirming: importing, canConfirm: canConfirmImport,
  reset: resetImportPreview, review: reviewStatementImport, confirm: importStatement } =
  useStatementImportPreview({
    spaceId: activeId, account: importAccount, file: statementFile, format: importFormat,
    allowed: importAllowed, open: importDialog, error: importError,
    async onConfirmed(out) {
      success.value = t('librefinance', 'Imported movements: {imported}; already present: {skipped}.', {
        imported: out.imported, skipped: out.skipped,
      })
      closeImportDialog()
      await load()
    },
  })
async function match() {
  if(!reconcile.value||busy.value)return
  const id=Number(journalId.value)
  if(!Number.isSafeInteger(id)||id<1||!journalCandidates.value.some(j=>j.value===id)){
    reconciliationError.value=t('librefinance', 'Select a compatible journal entry to complete reconciliation.')
    return
  }
  const token=++generation
  busy.value=true;error.value='';success.value='';reconciliationError.value=''
  try{
    const result=await financeApi('librefinance_banking',activeId.value,
      '/transactions/'+reconcile.value.id+'/match','POST',{journalId:id})
    if(token!==generation)return
    closeReconciliation()
    success.value=result.otherSideId?bothSidesReviewed():t('librefinance', 'Movement linked to the existing journal entry.')
    await load()
  }catch(e){if(token===generation)reconciliationError.value=financeError(e)}
  finally{if(token===generation)busy.value=false}
}
watch([bankContext,()=>w.accounts.value],([target,accounts])=>{
  if (Number(target)>0 && accounts.some(a=>Number(a.id)===Number(target)&&a.is_bank)) {
    chosenAccount.value=Number(target)
  }
},{immediate:true})
// An account from a link that is not a bank account of this workspace never scopes the list.
watch([() => w.accounts.value, w.modulesLoadedFor, activeId], ([list]) => {
  if (!Number(chosenAccount.value) || w.modulesLoadedFor.value !== Number(activeId.value)) return
  if (!list.some(a => a.is_bank && Number(a.id) === Number(chosenAccount.value))) chosenAccount.value = 0
}, { immediate: true })
watch(chosenAccount, id => {
  if (Number(id) >= 0 && Number(bankContext.value) !== Number(id)) {
    bankContext.value = Number(id)
  }
})
// Imported reconciliation history (source statement closings) of the chosen account: read-only.
const closings=ref(null)
let closingsRequest=0
const loadClosings=async id=>{
  const request=++closingsRequest
  closings.value=null
  if (!(Number(id)>0) || !Number(activeId.value)) return
  try {
    const result=await loadStatementClosings(activeId.value, Number(id))
    if (request===closingsRequest) closings.value=result
  } catch {
    // Optional read-only history: without it (module, permission or no import) nothing is shown.
  }
}
watch([chosenAccount, activeId], ([id])=>loadClosings(id), { immediate: true })
const closingMoney=value=>value===null||value===undefined
  ? t('librefinance', 'Unknown')
  : formatGeneralLedgerAmount(String(value), closings.value.currency, closings.value.currencyPrecision)
const closingStatus=row=>row.status==='matched'
  ? t('librefinance', 'Matches the ledger')
  : (row.status==='difference' ? t('librefinance', 'Differs from the ledger') : t('librefinance', 'Unknown'))
watch([chosenAccount,filter,period,search,direction,amountRange],()=>{
  // The rows stay, dimmed, until the new ones arrive.
  outdated=true
  next.value=null
  load()
})
watch(() => [Number(activeId.value), Number(w.space.value?.id), w.space.value?.saasManaged],
  loadFormatPolicy, { immediate: true, flush: 'sync' })
watch(canImport, allowed => {
  if (!allowed) closeImportDialog()
})
watch(activeId, closeImportDialog, { flush: 'sync' })
watch(importFormat, () => { statementFile.value = null; importError.value = '' })
// Opening from a pending evidence row lands on that exact authorized
// statement transaction; no payment or ledger entry is created here.
watch(focusedBank, focus => {
  if (!props.embedded || !focus
    || Number(focus.spaceId) !== Number(activeId.value)) return
  const row=focus.transaction
  focusedBank.value=null
  if (!row || !Number.isSafeInteger(Number(row.id)) || Number(row.id)<1
    || !banks.value.some(bank=>Number(bank.id)===Number(row.bank_account_id))
    || row.status!=='pending') return
  chosenAccount.value=Number(row.bank_account_id)
  filter.value='pending'
  clearPeriod()
  if(writable.value) chooseReconciliation(row)
}, { immediate:true })
// Read-only statement balance review. Nothing is stored, posted or adjusted,
// and the result is never a certified reconciliation.
const reviewCutoff=ref('')
const reviewBalance=ref('')
const reviewStatementDate=ref('')
const reviewFrom=ref('')
const reviewThrough=ref('')
const reviewing=ref(false)
const review=ref(null)
const reviewError=ref('')
let reviewGeneration=0
let fileToken=0
const reviewOfx=ref('')
const reviewOfxName=ref('')
// The balance is typed as money, like every other amount; an overdrawn account has a minus sign.
const reviewBalanceMinor=computed(()=>{
  const raw=reviewBalance.value.trim()
  if (raw==='') return null
  const negative=raw.startsWith('-')
  const amount=(negative?raw.slice(1):raw).trim()
  if (/^0+(?:[.,]0+)?$/.test(amount)) return 0
  try {
    const minor=w.parseMoney(amount, w.accountById(chosenAccount.value))
    return negative?-minor:minor
  } catch { return undefined }
})
const reviewBalanceInput=minor=>(minor<0?'-':'')+w.amountInput(Math.abs(minor), w.accountById(chosenAccount.value))
const canReview=computed(()=>Number(chosenAccount.value)>0 && Boolean(reviewCutoff.value) && !reviewing.value
  && (reviewOfx.value !== '' || (reviewBalanceMinor.value!==undefined
    && (reviewBalanceMinor.value===null)===(reviewStatementDate.value===''))))
async function pickReviewOfx(files) {
  reviewError.value=''
  // Any new pick, valid or not, invalidates reads still in flight.
  const token=++fileToken
  if (!Array.isArray(files) || files.length!==1 || !files[0].name.toLowerCase().endsWith('.ofx')) {
    reviewError.value=t('librefinance', 'Select a {format} file.', { format: 'OFX' }, { escape: false, sanitize: false })
    return
  }
  if (!files[0].size || files[0].size>262144) {
    reviewError.value=t('librefinance', 'The file must not be empty or exceed 256 KiB.')
    return
  }
  const file=files[0]
  const text=await file.text()
  // A newer pick, a removal, or an account/workspace change discards this read.
  if (token!==fileToken) return
  reviewOfx.value=text
  reviewOfxName.value=file.name
}
function clearReviewOfx() {
  ++fileToken
  reviewOfx.value=''
  reviewOfxName.value=''
}
// The API returns JSON integers; the exact formatter accepts canonical strings only.
// A non-safe integer is refused by the formatter instead of being rounded.
const reviewMoney=value=>value===null||value===undefined
  ? t('librefinance', 'Unknown')
  : formatGeneralLedgerAmount(Number.isSafeInteger(value) ? String(value) : value,
    review.value.currency, review.value.currencyPrecision)
// One translated explanation per server reason code; unknown codes fall back.
const reviewReasonText=code=>({
  missing_statement_balance:t('librefinance', 'No statement balance evidence was supplied.'),
  statement_date_mismatch:t('librefinance', 'The statement balance date differs from the cutoff.'),
  incomplete_statement_coverage:t('librefinance', 'Statement coverage is missing or incomplete.'),
  missing_book_balance:t('librefinance', 'The ledger balance is not available.'),
  book_effective_date_mismatch:t('librefinance', 'The ledger effective date differs from the cutoff.'),
  mixed_currency_postings:t('librefinance', 'The account has postings in more than one currency.'),
  book_balance_out_of_range:t('librefinance', 'The ledger balance is outside the exactly representable range.'),
  pending_evidence_truncated:t('librefinance', 'Pending evidence was truncated, so totals are not summed.'),
  pending_totals_out_of_range:t('librefinance', 'Pending evidence totals are outside the exactly representable range.'),
  difference_out_of_range:t('librefinance', 'The difference is outside the exactly representable range.'),
}[code] ?? t('librefinance', 'The difference is unknown for a reason this version cannot describe.'))
const reviewReasons=computed(()=>{
  const codes=review.value?.unknownReasons ?? []
  return [...new Set(codes)].map(code=>({ code, text:reviewReasonText(code) }))
})
const reviewStatusLabel=computed(()=>({
  matched:t('librefinance', 'Matched'),
  difference:t('librefinance', 'Unresolved difference'),
  unknown:t('librefinance', 'Unknown'),
}[review.value?.status] ?? t('librefinance', 'Unknown')))
async function runReview() {
  if (!canReview.value) return
  const token=++reviewGeneration
  reviewing.value=true
  reviewError.value=''
  try {
    const out=await loadStatementBalance(activeId.value,{
      bankAccountId:Number(chosenAccount.value), cutoff:reviewCutoff.value, ofx:reviewOfx.value,
      statementBalanceMinor:reviewBalanceMinor.value??null,
      statementDate:reviewStatementDate.value, periodFrom:reviewFrom.value,
      periodThrough:reviewThrough.value,
    })
    if (token===reviewGeneration) review.value=out
  } catch (e) {
    if (token===reviewGeneration) { review.value=null; reviewError.value=financeError(e) }
  } finally {
    if (token===reviewGeneration) reviewing.value=false
  }
}
// Live bank balance as statement evidence (read-only): fills the review with today's balance and runs it.
const liveBalance=ref(null)
const liveBalanceBusy=ref(false)
const accountConnection=computed(()=>connections.value.find(c=>c.status==='active' && Number(c.bankAccountId)===Number(chosenAccount.value)) ?? null)
async function useBankBalance() {
  const connection=accountConnection.value
  if (!connection || liveBalanceBusy.value || reviewing.value) return
  liveBalanceBusy.value=true
  reviewError.value=''
  try {
    const balance=await loadBankBalance(activeId.value,connection.id)
    if (Number(balance.bankAccountId)!==Number(chosenAccount.value)) return
    clearReviewOfx()
    liveBalance.value=balance
    reviewCutoff.value=balance.date
    reviewStatementDate.value=balance.date
    reviewBalance.value=reviewBalanceInput(Number(balance.balanceMinor))
    if (!reviewFrom.value || reviewFrom.value>balance.date) reviewFrom.value=balance.date.slice(0,8)+'01'
    reviewThrough.value=balance.date
    // Let the evidence watcher run first, or it would discard this review.
    await nextTick()
    await runReview()
  } catch (e) {
    liveBalance.value=null
    reviewError.value=financeError(e)
  } finally {
    liveBalanceBusy.value=false
  }
}
// Bank amounts are in the account currency's minor units.
function bankMoney(minor, currency) {
  let precision=2
  try { precision=new Intl.NumberFormat('en', { style: 'currency', currency }).resolvedOptions().maximumFractionDigits } catch { /* keep 2 */ }
  return formatLedgerMoney(minor, currency, undefined, precision)
}
function openReviewItem(item) {
  if (item.kind!=='bank_transaction') return
  filter.value='pending'
  clearPeriod()
}
function invalidateReview() {
  ++reviewGeneration
  review.value=null
  reviewError.value=''
  reviewing.value=false
}
// Evidence belongs to one account and workspace: switching either discards it.
watch([chosenAccount,activeId],()=>{
  clearReviewOfx()
  reviewBalance.value=''
  reviewStatementDate.value=''
  reviewFrom.value=''
  reviewThrough.value=''
  reviewCutoff.value=''
  invalidateReview()
})
// Any edit of the submitted evidence hides a result that no longer applies.
watch([reviewCutoff,reviewBalance,reviewStatementDate,reviewFrom,reviewThrough,reviewOfx,reviewOfxName],
  invalidateReview)
// Bank connections (#332): references only. No bank is contacted and nothing is synchronized here.
const connections=ref([])
const connectionCursor=ref(null)
const connectionError=ref('')
const connectionBusy=ref(false)
const connectionProvider=ref('')
const connectionAccount=ref(0)
const connectionProviderAccount=ref('')
const providerAccountValid=computed(()=>/^[0-9]{0,20}$/.test(connectionProviderAccount.value.trim()))
const automaticProviders=computed(()=>providers.value.filter(p=>p.automatic))
const providerChoices=computed(()=>automaticProviders.value.map(p=>({value:p.id,label:p.name})))
const connectionStatusLabel=status=>({
  active:t('librefinance', 'Active'),
  paused:t('librefinance', 'Paused'),
  revoked:t('librefinance', 'Revoked'),
}[status] ?? status)
const showConnections=computed(()=>automaticProviders.value.length>0 || connections.value.length>0)
// Connection changes need bank.manage (manager or owner); reading stays open to operators.
const canManageConnections=computed(()=>Boolean(w.manager.value))
const pixConnection=ref(null)
const canCreateConnection=computed(()=>canManageConnections.value && !connectionBusy.value
  && connectionProvider.value!=='' && Number(connectionAccount.value)>0 && providerAccountValid.value)
let connectionGeneration=0
async function loadConnections(keepError=false) {
  const token=++connectionGeneration
  if (!keepError) connectionError.value=''
  try {
    const result=await listBankConnections(activeId.value)
    if(token!==connectionGeneration)return
    connections.value=result.connections
    connectionCursor.value=result.nextAfterId
  }catch(e){
    if(token===connectionGeneration){
      connections.value=[]
      // Never replace the explanation of a failed action with a reload failure.
      if (!(keepError && connectionError.value)) connectionError.value=financeError(e)
    }
  }
}
async function moreConnections() {
  if (!connectionCursor.value || connectionBusy.value) return
  const token=connectionGeneration
  connectionBusy.value=true
  try {
    const result=await listBankConnections(activeId.value,connectionCursor.value)
    if(token!==connectionGeneration)return
    connections.value=[...connections.value,...result.connections]
    connectionCursor.value=result.nextAfterId
  }catch(e){if(token===connectionGeneration)connectionError.value=financeError(e)}
  finally{connectionBusy.value=false}
}
async function addConnection() {
  if (!canCreateConnection.value) return
  const account=accounts.value.find(a=>Number(a.id)===Number(connectionAccount.value))
  if (!account) return
  connectionBusy.value=true
  connectionError.value=''
  try {
    await createBankConnection(activeId.value,{bankAccountId:account.id,
      providerId:connectionProvider.value,currency:account.currency,
      providerAccountRef:connectionProviderAccount.value.trim()})
    connectionProviderAccount.value=''
    success.value=t('librefinance', 'Bank connection created. No bank has been contacted.')
    await loadConnections()
  }catch(e){connectionError.value=financeError(e)}
  finally{connectionBusy.value=false}
}
async function changeConnection(connection,action) {
  if (connectionBusy.value || !canManageConnections.value) return
  connectionBusy.value=true
  connectionError.value=''
  try {
    await changeBankConnection(activeId.value,connection.id,action,connection.version)
    await loadConnections()
  }catch(e){
    connectionError.value=financeError(e)
    // A stale version means another actor changed it: show the current state
    // while keeping the explanation of the failed action.
    await loadConnections(true)
  }
  finally{connectionBusy.value=false}
}
async function toggleAutoSync(connection) {
  if (connectionBusy.value || !canManageConnections.value) return
  connectionBusy.value=true
  connectionError.value=''
  try {
    await setBankConnectionAutoSync(activeId.value,connection.id,!connection.autoSync,connection.version)
    await loadConnections()
  }catch(e){
    connectionError.value=financeError(e)
    await loadConnections(true)
  }
  finally{connectionBusy.value=false}
}
const syncStatuses=ref({})
const syncFailureLabel=code=>({
  sync_lease_held:t('librefinance', 'Another synchronization is already running. Try again later.'),
  sync_lease_stale:t('librefinance', 'The synchronization lease expired. Run it again.'),
  sync_connection_inactive:t('librefinance', 'The connection is paused, revoked or its provider is unavailable.'),
  sync_window_incomplete:t('librefinance', 'The provider returned an incomplete result. Nothing was marked as synchronized.'),
  sync_result_too_large:t('librefinance', 'The provider returned too many entries for one window. Nothing was marked as synchronized.'),
  sync_result_invalid:t('librefinance', 'The provider returned an invalid result. Nothing was marked as synchronized.'),
  sync_result_out_of_window:t('librefinance', 'The provider returned entries outside the requested window. Nothing was marked as synchronized.'),
  sync_evidence_conflict:t('librefinance', 'The provider evidence conflicts with stored statements. Nothing was marked as synchronized.'),
  sync_staging_unverified:t('librefinance', 'The staged evidence could not be verified. Nothing was marked as synchronized.'),
  sync_provider_failed:t('librefinance', 'The provider failed. Nothing was marked as synchronized.'),
  sync_history_invalid:t('librefinance', 'The requested history is out of range.'),
}[code] || bankSyncFailureMessage(code) || t('librefinance', 'The synchronization failed. Nothing was marked as synchronized.'))
function syncSummary(connectionId) {
  const s=syncStatuses.value[connectionId]
  if (!s || !s.lastStatus) return t('librefinance', 'Never synchronized')
  if (s.lastStatus==='failed') return syncFailureLabel(s.lastFailureCode)
  return t('librefinance', 'Synchronized. {count} pending entries staged in the last window.', {count:Number(s.stagedCount ?? 0)})
}
async function loadSyncStatuses() {
  const token=connectionGeneration
  const next={}
  for (const connection of connections.value) {
    try { next[connection.id]=await bankSyncStatus(activeId.value,connection.id) } catch { /* status stays unknown */ }
  }
  if (token===connectionGeneration) syncStatuses.value=next
  await loadLivePix()
}
// Received Pix seen live, before the statement (provisional; never counted in balances).
const livePix=ref({})
// A newer result (another refresh or "Check now" in the dialog) wins over an older refresh.
let livePixGeneration=0
async function loadLivePix() {
  const token=connectionGeneration
  const fresh=++livePixGeneration
  const next={}
  for (const connection of connections.value) {
    if (connection.status!=='active') continue
    try { next[connection.id]=await listLivePix(activeId.value,connection.id) } catch { /* no Pix support or no access */ }
  }
  if (token===connectionGeneration && fresh===livePixGeneration) livePix.value=next
}
function onLivePix(connectionId, result) {
  livePixGeneration++
  livePix.value={...livePix.value,[connectionId]:result}
}
function livePixSummary(connectionId) {
  const live=livePix.value[connectionId]
  if (!live?.pending?.length) return ''
  const connection=connections.value.find(c=>c.id===connectionId)
  return t('librefinance', 'Pix not in the statement yet: {count} ({amount})',
    {count:live.pending.length, amount:formatLedgerMoney(live.pendingTotalCents, connection?.currency ?? 'BRL')})
}
let livePixTimer=null
const syncHasMore=ref({})
async function synchronizeConnection(connection) {
  if (connectionBusy.value || !canManageConnections.value) return
  connectionBusy.value=true
  connectionError.value=''
  try {
    const result=await runBankSync(activeId.value,connection.id)
    const more=Boolean(result?.hasMore ?? result?.data?.hasMore)
    syncHasMore.value={...syncHasMore.value,[connection.id]:more}
    success.value=more
      ? t('librefinance', 'Synchronization window finished. More history remains; continue to fetch it. Pending entries still need your review.')
      : t('librefinance', 'Synchronization finished. Pending entries still need your review.')
  }catch(e){connectionError.value=financeError(e)}
  finally{connectionBusy.value=false}
  await loadSyncStatuses()
  await load()
}
watch(connections,()=>{loadSyncStatuses()})
watch(activeId,()=>{connectionProvider.value='';connectionAccount.value=0;loadConnections()})
// A transfer draft belongs to one workspace: switching closes it. An attempt with an unknown
// result stays in unresolvedTransfers and is only offered again in its own workspace.
watch(activeId,()=>{
  if (transferBusy.value) return
  transferDialog.value=false
  transferAttempt=null
})
// Native manual transfer: a LOCAL record of an internal transfer that already happened (or that
// the operator confirms). It never instructs, initiates or contacts a bank and reconciles nothing.
const transferDialog=ref(false)
const transferFrom=ref(0)
const transferTo=ref(0)
const transferDate=ref('')
const transferAmount=ref('')
const transferDescription=ref('')
const transferConfirmed=ref(false)
const transferError=ref('')
const transferBusy=ref(false)
// One key per immutable attempt: kept after an unknown outcome so an unchanged retry replays,
// renewed after a definitive answer or any edited field.
let transferAttempt=null
const canRecordTransfer=computed(()=>Number(activeId.value) > 0
  && Number(w.space.value?.id) === Number(activeId.value)
  && writable.value && banks.value.length > 1)
const transferFromAccount=computed(()=>banks.value.find(a=>a.id===Number(transferFrom.value)))
const transferToAccount=computed(()=>banks.value.find(a=>a.id===Number(transferTo.value)))
const transferAmountMinor=computed(()=>{
  if (!transferFromAccount.value || !transferToAccount.value) return null
  try {
    return parseContextMoney(transferAmount.value, w.space.value,
      [transferFromAccount.value, transferToAccount.value])
  } catch { return null }
})
const transferProblem=computed(()=>{
  if (!transferFromAccount.value || !transferToAccount.value) return ''
  if (transferFromAccount.value.id === transferToAccount.value.id) {
    return t('librefinance', 'Choose two different accounts.')
  }
  if (transferFromAccount.value.currency !== transferToAccount.value.currency
    || transferFromAccount.value.currency !== w.space.value?.currency) {
    return t('librefinance', 'Transfers between different currencies are not supported.')
  }
  if (transferAmount.value.trim() !== '' && transferAmountMinor.value === null) {
    return t('librefinance', 'Enter a valid amount with up to two decimal places.')
  }
  return ''
})
const transferReady=computed(()=>Boolean(transferFromAccount.value && transferToAccount.value
  && transferProblem.value === '' && transferAmountMinor.value !== null
  && /^\d{4}-\d{2}-\d{2}$/.test(transferDate.value)
  && transferDescription.value.trim() !== '' && transferDescription.value.trim().length <= 255
  && transferConfirmed.value))
function newTransferKey() {
  const bytes = globalThis.crypto.getRandomValues(new Uint8Array(16))
  return 'xfer:' + Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('')
}
function todayIso() {
  return businessToday()
}
// An attempt whose outcome is unknown outlives the dialog: reopening restores its draft so the
// retry replays under the same key, until the operator explicitly starts a distinct transfer.
const transferPending=ref(false)
const unresolvedTransfers=new Map()
function resetTransferDraft() {
  transferFrom.value = 0
  transferTo.value = 0
  transferDate.value = todayIso()
  transferAmount.value = ''
  transferDescription.value = ''
  transferConfirmed.value = false
  transferError.value = ''
  transferAttempt = null
  transferPending.value = false
}
function openTransferDialog() {
  if (!canRecordTransfer.value) return
  const pending = unresolvedTransfers.get(Number(activeId.value)) || null
  resetTransferDraft()
  if (pending) {
    transferAttempt = pending
    transferFrom.value = pending.draft.from
    transferTo.value = pending.draft.to
    transferDate.value = pending.draft.date
    transferAmount.value = pending.draft.amount
    transferDescription.value = pending.draft.description
    transferPending.value = true
  }
  transferDialog.value = true
}
function startDistinctTransfer() {
  if (transferBusy.value) return
  unresolvedTransfers.delete(Number(activeId.value))
  resetTransferDraft()
}
function closeTransferDialog() {
  if (transferBusy.value) return
  transferDialog.value = false
}
const transferErrors = {
  confirmation_required: t('librefinance', 'Confirm the transfer to record it.'),
  invalid_transfer: t('librefinance', 'Choose two different liquid accounts.'),
  invalid_amount: t('librefinance', 'Enter a valid positive amount.'),
  invalid_date: t('librefinance', 'Enter a valid date.'),
  invalid_memo: t('librefinance', 'Enter a description of up to 255 characters.'),
  bank_account_not_found: t('librefinance', 'An account is not an active bank or cash account of this workspace.'),
  transfer_currency_mismatch: t('librefinance', 'Transfers between different currencies are not supported.'),
  transfer_currency_unsupported: t('librefinance', 'Only transfers in the workspace currency are supported.'),
  fiscal_period_closed: t('librefinance', 'The fiscal period of this date is closed. Choose another date.'),
  idempotency_conflict: t('librefinance', 'This attempt conflicts with an earlier one. Close the dialog and try again.'),
  account_reference_busy: t('librefinance', 'An account is busy. Try again in a moment; nothing was duplicated.'),
  permission_denied: t('librefinance', 'You do not have permission to record transfers.'),
}
async function recordTransfer() {
  if (transferBusy.value || !transferReady.value) return
  transferBusy.value = true
  transferError.value = ''
  const payload = {
    fromAccountId: Number(transferFrom.value), toAccountId: Number(transferTo.value),
    bookingDate: transferDate.value, amountMinor: transferAmountMinor.value,
    description: transferDescription.value.trim(), confirmed: true,
  }
  const fingerprint = JSON.stringify([Number(activeId.value), payload])
  // While an attempt's result is unknown, an edited payload would mint a new key and could record
  // the same transfer twice: only the unchanged retry or an explicit different transfer is allowed.
  const unresolved = unresolvedTransfers.get(Number(activeId.value))
  if (unresolved && unresolved.fingerprint !== fingerprint) {
    transferError.value = t('librefinance', 'The previous attempt has an unknown result. Confirm it unchanged, or choose "Start a different transfer" first.')
    transferBusy.value = false
    return
  }
  if (!transferAttempt || transferAttempt.fingerprint !== fingerprint) {
    transferAttempt = {
      fingerprint, key: newTransferKey(), spaceId: Number(activeId.value),
      draft: { from: transferFrom.value, to: transferTo.value, date: transferDate.value,
        amount: transferAmount.value, description: transferDescription.value },
    }
    transferPending.value = false
  }
  const attempt = transferAttempt
  try {
    const result = await financeApi('librefinance_banking', activeId.value, '/transfers', 'POST',
      { ...payload, idempotencyKey: attempt.key })
    if (transferAttempt === attempt) transferAttempt = null
    if (unresolvedTransfers.get(attempt.spaceId) === attempt) unresolvedTransfers.delete(attempt.spaceId)
    transferPending.value = false
    transferDialog.value = false
    success.value = result.replayed
      ? t('librefinance', 'This transfer was already recorded. Nothing was duplicated.')
      : t('librefinance', 'Transfer recorded in the ledger. It stays unreconciled until a statement movement is linked. No bank was contacted.')
    await load()
  } catch (e) {
    const status = e?.response?.status
    // A definitive answer (4xx other than a transient 409 busy/429) renews the key; an unknown outcome keeps it.
    const code = e?.response?.data?.error
    if (status && status < 500 && status !== 408 && status !== 429 && code !== 'account_reference_busy' && transferAttempt === attempt) {
      transferAttempt = null
      if (unresolvedTransfers.get(attempt.spaceId) === attempt) unresolvedTransfers.delete(attempt.spaceId)
      // A definitive refusal resolves the attempt: the unknown-result warning no longer applies.
      transferPending.value = false
    } else if (transferAttempt === attempt) {
      unresolvedTransfers.set(attempt.spaceId, attempt)
      transferPending.value = true
    }
    transferError.value = transferErrors[code]
      || (status ? financeError(e) : t('librefinance', 'The result is unknown. Press confirm again to retry safely: the same attempt is never recorded twice.'))
  } finally { transferBusy.value = false }
}
const transferSections = computed(() => [
  { key: 'native', rows: orderedTransfers.value.filter(item => item.origin === 'native') },
  { key: 'imported', rows: orderedTransfers.value.filter(item => item.origin !== 'native') },
].filter(section => section.rows.length))
// The embedded toolbar uses the same resolved authority as this dialog.
defineExpose({ canImport, openImportDialog, canRecordTransfer, openTransferDialog,
  openRules: () => { rulesDialog.value = true } })
onMounted(() => { load(); loadConnections(); livePixTimer=setInterval(()=>{ if (!document.hidden) loadLivePix() }, 60000) })
onBeforeUnmount(() => { ++generation; request.stop(); ++formatPolicySequence; clearInterval(livePixTimer) })
// List columns that leave first when space is short (see style.css).
const columnClass = { bank_account_id: 'lf-col-secondary', status: 'lf-col-detail' }
</script>
<template>
  <div class="lf-view">
    <LfPageHeader v-if="!embedded" :title="t('librefinance', 'Banks and cash')" :eyebrow="t('librefinance', 'FINANCE')"
      :description="t('librefinance', 'Review statements and reconcile movements without counting internal transfers twice.')">
      <template #actions>
        <NcButton v-if="canImport && rows.length"
          variant="primary" :disabled="busy || importing || formatPolicyLoading"
          @click="openImportDialog">
          <template #icon><NcIconSvgWrapper :path="mdiFileUploadOutline" :size="20" /></template>
          {{ t('librefinance', 'Import statement') }}
        </NcButton>
        <NcButton variant="tertiary" :aria-label="t('librefinance', 'Refresh statements')" :disabled="busy" @click="load">
          <template #icon><NcIconSvgWrapper :path="mdiRefresh" :size="20" /></template>
        </NcButton>
      </template>
    </LfPageHeader>
    <details v-if="rows.length || transfers.length" class="lf-finance-explanation">
      <summary>{{ t('librefinance', 'How does reconciliation work?') }}</summary>
      <p>{{ t('librefinance', 'Imported movements do not change the ledger balance until they are reconciled. 1. Import a CSV or OFX statement for review. 2. Find a pending movement. 3. Link it to a journal entry with the same account and amount. Review both sides of historical transfers. Real-time bank synchronization is not supported here.') }}</p>
    </details>
    <div v-if="canRecordTransfer" class="lf-form-actions">
      <NcButton id="lf-record-transfer-open" variant="secondary" :disabled="busy || transferBusy" @click="openTransferDialog">
        {{ t('librefinance', 'Record transfer') }}
      </NcButton>
    </div>
    <NcNoteCard v-if="error" type="error" role="alert">{{error}}</NcNoteCard>
    <NcNoteCard v-if="success" type="success" role="status">{{success}}</NcNoteCard>
    <section class="lf-surface">
      <LfFilterBar v-if="banks.length && filterBarShown" id="lf-bank" :search="search"
        :search-label="t('librefinance', 'Search statement')"
        :placeholder="t('librefinance', 'Search by description')"
        :filters="filterDescriptors" :searching="refreshing"
        @typing="interruptSearch" @update:search="applySearch"
        @update="updateFilter" @clear="clearFilters" />
      <div v-if="canExport" class="lf-form-actions">
        <NcButton id="lf-bank-export-ofx" variant="tertiary" type="button"
          :disabled="exporting" @click="exportDerived">{{ t('librefinance', 'Download derived OFX') }}</NcButton>
      </div>
      <template v-if="canExport">
        <NcNoteCard id="lf-bank-derived-notice" type="info">
          {{ t('librefinance', 'Derived export, not a bank original') }}
        </NcNoteCard>
        <NcCheckboxRadioSwitch id="lf-bank-require-verified" v-model="requireVerified" type="switch"
          :disabled="exporting">
          {{ t('librefinance', 'Export only when every movement has a preserved original') }}
        </NcCheckboxRadioSwitch>
        <p class="lf-dialog-help">
          {{ t('librefinance', 'The OFX file is derived from the stored evidence of the selected account and applied period. It is not an original bank statement.') }}
        </p>
        <NcNoteCard v-if="exportError" id="lf-bank-export-error" type="error" role="alert">{{ exportError }}</NcNoteCard>
      </template>
      <div v-if="banks.length && !filterBarShown" id="lf-bank-review-accounts"
        class="lf-agenda-filter-content" role="group" :aria-label="t('librefinance', 'Filter by financial account')">
        <NcButton v-for="choice in bankChoices.filter(option => Number(option.value) > 0)" :key="choice.value"
          variant="tertiary" :aria-pressed="Number(chosenAccount)===Number(choice.value)"
          @click="chosenAccount=Number(choice.value)">
          <template #icon><LfRecordLogo :record="choice.account" :size="20" /></template>
          {{choice.label}}</NcButton>
      </div>
      <details v-if="Number(chosenAccount)>0" id="lf-bank-review" class="lf-finance-explanation"
        :open="!rows.length||undefined">
        <summary>{{ t('librefinance', 'Compare the balance with the bank') }}</summary>
        <p class="lf-muted">{{ t('librefinance', 'Enter the balance shown by the bank on a date, or choose its OFX file. Nothing is changed: this only shows the difference and what explains it.') }}</p>
        <form class="lf-filter-row" @submit.prevent="runReview">
          <LfDateField id="lf-bank-review-cutoff" v-model="reviewCutoff" :label="t('librefinance', 'Cutoff')" />
          <NcFilePicker id="lf-bank-review-ofx" :disabled="reviewing" variant="secondary"
            :label="t('librefinance', 'Select {format} file', { format: 'OFX' }, { escape: false, sanitize: false })"
            :accept="['.ofx','application/x-ofx']" @pick="pickReviewOfx" />
          <span v-if="reviewOfxName" class="lf-muted">{{ reviewOfxName }}</span>
          <NcButton v-if="reviewOfxName" variant="tertiary" type="button" @click="clearReviewOfx">{{ t('librefinance', 'Remove file') }}</NcButton>
          <template v-if="!reviewOfx">
            <NcTextField id="lf-bank-review-balance" v-model="reviewBalance" inputmode="decimal"
              :placeholder="w.amountInput(0)" :error="reviewBalanceMinor===undefined"
              :label="t('librefinance', 'Statement balance')" />
            <LfDateField id="lf-bank-review-date" v-model="reviewStatementDate" :label="t('librefinance', 'Statement date')" />
            <LfDateField id="lf-bank-review-from" v-model="reviewFrom" :label="t('librefinance', 'Coverage from')" />
            <LfDateField id="lf-bank-review-through" v-model="reviewThrough" :label="t('librefinance', 'Coverage through')" />
          </template>
          <NcButton variant="secondary" type="submit" :disabled="!canReview">{{ t('librefinance', 'Review balance') }}</NcButton>
          <NcButton v-if="accountConnection" variant="secondary" type="button" data-test="bank-balance-live"
            :disabled="liveBalanceBusy || reviewing" @click="useBankBalance">{{ t('librefinance', 'Compare with the bank balance now') }}</NcButton>
        </form>
        <p v-if="liveBalance && Number(liveBalance.bankAccountId)===Number(chosenAccount)" class="lf-muted" data-test="bank-balance-note">
          {{ t('librefinance', 'Bank balance read at {when}: {amount}.', { when: formatInstant(liveBalance.asOf), amount: bankMoney(liveBalance.balanceMinor, liveBalance.currency) }) }}
          <template v-if="liveBalance.pixNotInStatementMinor">
            {{ t('librefinance', 'It already includes {amount} in Pix that are not in the statement yet.', { amount: bankMoney(liveBalance.pixNotInStatementMinor, liveBalance.currency) }) }}
          </template>
          <template v-if="liveBalance.blockedMinor">
            {{ t('librefinance', 'Blocked by the bank: {amount}.', { amount: bankMoney(liveBalance.blockedMinor, liveBalance.currency) }) }}
          </template>
        </p>
        <NcNoteCard v-if="reviewError" id="lf-bank-review-error" type="error" role="alert">{{ reviewError }}</NcNoteCard>
        <div v-if="review" id="lf-bank-review-result" role="status">
          <NcNoteCard type="info">{{ t('librefinance', 'Not certified. This read-only diagnostic never posts an adjustment.') }}</NcNoteCard>
          <dl class="lf-review-summary">
            <dt>{{ t('librefinance', 'Account') }}</dt><dd>{{ bankName(review.accountId) }} · {{ review.currency }}</dd>
            <dt>{{ t('librefinance', 'Cutoff') }}</dt><dd><time :datetime="review.cutoff">{{ formatLedgerDate(review.cutoff) }}</time></dd>
            <dt>{{ t('librefinance', 'Status') }}</dt><dd id="lf-bank-review-status">{{ reviewStatusLabel }}</dd>
            <dt>{{ t('librefinance', 'Statement balance') }}</dt><dd id="lf-bank-review-statement">{{ reviewMoney(review.statementBalanceMinor) }}</dd>
            <dt>{{ t('librefinance', 'Ledger balance') }}</dt><dd id="lf-bank-review-ledger">{{ reviewMoney(review.ledgerBalanceMinor) }}</dd>
            <dt>{{ t('librefinance', 'Statement-only evidence') }}</dt><dd>{{ reviewMoney(review.pendingStatementOnlyMinor) }}</dd>
            <dt>{{ t('librefinance', 'Ledger-only evidence') }}</dt><dd>{{ reviewMoney(review.pendingLedgerOnlyMinor) }}</dd>
            <dt>{{ t('librefinance', 'Unresolved difference') }}</dt><dd id="lf-bank-review-unresolved">{{ reviewMoney(review.unresolvedDifferenceMinor) }}</dd>
            <dt>{{ t('librefinance', 'Reconciled movements') }}</dt><dd>{{ review.matched.count }}</dd>
            <dt>{{ t('librefinance', 'Source') }}</dt>
            <dd>{{ review.statementEvidence.sha256
              ? t('librefinance', 'SHA-256 {hash}', { hash: review.statementEvidence.sha256.slice(0, 12) + '…' }, { escape: false, sanitize: false })
              : t('librefinance', 'No statement evidence supplied') }}</dd>
          </dl>
          <div v-if="review.status==='unknown'" id="lf-bank-review-reasons" class="lf-muted">
            <p>{{ t('librefinance', 'The difference is unknown:') }}</p>
            <ul>
              <li v-for="reason in reviewReasons" :key="reason.code" :data-reason="reason.code">{{ reason.text }}</li>
              <li v-if="!reviewReasons.length">{{ t('librefinance', 'The difference is unknown for a reason this version cannot describe.') }}</li>
            </ul>
          </div>
          <details v-if="review.pending.length" class="lf-finance-explanation">
            <summary>{{ t('librefinance', 'Pending evidence ({count})', { count: review.pending.length }, { escape: false, sanitize: false }) }}</summary>
            <ul>
              <li v-for="item in review.pending" :key="item.id">
                <time :datetime="item.date">{{ formatLedgerDate(item.date) }}</time> ·
                {{ item.side==='statement_only' ? t('librefinance', 'On statement only') : t('librefinance', 'In ledger only') }} ·
                {{ reviewMoney(item.amountMinor) }} · {{ t('librefinance', 'Pending') }}
                <NcButton v-if="item.kind==='bank_transaction'" variant="tertiary" @click="openReviewItem(item)">{{ t('librefinance', 'Show pending movements') }}</NcButton>
                <span v-else class="lf-muted">{{ t('librefinance', 'Journal entry #{id}', { id: item.journalId }, { escape: false, sanitize: false }) }}</span>
              </li>
            </ul>
          </details>
        </div>
      </details>
      <section v-if="Number(chosenAccount)>0 && closings && closings.closings.length" id="lf-bank-closings"
        class="lf-finance-explanation" :aria-label="t('librefinance', 'Imported reconciliation history')">
        <h3>{{ t('librefinance', 'Imported reconciliation history') }}</h3>
        <p class="lf-muted">{{ t('librefinance', 'Closings recorded by the source system, compared with the ledger balance on each closing date. Read-only: nothing is posted or matched.') }}</p>
        <table class="lf-table">
          <thead>
            <tr>
              <th scope="col">{{ t('librefinance', 'Period') }}</th>
              <th scope="col">{{ t('librefinance', 'Closing balance') }}</th>
              <th scope="col">{{ t('librefinance', 'Ledger balance') }}</th>
              <th scope="col">{{ t('librefinance', 'Difference') }}</th>
              <th scope="col">{{ t('librefinance', 'Status') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in closings.closings" :key="row.id" :data-status="row.status" :class="{ 'lf-muted': row.archived }">
              <td>
                <time v-if="row.periodFrom" :datetime="row.periodFrom">{{ formatLedgerDate(row.periodFrom) }}</time>
                <span v-if="row.periodFrom"> – </span>
                <time :datetime="row.periodThrough">{{ formatLedgerDate(row.periodThrough) }}</time>
              </td>
              <td>{{ closingMoney(row.closingMinor) }}</td>
              <td>{{ closingMoney(row.ledgerMinor) }}</td>
              <td>{{ closingMoney(row.differenceMinor) }}</td>
              <td>
                {{ closingStatus(row) }}
                <span v-if="!row.reconciled"> · {{ t('librefinance', 'Not reconciled at the source') }}</span>
                <span v-if="row.archived"> · {{ t('librefinance', 'Archived') }}</span>
              </td>
            </tr>
          </tbody>
        </table>
        <p v-if="closings.truncated" class="lf-muted">{{ t('librefinance', 'Only the first 500 closings are shown.') }}</p>
      </section>
      <p v-if="period.from || period.through" class="lf-muted">
        <span v-if="period.from">{{ t('librefinance', 'From') }}: <time :datetime="period.from">{{ formatLedgerDate(period.from) }}</time></span>
        <span v-if="period.from && period.through"> · </span>
        <span v-if="period.through">{{ t('librefinance', 'Through') }}: <time :datetime="period.through">{{ formatLedgerDate(period.through) }}</time></span>
      </p>
      <div v-if="(busy || refreshing) && !rows.length"
        class="lf-loading" role="status">
        <NcLoadingIcon :size="44" /> {{ t('librefinance', 'Loading banking data…') }}
      </div>
      <NcEmptyContent v-else-if="!banks.length"
        :name="t('librefinance', 'No bank or cash account registered')"
        :description="t('librefinance', 'Register where your money is held before importing a statement. Registration does not require connecting a bank.')">
        <template v-if="writable" #action>
          <NcButton variant="primary" @click="navigate('bankAccounts')">{{ t('librefinance', 'Register a bank or cash account') }}</NcButton>
        </template>
      </NcEmptyContent>
      <NcEmptyContent v-else-if="!rows.length"
        :name="hasFilters ? t('librefinance', 'No movements match this filter') : t('librefinance', 'No movements imported')"
        :description="t('librefinance', 'Import a CSV or OFX statement to review movements without changing the ledger balance.')">
        <template #action>
          <NcButton v-if="!hasFilters && canImport && !embedded"
            variant="primary" @click="openImportDialog">{{ t('librefinance', 'Import statement') }}</NcButton>
        </template>
      </NcEmptyContent>
      <div v-else class="lf-table-scroll">
        <table class="lf-data-table" :aria-busy="refreshing">
          <thead><tr>
            <th v-for="col in [
              {key:'booking_date',label:t('librefinance', 'Date')}, {key:'bank_account_id',label:t('librefinance', 'Account')},
              {key:'description',label:t('librefinance', 'Description')}, {key:'amount_minor',label:t('librefinance', 'Amount')},
              {key:'status',label:t('librefinance', 'State')}]" :key="col.key"
              :class="[{'lf-numeric':col.key==='amount_minor'}, columnClass[col.key]]"
              :aria-sort="localSort.ariaSort(col.key)">
              <LfSortableHeader :label="col.label" :column="col.key"
                :active-column="localSort.column.value" :direction="localSort.direction.value"
                scope="loaded" @sort="localSort.sort" />
            </th><th v-if="anyOriginal" class="lf-col-secondary">{{ t('librefinance', 'Original statement') }}</th>
            <th v-if="writable">{{ t('librefinance', 'Actions') }}</th>
          </tr></thead>
          <tbody :class="{ 'lf-refreshing': refreshing }" :inert="refreshing"><tr v-for="row in orderedRows" :key="row.id">
            <td><time :datetime="row.booking_date">{{ formatLedgerDate(row.booking_date) }}</time></td>
            <td :class="columnClass.bank_account_id"><LfAccountName :id="row.bank_account_id" :name="bankName(row.bank_account_id)" /></td>
            <td class="lf-col-wrap"><strong>{{row.description}}</strong>
              <div v-if="row.counterparty && !row.pix?.payerName">{{ row.counterparty }}</div>
              <div v-if="row.pix" class="lf-muted" :data-pix-payer="row.id">{{ row.pix.payerName
                ? t('librefinance', 'Pix from {payer}', {payer: row.pix.payerName}) : t('librefinance', 'Pix') }}</div></td>
            <td class="lf-numeric"><strong :class="Number(row.amount_minor)<0?'lf-amount-out':'lf-amount-in'">{{money(row.amount_minor, row)}}</strong></td>
            <td :class="columnClass.status"><span :class="row.status==='matched'?'lf-state lf-state-good':'lf-state lf-state-warning'">
              {{row.status==='matched'?t('librefinance', 'Reviewed'):t('librefinance', 'Pending review')}}</span></td>
            <td v-if="anyOriginal" class="lf-bank-original lf-col-secondary" :data-source-status="row.source_status">
              <!-- Only a file that should be there and is not deserves attention. -->
              <span :class="row.source_status==='preserved' && originalOf(row)?.evidenceStatus==='unavailable'?'lf-state lf-state-warning':'lf-muted'">
                {{row.source_status!=='preserved'?t('librefinance', 'Original not preserved')
                  :originalOf(row)?.evidenceStatus==='unavailable'?t('librefinance', 'Original unavailable')
                  :t('librefinance', 'Original preserved')}}</span>
              <template v-if="originalOf(row)">
                <span v-if="originalOf(row).kind==='correction'" class="lf-muted"> · {{ t('librefinance', 'Correction') }}</span>
                <br v-if="originalOf(row).sha256"><small v-if="originalOf(row).sha256" class="lf-muted" :title="originalOf(row).sha256">{{ t('librefinance', 'SHA-256 {hash}', { hash: originalOf(row).sha256.slice(0, 12) + '…' }, { escape: false, sanitize: false }) }}</small>
              </template>
            </td>
            <td v-if="writable"><NcButton v-if="row.status==='pending'"
              variant="tertiary" :aria-label="t('librefinance', 'Review movement {id}', { id: row.id }, { escape: false, sanitize: false })"
              @click="chooseReconciliation(row)">
              <template #icon><NcIconSvgWrapper :path="mdiLinkVariant" :size="20" /></template>
              {{ t('librefinance', 'Review') }}
            </NcButton>
            <ReconciliationSuggestions v-else-if="row.status==='matched'" matched
              :transaction-id="Number(row.id)" :disabled="busy" @release="openRelease(row)" /></td>
          </tr></tbody>
        </table>
      </div>
      <div v-if="transfers.length" class="lf-transfer-history">
        <details v-for="section in transferSections" :key="section.key"
          :id="'lf-transfers-' + section.key" :data-transfer-origin="section.key"
          class="lf-finance-explanation" :open="section.key === 'native' || undefined">
          <summary v-if="section.key === 'native'">{{ t('librefinance', 'Recorded transfers, posted and not reconciled ({count})', { count: transferCursor ? section.rows.length + '+' : section.rows.length }, { escape: false, sanitize: false }) }}</summary>
          <summary v-else>{{ t('librefinance', 'Imported historical transfers awaiting review ({count})', { count: transferCursor ? section.rows.length + '+' : section.rows.length }, { escape: false, sanitize: false }) }}</summary>
          <p v-if="section.key === 'native'" class="lf-muted">{{ t('librefinance', 'These transfers were recorded here and posted to the ledger as one balanced entry. They are not reconciled: no statement movement is linked. No bank was contacted.') }}</p>
          <p v-else class="lf-muted">{{ t('librefinance', 'Review both sides in the statements. Transfers between your own accounts do not represent income or expenses.') }}</p>
          <div class="lf-table-scroll"><table class="lf-data-table">
            <caption class="lf-visually-hidden">{{ section.key === 'native' ? t('librefinance', 'Recorded transfers') : t('librefinance', 'Imported historical transfers') }}</caption>
            <thead><tr>
              <th v-for="col in [
                {key:'booking_date',label:t('librefinance', 'Date')}, {key:'fromAccountId',label:t('librefinance', 'Source account')},
                {key:'toAccountId',label:t('librefinance', 'Destination account')}, {key:'amount_minor',label:t('librefinance', 'Amount')}]"
                :key="col.key" :class="{'lf-numeric':col.key==='amount_minor'}"
                :aria-sort="transferSort.ariaSort(col.key)">
                <LfSortableHeader :label="col.label" :column="col.key"
                  :active-column="transferSort.column.value" :direction="transferSort.direction.value"
                  scope="loaded" @sort="transferSort.sort" />
              </th><th>{{ t('librefinance', 'Status') }}</th>
            </tr></thead>
            <tbody><tr v-for="item in section.rows" :key="item.id" :data-transfer-status="item.status">
              <td><time :datetime="item.bookingDate">{{ formatLedgerDate(item.bookingDate) }}</time></td><td>{{bankName(item.fromAccountId)}}</td>
              <td>{{bankName(item.toAccountId)}}</td>
              <td class="lf-numeric">{{money(item.amountMinor, item)}}</td>
              <td v-if="section.key === 'native'"><span class="lf-state lf-state-info">{{ t('librefinance', 'Posted, not reconciled') }}</span>
                <small v-if="item.journalId" class="lf-muted"> · {{ t('librefinance', 'Entry #{id}', { id: item.journalId }, { escape: false, sanitize: false }) }}</small></td>
              <td v-else><span class="lf-state lf-state-warning">{{ t('librefinance', 'Awaiting review') }}</span></td>
            </tr></tbody>
          </table></div>
        </details>
        <NcButton v-if="transferCursor" :disabled="busy" @click="moreTransfers">
          {{ t('librefinance', 'Load more transfers') }}
        </NcButton>
      </div>
      <p v-if="localSort.column.value && next" class="lf-muted">
        {{ t('librefinance', 'Sorting applies only to loaded movements.') }}</p>
      <div v-if="next" class="lf-table-footer">
        <NcButton :disabled="busy" @click="more">{{ t('librefinance', 'Load more movements') }}</NcButton>
      </div>
    </section>
    <section v-if="showConnections" id="lf-bank-connections" class="lf-surface">
      <h2>{{ t('librefinance', 'Bank connections') }}</h2>
      <p class="lf-muted">{{ t('librefinance', 'A connected account brings its statement when you update it, or by itself if automatic updates are on. The movements still wait for your review here, and no payment is made through this connection. Bank access is configured by the administrator.') }}</p>
      <NcNoteCard v-if="connectionError" type="error" role="alert">{{ connectionError }}</NcNoteCard>
      <details v-if="canManageConnections && providerChoices.length" id="lf-connection-new" class="lf-finance-explanation">
      <summary>{{ t('librefinance', 'New connection') }}</summary>
      <form class="lf-dialog-form" @submit.prevent="addConnection">
        <LfSelect id="lf-connection-provider" v-model="connectionProvider" :label="t('librefinance', 'Provider')"
          :options="[{value:'',label:t('librefinance', 'Select a provider')},...providerChoices]" :disabled="connectionBusy" />
        <LfSelect id="lf-connection-account" v-model="connectionAccount" :label="t('librefinance', 'Bank account')"
          :options="[{value:0,label:t('librefinance', 'Select an account')},...importChoices]" :disabled="connectionBusy" />
        <NcTextField id="lf-connection-provider-account" v-model="connectionProviderAccount" inputmode="numeric"
          maxlength="20" :label="t('librefinance', 'Provider account binding (optional)')"
          :helper-text="t('librefinance', 'Digits only. This is an operator authorization, not a verification of ownership. It cannot be changed later: revoke and create a new connection instead.')"
          :error="!providerAccountValid" :disabled="connectionBusy" />
        <NcButton id="lf-connection-create" type="submit" variant="primary" :disabled="!canCreateConnection">
          {{ t('librefinance', 'Create connection') }}
        </NcButton>
      </form>
      </details>
      <NcEmptyContent v-if="!connections.length" :name="t('librefinance', 'No bank connections')"
        :description="t('librefinance', 'Create a connection to prepare a provider app for future automatic statements.')" />
      <div v-else class="lf-table-scroll">
        <table class="lf-data-table">
          <thead><tr>
            <th>{{ t('librefinance', 'Provider') }}</th><th>{{ t('librefinance', 'Account') }}</th>
            <th>{{ t('librefinance', 'Status') }}</th><th>{{ t('librefinance', 'Updated by') }}</th>
            <th v-if="canManageConnections">{{ t('librefinance', 'Actions') }}</th>
          </tr></thead>
          <tbody><tr v-for="connection in connections" :key="connection.id" :data-connection="connection.id">
            <td>{{ connection.providerId }}</td>
            <td><LfAccountName :id="connection.bankAccountId" :name="bankName(connection.bankAccountId)" /> · {{ connection.currency }}
              <div class="lf-muted" :data-provider-account="connection.id">{{ connection.providerAccountBound
                ? t('librefinance', 'Authorized provider account: {mask}', {mask:connection.providerAccountMask})
                : t('librefinance', 'No provider account binding') }}</div>
              <NcButton v-if="connection.status==='active'" variant="tertiary" :data-pix-open="connection.id"
                @click="pixConnection=connection">{{ t('librefinance', 'Pix received') }}</NcButton>
              <div v-if="livePixSummary(connection.id)" class="lf-muted" :data-pix-pending="connection.id">{{ livePixSummary(connection.id) }}</div></td>
            <td><span class="lf-state" :data-status="connection.status">{{ connectionStatusLabel(connection.status) }}</span>
              <div class="lf-muted" :data-sync-status="connection.id">{{ syncSummary(connection.id) }}</div>
              <div v-if="syncHasMore[connection.id]" class="lf-muted" :data-sync-more="connection.id">{{ t('librefinance', 'More history remains to be synchronized.') }}</div></td>
            <td>{{ connection.updatedBy }}</td>
            <td v-if="canManageConnections">
              <NcButton v-if="connection.status==='active'" variant="tertiary" :disabled="connectionBusy"
                @click="changeConnection(connection,'pause')">{{ t('librefinance', 'Pause') }}</NcButton>
              <NcButton v-if="connection.status==='active'" variant="tertiary" :disabled="connectionBusy"
                :data-sync-run="connection.id"
                @click="synchronizeConnection(connection)">{{ syncHasMore[connection.id] ? t('librefinance', 'Continue synchronization') : t('librefinance', 'Synchronize') }}</NcButton>
              <NcButton v-if="connection.status!=='revoked'" variant="tertiary" :disabled="connectionBusy"
                :data-auto-sync="connection.id"
                @click="toggleAutoSync(connection)">{{ connection.autoSync ? t('librefinance', 'Disable automatic synchronization') : t('librefinance', 'Enable automatic synchronization') }}</NcButton>
              <NcButton v-if="connection.status==='paused'" variant="tertiary" :disabled="connectionBusy"
                @click="changeConnection(connection,'resume')">{{ t('librefinance', 'Resume') }}</NcButton>
              <NcButton v-if="connection.status!=='revoked'" variant="tertiary" :disabled="connectionBusy"
                @click="changeConnection(connection,'revoke')">{{ t('librefinance', 'Revoke') }}</NcButton>
            </td>
          </tr></tbody>
        </table>
      </div>
      <div v-if="connectionCursor" class="lf-table-footer">
        <NcButton :disabled="connectionBusy" @click="moreConnections">{{ t('librefinance', 'Load more connections') }}</NcButton>
      </div>
    </section>
    <NcDialog size="normal" content-classes="lf-finance-dialog-content" :open="importDialog" :name="t('librefinance', 'Import bank statement')"
      @update:open="!$event && !importing && closeImportDialog()">
      <form class="lf-dialog-form" @submit.prevent="reviewStatementImport">
        <p v-if="!importPreview">{{ t('librefinance', 'Import movements for review. The file will be analyzed and no journal entries will be created automatically.') }}</p>
        <NcNoteCard v-if="importError" type="error" role="alert">{{ importError }}</NcNoteCard>
        <LfSelect id="lf-import-bank" v-model="importAccount" :label="t('librefinance', 'Destination account')"
          :options="importChoices" :disabled="busy || importing" />
        <LfSelect id="lf-import-format" v-model="importFormat" :label="t('librefinance', 'Statement format')"
          :options="formatChoices" :disabled="busy || importing || formatPolicyLoading" />
        <NcFilePicker :key="importFormat" :disabled="busy || importing || !allowedFormats.includes(importFormat)"
          :label="t('librefinance', 'Select {format} file', { format: importFormat.toUpperCase() }, { escape: false, sanitize: false })" variant="secondary"
          :accept="importFormat === 'ofx' ? ['.ofx','application/x-ofx'] : ['.csv','text/csv']"
          @pick="pickFile" />
        <p class="lf-muted">{{statementFile?.name || t('librefinance', 'No file selected')}}</p>
        <template v-if="!importPreview">
          <details v-if="importFormat === 'csv'" class="lf-finance-explanation">
            <summary>{{ t('librefinance', 'Expected CSV format') }}</summary>
            <p>{{ t('librefinance', 'Use the columns {columns} in this order. Example: {example}. Use a decimal point and a negative sign for outflows. The limit is 256 KiB per file.', {
              columns: 'id,date,amount,description',
              example: 'mov-001,2026-11-20,-25.90,' + csvDescription(t('librefinance', 'Test payment')),
            }, { escape: false, sanitize: false }) }}</p>
            <NcButton variant="tertiary" :href="csvExample" download="exemplo-extrato.csv">
              {{ t('librefinance', 'Download CSV example') }}
            </NcButton>
          </details>
          <p v-else class="lf-muted">{{ t('librefinance', 'Use an OFX bank statement with FITID identifiers, movement dates and amounts. Limit: 256 KiB.') }}</p>
        </template>
        <StatementImportPreview v-if="importPreview" :preview="importPreview" />
        <div class="lf-form-actions">
          <NcButton variant="tertiary" type="button" :disabled="importing" @click="closeImportDialog">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton :variant="canConfirmImport ? 'secondary' : 'primary'" type="submit"
            :disabled="busy || importing || previewing || !importAllowed || !statementFile">
            {{ previewing ? t('librefinance', 'Reviewing statement…') : t('librefinance', 'Preview statement') }}
          </NcButton>
          <NcButton v-if="importPreview?.ready" variant="primary" type="button"
            :disabled="busy || !canConfirmImport" @click="importStatement">
            {{ t('librefinance', 'Confirm import') }}
          </NcButton>
        </div>
      </form>
    </NcDialog>
    <NcDialog size="normal" content-classes="lf-finance-dialog-content" :open="transferDialog"
      :name="t('librefinance', 'Record transfer')" @update:open="!$event && closeTransferDialog()">
      <form id="lf-transfer-form" class="lf-dialog-form" @submit.prevent="recordTransfer">
        <p>{{ t('librefinance', 'Record a transfer between two of your own accounts that has already happened. This only writes a balanced ledger entry here: no bank is contacted, no money is moved and nothing is marked as reconciled.') }}</p>
        <NcNoteCard v-if="transferError" type="error" role="alert">{{ transferError }}</NcNoteCard>
        <NcNoteCard v-if="transferPending" id="lf-transfer-pending" type="warning" role="status">
          {{ t('librefinance', 'The previous attempt of this transfer has an unknown result. Confirm it unchanged to retry safely: it is never recorded twice.') }}
          <NcButton id="lf-transfer-distinct" variant="tertiary" type="button" :disabled="transferBusy" @click="startDistinctTransfer">
            {{ t('librefinance', 'Start a different transfer') }}
          </NcButton>
        </NcNoteCard>
        <LfSelect id="lf-transfer-from" v-model="transferFrom" :label="t('librefinance', 'Source account')"
          :options="[{value:0,label:t('librefinance', 'Select an account')},...importChoices]" :disabled="transferBusy" />
        <LfSelect id="lf-transfer-to" v-model="transferTo" :label="t('librefinance', 'Destination account')"
          :options="[{value:0,label:t('librefinance', 'Select an account')},...importChoices]" :disabled="transferBusy" />
        <LfDateField id="lf-transfer-date" v-model="transferDate" :label="t('librefinance', 'Date')" />
        <NcTextField id="lf-transfer-amount" v-model="transferAmount" inputmode="decimal"
          :label="t('librefinance', 'Amount')" :error="Boolean(transferProblem)"
          :helper-text="transferProblem || t('librefinance', 'Exact amount, for example 150.00')" :disabled="transferBusy" />
        <NcTextField id="lf-transfer-description" v-model="transferDescription" maxlength="255"
          :label="t('librefinance', 'Description')" :disabled="transferBusy" />
        <div id="lf-transfer-preview" class="lf-dialog-summary" role="status" aria-live="polite">
          <template v-if="transferFromAccount && transferToAccount && transferAmountMinor !== null && !transferProblem">
            <strong>{{ t('librefinance', 'Preview') }}</strong>
            <p>{{ t('librefinance', 'From {from} to {to}: {amount} on {date}', {
              from: transferFromAccount.name, to: transferToAccount.name,
              amount: money(transferAmountMinor, transferFromAccount), date: formatLedgerDate(transferDate),
            }, { escape: false, sanitize: false }) }}</p>
            <p class="lf-muted">{{ t('librefinance', '{to} will be debited and {from} credited by the same amount.', {
              from: transferFromAccount.name, to: transferToAccount.name,
            }, { escape: false, sanitize: false }) }}</p>
          </template>
          <p v-else class="lf-muted">{{ t('librefinance', 'Choose both accounts and enter an amount to preview the transfer.') }}</p>
        </div>
        <NcCheckboxRadioSwitch id="lf-transfer-confirm" v-model="transferConfirmed" :disabled="transferBusy">
          {{ t('librefinance', 'I confirm this transfer already happened and should be recorded in the ledger.') }}
        </NcCheckboxRadioSwitch>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" type="button" :disabled="transferBusy" @click="closeTransferDialog">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton id="lf-transfer-submit" variant="primary" type="submit" :disabled="transferBusy || !transferReady">
            {{ transferBusy ? t('librefinance', 'Recording…') : t('librefinance', 'Confirm and record') }}
          </NcButton>
        </div>
      </form>
    </NcDialog>
    <NcDialog size="normal" content-classes="lf-finance-dialog-content" :open="Boolean(reconcile)" :name="t('librefinance', 'Review movement')"
      :no-close="recordingBusy" @update:open="!$event && closeReconciliation()">
      <div v-if="reconcile && recording" class="lf-dialog-form">
        <div class="lf-dialog-summary">
          <strong>{{ reconcile.description }}</strong>
          <span v-if="reconcile.counterparty">{{ reconcile.counterparty }}</span>
          <p>{{ formatLedgerDate(reconcile.booking_date) }} · {{ bankName(reconcile.bank_account_id) }} · <strong :class="Number(reconcile.amount_minor) >= 0 ? 'lf-amount-in' : 'lf-amount-out'">{{ money(reconcile.amount_minor, reconcile) }}</strong></p>
        </div>
        <StatementRecordPanel :key="activeId + ':' + reconcile.id" :line="{ id: Number(reconcile.id),
          accountId: Number(reconcile.bank_account_id), amountMinor: Number(reconcile.amount_minor),
          date: reconcile.booking_date, description: reconcile.description, counterparty: reconcile.counterparty || '' }"
          @step="value => { recordingStep = value }" @busy="value => { recordingBusy = value }" @recorded="statementRecorded" />
        <div v-if="!recordingStep" class="lf-form-actions">
          <NcButton variant="tertiary" @click="recording = false">{{ t('librefinance', 'Choose an existing entry') }}</NcButton>
        </div>
      </div>
      <form v-else class="lf-dialog-form" @submit.prevent="match">
        <p>{{ t('librefinance', 'Review the selected movement before linking it to a journal entry. This step does not record new income or expenses.') }}</p>
        <NcNoteCard v-if="reconciliationError" type="error" role="alert">{{ reconciliationError }}</NcNoteCard>
        <div v-if="reconcile" class="lf-dialog-summary">
          <strong>{{ reconcile.description }}</strong>
          <span v-if="reconcile.counterparty">{{ reconcile.counterparty }}</span>
          <div class="lf-reconciliation-details">
            <span>{{ t('librefinance', 'Date') }}</span><strong><time :datetime="reconcile.booking_date">{{ formatLedgerDate(reconcile.booking_date) }}</time></strong>
            <span>{{ t('librefinance', 'Financial account') }}</span><strong><LfAccountName :id="reconcile.bank_account_id" :name="bankName(reconcile.bank_account_id)" /></strong>
            <span>{{ t('librefinance', 'Movement') }}</span><strong>{{ Number(reconcile.amount_minor) >= 0 ? t('librefinance', 'Inflow') : t('librefinance', 'Outflow') }}</strong>
            <span>{{ t('librefinance', 'Statement amount') }}</span><strong :class="Number(reconcile.amount_minor) >= 0 ? 'lf-amount-in' : 'lf-amount-out'">{{ money(reconcile.amount_minor, reconcile) }}</strong>
          </div>
          <small>{{ t('librefinance', 'In review. The corresponding journal entry must use the same account and amount.') }}</small>
        </div>
        <ReconciliationSuggestions v-if="reconcile" :key="activeId + ':' + reconcile.id"
          :transaction-id="Number(reconcile.id)" :disabled="busy" batchable
          @choose="chooseSuggestedJournal" @invalidate="clearSuggestedJournal" @queue="queueBatch" />
        <LfSelect id="lf-bank-journal" v-model="journalId"
          :label="t('librefinance', 'Select a posted journal entry')" :options="journalCandidates"
          :placeholder="t('librefinance', 'Select by date and description')" />
        <NcNoteCard v-if="journalCandidates.length===0" type="info">
          {{ t('librefinance', 'No entry with this account and amount was found among loaded records. Search for suggestions above or older entries; if it is not recorded yet, record it now.') }}
        </NcNoteCard>
        <NcButton v-if="nextBeforeId" variant="tertiary" :disabled="busy"
          @click="loadMoreJournals">{{ t('librefinance', 'Search older journal entries') }}</NcButton>
        <NcButton v-if="writable" variant="secondary" :disabled="busy" @click="recording = true">
          {{ t('librefinance', 'Not recorded yet? Record it now') }}</NcButton>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="closeReconciliation">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton variant="primary" type="submit"
            :disabled="busy||!journalCandidates.some(j=>j.value===Number(journalId))">
            {{ t('librefinance', 'Confirm reconciliation') }}
          </NcButton>
        </div>
      </form>
    </NcDialog>
    <PixReceivedDialog :open="Boolean(pixConnection)" :space-id="Number(activeId)"
      :connection-id="pixConnection ? pixConnection.id : 0"
      :account-name="pixConnection ? bankName(pixConnection.bankAccountId) : ''"
      :can-refund="canManageConnections" @close="pixConnection=null"
      @live="result=>{ if (pixConnection) onLivePix(pixConnection.id, result) }" />
    <BankMatchReleaseDialog :open="Boolean(releaseRow)" :space-id="Number(activeId)"
      :transaction-id="Number(releaseRow?.id ?? 0)"
      :expected-journal-id="Number(releaseRow?.matched_journal_id ?? 0)" :description="releaseRow?.description ?? ''"
      @close="closeRelease" @released="matchReleased" />
    <div v-if="batch.length && !batchOpen" class="lf-batch-pending" data-test="batch-pending">
      <NcButton variant="secondary" type="button" @click="batchOpen = true">
        {{ t('librefinance', 'Review batch ({count})', { count: batch.length }) }}
      </NcButton>
    </div>
    <NcDialog size="normal" content-classes="lf-finance-dialog-content" :open="batchOpen"
      :name="t('librefinance', 'Confirm reconciliation batch')" @update:open="!$event && closeBatch()">
      <form class="lf-dialog-form" data-test="batch-dialog" @submit.prevent="confirmBatch">
        <p>{{ t('librefinance', 'Review each pair before confirming. Each pair is confirmed independently; a failed pair stays unchanged. Nothing is posted or paid, and no existing link is released.') }}</p>
        <NcNoteCard v-if="batchError" type="error" role="alert">{{ batchError }}</NcNoteCard>
        <ul class="lf-batch-list">
          <li v-for="item in batch" :key="item.transactionId" :data-transaction-id="item.transactionId">
            <strong>{{ item.description }}</strong>
            <span>{{ money(item.amountMinor, item.row) }}</span>
            <span class="lf-muted">{{ item.journalLabel }}</span>
            <span v-if="batchResults" class="lf-batch-outcome" role="status"
              :data-outcome="batchResults.find(r => r.transactionId === item.transactionId)?.outcome">
              {{ outcomeLabel(batchResults.find(r => r.transactionId === item.transactionId)?.outcome) }}
            </span>
            <NcButton v-else variant="tertiary" type="button" :disabled="batchBusy" @click="removeFromBatch(item.transactionId)">
              {{ t('librefinance', 'Remove') }}
            </NcButton>
          </li>
        </ul>
        <div class="lf-form-actions">
          <NcButton v-if="!batchResults" variant="tertiary" type="button" :disabled="batchBusy" @click="closeBatch">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton v-if="!batchResults" variant="primary" type="submit" :disabled="batchBusy || busy || batch.length === 0">
            {{ t('librefinance', 'Confirm {count} reconciliations', { count: batch.length }) }}
          </NcButton>
          <NcButton v-else variant="primary" type="button" @click="finishBatch">{{ t('librefinance', 'Done') }}</NcButton>
        </div>
      </form>
    </NcDialog>
    <BankRulesDialog :open="rulesDialog" @close="rulesDialog = false" />
  </div>
</template>
