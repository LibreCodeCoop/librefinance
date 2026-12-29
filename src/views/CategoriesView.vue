<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script>
import { shallowRef } from 'vue'
// Saving reloads the workspace and mounts this view again: what the person opened stays open.
const expanded = shallowRef(new Set())
</script>
<script setup>
import { computed, inject, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcPopover from '@nextcloud/vue/components/NcPopover'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import { mdiChevronDown, mdiChevronRight, mdiDeleteOutline, mdiFilterVariant, mdiPencilOutline, mdiPlus,
  mdiUnfoldLessHorizontal, mdiUnfoldMoreHorizontal } from '@mdi/js'
import LfSelect from '../components/LfSelect.vue'
import LfCategory from '../components/LfCategory.vue'
import { categoryAccountOptions, categoryIndex, categoryOptions, categoryOwnName, newCategoryCode } from '../categories.js'
import { childrenByParent, treeRows } from '../tree.js'
import LfPageHeader from '../components/LfPageHeader.vue'
import LfSortableHeader from '../components/LfSortableHeader.vue'
import { useLoadedSort } from '../composables/useLoadedSort.js'
import { useUrlFilters } from '../composables/useUrlFilters.js'
import { oneOf } from '../urlFilters.js'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcColorPicker from '@nextcloud/vue/components/NcColorPicker'
import { financeApi, financeError } from '../services/api.js'
const w = inject('lfWorkspace')
const { manager, busy, categoryRecords, categoryNextAfterId, accounts,
  categoryCode, categoryName, categoryColor, categoryKind, categoryParentId, categoryAccountId,
  createCategory, loadMoreCategories, activeId, refreshCurrent } = w
const dialog = ref(false)
const editDialog = ref(false)
const editWorking = ref(false)
const editProblem = ref('')
const editForm = ref({ id: 0, name: '', kind: 'income', parentId: 0, accountId: 0,
  color: '#64748B', active: true })
const confirmDelete = ref(false)
const kindOptions = [
  {value:'income',label:t('librefinance', 'Revenue')},
  {value:'expense',label:t('librefinance', 'Expense')},
]
const accountClassLabel = value => ({ asset: t('librefinance', 'Asset'), liability: t('librefinance', 'Liability'),
  equity: t('librefinance', 'Equity') })[value] || value
// A category cannot move below itself or below one of its own descendants (that would be a cycle).
const editDescendants = computed(() => {
  const out = new Set([editForm.value.id])
  let grew = true
  while (grew) {
    grew = false
    for (const c of categoryRecords.value) {
      if (c.parent_id !== null && out.has(c.parent_id) && !out.has(c.id)) { out.add(c.id); grew = true }
    }
  }
  return out
})
const editParents = computed(() => [{value:0,label:t('librefinance', 'No parent category')},
  ...categoryOptions(categoryRecords.value, c => c.kind===editForm.value.kind
    && (c.active || c.id===editForm.value.parentId) && !editDescendants.value.has(c.id))])
const editAccounts = computed(() => [{value:0,label:t('librefinance', 'Inherit from parent category')},
  ...categoryAccountOptions(accounts.value, editForm.value.kind, accountClassLabel, editForm.value.accountId)])
const filter = ref('all')
const localSort = useLoadedSort('name')
const categoryFilters = [
  {value:'all',label:t('librefinance', 'All categories')},
  {value:'income',label:t('librefinance', 'Income')},
  {value:'expense',label:t('librefinance', 'Expenses')},
]
// The kind filter stays in the URL (reload and shared links keep it).
useUrlFilters({ kind: { default: 'all', parse: oneOf(categoryFilters.map(option => option.value)) } },
  { kind: filter })
const byId = computed(() => categoryIndex(categoryRecords.value))
const categories = computed(() => localSort.order(
  filter.value === 'all' ? categoryRecords.value
    : categoryRecords.value.filter(c => c.kind === filter.value),
  {name: row => categoryOwnName(row, byId.value),
    account: row => accounts.value.find(a => a.id===row.effective_account_id)?.name || ''}))
// One list that opens in place: it starts with the topmost categories.
const children = computed(() => childrenByParent(categories.value))
const branches = computed(() => categories.value.filter(c => children.value.has(c.id)).map(c => c.id))
const allExpanded = computed(() => branches.value.every(id => expanded.value.has(id)))
const rows = computed(() => treeRows(categories.value, c => expanded.value.has(c.id)))
// The order applies among the categories of one parent, not to the whole table.
const headerAriaSort = column => {
  const state = localSort.ariaSort(column)
  return state !== 'none' && branches.value.length ? 'other' : state
}
function toggleBranch(category) {
  if (!children.value.has(category.id)) return
  const next = new Set(expanded.value)
  if (!next.delete(category.id)) next.add(category.id)
  expanded.value = next
}
function toggleAll() { expanded.value = new Set(allExpanded.value ? [] : branches.value) }
/** Opens the parents of a category, so what was just saved is in sight. */
function reveal(category) {
  const records = categoryIndex(categoryRecords.value)
  const above = new Set()
  for (let parent = category?.parent_id; parent && !above.has(parent); parent = records.get(parent)?.parent_id) above.add(parent)
  expanded.value = new Set([...expanded.value, ...above])
}
const parents = computed(() => [{value:0,label:t('librefinance', 'No parent category')},
  ...categoryOptions(categoryRecords.value, c => c.kind===categoryKind.value && c.active)])
const accountsForKind = computed(() => [{value:0,label:t('librefinance', 'Inherit from parent category')},
  ...categoryAccountOptions(accounts.value, categoryKind.value, accountClassLabel)])
// Also validated on mount: an account retained by the workspace from an earlier visit may have
// become a group or been disabled meanwhile. 0 (inherit from parent category) stays valid.
watch(accountsForKind, options => {
  if (!options.some(option => String(option.value) === String(categoryAccountId.value))) categoryAccountId.value = null
}, { immediate: true })
// Closed set of category rule codes with actionable messages; anything else stays generic.
function categoryError(e) {
  const code = e?.response?.data?.error
  const messages = {
    category_in_use: t('librefinance', 'This category is in use. Deactivate it instead, or choose a category that nothing uses.'),
    category_cycle: t('librefinance', 'A category cannot be placed below itself or one of its subcategories.'),
    category_parent_incompatible: t('librefinance', 'The parent category must be active and have the same nature.'),
    category_depth_exceeded: t('librefinance', 'The category hierarchy is too deep.'),
  }
  return messages[code] || financeError(e)
}
function edit(category) {
  editProblem.value = ''
  confirmDelete.value = false
  editForm.value = { id: category.id, name: category.name, kind: category.kind,
    parentId: category.parent_id ?? 0, accountId: category.account_id ?? 0,
    color: category.color || '#64748B', active: category.active }
  editDialog.value = true
}
async function saveEdit() {
  if (editWorking.value) return
  editWorking.value = true
  editProblem.value = ''
  try {
    await financeApi('librefinance', Number(activeId.value), '/categories/' + editForm.value.id,
      'PUT', { name: editForm.value.name, color: editForm.value.color,
        active: editForm.value.active, kind: editForm.value.kind,
        // 0 = root category / inherited account
        parentId: Number(editForm.value.parentId) || 0, accountId: Number(editForm.value.accountId) || 0 })
    await refreshCurrent()
    reveal(categoryRecords.value.find(c => c.id === editForm.value.id))
    editDialog.value = false
  } catch (e) { editProblem.value = categoryError(e) }
  finally { editWorking.value = false }
}
async function deleteCategory() {
  if (editWorking.value) return
  if (!confirmDelete.value) { confirmDelete.value = true; return }
  editWorking.value = true
  editProblem.value = ''
  try {
    await financeApi('librefinance', Number(activeId.value), '/categories/' + editForm.value.id, 'DELETE')
    await refreshCurrent()
    editDialog.value = false
  } catch (e) {
    editProblem.value = categoryError(e)
    confirmDelete.value = false
  } finally { editWorking.value = false }
}
// Changing the kind invalidates a parent or account of the other kind.
watch(() => editForm.value.kind, () => {
  if (!editParents.value.some(o => o.value === Number(editForm.value.parentId))) editForm.value.parentId = 0
  if (!editAccounts.value.some(o => o.value === Number(editForm.value.accountId))) editForm.value.accountId = 0
})
async function save() {
  if (!categoryName.value.trim() || categoryAccountId.value === null || categoryAccountId.value === '') return
  // The selected account must still be one of the current options at submit time.
  if (!accountsForKind.value.some(option => String(option.value) === String(categoryAccountId.value))) return
  // The code is an internal identifier: the person only names the category.
  categoryCode.value = newCategoryCode(categoryName.value)
  const known = new Set(categoryRecords.value.map(c => c.id))
  await createCategory()
  if (w.error.value) return
  dialog.value=false
  categoryRecords.value.filter(c => !known.has(c.id)).forEach(reveal)
}

// ---- Organizational dimensions: stable IDs/codes are identity, labels are display only ----
const dimDefinitions = ref([])
const dimPinnedDefinition = ref(null)
const dimSelected = ref('')
const dimValues = ref([])
const dimNextAfterId = ref(null)
const dimIncludeArchived = ref(false)
const dimProblem = ref('')
const dimRefreshProblem = ref('')
const dimWorking = ref(false)
const dimDialog = ref('')
const dimDefinitionForm = ref({ code: '', label: '' })
const dimValueForm = ref({ code: '', label: '', parentId: '', effectiveFrom: '', effectiveTo: '' })
const dimRelabelForm = ref({ id: '', label: '', revision: 1 })
const dimServerLabel = ref('')
const dimLookupProblem = ref('')
const dimLookupBusy = ref(false)
// A selected record can be outside the loaded keyset pages. Keep its freshly
// read metadata separate so the ordinary cursor never skips or repeats rows.
const dimAvailableDefinitions = computed(() => {
  const pinned = dimPinnedDefinition.value
  return pinned && !dimDefinitions.value.some(d => d.id === pinned.id)
    ? [...dimDefinitions.value, pinned] : dimDefinitions.value
})
const dimDefinitionOptions = computed(() => dimAvailableDefinitions.value
  .map(d => ({ value: d.id, label: d.label + ' (' + d.code + ')'
    + (d.status === 'archived' ? ' · ' + t('librefinance', 'Archived') : '') })))
const dimSelectedDefinition = computed(() => dimAvailableDefinitions.value.find(d => d.id === dimSelected.value) || null)
const dimDefinitionArchived = computed(() => dimSelectedDefinition.value?.status === 'archived')
const dimParentOptions = computed(() => [{ value: '', label: t('librefinance', 'No parent category') },
  ...dimValues.value.filter(v => v.selectable)
    .map(v => ({ value: v.id, label: v.code + ' · ' + v.label }))])
// Server codes are identifiers, never user text: map known dimension codes to translated
// messages and show a generic translated message for anything unmapped.
// Reads the server error code from the response first; financeError is only the fallback.
function dimError(e) {
  const code = e?.response?.data?.error
  if (typeof code === 'string' && code.startsWith('dimension_')) return dimErrorMessage(code)
  return dimErrorMessage(financeError(e))
}
function dimErrorMessage(code) {
  const text = String(code || '')
  if (!text.startsWith('dimension_')) return text
  switch (text) {
    case 'dimension_code_conflict':
    case 'dimension_duplicate_code':
      return t('librefinance', 'This code is already in use. Choose a different code.')
    case 'dimension_stale_revision':
      return t('librefinance', 'This record was changed by someone else. Review the current data and save again.')
    case 'dimension_definition_archived':
      return t('librefinance', 'This classification is archived. Restore it before changing its records.')
    case 'dimension_definition_not_found':
    case 'dimension_value_not_found':
      return t('librefinance', 'This classification record was not found.')
    case 'dimension_foreign_parent':
    case 'dimension_invalid_parent_id':
      return t('librefinance', 'The selected parent record is not valid for this classification.')
    case 'dimension_parent_archived':
      return t('librefinance', 'The selected parent record is archived.')
    case 'dimension_invalid_code':
      return t('librefinance', 'The code is not valid. Start with a letter or digit and use only letters, digits, dots, underscores or hyphens, up to 64 characters.')
    case 'dimension_invalid_label':
      return t('librefinance', 'The name is not valid.')
    case 'dimension_invalid_effective_date':
      return t('librefinance', 'The effective date is not valid.')
    default:
      return t('librefinance', 'The classification could not be saved. Review the data and try again.')
  }
}
function dimParentLabel(value) {
  if (!value.parentId) return t('librefinance', 'Root')
  const parent = dimValues.value.find(v => v.id === value.parentId)
  return parent ? parent.label : '#' + value.parentId
}
let dimDefinitionRequest = 0
const dimDefinitionsNextAfterId = ref(null)
// True while any definition read is pending; pagination is disabled meanwhile so a
// continuation cannot supersede a post-write refresh or reuse stale revisions.
const dimDefinitionsLoading = ref(false)
const dimDefinitionReady = computed(() => !!dimSelectedDefinition.value
  && !dimDefinitionsLoading.value && !dimRefreshProblem.value)
async function loadDimensionDefinitions(more = false, wanted = dimSelected.value) {
  if (more && dimDefinitionsLoading.value) return
  const request = ++dimDefinitionRequest
  dimDefinitionsLoading.value = true
  const workspaceId = Number(activeId.value)
  const fetchPage = after => financeApi('librefinance', workspaceId,
    '/dimensions' + (after ? '?afterId=' + encodeURIComponent(String(after)) : ''))
  try {
    // One keyset page per request. The continuation cursor always comes from
    // this page, never from the optional selected-record lookup.
    const page = await fetchPage(more ? dimDefinitionsNextAfterId.value : null)
    if (request !== dimDefinitionRequest) return
    const all = [...(more ? dimDefinitions.value : []), ...(page.definitions || [])]
    const after = page.nextAfterId || null
    let pinned = null
    if (wanted && after && !all.some(d => d.id === wanted)) {
      // IDs are decimal strings. Query immediately before the wanted ID;
      // avoid lossy Number conversion and do not scan intervening pages.
      const exact = await fetchPage((BigInt(wanted) - 1n).toString())
      if (request !== dimDefinitionRequest) return
      pinned = (exact.definitions || []).find(d => d.id === wanted) || null
    }
    dimDefinitions.value = all
    dimPinnedDefinition.value = pinned
    dimDefinitionsNextAfterId.value = after
    dimSelected.value = all.some(d => d.id === wanted) || pinned ? wanted : all[0]?.id || ''
  } catch (e) {
    if (request === dimDefinitionRequest) dimRefreshProblem.value = dimError(e)
  } finally {
    if (request === dimDefinitionRequest) dimDefinitionsLoading.value = false
  }
}
let dimValueRequest = 0
async function loadDimensionValues(more = false) {
  const request = ++dimValueRequest
  if (!dimSelected.value) { dimValues.value = []; dimNextAfterId.value = null; return }
  if (!more) { dimValues.value = []; dimNextAfterId.value = null }
  try {
    const query = '?includeArchived=' + (dimIncludeArchived.value ? 1 : 0)
      + (more && dimNextAfterId.value ? '&afterId=' + encodeURIComponent(String(dimNextAfterId.value)) : '')
    const data = await financeApi('librefinance', Number(activeId.value),
      '/dimensions/' + encodeURIComponent(dimSelected.value) + '/values' + query)
    if (request !== dimValueRequest) return
    dimValues.value = more ? [...dimValues.value, ...(data.values || [])] : (data.values || [])
    dimNextAfterId.value = data.nextAfterId || null
  } catch (e) { if (request === dimValueRequest) dimRefreshProblem.value = dimError(e) }
}
// Reloads definitions and values only; never repeats a committed write. A refresh
// failure stays visible (it is not cleared by later loads) until a reload succeeds.
let dimPendingSelection = ''
async function dimReload() {
  // The reload owns the list: a pending value page must not set an error afterwards.
  dimValueRequest++
  dimRefreshProblem.value = ''
  const generation = dimWorkspaceGeneration
  const selectedBefore = dimSelected.value
  // A created definition stays the wanted selection until a read succeeds in selecting it.
  await loadDimensionDefinitions(false, dimPendingSelection || dimSelected.value)
  if (dimPendingSelection && dimSelected.value === dimPendingSelection) dimPendingSelection = ''
  // A workspace switch during the definition request makes this reload obsolete.
  if (generation !== dimWorkspaceGeneration) return
  // A changed selection is loaded by the dimSelected watcher; avoid a duplicate first-page request.
  if (dimSelected.value !== selectedBefore) return
  await loadDimensionValues()
}
let dimWorkspaceGeneration = 0
watch(() => activeId.value, async () => {
  dimWorkspaceGeneration++
  // Invalidate in-flight reads so a previous workspace's response cannot restore stale state.
  dimDefinitionRequest++; dimValueRequest++
  dimDefinitions.value = []; dimPinnedDefinition.value = null; dimSelected.value = ''; dimValues.value = []
  dimDefinitionsNextAfterId.value = null; dimNextAfterId.value = null
  dimDialog.value = ''
  dimProblem.value = ''; dimRefreshProblem.value = ''
  dimPendingSelection = ''
  dimDefinitionsLoading.value = false
  if (!Number(activeId.value)) return
  await dimReload()
}, { immediate: true })
watch([dimSelected, dimIncludeArchived], () => loadDimensionValues())
// Incremented whenever a dimension dialog is opened, so a finishing mutation
// only closes the dialog that started it.
let dimDialogGeneration = 0
async function dimRun(work) {
  if (dimWorking.value) return
  dimWorking.value = true
  dimProblem.value = ''
  const generation = dimDialogGeneration
  // A workspace switch makes this mutation's outcome obsolete: it must not touch the new workspace's state.
  const workspace = dimWorkspaceGeneration
  try {
    await work()
    if (generation === dimDialogGeneration && workspace === dimWorkspaceGeneration) dimDialog.value = ''
  } catch (e) {
    if (workspace !== dimWorkspaceGeneration) return
    dimProblem.value = dimError(e)
    if (e?.response?.data?.error === 'dimension_stale_revision') {
      // Another manager changed the record: reload so the next open uses the current revision.
      // The failed write is never repeated automatically; the user must review and save again.
      try { await dimReload() } catch (reloadError) { dimRefreshProblem.value = dimError(reloadError) }
      if (workspace !== dimWorkspaceGeneration) return
      if (dimDialog.value === 'relabel') await dimLookupCurrent(workspace)
    }
  }
  finally { dimWorking.value = false }
}
// Read-only lookup of the current record for the relabel dialog; saving stays disabled
// (dimLookupProblem) until it succeeds, and it can be retried without repeating the PUT.
async function dimLookupCurrent(workspace) {
  const generation = dimDialogGeneration
  const valueId = String(dimRelabelForm.value.id)
  const definitionId = dimSelected.value
  const isCurrent = () => workspace === dimWorkspaceGeneration
    && generation === dimDialogGeneration && dimDialog.value === 'relabel'
    && String(dimRelabelForm.value.id) === valueId && dimSelected.value === definitionId
  if (!isCurrent() || dimLookupBusy.value) return
  dimLookupProblem.value = ''
  dimLookupBusy.value = true
  try {
    // One bounded single-value lookup (read-only); archived values still resolve.
    const current = await financeApi('librefinance', Number(activeId.value),
      '/dimensions/' + encodeURIComponent(definitionId) + '/values/' + encodeURIComponent(valueId))
    if (!isCurrent()) return
    // Keep the manager's proposed label; show the current server label separately and
    // adopt the refreshed revision so the next explicit save is deliberate.
    dimServerLabel.value = current.label
    dimRelabelForm.value = { ...dimRelabelForm.value, revision: current.revision }
  } catch (lookupError) {
    if (!isCurrent()) return
    if (lookupError?.response?.data?.error === 'dimension_value_not_found') {
      dimDialog.value = ''
      dimRefreshProblem.value = t('librefinance', 'This value is no longer available. It may have been archived by another manager.')
    } else {
      dimLookupProblem.value = dimError(lookupError)
    }
  } finally {
    if (isCurrent()) dimLookupBusy.value = false
  }
}
function openDimensionDefinition() {
  if (dimWorking.value) return
  dimDefinitionForm.value = { code: '', label: '' }
  dimProblem.value = ''
  dimDialogGeneration++
  dimDialog.value = 'definition'
}
let dimValueTargetId = ''
function openDimensionValue() {
  if (dimWorking.value) return
  dimValueTargetId = dimSelected.value
  dimValueForm.value = { code: '', label: '', parentId: '', effectiveFrom: '', effectiveTo: '' }
  dimProblem.value = ''
  dimDialogGeneration++
  dimDialog.value = 'value'
}
function openDimensionRelabel(value) {
  if (dimWorking.value) return
  dimRelabelForm.value = { id: value.id, label: value.label, revision: value.revision }
  dimServerLabel.value = ''
  dimLookupProblem.value = ''; dimLookupBusy.value = false
  dimProblem.value = ''
  dimDialogGeneration++
  dimDialog.value = 'relabel'
}
const saveDimensionDefinition = () => dimRun(async () => {
  const workspaceAtStart = activeId.value
  const generation = dimWorkspaceGeneration
  const created = await financeApi('librefinance', Number(workspaceAtStart), '/dimensions', 'POST',
    { code: dimDefinitionForm.value.code.trim(), label: dimDefinitionForm.value.label.trim() })
  if (generation !== dimWorkspaceGeneration) return
  dimRefreshProblem.value = ''
  dimPendingSelection = String(created.id)
  await loadDimensionDefinitions(false, created.id)
  if (generation !== dimWorkspaceGeneration) return
  if (dimSelected.value === created.id) dimPendingSelection = ''
  // Select only when the reload resolved the new definition; the POST is never repeated.
  if (dimSelected.value !== created.id && !dimRefreshProblem.value) dimRefreshProblem.value = t('librefinance', 'The field was created but could not be selected. Reload the list.')
})
const saveDimensionValue = () => dimRun(async () => {
  const workspace = dimWorkspaceGeneration
  const form = dimValueForm.value
  const body = { code: form.code.trim(), label: form.label.trim() }
  if (form.parentId) body.parentId = String(form.parentId)
  if (form.effectiveFrom) body.effectiveFrom = form.effectiveFrom
  if (form.effectiveTo) body.effectiveTo = form.effectiveTo
  await financeApi('librefinance', Number(activeId.value),
    '/dimensions/' + encodeURIComponent(dimValueTargetId || dimSelected.value) + '/values', 'POST', body)
  if (workspace === dimWorkspaceGeneration) await dimReload()
})
function saveDimensionRelabel() {
  if (dimLookupBusy.value || dimLookupProblem.value || dimDialog.value !== 'relabel') return
  return dimRun(async () => {
    const workspace = dimWorkspaceGeneration
    const form = dimRelabelForm.value
    // Relabel is deliberately not a reparent: omission preserves the current hierarchy.
    const body = { label: form.label.trim(), expectedRevision: form.revision }
    await financeApi('librefinance', Number(activeId.value), '/dimension-values/' + encodeURIComponent(String(form.id)), 'PUT', body)
    if (workspace === dimWorkspaceGeneration) await dimReload()
  })
}
const toggleDefinitionArchive = () => dimRun(async () => {
  const workspace = dimWorkspaceGeneration
  const definition = dimSelectedDefinition.value
  if (!definition) return
  await financeApi('librefinance', Number(activeId.value),
    '/dimensions/' + encodeURIComponent(definition.id) + '/archive', 'PUT',
    { archived: definition.status !== 'archived', expectedRevision: definition.revision })
  if (workspace === dimWorkspaceGeneration) await dimReload()
})
const toggleDimensionArchive = value => dimRun(async () => {
  const workspace = dimWorkspaceGeneration
  await financeApi('librefinance', Number(activeId.value),
    '/dimension-values/' + encodeURIComponent(String(value.id)) + '/archive', 'PUT',
    { archived: value.status !== 'archived', expectedRevision: value.revision })
  if (workspace === dimWorkspaceGeneration) await dimReload()
})
// List columns that leave first when space is short (see style.css).
const columnClass = { kind: 'lf-col-secondary', account: 'lf-col-secondary' }
</script>
<template>
  <div class="lf-view">
    <LfPageHeader :title="t('librefinance', 'Categories')" :eyebrow="t('librefinance', 'ACCOUNTING')"
      :description="t('librefinance', 'Hierarchical classifications of income and expenses.')">
      <template #actions>
        <NcButton v-if="manager" variant="primary" @click="dialog=true">
          <template #icon><NcIconSvgWrapper :path="mdiPlus" :size="20" /></template>
          {{ t('librefinance', 'New category') }}
        </NcButton>
      </template>
    </LfPageHeader>
    <section class="lf-surface">
      <div class="lf-list-filter-toolbar">
        <NcButton v-if="branches.length" variant="tertiary" data-testid="category-expand-all" @click="toggleAll">
          <template #icon><NcIconSvgWrapper :path="allExpanded ? mdiUnfoldLessHorizontal : mdiUnfoldMoreHorizontal" :size="20" /></template>
          {{ allExpanded ? t('librefinance', 'Collapse all') : t('librefinance', 'Expand all') }}
        </NcButton>
        <NcPopover popup-role="dialog">
          <template #trigger>
            <NcButton id="lf-categories-filter" variant="tertiary" :pressed="filter!=='all'">
              <template #icon><NcIconSvgWrapper :path="mdiFilterVariant" :size="20" /></template>
              {{ t('librefinance', 'Type: {type}', { type: categoryFilters.find(item => item.value === filter)?.label }, { escape: false, sanitize: false }) }}
            </NcButton>
          </template>
          <div class="lf-agenda-filter-content" role="group" :aria-label="t('librefinance', 'Filter categories by type')">
            <NcButton v-for="choice in categoryFilters" :key="choice.value" variant="tertiary"
              :aria-pressed="filter===choice.value" @click="filter=choice.value">{{choice.label}}</NcButton>
          </div>
        </NcPopover>
      </div>
      <div v-if="categories.length" class="lf-table-scroll">
        <table class="lf-data-table">
          <thead><tr>
            <th v-for="col in [
              {key:'name',label:t('librefinance', 'Category')},
              {key:'kind',label:t('librefinance', 'Type')},
              {key:'account',label:t('librefinance', 'Linked account')}]" :key="col.key"
              :class="columnClass[col.key]"
              :aria-sort="headerAriaSort(col.key)">
              <LfSortableHeader :label="col.label" :column="col.key"
                :active-column="localSort.column.value" :direction="localSort.direction.value"
                scope="loaded" @sort="localSort.sort" />
            </th>
            <th v-if="manager">{{ t('librefinance', 'Actions') }}</th></tr></thead>
          <tbody><tr v-for="{ item: cat, depth } in rows" :key="cat.id" :data-depth="depth">
            <td class="lf-tree-cell" :class="{ 'lf-tree-branch': children.has(cat.id) }" :style="{ '--lf-tree-depth': depth }"
              @click="toggleBranch(cat)">
              <span v-for="level in depth" :key="level" class="lf-tree-guide" :style="{ '--lf-tree-level': level - 1 }" aria-hidden="true" />
              <div class="lf-tree-node">
                <NcButton v-if="children.has(cat.id)" variant="tertiary" size="small" data-testid="category-branch-toggle"
                  :aria-expanded="String(expanded.has(cat.id))"
                  :aria-label="expanded.has(cat.id)
                    ? t('librefinance', 'Collapse {name}', { name: cat.name }, { escape: false, sanitize: false })
                    : t('librefinance', 'Expand {name}', { name: cat.name }, { escape: false, sanitize: false })"
                  @click.stop="toggleBranch(cat)">
                  <template #icon><NcIconSvgWrapper :path="expanded.has(cat.id) ? mdiChevronDown : mdiChevronRight" :size="20" /></template>
                </NcButton>
                <span v-else class="lf-tree-leaf" aria-hidden="true" />
                <LfCategory :category-id="cat.id" name-only />
                <small v-if="children.has(cat.id)" class="lf-tree-count" aria-hidden="true">{{ children.get(cat.id).length }}</small>
                <span v-if="depth" class="lf-visually-hidden">{{ t('librefinance', 'Inside {name}', { name: categoryOwnName(byId.get(cat.parent_id), byId) }, { escape: false, sanitize: false }) }}</span>
              </div>
            </td>
            <td :class="columnClass.kind">{{cat.kind==='income'?t('librefinance', 'Revenue'):t('librefinance', 'Expense')}}</td>
            <td :class="columnClass.account">{{cat.effective_account_id ?
              (accounts.find(a=>a.id===cat.effective_account_id)?.name||'#'+cat.effective_account_id)
              :t('librefinance', 'Not defined')}}</td>
            <td v-if="manager"><NcButton variant="tertiary" :aria-label="t('librefinance', 'Edit {name}', { name: cat.name }, { escape: false, sanitize: false })"
              @click="edit(cat)">
              <template #icon><NcIconSvgWrapper :path="mdiPencilOutline" :size="20" /></template>
            </NcButton></td>
          </tr></tbody>
        </table>
      </div>
      <NcEmptyContent v-else :name="t('librefinance', 'No categories registered')" />
      <div v-if="categoryNextAfterId" class="lf-table-footer">
        <NcButton @click="loadMoreCategories">{{ t('librefinance', 'More categories') }}</NcButton>
      </div>
    </section>
    <section class="lf-surface" data-testid="lf-dimensions">
      <div class="lf-section-heading">
        <div>
          <h2>{{ t('librefinance', 'Other classifications') }}</h2>
          <p>{{ t('librefinance', 'Optional. Create one to separate records by something other than the category, such as a cost centre or a project.') }}</p>
        </div>
        <div class="lf-header-actions">
          <NcButton v-if="manager" id="lf-dimension-new-definition" variant="secondary" :disabled="dimWorking" @click="openDimensionDefinition">
            {{ t('librefinance', 'New classification') }}
          </NcButton>
          <NcButton v-if="manager && dimSelected" id="lf-dimension-archive-definition" variant="tertiary"
            :disabled="dimWorking || !dimDefinitionReady" @click="toggleDefinitionArchive">
            {{ dimDefinitionArchived ? t('librefinance', 'Restore') : t('librefinance', 'Archive') }}
          </NcButton>
          <NcButton v-if="manager && dimSelected && !dimDefinitionArchived" id="lf-dimension-new-value"
            variant="primary" :disabled="dimWorking || !dimDefinitionReady" @click="openDimensionValue">
            {{ t('librefinance', 'New record') }}
          </NcButton>
        </div>
      </div>
      <NcNoteCard v-if="dimProblem && !dimDialog" type="error" role="alert">{{ dimProblem }}</NcNoteCard>
      <NcNoteCard v-if="dimRefreshProblem" type="error" role="alert">
        <p>{{ dimRefreshProblem }}</p>
        <NcButton id="lf-dimension-reload" variant="secondary" :disabled="dimWorking" @click="dimReload">
          {{ t('librefinance', 'Try again') }}
        </NcButton>
      </NcNoteCard>
      <div v-if="dimDefinitions.length" class="lf-list-filter-toolbar">
        <LfSelect id="lf-dimension-definition" v-model="dimSelected" :label="t('librefinance', 'Classification')"
          :options="dimDefinitionOptions" :disabled="dimDefinitionsLoading || dimWorking" />
        <NcCheckboxRadioSwitch v-model="dimIncludeArchived" type="checkbox">{{ t('librefinance', 'Archived') }}</NcCheckboxRadioSwitch>
        <NcButton v-if="dimDefinitionsNextAfterId" id="lf-dimension-more-definitions" variant="tertiary"
          :disabled="dimDefinitionsLoading || dimWorking" @click="loadDimensionDefinitions(true)">{{ t('librefinance', 'Load more') }}</NcButton>
      </div>
      <div v-if="dimValues.length" class="lf-table-scroll">
        <table class="lf-data-table" data-testid="lf-dimension-values">
          <thead><tr>
            <th>{{ t('librefinance', 'Code') }}</th><th>{{ t('librefinance', 'Name') }}</th>
            <th>{{ t('librefinance', 'Parent record') }}</th><th>{{ t('librefinance', 'Status') }}</th>
            <th v-if="manager">{{ t('librefinance', 'Actions') }}</th></tr></thead>
          <tbody><tr v-for="value in dimValues" :key="value.id">
            <td class="lf-code">{{ value.code }}</td>
            <td><strong>{{ value.label }}</strong></td>
            <td>{{ dimParentLabel(value) }}</td>
            <td>{{ value.status === 'archived' ? t('librefinance', 'Archived') : t('librefinance', 'Active') }}</td>
            <td v-if="manager">
              <NcButton variant="tertiary" :disabled="dimWorking || !dimDefinitionReady || dimDefinitionArchived" :aria-label="t('librefinance', 'Edit {name}', { name: value.label }, { escape: false, sanitize: false })"
                @click="openDimensionRelabel(value)">
                <template #icon><NcIconSvgWrapper :path="mdiPencilOutline" :size="20" /></template>
              </NcButton>
              <NcButton variant="tertiary" :disabled="dimWorking || !dimDefinitionReady || dimDefinitionArchived" @click="toggleDimensionArchive(value)">
                {{ value.status === 'archived' ? t('librefinance', 'Restore') : t('librefinance', 'Archive') }}
              </NcButton>
            </td>
          </tr></tbody>
        </table>
      </div>
      <NcEmptyContent v-else-if="dimSelected" :name="t('librefinance', 'No records yet')" />
      <div v-if="dimNextAfterId" class="lf-table-footer">
        <NcButton @click="loadDimensionValues(true)">{{ t('librefinance', 'Load more') }}</NcButton>
      </div>
    </section>
    <NcDialog size="normal" content-classes="lf-finance-dialog-content" :open="dimDialog === 'definition'"
      :name="t('librefinance', 'New classification')" @update:open="dimDialog = $event ? 'definition' : ''">
      <form class="lf-dialog-form" @submit.prevent="saveDimensionDefinition">
        <NcNoteCard v-if="dimProblem" type="error" role="alert">{{ dimProblem }}</NcNoteCard>
        <NcTextField v-model="dimDefinitionForm.code" :label="t('librefinance', 'Code')" maxlength="64" required />
        <NcTextField v-model="dimDefinitionForm.label" :label="t('librefinance', 'Name')" maxlength="200" required />
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="dimDialog=''">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton variant="primary" type="submit" :disabled="dimWorking">{{ t('librefinance', 'Save') }}</NcButton>
        </div>
      </form>
    </NcDialog>
    <NcDialog size="normal" content-classes="lf-finance-dialog-content" :open="dimDialog === 'value'"
      :name="t('librefinance', 'New record')" @update:open="dimDialog = $event ? 'value' : ''">
      <form class="lf-dialog-form" @submit.prevent="saveDimensionValue">
        <NcNoteCard v-if="dimProblem" type="error" role="alert">{{ dimProblem }}</NcNoteCard>
        <NcTextField v-model="dimValueForm.code" :label="t('librefinance', 'Code')" maxlength="64" required />
        <NcTextField v-model="dimValueForm.label" :label="t('librefinance', 'Name')" maxlength="200" required />
        <LfSelect id="lf-dimension-value-parent" v-model="dimValueForm.parentId"
          :label="t('librefinance', 'Parent record')" :options="dimParentOptions" />
        <NcButton v-if="dimNextAfterId" type="button" variant="tertiary" :disabled="dimWorking"
          @click="loadDimensionValues(true)">{{ t('librefinance', 'Load more') }}</NcButton>
        <NcTextField v-model="dimValueForm.effectiveFrom" type="date" :label="t('librefinance', 'Effective date')" />
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="dimDialog=''">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton variant="primary" type="submit" :disabled="dimWorking">{{ t('librefinance', 'Save') }}</NcButton>
        </div>
      </form>
    </NcDialog>
    <NcDialog size="normal" content-classes="lf-finance-dialog-content" :open="dimDialog === 'relabel'"
      :name="t('librefinance', 'Edit record')" @update:open="dimDialog = $event ? 'relabel' : ''">
      <form class="lf-dialog-form" @submit.prevent="saveDimensionRelabel">
        <NcNoteCard v-if="dimProblem" type="error" role="alert">{{ dimProblem }}</NcNoteCard>
        <NcTextField v-model="dimRelabelForm.label" :label="t('librefinance', 'Name')" maxlength="200" required />
        <NcNoteCard v-if="dimServerLabel" type="warning">{{ dimServerLabel }}</NcNoteCard>
        <NcNoteCard v-if="dimLookupProblem" type="error" role="alert">
          <p>{{ dimLookupProblem }}</p>
          <NcButton id="lf-dimension-lookup-retry" variant="secondary" :disabled="dimLookupBusy"
            @click="dimLookupCurrent(dimWorkspaceGeneration)">{{ t('librefinance', 'Try again') }}</NcButton>
        </NcNoteCard>
        <NcNoteCard type="info">{{ t('librefinance', 'The code and hierarchy remain unchanged to protect previous entries.') }}</NcNoteCard>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="dimDialog=''">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton variant="primary" type="submit" :disabled="dimWorking || dimLookupBusy || !!dimLookupProblem">{{ t('librefinance', 'Save changes') }}</NcButton>
        </div>
      </form>
    </NcDialog>
    <NcDialog size="normal" content-classes="lf-finance-dialog-content" :open="dialog" :name="t('librefinance', 'Register category')" @update:open="dialog=$event">
      <form class="lf-dialog-form" @submit.prevent="save">
        <NcTextField v-model="categoryName" :label="t('librefinance', 'Category name')" maxlength="150" required />
        <LfSelect id="lf-category-kind" v-model="categoryKind" :label="t('librefinance', 'Account nature')"
          :options="[{value:'income',label:t('librefinance', 'Revenue')},{value:'expense',label:t('librefinance', 'Expense')}]" />
        <LfSelect id="lf-category-parent" v-model="categoryParentId" :label="t('librefinance', 'Parent category')"
          :options="parents" />
        <LfSelect id="lf-category-account" v-model="categoryAccountId" :label="t('librefinance', 'Ledger account')"
          :options="accountsForKind" />
        <p class="lf-muted">{{ t('librefinance', 'Choose an asset, liability or equity account when the category is not revenue or expense, such as member capital or advances. It then stays out of the income statement.') }}</p>
        <div class="lf-field"><span class="lf-field-label">{{ t('librefinance', 'Category color') }}</span>
          <NcColorPicker v-model="categoryColor">
            <NcButton variant="secondary" :aria-label="t('librefinance', 'Choose category color')">
              <span class="lf-category-color-swatch" :style="{ backgroundColor: categoryColor }" aria-hidden="true" />
              {{ t('librefinance', 'Select color') }}
            </NcButton>
          </NcColorPicker>
        </div>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="dialog=false">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton variant="primary" type="submit" :disabled="busy || categoryAccountId === null || categoryAccountId === ''">{{ t('librefinance', 'Save category') }}</NcButton>
        </div>
      </form>
    </NcDialog>
    <NcDialog size="normal" content-classes="lf-finance-dialog-content" :open="editDialog"
      :name="t('librefinance', 'Edit category')" @update:open="editDialog=$event">
      <form class="lf-dialog-form" @submit.prevent="saveEdit">
        <NcNoteCard v-if="editProblem" type="error" role="alert">{{ editProblem }}</NcNoteCard>
        <NcTextField v-model="editForm.name" :label="t('librefinance', 'Category name')" required maxlength="150" />
        <LfSelect id="lf-category-edit-kind" v-model="editForm.kind" :label="t('librefinance', 'Account nature')"
          :options="kindOptions" />
        <LfSelect id="lf-category-edit-parent" v-model="editForm.parentId" :label="t('librefinance', 'Parent category')"
          :options="editParents" />
        <LfSelect id="lf-category-edit-account" v-model="editForm.accountId" :label="t('librefinance', 'Ledger account')"
          :options="editAccounts" />
        <p class="lf-muted">{{ t('librefinance', 'Choose an asset, liability or equity account when the category is not revenue or expense, such as member capital or advances. It then stays out of the income statement.') }}</p>
        <div class="lf-field"><span class="lf-field-label">{{ t('librefinance', 'Category color') }}</span>
          <NcColorPicker v-model="editForm.color">
            <NcButton variant="secondary" :aria-label="t('librefinance', 'Choose new category color')">
              <span class="lf-category-color-swatch" :style="{ backgroundColor: editForm.color }" aria-hidden="true" />
              {{ t('librefinance', 'Select color') }}
            </NcButton>
          </NcColorPicker>
        </div>
        <NcCheckboxRadioSwitch v-model="editForm.active" type="checkbox">{{ t('librefinance', 'Active category') }}</NcCheckboxRadioSwitch>
        <NcNoteCard type="info">{{ t('librefinance', 'Only categories without subcategories classify entries and documents. The nature changes only while nothing uses the category, and a category in use cannot receive subcategories.') }}</NcNoteCard>
        <NcNoteCard v-if="confirmDelete" type="warning" role="alert">{{ t('librefinance', 'Delete this category permanently? Categories in use cannot be deleted; deactivate them instead.') }}</NcNoteCard>
        <div class="lf-form-actions">
          <NcButton id="lf-category-delete" variant="error" :disabled="editWorking" @click="deleteCategory">
            <template #icon><NcIconSvgWrapper :path="mdiDeleteOutline" :size="20" /></template>
            {{ confirmDelete ? t('librefinance', 'Confirm deletion') : t('librefinance', 'Delete category') }}
          </NcButton>
          <NcButton variant="tertiary" @click="editDialog=false">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton variant="primary" type="submit" :disabled="editWorking">{{ t('librefinance', 'Save changes') }}</NcButton></div>
      </form>
    </NcDialog>
  </div>
</template>
