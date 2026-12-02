<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcPopover from '@nextcloud/vue/components/NcPopover'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import { mdiPlus, mdiPencilOutline, mdiFilterVariant } from '@mdi/js'
import LfSelect from '../components/LfSelect.vue'
import LfPageHeader from '../components/LfPageHeader.vue'
import LfSortableHeader from '../components/LfSortableHeader.vue'
import { useLoadedSort } from '../composables/useLoadedSort.js'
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
const editForm = ref({ id: 0, name: '', color: '#64748B', active: true })
const filter = ref('all')
const localSort = useLoadedSort('code')
const categoryFilters = [
  {value:'all',label:t('librefinance', 'All categories')},
  {value:'income',label:t('librefinance', 'Income')},
  {value:'expense',label:t('librefinance', 'Expenses')},
]
const categories = computed(() => localSort.order(
  filter.value === 'all' ? categoryRecords.value
    : categoryRecords.value.filter(c => c.kind === filter.value),
  {parent: row => categoryRecords.value.find(c => c.id===row.parent_id)?.name || '',
    account: row => accounts.value.find(a => a.id===row.effective_account_id)?.name || ''}))
const parents = computed(() => [{value:0,label:t('librefinance', 'No parent category')},
  ...categoryRecords.value.filter(c => c.kind===categoryKind.value && c.active)
    .map(c=>({value:c.id,label:c.code+' · '+c.name}))])
const accountsForKind = computed(() => [{value:0,label:t('librefinance', 'Inherit from parent category')},
  ...accounts.value.filter(a=>a.active &&
    a.class===(categoryKind.value==='income'?'revenue':'expense'))
    .map(a=>({value:a.id,label:a.code+' · '+a.name}))])
function edit(category) {
  editProblem.value = ''
  editForm.value = { id: category.id, name: category.name,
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
        active: editForm.value.active })
    await refreshCurrent()
    editDialog.value = false
  } catch (e) { editProblem.value = financeError(e) }
  finally { editWorking.value = false }
}
async function save() {
  if (!categoryCode.value.trim() || !categoryName.value.trim()) return
  await createCategory()
  if (!w.error.value) dialog.value=false
}

// ---- Organizational dimensions: stable IDs/codes are identity, labels are display only ----
const dimDefinitions = ref([])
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
const dimRelabelForm = ref({ id: '', label: '', revision: 1, parentId: '' })
const dimServerLabel = ref('')
const dimDefinitionOptions = computed(() => dimDefinitions.value
  .map(d => ({ value: d.id, label: d.label + ' (' + d.code + ')'
    + (d.status === 'archived' ? ' · ' + t('librefinance', 'Archived') : '') })))
const dimSelectedDefinition = computed(() => dimDefinitions.value.find(d => d.id === dimSelected.value) || null)
const dimDefinitionArchived = computed(() => dimSelectedDefinition.value?.status === 'archived')
const dimParentOptions = computed(() => [{ value: '', label: t('librefinance', 'No parent category') },
  ...dimValues.value.filter(v => v.selectable)
    .map(v => ({ value: v.id, label: v.code + ' · ' + v.label }))])
// Server codes are identifiers, never user text: map known dimension codes to translated
// messages and show a generic translated message for anything unmapped.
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
async function loadDimensionDefinitions(more = false) {
  const request = ++dimDefinitionRequest
  try {
    // Bounded pages; a remaining cursor is exposed through a "Load more" control.
    const all = more ? [...dimDefinitions.value] : []
    let after = more ? dimDefinitionsNextAfterId.value : null
    for (let page = 0; page < 100; page++) {
      const data = await financeApi('librefinance', Number(activeId.value),
        '/dimensions' + (after ? '?afterId=' + Number(after) : ''))
      if (request !== dimDefinitionRequest) return
      all.push(...(data.definitions || []))
      after = data.nextAfterId || null
      if (!after) break
    }
    if (request !== dimDefinitionRequest) return
    dimDefinitions.value = all
    dimDefinitionsNextAfterId.value = after
    if (!dimDefinitions.value.some(d => d.id === dimSelected.value)) {
      dimSelected.value = dimDefinitions.value[0]?.id || ''
    }
  } catch (e) { if (request === dimDefinitionRequest) dimRefreshProblem.value = dimErrorMessage(financeError(e)) }
}
let dimValueRequest = 0
async function loadDimensionValues(more = false) {
  const request = ++dimValueRequest
  if (!dimSelected.value) { dimValues.value = []; dimNextAfterId.value = null; return }
  if (!more) { dimValues.value = []; dimNextAfterId.value = null }
  try {
    const query = '?includeArchived=' + (dimIncludeArchived.value ? 1 : 0)
      + (more && dimNextAfterId.value ? '&afterId=' + Number(dimNextAfterId.value) : '')
    const data = await financeApi('librefinance', Number(activeId.value),
      '/dimensions/' + encodeURIComponent(dimSelected.value) + '/values' + query)
    if (request !== dimValueRequest) return
    dimValues.value = more ? [...dimValues.value, ...(data.values || [])] : (data.values || [])
    dimNextAfterId.value = data.nextAfterId || null
  } catch (e) { if (request === dimValueRequest) dimRefreshProblem.value = dimErrorMessage(financeError(e)) }
}
// Reloads definitions and values only; never repeats a committed write. A refresh
// failure stays visible (it is not cleared by later loads) until a reload succeeds.
async function dimReload() {
  dimRefreshProblem.value = ''
  const generation = dimWorkspaceGeneration
  await loadDimensionDefinitions()
  // A workspace switch during the definition request makes this reload obsolete.
  if (generation !== dimWorkspaceGeneration) return
  await loadDimensionValues()
}
let dimWorkspaceGeneration = 0
watch(() => activeId.value, async () => {
  dimWorkspaceGeneration++
  // Invalidate in-flight reads so a previous workspace's response cannot restore stale state.
  dimDefinitionRequest++; dimValueRequest++
  dimDefinitions.value = []; dimSelected.value = ''; dimValues.value = []
  dimDefinitionsNextAfterId.value = null; dimNextAfterId.value = null
  dimDialog.value = ''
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
  try {
    await work()
    if (generation === dimDialogGeneration) dimDialog.value = ''
  } catch (e) {
    const message = financeError(e)
    dimProblem.value = dimErrorMessage(message)
    if (message === 'dimension_stale_revision' || e.response?.data?.error === 'dimension_stale_revision') {
      // Another manager changed the record: reload so the next open uses the current revision.
      // The failed write is never repeated automatically; the user must review and save again.
      try { await dimReload() } catch (reloadError) { dimRefreshProblem.value = dimErrorMessage(financeError(reloadError)) }
      if (dimDialog.value === 'relabel') {
        const sameValue = v => String(v.id) === String(dimRelabelForm.value.id)
        // The edited value may be beyond the first page: keep reading pages (read-only, bounded).
        try {
          for (let page = 0; page < 100 && !dimValues.value.some(sameValue) && dimNextAfterId.value; page++) {
            await loadDimensionValues(true)
            if (dimRefreshProblem.value) break
          }
        } catch (pageError) { dimRefreshProblem.value = dimErrorMessage(financeError(pageError)) }
        const current = dimValues.value.find(sameValue)
        if (current) {
          // Keep the manager's proposed label; show the current server label separately and
          // adopt the refreshed revision so the next explicit save is deliberate.
          dimServerLabel.value = current.label
          dimRelabelForm.value = { ...dimRelabelForm.value, revision: current.revision,
            parentId: current.parentId || '' }
        } else if (!dimRefreshProblem.value) {
          // The value left the visible list (for example archived by another manager): never keep a stale revision.
          dimDialog.value = ''
          dimRefreshProblem.value = t('librefinance', 'This value is no longer available. It may have been archived by another manager.')
        }
      }
    }
  }
  finally { dimWorking.value = false }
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
  dimRelabelForm.value = { id: value.id, label: value.label, revision: value.revision,
    parentId: value.parentId || '' }
  dimServerLabel.value = ''
  dimProblem.value = ''
  dimDialogGeneration++
  dimDialog.value = 'relabel'
}
const saveDimensionDefinition = () => dimRun(async () => {
  const workspaceAtStart = activeId.value
  const created = await financeApi('librefinance', Number(workspaceAtStart), '/dimensions', 'POST',
    { code: dimDefinitionForm.value.code.trim(), label: dimDefinitionForm.value.label.trim() })
  if (workspaceAtStart !== activeId.value) return
  dimRefreshProblem.value = ''
  await loadDimensionDefinitions()
  if (workspaceAtStart !== activeId.value) return
  // Select only when the reload resolved the new definition; the POST is never repeated.
  if (dimDefinitions.value.some(d => d.id === created.id)) dimSelected.value = created.id
  else if (!dimRefreshProblem.value) dimRefreshProblem.value = t('librefinance', 'Not defined')
})
const saveDimensionValue = () => dimRun(async () => {
  const form = dimValueForm.value
  const body = { code: form.code.trim(), label: form.label.trim() }
  if (form.parentId) body.parentId = Number(form.parentId)
  if (form.effectiveFrom) body.effectiveFrom = form.effectiveFrom
  if (form.effectiveTo) body.effectiveTo = form.effectiveTo
  await financeApi('librefinance', Number(activeId.value),
    '/dimensions/' + encodeURIComponent(dimValueTargetId || dimSelected.value) + '/values', 'POST', body)
  await dimReload()
})
const saveDimensionRelabel = () => dimRun(async () => {
  const form = dimRelabelForm.value
  const body = { label: form.label.trim(), expectedRevision: form.revision }
  if (form.parentId) body.parentId = Number(form.parentId)
  await financeApi('librefinance', Number(activeId.value), '/dimension-values/' + Number(form.id), 'PUT', body)
  await dimReload()
})
const toggleDefinitionArchive = () => dimRun(async () => {
  const definition = dimSelectedDefinition.value
  if (!definition) return
  await financeApi('librefinance', Number(activeId.value),
    '/dimensions/' + encodeURIComponent(definition.id) + '/archive', 'PUT',
    { archived: definition.status !== 'archived', expectedRevision: definition.revision })
  await dimReload()
})
const toggleDimensionArchive = value => dimRun(async () => {
  await financeApi('librefinance', Number(activeId.value),
    '/dimension-values/' + Number(value.id) + '/archive', 'PUT',
    { archived: value.status !== 'archived', expectedRevision: value.revision })
  await dimReload()
})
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
              {key:'code',label:t('librefinance', 'Code')}, {key:'name',label:t('librefinance', 'Category')},
              {key:'kind',label:t('librefinance', 'Type')}, {key:'parent',label:t('librefinance', 'Parent category')},
              {key:'account',label:t('librefinance', 'Linked account')}]" :key="col.key"
              :aria-sort="localSort.ariaSort(col.key)">
              <LfSortableHeader :label="col.label" :column="col.key"
                :active-column="localSort.column.value" :direction="localSort.direction.value"
                scope="loaded" @sort="localSort.sort" />
            </th>
            <th v-if="manager">{{ t('librefinance', 'Actions') }}</th></tr></thead>
          <tbody><tr v-for="cat in categories" :key="cat.id">
            <td class="lf-code">{{cat.code}}</td><td>
              <span class="lf-category-name"><span class="lf-category-dot"
                :style="{ backgroundColor: cat.color || '#64748B' }" aria-hidden="true" />
                <strong>{{cat.name}}</strong></span></td>
            <td>{{cat.kind==='income'?t('librefinance', 'Revenue'):t('librefinance', 'Expense')}}</td>
            <td>{{cat.parent_id ? (categoryRecords.find(c=>c.id===cat.parent_id)?.name||'#'+cat.parent_id) : t('librefinance', 'Root')}}</td>
            <td>{{cat.effective_account_id ?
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
      <LfPageHeader :title="t('librefinance', 'Classification')">
        <template #actions>
          <NcButton v-if="manager" id="lf-dimension-new-definition" variant="secondary" :disabled="dimWorking" @click="openDimensionDefinition">
            {{ t('librefinance', 'New field') }}
          </NcButton>
          <NcButton v-if="manager && dimSelected" id="lf-dimension-archive-definition" variant="tertiary"
            :disabled="dimWorking" @click="toggleDefinitionArchive">
            {{ dimDefinitionArchived ? t('librefinance', 'Restore') : t('librefinance', 'Archive') }}
          </NcButton>
          <NcButton v-if="manager && dimSelected && !dimDefinitionArchived" id="lf-dimension-new-value"
            variant="primary" :disabled="dimWorking" @click="openDimensionValue">
            {{ t('librefinance', 'New record') }}
          </NcButton>
        </template>
      </LfPageHeader>
      <NcNoteCard v-if="dimProblem && !dimDialog" type="error" role="alert">{{ dimProblem }}</NcNoteCard>
      <NcNoteCard v-if="dimRefreshProblem" type="error" role="alert">
        <p>{{ dimRefreshProblem }}</p>
        <NcButton id="lf-dimension-reload" variant="secondary" :disabled="dimWorking" @click="dimReload">
          {{ t('librefinance', 'Try again') }}
        </NcButton>
      </NcNoteCard>
      <div v-if="dimDefinitions.length" class="lf-list-filter-toolbar">
        <LfSelect id="lf-dimension-definition" v-model="dimSelected" :label="t('librefinance', 'Classification')"
          :options="dimDefinitionOptions" />
        <NcCheckboxRadioSwitch v-model="dimIncludeArchived" type="checkbox">{{ t('librefinance', 'Archived') }}</NcCheckboxRadioSwitch>
        <NcButton v-if="dimDefinitionsNextAfterId" id="lf-dimension-more-definitions" variant="tertiary"
          @click="loadDimensionDefinitions(true)">{{ t('librefinance', 'Load more') }}</NcButton>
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
              <NcButton variant="tertiary" :disabled="dimWorking || dimDefinitionArchived" :aria-label="t('librefinance', 'Edit {name}', { name: value.label }, { escape: false, sanitize: false })"
                @click="openDimensionRelabel(value)">
                <template #icon><NcIconSvgWrapper :path="mdiPencilOutline" :size="20" /></template>
              </NcButton>
              <NcButton variant="tertiary" :disabled="dimWorking || dimDefinitionArchived" @click="toggleDimensionArchive(value)">
                {{ value.status === 'archived' ? t('librefinance', 'Restore') : t('librefinance', 'Archive') }}
              </NcButton>
            </td>
          </tr></tbody>
        </table>
      </div>
      <NcEmptyContent v-else :name="t('librefinance', 'Not defined')" />
      <div v-if="dimNextAfterId" class="lf-table-footer">
        <NcButton @click="loadDimensionValues(true)">{{ t('librefinance', 'Load more') }}</NcButton>
      </div>
    </section>
    <NcDialog size="normal" content-classes="lf-finance-dialog-content" :open="dimDialog === 'definition'"
      :name="t('librefinance', 'New field')" @update:open="dimDialog = $event ? 'definition' : ''">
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
        <NcNoteCard type="info">{{ t('librefinance', 'The code and hierarchy remain unchanged to protect previous entries.') }}</NcNoteCard>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="dimDialog=''">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton variant="primary" type="submit" :disabled="dimWorking">{{ t('librefinance', 'Save changes') }}</NcButton>
        </div>
      </form>
    </NcDialog>
    <NcDialog size="normal" content-classes="lf-finance-dialog-content" :open="dialog" :name="t('librefinance', 'Register category')" @update:open="dialog=$event">
      <form class="lf-dialog-form" @submit.prevent="save">
        <NcTextField v-model="categoryCode" :label="t('librefinance', 'Code')" maxlength="40"
          :placeholder="t('librefinance', 'E.G. CONSULTING')" required />
        <NcTextField v-model="categoryName" :label="t('librefinance', 'Category name')" maxlength="150" required />
        <LfSelect id="lf-category-kind" v-model="categoryKind" :label="t('librefinance', 'Account nature')"
          :options="[{value:'income',label:t('librefinance', 'Revenue')},{value:'expense',label:t('librefinance', 'Expense')}]" />
        <LfSelect id="lf-category-parent" v-model="categoryParentId" :label="t('librefinance', 'Parent category')"
          :options="parents" />
        <LfSelect id="lf-category-account" v-model="categoryAccountId" :label="t('librefinance', 'Ledger account')"
          :options="accountsForKind" />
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
          <NcButton variant="primary" type="submit" :disabled="busy">{{ t('librefinance', 'Save category') }}</NcButton>
        </div>
      </form>
    </NcDialog>
    <NcDialog size="normal" content-classes="lf-finance-dialog-content" :open="editDialog"
      :name="t('librefinance', 'Edit category')" @update:open="editDialog=$event">
      <form class="lf-dialog-form" @submit.prevent="saveEdit">
        <NcNoteCard v-if="editProblem" type="error" role="alert">{{ editProblem }}</NcNoteCard>
        <NcTextField v-model="editForm.name" :label="t('librefinance', 'Category name')" required maxlength="150" />
        <div class="lf-field"><span class="lf-field-label">{{ t('librefinance', 'Category color') }}</span>
          <NcColorPicker v-model="editForm.color">
            <NcButton variant="secondary" :aria-label="t('librefinance', 'Choose new category color')">
              <span class="lf-category-color-swatch" :style="{ backgroundColor: editForm.color }" aria-hidden="true" />
              {{ t('librefinance', 'Select color') }}
            </NcButton>
          </NcColorPicker>
        </div>
        <NcCheckboxRadioSwitch v-model="editForm.active" type="checkbox">{{ t('librefinance', 'Active category') }}</NcCheckboxRadioSwitch>
        <NcNoteCard type="info">{{ t('librefinance', 'The code, accounting nature and hierarchy remain unchanged to protect previous entries.') }}</NcNoteCard>
        <div class="lf-form-actions"><NcButton variant="tertiary" @click="editDialog=false">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton variant="primary" type="submit" :disabled="editWorking">{{ t('librefinance', 'Save changes') }}</NcButton></div>
      </form>
    </NcDialog>
  </div>
</template>
