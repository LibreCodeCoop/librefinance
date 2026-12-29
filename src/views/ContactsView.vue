<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { latestRequest } from '../latestRequest.js'
import { computed, inject, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import { mdiAccountCircleOutline, mdiCardAccountDetailsOutline, mdiCheckCircleOutline, mdiMapMarkerOutline,
  mdiPencilOutline, mdiPlus, mdiSwapVertical } from '@mdi/js'
import LfSelect from '../components/LfSelect.vue'
import LfLogoField from '../components/LfLogoField.vue'
import LfRecordLogo from '../components/LfRecordLogo.vue'
import LfUserField from '../components/LfUserField.vue'
import LfContactSelect from '../components/LfContactSelect.vue'
import LfPageHeader from '../components/LfPageHeader.vue'
import LfSortableHeader from '../components/LfSortableHeader.vue'
import { useLoadedSort } from '../composables/useLoadedSort.js'
import { useListTable } from '../composables/useListTable.js'
import LfDataTable from '../components/LfDataTable.vue'
import CustomFieldsPanel from '../components/CustomFieldsPanel.vue'
import ContactProfileFields from '../components/ContactProfileFields.vue'
import PayeeDestinationsPanel from '../components/PayeeDestinationsPanel.vue'
import ContactMergeDialog from '../components/ContactMergeDialog.vue'
import FieldStudioShortcut from '../components/FieldStudioShortcut.vue'
import LfFilterBar from '../components/LfFilterBar.vue'
import LfSearchField from '../components/LfSearchField.vue'
import { useUrlFilters } from '../composables/useUrlFilters.js'
import { oneOf } from '../urlFilters.js'
import { financeApi, financeError, financeRead } from '../services/api.js'
import { formatTaxId } from '../taxId.js'
import { readLogoFile } from '../recordLogo.js'

const props = defineProps({ section: { type: String, default: 'contacts' } })
const w = inject('lfWorkspace')
const { activeId, manager, busy, contacts, items, contactNextAfterId,
  itemNextAfterId, money, refreshCurrent, loadMoreCatalog, contactAccessEpoch, invalidateContacts, isContactAccessDenied } = w
const active = computed(() => props.section === 'items' ? 'items' : 'contacts')
const personal = computed(() => w.space.value?.kind === 'personal')
const pageTitle = computed(() => active.value === 'items' ? t('librefinance', 'Products and services')
  : personal.value ? t('librefinance', 'People and businesses') : t('librefinance', 'Customers and suppliers'))
const editId = ref(null)
const editingItem = ref(null)
const dialog = ref('')
const viewing = ref(false)
let dialogGeneration = 0
let dialogOpener = null

function rememberDialogOpener(event) {
  dialogOpener = event?.currentTarget instanceof HTMLElement
    ? event.currentTarget
    : (document.activeElement instanceof HTMLElement ? document.activeElement : null)
}

function returnDialogFocus() {
  return dialogOpener?.isConnected ? dialogOpener : false
}
const emptyAddress = () => ({ line1:'', line2:'', city:'', region:'', postalCode:'', country:'' })
const profileBaseline = ref(null)
const contactActiveBaseline = ref(null)
const contactUserBaseline = ref('')
const editProfile = (profile = {}) => ({
  contactPerson:profile.contactPerson ?? '', phone:profile.phone ?? '', website:profile.website ?? '',
  billingAddress:{...emptyAddress(), ...profile.billingAddress},
  shippingAddress:{...emptyAddress(), ...profile.shippingAddress},
})
// For an existing contact only submit changed profile fields; the API
// preserves omitted fields even when another caller updates a different one.
function changedProfile() {
  const current = form.value.profile
  if (!profileBaseline.value) return current
  const patch = {}
  for (const key of ['contactPerson', 'phone', 'website']) {
    if ((current[key] ?? '') !== (profileBaseline.value[key] ?? '')) patch[key] = current[key] || null
  }
  for (const key of ['billingAddress', 'shippingAddress']) {
    const changes = {}
    for (const field of Object.keys(emptyAddress())) {
      if ((current[key]?.[field] ?? '') !== (profileBaseline.value[key]?.[field] ?? '')) {
        changes[field] = current[key]?.[field] || null
      }
    }
    if (Object.keys(changes).length) patch[key] = changes
  }
  return patch
}
// Logo or photo of the open contact: a chosen file or a removal is applied when the form is saved.
const logoVersion = ref(null)
const logoData = ref('')
const logoRemoved = ref(false)
const logoReading = ref(false)
const logoProblem = ref('')
let logoToken = 0
function resetLogo(version = null) {
  ++logoToken
  logoVersion.value = version
  logoData.value = ''
  logoRemoved.value = false
  logoReading.value = false
  logoProblem.value = ''
}
async function selectLogo(file) {
  logoProblem.value = ''
  const token = ++logoToken
  logoReading.value = true
  try {
    const data = await readLogoFile(file)
    if (token === logoToken) { logoData.value = data; logoRemoved.value = false }
  } catch (e) { if (token === logoToken) logoProblem.value = e.message }
  finally { if (token === logoToken) logoReading.value = false }
}
function removeLogo() {
  ++logoToken
  logoReading.value = false
  logoProblem.value = ''
  logoData.value = ''
  logoRemoved.value = true
}
const working = ref(false)
const problem = ref('')
const form = ref({
  name:'', kind:'customer', email:'', taxId:'', userId:'', active:true, defaultAttributedContactId:0,
  sku:'', description:'', price:'', customFields:{}, profile:editProfile(),
})
// Sent only when changed, so an archived default customer never blocks saving the rest of the contact.
const contactDefaultBaseline = ref(0)
// Existing customer/vendor/both enum is unchanged; only the labels change.
const contactKinds = computed(() => personal.value ? [
  {value:'customer',label:t('librefinance', 'People I receive money from')},
  {value:'vendor',label:t('librefinance', 'People I pay')},
  {value:'both',label:t('librefinance', 'Pay and receive')},
  {value:'payee',label:t('librefinance', 'Payee (purchases only)')},
] : [
  {value:'customer',label:t('librefinance', 'Customer')},
  {value:'vendor',label:t('librefinance', 'Supplier')},
  {value:'both',label:t('librefinance', 'Customer and supplier')},
  {value:'payee',label:t('librefinance', 'Payee (purchases only)')},
])
const itemKinds = [{value:'service',label:t('librefinance', 'Service')},{value:'product',label:t('librefinance', 'Product')}]
const search = ref(new URLSearchParams(window.location.search).get('search') || '')
const searchTerm = ref(search.value.trim())
const searchResults = ref([])
const searchNext = ref(null)
const searchLoading = ref(false)
const searchProblem = ref('')
let searchSequence = 0
const searchRequest = latestRequest()
// Products and services are a small catalog sorted in memory; contacts page
// on the server, so their sort is a server order (name or type).
const localSort = useLoadedSort('')
const contactColumns = [
  { key: 'name', label: t('librefinance', 'Contact'), sortable: true, required: true },
  { key: 'kind', label: t('librefinance', 'Type'), sortable: true, class: 'lf-col-secondary' },
  { key: 'email', label: t('librefinance', 'Email'), sortable: true, class: 'lf-col-wrap lf-col-detail' },
  { key: 'tax_id', label: t('librefinance', 'Identification'), sortable: true, class: 'lf-col-detail' },
  { key: 'city', label: t('librefinance', 'City'), sortable: true, hidden: true, class: 'lf-col-detail' },
  { key: 'active', label: t('librefinance', 'Status'), sortable: true, class: 'lf-col-secondary' },
]
const contactTable = useListTable('contacts', contactColumns, { spaceId: () => activeId.value })
const contactOrder = computed(() => active.value === 'contacts' && contactTable.sortKey.value
  ? contactTable.sortKey.value + '_' + contactTable.sortDirection.value : '')
const searchNextKey = ref(null)
// Contact filters are applied by the server, like the search, so they cover
// every contact and never narrow the shared catalog used by the selectors.
const contactFilters = ref({ kind: 'all', status: 'all', account: 'all', address: 'all', document: 'all' })
const kindNegated = ref(false)
const contactQuery = computed(() => {
  if (active.value !== 'contacts') return ''
  const params = new URLSearchParams()
  for (const [name, value] of Object.entries(contactFilters.value)) {
    if (value !== 'all') params.set(name, value)
  }
  if (kindNegated.value && contactFilters.value.kind !== 'all') params.set('exclude', 'kind')
  return params.toString()
})
// A search, a filter or a sort lists the server's results instead of the loaded catalog.
const querying = computed(() => Boolean(searchTerm.value || contactQuery.value || contactOrder.value))
const shownContacts = computed(() => querying.value ? (active.value === 'contacts' ? searchResults.value : []) : contacts.value)
const shownItems = computed(() => localSort.order(querying.value ? (active.value === 'items' ? searchResults.value : []) : items.value))
async function loadSearch(append = false) {
  const term = searchTerm.value.trim().slice(0, 120)
  const token = ++searchSequence
  const signal = searchRequest.start()
  if (!querying.value || !activeId.value) {
    searchResults.value = []
    searchNext.value = null
    searchNextKey.value = null
    searchProblem.value = ''
    searchLoading.value = false
    return
  }
  searchLoading.value = true
  searchProblem.value = ''
  try {
    const entity = active.value === 'contacts' ? 'contacts' : 'items'
    const afterId = append ? searchNext.value : null
    const ordered = entity === 'contacts' && contactOrder.value
    const url = '/' + entity + '?search=' + encodeURIComponent(term)
      + (afterId ? '&afterId=' + Number(afterId) : '')
      + (ordered ? '&order=' + contactOrder.value : '')
      + (ordered && afterId ? '&afterKey=' + encodeURIComponent(searchNextKey.value ?? '') : '')
      + (entity === 'contacts' && contactQuery.value ? '&' + contactQuery.value : '')
    const result = await financeRead('librefinance', Number(activeId.value), url, signal)
    if (token !== searchSequence) return
    searchResults.value = append ? [...searchResults.value, ...result[entity]] : result[entity]
    searchNext.value = result.nextAfterId
    searchNextKey.value = result.nextAfterKey ?? null
  } catch (error) {
    if (token === searchSequence) {
      if (active.value === 'contacts' && isContactAccessDenied(error)) invalidateContacts()
      // Rows of the previous query are not an answer to this one.
      if (!append) searchResults.value = []
      searchProblem.value = financeError(error)
    }
  } finally {
    if (token === searchSequence) searchLoading.value = false
  }
}
// Typing again abandons the search in progress; the field always sends the final text next.
function interruptSearch() {
  if (!searchLoading.value) return
  ++searchSequence
  searchRequest.stop()
}
function applySearch(value) {
  search.value = value
  const term = value.trim().slice(0,120)
  // The same text again after an abandoned search: read the list anew.
  if (term === searchTerm.value && searchLoading.value) loadSearch()
  searchTerm.value = term
  const url = new URL(window.location.href)
  if (searchTerm.value) url.searchParams.set('search', searchTerm.value)
  else url.searchParams.delete('search')
  window.history.replaceState(window.history.state,'',url.pathname+url.search)
}
const filterDescriptors = computed(() => [
  { id: 'kind', label: t('librefinance', 'Type'), icon: mdiSwapVertical, type: 'choice',
    options: [{ value: 'all', label: t('librefinance', 'All') }, ...contactKinds.value], value: contactFilters.value.kind,
    defaultValue: 'all', negatable: true, negated: kindNegated.value },
  { id: 'status', label: t('librefinance', 'Status'), icon: mdiCheckCircleOutline, type: 'choice',
    options: [{ value: 'all', label: t('librefinance', 'All') },
      { value: 'active', label: t('librefinance', 'Active') },
      { value: 'archived', label: t('librefinance', 'Inactive') }],
    value: contactFilters.value.status, defaultValue: 'all' },
  { id: 'account', label: t('librefinance', 'Nextcloud account'), icon: mdiAccountCircleOutline, type: 'choice',
    options: [{ value: 'all', label: t('librefinance', 'All') },
      { value: 'linked', label: t('librefinance', 'Linked to an account') },
      { value: 'unlinked', label: t('librefinance', 'Without an account') }],
    value: contactFilters.value.account, defaultValue: 'all' },
  { id: 'address', label: t('librefinance', 'Address'), icon: mdiMapMarkerOutline, type: 'choice',
    options: [{ value: 'all', label: t('librefinance', 'All') },
      { value: 'complete', label: t('librefinance', 'Complete billing address') },
      { value: 'incomplete', label: t('librefinance', 'Incomplete billing address') }],
    value: contactFilters.value.address, defaultValue: 'all' },
  { id: 'document', label: t('librefinance', 'Identification'), icon: mdiCardAccountDetailsOutline, type: 'choice',
    options: [{ value: 'all', label: t('librefinance', 'All') },
      { value: 'cpf', label: 'CPF' }, { value: 'cnpj', label: 'CNPJ' },
      { value: 'none', label: t('librefinance', 'No identification') }],
    value: contactFilters.value.document, defaultValue: 'all' },
])
function updateContactFilter(id, value) {
  contactFilters.value = { ...contactFilters.value, [id]: value }
}
function clearContactFilters() {
  contactFilters.value = { kind: 'all', status: 'all', account: 'all', address: 'all', document: 'all' }
  kindNegated.value = false
  applySearch('')
}
useUrlFilters({
  kind: { default: 'all', parse: oneOf(['all', 'customer', 'vendor', 'both', 'payee']) },
  status: { default: 'all', parse: oneOf(['all', 'active', 'archived']) },
  account: { default: 'all', parse: oneOf(['all', 'linked', 'unlinked']) },
  address: { default: 'all', parse: oneOf(['all', 'complete', 'incomplete']) },
  document: { default: 'all', parse: oneOf(['all', 'cpf', 'cnpj', 'none']) },
  not: { default: '', parse: oneOf(['kind']) },
}, {
  ...Object.fromEntries(['kind', 'status', 'account', 'address', 'document'].map(name => [name, {
    get: () => contactFilters.value[name],
    set: value => { contactFilters.value = { ...contactFilters.value, [name]: value } },
  }])),
  not: { get: () => (kindNegated.value ? 'kind' : ''), set: value => { kindNegated.value = value === 'kind' } },
}, { enabled: () => active.value === 'contacts',
  saved: active.value === 'contacts' ? contactTable.savedFilters() : '',
  onWrite: query => { if (active.value === 'contacts') contactTable.rememberFilters(query) } })
function clearSearchResults() {
  ++searchSequence
  searchRequest.stop()
  searchResults.value = []
  searchNext.value = null
  searchNextKey.value = null
  searchProblem.value = ''
  searchLoading.value = false
}
// Do not send the old search term to a different workspace or catalog.
watch([activeId, active], () => {
  clearSearchResults()
  search.value = ''
  searchTerm.value = ''
}, { flush: 'sync' })
// The rows on screen stay, dimmed and not clickable, until the new query answers; its cursor does not.
let listedByQuery = querying.value
watch([searchTerm, contactQuery, contactOrder], () => {
  const shown = listedByQuery ? searchResults.value : (active.value === 'contacts' ? contacts.value : items.value)
  clearSearchResults()
  listedByQuery = querying.value
  if (listedByQuery) searchResults.value = shown
  loadSearch()
}, { flush: 'sync' })
onMounted(() => { if (querying.value) loadSearch() })
onBeforeUnmount(() => { ++searchSequence; searchRequest.stop() })
function newRecord(event) {
  rememberDialogOpener(event)
  dialogGeneration++
  viewing.value = false
  profileBaseline.value = null
  contactActiveBaseline.value = null
  contactUserBaseline.value = ''
  editId.value = null
  editingItem.value = null
  form.value = { name:'',kind:active.value==='contacts'?'customer':'service',
    email:'',taxId:'',userId:'',active:true,defaultAttributedContactId:0,sku:'',description:'',price:'',customFields:{},profile:editProfile() }
  contactDefaultBaseline.value = 0
  problem.value = ''
  resetLogo()
  dialog.value = active.value
}
function editContact(row, event) {
  rememberDialogOpener(event)
  dialogGeneration++
  viewing.value = !manager.value
  profileBaseline.value = editProfile(row.profile ?? {})
  contactActiveBaseline.value = row.active
  contactUserBaseline.value = row.user_id || ''
  editId.value = row.id
  editingItem.value = null
  form.value = { ...form.value,name:row.name,kind:row.kind,
    email:row.email||'',taxId:row.tax_id||'',userId:row.user_id||'',active:row.active,
    defaultAttributedContactId:Number(row.default_attributed_contact_id)||0,
    profile:editProfile(row.profile ?? {}),customFields:{...row.custom_fields} }
  contactDefaultBaseline.value = Number(row.default_attributed_contact_id)||0
  problem.value = ''
  resetLogo(row.logo_version ?? null)
  dialog.value = 'contacts'
}
function editItem(row, event) {
  rememberDialogOpener(event)
  dialogGeneration++
  viewing.value = false
  editId.value = row.id
  editingItem.value = row
  form.value = { ...form.value,name:row.name,kind:row.kind,sku:row.sku,
    description:row.description || '',price:w.amountInput(row.unit_price_minor, row),active:row.active,
    customFields:{...row.custom_fields} }
  problem.value = ''
  dialog.value = 'items'
}
function closeDialog(restoreFocus = false) {
  const opener = dialogOpener
  const generation = ++dialogGeneration
  dialogOpener = null
  dialog.value = ''
  working.value = false
  problem.value = ''
  resetLogo()
  // The native focus trap is activated after the enter transition. A keyboard
  // dismissal during that transition still needs to restore the actual opener.
  if (restoreFocus && opener) {
    nextTick(() => {
      if (generation === dialogGeneration && !dialog.value && opener.isConnected) opener.focus()
    })
  }
}

function handleDialogEscape(event) {
  // NcModal's hotkey deliberately ignores input elements. Handle Escape in
  // our form, but leave an expanded select to consume its own Escape first.
  if (event.isComposing || event.defaultPrevented
    || event.target?.closest('[role="combobox"][aria-expanded="true"]')) return
  event.preventDefault()
  closeDialog(true)
}
watch(contactAccessEpoch, () => {
  if (active.value !== 'contacts') return
  clearSearchResults()
  if (dialog.value === 'contacts') closeDialog()
  editId.value = null
  profileBaseline.value = null
  contactActiveBaseline.value = null
  contactUserBaseline.value = ''
  form.value = { name:'', kind:'customer', email:'', taxId:'', userId:'', active:true,
    sku:'', description:'', price:'', customFields:{}, profile:editProfile() }
}, { flush: 'sync' })
watch([activeId, active], () => closeDialog(), { flush: 'sync' })
watch(manager, allowed => { if (!allowed && dialog.value && !viewing.value) closeDialog() }, { flush: 'sync' })
onBeforeUnmount(() => { ++dialogGeneration; dialogOpener = null })
async function save() {
  if (viewing.value || !manager.value || working.value || logoReading.value || !form.value.name.trim()) return
  const token = ++dialogGeneration
  const spaceId = Number(activeId.value)
  working.value = true
  problem.value = ''
  try {
    if (dialog.value === 'contacts') {
      const data = {name:form.value.name.trim(),kind:form.value.kind,
        email:form.value.email.trim()||null,taxId:form.value.taxId.trim()||null,
        customFields:form.value.customFields,profile:changedProfile()}
      if (editId.value && form.value.active !== contactActiveBaseline.value) data.active = form.value.active
      if (form.value.userId !== contactUserBaseline.value) data.userId = form.value.userId
      const defaultCustomer = Number(form.value.defaultAttributedContactId) || 0
      if (defaultCustomer !== contactDefaultBaseline.value) data.defaultAttributedContactId = defaultCustomer || null
      const saved = await financeApi('librefinance',spaceId,
        '/contacts' + (editId.value ? '/' + editId.value : ''),
        editId.value ? 'PUT' : 'POST',data)
      if (token !== dialogGeneration || spaceId !== Number(activeId.value)) return
      if (logoData.value || (logoRemoved.value && logoVersion.value)) {
        // The contact is stored: a retry after a failed image must update it, not create another.
        if (!editId.value) {
          editId.value = saved.id
          contactActiveBaseline.value = saved.active
        }
        contactUserBaseline.value = saved.user_id || ''
        contactDefaultBaseline.value = Number(saved.default_attributed_contact_id) || 0
        profileBaseline.value = editProfile(saved.profile ?? {})
        try {
          await financeApi('librefinance', spaceId, '/contacts/' + saved.id + '/logo',
            logoData.value ? 'POST' : 'DELETE', logoData.value ? { imageBase64: logoData.value } : undefined)
        } catch (e) {
          if (token !== dialogGeneration || spaceId !== Number(activeId.value)) return
          logoProblem.value = t('librefinance', 'Contact saved, but the image was not updated: {error}', { error: financeError(e) }, { escape: false, sanitize: false })
          await refreshCurrent({ preserveView: true })
          // The search results are a separate list: without this they keep the contact's old data.
          if (token === dialogGeneration && spaceId === Number(activeId.value) && querying.value) await loadSearch()
          return
        }
      }
    } else {
      const data = {sku:form.value.sku.trim(),name:form.value.name.trim(),
        kind:form.value.kind,description:form.value.description.trim()||null,
        unitPriceMinor:w.parseMoney(form.value.price, editingItem.value),active:form.value.active,customFields:form.value.customFields}
      await financeApi('librefinance',spaceId,
        '/items' + (editId.value ? '/' + editId.value : ''),
        editId.value ? 'PUT' : 'POST',data)
    }
    if (token !== dialogGeneration || spaceId !== Number(activeId.value)) return
    await refreshCurrent()
    if (token !== dialogGeneration || spaceId !== Number(activeId.value)) return
    if (querying.value) await loadSearch()
    if (token === dialogGeneration) closeDialog(true)
  } catch (e) {
    if (token !== dialogGeneration) return
    const message = financeError(e)
    problem.value = message
    if (dialog.value === 'contacts') {
      const status = e.response?.status
      const code = e.response?.data?.error
      let lost = status === 401 || (status === 404 && code === 'space_not_found')
      // A manage denial alone does not establish loss of read access.
      // Check the actual read capability; a missing individual contact
      // likewise does not invalidate an otherwise accessible catalog.
      if (!lost && status === 403) {
        try {
          await financeApi('librefinance', spaceId, '/contacts')
        } catch (readError) {
          lost = isContactAccessDenied(readError)
        }
      }
      if (lost && token === dialogGeneration && spaceId === Number(activeId.value)) {
        invalidateContacts()
        // Invalidation closes the dialog and discards its form. Keep the
        // denial visible in the current workspace, not in a stale dialog.
        w.error.value = message
      }
    }
  } finally { if (token === dialogGeneration) working.value = false }
}
// Merging duplicates: the edited contact is the one that is kept.
const merging = ref(null)
function openMerge() {
  const row = [...contacts.value, ...searchResults.value].find(c => Number(c.id) === Number(editId.value))
  merging.value = { ...(row || {}), id: Number(editId.value), name: form.value.name, tax_id: form.value.taxId || null,
    user_id: contactUserBaseline.value || null }
}
async function merged() {
  const spaceId = Number(activeId.value)
  merging.value = null
  closeDialog(true)
  await refreshCurrent({ preserveView: true })
  if (spaceId === Number(activeId.value) && querying.value) await loadSearch()
}
// List columns that leave first when space is short (see style.css).
</script>
<template>
  <div class="lf-view">
    <LfPageHeader :title="pageTitle"
      :eyebrow="t('librefinance', 'RECORDS')"
      :description="active === 'contacts'
        ? (personal
          ? t('librefinance', 'Record the people and businesses you receive money from or pay in your personal finances.')
          : t('librefinance', 'Organize your customers, suppliers and their contact details.'))
        : (personal
          ? t('librefinance', 'Optional items for detailing household purchases and services.')
          : t('librefinance', 'Manage the products and services used in sales and purchases.'))">
      <template #actions>
        <FieldStudioShortcut :entity-kind="active==='contacts'?'contact':'item'" />
        <NcButton v-if="manager" variant="primary" @click="newRecord">
          <template #icon><NcIconSvgWrapper :path="mdiPlus" :size="20" /></template>
          {{ active === 'contacts' ? t('librefinance', 'New contact') : t('librefinance', 'New product or service') }}
        </NcButton>
      </template>
    </LfPageHeader>
    <section class="lf-surface">
      <div class="lf-section-heading">
        <h2>{{ active === 'contacts'
          ? (personal ? t('librefinance', 'Personal contacts') : t('librefinance', 'People and organizations'))
          : t('librefinance', 'Item catalog') }}</h2>
        <LfSearchField v-if="active==='items'" :model-value="search" :searching="searchLoading"
          :label="t('librefinance', 'Search products and services')"
          :placeholder="t('librefinance', 'Search all records')" class="lf-search-field"
          @typing="interruptSearch" @search="applySearch" />
      </div>
      <LfFilterBar v-if="active==='contacts'" id="lf-contacts" :search="search"
        :search-label="t('librefinance', 'Search contacts')"
        :placeholder="t('librefinance', 'Search all records')"
        :filters="filterDescriptors" :searching="searchLoading"
        @typing="interruptSearch" @update:search="applySearch"
        @update="updateContactFilter" @negate="(id, value) => { kindNegated = value }"
        @clear="clearContactFilters" />
      <NcNoteCard v-if="searchProblem" type="error">{{searchProblem}}</NcNoteCard>
      <LfDataTable v-if="active==='contacts' && shownContacts.length" id="lf-contacts-table"
        :refreshing="searchLoading" :columns="contactColumns"
        :rows="shownContacts" :row-key="c => c.id" :layout="contactTable.layout.value"
        :sort-key="contactTable.sortKey.value" :sort-direction="contactTable.sortDirection.value"
        @update:layout="value => { contactTable.layout.value = value }" @sort="contactTable.sort">
        <template #cell-name="{ row: c }"><span class="lf-contact-identity"><LfRecordLogo kind="contacts" :record="c" :size="32" />
          <strong>{{ c.name }}</strong></span></template>
        <template #cell-kind="{ row: c }">{{ contactKinds.find(k=>k.value===c.kind)?.label || c.kind }}</template>
        <template #cell-email="{ row: c }">{{ c.email||'—' }}</template>
        <template #cell-tax_id="{ row: c }">{{ formatTaxId(c.tax_id)||'—' }}</template>
        <template #cell-city="{ row: c }">{{ c.profile?.billingAddress?.city||'—' }}</template>
        <template #cell-active="{ row: c }">{{ c.active ? t('librefinance', 'Active') : t('librefinance', 'Inactive') }}</template>
        <template #actions="{ row: c }"><NcButton variant="tertiary"
              :aria-label="manager ? t('librefinance', 'Edit {name}', { name: c.name }, { escape: false, sanitize: false }) : t('librefinance', 'View {name}', { name: c.name }, { escape: false, sanitize: false })"
              @click="editContact(c, $event)">
              <template v-if="manager" #icon><NcIconSvgWrapper :path="mdiPencilOutline" :size="20" /></template>
              <template v-if="!manager">{{ t('librefinance', 'Details') }}</template>
            </NcButton></template>
      </LfDataTable>
      <div v-else-if="active==='items' && shownItems.length" class="lf-table-scroll">
        <table class="lf-data-table" :aria-busy="searchLoading">
          <thead><tr>
            <th v-for="col in [
              {key:'sku',label:t('librefinance', 'Code')}, {key:'name',label:t('librefinance', 'Name')},
              {key:'kind',label:t('librefinance', 'Type')}, {key:'unit_price_minor',label:t('librefinance', 'Price')},
              {key:'active',label:t('librefinance', 'Status')}]" :key="col.key"
              :class="{'lf-numeric':col.key==='unit_price_minor'}"
              :aria-sort="localSort.ariaSort(col.key)">
              <LfSortableHeader :label="col.label" :column="col.key"
                :active-column="localSort.column.value" :direction="localSort.direction.value"
                scope="loaded" @sort="localSort.sort" />
            </th><th v-if="manager">{{ t('librefinance', 'Actions') }}</th>
          </tr></thead>
          <tbody :class="{ 'lf-refreshing': searchLoading }" :inert="searchLoading"><tr v-for="i in shownItems" :key="i.id">
            <td class="lf-code">{{ i.sku }}</td><td><strong>{{ i.name }}</strong></td>
            <td>{{ i.kind==='service'?t('librefinance', 'Service'):t('librefinance', 'Product') }}</td>
            <td class="lf-numeric">{{ money(i.unit_price_minor, i) }}</td>
            <td>{{ i.active?t('librefinance', 'Active'):t('librefinance', 'Inactive') }}</td>
            <td v-if="manager"><NcButton variant="tertiary" :aria-label="t('librefinance', 'Edit {name}', { name: i.name }, { escape: false, sanitize: false })"
              @click="editItem(i, $event)">
              <template #icon><NcIconSvgWrapper :path="mdiPencilOutline" :size="20" /></template>
            </NcButton></td>
          </tr></tbody>
        </table>
      </div>
      <NcEmptyContent v-else-if="!searchLoading"
        :name="active==='contacts' ? t('librefinance', 'No contact found') : t('librefinance', 'No product or service found')"
        :description="querying ? t('librefinance', 'Change your search or filters to see other results.') : t('librefinance', 'Records will appear here after they are created.')" />
      <div class="lf-table-footer">
        <NcButton v-if="querying && searchNext" variant="secondary"
          :disabled="searchLoading" @click="loadSearch(true)">{{ t('librefinance', 'More results') }}</NcButton>
        <NcButton v-else-if="!querying && active==='contacts'&&contactNextAfterId"
          variant="secondary" @click="loadMoreCatalog('contacts')">{{ t('librefinance', 'More contacts') }}</NcButton>
        <NcButton v-else-if="!querying && active==='items'&&itemNextAfterId"
          variant="secondary" @click="loadMoreCatalog('items')">{{ t('librefinance', 'More products and services') }}</NcButton>
      </div>
    </section>

    <NcDialog size="normal" content-classes="lf-finance-dialog-content" :open="Boolean(dialog)"
      :name="viewing ? t('librefinance', 'Contact details') : (dialog === 'items' ? (editId ? t('librefinance', 'Edit product or service') : t('librefinance', 'New product or service')) : (editId ? t('librefinance', 'Edit contact') : t('librefinance', 'New contact')))"
      :set-return-focus="returnDialogFocus"
      @update:open="!$event && closeDialog(true)">
      <form class="lf-dialog-form" @submit.prevent="save" @keydown.esc.stop="handleDialogEscape">
        <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
        <NcTextField v-model="form.name" :label="t('librefinance', 'Name')" required maxlength="160" :disabled="viewing" />
        <LfLogoField v-if="dialog==='contacts' && !viewing" id="lf-contact-logo-file" kind="contacts"
          :label="t('librefinance', 'Logo or photo (optional)')"
          :record="{ id: editId, logo_version: logoRemoved ? null : logoVersion, user_id: form.userId, name: form.name }" :staged="logoData"
          :removable="Boolean(logoData || (logoVersion && !logoRemoved))" :disabled="working || logoReading"
          :problem="logoProblem" @select="selectLogo" @remove="removeLogo" />
        <LfRecordLogo v-else-if="dialog==='contacts'" kind="contacts" :size="64"
          :record="{ id: editId, logo_version: logoVersion, user_id: form.userId, name: form.name }" :alt="t('librefinance', 'Current image')" />
        <LfSelect v-if="dialog==='contacts'" id="lf-contact-kind" v-model="form.kind"
          :options="contactKinds" :label="t('librefinance', 'Contact type')" :disabled="viewing" />
        <template v-if="dialog==='contacts'">
          <NcTextField v-model="form.email" :label="t('librefinance', 'Email (optional)')" type="email" maxlength="190" :disabled="viewing" />
          <NcTextField v-model="form.taxId" :label="t('librefinance', 'CPF/CNPJ or identification (optional)')" maxlength="40" :disabled="viewing" />
          <LfUserField :key="'user' + activeId + ':' + editId" id="lf-contact-user" v-model="form.userId" :suggestion="form.email"
            :label="t('librefinance', 'Nextcloud account (optional)')" :disabled="viewing"
            :help="t('librefinance', 'The photo of this account represents the contact, unless you upload an image above. This person can also see the contact’s own documents in the portal, and nothing else.')" />
          <div v-if="form.kind !== 'customer'">
            <LfContactSelect id="lf-contact-default-attributed" v-model="form.defaultAttributedContactId"
              :label="t('librefinance', 'Default customer of the bills of this supplier')"
              :none="t('librefinance', 'No attributed customer')" :disabled="viewing" />
            <p class="lf-muted">{{ t('librefinance', 'New bills of this supplier are attributed to this customer, whose costs they become. Each bill can still be changed.') }}</p>
          </div>
          <ContactProfileFields :key="activeId + ':' + editId" v-model="form.profile" :read-only="viewing" />
        </template>
        <template v-else>
          <NcTextField v-model="form.sku" :label="t('librefinance', 'Code/SKU')" maxlength="48" required />
          <LfSelect id="lf-item-kind" v-model="form.kind" :options="itemKinds" :label="t('librefinance', 'Type')" />
          <NcTextField v-model="form.price" :label="t('librefinance', 'Unit price')" :placeholder="w.amountInput(0, editingItem)"
            inputmode="decimal" required />
          <NcTextArea v-model="form.description" :label="t('librefinance', 'Additional description')" />
        </template>
        <CustomFieldsPanel v-if="!viewing" :key="activeId + ':' + dialog" v-model="form.customFields"
          :entity-kind="dialog === 'contacts' ? 'contact' : 'item'" />
        <NcCheckboxRadioSwitch v-if="editId" v-model="form.active" type="checkbox" :disabled="viewing">
          {{ t('librefinance', 'Active record') }}
        </NcCheckboxRadioSwitch>
        <div class="lf-form-actions">
          <NcButton v-if="dialog === 'contacts' && editId && !viewing" variant="secondary" class="lf-merge-open"
            :disabled="working" @click="openMerge">{{ t('librefinance', 'Merge duplicates…') }}</NcButton>
          <NcButton variant="tertiary" @click="closeDialog(true)">{{ viewing ? t('librefinance', 'Close') : t('librefinance', 'Cancel') }}</NcButton>
          <NcButton v-if="!viewing" variant="primary" type="submit" :disabled="working || logoReading">
            {{ t('librefinance', 'Save record') }}
          </NcButton>
        </div>
      </form>
      <PayeeDestinationsPanel v-if="dialog === 'contacts' && editId" :key="activeId + ':' + editId"
        :contact-id="Number(editId)" :contact-name="form.name" :contact-tax-id="form.taxId" />
    </NcDialog>
    <ContactMergeDialog v-if="merging" :open="Boolean(merging)" :space-id="Number(activeId)" :contact="merging"
      :kind-label="kind => contactKinds.find(k => k.value === kind)?.label || kind"
      @close="merging = null" @merged="merged" />
  </div>
</template>

<style scoped>
.lf-contact-identity { display: inline-flex; align-items: center; gap: 10px; }
.lf-merge-open { margin-inline-end: auto; }
</style>
