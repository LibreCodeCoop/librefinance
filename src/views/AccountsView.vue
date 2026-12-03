<!-- SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
import { computed, inject, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import { ledgerLocale, resolveMoneyContext } from '../money.js'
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
import LfPageHeader from '../components/LfPageHeader.vue'
import LfSortableHeader from '../components/LfSortableHeader.vue'
import { useLoadedSort } from '../composables/useLoadedSort.js'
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
  return financeError(e)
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
  try {
    const data = await new Promise((resolve,reject)=>{
      const reader = new FileReader()
      reader.onload = () => resolve(String(reader.result))
      reader.onerror = () => reject(new Error(t('librefinance', 'Failed to read the image.')))
      reader.readAsDataURL(file)
    })
    const match = /^data:image\/(?:png|jpeg|webp);base64,([A-Za-z0-9+/=]+)$/.exec(data)
    if (!match) throw new Error(invalidImageFormat())
    logoData.value = match[1]
  } catch(e) { logoProblem.value = e.message }
}
async function removeBankLogo() {
  if (!form.value.id || logoBusy.value || working.value) return
  logoBusy.value = true
  logoProblem.value = ''
  try {
    await financeApi('librefinance',Number(activeId.value),
      '/accounts/' + Number(form.value.id) + '/logo','DELETE')
    form.value.logo_version = null
    logoData.value = ''
    await refreshCurrent()
  } catch(e) { logoProblem.value = financeError(e) }
  finally { logoBusy.value = false }
}
const filters = [
  { value: 'all', label: t('librefinance', 'All classes') },
  { value: 'asset', label: t('librefinance', 'Asset') }, { value: 'liability', label: t('librefinance', 'Liability') },
  { value: 'equity', label: t('librefinance', 'Equity') }, { value: 'revenue', label: t('librefinance', 'Revenue') },
  { value: 'expense', label: t('librefinance', 'Expense') },
]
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
const parentLocked = computed(() => Boolean(form.value.id) && form.value.originalActive === false && !form.value.active)
// A parent must share the account class; never keep a stale selection.
watch(() => form.value.class, () => { if (!form.value.id) form.value.parentId = '0' })
function create() {
  problem.value = ''
  logoData.value = ''
  logoProblem.value = ''
  form.value = {
    id: 0, bankDetails: blankDetails(), logo_version: null, code: props.bankOnly ? 'BANK-' + crypto.randomUUID().replaceAll('-', '').slice(0, 20).toUpperCase() : '',
    name: '', class: 'asset', isBank: true, active: true,
    group: false, parentId: '0', originalGroup: false, originalParentId: '0',
  }
  dialog.value = true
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
watch(tplId, () => { tplPreview.value = null; tplConfirm.value = false; tplDone.value = null })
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
function edit(account) {
  problem.value = ''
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
  if (working.value || logoBusy.value) return
  problem.value = ''
  working.value = true
  let movedBeforeFailure = false
  let kindChangedBeforeFailure = false
  let accountSavedBeforeFailure = false
  let deactivationAttempted = false
  // One workspace and one logo for the whole save: a workspace switch or another
  // dialog edit while requests are pending must not redirect later writes.
  const spaceId = Number(activeId.value)
  const submittedLogo = logoData.value
  // The form object that owns this save; the failure handler must not touch another dialog.
  const live = form.value
  const draftOf = f => JSON.stringify([f.code, f.name, f.class, f.isBank, f.active, f.group, f.parentId, f.bankDetails])
  let submittedDraft = draftOf(live)
  // Parent selection at submission time; later edits are tracked against it, not the server baseline.
  const submittedParent = live.parentId
  const submittedActive = live.active
  const submittedName = live.name.trim()
  const submittedDetails = { ...live.bankDetails }
  const draftChangedSince = (f, snapshot) => draftOf(f) !== snapshot || logoData.value !== submittedLogo
  try {
    // Snapshot what the user submitted; later edits stay unsaved and confirmed
    // state is recorded on the live form only from what was really sent.
    const selected = { ...live, bankDetails: { ...live.bankDetails } }

    const group = !props.bankOnly && selected.group
    const usesBankDetails = !group && (props.bankOnly || (selected.class === 'asset' && selected.isBank))
    const details = usesBankDetails ? selected.bankDetails : {}
    let accountId = Number(selected.id)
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
      if (!props.bankOnly && reactivating && selected.parentId !== selected.originalParentId && selected.originalParentId !== '0') {
        const currentParent = accounts.value.find(item => String(item.id) === selected.originalParentId)
        if (currentParent && !currentParent.active) {
          problem.value = t('librefinance', 'The current group of this account is inactive. Enable that group first, then enable and move the account.')
          return
        }
      }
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
        if (!Object.keys(payload).length) return
        const saved = await financeApi('librefinance', spaceId, '/accounts/' + accountId, 'PUT', payload)
        accountSavedBeforeFailure = true
        // Record the server-acknowledged status (the PUT response, not the submitted
        // value) so a retry after a partial failure keeps the conversion-before-
        // deactivation ordering and a concurrently disabled account is not moved.
        const acknowledgedActive = typeof saved?.active === 'boolean' ? saved.active : selected.active
        // The visible status follows the server only if the user did not edit it meanwhile.
        if (live.active === selected.active) live.active = acknowledgedActive
        selected.originalActive = acknowledgedActive
        live.originalActive = acknowledgedActive
        live.originalName = selected.name.trim()
        live.originalDetails = JSON.stringify(selected.bankDetails)
      }
      // Reactivate first; deactivate only after hierarchy changes (inactive accounts cannot be changed).
      // A parent-only or kind-only save must not resend a stale `active` (the account may
      // have been disabled elsewhere while the dialog was open). Deliberate reactivation
      // changes `active` and still saves first; an unchanged save keeps saving.
      const metadataChanged = selected.name.trim() !== selected.originalName
        || selected.active !== selected.originalActive
        || (usesBankDetails && JSON.stringify(selected.bankDetails) !== selected.originalDetails)
      const hierarchyChanged = !props.bankOnly
        && (group !== selected.originalGroup || selected.parentId !== selected.originalParentId)
      if (!deactivating && (metadataChanged || !hierarchyChanged)) await saveAccount()
      // The server re-checks references, class, cycles and depth for each change.
      if (!props.bankOnly && group !== selected.originalGroup) {
        await financeApi('librefinance', spaceId, '/accounts/' + accountId + '/kind', 'PUT',
          { kind: group ? 'group' : 'leaf' })
        selected.originalGroup = group
        live.originalGroup = group
        kindChangedBeforeFailure = true
      }
      if (!props.bankOnly && selected.parentId !== selected.originalParentId) {
        const sentParent = selected.parentId
        await financeApi('librefinance', spaceId, '/accounts/' + accountId + '/parent', 'PUT',
          { parentId: sentParent === '0' ? null : Number(sentParent) })
        selected.originalParentId = sentParent
        live.originalParentId = sentParent
        movedBeforeFailure = true
      }
      if (deactivating) {
        deactivationAttempted = true
        await saveAccount()
      }
    } else {
      const created = await financeApi('librefinance', spaceId, '/accounts', 'POST', {
        code: selected.code.trim(), name: selected.name.trim(),
        class: props.bankOnly ? 'asset' : selected.class,
        isBank: usesBankDetails, bankDetails: details,
        ...(group ? { kind: 'group' } : {}),
        ...(!props.bankOnly && selected.parentId !== '0' ? { parentId: Number(selected.parentId) } : {}),
      })
      accountId = Number(created.id)
      selected.id = accountId
      live.id = accountId
      // Baselines are the acknowledged server state, separate from later draft edits.
      const acknowledgedParent = !props.bankOnly && selected.parentId !== '0' ? selected.parentId : '0'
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
      selected.originalGroup = Boolean(group)
      live.originalGroup = Boolean(group)
      selected.originalParentId = acknowledgedParent
      live.originalParentId = acknowledgedParent
      selected.originalActive = true
      live.originalActive = true
      // The name and bank details acknowledged by the create; the live draft is left as is
      // so edits made while the request was pending stay detectable on the next save.
      live.originalName = selected.name.trim()
      live.originalDetails = JSON.stringify(selected.bankDetails)
    }
    if (usesBankDetails && submittedLogo) {
      try {
        await financeApi('librefinance', spaceId,
          '/accounts/' + accountId + '/logo','POST',{imageBase64: submittedLogo})
      } catch(e) {
        // Show the upload error only if this form still owns the dialog.
        if (form.value === live) {
          logoProblem.value = t('librefinance', 'Account saved, but the image was not uploaded: {error}', { error: financeError(e) }, { escape: false, sanitize: false })
        }
        await refreshCurrent({ preserveView: true })
        return
      }
    }
    await refreshCurrent({ preserveView: true })
    if (form.value === live && usesBankDetails && submittedLogo) {
      // A form that stays open must show the logo that was just stored.
      const stored = accounts.value.find(item => Number(item.id) === accountId)
      if (stored) live.logo_version = stored.logo_version
    }
    const editedWhileSaving = form.value === live && draftChangedSince(live, submittedDraft)
    if (form.value === live && logoData.value === submittedLogo) logoData.value = ''
    // The dialog may now show another account; close only the form that was saved,
    // and keep it open when the draft changed while the save was pending.
    if (form.value === live && !editedWhileSaving) dialog.value = false
  } catch (e) {
    const owns = () => form.value === live && Number(activeId.value) === spaceId
    let message = hierarchyError(e)
    if (deactivationAttempted && e?.response?.data?.error === 'account_has_children') {
      // The group stays a group here; the blocker is its active child accounts.
      message = t('librefinance', 'Disable or move the active child accounts of this group before disabling it.')
    }
    if (kindChangedBeforeFailure && !movedBeforeFailure) {
      message = t('librefinance', 'The account type change was saved, but another change was not: {error}', { error: message }, { escape: false, sanitize: false })
    } else if (movedBeforeFailure) {
      // Requests are separate: say which change is already stored and which failed.
      message = t('librefinance', 'The group change was saved, but another change was not: {error}', { error: message }, { escape: false, sanitize: false })
    } else if (accountSavedBeforeFailure) {
      message = t('librefinance', 'The name or status change was saved, but another change was not: {error}', { error: message }, { escape: false, sanitize: false })
    }
    if (owns()) problem.value = message
    // A partial multi-step edit may already be stored; show the real state.
    const before = accounts.value
    await refreshCurrent({ preserveView: true }).catch(() => {})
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
      const serverParent = current.parent_id ? String(current.parent_id) : '0'
      const serverGroup = isGroup(current)
      if (live.parentId === submittedParent && live.parentId === live.originalParentId) live.parentId = serverParent
      if (live.group === live.originalGroup) live.group = serverGroup
      live.originalParentId = serverParent
      live.originalGroup = serverGroup
      // A retry must not resend a name or bank details the user did not change:
      // untouched fields follow the server so a concurrent rename is not overwritten.
      // An edit made while the save was pending (even back to the old value) is kept.
      if (live.name.trim() === live.originalName && live.name.trim() === submittedName) live.name = current.name
      live.originalName = current.name
      const serverDetails = Object.fromEntries(Object.keys(blankDetails()).map(key => {
        const snake = key.replace(/[A-Z]/g, letter => '_' + letter.toLowerCase())
        return [key, current[snake] || '']
      }))
      // Reconcile each field on its own: an edited IBAN must not freeze a refreshed
      // branch number (which a retry would otherwise overwrite with the stale value).
      let previousDetails = {}
      try { previousDetails = JSON.parse(live.originalDetails) ?? {} } catch { previousDetails = {} }
      live.bankDetails = Object.fromEntries(Object.keys(serverDetails).map(key => {
        const mine = live.bankDetails[key] ?? ''
        const untouched = mine === (previousDetails[key] ?? '') && mine === (submittedDetails[key] ?? '')
        return [key, untouched ? serverDetails[key] : live.bankDetails[key]]
      }))
      live.originalDetails = JSON.stringify(serverDetails)
      // Same rule for status: only an untouched draft follows the server, so a
      // concurrent disable is not mistaken for a pending reactivation on retry.
      if (live.active === submittedActive && live.active === live.originalActive) live.active = current.active
      live.originalActive = current.active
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
      <div v-if="!props.bankOnly && listed.length" class="lf-filter-row lf-account-filter">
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
            <small v-if="isGroup(account)" class="lf-muted"> {{ t('librefinance', 'Total of accounts inside') }}</small>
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
        <NcTextField v-model="form.name" :label="t('librefinance', 'Account name')" maxlength="150" required />
        <NcTextField v-if="!props.bankOnly" v-model="form.code"
          :label="t('librefinance', 'Accounting code')" maxlength="32"
          :disabled="Boolean(form.id) || working" required :placeholder="t('librefinance', 'E.g. BANK-001')" />
        <LfSelect v-if="!props.bankOnly" id="lf-account-class"
          v-model="form.class" :label="t('librefinance', 'Accounting nature')"
          :disabled="Boolean(form.id) || working" :options="filters.slice(1)" />
        <NcCheckboxRadioSwitch v-if="!props.bankOnly" v-model="form.group" type="checkbox"
          data-testid="account-group-switch" :disabled="working || Boolean(form.id && form.isBank)">
          {{ t('librefinance', 'This is a group that organizes other accounts and cannot receive journal entries') }}
        </NcCheckboxRadioSwitch>
        <LfSelect v-if="!props.bankOnly" id="lf-account-parent" v-model="form.parentId"
          :label="t('librefinance', 'Group')" :options="parentOptions"
          :disabled="parentLocked" />
        <p v-if="!props.bankOnly && parentLocked" class="lf-muted">
          {{ t('librefinance', 'Enable this account before changing its group.') }}
        </p>
        <NcCheckboxRadioSwitch v-if="!props.bankOnly && form.class === 'asset' && !form.id && !form.group"
          v-model="form.isBank" type="checkbox" :disabled="working">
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
          {{ t('librefinance', 'Allow new journal entries in this account') }}
        </NcCheckboxRadioSwitch>
        <NcNoteCard v-if="!props.bankOnly" type="info">{{ t('librefinance', 'An existing account code does not change because it identifies its journal entries. Accounts with a balance or history have restrictions on editing and deletion. Do not enter bank passwords here.') }}</NcNoteCard>
        <div class="lf-form-actions"><NcButton variant="tertiary" @click="dialog=false">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton type="submit" variant="primary" :disabled="working || logoBusy">{{ t('librefinance', 'Save account') }}</NcButton></div>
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
