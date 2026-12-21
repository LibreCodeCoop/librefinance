<!-- SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
import { businessToday } from '../date.js'
import { computed, inject, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import { ledgerLocale, resolveMoneyContext, parseContextMoney } from '../money.js'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcPopover from '@nextcloud/vue/components/NcPopover'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import { mdiPlus, mdiPencilOutline, mdiDeleteOutline, mdiFilterVariant, mdiBankOutline, mdiCash,
  mdiFolderOutline, mdiChevronRight, mdiChevronDown, mdiFileTreeOutline } from '@mdi/js'
import LfSelect from '../components/LfSelect.vue'
import CustomFieldsPanel from '../components/CustomFieldsPanel.vue'
import LfPageHeader from '../components/LfPageHeader.vue'
import LfSortableHeader from '../components/LfSortableHeader.vue'
import { useLoadedSort } from '../composables/useLoadedSort.js'
import { useUrlFilters } from '../composables/useUrlFilters.js'
import { oneOf, text } from '../urlFilters.js'
import { financeApi, financeError } from '../services/api.js'

// Actionable messages for fixed hierarchy codes; anything else keeps the generic mapping.
function hierarchyError(e) {
  const code = e?.response?.data?.error
  if (code === 'account_in_use') {
    return t('librefinance', 'This account has references, such as journal entries, bank movements or child accounts, so it must remain as it is.')
  }
  if (code === 'invalid_parent') {
    return t('librefinance', 'Choose a parent group in this workspace with a compatible account class that does not create a cycle.')
  }
  if (code === 'account_has_children') {
    return t('librefinance', 'A group that still has child accounts must remain a group.')
  }
  if (code === 'hierarchy_too_deep') {
    return t('librefinance', 'The account hierarchy is too deep. Choose a parent closer to the top.')
  }
  if (code === 'account_reference_busy') {
    return t('librefinance', 'Another change is using this account right now. Wait a moment and try again.')
  }
  if (code === 'parent_not_group') {
    return t('librefinance', 'The selected parent is not a group. Choose a group account as the parent.')
  }
  if (code === 'parent_class_mismatch') {
    return t('librefinance', 'The parent account class is not compatible with this account. Choose a parent with a compatible class.')
  }
  if (code === 'hierarchy_cycle') {
    return t('librefinance', 'This change would create a cycle in the hierarchy. Choose a different parent.')
  }
  if (code === 'account_create_request_consumed') return consumedMessage()
  return financeError(e)
}
function consumedMessage() {
  return t('librefinance', 'The account from the previous attempt was deleted, so that request cannot create it again. Use Start a new request to create it with a new request token; your fields are kept.')
}
// Template preview/apply codes; anything else falls back to the hierarchy mapping.
function templateError(e) {
  const code = e?.response?.data?.error
  if (code === 'preview_stale' || code === 'concurrent_change') {
    return t('librefinance', 'The book changed after this preview. Review the template again before applying it.')
  }
  if (code === 'template_code_conflict') {
    return t('librefinance', 'An account with a code from this template already exists with different settings. Review the conflicting account in the chart of accounts.')
  }
  if (code === 'invalid_parent') {
    return t('librefinance', 'Enable the required group in the chart of accounts, then preview the template again.')
  }
  if (code === 'confirmation_required') {
    return t('librefinance', 'Confirm the preview before applying the template.')
  }
  return hierarchyError(e)
}
const props = defineProps({ bankOnly: { type: Boolean, default: false } })
const w = inject('lfWorkspace')
const { activeId, accounts, money, manager, refreshCurrent } = w
const navigate = inject('lfNavigate')
function openPaymentSettings() {
  navigate('paymentMethods')
}
const dialog = ref(false)
const deleteTarget = ref(null)
const deletePreview = ref(null)
const deleteBusy = ref(false)
const deleteError = ref('')
const deleteReasons = {
  journal_entries: t('librefinance', 'Historical journal entries exist, even if the current balance is zero'),
  category_links: t('librefinance', 'Categories are linked to this account'),
  bank_transactions: t('librefinance', 'Bank statement movements are linked to this account'),
  payment_methods: t('librefinance', 'Payment methods are linked to this account'),
  bank_transfers: t('librefinance', 'Bank transfers are linked to this account'),
  invoice_allocations: t('librefinance', 'Invoice payments or receipts are linked to this account'),
  bank_logo: t('librefinance', 'A logo is linked; remove the image before deleting the account'),
  import_snapshots: t('librefinance', 'Imported source balances and identifiers exist'),
  import_mappings: t('librefinance', 'A link to imported source records exists'),
}
async function confirmDelete(account) {
  deleteTarget.value = account
  deletePreview.value = null
  deleteError.value = ''
  deleteBusy.value = true
  try {
    deletePreview.value = await financeApi('librefinance', Number(activeId.value),
      '/accounts/' + account.id + '/deletion', 'GET')
  } catch (e) { deleteError.value = financeError(e) }
  finally { deleteBusy.value = false }
}
async function deleteAccount() {
  if (!deleteTarget.value || !deletePreview.value?.canDelete || deleteBusy.value) return
  deleteBusy.value = true
  deleteError.value = ''
  try {
    await financeApi('librefinance', Number(activeId.value),
      '/accounts/' + deleteTarget.value.id, 'DELETE')
    await refreshCurrent()
    deleteTarget.value = null
    deletePreview.value = null
  } catch (e) {
    // A reference could have been written after preview; the server is final.
    deleteError.value = financeError(e)
    deletePreview.value = null
  } finally { deleteBusy.value = false }
}
const working = ref(false)
const problem = ref('')
const filter = ref('all')
const search = ref('')
const localSort = useLoadedSort('code')
const blankDetails = () => ({
  institutionName: '', institutionCode: '', branchNumber: '',
  accountNumber: '', accountType: '', iban: '', swiftBic: '',
})
const bankFields = [
  ['institutionName', t('librefinance', 'Financial institution'), 150],
  ['institutionCode', t('librefinance', 'Institution code'), 40],
  ['branchNumber', t('librefinance', 'Branch'), 40],
  ['accountNumber', t('librefinance', 'Account number'), 70],
  ['accountType', t('librefinance', 'Account type'), 32],
  ['iban', t('librefinance', 'IBAN (international)'), 34],
  ['swiftBic', t('librefinance', 'SWIFT/BIC'), 11],
]
const form = ref({ id: 0, code: '', name: '', class: 'asset',
  isBank: true, active: true, bankDetails: blankDetails(), logo_version: null,
  group: false, parentId: '0', originalGroup: false, originalParentId: '0' })
const logoData = ref('')
const logoProblem = ref('')
const logoBusy = ref(false)
// True while the selected file of the current form is still being read, so a save
// can never snapshot an empty logo and silently skip the upload.
const logoReading = ref(false)
let logoReadToken = 0
// Token of the read whose bytes are currently held in logoData (separate from the pending read).
let logoDataToken = 0
function bankLogoUrl(account) {
  return account?.logo_version && activeId.value
    ? generateUrl('/apps/librefinance/api/spaces/' + Number(activeId.value)
      + '/accounts/' + Number(account.id) + '/logo?v=' + Number(account.logo_version))
    : ''
}
const invalidImageFormat = () => t('librefinance', 'Invalid format.')
async function selectBankLogo(event) {
  const file = event.target.files?.[0]
  event.target.value = ''
  if (!file) return
  logoProblem.value = ''
  if (!['image/png','image/jpeg','image/webp'].includes(file.type)
      || file.size > 524288 || !file.size) {
    logoProblem.value = t('librefinance', 'Select a PNG, JPG or WebP image up to 512 KB.')
    return
  }
  const readToken = ++logoReadToken
  logoReading.value = true
  try {
    const data = await new Promise((resolve,reject)=>{
      const reader = new FileReader()
      reader.onload = () => resolve(String(reader.result))
      reader.onerror = () => reject(new Error(t('librefinance', 'Failed to read the image.')))
      reader.readAsDataURL(file)
    })
    const match = /^data:image\/(?:png|jpeg|webp);base64,([A-Za-z0-9+/=]+)$/.exec(data)
    if (!match) throw new Error(invalidImageFormat())
    if (readToken === logoReadToken) { logoData.value = match[1]; logoDataToken = readToken }
  } catch(e) { if (readToken === logoReadToken) logoProblem.value = e.message }
  finally { if (readToken === logoReadToken) logoReading.value = false }
}
async function removeBankLogo() {
  if (!form.value.id || logoBusy.value || working.value) return
  logoBusy.value = true
  logoProblem.value = ''
  // A pending read or staged selection is kept until DELETE succeeds: if DELETE fails the
  // saved logo remains and the user's selection must still apply.
  const startToken = logoReadToken
  // The editor that started the DELETE: another account's editor opened meanwhile must not
  // receive this account's preview change, staged-file reset or error.
  const owner = form.value
  const owns = () => form.value === owner
  try {
    await financeApi('librefinance',Number(activeId.value),
      '/accounts/' + Number(owner.id) + '/logo','DELETE')
    owner.logo_version = null
    // The deleted upload can no longer be confirmed: drop its refresh expectation so a later
    // Save is not blocked. A newer selection sets a fresh pending state when it uploads.
    owner.logoRefreshPending = false
    owner.logoExpectedVersion = null
    owner.logoPreUploadVersion = null
    owner.logoEarlierVersions = []
    if (owns()) {
      // Staged bytes from a selection made at or before the click are discarded even when a newer
      // read has started (it may still fail); bytes from a newer completed selection are kept.
      if (logoDataToken <= startToken) logoData.value = ''
      // A pending read from before the click can no longer restore logoData; a newer one stays valid.
      if (logoReadToken === startToken) {
        logoReadToken++
        logoReading.value = false
      }
    }
    // Keep the editor mounted: a full refresh would swap the view for the loading screen and
    // discard a newer logo selection made while the DELETE was pending.
    await refreshCurrent({ preserveView: true })
  } catch(e) { if (owns()) logoProblem.value = financeError(e) }
  finally { logoBusy.value = false }
}
const filters = [
  { value: 'all', label: t('librefinance', 'All classes') },
  { value: 'asset', label: t('librefinance', 'Asset') }, { value: 'liability', label: t('librefinance', 'Liability') },
  { value: 'equity', label: t('librefinance', 'Equity') }, { value: 'revenue', label: t('librefinance', 'Revenue') },
  { value: 'expense', label: t('librefinance', 'Expense') },
]
// Class filter and search stay in the URL (reload and shared links keep them).
useUrlFilters({
  class: { default: 'all', parse: oneOf(filters.map(option => option.value)) },
  search: { default: '', parse: text },
}, { class: filter, search })
const explanations = [
  [t('librefinance', 'Asset'), t('librefinance', 'what the organization owns or is owed (e.g. cash and bank accounts)')],
  [t('librefinance', 'Liability'), t('librefinance', 'obligations to pay (e.g. loans and suppliers)')],
  [t('librefinance', 'Equity'), t('librefinance', 'own resources and accumulated results')],
  [t('librefinance', 'Revenue'), t('librefinance', 'what was earned from sales, services or other activities')],
  [t('librefinance', 'Expense'), t('librefinance', 'spending on activities and maintenance')],
]
// Exact, collator-safe sort key for a signed minor-unit amount: a fixed-width digit
// string (sign digit + offset magnitude) so large values never lose precision in Number.
function balanceSortKey(account) {
  const isGroupRow = account.kind === 'group'
  const exact = typeof account.rollup_minor_exact === 'string' && /^-?\d+$/.test(account.rollup_minor_exact)
    ? account.rollup_minor_exact : null
  const raw = exact ?? (isGroupRow ? account.rollup_minor ?? 0 : account.balance_minor)
  let value
  try { value = BigInt(typeof raw === 'number' ? Math.trunc(raw) : String(raw ?? 0)) } catch { value = 0n }
  if (['liability', 'equity', 'revenue'].includes(account.class)) value = -value
  const width = 40
  const offset = 10n ** BigInt(width)
  return value >= 0n
    ? '1' + value.toString().padStart(width, '0')
    : '0' + (offset + value).toString().padStart(width, '0')
}
const listed = computed(() => localSort.order(accounts.value.filter(a =>
  (!props.bankOnly || (a.is_bank && a.class === 'asset'))
  && (props.bankOnly || filter.value === 'all' || a.class === filter.value)
  && (!search.value.trim() || (a.code + ' ' + a.name).toLocaleLowerCase(ledgerLocale())
    .includes(search.value.trim().toLocaleLowerCase(ledgerLocale())))), {
      balance: account => balanceSortKey(account),
    }))
// Hierarchy: only group rows are navigable; posting eligibility is explicit.
const isGroup = account => account.kind === 'group'
const collapsed = ref([])
const treeMode = computed(() => !props.bankOnly && filter.value === 'all' && !search.value.trim())
const rows = computed(() => {
  const items = listed.value
  if (!treeMode.value) return items.map(account => ({ account, depth: 0 }))
  const present = new Set(items.map(account => account.id))
  const children = new Map()
  const roots = []
  for (const account of items) {
    if (account.parent_id && present.has(account.parent_id)) {
      if (!children.has(account.parent_id)) children.set(account.parent_id, [])
      children.get(account.parent_id).push(account)
    } else roots.push(account)
  }
  const out = []
  const seen = new Set()
  const walk = (account, depth) => {
    if (seen.has(account.id)) return
    seen.add(account.id)
    out.push({ account, depth })
    if (!collapsed.value.includes(account.id)) {
      for (const child of children.get(account.id) ?? []) walk(child, depth + 1)
    }
  }
  roots.forEach(account => walk(account, 0))
  return out
})
// A tree with visible descendants is ordered within sibling sets rather than globally.
const siblingSort = computed(() => treeMode.value && rows.value.some(row => row.depth > 0))
const headerActiveColumn = computed(() => localSort.column.value)
const headerAriaSort = column => {
  const state = localSort.ariaSort(column)
  return siblingSort.value && headerActiveColumn.value === column
    && (state === 'ascending' || state === 'descending') ? 'other' : state
}
function toggleBranch(account) {
  collapsed.value = collapsed.value.includes(account.id)
    ? collapsed.value.filter(id => id !== account.id)
    : [...collapsed.value, account.id]
}
const accountsById = computed(() => new Map(accounts.value.map(item => [item.id, item])))
const parentIds = computed(() => new Set(accounts.value.filter(item => item.parent_id).map(item => item.parent_id)))
const hasChildren = account => parentIds.value.has(account.id)
function accountBalance(account) {
  const sign = ['liability', 'equity', 'revenue'].includes(account.class) ? -1 : 1
  const exact = typeof account.rollup_minor_exact === 'string' && /^-?\d+$/.test(account.rollup_minor_exact)
    ? account.rollup_minor_exact : null
  if (exact === null || Number.isSafeInteger(Number(exact))) {
    // `|| 0` normalizes -0 so zero groups never render a minus sign.
    const minor = exact ?? (isGroup(account) ? account.rollup_minor : account.balance_minor)
    return money(minor == null ? Number.NaN : (sign * Number(minor)) || 0, account)
  }
  // Beyond the browser's safe integer range, format exactly with BigInt.
  // Unsupported currency metadata (null precision) has no known scale: unavailable value.
  const context = resolveMoneyContext(w.space.value, account)
  if (!context) return money(Number.NaN, account)
  const { currency, precision } = context
  const amount = BigInt(exact) * BigInt(sign)
  const absolute = amount < 0n ? -amount : amount
  const scale = 10n ** BigInt(precision)
  const locale = ledgerLocale()
  const parts = new Intl.NumberFormat(locale, {
    style: 'currency', currency,
    minimumFractionDigits: precision, maximumFractionDigits: precision,
  }).formatToParts(amount < 0n ? -(absolute / scale) : absolute / scale)
  const fraction = new Intl.NumberFormat(locale, {
    minimumIntegerDigits: Math.max(1, precision), useGrouping: false, maximumFractionDigits: 0,
  }).format(absolute % scale)
  return parts.map(part => part.type === 'fraction' ? fraction : part.value).join('')
}
function descendantIds(id) {
  const ids = new Set([id])
  let grew = true
  while (grew) {
    grew = false
    for (const item of accounts.value) {
      if (item.parent_id && ids.has(item.parent_id) && !ids.has(item.id)) { ids.add(item.id); grew = true }
    }
  }
  return ids
}
const parentOptions = computed(() => {
  const blocked = form.value.id ? descendantIds(form.value.id) : new Set()
  return [{ value: '0', label: t('librefinance', 'None') },
    ...accounts.value
      .filter(a => isGroup(a) && a.class === form.value.class && !blocked.has(a.id)
        && (a.active || String(a.id) === String(form.value.originalParentId)))
      .map(a => ({ value: String(a.id), label: a.code + ' · ' + a.name }))]
})
// An existing account that stays inactive cannot be moved by the server.
// An unconfirmed create is replayed with its exact payload: its immutable code and nature are
// shown and locked until the server confirms the outcome.
const pendingCreateNote = computed(() => {
  const pending = form.value.pendingCreate
  if (!pending) return ''
  const nature = filters.find(item => item.value === pending.payload.class)?.label ?? pending.payload.class
  return t('librefinance', 'The result of the previous attempt to create account {code} ({nature}) is not confirmed. Save again to retry exactly that request; the code and nature stay locked until it is confirmed, and other edits are saved afterwards.',
    { code: pending.payload.code, nature }, { escape: false, sanitize: false })
})
const parentLocked = computed(() => Boolean(form.value.id) && form.value.originalActive === false && !form.value.active)
// A parent must share the account class; never keep a stale selection.
watch(() => form.value.class, () => { if (!form.value.id) form.value.parentId = '0' })
// Explicit action after a consumed token: same fields, a fresh token; never automatic.
function startNewRequest() {
  form.value.clientRequestId = newClientRequestId()
  form.value.tokenConsumed = false
  form.value.pendingCreate = null
  problem.value = ''
}
function create() {
  problem.value = ''
  logoReadToken++
  logoReading.value = false
  logoData.value = ''
  logoProblem.value = ''
  form.value = {
    id: 0, bankDetails: blankDetails(), logo_version: null, code: props.bankOnly ? 'BANK-' + crypto.randomUUID().replaceAll('-', '').slice(0, 20).toUpperCase() : '',
    name: '', class: 'asset', isBank: true, active: true,
    group: false, parentId: '0', originalGroup: false, originalParentId: '0',
    // One idempotency token per new draft: a retry after a lost response reuses it, so the
    // server returns the account it already stored instead of creating a duplicate.
    clientRequestId: newClientRequestId(),
  }
  dialog.value = true
}
// Version 4 UUID from getRandomValues(): unlike crypto.randomUUID() it is also available
// on non-secure origins, so opening the create dialog can never throw.
function newClientRequestId() {
  const bytes = crypto.getRandomValues(new Uint8Array(16))
  bytes[6] = (bytes[6] & 0x0f) | 0x40
  bytes[8] = (bytes[8] & 0x3f) | 0x80
  const hex = Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('')
  return hex.slice(0, 8) + '-' + hex.slice(8, 12) + '-' + hex.slice(12, 16) + '-' + hex.slice(16, 20) + '-' + hex.slice(20)
}
// Templates: preview first, then explicit confirmation of the exact preview.
const tplOpen = ref(false)
const tplList = ref([])
const tplLoaded = ref(false)
const tplId = ref('')
const tplPreview = ref(null)
const tplConfirm = ref(false)
const tplBusy = ref(false)
const tplError = ref('')
const tplDone = ref(null)
// Incremented per dialog session so late preview responses are discarded.
let tplGeneration = 0
// Workspace the current preview was computed for.
let tplPreviewSpaceId = 0
const tplNames = {
  'starter-business': t('librefinance', 'Starter chart for a small organization'),
  'starter-household': t('librefinance', 'Starter chart for a household'),
}
const tplOptions = computed(() => tplList.value.map(item => ({ value: item.id, label: tplNames[item.id] || item.id })))
watch(tplId, () => { tplPreview.value = null; tplConfirm.value = false; tplDone.value = null; tplError.value = '' })
// The preview reports reused accounts by code only. Show just those codes: names, kinds
// and parents from the possibly stale loaded chart are not preview data.
const tplUnchangedItems = computed(() => (tplPreview.value?.unchanged ?? []).map(code => ({ code })))
async function openTemplates() {
  tplOpen.value = true
  tplGeneration += 1
  tplList.value = []
  tplLoaded.value = false
  tplPreview.value = null
  tplConfirm.value = false
  tplDone.value = null
  tplError.value = ''
  tplBusy.value = true
  const generation = tplGeneration
  try {
    const result = await financeApi('librefinance', Number(activeId.value), '/account-templates', 'GET')
    if (generation !== tplGeneration) return
    tplList.value = result.templates ?? []
    tplId.value = tplList.value[0]?.id ?? ''
  } catch (e) { if (generation === tplGeneration) tplError.value = templateError(e) }
  finally { if (generation === tplGeneration) { tplBusy.value = false; tplLoaded.value = true } }
}
async function previewTemplate() {
  if (!tplId.value || tplBusy.value) return
  tplBusy.value = true
  tplError.value = ''
  tplPreview.value = null
  tplConfirm.value = false
  tplDone.value = null
  const requestedId = tplId.value
  const requestedSpaceId = Number(activeId.value)
  const generation = tplGeneration
  try {
    const result = await financeApi('librefinance', requestedSpaceId,
      '/account-templates/' + encodeURIComponent(requestedId) + '/preview', 'POST')
    if (generation === tplGeneration && requestedId === tplId.value) {
      tplPreview.value = result
      tplPreviewSpaceId = requestedSpaceId
    }
  } catch (e) {
    if (generation === tplGeneration && requestedId === tplId.value) tplError.value = templateError(e)
  } finally {
    if (generation === tplGeneration) tplBusy.value = false
  }
}
async function applyTemplate() {
  if (!tplPreview.value || !tplConfirm.value || tplBusy.value) return
  // The reviewed preview belongs to the workspace that produced it; never apply it elsewhere.
  if (tplPreviewSpaceId !== Number(activeId.value)) {
    tplPreview.value = null
    tplConfirm.value = false
    tplError.value = t('librefinance', 'The workspace changed. Review the template again before applying it.')
    return
  }
  tplBusy.value = true
  tplError.value = ''
  const generation = tplGeneration
  try {
    const done = await financeApi('librefinance', tplPreviewSpaceId,
      '/account-templates/' + encodeURIComponent(tplId.value) + '/apply', 'POST',
      { previewHash: tplPreview.value.digest, confirmed: true })
    if (generation === tplGeneration) {
      tplDone.value = done
      tplPreview.value = null
      tplConfirm.value = false
    }
    await refreshCurrent({ preserveView: true })
  } catch (e) {
    // The book may have changed since the preview; require a fresh review.
    if (generation === tplGeneration) {
      tplError.value = templateError(e)
      tplPreview.value = null
      tplConfirm.value = false
    }
  } finally { if (generation === tplGeneration) tplBusy.value = false }
}
// Opening balances: the amounts are typed by the user, previewed by the server and
// confirmed explicitly; nothing is posted from a source snapshot automatically.
const obOpen = ref(false)
const obDate = ref('')
const obCounterpart = ref('')
const obAmounts = ref({})
const obPreview = ref(null)
const obConfirm = ref(false)
const obBusy = ref(false)
const obError = ref('')
const obFields = ref({})
const obDone = ref(null)
let obPreviewSpaceId = 0
const obCandidates = computed(() => accounts.value.filter(item => item.active && !isGroup(item)
  && ['asset', 'liability', 'equity'].includes(item.class)))
const obCounterpartOptions = computed(() => accounts.value.filter(item => item.active && !isGroup(item) && item.class === 'equity')
  .map(item => ({ value: String(item.id), label: item.code + ' · ' + item.name })))
const obClassNames = computed(() => ({
  asset: t('librefinance', 'Asset'), liability: t('librefinance', 'Liability'), equity: t('librefinance', 'Equity'),
}))
function obMessage(e) {
  const code = e?.response?.data?.error
  if (code === 'preview_stale') return t('librefinance', 'The amounts, date or counterpart changed after this preview. Review the opening balances again before confirming.')
  if (code === 'opening_history_exists') return t('librefinance', 'An account already has posted history, so opening balances cannot be recorded. Use a regular adjustment instead.')
  if (code === 'opening_unresolved') return t('librefinance', 'Some amounts are missing or ambiguous. Resolve them before confirming.')
  if (code === 'opening_empty') return t('librefinance', 'There is no non-zero opening balance to record.')
  if (code === 'invalid_opening_account') return t('librefinance', 'Opening balances apply only to asset, liability and equity accounts.')
  if (code === 'invalid_opening_counterpart') return t('librefinance', 'Choose an equity account that is not one of the listed accounts as the balancing counterpart.')
  if (code === 'fiscal_period_closed') return t('librefinance', 'The cut-off date is in a closed fiscal period.')
  if (code === 'confirmation_required') return t('librefinance', 'Confirm the preview before recording the opening balances.')
  if (code === 'invalid_opening_balances') return t('librefinance', 'Enter between 1 and 200 account amounts to preview opening balances.')
  return financeError(e)
}
watch([obDate, obCounterpart, obAmounts, obFields], () => { obPreview.value = null; obConfirm.value = false; obDone.value = null }, { deep: true })
function openOpeningBalances() {
  obOpen.value = true
  obDate.value = businessToday()
  obCounterpart.value = obCounterpartOptions.value[0]?.value ?? ''
  obAmounts.value = {}
  obFields.value = {}
  obPreview.value = null
  obConfirm.value = false
  obError.value = ''
  obDone.value = null
}
// Blank means unresolved; the sign is the abnormal-balance marker, never a guess.
function obParse(text) {
  const raw = String(text ?? '').trim()
  if (raw === '') return null
  const negative = raw.startsWith('-')
  const minor = parseContextMoney(negative ? raw.slice(1) : raw, w.space.value, [], { allowZero: true })
  return negative ? -minor : minor
}
// Only accounts the user chose to open are sent (an explicit 0 is a deliberate zero); the server
// accepts at most 200 rows and rejects any listed account that already has posted history.
const OB_MAX_ROWS = 200
function obPayload() {
  // Journal custom-field values are bound into the preview hash; omit the map when nothing was entered.
  const customFields = Object.fromEntries(Object.entries(obFields.value || {})
    .filter(([, value]) => value !== null && value !== undefined && String(value).trim() !== ''))
  return {
    ...(Object.keys(customFields).length ? { customFields } : {}),
    date: obDate.value,
    counterpartAccountId: Number(obCounterpart.value),
    balances: obCandidates.value
      .filter(item => String(item.id) !== obCounterpart.value
        && String(obAmounts.value[item.id] ?? '').trim() !== '')
      .map(item => ({ accountId: item.id, amountMinor: obParse(obAmounts.value[item.id]) })),
  }
}
async function previewOpeningBalances() {
  if (obBusy.value) return
  obBusy.value = true
  obError.value = ''
  obPreview.value = null
  obConfirm.value = false
  obDone.value = null
  const spaceId = Number(activeId.value)
  try {
    const payload = obPayload()
    if (payload.balances.length < 1 || payload.balances.length > OB_MAX_ROWS) {
      obError.value = t('librefinance', 'Enter between 1 and 200 account amounts to preview opening balances.')
      return
    }
    const result = await financeApi('librefinance', spaceId, '/opening-balances/preview', 'POST', payload)
    obPreview.value = result
    obPreviewSpaceId = spaceId
  } catch (e) {
    obError.value = e instanceof Error && !e.response ? e.message : obMessage(e)
  } finally { obBusy.value = false }
}
async function confirmOpeningBalances() {
  if (!obPreview.value || !obConfirm.value || obBusy.value) return
  if (obPreviewSpaceId !== Number(activeId.value)) {
    obPreview.value = null
    obConfirm.value = false
    obError.value = t('librefinance', 'The workspace changed. Review the opening balances again before confirming.')
    return
  }
  obBusy.value = true
  obError.value = ''
  try {
    const done = await financeApi('librefinance', obPreviewSpaceId, '/opening-balances/confirm', 'POST',
      { ...obPayload(), previewHash: obPreview.value.previewHash, confirmed: true })
    obDone.value = done
    obPreview.value = null
    obConfirm.value = false
    await refreshCurrent({ preserveView: true })
  } catch (e) {
    obError.value = e instanceof Error && !e.response ? e.message : obMessage(e)
    obPreview.value = null
    obConfirm.value = false
  } finally { obBusy.value = false }
}
function edit(account) {
  problem.value = ''
  logoReadToken++
  logoReading.value = false
  logoData.value = ''
  logoProblem.value = ''
  form.value = { id: account.id, code: account.code, name: account.name,
    class: account.class, isBank: account.is_bank, active: account.active, originalActive: account.active,
    group: isGroup(account), originalGroup: isGroup(account),
    parentId: account.parent_id ? String(account.parent_id) : '0',
    originalParentId: account.parent_id ? String(account.parent_id) : '0',
    logo_version: account.logo_version,
    bankDetails: Object.fromEntries(Object.keys(blankDetails()).map(key => {
      const snake = key.replace(/[A-Z]/g, letter=>'_'+letter.toLowerCase())
      return [key, account[snake] || '']
    })) }
  // Last server-acknowledged name and bank details; a retry follows the server for
  // fields the user did not edit relative to these baselines.
  form.value.originalName = account.name
  form.value.originalDetails = JSON.stringify(form.value.bankDetails)
  dialog.value = true
}
async function submit() {
  if (working.value || logoBusy.value || logoReading.value) return
  problem.value = ''
  // A consumed request token is terminal: Save never resends it. The user starts a new request explicitly.
  if (form.value.tokenConsumed) {
    problem.value = consumedMessage()
    return
  }
  working.value = true
  let deactivationAttempted = false
  let leafConversionAttempted = false
  let reactivationUnderCurrentParent = false
  // One workspace and one logo for the whole save: a workspace switch or another
  // dialog edit while requests are pending must not redirect later writes.
  const spaceId = Number(activeId.value)
  const submittedLogo = logoData.value
  const submittedLogoToken = logoDataToken
  // The form object that owns this save; the failure handler must not touch another dialog.
  const live = form.value
  const draftOf = f => JSON.stringify([f.code, f.name, f.class, f.isBank, f.active, f.group, f.parentId, f.bankDetails])
  let submittedDraft = draftOf(live)
  // Parent selection at submission time; later edits are tracked against it, not the server baseline.
  let submittedParent = live.parentId
  const submittedActive = live.active
  // Status acknowledged by the server for this save (the PUT response); the rebase compares the
  // draft with it, not with the submitted value, so an untouched status follows a fresh refresh.
  let acknowledgedStatus = submittedActive
  // Whether the user changed Active while the PUT was pending, tracked apart from the acknowledged
  // value: a pending edit that happens to equal the acknowledgment must still survive the rebase.
  let statusEditedDuringSave = false
  const submittedName = live.name.trim()
  const submittedDetails = { ...live.bankDetails }
  // A logo selection that started while this save was pending (even if its file read is
  // still running) is an unsaved edit: the image was not part of this save.
  const submittedReadToken = logoReadToken
  const draftChangedSince = (f, snapshot) => draftOf(f) !== snapshot || logoData.value !== submittedLogo
    || logoReading.value || logoReadToken !== submittedReadToken
  // Rebase the draft and its baselines from a fresh server row. A field the user did not
  // edit (draft equals both the old baseline and the submitted value) follows the server;
  // an edit made while the save was pending is kept. With $syncSnapshot the submitted-draft
  // snapshot follows too, so a rebased field is not mistaken for an unsaved edit.
  const rebaseFromServer = (current, syncSnapshot) => {
    const snapshot = syncSnapshot ? JSON.parse(submittedDraft) : null
    // A change that did commit now matches its baseline and is skipped on retry.
    const serverParent = current.parent_id ? String(current.parent_id) : '0'
    const serverGroup = isGroup(current)
    if (live.parentId === submittedParent && live.parentId === live.originalParentId) {
      live.parentId = serverParent
      if (snapshot) snapshot[6] = serverParent
    }
    if (live.group === live.originalGroup) {
      live.group = serverGroup
      if (snapshot) snapshot[5] = serverGroup
    }
    live.originalParentId = serverParent
    live.originalGroup = serverGroup
    // A retry must not resend a name or bank details the user did not change:
    // untouched fields follow the server so a concurrent rename is not overwritten.
    if (live.name.trim() === live.originalName && live.name.trim() === submittedName) {
      live.name = current.name
      if (snapshot) snapshot[1] = current.name
    }
    live.originalName = current.name
    const serverDetails = Object.fromEntries(Object.keys(blankDetails()).map(key => {
      const snake = key.replace(/[A-Z]/g, letter => '_' + letter.toLowerCase())
      return [key, current[snake] || '']
    }))
    // Each field is reconciled on its own: an edited IBAN must not freeze a refreshed
    // branch number (which a retry would otherwise overwrite with the stale value).
    let previousDetails = {}
    try { previousDetails = JSON.parse(live.originalDetails) ?? {} } catch { previousDetails = {} }
    live.bankDetails = Object.fromEntries(Object.keys(serverDetails).map(key => {
      const mine = live.bankDetails[key] ?? ''
      const untouched = mine === (previousDetails[key] ?? '') && mine === (submittedDetails[key] ?? '')
      if (untouched && snapshot && snapshot[7]) snapshot[7][key] = serverDetails[key]
      return [key, untouched ? serverDetails[key] : live.bankDetails[key]]
    }))
    live.originalDetails = JSON.stringify(serverDetails)
    // Same rule for status: only an untouched draft follows the server, so a
    // concurrent disable is not mistaken for a pending reactivation on retry.
    if (!statusEditedDuringSave && live.active === acknowledgedStatus && live.active === live.originalActive) {
      live.active = current.active
      if (snapshot) snapshot[4] = current.active
    }
    live.originalActive = current.active
    if (snapshot) submittedDraft = JSON.stringify(snapshot)
  }
  try {
    // Snapshot what the user submitted; later edits stay unsaved and confirmed
    // state is recorded on the live form only from what was really sent.
    const selected = { ...live, bankDetails: { ...live.bankDetails } }

    const group = !props.bankOnly && selected.group
    let usesBankDetails = !group && (props.bankOnly || (selected.class === 'asset' && selected.isBank))
    let details = usesBankDetails ? selected.bankDetails : {}
    let accountId = Number(selected.id)
    // True when a retried create used an older payload than the current draft: the edits made
    // since stay unsaved in the draft and the dialog stays open for the follow-up PUT.
    let draftAheadOfCreate = false
    if (accountId) {
      const deactivating = !selected.active && selected.originalActive !== false
      const reactivating = selected.active && selected.originalActive === false
      if (!props.bankOnly && group && !selected.originalGroup
        && !selected.active && selected.originalActive === false) {
        problem.value = t('librefinance', 'Enable this account before changing it to a group.')
        return
      }
      // An account that stays inactive cannot be moved; keep the pending selection and ask
      // the user to enable it, before any request is sent.
      if (!props.bankOnly && !selected.active && selected.originalActive === false && selected.parentId !== selected.originalParentId) {
        problem.value = t('librefinance', 'Enable this account before saving the move to another group.')
        return
      }
      // The server validates the locked current parent, not the cached chart.
      // Another manager may have enabled or moved the parent since this dialog opened.
      reactivationUnderCurrentParent = !props.bankOnly && reactivating
        && selected.parentId === selected.originalParentId && selected.originalParentId !== '0'
      leafConversionAttempted = !props.bankOnly && selected.originalGroup && !group
      const saveAccount = async () => {
        // `active` is sent only for an explicit status change; otherwise the server keeps
        // the locked row's current status (it may have been changed elsewhere).
        const payload = {}
        if (selected.name.trim() !== selected.originalName) payload.name = selected.name.trim()
        const originalDetails = JSON.parse(selected.originalDetails)
        const changedDetails = Object.fromEntries(Object.entries(details)
          .filter(([key, value]) => value !== (originalDetails[key] ?? '')))
        if (Object.keys(changedDetails).length) payload.bankDetails = changedDetails
        if (selected.active !== selected.originalActive) payload.active = selected.active
        // Hierarchy fields travel in the same request; an omitted parentId keeps the
        // parent, an explicit null moves to the root.
        if (!props.bankOnly && group !== selected.originalGroup) payload.kind = group ? 'group' : 'leaf'
        if (!props.bankOnly && selected.parentId !== selected.originalParentId) {
          payload.parentId = selected.parentId === '0' ? null : Number(selected.parentId)
        }
        if (!Object.keys(payload).length) return
        const saved = await financeApi('librefinance', spaceId, '/accounts/' + accountId, 'PUT', payload)
        // The edit is atomic: on success every field is stored; on failure none is,
        // so the draft is kept and no "partially saved" message applies.
        if (payload.kind !== undefined) {
          selected.originalGroup = group
          live.originalGroup = group
        }
        if (payload.parentId !== undefined) {
          selected.originalParentId = selected.parentId
          live.originalParentId = selected.parentId
        }
        // Record the server-acknowledged status (the PUT response, not the submitted
        // value) so a retry never overwrites a concurrently changed status.
        const acknowledgedActive = typeof saved?.active === 'boolean' ? saved.active : selected.active
        acknowledgedStatus = acknowledgedActive
        statusEditedDuringSave = live.active !== selected.active
        // The visible status follows the server only if the user did not edit it meanwhile.
        if (live.active === selected.active) {
          live.active = acknowledgedActive
          const snapshot = JSON.parse(submittedDraft)
          snapshot[4] = acknowledgedActive
          submittedDraft = JSON.stringify(snapshot)
        }
        selected.originalActive = acknowledgedActive
        live.originalActive = acknowledgedActive
        // Only fields that were actually sent are acknowledged; an unsent field keeps its
        // baseline until the fresh refresh rebases it from the server.
        if (payload.name !== undefined) live.originalName = selected.name.trim()
        if (payload.bankDetails !== undefined) {
          let acknowledged = {}
          try { acknowledged = JSON.parse(live.originalDetails) ?? {} } catch { acknowledged = {} }
          live.originalDetails = JSON.stringify({ ...acknowledged, ...payload.bankDetails })
        }
      }
      // `active` is sent only on an explicit status change, so a stale dialog never
      // resends it. One atomic request: the server validates the final state (eligibility, parent,
      // cycles, depth, references, balance) and commits or rolls back every requested
      // field together, so a failure never leaves a half-applied edit.
      if (deactivating) deactivationAttempted = true
      await saveAccount()
    } else {
      // An unconfirmed create (lost response, 5xx, busy) keeps its exact payload with its
      // idempotency token: a retry resends that payload, never edited draft values, because the
      // server rejects a changed fingerprint for a used token. Later edits are saved through PUT.
      const reused = live.pendingCreate ?? null
      const sent = reused ?? {
        payload: {
          code: selected.code.trim(), name: selected.name.trim(),
          class: props.bankOnly ? 'asset' : selected.class,
          isBank: usesBankDetails, bankDetails: details,
          ...(group ? { kind: 'group' } : {}),
          ...(!props.bankOnly && selected.parentId !== '0' ? { parentId: Number(selected.parentId) } : {}),
          ...(selected.clientRequestId ? { clientRequestId: selected.clientRequestId } : {}),
        },
        bankDetails: { ...selected.bankDetails },
      }
      live.pendingCreate = sent
      let created
      try {
        created = await financeApi('librefinance', spaceId, '/accounts', 'POST', sent.payload)
      } catch (e) {
        const status = Number(e?.response?.status)
        const unconfirmed = !status || status >= 500
          || (status === 409 && e?.response?.data?.error === 'account_reference_busy')
        // A definite rejection stored nothing: the draft (and its token) may change freely.
        // A denied replay (reused token) may follow a committed first attempt, so it keeps the
        // original payload and token for the next retry.
        // A retry rejected with account_code_conflict is definitive too: the server resolved the
        // token first and found no stored request, so nothing was created and the code may change.
        const codeConflict = status === 409 && e?.response?.data?.error === 'account_code_conflict'
        if (!unconfirmed && (!reused || codeConflict)) live.pendingCreate = null
        // The token's account was deleted: the token can never create an account again.
        if (e?.response?.data?.error === 'account_create_request_consumed') live.tokenConsumed = true
        throw e
      }
      live.pendingCreate = null
      accountId = Number(created.id)
      if (reused) {
        // Acknowledged state is what was sent. Code and class are immutable once stored.
        usesBankDetails = sent.payload.isBank === true
        details = sent.payload.bankDetails
        live.code = sent.payload.code
        live.class = sent.payload.class
        draftAheadOfCreate = selected.name.trim() !== sent.payload.name
          || Boolean(group) !== (sent.payload.kind === 'group')
          || (!props.bankOnly && (selected.parentId !== '0' ? Number(selected.parentId) : undefined) !== sent.payload.parentId)
          || JSON.stringify(selected.bankDetails) !== JSON.stringify(sent.bankDetails)
          || (selected.isBank !== sent.payload.isBank && !group)
      }
      selected.id = accountId
      live.id = accountId
      // Baselines are the acknowledged server state, separate from later draft edits.
      // A replay returns the account as it is now: that response is the acknowledged state.
      const replayed = reused && created && typeof created === 'object' ? created : null
      const sentParent = sent.payload.parentId !== undefined ? String(sent.payload.parentId) : '0'
      const sentGroup = sent.payload.kind === 'group'
      const acknowledgedParent = replayed && 'parent_id' in replayed
        ? (replayed.parent_id ? String(replayed.parent_id) : '0') : sentParent
      const acknowledgedCreatedGroup = replayed && typeof replayed.kind === 'string'
        ? replayed.kind === 'group' : sentGroup
      const acknowledgedCreatedActive = replayed && typeof replayed.active === 'boolean' ? replayed.active : true
      if (replayed) {
        // Fields untouched since the original request follow the confirmed account;
        // a pending edit stays in the draft and remains unsaved.
        const snapshot = JSON.parse(submittedDraft)
        if (live.parentId === sentParent && live.parentId === submittedParent) {
          live.parentId = acknowledgedParent
          snapshot[6] = acknowledgedParent
          // The untouched draft now follows the acknowledged parent; later rebases compare with it.
          submittedParent = acknowledgedParent
        }
        if (Boolean(live.group) === sentGroup) {
          live.group = acknowledgedCreatedGroup
          snapshot[5] = acknowledgedCreatedGroup
        }
        // Status mirrors the PUT path: the acknowledgment is the replayed value, and a status
        // edited while the create was pending is kept (and stays dirty against originalActive).
        acknowledgedStatus = acknowledgedCreatedActive
        statusEditedDuringSave = live.active !== submittedActive
        if (!statusEditedDuringSave) {
          live.active = acknowledgedCreatedActive
          snapshot[4] = acknowledgedCreatedActive
        }
        submittedDraft = JSON.stringify(snapshot)
      }
      // Record the bank flag actually sent, unless the user edited it while pending;
      // rebase the pre-request snapshot so an unedited save still closes the dialog.
      // The flag is immutable once the account exists, so always reconcile it to the
      // acknowledged value; other edited fields stay untouched.
      if (live.isBank !== usesBankDetails) {
        live.isBank = usesBankDetails
        const snapshot = JSON.parse(submittedDraft)
        snapshot[3] = usesBankDetails
        submittedDraft = JSON.stringify(snapshot)
      }
      selected.originalGroup = acknowledgedCreatedGroup
      live.originalGroup = acknowledgedCreatedGroup
      selected.originalParentId = acknowledgedParent
      live.originalParentId = acknowledgedParent
      selected.originalActive = acknowledgedCreatedActive
      live.originalActive = acknowledgedCreatedActive
      // The name and bank details acknowledged by the create; the live draft is left as is
      // so edits made while the request was pending stay detectable on the next save.
      live.originalName = sent.payload.name
      live.originalDetails = JSON.stringify(sent.bankDetails)
    }
    if (usesBankDetails && submittedLogo) {
      try {
        // Remember the version stored before the first unconfirmed upload: only that value
        // marks a stale read; any other fresh version comes from a later change.
        if (!live.logoRefreshPending) {
          live.logoPreUploadVersion = live.logo_version ?? null
          live.logoEarlierVersions = []
        } else if (live.logoExpectedVersion !== null && live.logoExpectedVersion !== undefined) {
          // A still-unconfirmed earlier upload is superseded by this one: a read that reports
          // its version is lagging and must not confirm the latest upload.
          live.logoEarlierVersions = [...(live.logoEarlierVersions ?? []), live.logoExpectedVersion]
        }
        const uploaded = await financeApi('librefinance', spaceId,
          '/accounts/' + accountId + '/logo','POST',{imageBase64: submittedLogo})
        // The image is stored: a refresh is owed until the fresh chart confirms the logo
        // version returned by the upload, even if the next Save has no image bytes to upload.
        live.logoRefreshPending = true
        live.logoExpectedVersion = uploaded?.logoVersion ?? null
        // The earlier upload error belonged to this selection and is resolved now; a selection
        // started since (newer read token) owns its own problem and is left untouched.
        if (form.value === live && logoReadToken === submittedReadToken) logoProblem.value = ''
      } catch(e) {
        // Show the upload error only if this form still owns the dialog.
        if (form.value === live) {
          logoProblem.value = t('librefinance', 'Account saved, but the image was not uploaded: {error}', { error: financeError(e) }, { escape: false, sanitize: false })
        }
        await refreshCurrent({ preserveView: true })
        return
      }
    }
    const refreshedAccounts = await refreshCurrent({ preserveView: true })
    let logoRefreshFailed = false
    if (form.value === live && usesBankDetails && (submittedLogo || live.logoRefreshPending)) {
      // A form that stays open must show the logo that was just stored. Only the fresh
      // refresh result is trusted: a stale cached chart would restore the old logo.
      const stored = refreshedAccounts && refreshedAccounts === accounts.value
        ? refreshedAccounts.find(item => Number(item.id) === accountId) : null
      // A lagging read can return the version from before the upload: that is not confirmation.
      const preUpload = live.logoPreUploadVersion ?? null
      // Only the pre-upload version marks a stale read. Any other fresh version (including the
      // one returned by the upload, or a later upload/removal by another manager) is accepted.
      // A null read is indistinguishable from a stale one when nothing was stored before.
      const storedVersion = stored?.logo_version ?? null
      const earlier = [preUpload, ...(live.logoEarlierVersions ?? [])].filter(v => v !== null && v !== undefined)
      const knownEarlier = storedVersion !== null && earlier.some(v => Number(v) === Number(storedVersion))
      const confirmed = preUpload === null
        ? storedVersion !== null && !knownEarlier
        : storedVersion === null || !knownEarlier
      if (stored && confirmed) {
        live.logo_version = stored.logo_version
        live.logoRefreshPending = false
        live.logoExpectedVersion = null
        live.logoPreUploadVersion = null
        live.logoEarlierVersions = []
      } else {
        logoRefreshFailed = true
        logoProblem.value = t('librefinance', 'Account saved, but the saved image could not be refreshed.')
      }
    }
    // Rebase the parent baseline only from fresh account data, even when the PUT
    // omitted parentId. Preserve a selection edited during the request.
    if (refreshedAccounts && refreshedAccounts === accounts.value
      && form.value === live && Number(activeId.value) === spaceId) {
      const current = refreshedAccounts.find(item => Number(item.id) === accountId)
      if (current) rebaseFromServer(current, true)
    }
    const editedWhileSaving = form.value === live && (draftChangedSince(live, submittedDraft) || draftAheadOfCreate)
    // The upload POST succeeded, so the submitted image is cleared even when the refresh
    // failed (a second Save must not upload it again). The bytes are cleared while they still
    // belong to the submitted selection, even if a newer read is pending or failed; a newer
    // successfully read image replaces logoData and is kept.
    if (form.value === live && submittedLogo && logoData.value === submittedLogo
      && logoDataToken === submittedLogoToken) logoData.value = ''
    // The dialog may now show another account; close only the form that was saved,
    // and keep it open when the draft changed while the save was pending.
    if (form.value === live && !editedWhileSaving && !logoRefreshFailed) dialog.value = false
  } catch (e) {
    const owns = () => form.value === live && Number(activeId.value) === spaceId
    let message = hierarchyError(e)
    if (deactivationAttempted && !leafConversionAttempted && e?.response?.data?.error === 'account_has_children') {
      // The group stays a group here; the blocker is its active child accounts.
      message = t('librefinance', 'Disable or move the active child accounts of this group before disabling it.')
    }
    if (reactivationUnderCurrentParent && e?.response?.data?.error === 'invalid_parent') {
      message = t('librefinance', 'The current group of this account is inactive. Enable that group first, then enable and move the account.')
    }
    if (owns()) problem.value = message
    // A lost response may follow a committed atomic edit; show the real state.
    const before = accounts.value
    // Only refresh while the workspace of this save is still selected: a late failure after a
    // switch must not start a second load for the new workspace.
    if (Number(activeId.value) === spaceId) await refreshCurrent({ preserveView: true }).catch(() => {})
    // Reconcile only when the accounts request returned fresh data and this
    // form still owns the dialog; otherwise keep the values confirmed by the PUTs.
    const refreshed = accounts.value !== before
    const current = refreshed && owns() && dialog.value && live.id
      ? accounts.value.find(item => Number(item.id) === Number(live.id)) : null
    if (current) {
      // Baselines are rebased from the server; a parent or group the user really
      // edited stays in the draft so a failed move or conversion can be retried.
      // A change that did commit now matches its baseline and is skipped on retry.
      // A field the user did not edit (draft equals the old baseline) follows the
      // server, so a concurrent move or conversion is not reverted on retry.
      // An edit made while the save was pending (even back to the old value) is kept.
      rebaseFromServer(current, false)
    }
  } finally { working.value = false }
}
</script>
<template>
  <div class="lf-view">
    <LfPageHeader :title="props.bankOnly ? t('librefinance', 'Accounts and banks') : t('librefinance', 'Chart of accounts')"
      :eyebrow="props.bankOnly ? t('librefinance', 'FINANCE') : t('librefinance', 'ACCOUNTING')"
      :description="props.bankOnly
        ? t('librefinance', 'Record where your money is held: bank accounts and cash. Select an account when recording payments or importing statements.')
        : t('librefinance', 'Organize and review the accounts that support financial reports. Accounting knowledge is not required to record income and expenses.')">
      <template #actions>
        <NcButton v-if="props.bankOnly" variant="tertiary" @click="navigate('finance')">
          {{ t('librefinance', 'Financial movements') }}
        </NcButton>
        <NcButton v-else variant="secondary" @click="openPaymentSettings">
          {{ t('librefinance', 'Payment methods') }}
        </NcButton>
        <NcButton v-if="manager && !props.bankOnly" variant="secondary" data-testid="account-templates-open"
          @click="openTemplates">
          <template #icon><NcIconSvgWrapper :path="mdiFileTreeOutline" :size="20" /></template>
          {{ t('librefinance', 'Account templates') }}
        </NcButton>
        <NcButton v-if="manager && !props.bankOnly" variant="secondary" data-testid="opening-balances-open"
          @click="openOpeningBalances">
          {{ t('librefinance', 'Opening balances') }}
        </NcButton>
        <NcButton v-if="manager" variant="primary" @click="create">
          <template #icon><NcIconSvgWrapper :path="mdiPlus" :size="20" /></template>
          {{props.bankOnly ? t('librefinance', 'New bank or cash account') : t('librefinance', 'Create account')}}
        </NcButton>
      </template>
    </LfPageHeader>
    <details v-if="props.bankOnly" class="lf-finance-explanation">
      <summary>{{ t('librefinance', 'About connecting your bank') }}</summary>
      <p>{{ t('librefinance', 'For now, you can record movements and import statements manually. Automatic connections to your bank are not available yet. Do not enter passwords here.') }}</p>
    </details>
    <NcNoteCard v-else type="info">
      <strong>{{ t('librefinance', 'Financial account vs. chart of accounts:') }}</strong>
      {{ t('librefinance', 'A bank account is where money is held; the chart of accounts explains the nature of each movement. The five classes are accounting standards, not customizable categories. You can create accounts within them.') }}
    </NcNoteCard>
    <section class="lf-surface">
      <div class="lf-section-heading">
        <h2>{{props.bankOnly ? t('librefinance', 'My bank and cash accounts') : t('librefinance', 'Registered accounts')}}</h2>
        <NcTextField v-if="!props.bankOnly || accounts.some(a=>a.is_bank && a.class==='asset')"
          v-model="search" :label="t('librefinance', 'Search loaded accounts')" type="search"
          :placeholder="t('librefinance', 'Code or name')" class="lf-search-field" />
      </div>
      <div v-if="!props.bankOnly && (listed.length || filter !== 'all')" class="lf-filter-row lf-account-filter">
        <span class="lf-muted">{{ t('librefinance', '{shown} of {total} accounts', { shown: rows.length, total: accounts.length }, { escape: false, sanitize: false }) }}</span>
        <NcPopover popup-role="dialog">
          <template #trigger>
            <NcButton id="lf-account-class-filter" variant="tertiary" :pressed="filter!=='all'">
              <template #icon><NcIconSvgWrapper :path="mdiFilterVariant" :size="20" /></template>
              {{ t('librefinance', 'Class: {class}', { class: filters.find(item => item.value === filter)?.label }, { escape: false, sanitize: false }) }}
            </NcButton>
          </template>
          <div class="lf-agenda-filter-content" role="group" :aria-label="t('librefinance', 'Filter chart of accounts by class')">
            <NcButton v-for="choice in filters" :key="choice.value" variant="tertiary"
              :aria-pressed="filter===choice.value" @click="filter=choice.value">{{choice.label}}</NcButton>
          </div>
        </NcPopover>
      </div>
      <div v-if="listed.length" class="lf-table-scroll"><table class="lf-data-table">
        <thead><tr>
          <th v-for="col in [
            ...(!props.bankOnly ? [{key:'code',label:t('librefinance', 'Code')}] : []),
            {key:'name',label:t('librefinance', 'Account')},
            ...(!props.bankOnly ? [{key:'class',label:t('librefinance', 'Account nature')}] : []),
            {key:'active',label:t('librefinance', 'Status')},
            {key:'balance',label:t('librefinance', 'Balance')}]" :key="col.key"
            :class="{ 'lf-numeric': col.key==='balance' }" :aria-sort="headerAriaSort(col.key)">
            <LfSortableHeader :label="col.label" :column="col.key"
              :active-column="headerActiveColumn" :direction="localSort.direction.value"
              scope="loaded" @sort="localSort.sort" />
            <span v-if="siblingSort && headerActiveColumn === col.key" class="lf-visually-hidden" data-testid="account-tree-sort-state">
              {{ localSort.direction.value === 'asc'
                ? t('librefinance', 'Sorted ascending within each group')
                : t('librefinance', 'Sorted descending within each group') }}
            </span>
          </th>
          <th v-if="manager">{{ t('librefinance', 'Actions') }}</th></tr></thead>
        <tbody><tr v-for="{ account, depth } in rows" :key="account.id"
          :data-testid="'account-row-' + account.code" :data-kind="account.kind || 'leaf'"
          :data-depth="depth">
          <td v-if="!props.bankOnly" class="lf-code">{{ account.code }}</td>
          <td>
            <div class="lf-bank-account-identity" :style="treeMode ? { paddingInlineStart: (depth * 20) + 'px' } : null">
              <NcButton v-if="treeMode && isGroup(account) && hasChildren(account)" variant="tertiary"
                data-testid="account-branch-toggle"
                :aria-expanded="String(!collapsed.includes(account.id))"
                :aria-label="collapsed.includes(account.id)
                  ? t('librefinance', 'Expand {name}', { name: account.name }, { escape: false, sanitize: false })
                  : t('librefinance', 'Collapse {name}', { name: account.name }, { escape: false, sanitize: false })"
                @click="toggleBranch(account)">
                <template #icon><NcIconSvgWrapper :path="collapsed.includes(account.id) ? mdiChevronRight : mdiChevronDown" :size="20" /></template>
              </NcButton>
              <NcIconSvgWrapper v-else-if="isGroup(account)" :path="mdiFolderOutline" :size="24" />
              <NcIconSvgWrapper v-if="isGroup(account) && treeMode && hasChildren(account)" :path="mdiFolderOutline" :size="24" />
              <img v-if="account.is_bank && account.logo_version"
                :src="bankLogoUrl(account)" :alt="t('librefinance', 'Logo of {name}', { name: account.institution_name || account.name }, { escape: false, sanitize: false })"
                class="lf-bank-account-logo" />
              <NcIconSvgWrapper v-else-if="account.is_bank"
                :path="account.institution_name ? mdiBankOutline : mdiCash" :size="24" />
              <div><strong>{{ account.name }}</strong>
                <small v-if="treeMode && account.parent_id && accountsById.get(account.parent_id)"
                  class="lf-visually-hidden" data-testid="account-parent-label">
                  {{ t('librefinance', 'Inside group {name}', { name: accountsById.get(account.parent_id).name }, { escape: false, sanitize: false }) }}
                </small>
                <small v-if="!props.bankOnly && (isGroup(account) || account.active)" class="lf-muted" data-testid="account-kind">
                  {{ isGroup(account) ? t('librefinance', 'Group (not postable)') : t('librefinance', 'Postable account') }}
                </small>
                <small v-if="account.is_bank" class="lf-muted">
                  {{ account.institution_name || t('librefinance', 'Bank or cash') }}
                  <template v-if="account.branch_number"> · {{ t('librefinance', 'Branch {branch}', { branch: account.branch_number }, { escape: false, sanitize: false }) }}</template>
                </small>
              </div>
            </div>
          </td>
          <td v-if="!props.bankOnly">{{ filters.find(f=>f.value===account.class)?.label || account.class }}</td>
          <td><span :class="account.active ? 'lf-state lf-state-good' : 'lf-state'">
            {{ account.active ? t('librefinance', 'Enabled account') : t('librefinance', 'Disabled account') }}</span></td>
          <td class="lf-numeric" :data-testid="'account-balance-' + account.code">
            <strong>{{ accountBalance(account) }}</strong>
            <small v-if="isGroup(account)" class="lf-muted"> {{ t('librefinance', 'Total of accounts inside in this currency only') }}</small>
          </td>
          <td v-if="manager">
            <div class="lf-row-actions">
              <NcButton variant="tertiary" :aria-label="t('librefinance', 'Edit {name}', { name: account.name }, { escape: false, sanitize: false })"
                @click="edit(account)">
                <template #icon><NcIconSvgWrapper :path="mdiPencilOutline" :size="20" /></template>
              </NcButton>
              <NcButton variant="tertiary" :aria-label="t('librefinance', 'Delete {name}', { name: account.name }, { escape: false, sanitize: false })"
                @click="confirmDelete(account)">
                <template #icon><NcIconSvgWrapper :path="mdiDeleteOutline" :size="20" /></template>
              </NcButton>
            </div>
          </td>
        </tr></tbody></table>
      </div>
      <NcEmptyContent v-else :name="props.bankOnly ? t('librefinance', 'No bank or cash account registered') : t('librefinance', 'No account found')"
        :description="props.bankOnly
          ? t('librefinance', 'Add your first bank or cash account to organize payments, receipts and statements.')
          : t('librefinance', 'Change the filter or create an account in this financial workspace.')">
        <template v-if="props.bankOnly && manager" #action>
          <NcButton variant="primary" @click="create">{{ t('librefinance', 'New bank or cash account') }}</NcButton>
        </template>
      </NcEmptyContent>
      <details v-if="!props.bankOnly" class="lf-finance-explanation">
        <summary>{{ t('librefinance', 'What do Asset, Liability, Equity, Revenue and Expense mean?') }}</summary>
        <ul><li v-for="[label, description] in explanations" :key="label">
          <strong>{{ label }}:</strong> {{ description }}.</li></ul>
        <p>{{ t('librefinance', 'These classifications must remain stable to keep balances and results consistent.') }}</p>
      </details>
    </section>
    <NcDialog size="normal" content-classes="lf-finance-dialog-content" :open="dialog"
      :name="props.bankOnly ? (form.id ? t('librefinance', 'Edit bank or cash account') : t('librefinance', 'New bank or cash account'))
        : (form.id ? t('librefinance', 'Edit financial account') : t('librefinance', 'Create financial account'))"
      @update:open="dialog=$event">
      <form class="lf-dialog-form" @submit.prevent="submit">
        <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
        <NcNoteCard v-if="pendingCreateNote" type="warning" data-testid="account-pending-create">{{ pendingCreateNote }}</NcNoteCard>
        <NcButton v-if="form.tokenConsumed" variant="secondary" data-testid="account-new-request"
          @click.prevent="startNewRequest">{{ t('librefinance', 'Start a new request') }}</NcButton>
        <NcTextField v-model="form.name" :label="t('librefinance', 'Account name')" maxlength="150" required />
        <NcTextField v-if="!props.bankOnly" v-model="form.code"
          :label="t('librefinance', 'Accounting code')" maxlength="32"
          :disabled="Boolean(form.id) || working || Boolean(form.pendingCreate)" required :placeholder="t('librefinance', 'E.g. BANK-001')" />
        <LfSelect v-if="!props.bankOnly" id="lf-account-class"
          v-model="form.class" :label="t('librefinance', 'Accounting nature')"
          :disabled="Boolean(form.id) || working || Boolean(form.pendingCreate)" :options="filters.slice(1)" />
        <NcCheckboxRadioSwitch v-if="!props.bankOnly" v-model="form.group" type="checkbox"
          data-testid="account-group-switch"
          :disabled="working || Boolean(form.id && form.isBank) || Boolean(form.pendingCreate && form.class === 'asset' && form.isBank)">
          {{ t('librefinance', 'This is a group that organizes other accounts and cannot receive journal entries') }}
        </NcCheckboxRadioSwitch>
        <LfSelect v-if="!props.bankOnly" id="lf-account-parent" v-model="form.parentId"
          :label="t('librefinance', 'Group')" :options="parentOptions"
          :disabled="parentLocked" />
        <p v-if="!props.bankOnly && parentLocked" class="lf-muted">
          {{ t('librefinance', 'Enable this account before changing its group.') }}
        </p>
        <NcCheckboxRadioSwitch v-if="!props.bankOnly && form.class === 'asset' && !form.id && !form.group"
          v-model="form.isBank" type="checkbox" :disabled="working || Boolean(form.pendingCreate)">
          {{ t('librefinance', 'This account represents money held in a bank or in cash') }}
        </NcCheckboxRadioSwitch>
        <fieldset v-if="!form.group && (props.bankOnly || (form.class==='asset' && form.isBank))" class="lf-bank-account-fields">
          <legend>{{ t('librefinance', 'Bank details (optional)') }}</legend>
          <p class="lf-muted">{{ t('librefinance', 'Enter the information provided by the institution. Do not enter passwords, tokens, credentials or card numbers. These details do not connect your bank.') }}</p>
          <NcTextField v-for="[key, label, max] in bankFields" :key="key"
            v-model="form.bankDetails[key]" :label="label" :maxlength="max" />
          <div class="lf-bank-logo-form">
            <label for="lf-bank-account-logo-file">{{ t('librefinance', 'Institution logo (optional)') }}</label>
            <img v-if="form.id && form.logo_version" class="lf-bank-account-logo"
              :src="bankLogoUrl(form)" :alt="t('librefinance', 'Current logo')" />
            <input id="lf-bank-account-logo-file" type="file" accept="image/png,image/jpeg,image/webp"
              :aria-label="t('librefinance', 'Select bank logo')" @change="selectBankLogo" />
            <small v-if="logoData" class="lf-muted">{{ t('librefinance', 'Image selected for saving.') }}</small>
            <small class="lf-muted">{{ t('librefinance', 'PNG, JPG or WebP, up to 512 KB. Private profile image.') }}</small>
            <NcButton v-if="form.id && form.logo_version" variant="tertiary"
              :disabled="logoBusy || working" @click.prevent="removeBankLogo">{{ t('librefinance', 'Remove logo') }}</NcButton>
            <NcNoteCard v-if="logoProblem" type="error">{{logoProblem}}</NcNoteCard>
          </div>
        </fieldset>
        <NcCheckboxRadioSwitch v-if="form.id" v-model="form.active" type="checkbox">
          {{ form.group
            ? t('librefinance', 'Keep this group active')
            : t('librefinance', 'Allow new journal entries in this account') }}
        </NcCheckboxRadioSwitch>
        <NcNoteCard v-if="!props.bankOnly" type="info">{{ t('librefinance', 'An existing account code does not change because it identifies its journal entries. Accounts with a balance or history have restrictions on editing and deletion. Do not enter bank passwords here.') }}</NcNoteCard>
        <div class="lf-form-actions"><NcButton variant="tertiary" @click="dialog=false">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton type="submit" variant="primary" :disabled="working || logoBusy || logoReading">{{ t('librefinance', 'Save account') }}</NcButton></div>
      </form>
    </NcDialog>
    <NcDialog size="normal" content-classes="lf-finance-dialog-content"
      :open="Boolean(deleteTarget)" :name="t('librefinance', 'Delete account')"
      @update:open="!$event && (deleteTarget = null)">
      <div class="lf-dialog-form">
        <h3>{{ deleteTarget?.name }} ({{ deleteTarget?.code }})</h3>
        <NcNoteCard v-if="deleteError" type="error" role="alert">
          {{ t('librefinance', '{error}. The account was not deleted. Refresh the check and try again.', { error: deleteError }, { escape: false, sanitize: false }) }}
        </NcNoteCard>
        <p v-if="deleteBusy" role="status">{{ t('librefinance', 'Checking the history and links of this account…') }}</p>
        <template v-else-if="deletePreview && !deletePreview.canDelete">
          <NcNoteCard type="warning">
            {{ t('librefinance', 'This account cannot be deleted because it has history or links. Deletion does not erase journal entries, statements or invoices.') }}
          </NcNoteCard>
          <ul>
            <li v-for="reason in deletePreview.reasons" :key="reason">
              {{ deleteReasons[reason] || t('librefinance', 'Linked records must be preserved') }}.
            </li>
          </ul>
          <p>{{ t('librefinance', 'You can disable accounts without a balance while preserving their history.') }}</p>
        </template>
        <NcNoteCard v-else-if="deletePreview?.canDelete" type="warning">
          {{ t('librefinance', 'This account has no known journal entries or links. Deleting the account is permanent and cannot be undone. No financial records will be erased.') }}
        </NcNoteCard>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="deleteTarget=null">{{ t('librefinance', 'Close') }}</NcButton>
          <NcButton v-if="deletePreview && !deletePreview.canDelete" variant="secondary"
            @click="edit(deleteTarget); deleteTarget=null">{{ t('librefinance', 'Edit or disable') }}</NcButton>
          <NcButton v-if="deletePreview?.canDelete" variant="error" :disabled="deleteBusy"
            @click="deleteAccount">{{ t('librefinance', 'Delete account permanently') }}</NcButton>
          <NcButton v-if="deleteError" variant="secondary" :disabled="deleteBusy"
            @click="confirmDelete(deleteTarget)">{{ t('librefinance', 'Check again') }}</NcButton>
        </div>
      </div>
    </NcDialog>
    <NcDialog size="normal" content-classes="lf-finance-dialog-content" :open="tplOpen"
      :name="t('librefinance', 'Account templates')" @update:open="tplOpen=$event">
      <div class="lf-dialog-form" data-testid="account-templates-dialog">
        <NcNoteCard type="info">
          {{ t('librefinance', 'A template only adds accounts that are missing. Existing accounts, journal entries and balances are never changed. Templates are generic starting points, not a legal chart of accounts.') }}
        </NcNoteCard>
        <NcNoteCard v-if="tplError" type="error" role="alert">{{ tplError }}</NcNoteCard>
        <p v-if="tplBusy" role="status">{{ t('librefinance', 'Loading…') }}</p>
        <NcEmptyContent v-else-if="tplLoaded && !tplList.length && !tplError"
          :name="t('librefinance', 'No account templates are available.')" />
        <template v-else-if="tplList.length">
          <LfSelect id="lf-account-template" v-model="tplId" :label="t('librefinance', 'Template')" :options="tplOptions" />
          <NcButton variant="secondary" data-testid="account-template-preview" :disabled="tplBusy || !tplId"
            @click="previewTemplate">{{ t('librefinance', 'Preview') }}</NcButton>
          <div v-if="tplPreview" data-testid="account-template-preview-result">
            <p>{{ t('librefinance', '{create} accounts will be created; {unchanged} already exist and will not change.', { create: tplPreview.create.length, unchanged: tplPreview.unchanged.length }, { escape: false, sanitize: false }) }}</p>
            <ul class="lf-template-preview">
              <li v-for="item in tplPreview.create" :key="item.code">
                <strong>{{ item.code }}</strong> {{ item.name }}
                <small class="lf-muted">{{ item.kind === 'group' ? t('librefinance', 'Group (not postable)') : t('librefinance', 'Postable account') }}</small>
                <small class="lf-muted" data-testid="account-template-parent">{{ item.parent
                  ? t('librefinance', 'Under {parent}', { parent: item.parent }, { escape: false, sanitize: false })
                  : t('librefinance', 'Top level') }}</small>
              </li>
            </ul>
            <template v-if="tplUnchangedItems.length">
              <p>{{ t('librefinance', 'Existing accounts that will be reused without changes') }}</p>
              <!-- Not a <ul>/<li>: the create list above keeps its own list semantics and count. -->
              <div class="lf-template-preview" role="list" data-testid="account-template-unchanged">
                <div v-for="item in tplUnchangedItems" :key="item.code" role="listitem">
                  <strong>{{ item.code }}</strong>
                </div>
              </div>
            </template>
            <NcCheckboxRadioSwitch v-model="tplConfirm" type="checkbox" data-testid="account-template-confirm">
              {{ t('librefinance', 'I reviewed this preview and confirm creating these accounts') }}
            </NcCheckboxRadioSwitch>
          </div>
          <NcNoteCard v-if="tplDone" type="success" data-testid="account-template-done">
            {{ t('librefinance', '{created} accounts created.', { created: tplDone.created.length }, { escape: false, sanitize: false }) }}
          </NcNoteCard>
        </template>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" data-testid="account-templates-close" @click="tplOpen=false">{{ t('librefinance', 'Close') }}</NcButton>
          <NcButton variant="primary" data-testid="account-template-apply"
            :disabled="tplBusy || !tplPreview || !tplConfirm" @click="applyTemplate">
            {{ t('librefinance', 'Apply template') }}
          </NcButton>
        </div>
      </div>
    </NcDialog>
    <NcDialog size="large" content-classes="lf-finance-dialog-content" :open="obOpen"
      :name="t('librefinance', 'Opening balances')" @update:open="obOpen=$event">
      <div class="lf-dialog-form" data-testid="opening-balances-dialog">
        <NcNoteCard type="info">
          {{ t('librefinance', 'Enter the verified balance of each account at the cut-off date. Assets are debit balances; liabilities and equity are credit balances. A negative amount marks an abnormal balance. Blank amounts keep the account out of this journal; at most 200 accounts are recorded at once. One balanced journal is recorded only after you confirm the preview; accounts with posted history are not accepted, and later corrections use a regular reversal or adjustment.') }}
        </NcNoteCard>
        <NcNoteCard v-if="obError" type="error" role="alert">{{ obError }}</NcNoteCard>
        <NcTextField v-model="obDate" :label="t('librefinance', 'Cut-off date (YYYY-MM-DD)')" />
        <LfSelect id="lf-opening-counterpart" v-model="obCounterpart" :label="t('librefinance', 'Balancing equity account')"
          :options="obCounterpartOptions" />
        <p v-if="!obCounterpartOptions.length" class="lf-muted">{{ t('librefinance', 'Create an equity account to receive the balancing amount first.') }}</p>
        <div v-for="item in obCandidates.filter(a => String(a.id) !== obCounterpart)" :key="item.id">
          <NcTextField v-model="obAmounts[item.id]" :data-testid="'opening-amount-' + item.code"
            :label="item.code + ' · ' + item.name + ' (' + obClassNames[item.class] + ')'" />
        </div>
        <CustomFieldsPanel v-model="obFields" entity-kind="journal" />
        <NcButton variant="secondary" data-testid="opening-balances-preview"
          :disabled="obBusy || !obCounterpart || !obDate" @click="previewOpeningBalances">
          {{ t('librefinance', 'Preview') }}
        </NcButton>
        <div v-if="obPreview" data-testid="opening-balances-preview-result">
          <p>{{ t('librefinance', 'Cut-off {date} in {currency}; the balancing equity account {account} receives {amount}.', { date: obPreview.cutoffDate, currency: obPreview.currency, account: obPreview.counterpartCode, amount: money(-obPreview.counterpartPostingMinor || 0) }, { escape: false, sanitize: false }) }}</p>
          <ul class="lf-template-preview">
            <li v-for="line in obPreview.lines" :key="line.accountId + ':' + line.status">
              <strong>{{ line.code }}</strong> {{ line.name }}
              <small class="lf-muted">{{ line.status === 'unresolved'
                ? t('librefinance', 'Unresolved: missing or ambiguous amount')
                : money(line.amountMinor) }}</small>
            </li>
          </ul>
          <NcNoteCard v-if="obPreview.unresolvedCount" type="warning" role="alert">
            {{ t('librefinance', '{count} amounts are unresolved and block confirmation.', { count: obPreview.unresolvedCount }, { escape: false, sanitize: false }) }}
          </NcNoteCard>
          <NcNoteCard v-if="!obPreview.canConfirm && !obPreview.unresolvedCount" type="warning" role="alert"
            data-testid="opening-balances-blocked">
            {{ t('librefinance', 'This preview cannot be confirmed. Check for a required journal custom field, a preview without non-zero amounts, or more accounts than one journal accepts.') }}
          </NcNoteCard>
          <NcCheckboxRadioSwitch v-if="obPreview.canConfirm" v-model="obConfirm" type="checkbox" data-testid="opening-balances-confirm">
            {{ t('librefinance', 'I reviewed this preview and confirm recording these opening balances') }}
          </NcCheckboxRadioSwitch>
        </div>
        <NcNoteCard v-if="obDone" type="success" data-testid="opening-balances-done">
          {{ t('librefinance', 'Opening journal {id} recorded. Audit reference: {action} #{id}.', { id: obDone.journalId, action: obDone.auditAction }, { escape: false, sanitize: false }) }}
        </NcNoteCard>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" data-testid="opening-balances-close" @click="obOpen=false">{{ t('librefinance', 'Close') }}</NcButton>
          <NcButton variant="primary" data-testid="opening-balances-apply"
            :disabled="obBusy || !obPreview || !obConfirm" @click="confirmOpeningBalances">
            {{ t('librefinance', 'Record opening balances') }}
          </NcButton>
        </div>
      </div>
    </NcDialog>
  </div>
</template>

<style scoped>
.lf-bank-account-identity { display:flex;align-items:center;gap:10px }
.lf-bank-account-identity>div { display:flex;flex-direction:column;gap:2px }
.lf-bank-account-logo { width:36px;height:36px;object-fit:contain;border-radius:var(--border-radius-element) }
.lf-bank-account-fields { display:grid;gap:10px;border:1px solid var(--color-border);border-radius:var(--border-radius-large);padding:14px;min-width:0 }
.lf-bank-account-fields legend { font-weight:600;padding:0 6px }
.lf-bank-logo-form { display:flex;flex-direction:column;gap:8px }
</style>
