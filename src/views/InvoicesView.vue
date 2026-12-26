<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import { mdiPlus, mdiFileDocumentOutline, mdiInformationOutline, mdiPencil, mdiContentCopy, mdiDelete,
  mdiSwapVertical, mdiCheckCircleOutline, mdiCalendarRange, mdiCalendarClock, mdiAccountOutline, mdiShapeOutline,
  mdiCashMultiple } from '@mdi/js'
import LfPageHeader from '../components/LfPageHeader.vue'
import { useListTable } from '../composables/useListTable.js'
import LfDataTable from '../components/LfDataTable.vue'
import LfSelect from '../components/LfSelect.vue'
import LfContactSelect from '../components/LfContactSelect.vue'
import CustomFieldsPanel from '../components/CustomFieldsPanel.vue'
import LfDateField from '../components/LfDateField.vue'
import CashPaymentDialog from '../components/CashPaymentDialog.vue'
import { accrualReason } from '../accruals.js'
import InvoiceChargeDialog from '../components/InvoiceChargeDialog.vue'
import InvoicePaymentReversals from '../components/InvoicePaymentReversals.vue'
import InvoiceDuplicateCandidates from '../components/InvoiceDuplicateCandidates.vue'
import InvoicePartySnapshot from '../components/InvoicePartySnapshot.vue'
import InvoiceRecurrence from '../components/InvoiceRecurrence.vue'
import InvoiceLinesEditor from '../components/InvoiceLinesEditor.vue'
import LfCategory from '../components/LfCategory.vue'
import LfContactName from '../components/LfContactName.vue'
import InvoiceTaxComponents from '../components/InvoiceTaxComponents.vue'
import EvidenceLinkPanel from '../components/EvidenceLinkPanel.vue'
import LfCustomFieldValues from '../components/LfCustomFieldValues.vue'
import { buildInvoiceLinePayload, cancelInvoice, createAllocationAttempts, financeApi, financeError, invoiceSourceEvidence, normalizeInvoiceLine } from '../services/api.js'
import { formatMinorUnits, ledgerLocale, parseContextMoney, parseMinorUnits, resolveMoneyContext } from '../money.js'
import { newDocumentAttribution } from '../invoiceLines.js'
const newLine = () => ({ description: '', quantity: 1, price: '', taxRuleId: 0,
  components: false, discount: '', taxRuleIds: [], persisted: null, attributedContactId: 0 })
// Exact minor-unit discount at the workspace scale; empty and zero are zero.
function discountPrecision() {
  const context = resolveMoneyContext(w.space.value)
  if (!context) throw new Error(t('librefinance', 'Amount outside the permitted limits.'))
  return context.precision
}
const linePayloadOptions = {
  // A zero unit price is valid for the server; postings stay positive-only.
  parsePrice: price => parseContextMoney(price, w.space.value, [], { allowZero: true }),
  parseDiscount: value => {
    try { return parseMinorUnits(value, discountPrecision()) } catch (cause) {
      throw Object.assign(cause instanceof Error ? cause : new Error(), { code: 'invalid_amount' })
    }
  },
}
import { businessToday, formatLedgerDate } from '../date.js'
import { useUrlFilters } from '../composables/useUrlFilters.js'
import { isoDate, oneOf, positiveId, text } from '../urlFilters.js'
import LfFilterBar from '../components/LfFilterBar.vue'
import { categoryOptions } from '../categories.js'
import { amountParser, categoryFilterOptions, contactFilterOptions } from '../listFilterOptions.js'
import { AMOUNT_OPERATORS, PERIOD_OPERATORS, exclusionList, exclusionParam, negatedFromList } from '../filterOperators.js'
const taxRatePlaceholder = new Intl.NumberFormat(ledgerLocale(), { minimumFractionDigits: 2 }).format(0)
const percentDisplay = value => new Intl.NumberFormat(ledgerLocale(), { style: 'percent', minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(Number(value)/10000)
const props = defineProps({
  section: { type: String, default: 'invoices' },
  embedded: { type: Boolean, default: false },
})
const w=inject('lfWorkspace')
const amountPlaceholder = computed(() => w.amountInput(0))
const flow=inject('lfFlowContext',null)
const documentKind=inject('lfInvoiceKind',ref('invoice'))
const invoiceFilter=inject('lfInvoiceFilter',ref(documentKind.value))
const filterAvailable=inject('lfInvoiceFilterAvailable',ref(false))
const creationKind=ref('invoice')
const creationStep=ref('choose')
const duplicateDateValid=ref(true)
const navigate=inject('lfNavigate',()=>{})
const focusedInvoice=inject('lfFocusedInvoice',ref(null))
const focusedObligation=inject('lfFocusedObligation',ref(null))
const isPurchase=computed(()=>(chosen.value?.kind || creationKind.value)==='bill')
// Status words of the source system; unknown ones are shown as they came.
const sourceStatusLabel = status => ({
  paid: t('librefinance', 'Paid'),
  partial: t('librefinance', 'Partially paid'),
  cancelled: t('librefinance', 'Cancelled'),
  draft: t('librefinance', 'Draft'),
})[String(status).toLowerCase()] || status
function commercialStatus(status, kind = chosen.value?.kind || creationKind.value) {
  const purchase = kind === 'bill'
  return ({
    draft: t('librefinance', 'Draft'),
    issued: purchase?t('librefinance', 'Confirmed purchase'):t('librefinance', 'Confirmed sale'),
    partially_paid: purchase?t('librefinance', 'Partial payment'):t('librefinance', 'Partial receipt'),
    paid: t('librefinance', 'Paid'),
    removed: t('librefinance', 'Removed'),
    cancelled: t('librefinance', 'Cancelled (commercial)'),
    archived: t('librefinance', 'Archived (deleted in the source)'),
  })[status] || status
}
const canReadObligations=computed(()=>w.modulesLoadedFor.value===Number(w.activeId.value)
  &&w.modules.value.some(item=>item.id==='librefinance_obligations'&&item.enabled))
const { activeId, contacts, otherContacts, contactsSince, loadOtherContacts, accounts, journals, nextBeforeId, loadMore, money, writable, manager }=w
const current='librefinance_invoicing'
const today=businessToday()
// Which list columns are cut or leave first when space is short (see style.css).
const columnClass={kind:'lf-col-secondary',status:'lf-col-secondary',paid_minor:'lf-col-extra',
  category:'lf-col-clip lf-col-category lf-col-detail'}
// The list is paginated, so each sortable column sorts on the server (key -> order name).
const serverOrder={number:'number',kind:'kind',status:'status',contact:'contact',category:'category',
  issue_on:'issue',due_on:'due',total_minor:'total',paid_minor:'paid'}
const tableColumns=[
  {key:'number',label:t('librefinance', 'Number'),sortable:true,required:true,class:'lf-code'},
  {key:'kind',label:t('librefinance', 'Type'),sortable:true,class:columnClass.kind},
  {key:'contact',label:t('librefinance', 'Customer or supplier'),sortable:true,hidden:true,class:'lf-col-clip lf-col-contact lf-col-secondary'},
  {key:'status',label:t('librefinance', 'Status'),sortable:true,class:columnClass.status},
  {key:'issue_on',label:t('librefinance', 'Issue date'),sortable:true,firstDirection:'desc',hidden:true},
  {key:'due_on',label:t('librefinance', 'Due date'),sortable:true,firstDirection:'desc'},
  {key:'total_minor',label:t('librefinance', 'Total'),sortable:true,firstDirection:'desc',required:true,class:'lf-numeric'},
  {key:'paid_minor',label:t('librefinance', 'Settled'),sortable:true,firstDirection:'desc',class:'lf-numeric '+columnClass.paid_minor},
  {key:'category',label:t('librefinance', 'Category'),sortable:true,class:columnClass.category},
]
const tab=computed(() => props.section === 'taxes' ? 'taxes' : 'invoices')
const invoices=ref([])
const invoiceStatus=ref('')
const invoiceStatuses=[
  {value:'',label:t('librefinance', 'All statuses')},
  {value:'draft',label:t('librefinance', 'Draft')},
  {value:'issued',label:t('librefinance', 'Confirmed sale')+' / '+t('librefinance', 'Confirmed purchase')},
  {value:'partially_paid',label:t('librefinance', 'Partial')},
  {value:'paid',label:t('librefinance', 'Paid')},
  {value:'cancelled',label:t('librefinance', 'Cancelled (commercial)')},
  {value:'archived',label:t('librefinance', 'Archived (deleted in the source)')},
]
const noRange={from:'',through:''}
const issuePeriod=ref({...noRange})
const duePeriod=ref({...noRange})
const invoiceSearch=ref('')
const contactFilter=ref(0)
const categoryFilter=ref(0)
const amountRange=ref({min:0,max:0})
// Choice filters inverted to "is not".
const negatable=['contact','category']
const negated=ref(negatedFromList('',negatable))
const exclude=computed(()=>exclusionParam(negated.value,
  {contact:contactFilter.value,category:categoryFilter.value},amountRange.value))
const hasFilters=computed(() => !!invoiceStatus.value || !!invoiceSearch.value
  || !!issuePeriod.value.from || !!issuePeriod.value.through || !!duePeriod.value.from || !!duePeriod.value.through
  || !!contactFilter.value || !!categoryFilter.value || !!amountRange.value.min || !!amountRange.value.max)
const hasOtherDocs=ref(false)
const hasListedInvoices=ref(false)
const showInvoiceFilters=computed(() => invoices.value.length > 0 || !!invoiceNext.value
  || hasOtherDocs.value || hasListedInvoices.value || hasFilters.value
  || (urlFiltersOwner && invoiceFilter.value !== 'all'))
// The workspace loads its first page of contacts; an applied contact past it needs the rest.
watch(contactFilter,id=>{
  const known=[...contacts.value,...otherContacts.value].some(c=>Number(c.id)===Number(id))
  if(Number(id)&&!known)loadOtherContacts()
},{immediate:true})
const invoiceUrlOwner=inject('lfInvoiceUrlFilters',false)
const table=useListTable('invoices',tableColumns,{sortKey:'due_on',sortDirection:'desc',
  spaceId:()=>invoiceUrlOwner?w.activeId.value:0})
const order=computed(()=>(serverOrder[table.sortKey.value]||'due')+'_'+table.sortDirection.value)
// Document classification: only leaf categories (without subcategories) of the document's nature.
const categoryRecords=w.categoryRecords
function lineTaxLabel(line){
  const snapshot=line.tax_snapshot
  if(snapshot?.label)return snapshot.label
  const rules=Array.isArray(snapshot?.rules)?snapshot.rules.map(rule=>rule.label||rule.code).filter(Boolean):[]
  return rules.length?rules.join(', '):'—'
}
const chosenHasTaxes=computed(()=>chosenLines.value.some(line=>lineTaxLabel(line)!=='—'))
const chosenCategoryId=ref(0)
const categorySaving=ref(false)
const categoryProblem=ref('')
// The category is shown once: as the editable field when the user may change it.
const categoryEditable=computed(()=>Boolean(writable.value&&chosen.value&&!['removed','archived'].includes(chosen.value.status)))
const chosenCategoryOptions=computed(()=>{
  if(!chosen.value)return []
  const kind=chosen.value.kind==='invoice'?'income':'expense'
  const parents=new Set(categoryRecords.value.filter(c=>c.parent_id!==null).map(c=>c.parent_id))
  const stored=chosen.value.category_id??null
  return [{value:0,label:t('librefinance', 'No category')},
    // A historical document may keep its imported parent category: show it, but only leaves can be chosen anew.
    ...categoryOptions(categoryRecords.value,c=>c.id===stored||(c.kind===kind&&!parents.has(c.id)&&c.active)),
    ...(stored!==null&&!categoryRecords.value.some(c=>c.id===stored)?[{value:stored,label:'#'+stored}]:[])]
})
// The dialog ignores Escape inside a text input, and focus lands on the category selector when a
// detail action removes the focused button: a closed selector lets Escape close the details as usual.
function categoryEscape(event){
  if(event.target?.getAttribute?.('aria-expanded')==='true')return
  closeDetails(false)
}
async function saveCategory(){
  if(!chosen.value||categorySaving.value)return
  const id=chosen.value.id
  const spaceId=Number(activeId.value)
  categorySaving.value=true
  categoryProblem.value=''
  try{
    await financeApi(current,spaceId,'/invoices/'+id+'/category','PUT',
      {categoryId:Number(chosenCategoryId.value)||null,expectedVersion:Number(chosen.value.version)})
    if(spaceId===Number(activeId.value)&&chosen.value?.id===id)await showInvoice(id,true)
  }catch(e){
    const code=e?.response?.data?.error
    categoryProblem.value=code==='category_not_leaf'
      ?t('librefinance', 'Choose a category without subcategories.')
      :code==='invoice_concurrent_change'
        ?t('librefinance', 'This document changed meanwhile. Review the latest details and try again.')
        :financeError(e)
  }finally{categorySaving.value=false}
}
const taxes=ref([])
const invoiceNext=ref(null)
// A sorted list: the next page needs the last row's sort key as well as its id.
const invoiceNextKey=ref(null)
const taxNext=ref(null)
const busy=ref(false)
// Every overlapping operation holds one slot; `busy` clears only when none remain.
// Slots are scoped to the workspace that started them: a slow request in another
// workspace never disables actions in the active one, and a stale release only
// affects its original workspace.
const pendingOps=new Map()
function syncBusy() {
  busy.value=(pendingOps.get(String(activeId.value))||0)>0
}
function acquireBusy() {
  const key=String(activeId.value)
  pendingOps.set(key,(pendingOps.get(key)||0)+1);syncBusy()
  let released=false
  return ()=>{
    if(released)return
    released=true
    const left=(pendingOps.get(key)||1)-1
    if(left<=0)pendingOps.delete(key);else pendingOps.set(key,left)
    syncBusy()
  }
}
const error=ref('')
const success=ref('')
const newInvoice=ref(false)
const newRule=ref(false)
const chosen=ref(null)
// The category selector follows the shown document (and its stored classification).
watch(()=>chosen.value?.id+':'+chosen.value?.category_id,()=>{
  chosenCategoryId.value=Number(chosen.value?.category_id)||0
  categoryProblem.value=''
})
watch(()=>chosen.value?.id+':'+chosen.value?.attributed_contact_id,()=>{
  chosenAttributedId.value=Number(chosen.value?.attributed_contact_id)||0
  attributionProblem.value=''
})
const detailLoading=ref(false)
const detailConflict=ref('')
const cashTarget=ref(null)
const chargeTarget=ref(null)
function beginCharge() {
  if (busy.value || detailLoading.value || !chosen.value || !chosenObligationId.value) return
  chargeTarget.value=chosen.value
  closeDetails(false)
}
async function onChargeChanged() {
  await load()
}
function beginCashPayment() {
  if (busy.value || detailLoading.value || !chosen.value || !chosenObligationId.value) return
  cashTarget.value=chosen.value
  closeDetails(false)
}
async function onPaymentReversed(result) {
  const id=chosen.value?.id
  success.value=t('librefinance', 'Payment reversed. Journal entry #{id} posts the inverse movement and the document is open again.', { id: result.reversalJournalId }, { escape: false, sanitize: false })
  await load()
  if(id)await showInvoice(id, true)
}
async function onCashPaid(result) {
  const target=cashTarget.value
  cashTarget.value=null
  success.value=t('librefinance', 'Receipt or payment recorded without duplication. Journal entry #{id}.', { id: result.journalId }, { escape: false, sanitize: false })
  await load()
  if(target)await showInvoice(target.id)
}
const chosenObligationId=ref(null)
const chosenCancellation=ref(null)
// Recognition in the ledger at the issue (accrual basis); null when the workspace does not use it.
const chosenAccrual=ref(null)
const chosenSourceEvidence=ref(null)
// Read-only dated source-payment history (never a live payment or allocation).
const chosenHistoricalPayments=ref([])
const chosenLines=ref([])
// Recorded payments of the shown document and their reversals (estornos).
const chosenAllocations=ref([])
const chosenReversals=ref([])
const allocated=ref(false)
const form=ref({
  number:'',kind:creationKind.value,contactId:0,attributedContactId:0,attributedContactTouched:false,country:'',region:'',
  issueOn:today,dueOn:today,
  lines:[newLine()],customFields:{},
})
// The supplier's default customer fills the attributed customer of a new bill as a hint, unless the user chose
// another one; it is only sent when the user picked it (newDocumentAttribution), so the server applies the
// default even for a supplier outside the loaded contact pages.
const defaultCustomerOf=id=>Number([...contacts.value,...otherContacts.value]
  .find(contact=>Number(contact.id)===Number(id))?.default_attributed_contact_id)||0
watch(()=>form.value.contactId,(id,previous)=>{
  if(creationKind.value!=='bill'||form.value.attributedContactTouched)return
  const current=Number(form.value.attributedContactId)||0
  if(!current||current===defaultCustomerOf(previous))form.value.attributedContactId=defaultCustomerOf(id)
})
// Shown once in the details: as the editable field when the user may change it.
const chosenAttributedId=ref(0)
const attributionSaving=ref(false)
const attributionProblem=ref('')
async function saveAttribution(){
  if(!chosen.value||attributionSaving.value)return
  const id=chosen.value.id
  const spaceId=Number(activeId.value)
  attributionSaving.value=true
  attributionProblem.value=''
  try{
    await financeApi(current,spaceId,'/invoices/'+id+'/attributed-contact','PUT',
      {attributedContactId:Number(chosenAttributedId.value)||null,expectedVersion:Number(chosen.value.version)})
    if(spaceId===Number(activeId.value)&&chosen.value?.id===id)await showInvoice(id,true)
  }catch(e){
    attributionProblem.value=e?.response?.data?.error==='invoice_concurrent_change'
      ?t('librefinance', 'This document changed meanwhile. Review the latest details and try again.')
      :financeError(e)
  }finally{attributionSaving.value=false}
}
const rule=ref({
  code:'',label:'',country:'',region:'',kind:'vat',rate:taxRatePlaceholder,
  inclusive:false,from:today,through:'',sourceRef:'',
})
const allocation=ref({bankAccountId:0,journalId:0,amount:''})
const allocationMinor=computed(()=>{
  try { return w.parseMoney(allocation.value.amount, chosen.value, w.accountById(allocation.value.bankAccountId)) } catch { return 0 }
})
const journalChoices=computed(()=>{
  const bankId=Number(allocation.value.bankAccountId)
  const expected=isPurchase.value?-allocationMinor.value:allocationMinor.value
  if(!bankId||!expected)return []
  return journals.value.filter(row=>row.postings?.some(posting=>
    Number(posting.accountId)===bankId&&Number(posting.amountMinor)===expected))
    .map(row=>({value:Number(row.id),
      label:'#'+row.id+' · '+formatLedgerDate(row.effective_on)+' · '+(row.memo||t('librefinance', 'Entry'))
        +' · '+money(Math.abs(expected))}))
})
watch([()=>allocation.value.bankAccountId,()=>allocation.value.amount],()=>{
  if(!journalChoices.value.some(row=>row.value===Number(allocation.value.journalId))){
    allocation.value.journalId=0
  }
})
const bankChoices=computed(()=>accounts.value.filter(a=>a.is_bank&&a.active)
  .map(a=>({value:a.id,label:a.name,account:a})))
const taxChoices=computed(()=>[{value:0,label:t('librefinance', 'No tax')},
  ...taxes.value.map(t=>({value:t.id,label:t.label+' ('+percentDisplay(t.rate_bps)+')'}))])
// Keep each draft line's current rule selectable even when it is beyond the loaded page.
const editTaxChoices=computed(()=>{
  const known=new Set(taxChoices.value.map(option=>Number(option.value)))
  const missing=[]
  for(const line of editForm.value?.lines||[]){
    const id=Number(line.taxRuleId)||0
    if(id&&!known.has(id)){known.add(id);missing.push({value:id,label:t('librefinance', 'Tax')+' #'+id})}
  }
  return [...taxChoices.value,...missing]
})
// Rules selectable as components; a stored rule beyond the loaded page stays visible and selected.
const componentRuleChoices=lines=>{
  const options=taxes.value.map(rule=>({value:rule.id,label:rule.label+' ('+percentDisplay(rule.rate_bps)+')'}))
  const known=new Set(options.map(option=>Number(option.value)))
  for(const line of lines||[]){
    for(const id of line.taxRuleIds||[]){
      if(!known.has(Number(id))){known.add(Number(id));options.push({value:id,label:t('librefinance', 'Tax')+' #'+id})}
    }
  }
  return options
}
const editComponentRules=computed(()=>componentRuleChoices(editForm.value?.lines))
const createComponentRules=computed(()=>componentRuleChoices(form.value.lines))
const ruleKinds=[
  {value:'vat',label:t('librefinance', 'VAT')},{value:'sales',label:t('librefinance', 'Sales tax')},
  {value:'withholding',label:t('librefinance', 'Withholding')},{value:'other',label:t('librefinance', 'Other tax')},
]
let generation=0
let detailVersion=0
function closeDetails(open) {
  if(open)return
  ++detailVersion
  detailConflict.value=''
  detailLoading.value=false
  chosen.value=null
  chosenObligationId.value=null
  chosenCancellation.value=null
  chosenAccrual.value=null
  chosenSourceEvidence.value=null
  chosenHistoricalPayments.value=[]
  chosenLines.value=[]
  chosenAllocations.value=[]
  chosenReversals.value=[]
  allocated.value=false
}
function rateBps(value) {
  const m=String(value).trim().match(/^(\d{1,4})(?:[.,](\d{1,2}))?$/)
  if(!m)throw new Error(t('librefinance', 'Invalid tax rate'))
  const n=Number(m[1])*100+Number((m[2]||'').padEnd(2,'0'))
  if(n>100000)throw new Error(t('librefinance', 'Tax rate exceeds the 1000% limit'))
  return n
}
function clearFilters() {
  invoiceStatus.value = ''
  invoiceSearch.value = ''
  issuePeriod.value = {...noRange}
  duePeriod.value = {...noRange}
  contactFilter.value = 0
  categoryFilter.value = 0
  amountRange.value = {min:0,max:0}
  if (negatable.some(name => negated.value[name])) negated.value = negatedFromList('',negatable)
}
function invoiceQuery(afterId = 0) {
  const params = new URLSearchParams()
  if (invoiceFilter.value !== 'all') params.set('kind', invoiceFilter.value)
  if (invoiceStatus.value) params.set('status', invoiceStatus.value)
  if (invoiceSearch.value) params.set('search', invoiceSearch.value)
  if (issuePeriod.value.from) params.set('issueFrom', issuePeriod.value.from)
  if (issuePeriod.value.through) params.set('issueThrough', issuePeriod.value.through)
  if (duePeriod.value.from) params.set('dueFrom', duePeriod.value.from)
  if (duePeriod.value.through) params.set('dueThrough', duePeriod.value.through)
  if (contactFilter.value) params.set('contactId', String(contactFilter.value))
  if (categoryFilter.value) params.set('categoryId', String(categoryFilter.value))
  if (amountRange.value.min) params.set('amountMin', String(amountRange.value.min))
  if (amountRange.value.max) params.set('amountMax', String(amountRange.value.max))
  if (exclude.value) params.set('exclude', exclude.value)
  params.set('order', order.value)
  if (afterId) {
    params.set('afterId', String(afterId))
    params.set('afterKey', String(invoiceNextKey.value ?? ''))
  }
  const query = params.toString()
  return '/invoices' + (query ? '?' + query : '')
}
async function load() {
  const token=++generation;const release=acquireBusy();error.value=''
  try{
    const [docs,tax]=await Promise.all([
      financeApi(current,activeId.value,invoiceQuery()),
      financeApi(current,activeId.value,'/tax-rules'),
    ])
    if(token!==generation)return
    invoices.value=docs.invoices;invoiceNext.value=docs.nextAfterId;invoiceNextKey.value=docs.nextAfterKey??null
    if (docs.invoices.length) {
      hasListedInvoices.value=true
      filterAvailable.value=true
    }
    taxes.value=tax.rules;taxNext.value=tax.nextAfterId
    hasOtherDocs.value=false
    // When a filtered list is empty but another kind exists, keep the filter
    // available; never hide purchases merely because only sales were loaded.
    if (!docs.invoices.length && invoiceFilter.value!=='all' && tab.value==='invoices') {
      const other=await financeApi(current,activeId.value,
        '/invoices?kind='+(invoiceFilter.value==='invoice'?'bill':'invoice'))
      if(token!==generation)return
      hasOtherDocs.value=other.invoices.length>0
      if(hasOtherDocs.value)filterAvailable.value=true
    }
  }catch(e){if(token===generation)error.value=financeError(e)}
  finally{release()}
}
async function more(kind) {
  const cursor=kind==='invoice'?invoiceNext.value:taxNext.value
  if(!cursor||busy.value)return
  const token=generation;const release=acquireBusy()
  try{
    const response=await financeApi(current,activeId.value,
      (kind==='invoice'?invoiceQuery(cursor):'/tax-rules?afterId='+cursor))
    if(token!==generation)return
    if(kind==='invoice'){
      invoices.value=[...invoices.value,...response.invoices]
      invoiceNext.value=response.nextAfterId
      invoiceNextKey.value=response.nextAfterKey??null
    }else{
      taxes.value=[...taxes.value,...response.rules]
      taxNext.value=response.nextAfterId
    }
  }catch(e){if(token===generation)error.value=financeError(e)}
  finally{release()}
}
async function perform(task,notice) {
  if(busy.value)return false
  const token=++generation;const release=acquireBusy();error.value='';success.value=''
  try{
    await task()
    if(token!==generation)return false
    success.value=notice
    await load()
    return true
  }catch(e){if(token===generation)error.value=financeError(e);return false}
  finally{release()}
}
function addLine() {
  if(form.value.lines.length>=1000){error.value=t('librefinance', 'Maximum of 1000 invoice lines');return}
  form.value.lines.push(newLine())
}
async function create() {
  if(form.value.lines.some(line=>!line.description.trim()
    || !Number.isSafeInteger(Number(line.quantity)) || Number(line.quantity)<1
    || Number(line.quantity)>100000)) {
    error.value=t('librefinance', 'Review line descriptions and quantities.')
    return
  }
  const successResult=await perform(async()=>{
    const lines=form.value.lines.map(line=>buildInvoiceLinePayload(line,linePayloadOptions))
    const created=await financeApi(current,activeId.value,'/invoices','POST',{
      number:form.value.number.trim(),kind:creationKind.value,
      contactId:Number(form.value.contactId),issueOn:form.value.issueOn,
      dueOn:form.value.dueOn,country:form.value.country.trim(),
      region:form.value.region.trim()||null,lines,
      customFields:form.value.customFields,
      ...newDocumentAttribution(form.value),
    })
    await copyDuplicateCategory(created)
  },isPurchase.value?t('librefinance', 'Purchase invoice saved as draft, without bank movements.')
    :t('librefinance', 'Sales invoice saved as draft, without fiscal issuance.'))
  if(successResult){
    newInvoice.value=false
    if (invoiceFilter.value !== 'all' && invoiceFilter.value !== creationKind.value)
      invoiceFilter.value = creationKind.value
    form.value={number:'',kind:creationKind.value,contactId:0,attributedContactId:0,attributedContactTouched:false,country:'',region:'',
      issueOn:today,dueOn:today,lines:[newLine()],customFields:{}}
  }
}
// The category of a duplicated document is set on the new draft after it is saved.
// A category that is no longer accepted (parent or inactive) is left for the user to choose.
async function copyDuplicateCategory(created){
  const categoryId=duplicateCategoryId.value
  duplicateCategoryId.value=null
  const id=Number(created?.id??created?.invoice?.id)
  if(!categoryId||!Number.isSafeInteger(id)||id<1)return
  try{
    const detail=await financeApi(current,activeId.value,'/invoices/'+id)
    await financeApi(current,activeId.value,'/invoices/'+id+'/category','PUT',
      {categoryId:Number(categoryId),expectedVersion:Number(detail.invoice.version)})
  }catch{ /* the draft stays without category */ }
}
async function createRule() {
  const done=await perform(async()=>financeApi(current,activeId.value,'/tax-rules','POST',{
    code:rule.value.code.trim(),label:rule.value.label.trim(),
    country:rule.value.country.trim().toUpperCase(),region:rule.value.region.trim()||null,
    kind:rule.value.kind,rateBps:rateBps(rule.value.rate),inclusive:rule.value.inclusive,
    validFrom:rule.value.from,validThrough:rule.value.through||null,
    sourceRef:rule.value.sourceRef.trim(),
  }),t('librefinance', 'Rule registered as an immutable version; legal compliance not verified.'))
  if(done)newRule.value=false
}
async function showInvoice(id, refresh=false) {
  if(!refresh)closeDetails(false)
  const token=generation
  const request=++detailVersion
  const spaceId=Number(activeId.value)
  detailLoading.value=true
  error.value=''
  try{
    const response=await financeApi(current,spaceId,'/invoices/'+id)
    if(token===generation && request===detailVersion && spaceId===Number(activeId.value)){
      chosen.value=response.invoice
      chosenObligationId.value=response.obligationId
      chosenLines.value=response.lines||[]
      chosenAllocations.value=Array.isArray(response.allocations)?response.allocations:[]
      chosenReversals.value=Array.isArray(response.paymentReversals)?response.paymentReversals:[]
      chosenCancellation.value=response.cancellation||null
      chosenAccrual.value=response.accrual||null
      chosenSourceEvidence.value=invoiceSourceEvidence(response)
      chosenHistoricalPayments.value=Array.isArray(response?.historicalPayments?.payments)
        ?response.historicalPayments.payments.filter(p=>p&&typeof p.sourceId==='string'
          &&typeof p.bookingDate==='string'&&Number.isSafeInteger(p.amountMinor)):[]
      allocation.value={bankAccountId:0,journalId:0,
        amount:w.amountInput(Number(response.invoice.remaining_minor
          ??(Number(response.invoice.total_minor)-Number(response.invoice.paid_minor))), response.invoice)}
    }
  }catch(e){
    if(token===generation && request===detailVersion){
      closeDetails(false)
      error.value=financeError(e)
    }
  }finally{
    if(request===detailVersion)detailLoading.value=false
  }
}
async function issue() {
  if(detailLoading.value || !chosen.value)return
  const id=chosen.value.id
  const requestSpace=activeId.value
  const inSpace=()=>String(requestSpace)===String(activeId.value)
  detailConflict.value=''
  // Confirm exactly the revision that was displayed to the approver.
  const expectedVersion=Number(chosen.value.version)
  let stale=false
  let staleCode=''
  const done=await perform(async()=>{
    try{
      await financeApi(current,activeId.value,'/invoices/'+id+'/issue','POST',{expectedVersion})
    }catch(e){
      staleCode=draftCode(e)
      stale=['invoice_concurrent_change','invoice_not_draft'].includes(staleCode)
      throw e
    }
  },t('librefinance', 'Document confirmed. Linked obligation created; no fiscal invoice was issued.'))
  if(done && inSpace() && chosen.value?.id===id)await showInvoice(id, true)
  else if(!done && stale && inSpace() && chosen.value?.id===id){
    await load()
    if(!inSpace())return
    if(chosen.value?.id===id)await showInvoice(id, true)
    if(!inSpace())return
    // Only the still-open details of this same invoice receive the notice; a dismissed
    // invoice or a failed refresh (which reports its own error) shows nothing here.
    if(chosen.value?.id===id)detailConflict.value=draftErrorMessages()[staleCode]
      +' '+t('librefinance', 'Review the refreshed draft before confirming again.')
  }
}
async function allocate() {
  if(detailLoading.value || !chosen.value)return
  if(!journalChoices.value.some(row=>row.value===Number(allocation.value.journalId))){
    error.value=t('librefinance', 'Select a posted journal entry matching the account and amount.')
    return
  }
  const id=chosen.value.id
  // One key per immutable attempt: kept after an ambiguous failure, renewed on any edit.
  const notice=t('librefinance', 'Existing journal entry associated; no transfer created.')
  const requestSpace=activeId.value
  const sameSpace=()=>String(requestSpace)===String(activeId.value)
  let submitted=false
  let done=await perform(async()=>{
    await allocationAttempts.submit(current,activeId.value,id,{
      bankAccountId:Number(allocation.value.bankAccountId),
      journalId:Number(allocation.value.journalId),
      amountMinor:w.parseMoney(allocation.value.amount, chosen.value, w.accountById(allocation.value.bankAccountId)),
    })
    submitted=true
  },notice)
  // The server committed even if a reload superseded this request: still report it.
  if(!done&&submitted&&sameSpace()){
    error.value='';success.value=notice
    await load()
    done=true
  }
  if(done && sameSpace() && chosen.value?.id===id){allocated.value=false;await showInvoice(id, true)}
}
const allocationAttempts=createAllocationAttempts()
// Draft correction and removal. The server remains authoritative for status,
// revision and permissions; the client only carries the revision it displayed.
const draftErrorMessages = () => ({
  invoice_concurrent_change: t('librefinance', 'This draft changed since you opened it. Reload the latest version and review your changes.'),
  invoice_not_draft: t('librefinance', 'Only drafts can be edited or removed.'),
  invoice_has_dependents: t('librefinance', 'This document has linked records and cannot be removed.'),
})
const DRAFT_CODES = ['invoice_concurrent_change', 'invoice_not_draft', 'invoice_has_dependents']
// financeError() sanitizes unknown server codes; read the raw code only when it
// is one of the fixed draft conflict codes, and fall back to financeError otherwise.
function draftCode(e) {
  const code = e?.response?.data?.error
  return DRAFT_CODES.includes(code) ? code : financeError(e)
}
function draftError(e) {
  const code = draftCode(e)
  return draftErrorMessages()[code] || code
}
const editTarget=ref(null)
const editForm=ref(null)
const editError=ref('')
const editStale=ref(false)
const editIssueValid=ref(true)
const editDueValid=ref(true)
const removeTarget=ref(null)
const removeError=ref('')
const removeStale=ref(false)
const editPurchase=computed(()=>editTarget.value?.kind==='bill')
// Legacy single-rule and component lines both round-trip through this form.
const linesEditable=lines=>lines.length>0 && lines.every(line=>!['librefinance.historical-withholding.v1',
  'librefinance.historical-adjustment.v1'].includes(line.tax_snapshot?.contractVersion))
const chosenEditable=computed(()=>linesEditable(chosenLines.value))
// Persisted lines as read-only form lines, so the detail shows the stored server amounts.
const chosenComponentLines=computed(()=>chosenLines.value.map(line=>normalizeInvoiceLine(line,{
  amountInput:minor=>w.amountInput(minor,chosen.value),
  discountInput:minor=>formatMinorUnits(minor,resolveMoneyContext(w.space.value)?.precision??2),
})))
// Incremented whenever an edit session starts or ends so late responses can be discarded.
let editSession=0
function fillEdit(invoice,lines) {
  editTarget.value={id:invoice.id,kind:invoice.kind,number:invoice.number,version:Number(invoice.version)}
  editForm.value={
    contactId:Number(invoice.contact_id)||0,attributedContactId:Number(invoice.attributed_contact_id)||0,
    country:invoice.country||'',region:invoice.region||'',
    issueOn:invoice.issue_on,dueOn:invoice.due_on,
    lines:lines.map(line=>normalizeInvoiceLine(line,{
      amountInput:minor=>w.amountInput(minor,invoice),
      discountInput:minor=>formatMinorUnits(minor,discountPrecision()),
    })),
    customFields:invoice.custom_fields||{},
  }
}
function beginEdit() {
  if(busy.value||detailLoading.value||!chosen.value||chosen.value.status!=='draft'||!chosenEditable.value)return
  editSession++
  fillEdit(chosen.value,chosenLines.value)
  editIssueValid.value=true;editDueValid.value=true
  editError.value='';editStale.value=false
  closeDetails(false)
}
// Row shortcuts load the latest server state first, then reuse the detail actions and their checks.
async function editFromRow(invoice) {
  await showInvoice(invoice.id)
  if (chosen.value?.id === invoice.id && chosenEditable.value) beginEdit()
}
async function removeFromRow(invoice) {
  await showInvoice(invoice.id)
  if (chosen.value?.id === invoice.id) beginRemove()
}
// Duplicate = a new draft prefilled with the original contact, place, lines, taxes,
// category and custom fields. It gets today's issue date (keeping the original payment
// term), and never the number, payments, charges or fiscal (NFS-e) data.
const duplicateCategoryId=ref(null)
const duplicateSource=ref('')
watch(newInvoice,open=>{if(!open){duplicateCategoryId.value=null;duplicateSource.value=''}})
const shiftDate=(date,days)=>{
  const value=new Date(date+'T00:00:00Z')
  value.setUTCDate(value.getUTCDate()+days)
  return value.toISOString().slice(0,10)
}
async function duplicateInvoice(invoice) {
  if(busy.value||!writable.value)return
  const spaceId=Number(activeId.value)
  error.value=''
  try{
    const response=await financeApi(current,spaceId,'/invoices/'+invoice.id)
    if(spaceId!==Number(activeId.value))return
    const source=response.invoice
    const lines=(response.lines||[]).filter(line=>!['librefinance.historical-withholding.v1',
      'librefinance.historical-adjustment.v1'].includes(line.tax_snapshot?.contractVersion))
    const term=Math.max(0,Math.round((Date.parse(source.due_on)-Date.parse(source.issue_on))/86400000))||0
    closeDetails(false)
    creationKind.value=source.kind
    form.value={number:'',kind:source.kind,contactId:Number(source.contact_id)||0,
      // A duplicate keeps the source's attributed customer, none included.
      attributedContactId:Number(source.attributed_contact_id)||0,attributedContactTouched:true,
      country:source.country||'',region:source.region||'',
      issueOn:today,dueOn:shiftDate(today,term),
      lines:lines.length?lines.map(line=>normalizeInvoiceLine(line,{
        amountInput:minor=>w.amountInput(minor,source),
        discountInput:minor=>formatMinorUnits(minor,discountPrecision()),
      })):[newLine()],
      customFields:{...(source.custom_fields||{})}}
    duplicateCategoryId.value=source.category_id??null
    duplicateSource.value=source.number
    creationStep.value='details'
    newInvoice.value=true
  }catch(e){if(spaceId===Number(activeId.value))error.value=financeError(e)}
}
function closeEdit() {
  editSession++
  editTarget.value=null;editForm.value=null;editError.value='';editStale.value=false
}
function addEditLine() {
  if(editForm.value.lines.length>=1000){editError.value=t('librefinance', 'Maximum of 1000 invoice lines');return}
  editForm.value.lines.push(newLine())
}
async function reloadEdit() {
  if(!editTarget.value||busy.value)return
  const id=editTarget.value.id
  const session=editSession
  const requestSpace=activeId.value
  const inSpace=()=>String(requestSpace)===String(activeId.value)
  const release=acquireBusy();editError.value=''
  try{
    const response=await financeApi(current,requestSpace,'/invoices/'+id)
    if(session!==editSession||!inSpace())return
    if(response.invoice.status!=='draft'){
      closeEdit();await load();if(inSpace())error.value=draftErrorMessages().invoice_not_draft;return
    }
    if(!linesEditable(response.lines)){
      closeEdit();await load();if(inSpace())error.value=financeError(new Error());return
    }
    fillEdit(response.invoice,response.lines)
    editIssueValid.value=true;editDueValid.value=true
    editStale.value=false
  }catch(e){if(session===editSession)editError.value=draftError(e)}
  finally{release()}
}
async function saveEdit() {
  if(busy.value||!editTarget.value)return
  if(!editIssueValid.value||!editDueValid.value){editError.value=t('librefinance', 'Enter a valid date.');return}
  // One immutable snapshot of everything submitted; later form edits cannot mix into this request.
  const form=JSON.parse(JSON.stringify(editForm.value))
  if(form.lines.some(line=>!line.description.trim()
    || !Number.isSafeInteger(Number(line.quantity)) || Number(line.quantity)<1
    || Number(line.quantity)>100000)) {
    editError.value=t('librefinance', 'Review line descriptions and quantities.')
    return
  }
  const id=editTarget.value.id
  const expectedVersion=editTarget.value.version
  const session=editSession
  const requestSpace=activeId.value
  const inSpace=()=>String(requestSpace)===String(activeId.value)
  const release=acquireBusy();editError.value='';success.value='';error.value=''
  try{
    const lines=form.lines.map(line=>buildInvoiceLinePayload(line,linePayloadOptions))
    const submitted={
      expectedVersion,contactId:Number(form.contactId),
      issueOn:form.issueOn,dueOn:form.dueOn,country:form.country.trim(),
      region:form.region.trim()||null,lines,
      attributedContactId:Number(form.attributedContactId)||null,
    }
    // Submit only active fields; omitted (inactive) values stay stored untouched on the server.
    const definitions=await financeApi(current,requestSpace,
      '/custom-fields/'+encodeURIComponent(editTarget.value.kind))
    // The workspace or edit session may have changed during the GET; never send the PUT then.
    if(session!==editSession||requestSpace!==activeId.value)return
    const activeIds=new Set(definitions.fields.filter(field=>field.active).map(field=>String(field.id)))
    const customFields=Object.fromEntries(Object.entries(form.customFields||{})
      .filter(([key])=>activeIds.has(String(key))))
    await financeApi(current,requestSpace,'/invoices/'+id,'PUT',{...submitted,customFields})
    // Completed in a workspace that is no longer active: publish nothing and do not refresh another list.
    if(!inSpace())return
    const spaceId=Number(requestSpace)
    const same=session===editSession
    if(same)closeEdit()
    const afterClose=editSession
    const detailMark=detailVersion
    success.value=t('librefinance', 'Draft updated.')
    release()
    await load()
    if(!inSpace())return
    // Reopen only if the workspace and the UI context are unchanged by the reload.
    if(same && spaceId===Number(activeId.value) && afterClose===editSession
      && detailMark===detailVersion && !editTarget.value && !removeTarget.value)await showInvoice(id)
  }catch(e){
    if(session===editSession&&inSpace()){
      editError.value=draftError(e)
      editStale.value=['invoice_concurrent_change','invoice_not_draft'].includes(draftCode(e))
    }
  }finally{release()}
}
function beginRemove() {
  if(busy.value||detailLoading.value||!chosen.value||chosen.value.status!=='draft')return
  removeTarget.value={id:chosen.value.id,number:chosen.value.number,version:Number(chosen.value.version)}
  removeError.value=''
  closeDetails(false)
}
function closeRemove() {
  removeTarget.value=null;removeError.value='';removeStale.value=false
}
async function confirmRemove() {
  if(busy.value||!removeTarget.value)return
  const target=removeTarget.value
  const requestSpace=activeId.value
  const inSpace=()=>String(requestSpace)===String(activeId.value)
  const release=acquireBusy();removeError.value='';removeStale.value=false;success.value='';error.value=''
  try{
    await financeApi(current,requestSpace,
      '/invoices/'+target.id+'?expectedVersion='+target.version,'DELETE')
    if(!inSpace())return
    if(removeTarget.value===target)closeRemove()
    success.value=t('librefinance', 'Draft removed from the worklist.')
    release()
    await load()
  }catch(e){
    if(inSpace()&&removeTarget.value===target){
      removeError.value=draftError(e)
      removeStale.value=['invoice_concurrent_change','invoice_not_draft'].includes(draftCode(e))
    }
  }
  finally{release()}
}
// Commercial cancellation of an issued unpaid document. The server decides
// eligibility; the client carries only the revision it displayed and the reason.
const CANCEL_CODES = ['invoice_concurrent_change', 'invoice_not_cancellable', 'invoice_has_dependents',
  'invoice_obligation_unlinked', 'invoice_obligation_mismatch', 'invalid_cancellation_reason',
  'invalid_expected_version', 'permission_denied']
const cancelErrorMessages = () => ({
  invoice_concurrent_change: t('librefinance', 'This document changed since you opened it. Reload the latest version before cancelling.'),
  invoice_not_cancellable: t('librefinance', 'Only confirmed documents without payments can be cancelled.'),
  invoice_has_dependents: t('librefinance', 'This document has payments, allocations or historical paid evidence and cannot be cancelled.'),
  invoice_obligation_unlinked: t('librefinance', 'The linked obligation is missing, so this document cannot be cancelled.'),
  invoice_obligation_mismatch: t('librefinance', 'The linked obligation is no longer open and unpaid, so this document cannot be cancelled.'),
  invalid_cancellation_reason: t('librefinance', 'Enter a cancellation reason of up to 500 characters.'),
  invalid_expected_version: t('librefinance', 'Reload the document before cancelling it.'),
  permission_denied: t('librefinance', 'You are not allowed to cancel documents in this workspace.'),
})
function cancelCode(e) {
  const code = e?.response?.data?.error
  return CANCEL_CODES.includes(code) ? code : financeError(e)
}
const cancelTarget=ref(null)
const cancelReason=ref('')
const cancelError=ref('')
const cancelStale=ref(false)
function beginCancel() {
  if(busy.value||detailLoading.value||!chosen.value||chosen.value.status!=='issued'||!chosenObligationId.value)return
  cancelTarget.value={id:chosen.value.id,kind:chosen.value.kind,number:chosen.value.number,
    version:Number(chosen.value.version)}
  cancelReason.value='';cancelError.value='';cancelStale.value=false
  closeDetails(false)
}
function closeCancel() {
  cancelTarget.value=null;cancelReason.value='';cancelError.value='';cancelStale.value=false
}
async function confirmCancel() {
  if(busy.value||!cancelTarget.value)return
  const reason=cancelReason.value.trim()
  if(!reason||reason.length>500){cancelError.value=cancelErrorMessages().invalid_cancellation_reason;return}
  const target=cancelTarget.value
  const requestSpace=activeId.value
  const inSpace=()=>String(requestSpace)===String(activeId.value)
  const release=acquireBusy();cancelError.value='';cancelStale.value=false;success.value='';error.value=''
  try{
    await cancelInvoice(requestSpace,target.id,target.version,reason)
    if(!inSpace())return
    if(cancelTarget.value===target)closeCancel()
    success.value=t('librefinance', 'Document cancelled commercially. The linked obligation was cancelled; no refund, reversal or fiscal cancellation was created.')
    release()
    const detailMark=detailVersion
    await load()
    if(inSpace()&&detailMark===detailVersion&&!cancelTarget.value&&!chosen.value)await showInvoice(target.id)
  }catch(e){
    if(inSpace()&&cancelTarget.value===target){
      const code=cancelCode(e)
      cancelError.value=cancelErrorMessages()[code]||code
      cancelStale.value=['invoice_concurrent_change','invoice_not_cancellable'].includes(code)
    }
  }
  finally{release()}
}
// Stale cancellation: drop the confirmation and show the latest details; a new confirmation is required.
async function reloadCancelled() {
  if(!cancelTarget.value||busy.value)return
  const id=cancelTarget.value.id
  const requestSpace=activeId.value
  closeCancel()
  const detailMark=detailVersion
  await load()
  if(String(requestSpace)!==String(activeId.value)||detailMark!==detailVersion)return
  await showInvoice(id)
}
// Stale removal: drop the stale confirmation and show the latest details; removal needs a fresh confirmation.
async function reloadRemoved() {
  if(!removeTarget.value||busy.value)return
  const id=removeTarget.value.id
  const requestSpace=activeId.value
  closeRemove()
  // Refresh the worklist first so a draft removed elsewhere no longer shows as Draft.
  const detailMark=detailVersion
  await load()
  if(String(requestSpace)!==String(activeId.value)||detailMark!==detailVersion)return
  await showInvoice(id,true)
}
async function openFocusedInvoice() {
  const focus=focusedInvoice.value
  if(!focus||Number(focus.spaceId)!==Number(activeId.value)
    ||!['invoice','bill'].includes(focus.kind))return
  focusedInvoice.value=null
  await showInvoice(Number(focus.id))
}
watch(newInvoice, () => { duplicateDateValid.value = true })
watch(activeId, () => {
  syncBusy()
  closeEdit()
  closeRemove()
  // A previous workspace's documents must not expose filters in a new empty space.
  hasListedInvoices.value=false
  hasOtherDocs.value=false
  filterAvailable.value=false
  clearFilters()
})
// On the Invoices page the applied filters live in the URL (reload and shared
// links keep them); embedded copies elsewhere do not sync.
const urlFiltersOwner=inject('lfInvoiceUrlFilters',false)
const rangeEnd=(target,key)=>({get:()=>target.value[key],set:value=>{target.value={...target.value,[key]:value}}})
const rangeOp=target=>({get:()=>target.value.op||'between',set:value=>{target.value={...target.value,op:value}}})
useUrlFilters({
  status:{default:'',parse:oneOf(invoiceStatuses.map(option=>option.value).filter(Boolean))},
  search:{default:'',parse:text},
  issueFrom:{default:'',parse:isoDate},
  issueThrough:{default:'',parse:isoDate},
  dueFrom:{default:'',parse:isoDate},
  dueThrough:{default:'',parse:isoDate},
  contactId:{default:0,parse:positiveId},
  categoryId:{default:0,parse:positiveId},
  amountMin:{default:0,parse:positiveId},
  amountMax:{default:0,parse:positiveId},
  issueOp:{default:'between',parse:oneOf(PERIOD_OPERATORS)},
  dueOp:{default:'between',parse:oneOf(PERIOD_OPERATORS)},
  amountOp:{default:'between',parse:oneOf(AMOUNT_OPERATORS)},
  not:{default:'',parse:exclusionList(negatable)},
},{
  status:invoiceStatus,
  search:invoiceSearch,
  issueFrom:rangeEnd(issuePeriod,'from'),
  issueThrough:rangeEnd(issuePeriod,'through'),
  dueFrom:rangeEnd(duePeriod,'from'),
  dueThrough:rangeEnd(duePeriod,'through'),
  contactId:contactFilter,
  categoryId:categoryFilter,
  amountMin:rangeEnd(amountRange,'min'),
  amountMax:rangeEnd(amountRange,'max'),
  issueOp:rangeOp(issuePeriod),
  dueOp:rangeOp(duePeriod),
  amountOp:rangeOp(amountRange),
  not:{get:()=>negatable.filter(name=>negated.value[name]).join(','),
    set:value=>{negated.value=negatedFromList(value,negatable)}},
},{enabled:()=>urlFiltersOwner&&tab.value==='invoices',
  ranges:[['issueFrom','issueThrough'],['dueFrom','dueThrough'],['amountMin','amountMax']],
  saved:urlFiltersOwner&&tab.value==='invoices'?table.savedFilters():'',
  onWrite:query=>{if(urlFiltersOwner&&tab.value==='invoices')table.rememberFilters(query)}})
// Filter bar: the type filter belongs to the Invoices page, which owns it.
const kindOptions=[
  {value:'all',label:t('librefinance', 'All')},{value:'invoice',label:t('librefinance', 'Sales')},
  {value:'bill',label:t('librefinance', 'Purchases')},
]
const parseFilterAmount=amountParser(text=>w.parseMoney(text))
const filterDescriptors=computed(()=>[
  ...(urlFiltersOwner&&(filterAvailable.value||invoiceFilter.value!=='all')?[{id:'kind',label:t('librefinance', 'Type'),
    icon:mdiSwapVertical,type:'choice',options:kindOptions,value:invoiceFilter.value,defaultValue:'all'}]:[]),
  {id:'status',label:t('librefinance', 'Status'),icon:mdiCheckCircleOutline,type:'choice',
    options:invoiceStatuses,value:invoiceStatus.value,defaultValue:''},
  {id:'issue',label:t('librefinance', 'Issue date'),icon:mdiCalendarRange,type:'period',
    value:{...issuePeriod.value},defaultValue:{...noRange}},
  {id:'due',label:t('librefinance', 'Due date'),icon:mdiCalendarClock,type:'period',
    value:{...duePeriod.value},defaultValue:{...noRange}},
  {id:'contact',label:t('librefinance', 'Contact'),icon:mdiAccountOutline,type:'choice',
    searchable:true,searchLabel:t('librefinance', 'Search contacts'),
    contacts:true,options:contactFilterOptions(contacts.value,contactFilter.value,otherContacts.value,contactsSince.value),value:Number(contactFilter.value)||0,defaultValue:0,
    negatable:true,negated:negated.value.contact},
  {id:'category',label:t('librefinance', 'Category'),icon:mdiShapeOutline,type:'choice',
    searchable:true,searchLabel:t('librefinance', 'Search categories'),
    options:categoryFilterOptions(categoryRecords.value),value:Number(categoryFilter.value)||0,defaultValue:0,
    negatable:true,negated:negated.value.category},
  {id:'amount',label:t('librefinance', 'Total'),icon:mdiCashMultiple,type:'amount',
    value:{...amountRange.value},defaultValue:{min:0,max:0},
    parse:parseFilterAmount,format:minor=>w.amountInput(minor)},
])
function updateFilter(id,value){
  if(id==='kind')invoiceFilter.value=value
  else if(id==='status')invoiceStatus.value=value
  else if(id==='issue')issuePeriod.value={...value}
  else if(id==='due')duePeriod.value={...value}
  else if(id==='contact')contactFilter.value=Number(value)||0
  else if(id==='category')categoryFilter.value=Number(value)||0
  else if(id==='amount')amountRange.value={min:value.min||0,max:value.max||0,op:value.op||'between'}
}
function negateFilter(id,value){
  negated.value={...negated.value,[id]:value}
}
watch([activeId,invoiceFilter,invoiceStatus,invoiceSearch,issuePeriod,duePeriod,contactFilter,categoryFilter,amountRange,exclude,order],async()=>{
  invoices.value=[]
  invoiceNext.value=null
  invoiceNextKey.value=null
  closeDetails(false)
  newInvoice.value=false
  await load()
  await openFocusedInvoice()
},{immediate:true})
// Opening a detailed document must run after the initial active-space watcher,
// which resets forms while resolving the authorized workspace data.
function selectCreationKind(value) {
  if (!['invoice','bill'].includes(value)) return
  creationKind.value=value
  duplicateCategoryId.value=null
  duplicateSource.value=''
  form.value={number:'',kind:value,contactId:0,attributedContactId:0,attributedContactTouched:false,country:'',region:'',
     issueOn:today,dueOn:today,lines:[newLine()],customFields:{}}
  creationStep.value='details'
}
watch(() => flow?.newDetailed.value, requested => {
  if (!requested || !w.writable.value || !w.activeId.value) return
  creationStep.value='choose'
  newInvoice.value=true
  flow.newDetailed.value=false
}, { immediate:true })
onBeforeUnmount(()=>{++generation;++detailVersion})
function openLinkedObligation() {
  if(!canReadObligations.value||!chosenObligationId.value||!chosen.value)return
  focusedObligation.value={spaceId:Number(activeId.value),
    id:Number(chosenObligationId.value)}
  closeDetails(false)
  if(flow)flow.showAccounts()
  else navigate('obligations')
}
</script>
<template>
  <div class="lf-view">
    <LfPageHeader v-if="!embedded" :title="tab === 'taxes' ? t('librefinance', 'Tax rules')
        : (isPurchase ? t('librefinance', 'Purchase documents') : t('librefinance', 'Sales invoices'))"
      :eyebrow="tab === 'taxes' ? t('librefinance', 'TAX CONFIGURATION') : t('librefinance', 'INVOICES')"
      :description="tab === 'taxes'
        ? t('librefinance', 'Configure calculation rules, jurisdiction and validity. This section does not issue fiscal documents.')
        : t('librefinance', 'Register sales and purchases with items and taxes. When confirmed, the amount appears in Financial movements.')">
      <template #actions>
        <NcButton v-if="tab === 'taxes' ? manager : writable" variant="primary"
          @click="tab==='taxes'?newRule=true:newInvoice=true">
          <template #icon><NcIconSvgWrapper :path="mdiPlus" :size="20" /></template>
          {{tab==='taxes'?t('librefinance', 'New rule'):(isPurchase?t('librefinance', 'New purchase invoice'):t('librefinance', 'New sales invoice'))}}
        </NcButton>
      </template>
    </LfPageHeader>
    <NcNoteCard v-if="tab==='taxes'" type="info">
      {{ t('librefinance', 'Configured rules are tax parameters; they do not represent fiscal qualification.') }}
    </NcNoteCard>
    <NcNoteCard v-if="error" type="error" role="alert">{{error}}</NcNoteCard>
    <NcNoteCard v-if="success" type="success" role="status">{{success}}</NcNoteCard>
    <section v-if="tab==='invoices'" :class="{ 'lf-surface': !embedded }">
      <div v-if="showInvoiceFilters" class="lf-section-heading">
        <h2>{{ invoiceFilter === 'all' ? t('librefinance', 'Registered invoices')
          : invoiceFilter === 'bill' ? t('librefinance', 'Registered purchases') : t('librefinance', 'Registered sales') }}</h2>
      </div>
      <LfFilterBar v-if="showInvoiceFilters" id="lf-invoice" :search="invoiceSearch"
        :search-label="t('librefinance', 'Search invoices')"
        :placeholder="t('librefinance', 'Number or contact')"
        :filters="filterDescriptors" :disabled="busy && !invoices.length"
        @update:search="value => { invoiceSearch = value }"
        @open-filter="id => { if (id === 'contact') loadOtherContacts() }"
        @update="updateFilter" @negate="negateFilter" @clear="clearFilters" />
      <div v-if="busy && !invoices.length" class="lf-loading" role="status">
        {{ t('librefinance', 'Loading invoices…') }}
      </div>
      <LfDataTable v-else-if="invoices.length" id="lf-invoice-table" :columns="tableColumns" :rows="invoices"
        :row-key="invoice => invoice.id" :layout="table.layout.value"
        :sort-key="table.sortKey.value" :sort-direction="table.sortDirection.value"
        @update:layout="value => { table.layout.value = value }" @sort="table.sort">
        <template #cell-number="{ row: invoice }">{{invoice.number}}</template>
        <template #cell-kind="{ row: invoice }">{{invoice.kind==='invoice'?t('librefinance', 'Sale'):t('librefinance', 'Purchase')}}</template>
        <template #cell-contact="{ row: invoice }"><LfContactName v-if="invoice.contact_id" :id="invoice.contact_id" /><template v-else>—</template></template>
        <template #cell-status="{ row: invoice }"><span class="lf-state">{{commercialStatus(invoice.status, invoice.kind)}}</span></template>
        <template #cell-issue_on="{ row: invoice }"><time :datetime="invoice.issue_on">{{ formatLedgerDate(invoice.issue_on) }}</time></template>
        <template #cell-due_on="{ row: invoice }"><time :datetime="invoice.due_on">{{ formatLedgerDate(invoice.due_on) }}</time></template>
        <template #cell-total_minor="{ row: invoice }">{{money(invoice.total_minor, invoice)}}<span class="lf-narrow-only"><span class="lf-state">{{commercialStatus(invoice.status, invoice.kind)}}</span></span></template>
        <template #cell-paid_minor="{ row: invoice }">{{money(invoice.paid_minor, invoice)}}</template>
        <template #cell-category="{ row: invoice }"><LfCategory :category-id="invoice.category_id" /></template>
        <template #actions="{ row: invoice }">
        <NcActions force-menu data-testid="invoice-actions"
          :aria-label="t('librefinance', 'Actions for {document}', { document: invoice.number }, { escape: false, sanitize: false })">
          <NcActionButton close-after-click data-testid="invoice-details-open" @click="showInvoice(invoice.id)">
            <template #icon><NcIconSvgWrapper :path="mdiInformationOutline" :size="20" /></template>
            {{ t('librefinance', 'View details') }}
          </NcActionButton>
          <NcActionButton v-if="writable&&invoice.status==='draft'" close-after-click data-testid="invoice-edit-open"
            @click="editFromRow(invoice)">
            <template #icon><NcIconSvgWrapper :path="mdiPencil" :size="20" /></template>
            {{ t('librefinance', 'Edit') }}
          </NcActionButton>
          <NcActionButton v-if="writable&&['invoice','bill'].includes(invoice.kind)" close-after-click
            data-testid="invoice-duplicate" @click="duplicateInvoice(invoice)">
            <template #icon><NcIconSvgWrapper :path="mdiContentCopy" :size="20" /></template>
            {{ t('librefinance', 'Duplicate document') }}
          </NcActionButton>
          <NcActionButton v-if="writable&&invoice.status==='draft'" close-after-click @click="removeFromRow(invoice)">
            <template #icon><NcIconSvgWrapper :path="mdiDelete" :size="20" /></template>
            {{ t('librefinance', 'Remove draft') }}
          </NcActionButton>
        </NcActions>
        </template>
      </LfDataTable>
      <NcEmptyContent v-else-if="!error"
        :name="hasOtherDocs || hasFilters ? t('librefinance', 'No invoices match this filter') : t('librefinance', 'No invoices registered')"
        :description="hasFilters ? '' : hasOtherDocs
          ? t('librefinance', 'Use the Type filter and choose All to view the other records.')
          : t('librefinance', 'Use New invoice to record a sale or purchase. Confirming the invoice creates the corresponding amount in Financial movements.')">
        <template v-if="hasFilters" #action>
          <NcButton @click="clearFilters">{{ t('librefinance', 'Clear filters') }}</NcButton>
        </template>
      </NcEmptyContent>
      <div v-if="invoiceNext" class="lf-table-footer">
        <NcButton :disabled="busy" @click="more('invoice')">{{ t('librefinance', 'Load more') }}</NcButton>
      </div>
      <InvoiceRecurrence :key="'rec-' + activeId" :space-id="Number(activeId)"
        :taxes="taxChoices" :can-write="Boolean(writable)"
        :parse-money="w.parseMoney" :format-money="(minor, doc) => money(minor, doc)"
        @changed="load()" />
    </section>
    <section v-else class="lf-surface">
      <div class="lf-section-heading"><h2>{{ t('librefinance', 'Tax calculation rules') }}</h2></div>
      <div v-if="taxes.length" class="lf-table-scroll"><table class="lf-data-table">
        <thead><tr><th>{{ t('librefinance', 'Code') }}</th>
            <th class="lf-col-secondary">{{ t('librefinance', 'Jurisdiction') }}</th>
            <th class="lf-col-secondary">{{ t('librefinance', 'Type') }}</th>
          <th>{{ t('librefinance', 'Tax rate') }}</th>
            <th>{{ t('librefinance', 'Validity') }}</th>
            <th class="lf-col-detail">{{ t('librefinance', 'Source') }}</th></tr></thead>
        <tbody><tr v-for="tax in taxes" :key="tax.id">
          <td class="lf-col-wrap"><strong>{{tax.code}} · {{tax.label}}</strong></td>
          <td class="lf-col-secondary">{{tax.country}} {{tax.region||''}}</td><td class="lf-col-secondary">{{ ruleKinds.find(option => option.value === tax.kind)?.label || tax.kind }}</td>
          <td>{{ percentDisplay(tax.rate_bps) }} {{tax.inclusive?t('librefinance', '(included)'):''}}</td>
          <td>{{ t('librefinance', '{start} to {end}', { start: formatLedgerDate(tax.valid_from), end: tax.valid_through ? formatLedgerDate(tax.valid_through) : t('librefinance', 'indefinite') }, { escape: false, sanitize: false }) }}</td>
          <td class="lf-col-wrap lf-col-detail">{{tax.source_ref}}</td>
        </tr></tbody>
      </table></div>
      <NcEmptyContent v-else :name="t('librefinance', 'No rules registered')" />
      <div v-if="taxNext" class="lf-table-footer">
        <NcButton :disabled="busy" @click="more('tax')">{{ t('librefinance', 'Load more rules') }}</NcButton>
      </div>
    </section>

    <NcDialog content-classes="lf-finance-dialog-content" :open="newInvoice"
      :name="t('librefinance', 'New invoice')" size="large"
      @update:open="newInvoice=$event">
      <div v-if="creationStep==='choose'" class="lf-dialog-form">
        <fieldset class="lf-entry-direction">
          <legend>{{ t('librefinance', 'What would you like to record?') }}</legend>
          <div class="lf-entry-direction-options">
            <button type="button" @click="selectCreationKind('invoice')">
              <span><strong>{{ t('librefinance', 'Sale') }}</strong>
                <small>{{ t('librefinance', 'I will charge for products or services') }}</small></span>
            </button>
            <button type="button" @click="selectCreationKind('bill')">
              <span><strong>{{ t('librefinance', 'Purchase') }}</strong>
                <small>{{ t('librefinance', 'I will pay a supplier') }}</small></span>
            </button>
          </div>
        </fieldset>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="newInvoice=false">{{ t('librefinance', 'Cancel') }}</NcButton>
        </div>
      </div>
      <form v-else class="lf-dialog-form" @submit.prevent="create">
        <NcNoteCard v-if="duplicateSource" type="info" data-testid="invoice-duplicate-note">
          {{ t('librefinance', 'Copy of {number}. Review the number and the dates before saving. Payments, charges and fiscal data are not copied.', { number: duplicateSource }, { escape: false, sanitize: false }) }}
        </NcNoteCard>
        <NcButton v-else variant="tertiary" @click="creationStep='choose'">
          {{ isPurchase ? t('librefinance', 'Purchase · Change type') : t('librefinance', 'Sale · Change type') }}
        </NcButton>
        <div class="lf-form-grid">
          <NcTextField v-model="form.number" :label="t('librefinance', 'Number')" maxlength="80" required />
          <p class="lf-muted">{{isPurchase
            ? t('librefinance', 'Describe what you purchased. When confirmed, the amount appears in Accounts payable.')
            : t('librefinance', 'Describe what you sold. When confirmed, the amount appears in Accounts receivable.')}}</p>
          <LfContactSelect id="lf-invoice-contact" v-model="form.contactId"
            :label="t('librefinance', 'Customer or supplier')" />
          <div>
            <LfContactSelect id="lf-invoice-attributed" :model-value="form.attributedContactId"
              @update:model-value="value=>{form.attributedContactId=value;form.attributedContactTouched=true}"
              :label="t('librefinance', 'Attributed customer')" :none="t('librefinance', 'No attributed customer')" />
            <p class="lf-muted">{{ isPurchase
              ? t('librefinance', 'Customer who requested this cost; it counts in the costs of that customer.')
              : t('librefinance', 'Customer or sector this revenue belongs to.') }}</p>
          </div>
          <NcTextField v-model="form.country" :label="t('librefinance', 'Country (ISO 2, required)')" maxlength="2" required />
          <NcTextField v-model="form.region" :label="t('librefinance', 'Region (optional)')" maxlength="32" />
          <LfDateField id="lf-invoice-date" v-model="form.issueOn" :label="t('librefinance', 'Issue date')"
            @validity-change="duplicateDateValid = $event" />
          <LfDateField id="lf-invoice-due" v-model="form.dueOn" :label="t('librefinance', 'Due date')" />
        </div>
        <InvoiceLinesEditor v-model="form.lines" id-prefix="lf-invoice"
          :title="isPurchase ? t('librefinance', 'Purchase items') : t('librefinance', 'Sale items')"
          :tax-options="taxChoices" :component-rules="createComponentRules" :disabled="busy||!writable"
          :more-taxes="Boolean(taxNext)" :price-placeholder="amountPlaceholder"
          v-bind="linePayloadOptions" :format-amount="minor=>money(minor)" attributable
          @add="addLine" @load-taxes="more('tax')" />
        <InvoiceDuplicateCandidates v-if="newInvoice" :key="activeId + ':' + creationKind"
          :kind="creationKind" :contact-id="Number(form.contactId)" :reference="form.number"
          :issue-on="form.issueOn" :date-valid="duplicateDateValid" />
        <CustomFieldsPanel :key="activeId+':'+creationKind+':'+newInvoice"
          v-model="form.customFields" :entity-kind="creationKind" />
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="newInvoice=false">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton variant="primary" type="submit" :disabled="busy">{{ t('librefinance', 'Save draft') }}</NcButton>
        </div>
      </form>
    </NcDialog>
    <NcDialog v-if="editTarget&&editForm" size="large" content-classes="lf-finance-dialog-content"
      :open="true" :name="t('librefinance', 'Edit draft')" @update:open="!$event&&closeEdit()">
      <form class="lf-dialog-form" @submit.prevent="saveEdit">
        <NcNoteCard v-if="editError" type="error" role="alert">{{editError}}</NcNoteCard>
        <NcButton v-if="editStale" variant="secondary" :disabled="busy" @click="reloadEdit">
          {{ t('librefinance', 'Reload latest version') }}
        </NcButton>
        <fieldset :disabled="busy||!writable" style="border:0;margin:0;padding:0;min-width:0">
        <h3>{{editTarget.number}}</h3>
        <div class="lf-form-grid">
          <LfContactSelect id="lf-edit-contact" v-model="editForm.contactId"
            :label="t('librefinance', 'Customer or supplier')" />
          <div>
            <LfContactSelect id="lf-edit-attributed" v-model="editForm.attributedContactId"
              :label="t('librefinance', 'Attributed customer')" :none="t('librefinance', 'No attributed customer')" />
            <p class="lf-muted">{{ editPurchase
              ? t('librefinance', 'Customer who requested this cost; it counts in the costs of that customer.')
              : t('librefinance', 'Customer or sector this revenue belongs to.') }}</p>
          </div>
          <NcTextField v-model="editForm.country" :label="t('librefinance', 'Country (ISO 2, required)')" maxlength="2" required />
          <NcTextField v-model="editForm.region" :label="t('librefinance', 'Region (optional)')" maxlength="32" />
          <LfDateField id="lf-edit-date" v-model="editForm.issueOn" @validity-change="editIssueValid = $event" :label="t('librefinance', 'Issue date')" />
          <LfDateField id="lf-edit-due" v-model="editForm.dueOn" @validity-change="editDueValid = $event" :label="t('librefinance', 'Due date')" />
        </div>
        <InvoiceLinesEditor v-model="editForm.lines" id-prefix="lf-edit"
          :title="editPurchase ? t('librefinance', 'Purchase items') : t('librefinance', 'Sale items')"
          :tax-options="editTaxChoices" :component-rules="editComponentRules" :disabled="busy||!writable"
          :more-taxes="Boolean(taxNext)" :price-placeholder="amountPlaceholder"
          v-bind="linePayloadOptions" :format-amount="minor=>money(minor,editTarget)" attributable
          @add="addEditLine" @load-taxes="more('tax')" />
        <CustomFieldsPanel :key="activeId+':'+editTarget.kind+':'+editTarget.id"
          v-model="editForm.customFields" :entity-kind="editTarget.kind" />
        </fieldset>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="closeEdit">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton variant="primary" type="submit" :disabled="busy||editStale||!writable">{{ t('librefinance', 'Save changes') }}</NcButton>
        </div>
      </form>
    </NcDialog>
    <NcDialog v-if="removeTarget" size="normal" content-classes="lf-finance-dialog-content"
      :open="true" :name="t('librefinance', 'Remove draft')" @update:open="!$event&&closeRemove()">
      <div class="lf-dialog-form">
        <NcNoteCard v-if="removeError" type="error" role="alert">{{removeError}}</NcNoteCard>
        <p>{{ t('librefinance', 'Remove draft {number} from the worklist? The document is kept as an audited record, its number stays reserved, and it can no longer be confirmed.', { number: removeTarget.number }, { escape: false, sanitize: false }) }}</p>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="closeRemove">{{ t('librefinance', 'Keep draft') }}</NcButton>
          <NcButton v-if="removeStale" variant="secondary" :disabled="busy" @click="reloadRemoved">
            {{ t('librefinance', 'Reload latest version') }}
          </NcButton>
          <NcButton variant="error" :disabled="busy||removeStale" @click="confirmRemove">{{ t('librefinance', 'Remove draft') }}</NcButton>
        </div>
      </div>
    </NcDialog>
    <NcDialog size="normal" content-classes="lf-finance-dialog-content" :open="newRule" :name="t('librefinance', 'New tax rule')"
      @update:open="newRule=$event">
      <form class="lf-dialog-form" @submit.prevent="createRule">
        <NcTextField v-model="rule.code" :label="t('librefinance', 'Code')" required maxlength="40" />
        <NcTextField v-model="rule.label" :label="t('librefinance', 'Name')" required maxlength="150" />
        <NcTextField v-model="rule.country" :label="t('librefinance', 'Country (ISO 2)')" maxlength="2" required />
        <NcTextField v-model="rule.region" :label="t('librefinance', 'Optional region')" maxlength="32" />
        <LfSelect id="lf-tax-kind" v-model="rule.kind" :options="ruleKinds" :label="t('librefinance', 'Nature')" />
        <NcTextField v-model="rule.rate" :label="t('librefinance', 'Tax rate (%)')" inputmode="decimal"
          :placeholder="amountPlaceholder" required />
        <NcCheckboxRadioSwitch v-model="rule.inclusive" type="checkbox"
          :disabled="rule.kind==='withholding'">{{ t('librefinance', 'Included in price') }}</NcCheckboxRadioSwitch>
        <div class="lf-form-grid">
          <LfDateField id="lf-tax-from" v-model="rule.from" :label="t('librefinance', 'Start')" />
          <LfDateField id="lf-tax-through" v-model="rule.through" :label="t('librefinance', 'End (optional)')" />
        </div>
        <NcTextField v-model="rule.sourceRef" :label="t('librefinance', 'Regulatory source')"
          maxlength="255" required />
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="newRule=false">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton variant="primary" type="submit" :disabled="busy">{{ t('librefinance', 'Register version') }}</NcButton>
        </div>
      </form>
    </NcDialog>

    <InvoiceChargeDialog :open="Boolean(chargeTarget)" :record="chargeTarget"
      @update:open="chargeTarget=$event?chargeTarget:null" @changed="onChargeChanged" />
    <CashPaymentDialog :open="Boolean(cashTarget)" source="invoice"
      :record="cashTarget" :kind="cashTarget?.kind==='bill'?'payable':'receivable'"
      @update:open="cashTarget=$event?cashTarget:null"
      @paid="onCashPaid" />
    <NcDialog v-if="chosen" :key="chosen.id" size="large" content-classes="lf-finance-dialog-content" :open="true" :name="t('librefinance', 'Invoice details')"
      @update:open="closeDetails($event)">
      <div v-if="chosen" class="lf-dialog-form">
        <NcNoteCard v-if="detailConflict" type="warning" role="alert">{{detailConflict}}</NcNoteCard>
        <div class="lf-invoice-detail-title">
          <h3>{{chosen.number}}</h3>
          <span class="lf-state">{{ commercialStatus(chosen.status, chosen.kind) }}</span>
          <span class="lf-muted">{{ chosen.kind==='bill' ? t('librefinance', 'Purchase') : t('librefinance', 'Sale') }}</span>
        </div>
        <p v-if="chosen.status==='draft'" class="lf-muted">
          {{ isPurchase ? t('librefinance', 'Confirming this document creates a planned outflow in Financial movements. It does not record a payment or issue a fiscal invoice.') : t('librefinance', 'Confirming this document creates a planned inflow in Financial movements. It does not record a receipt or issue a fiscal invoice.') }}
        </p>
        <div v-if="chosenObligationId" class="lf-invoice-linked">
        <p>{{ isPurchase ? t('librefinance', 'Linked payable #{id}. Associating payment requires a valid journal entry; it does not create a second movement.', { id: chosenObligationId }, { escape: false, sanitize: false }) : t('librefinance', 'Linked receivable #{id}. Associating receipt requires a valid journal entry; it does not create a second movement.', { id: chosenObligationId }, { escape: false, sanitize: false }) }}</p>
        <NcButton v-if="canReadObligations" variant="secondary"
          @click="openLinkedObligation">{{ t('librefinance', 'View linked obligation') }}</NcButton>
        </div>
        <NcNoteCard v-else-if="!['draft','removed','archived'].includes(chosen.status)" type="warning">
          {{ t('librefinance', 'Historical invoice without a reconciled obligation. Payment associations require explicit reconciliation before continuing.') }}
        </NcNoteCard>
        <NcNoteCard v-if="chosen.status==='archived'" type="info" data-testid="invoice-archived-note">
          {{ t('librefinance', 'Read-only history of a document deleted in the source system. It is not part of balances, receivables, payables, obligations or reports.') }}
          <template v-if="chosenSourceEvidence?.deletedAt">
            {{ t('librefinance', 'Deleted in the source on {date}.', { date: chosenSourceEvidence.deletedAt }, { escape: false, sanitize: false }) }}
          </template>
        </NcNoteCard>
        <NcNoteCard v-if="chosen.status==='cancelled'" type="info" data-testid="invoice-cancelled-note">
          {{ chosenAccrual
            ? t('librefinance', 'Commercially cancelled. This is not a fiscal cancellation: nothing was refunded or transmitted.')
            : t('librefinance', 'Commercially cancelled. This is not a fiscal cancellation: nothing was refunded, reversed, posted or transmitted.') }}
          <template v-if="chosenCancellation?.reason">
            {{ t('librefinance', 'Reason: {reason}', { reason: chosenCancellation.reason }, { escape: false, sanitize: false }) }}
          </template>
        </NcNoteCard>
        <dl class="lf-invoice-view-grid" data-testid="invoice-detail-draft">
          <div><dt>{{ t('librefinance', 'Customer or supplier') }}</dt><dd><LfContactName :id="chosen.contact_id" /></dd></div>
          <div><dt>{{ t('librefinance', 'Country') }}</dt><dd>{{chosen.country||'—'}}</dd></div>
          <div><dt>{{ t('librefinance', 'Region') }}</dt><dd>{{chosen.region||'—'}}</dd></div>
          <div><dt>{{ t('librefinance', 'Issue date') }}</dt><dd><time :datetime="chosen.issue_on">{{ formatLedgerDate(chosen.issue_on) }}</time></dd></div>
          <div><dt>{{ t('librefinance', 'Due date') }}</dt><dd><time :datetime="chosen.due_on">{{ formatLedgerDate(chosen.due_on) }}</time></dd></div>
          <div v-if="!categoryEditable"><dt>{{ t('librefinance', 'Attributed customer') }}</dt>
            <dd data-testid="invoice-attributed"><LfContactName v-if="chosen.attributed_contact_id" :id="chosen.attributed_contact_id" />
              <template v-else>—</template></dd></div>
          <div v-if="!categoryEditable"><dt>{{ t('librefinance', 'Category') }}</dt>
            <dd data-testid="invoice-category"><LfCategory :category-id="chosen.category_id" :empty="t('librefinance', 'No category')" /></dd></div>
          <div v-if="chosenAccrual"><dt>{{ t('librefinance', 'Accounting') }}</dt>
            <dd data-testid="invoice-accrual">{{ chosenAccrual.reason
              ? t('librefinance', 'Waiting to be posted: {reason}', { reason: accrualReason(chosenAccrual.reason) }, { escape: false, sanitize: false })
              : chosenAccrual.journalId ? (chosenAccrual.opening ? t('librefinance', 'In the opening balance') : t('librefinance', 'Recorded at the issue')) : t('librefinance', 'Undone by the cancellation') }}</dd></div>
        </dl>
        <form v-if="categoryEditable" class="lf-category-form lf-invoice-category-form" data-testid="invoice-category-form"
          @submit.prevent="saveCategory" @keydown.esc="categoryEscape">
          <NcNoteCard v-if="categoryProblem" type="error" role="alert">{{categoryProblem}}</NcNoteCard>
          <LfSelect id="lf-invoice-category" v-model="chosenCategoryId" :label="t('librefinance', 'Category')"
            :options="chosenCategoryOptions" />
          <NcButton type="submit" variant="secondary"
            :disabled="categorySaving||detailLoading||Number(chosenCategoryId)===(Number(chosen.category_id)||0)">
            {{ t('librefinance', 'Save category') }}
          </NcButton>
        </form>
        <form v-if="categoryEditable" class="lf-category-form lf-invoice-category-form" data-testid="invoice-attributed-form"
          @submit.prevent="saveAttribution" @keydown.esc="categoryEscape">
          <NcNoteCard v-if="attributionProblem" type="error" role="alert">{{attributionProblem}}</NcNoteCard>
          <LfContactSelect id="lf-invoice-detail-attributed" v-model="chosenAttributedId"
            :label="t('librefinance', 'Attributed customer')" :none="t('librefinance', 'No attributed customer')" />
          <NcButton type="submit" variant="secondary"
            :disabled="attributionSaving||detailLoading||Number(chosenAttributedId)===(Number(chosen.attributed_contact_id)||0)">
            {{ t('librefinance', 'Save attributed customer') }}
          </NcButton>
        </form>
        <section v-if="chosenSourceEvidence" class="lf-detail-section" data-testid="invoice-source-evidence">
          <h4>{{ t('librefinance', 'Original source evidence') }}</h4>
          <dl class="lf-invoice-view-grid">
            <div><dt>{{ t('librefinance', 'Original document number') }}</dt>
              <dd data-testid="invoice-source-number">{{chosenSourceEvidence.number||'—'}}</dd></div>
            <div v-if="chosenSourceEvidence.status"><dt>{{ t('librefinance', 'Original status') }}</dt>
              <dd>{{ sourceStatusLabel(chosenSourceEvidence.status) }}</dd></div>
            <div v-if="chosenSourceEvidence.orderReference"><dt>{{ t('librefinance', 'Verified order reference') }}</dt>
              <dd data-testid="invoice-source-order">{{chosenSourceEvidence.orderReference}}</dd></div>
            <div v-if="chosenSourceEvidence.reference"><dt>{{ t('librefinance', 'Source reference') }}</dt>
              <dd>{{chosenSourceEvidence.reference}}</dd></div>
            <div v-if="chosenSourceEvidence.notes" class="lf-invoice-view-grid__full"><dt>{{ t('librefinance', 'Original notes') }}</dt>
              <dd data-testid="invoice-source-notes" class="lf-detail-notes">{{chosenSourceEvidence.notes}}</dd></div>
          </dl>
        </section>
        <section v-if="chosenLines.length" class="lf-invoice-items" data-testid="invoice-detail-lines">
          <h4>{{ isPurchase ? t('librefinance', 'Purchase items') : t('librefinance', 'Sale items') }}</h4>
          <div class="lf-invoice-items__scroll"><table class="lf-invoice-items__view">
            <thead><tr>
              <th>{{ t('librefinance', 'Description') }}</th>
              <th class="lf-invoice-items__number">{{ t('librefinance', 'Quantity') }}</th>
              <th class="lf-invoice-items__number">{{ t('librefinance', 'Unit price') }}</th>
              <th v-if="chosenHasTaxes">{{ t('librefinance', 'Tax') }}</th>
              <th class="lf-invoice-items__number">{{ t('librefinance', 'Total') }}</th>
            </tr></thead>
            <tbody><tr v-for="(line,index) in chosenLines" :key="line.id||index">
              <td><span class="lf-invoice-items__description">{{line.description}}</span>
                <small v-if="line.attributed_contact_id" class="lf-muted lf-invoice-items__attributed" data-testid="invoice-line-attributed">
                  {{ t('librefinance', 'Attributed customer') }}: <LfContactName :id="line.attributed_contact_id" /></small>
                <details v-if="chosenComponentLines[index]?.persisted" class="lf-invoice-items__tax-details">
                  <summary>{{ t('librefinance', 'Tax and discount details') }}</summary>
                  <InvoiceTaxComponents readonly :model-value="chosenComponentLines[index]" :index="index"
                    :format-amount="minor=>money(minor, chosen)" />
                </details>
              </td>
              <td class="lf-invoice-items__number">{{line.quantity}}</td>
              <td class="lf-invoice-items__number">{{money(line.unit_price_minor, chosen)}}</td>
              <td v-if="chosenHasTaxes">{{lineTaxLabel(line)}}</td>
              <td class="lf-invoice-items__number">{{money(line.total_minor, chosen)}}</td>
            </tr></tbody>
          </table></div>
        </section>
        <div class="lf-invoice-items__footer">
          <dl class="lf-invoice-totals" data-testid="invoice-totals">
            <div v-if="Number(chosen.tax_minor)||Number(chosen.withheld_minor)"><dt>{{ t('librefinance', 'Subtotal') }}</dt>
              <dd>{{money(chosen.subtotal_minor, chosen)}}</dd></div>
            <div v-if="Number(chosen.tax_minor)"><dt>{{ t('librefinance', 'Taxes') }}</dt>
              <dd>{{money(chosen.tax_minor, chosen)}}</dd></div>
            <div v-if="Number(chosen.withheld_minor)"><dt>{{ t('librefinance', 'Withheld') }}</dt>
              <dd>{{money(-chosen.withheld_minor, chosen)}}</dd></div>
            <div class="lf-invoice-totals__total"><dt>{{ t('librefinance', 'Total') }}</dt>
              <dd>{{money(chosen.total_minor, chosen)}}</dd></div>
            <div v-if="Number(chosen.paid_minor)"><dt>{{ t('librefinance', 'Settled') }}</dt>
              <dd>{{money(chosen.paid_minor, chosen)}}</dd></div>
            <div data-testid="invoice-outstanding"><dt>{{ t('librefinance', 'Outstanding') }}</dt>
              <dd>{{money(chosen.remaining_minor??(chosen.total_minor-chosen.paid_minor), chosen)}}</dd></div>
          </dl>
        </div>
        <LfCustomFieldValues :key="activeId+':'+chosen.kind+':'+chosen.id" :entity-kind="chosen.kind"
          :values="chosen.custom_fields" />
        <InvoicePaymentReversals :record="chosen" :allocations="chosenAllocations" :reversals="chosenReversals"
          :can-reverse="Boolean(manager)&&['partially_paid','paid'].includes(chosen.status)"
          :money="money" @reversed="onPaymentReversed" />
        <p v-if="Number(chosen.historical_paid_minor)>0" class="lf-muted" data-historical-evidence>
          {{ t('librefinance', 'Imported history: {amount} was paid before the import. This is source evidence only; it is not a payment recorded here and no collection is sent.', { amount: money(chosen.historical_paid_minor, chosen) }, { escape: false, sanitize: false }) }}
        </p>
        <section v-if="chosenHistoricalPayments.length" class="lf-detail-section" data-testid="invoice-historical-payments">
          <h4>{{ t('librefinance', 'Source payment history (imported)') }}</h4>
          <p class="lf-muted">{{ t('librefinance', 'Dated payments recorded in the original system. This is read-only history: it is not a payment made here, and it does not change the outstanding amount or any balance.') }}</p>
          <ul class="lf-detail-list">
            <li v-for="p in chosenHistoricalPayments" :key="p.sourceId" data-testid="invoice-historical-payment">
              <span><time :datetime="p.bookingDate">{{ formatLedgerDate(p.bookingDate) }}</time>
                · {{p.direction==='out'?t('librefinance', 'Disbursement'):t('librefinance', 'Receipt')}}</span>
              <strong>{{money(p.amountMinor, chosen)}}</strong>
            </li>
          </ul>
        </section>
        <InvoicePartySnapshot :invoice-id="Number(chosen.id)" :status="String(chosen.status)"
          :key="'party-' + activeId + ':' + chosen.id + ':' + chosen.status" />
        <InvoiceDuplicateCandidates :invoice-id="Number(chosen.id)" @inspect="showInvoice($event)" />
        <div v-if="chosen.status==='draft'&&(manager||writable)" class="lf-invoice-detail-actions">
          <template v-if="writable">
            <NcButton variant="error" :disabled="busy || detailLoading" @click="beginRemove">
              {{ t('librefinance', 'Remove draft') }}
            </NcButton>
            <NcButton v-if="chosenEditable" variant="secondary" :disabled="busy || detailLoading" @click="beginEdit">
              {{ t('librefinance', 'Edit draft') }}
            </NcButton>
          </template>
          <NcButton v-if="manager" variant="primary"
            :disabled="busy || detailLoading" @click="issue">{{isPurchase?t('librefinance', 'Confirm purchase'):t('librefinance', 'Confirm sale')}}</NcButton>
        </div>
        <template v-if="writable&&chosenObligationId&&['issued','partially_paid'].includes(chosen.status)">
          <NcNoteCard v-if="Number(chosen.tax_minor)||Number(chosen.withheld_minor)"
            type="warning">
            {{ t('librefinance', 'This document contains taxes or withholdings. It is not safe to post the gross total as income or expense. Record the correct tax entries in Accounting journals and use Link previously recorded movement.') }}
          </NcNoteCard>
          <div class="lf-invoice-detail-actions">
            <NcButton v-if="!allocated" variant="secondary" :disabled="busy || detailLoading" @click="allocated=true">
              {{ t('librefinance', 'Link previously recorded movement') }}
            </NcButton>
            <NcButton v-if="!isPurchase" variant="secondary" :disabled="busy || detailLoading" @click="beginCharge">
              {{ t('librefinance', 'Charge by Pix or boleto') }}
            </NcButton>
            <NcButton v-if="!(Number(chosen.tax_minor)||Number(chosen.withheld_minor))" variant="primary"
              :disabled="busy || detailLoading" @click="beginCashPayment">
              {{isPurchase?t('librefinance', 'Record payment'):t('librefinance', 'Record receipt')}}
            </NcButton>
          </div>
          <form v-if="allocated" class="lf-dialog-form" @submit.prevent="allocate">
            <NcNoteCard type="info">
              {{ t('librefinance', 'Select a posted movement with the same amount and financial account. The association does not move money again.') }}
            </NcNoteCard>
            <LfSelect id="lf-invoice-bank" v-model="allocation.bankAccountId"
              :label="t('librefinance', 'Financial account')" :options="bankChoices" />
            <NcTextField v-model="allocation.amount" :label="t('librefinance', 'Movement amount')"
              inputmode="decimal" required />
            <LfSelect id="lf-invoice-journal" v-model="allocation.journalId"
              :label="t('librefinance', 'Posted journal entry')" :options="journalChoices" />
            <NcNoteCard v-if="!journalChoices.length" type="warning">
              {{ t('librefinance', 'No matching entry on loaded pages. If payment has not been posted, record it in Accounting journals and return to this document.') }}
            </NcNoteCard>
            <div class="lf-form-actions">
              <NcButton v-if="nextBeforeId" variant="tertiary"
                :disabled="busy" @click="loadMore">{{ t('librefinance', 'Load earlier entries') }}</NcButton>
              <NcButton variant="tertiary" @click="closeDetails(false);navigate('transactions')">
                {{ t('librefinance', 'Open accounting journals') }}
              </NcButton>
              <NcButton variant="primary" type="submit"
                :disabled="busy||detailLoading||!journalChoices.some(row=>row.value===Number(allocation.journalId))">
                {{ t('librefinance', 'Associate without duplicating movement') }}
              </NcButton>
            </div>
          </form>
        </template>
        <details class="lf-invoice-files" data-testid="invoice-files">
          <summary>{{ t('librefinance', 'Files') }}</summary>
          <EvidenceLinkPanel :key="activeId + ':' + chosen.id" :space-id="Number(activeId)"
            subject-type="document" :subject-id="'invoice:' + chosen.id" :subject-label="chosen.number"
            :can-link="writable" :can-revoke="manager"
            :upload-kind="chosen.kind === 'bill' ? 'supplier_document' : ''" />
        </details>
        <NcButton v-if="manager&&chosenObligationId&&chosen.status==='issued'" variant="error"
          data-testid="invoice-cancel-open" :disabled="busy || detailLoading" @click="beginCancel">
          {{ isPurchase ? t('librefinance', 'Cancel purchase') : t('librefinance', 'Cancel sale') }}
        </NcButton>
      </div>
    </NcDialog>
    <NcDialog v-if="cancelTarget" size="normal" content-classes="lf-finance-dialog-content"
      :open="true" :name="cancelTarget.kind==='bill'?t('librefinance', 'Cancel purchase'):t('librefinance', 'Cancel sale')"
      @update:open="!$event&&closeCancel()">
      <form class="lf-dialog-form" data-testid="invoice-cancel-dialog" @submit.prevent="confirmCancel">
        <NcNoteCard v-if="cancelError" type="error" role="alert">{{cancelError}}</NcNoteCard>
        <p>{{ t('librefinance', 'Cancel document {number} and its linked obligation? This is a commercial cancellation only: nothing is refunded and no fiscal cancellation is created. If the revenue or expense was recorded at the issue, that entry is reversed. The document stays on record. It cannot be undone.', { number: cancelTarget.number }, { escape: false, sanitize: false }) }}</p>
        <NcTextField v-model="cancelReason" :label="t('librefinance', 'Cancellation reason')" required maxlength="500" />
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="closeCancel">{{ t('librefinance', 'Keep document') }}</NcButton>
          <NcButton v-if="cancelStale" variant="secondary" :disabled="busy" @click="reloadCancelled">
            {{ t('librefinance', 'Reload latest version') }}
          </NcButton>
          <NcButton variant="error" type="submit" data-testid="invoice-cancel-confirm"
            :disabled="busy||cancelStale||!cancelReason.trim()">{{ t('librefinance', 'Confirm cancellation') }}</NcButton>
        </div>
      </form>
    </NcDialog>
  </div>
</template>
