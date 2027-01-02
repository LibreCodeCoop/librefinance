<!-- SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later -->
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
import { mdiPlus, mdiPencilOutline } from '@mdi/js'
import LfSelect from '../components/LfSelect.vue'
import LfPageHeader from '../components/LfPageHeader.vue'
import LfSearchField from '../components/LfSearchField.vue'
import LfSortableHeader from '../components/LfSortableHeader.vue'
import { useLoadedSort } from '../composables/useLoadedSort.js'
import RecordImportDialog from '../components/RecordImportDialog.vue'
import CustomFieldsPanel from '../components/CustomFieldsPanel.vue'
import FieldStudioShortcut from '../components/FieldStudioShortcut.vue'
import { financeApi, financeError, financeRead } from '../services/api.js'
import { parseContextMoney } from '../money.js'

// Products and services catalog. Unit and the sale/purchase prices are
// independent of the legacy unit price: an empty field means "missing"
// (sent as null on edit), while 0 means an explicit free price.
const w = inject('lfWorkspace')
const { activeId, manager, items, itemNextAfterId, money, refreshCurrent, loadMoreCatalog } = w
const personal = computed(() => w.space.value?.kind === 'personal')
const editId = ref(null)
const editingItem = ref(null)
const dialog = ref(false)
const sheetDialog = ref(false)
// One mounted NcDialog per open: NcModal closes 300ms after hide, and a stale close from a
// previous open must not close the next draft. Not tied to the save generation.
const dialogInstance = ref(0)
const viewing = ref(false)
const working = ref(false)
const problem = ref('')
let dialogGeneration = 0
let dialogOpener = null
const blankForm = () => ({
  sku: '', name: '', kind: 'service', description: '', price: '', active: true, customFields: {},
  unitCode: '', unitLabel: '', salePrice: '', purchasePrice: '',
})
const form = ref(blankForm())
const baseline = ref(null)
const itemKinds = [{ value: 'service', label: t('librefinance', 'Service') }, { value: 'product', label: t('librefinance', 'Product') }]
const missing = '—'
const priceText = (minor, record) => (minor === null || minor === undefined ? '' : w.amountInput(minor, record))
const priceCell = (minor, record) => (minor === null || minor === undefined ? missing : money(minor, record))
const unitText = (row) => row.unit_label || row.unit_code || missing

const searchTerm = ref((new URLSearchParams(window.location.search).get('search') || '').trim())
const searchResults = ref([])
const searchNext = ref(null)
const searchLoading = ref(false)
const searchProblem = ref('')
let searchSequence = 0
const searchRequest = latestRequest()
const localSort = useLoadedSort('')
// Sort Unit by what the table displays (label, else code); missing sorts last.
const sortAccessors = { unit_label: row => row.unit_label || row.unit_code || null }
const shownItems = computed(() => localSort.order(searchTerm.value ? searchResults.value : items.value, sortAccessors))
// Most catalogues keep one price only: the other two columns appear when some item uses them.
const hasPrice = computed(() => ({ sale: shownItems.value.some(item => item.sale_price_minor != null),
  purchase: shownItems.value.some(item => item.purchase_price_minor != null) }))
async function loadSearch(append = false) {
  const term = searchTerm.value.trim().slice(0, 120)
  const token = ++searchSequence
  const signal = searchRequest.start()
  if (!term || !activeId.value) {
    searchResults.value = []
    searchNext.value = null
    searchProblem.value = ''
    searchLoading.value = false
    return
  }
  searchLoading.value = true
  searchProblem.value = ''
  try {
    const afterId = append ? searchNext.value : null
    const params = new URLSearchParams({ search: term })
    if (afterId) params.set('afterId', String(Number(afterId)))
    const url = '/items?' + params.toString().replace(/[!'().*]/g, c => '%' + c.charCodeAt(0).toString(16).toUpperCase())
    const result = await financeRead('librefinance', Number(activeId.value), url, signal)
    if (token !== searchSequence) return
    searchResults.value = append ? [...searchResults.value, ...result.items] : result.items
    searchNext.value = result.nextAfterId
  } catch (error) {
    if (token === searchSequence) {
      // Rows of the previous search are not an answer to this one.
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
  const term = value.trim().slice(0, 120)
  // The same text again after an abandoned search: read the list anew.
  if (term === searchTerm.value && searchLoading.value) loadSearch()
  searchTerm.value = term
  const url = new URL(window.location.href)
  if (term) url.searchParams.set('search', term)
  else url.searchParams.delete('search')
  window.history.replaceState(null, '', url.pathname + url.search)
}
function clearSearchResults() {
  ++searchSequence
  searchRequest.stop()
  searchResults.value = []
  searchNext.value = null
  searchProblem.value = ''
  searchLoading.value = false
}
watch(activeId, () => {
  clearSearchResults()
  searchTerm.value = ''
  const url = new URL(window.location.href)
  if (url.searchParams.has('search')) {
    url.searchParams.delete('search')
    window.history.replaceState(null, '', url.pathname + url.search)
  }
}, { flush: 'sync' })
// The rows on screen stay, dimmed and not clickable, until the new search answers.
watch(searchTerm, (term, previous) => {
  const shown = previous ? searchResults.value : items.value
  clearSearchResults()
  if (term) searchResults.value = shown
  loadSearch()
}, { flush: 'sync' })
onMounted(() => { if (searchTerm.value) loadSearch() })
onBeforeUnmount(() => { ++searchSequence; ++dialogGeneration; dialogOpener = null; searchRequest.stop() })

function rememberDialogOpener(event) {
  dialogOpener = event?.currentTarget instanceof HTMLElement
    ? event.currentTarget
    : (document.activeElement instanceof HTMLElement ? document.activeElement : null)
}
const returnDialogFocus = () => (dialogOpener?.isConnected ? dialogOpener : false)
function newRecord(event) {
  rememberDialogOpener(event)
  dialogGeneration++
  dialogInstance.value++
  // Fresh working state per dialog generation: a cancelled pending save must not disable the new draft.
  working.value = false
  viewing.value = false
  editId.value = null
  editingItem.value = null
  baseline.value = null
  form.value = blankForm()
  problem.value = ''
  dialog.value = true
}
function openItem(row, event) {
  rememberDialogOpener(event)
  dialogGeneration++
  dialogInstance.value++
  working.value = false
  viewing.value = !manager.value
  editId.value = row.id
  editingItem.value = row
  form.value = {
    sku: row.sku, name: row.name, kind: row.kind, description: row.description || '',
    price: w.amountInput(row.unit_price_minor, row), active: row.active,
    customFields: { ...row.custom_fields },
    unitCode: row.unit_code || '', unitLabel: row.unit_label || '',
    salePrice: priceText(row.sale_price_minor, row), purchasePrice: priceText(row.purchase_price_minor, row),
  }
  // Original stored values (exact minor units, null = missing) for change detection.
  baseline.value = { unitCode: row.unit_code ?? null, unitLabel: row.unit_label ?? null,
    salePriceMinor: row.sale_price_minor ?? null, purchasePriceMinor: row.purchase_price_minor ?? null }
  problem.value = ''
  dialog.value = true
}
function closeDialog(restoreFocus = false) {
  const opener = dialogOpener
  const generation = ++dialogGeneration
  dialogOpener = null
  dialog.value = false
  working.value = false
  problem.value = ''
  if (restoreFocus && opener) {
    nextTick(() => {
      if (generation === dialogGeneration && !dialog.value && opener.isConnected) opener.focus()
    })
  }
}
function handleDialogEscape(event) {
  if (event.isComposing || event.defaultPrevented
    || event.target?.closest('[role="combobox"][aria-expanded="true"]')) return
  event.preventDefault()
  closeDialog(true)
}
watch(activeId, () => closeDialog(), { flush: 'sync' })
watch(manager, allowed => { if (!allowed && dialog.value && !viewing.value) closeDialog() }, { flush: 'sync' })

const phpTrim = (s) => s.replace(/^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g, '')
// Empty text => null (missing); "0" => 0 (free). Never copied from another field.
const parsePrice = (text) => (text.trim() === ''
  ? null
  : parseContextMoney(text, w.space.value, [editingItem.value], { allowZero: true }))
// On edit only changed pricing fields are sent, so a concurrent edit of a
// different field is not overwritten with a stale value (omitted keeps stored).
function pricingPayload() {
  const f = form.value
  const all = {
    // ASCII-only uppercase, matching the server's strtoupper(trim()) normalization.
    // phpTrim strips only the characters PHP trim() does, so NBSP is preserved like on the server.
    unitCode: () => phpTrim(f.unitCode).replace(/[a-z]/g, c => c.toUpperCase()) || null,
    unitLabel: () => phpTrim(f.unitLabel) || null,
    salePriceMinor: () => parsePrice(f.salePrice), purchasePriceMinor: () => parsePrice(f.purchasePrice),
  }
  const out = {}
  if (!editId.value) {
    for (const [key, read] of Object.entries(all)) {
      const value = read()
      if (value !== null) out[key] = value
    }
    return out
  }
  const b = baseline.value
  // Compare parsed numbers to stored minor units, so equivalent text ("15,0" vs
  // "15,00") is unchanged while null (missing) and 0 (free) stay distinct.
  for (const [key, read, stored] of [
    ['unitCode', all.unitCode, b.unitCode], ['unitLabel', all.unitLabel, b.unitLabel],
    ['salePriceMinor', all.salePriceMinor, b.salePriceMinor],
    ['purchasePriceMinor', all.purchasePriceMinor, b.purchasePriceMinor],
  ]) {
    const value = read()
    if (value !== stored) out[key] = value
  }
  return out
}
async function save() {
  if (viewing.value || !manager.value || working.value || !form.value.name.trim()) return
  // The API limit counts Unicode code points, not UTF-16 units (no native maxlength).
  if ([...phpTrim(form.value.unitLabel)].length > 40) {
    problem.value = t('librefinance', 'The unit must have at most 40 characters.')
    return
  }
  const token = ++dialogGeneration
  const spaceId = Number(activeId.value)
  working.value = true
  problem.value = ''
  try {
    const data = {
      sku: form.value.sku.trim(), name: form.value.name.trim(), kind: form.value.kind,
      description: form.value.description.trim() || null,
      unitPriceMinor: parseContextMoney(form.value.price, w.space.value, [editingItem.value], { allowZero: true }),
      active: form.value.active, customFields: form.value.customFields,
      ...pricingPayload(),
    }
    await financeApi('librefinance', spaceId, '/items' + (editId.value ? '/' + editId.value : ''),
      editId.value ? 'PUT' : 'POST', data)
    // The save succeeded on the server: refresh the catalog even if the dialog was
    // cancelled meanwhile, as long as the same workspace is still active.
    if (spaceId !== Number(activeId.value)) return
    await refreshCurrent({ preserveView: true })
    if (spaceId !== Number(activeId.value)) return
    if (searchTerm.value) await loadSearch()
    if (token === dialogGeneration) closeDialog(true)
  } catch (e) {
    if (token !== dialogGeneration) return
    problem.value = financeError(e)
  } finally { if (token === dialogGeneration) working.value = false }
}
async function reloadList() {
  const spaceId = Number(activeId.value)
  await refreshCurrent({ preserveView: true })
  if (spaceId === Number(activeId.value) && searchTerm.value) await loadSearch()
}
// List columns that leave first when space is short (see style.css).
const columnClass = { unit_label: 'lf-col-secondary', kind: 'lf-col-extra', sku: 'lf-col-detail', active: 'lf-col-detail' }
</script>
<template>
  <div class="lf-view">
    <LfPageHeader :title="t('librefinance', 'Products and services')"
      :eyebrow="t('librefinance', 'RECORDS')"
      :description="personal
        ? t('librefinance', 'Optional items for detailing household purchases and services.')
        : t('librefinance', 'Manage the products and services used in sales and purchases.')">
      <template #actions>
        <FieldStudioShortcut entity-kind="item" />
        <NcButton variant="secondary" data-testid="record-sheet-open" @click="sheetDialog = true">{{ t('librefinance', 'Spreadsheet') }}</NcButton>
        <NcButton v-if="manager" variant="primary" @click="newRecord">
          <template #icon><NcIconSvgWrapper :path="mdiPlus" :size="20" /></template>
          {{ t('librefinance', 'New product or service') }}
        </NcButton>
      </template>
    </LfPageHeader>
    <section class="lf-surface">
      <div class="lf-section-heading">
        <h2>{{ t('librefinance', 'Item catalog') }}</h2>
        <LfSearchField :model-value="searchTerm" :searching="searchLoading" :label="t('librefinance', 'Search products and services')"
          :placeholder="t('librefinance', 'Search all records')" class="lf-search-field"
          @typing="interruptSearch" @search="applySearch" />
      </div>
      <NcNoteCard v-if="searchProblem" type="error">{{ searchProblem }}</NcNoteCard>
      <div v-if="shownItems.length" class="lf-table-scroll">
        <table class="lf-data-table" :aria-busy="searchLoading" data-testid="item-table">
          <thead><tr>
            <th v-for="col in [
              {key:'sku',label:t('librefinance', 'Code')}, {key:'name',label:t('librefinance', 'Name')},
              {key:'kind',label:t('librefinance', 'Type')}, {key:'unit_label',label:t('librefinance', 'Unit')},
              {key:'unit_price_minor',label:t('librefinance', 'Unit price')},
              {key:'active',label:t('librefinance', 'Status')}]" :key="col.key"
              :class="[{'lf-numeric':col.key==='unit_price_minor'}, columnClass[col.key]]"
              :aria-sort="localSort.ariaSort(col.key)">
              <LfSortableHeader :label="col.label" :column="col.key"
                :active-column="localSort.column.value" :direction="localSort.direction.value"
                scope="loaded" @sort="localSort.sort" />
            </th>
            <th v-if="hasPrice.sale" class="lf-numeric lf-col-secondary">{{ t('librefinance', 'Sale price') }}</th>
            <th v-if="hasPrice.purchase" class="lf-numeric lf-col-secondary">{{ t('librefinance', 'Purchase price') }}</th>
            <th>{{ t('librefinance', 'Actions') }}</th>
          </tr></thead>
          <tbody :class="{ 'lf-refreshing': searchLoading }" :inert="searchLoading"><tr v-for="i in shownItems" :key="i.id" :data-item-sku="i.sku">
            <td class="lf-code" :class="columnClass.sku">{{ i.sku }}</td><td><strong>{{ i.name }}</strong></td>
            <td :class="columnClass.kind">{{ i.kind==='service'?t('librefinance', 'Service'):t('librefinance', 'Product') }}</td>
            <td :class="columnClass.unit_label">{{ unitText(i) }}</td>
            <td class="lf-numeric">{{ money(i.unit_price_minor, i) }}</td>
            <td :class="columnClass.active">{{ i.active?t('librefinance', 'Active'):t('librefinance', 'Inactive') }}</td>
            <td v-if="hasPrice.sale" data-col="sale" class="lf-col-secondary lf-nowrap" style="text-align: end">{{ priceCell(i.sale_price_minor, i) }}</td>
            <td v-if="hasPrice.purchase" data-col="purchase" class="lf-col-secondary lf-nowrap" style="text-align: end">{{ priceCell(i.purchase_price_minor, i) }}</td>
            <td><NcButton variant="tertiary"
              :aria-label="manager ? t('librefinance', 'Edit {name}', { name: i.name }, { escape: false, sanitize: false }) : t('librefinance', 'View {name}', { name: i.name }, { escape: false, sanitize: false })"
              @click="openItem(i, $event)">
              <template v-if="manager" #icon><NcIconSvgWrapper :path="mdiPencilOutline" :size="20" /></template>
              <template v-if="!manager">{{ t('librefinance', 'Details') }}</template>
            </NcButton></td>
          </tr></tbody>
        </table>
      </div>
      <NcEmptyContent v-else-if="!searchLoading"
        :name="t('librefinance', 'No product or service found')"
        :description="searchTerm ? t('librefinance', 'Change your search to see other results.') : t('librefinance', 'Records will appear here after they are created.')" />
      <div class="lf-table-footer">
        <NcButton v-if="searchTerm && searchNext" variant="secondary"
          :disabled="searchLoading" @click="loadSearch(true)">{{ t('librefinance', 'More results') }}</NcButton>
        <NcButton v-else-if="!searchTerm && itemNextAfterId"
          variant="secondary" @click="loadMoreCatalog('items')">{{ t('librefinance', 'More products and services') }}</NcButton>
      </div>
    </section>

    <NcDialog :key="dialogInstance" size="normal" content-classes="lf-finance-dialog-content" :open="dialog"
      :name="viewing ? t('librefinance', 'Details') : (editId ? t('librefinance', 'Edit product or service') : t('librefinance', 'New product or service'))"
      :set-return-focus="returnDialogFocus"
      @update:open="!$event && closeDialog(true)">
      <form class="lf-dialog-form" @submit.prevent="save" @keydown.esc.stop="handleDialogEscape">
        <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
        <NcTextField v-model="form.name" :label="t('librefinance', 'Name')" required maxlength="160" :disabled="viewing || working" />
        <NcTextField v-model="form.sku" :label="t('librefinance', 'Code/SKU')" maxlength="48" required :disabled="viewing || working" />
        <LfSelect id="lf-item-kind" v-model="form.kind" :options="itemKinds" :label="t('librefinance', 'Type')" :disabled="viewing || working" />
        <NcTextField v-model="form.unitCode" :label="t('librefinance', 'Unit code')" maxlength="16" :disabled="viewing || working" />
        <NcTextField v-model="form.unitLabel" :label="t('librefinance', 'Unit')" :disabled="viewing || working" />
        <NcTextField v-model="form.price" :label="t('librefinance', 'Unit price')" :placeholder="w.amountInput(0, editingItem)"
          inputmode="decimal" required :disabled="viewing || working" />
        <NcTextField v-model="form.salePrice" :label="t('librefinance', 'Sale price')" :placeholder="w.amountInput(0, editingItem)"
          inputmode="decimal" :disabled="viewing || working" />
        <NcTextField v-model="form.purchasePrice" :label="t('librefinance', 'Purchase price')" :placeholder="w.amountInput(0, editingItem)"
          inputmode="decimal" :disabled="viewing || working" />
        <NcTextArea v-model="form.description" :label="t('librefinance', 'Additional description')" :disabled="viewing || working" />
        <CustomFieldsPanel v-if="!viewing" :key="activeId + ':items'" v-model="form.customFields" entity-kind="item" />
        <NcCheckboxRadioSwitch v-if="editId" v-model="form.active" type="checkbox" :disabled="viewing || working">
          {{ t('librefinance', 'Active record') }}
        </NcCheckboxRadioSwitch>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="closeDialog(true)">{{ viewing ? t('librefinance', 'Close') : t('librefinance', 'Cancel') }}</NcButton>
          <NcButton v-if="!viewing" variant="primary" type="submit" :disabled="working">
            {{ t('librefinance', 'Save record') }}
          </NcButton>
        </div>
      </form>
    </NcDialog>
    <RecordImportDialog kind="items" :open="sheetDialog" :can-import="Boolean(manager)" @close="sheetDialog = false" @changed="reloadList" />
  </div>
</template>
