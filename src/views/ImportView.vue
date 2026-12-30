<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { latestRequest } from '../latestRequest.js'
import LfSearchField from '../components/LfSearchField.vue'
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import { mdiFileUploadOutline, mdiCheckCircleOutline, mdiAlertCircleOutline } from '@mdi/js'
import LfPageHeader from '../components/LfPageHeader.vue'
import { confirmSourceBinding, financeApi, financeError, financeRead, inspectBindingEvidence, neutralEffectsApply, neutralEffectsPlan, neutralImportApply, neutralImportPlan, neutralImportReview, postImportOpeningBalances, previewImportSource, stagedEffectsApply, stagedEffectsPlan, stagedEffectsReview } from '../services/api.js'

const workspace = inject('lfWorkspace')
const { activeId, manager, companies } = workspace
const navigate = inject('lfNavigate')
function backToSettings() {
  navigate('modules')
}
const kinds = [
  { id:'catalog', title:t('librefinance', 'Registrations and accounts'), detail:t('librefinance', 'Company, people, categories and financial accounts'),
    preview:'/preview', apply:'/import', size:131072 },
  { id:'movements', title:t('librefinance', 'Historical statements'), detail:t('librefinance', 'Inflows and outflows awaiting reconciliation'),
    preview:'/movement-preview', apply:'/movement-import', size:131072 },
  { id:'transfers', title:t('librefinance', 'Transfers'), detail:t('librefinance', 'Account pairs without duplicating movements'),
    preview:'/transfer-preview', apply:'/transfer-import', size:131072 },
  { id:'inventory', title:t('librefinance', 'Coverage audit'), detail:t('librefinance', 'Compare counts with mappings and identify gaps'),
    preview:'/inventory-preview', apply:null, size:32768 },
]
const statusLabels = {
  new: t('librefinance', 'New record'),
  unchanged: t('librefinance', 'Already present'),
  conflict: t('librefinance', 'Conflict'),
  not_required: t('librefinance', 'Not required'),
  not_implemented: t('librefinance', 'Not implemented'),
  gap: t('librefinance', 'Coverage gap'),
  counts_match: t('librefinance', 'Counts match'),
}
const kindLabels = {
  company: t('librefinance', 'Company'),
  account: t('librefinance', 'Account'),
  contact: t('librefinance', 'Contact'),
  category: t('librefinance', 'Category'),
  bill: t('librefinance', 'Purchase bill'),
  salesInvoice: t('librefinance', 'Sales invoice'),
}
const step = ref('catalog')
const selected = computed(() => kinds.find(item => item.id === step.value))
const sourceText = ref('')
const fileName = ref('')
const preview = ref(null)
const plan = ref(null)
const confirmed = ref(false)
const result = ref(null)
const coverage = ref(null)
const error = ref('')
const busy = ref(false)
const input = ref(null)
const destinationCompanyId = ref(0)
const cutoff = ref('')
const appliedItems = ref([])
const resumeOffset = ref(0)
const stale = ref(false)
const BATCH = 25
let generation = 0
// Any change of file, plan inputs or workspace invalidates the confirmation,
// the plan binding, and every earlier result.
function resetOutcome() {
  preview.value = null
  plan.value = null
  result.value = null
  coverage.value = null
  confirmed.value = false
  appliedItems.value = []
  resumeOffset.value = 0
  stale.value = false
  error.value = ''
}
function clearInput() {
  ++generation
  fileName.value = ''
  sourceText.value = ''
  destinationCompanyId.value = 0
  cutoff.value = ''
  resetOutcome()
}
function planInputChanged() {
  if (busy.value) return
  ++generation
  resetOutcome()
}
watch([destinationCompanyId, cutoff, activeId], planInputChanged)
function switchStep(kind) {
  // Navigation while a request is pending would invalidate its generation
  // and leave busy=true forever in the abandoned completion handler.
  if (busy.value || !kinds.some(item => item.id === kind)) return
  clearInput()
  step.value = kind
}
async function pickFile(event) {
  const file = event.target.files?.[0]
  if (event.target) event.target.value = ''
  if (!file || busy.value) return
  const token = ++generation
  resetOutcome()
  if (file.size > selected.value.size) {
    error.value = t('librefinance', 'The file exceeds the limit for this import type.')
    return
  }
  try {
    const text = await file.text()
    if (token !== generation) return
    sourceText.value = text
    fileName.value = file.name
  } catch {
    if (token === generation) error.value = t('librefinance', 'Failed to read the selected file.')
  }
}
async function review() {
  if (!sourceText.value.trim() || busy.value) return
  const token = ++generation
  busy.value = true
  resetOutcome()
  try {
    const body = step.value === 'inventory'
      ? { inventoryJson: sourceText.value }
      : { exportJson: sourceText.value }
    const data = await financeApi('librefinance', activeId.value,
      selected.value.preview, 'POST', body)
    if (token !== generation) return
    if (step.value === 'catalog') {
      // The read-only mapping plan binds destination, cutoff and source hash.
      const planned = await financeApi('librefinance', activeId.value,
        '/mapping-plan', 'POST', {
          exportJson: sourceText.value,
          cutoff: cutoff.value,
          destinationCompanyId: Number(destinationCompanyId.value) || 0,
          sourceHash: data.previewHash,
        })
      if (token !== generation) return
      plan.value = planned
    }
    preview.value = data
  } catch (cause) {
    if (token === generation) error.value = financeError(cause)
  } finally {
    if (token === generation) busy.value = false
  }
}
// The destination-bound plan is authoritative for the catalog step; the
// unbound preview can report an unmapped company as blocked in an occupied workspace.
const readyForStep = computed(() => !!preview.value && (isInventory.value
  || (step.value === 'catalog' ? plan.value?.ready === true : !!preview.value.ready)))
const canApply = computed(() => readyForStep.value && !isInventory.value && confirmed.value
  && !!selected.value.apply)
const destinationSearch = ref('')
const searchResults = ref([])
const searching = ref(false)
const searchRequest = latestRequest()
const destinationOptions = computed(() => {
  const seen = new Set()
  const list = []
  for (const row of [...(companies?.value || []), ...searchResults.value]) {
    if (seen.has(Number(row.id))) continue
    seen.add(Number(row.id))
    list.push(row)
  }
  return list
})
function stopDestinationSearch() {
  searchRequest.stop()
  searching.value = false
}
function clearDestinationSearch() {
  stopDestinationSearch()
  destinationSearch.value = ''
  searchResults.value = []
}
// Search results belong to one workspace; never offer them in another.
watch(activeId, clearDestinationSearch)
async function searchDestination(value) {
  destinationSearch.value = value
  stopDestinationSearch()
  const space = activeId.value
  if (!value) { searchResults.value = []; return }
  const signal = searchRequest.start()
  searching.value = true
  try {
    const query = new URLSearchParams({ search: value }).toString()
    const data = await financeRead('librefinance', space, '/companies?' + query, signal)
    if (!signal.aborted && space === activeId.value) searchResults.value = data.companies || []
  } catch {
    if (!signal.aborted) searchResults.value = []
  } finally {
    if (!signal.aborted) searching.value = false
  }
}
onBeforeUnmount(() => searchRequest.stop())
async function refreshAfterApply(token, origin) {
  if (step.value === 'catalog') {
    try {
      // Catalog imports update accounts, contacts, companies and categories.
      // Keep the import page mounted so the success evidence remains visible.
      await workspace.refreshCurrent({ preserveView: true })
    } catch (refreshFailure) {
      if (token === generation) error.value =
        t('librefinance', 'Batch imported; failed to refresh the interface records: {error}', { error: financeError(refreshFailure) }, { escape: false, sanitize: false })
    }
    if (token !== generation) return
  }
  const route = step.value === 'catalog' ? '/coverage'
    : step.value === 'movements' ? '/movement-coverage' : '/transfer-coverage'
  try {
    const query = '?sourceSystem=' + encodeURIComponent(origin.system)
      + '&sourceCompanyId=' + encodeURIComponent(origin.companyId)
    const report = await financeApi('librefinance', activeId.value,
      route + query)
    if (token === generation) coverage.value = report
  } catch (cause) {
    if (token === generation) error.value =
      t('librefinance', 'Import completed, but coverage could not be retrieved: {error}', { error: financeError(cause) }, { escape: false, sanitize: false })
  }
}
async function apply() {
  if (!canApply.value || busy.value) return
  const token = ++generation
  busy.value = true
  error.value = ''
  stale.value = false
  const origin = preview.value.source
  try {
    let response
    if (step.value === 'catalog') {
      // Resumable bounded batches bound to the exact plan; replay is idempotent.
      let created = result.value?.created || 0
      let skipped = result.value?.skipped || 0
      let replayed = result.value?.replayed || 0
      do {
        response = await financeApi('librefinance', activeId.value,
          selected.value.apply, 'POST', {
            exportJson: sourceText.value,
            previewHash: preview.value.previewHash,
            planHash: plan.value.planHash,
            destinationCompanyId: Number(destinationCompanyId.value) || 0,
            cutoff: cutoff.value,
            confirmed: true,
            limit: BATCH,
            offset: resumeOffset.value,
          })
        if (token !== generation) return
        created += response.created || 0
        skipped += response.skipped || 0
        replayed += response.replayed || 0
        appliedItems.value = [...appliedItems.value, ...(response.items || [])]
        resumeOffset.value = response.complete ? 0 : Number(response.nextOffset) || 0
        result.value = { ...response, created, skipped, replayed }
      } while (!response.complete)
    } else {
      response = await financeApi('librefinance', activeId.value,
        selected.value.apply, 'POST', {
          exportJson: sourceText.value,
          previewHash: preview.value.previewHash,
          confirmed: true,
        })
      if (token !== generation) return
      result.value = response
    }
    preview.value = null
    plan.value = null
    confirmed.value = false
    sourceText.value = ''
    fileName.value = ''
    await refreshAfterApply(token, response.source || origin)
  } catch (cause) {
    if (token !== generation) return
    error.value = financeError(cause)
    const committed = step.value === 'catalog' && appliedItems.value.length > 0
    if (cause?.response?.status === 409) {
      // File, plan or destination changed: confirmation and old results are void.
      const message = error.value
      resetOutcome()
      stale.value = true
      error.value = message
    }
    if (committed) {
      // Earlier batches are committed: refresh shared records, keep resume state.
      try { await workspace.refreshCurrent({ preserveView: true }) } catch { /* the apply error stays visible */ }
    }
  } finally {
    if (token === generation) busy.value = false
  }
}
function changed(text) {
  if (busy.value) return
  ++generation
  sourceText.value = text
  resetOutcome()
  fileName.value = ''
}
function openCatalog(view) {
  navigate(view)
}
const destinationName = computed(() => {
  const id = Number(destinationCompanyId.value)
  const found = (companies?.value || []).find(row => Number(row.id) === id)
  return found ? (found.legal_name || found.name || ('#' + id)) : ''
})
// Absent is unknown, never zero; only an explicit 0 is a verified empty state.
function countLabel(value) {
  if (value === undefined || value === null || value === '') return t('librefinance', 'Unknown')
  if (Number(value) === 0) return t('librefinance', 'Verified empty')
  return t('librefinance', 'Observed: {count}', { count: value }, { escape: false, sanitize: false })
}
const planConflicts = computed(() => (plan.value?.records || [])
  .filter(row => row.state === 'conflict' || row.state === 'missing_relation'
    // A bill or sales invoice with missing, unknown, paid or contradictory status evidence is reviewed, never settled.
    || ((row.kind === 'bill' || row.kind === 'salesInvoice') && row.state === 'unavailable')))
const planHasBills = computed(() => (plan.value?.records || []).some(row => row.kind === 'bill'))
const planHasSalesInvoices = computed(() => (plan.value?.records || []).some(row => row.kind === 'salesInvoice'))
const isInventory = computed(() => step.value === 'inventory')
const rows = computed(() => isInventory.value
  ? preview.value?.resources || []
  : preview.value?.records || [])
const count = computed(() => isInventory.value
  ? preview.value?.summary || {}
  : preview.value?.counts || {})
onBeforeUnmount(() => { ++generation })

// Registered migration source providers (read-only contract). Unavailable,
// disabled, incompatible, unauthorized, duplicate and invalid providers are
// shown with their reason but can never be selected. The bounded preview
// writes nothing, never uses the network or credentials, and posts nothing.
const providerStatusLabels = {
  available: t('librefinance', 'Available'),
  disabled: t('librefinance', 'Disabled'),
  incompatible: t('librefinance', 'Incompatible'),
  unauthorized: t('librefinance', 'Not authorized'),
  duplicate: t('librefinance', 'Duplicate'),
  invalid: t('librefinance', 'Invalid'),
}
const providerReasonLabels = {
  ready: t('librefinance', 'Ready for a read-only preview'),
  app_disabled: t('librefinance', 'The owning app is not enabled'),
  module_disabled: t('librefinance', 'A required module is disabled in this workspace'),
  capability_not_authorized: t('librefinance', 'A required module is not authorized for you'),
  contract_version_unsupported: t('librefinance', 'Unsupported contract version'),
  duplicate_source_id: t('librefinance', 'Another provider uses the same source ID'),
}
const providers = ref([])
const providerId = ref('')
const providerFormat = ref('')
const providerBundle = ref('')
const providerPreview = ref(null)
const providerError = ref('')
const providerBusy = ref(false)
let providerGeneration = 0
const selectedProvider = computed(() =>
  providers.value.find(row => row.id === providerId.value && row.selectable) || null)
const previewResources = computed(() => {
  const data = providerPreview.value
  if (!data) return []
  return data.inventory.map(entry => ({
    workspaceId: entry.workspaceId,
    rows: Object.entries(entry.resources)
      .filter(([name]) => data.capabilities[name] === 'supported')
      .map(([name, value]) => ({ name, ...value })),
  }))
})
function providerReason(row) {
  return providerReasonLabels[row.reason] || t('librefinance', 'Invalid provider descriptor')
}
function providerOptionLabel(row) {
  return row.id + ' — ' + (providerStatusLabels[row.status] || providerStatusLabels.invalid)
}
function resetProviderPreview() {
  ++providerGeneration
  providerPreview.value = null
  providerError.value = ''
  providerBusy.value = false
}
function chooseProvider(id) {
  resetProviderPreview()
  const row = providers.value.find(item => item.id === id && item.selectable)
  providerId.value = row ? row.id : ''
  providerFormat.value = row?.formats?.[0]?.id || ''
}
async function loadProviders() {
  resetProviderPreview()
  providers.value = []
  providerId.value = ''
  providerFormat.value = ''
  if (!activeId.value) return
  const token = providerGeneration
  try {
    const data = await financeApi('librefinance', activeId.value, '/import-sources')
    if (token === providerGeneration) providers.value = data.providers || []
  } catch (cause) {
    if (token === providerGeneration) providerError.value = financeError(cause)
  }
}
watch(activeId, loadProviders, { immediate: true })
// Source-instance binding: an explicit confirmation tied to inspected bundle
// evidence. It writes only the binding; legacy records are never re-attributed.
const bindingBundle = ref('')
const bindingEvidence = ref(null)
const bindingCompany = ref('')
const bindingConfirmed = ref(false)
const bindingResult = ref(null)
const bindingError = ref('')
const bindingBusy = ref(false)
let bindingGeneration = 0
function resetBinding() {
  ++bindingGeneration
  bindingEvidence.value = null
  bindingCompany.value = ''
  bindingConfirmed.value = false
  bindingResult.value = null
  bindingError.value = ''
  bindingBusy.value = false
}
watch(activeId, resetBinding)
// The acknowledgement is tied to the selected company: switching clears it.
watch(bindingCompany, () => {
  bindingConfirmed.value = false
  bindingResult.value = null
  bindingError.value = ''
})
async function inspectBinding() {
  if (!bindingBundle.value.trim() || bindingBusy.value) return
  const token = ++bindingGeneration
  bindingEvidence.value = null
  bindingResult.value = null
  bindingConfirmed.value = false
  bindingError.value = ''
  try {
    const evidence = await inspectBindingEvidence(bindingBundle.value)
    if (token !== bindingGeneration) return
    bindingEvidence.value = evidence
    bindingCompany.value = evidence.companies.length === 1 ? evidence.companies[0] : ''
  } catch (cause) {
    if (token === bindingGeneration) bindingError.value = financeError(cause)
  }
}
function bindingInputChanged() {
  if (bindingBusy.value) return
  resetBinding()
}
function bindingErrorMessage(cause) {
  const code = cause?.response?.data?.error
  if (code === 'source_binding_conflict') {
    return t('librefinance', 'Another source instance is already confirmed for this company. The binding was not changed.')
  }
  if (code === 'source_binding_stale') {
    return t('librefinance', 'The binding changed since it was inspected. Inspect it again before confirming.')
  }
  if (code === 'source_binding_evidence_mismatch' || code === 'source_binding_company_not_in_evidence') {
    return t('librefinance', 'The confirmation does not match the inspected bundle evidence.')
  }
  return financeError(cause)
}
async function confirmBinding() {
  if (!bindingEvidence.value || !bindingCompany.value || !bindingConfirmed.value || bindingBusy.value) return
  const token = ++bindingGeneration
  bindingBusy.value = true
  bindingError.value = ''
  try {
    const data = await confirmSourceBinding(activeId.value, {
      bundleJson: bindingBundle.value,
      sourceCompanyId: bindingCompany.value,
      evidenceDigest: bindingEvidence.value.evidenceDigest,
      expectedRevision: 0,
    })
    if (token === bindingGeneration) bindingResult.value = data
  } catch (cause) {
    if (token === bindingGeneration) bindingError.value = bindingErrorMessage(cause)
  } finally {
    if (token === bindingGeneration) bindingBusy.value = false
  }
}
async function previewProvider() {
  const provider = selectedProvider.value
  if (!provider || !providerFormat.value || !providerBundle.value.trim() || providerBusy.value) return
  const token = ++providerGeneration
  providerBusy.value = true
  providerPreview.value = null
  providerError.value = ''
  try {
    const data = await previewImportSource(activeId.value, provider.id, {
      format: providerFormat.value, bundleJson: providerBundle.value, pageSize: 50, maxPages: 20,
    })
    if (token === providerGeneration) providerPreview.value = data
  } catch (cause) {
    if (token === providerGeneration) providerError.value = financeError(cause)
  } finally {
    if (token === providerGeneration) providerBusy.value = false
  }
}
// Neutral bundle (#369): explicit source workspace and destination, a coverage
// review of every unavailable/unsupported item, then per-batch plan and confirmed
// apply. Every call re-sends the bundle: the server recomputes batches and hashes, so
// a changed bundle, mapping or workspace invalidates the confirmation (stale).
const neutralBundle = ref('')
const neutralEvidence = ref(null)
const neutralWorkspace = ref('')
const neutralReview = ref(null)
const neutralConfirmed = ref(false)
const neutralProgress = ref([])
const neutralDone = ref(false)
const neutralError = ref('')
const neutralBusy = ref(false)
// Financial effects (#401): read-only plan, then a separately confirmed, hash-bound apply.
const effectsPlan = ref(null)
const effectsConfirmed = ref(false)
const effectsResult = ref(null)
// Application-time unresolved records (missing destination targets) across every effect kind.
const effectsUnresolved = computed(() => {
  const result = effectsResult.value?.result
  if (!result) return []
  return ['movements', 'transfers', 'settlements', 'reconciliations'].flatMap(kind =>
    (result[kind]?.unresolved || []).map(item => ({ kind, sourceId: item.sourceId, reason: item.reason })))
})
function clearEffects() {
  effectsPlan.value = null
  effectsConfirmed.value = false
  effectsResult.value = null
}
let neutralGeneration = 0
// Leaving the view stops later neutral requests; a request already sent is not cancelled.
onBeforeUnmount(() => { ++neutralGeneration })
function resetNeutral(keepBundle = true) {
  ++neutralGeneration
  clearEffects()
  neutralEvidence.value = null
  neutralReview.value = null
  neutralConfirmed.value = false
  neutralProgress.value = []
  neutralDone.value = false
  neutralError.value = ''
  neutralBusy.value = false
  if (!keepBundle) neutralBundle.value = ''
}
watch(activeId, () => { resetNeutral(); neutralWorkspace.value = '' })
watch(neutralWorkspace, () => {
  if (neutralBusy.value) return
  ++neutralGeneration
  clearEffects()
  neutralReview.value = null
  neutralConfirmed.value = false
  neutralProgress.value = []
  neutralDone.value = false
  neutralError.value = ''
})
function neutralBundleChanged() {
  if (neutralBusy.value) return
  resetNeutral()
  neutralWorkspace.value = ''
}
// Staged capture effects: one retained capture, one resource and one cursor page at a time.
// Retained captures are not listed here (listing needs audit.read), so the operator enters a known
// capture identifier. The server recomputes every hash; changing the capture, resource, cursor or
// workspace discards the review, the plan and the confirmation. Nothing is applied automatically.
const stagedCaptureId = ref('')
const stagedResource = ref('movements')
const stagedAfter = ref(0)
const stagedReview = ref(null)
const stagedPlan = ref(null)
const stagedConfirmed = ref(false)
const stagedResult = ref(null)
const stagedError = ref('')
const stagedBusy = ref(false)
let stagedGeneration = 0
const stagedCaptureValid = computed(() => /^[a-f0-9]{32}$/.test(stagedCaptureId.value.trim()))
onBeforeUnmount(() => { ++stagedGeneration })
function resetStaged({ keepCursor = false } = {}) {
  ++stagedGeneration
  stagedReview.value = null
  stagedPlan.value = null
  stagedConfirmed.value = false
  stagedResult.value = null
  stagedError.value = ''
  stagedBusy.value = false
  if (!keepCursor) stagedAfter.value = 0
}
watch([stagedCaptureId, stagedResource], () => resetStaged())
watch(activeId, () => { stagedCaptureId.value = ''; resetStaged() })
watch(stagedConfirmed, () => { stagedError.value = '' })
function stagedMessage(cause) {
  const code = cause?.response?.data?.error
  const known = {
    capture_not_found: t('librefinance', 'No capture with this identifier was found in this workspace for your account.'),
    capture_retention_required: t('librefinance', 'The capture must be retained before its effects can be applied. Nothing was applied.'),
    import_mapping_stale: t('librefinance', 'The capture, mapping or destination changed. The confirmation was cleared; review again.'),
    source_binding_required: t('librefinance', 'Confirm the source instance of this company before applying its staged effects.'),
    source_binding_conflict: t('librefinance', 'Another source instance is confirmed for this company. Nothing was applied.'),
    capture_mapping_resource_unsupported: t('librefinance', 'Only movements and transfer legs can be reviewed here.'),
    capture_mapping_resource_unavailable: t('librefinance', 'This capture does not declare the selected resource.'),
    import_confirmation_required: t('librefinance', 'Confirm the reviewed effects before applying.'),
    permission_denied: t('librefinance', 'Your account lacks the import permission needed for this step.'),
  }
  return known[code] || financeError(cause)
}
async function stagedLoadReview(after = 0) {
  if (!stagedCaptureValid.value || stagedBusy.value) return
  const token = ++stagedGeneration
  stagedReview.value = null
  stagedPlan.value = null
  stagedConfirmed.value = false
  stagedResult.value = null
  stagedError.value = ''
  stagedBusy.value = true
  try {
    const data = await stagedEffectsReview(activeId.value, {
      captureId: stagedCaptureId.value.trim(), resource: stagedResource.value, after,
    })
    if (token !== stagedGeneration) return
    stagedAfter.value = after
    stagedReview.value = data
  } catch (cause) {
    if (token === stagedGeneration) stagedError.value = stagedMessage(cause)
  } finally {
    if (token === stagedGeneration) stagedBusy.value = false
  }
}
async function stagedLoadPlan() {
  const review = stagedReview.value
  if (!review || stagedBusy.value) return
  const token = ++stagedGeneration
  stagedBusy.value = true
  stagedError.value = ''
  stagedConfirmed.value = false
  stagedPlan.value = null
  try {
    const data = await stagedEffectsPlan(activeId.value, {
      captureId: review.captureId, resource: review.resource, after: review.after, mappingHash: review.mappingHash,
    })
    if (token === stagedGeneration) {
      stagedResult.value = null
      stagedPlan.value = data
    }
  } catch (cause) {
    if (token === stagedGeneration) stagedError.value = stagedMessage(cause)
  } finally {
    if (token === stagedGeneration) stagedBusy.value = false
  }
}
async function stagedRun() {
  const review = stagedReview.value
  const planned = stagedPlan.value
  if (!review || !planned?.plan?.ready || !stagedConfirmed.value || stagedBusy.value) return
  const token = ++stagedGeneration
  stagedBusy.value = true
  stagedError.value = ''
  try {
    const data = await stagedEffectsApply(activeId.value, {
      captureId: review.captureId, resource: review.resource, after: review.after,
      mappingHash: review.mappingHash, effectsHash: planned.plan.effectsHash,
    })
    if (token === stagedGeneration) {
      stagedResult.value = data
      stagedConfirmed.value = false
    }
  } catch (cause) {
    if (token === stagedGeneration) {
      stagedConfirmed.value = false
      stagedError.value = stagedMessage(cause)
      if (cause?.response?.data?.error === 'import_mapping_stale') {
        stagedReview.value = null
        stagedPlan.value = null
      }
    }
  } finally {
    if (token === stagedGeneration) stagedBusy.value = false
  }
}
const stagedUnresolvedApplied = computed(() => {
  const result = stagedResult.value?.result
  if (!result) return []
  return ['movements', 'transfers', 'ledger'].flatMap(kind =>
    (result[kind]?.unresolved || []).map(item => ({ kind, sourceId: item.sourceId, reason: item.reason })))
})
// Opening balances of the imported bank accounts (cash basis), after the history is applied.
const openingSourceCompany = ref('')
const openingSourceSystem = ref('akaunting')
const openingEquityId = ref('')
const openingAccounts = ref([])
const openingConfirmed = ref(false)
const openingResult = ref(null)
const openingError = ref('')
const openingBusy = ref(false)
watch(activeId, () => {
  openingAccounts.value = []
  openingEquityId.value = ''
  openingResult.value = null
  openingError.value = ''
  openingConfirmed.value = false
})
// A consent given for one company, system or equity account never carries over to another.
watch([openingEquityId, openingSourceCompany, openingSourceSystem], () => { openingConfirmed.value = false })
async function openingLoadAccounts() {
  if (openingBusy.value) return
  openingBusy.value = true
  openingError.value = ''
  try {
    const data = await financeApi('librefinance', activeId.value, '/accounts', 'GET')
    openingAccounts.value = (data.accounts || []).filter(account => account.class === 'equity'
      && account.active !== false && (account.kind || 'leaf') === 'leaf')
  } catch (cause) {
    openingError.value = financeError(cause)
  } finally {
    openingBusy.value = false
  }
}
async function openingRun() {
  if (openingBusy.value || !openingConfirmed.value || !openingEquityId.value || !openingSourceCompany.value.trim()) return
  openingBusy.value = true
  openingError.value = ''
  openingResult.value = null
  try {
    openingResult.value = await postImportOpeningBalances(activeId.value, {
      sourceCompanyId: openingSourceCompany.value.trim(), sourceSystem: openingSourceSystem.value,
      equityAccountId: openingEquityId.value,
    })
  } catch (cause) {
    openingError.value = financeError(cause)
  } finally {
    openingConfirmed.value = false
    openingBusy.value = false
  }
}
async function neutralInspect() {
  if (!neutralBundle.value.trim() || neutralBusy.value) return
  resetNeutral()
  const token = neutralGeneration
  try {
    const evidence = await inspectBindingEvidence(neutralBundle.value)
    if (token !== neutralGeneration) return
    neutralEvidence.value = evidence
    neutralWorkspace.value = evidence.companies.length === 1 ? evidence.companies[0] : ''
  } catch (cause) {
    if (token === neutralGeneration) neutralError.value = financeError(cause)
  }
}
function neutralMessage(cause) {
  const code = cause?.response?.data?.error
  if (code === 'import_mapping_stale') {
    return t('librefinance', 'The bundle, mapping, source workspace or destination changed. The confirmation was cleared; review again.')
  }
  if (code === 'source_binding_required') {
    return t('librefinance', 'Confirm the source instance of this company before importing its neutral bundle.')
  }
  if (code === 'source_binding_conflict') {
    return t('librefinance', 'Another source instance is confirmed for this company. Nothing was imported.')
  }
  return financeError(cause)
}
async function neutralRun() {
  if (!neutralBundle.value.trim() || !neutralWorkspace.value || neutralBusy.value) return
  const token = ++neutralGeneration
  neutralReview.value = null
  neutralDiagnosticOffset.value = 0
  neutralConfirmed.value = false
  neutralProgress.value = []
  neutralDone.value = false
  neutralError.value = ''
  neutralBusy.value = true
  try {
    const data = await neutralImportReview(activeId.value, {
      bundleJson: neutralBundle.value, sourceWorkspaceId: neutralWorkspace.value,
    })
    if (token !== neutralGeneration) return
    neutralReview.value = data
    neutralProgress.value = data.batches.map(batch => ({ index: batch.index, state: 'pending', offset: 0, total: batch.records }))
  } catch (cause) {
    if (token === neutralGeneration) neutralError.value = neutralMessage(cause)
  } finally {
    if (token === neutralGeneration) neutralBusy.value = false
  }
}
async function effectsLoadPlan() {
  const review = neutralReview.value
  if (!review || neutralBusy.value) return
  const token = ++neutralGeneration
  neutralBusy.value = true
  neutralError.value = ''
  clearEffects()
  try {
    const data = await neutralEffectsPlan(activeId.value, {
      bundleJson: neutralBundle.value, sourceWorkspaceId: neutralWorkspace.value,
      mappingHash: review.mappingHash,
    })
    if (token === neutralGeneration) effectsPlan.value = data
  } catch (cause) {
    if (token === neutralGeneration) neutralError.value = neutralMessage(cause)
  } finally {
    if (token === neutralGeneration) neutralBusy.value = false
  }
}
async function effectsRun() {
  const review = neutralReview.value
  const plan = effectsPlan.value
  if (!review || !plan?.effects || !effectsConfirmed.value || neutralBusy.value) return
  const token = ++neutralGeneration
  neutralBusy.value = true
  neutralError.value = ''
  try {
    const data = await neutralEffectsApply(activeId.value, {
      bundleJson: neutralBundle.value, sourceWorkspaceId: neutralWorkspace.value,
      mappingHash: review.mappingHash, effectsHash: plan.effectsHash,
    })
    if (token === neutralGeneration) {
      effectsResult.value = data
      effectsConfirmed.value = false
    }
  } catch (cause) {
    if (token === neutralGeneration) {
      neutralError.value = neutralMessage(cause)
      effectsConfirmed.value = false
    }
  } finally {
    if (token === neutralGeneration) neutralBusy.value = false
  }
}
const NEUTRAL_DIAGNOSTIC_PAGE = 2000
const neutralDiagnosticOffset = ref(0)
async function neutralDiagnosticsPage(offset) {
  if (!neutralReview.value || neutralBusy.value || offset < 0) return
  const token = neutralGeneration
  neutralBusy.value = true
  try {
    const data = await neutralImportReview(activeId.value, {
      bundleJson: neutralBundle.value, sourceWorkspaceId: neutralWorkspace.value, diagnosticOffset: offset,
    })
    if (token !== neutralGeneration || !neutralReview.value) return
    // Only the diagnostics page changes; confirmation, batches and progress stay.
    neutralReview.value = {
      ...neutralReview.value,
      diagnostics: data.diagnostics,
      diagnosticTotal: data.diagnosticTotal,
      diagnosticsTruncated: data.diagnosticsTruncated,
    }
    neutralDiagnosticOffset.value = offset
  } catch (cause) {
    if (token === neutralGeneration) neutralError.value = neutralMessage(cause)
  } finally {
    if (token === neutralGeneration) neutralBusy.value = false
  }
}
// Resumable: every batch is re-planned from the recomputed source. A batch whose
// records are all already mapped is shown as applied and skipped; an interrupted
// run is resumed by running again (the server replays idempotently by source identity).
async function neutralApplyAll() {
  const review = neutralReview.value
  if (!review || !neutralConfirmed.value || neutralBusy.value) return
  const token = ++neutralGeneration
  neutralBusy.value = true
  neutralError.value = ''
  const common = () => ({
    bundleJson: neutralBundle.value, sourceWorkspaceId: neutralWorkspace.value,
    mappingHash: review.mappingHash,
  })
  let committed = false
  try {
    for (const batch of review.batches) {
      const row = neutralProgress.value.find(item => item.index === batch.index)
      if (row.state === 'applied') continue
      const planned = await neutralImportPlan(activeId.value, { ...common(), batchIndex: batch.index })
      if (token !== neutralGeneration) return
      const counts = planned.plan.counts
      if (planned.plan.total > 0 && counts.mapped === planned.plan.total) {
        row.state = 'applied'
        row.offset = planned.plan.total
        continue
      }
      row.conflicts = []
      if (!planned.plan.ready) {
        row.state = 'blocked'
        // Each blocked record stays individually visible with its plan reason.
        row.conflicts = (planned.plan.records || [])
          .filter(item => item.reasons?.length)
          .map(item => ({ kind: item.kind, sourceId: item.sourceId, reasons: item.reasons }))
        neutralError.value = t('librefinance', 'Batch {number} has conflicts or missing relations and was not applied. Resolve them and run again.', { number: batch.index + 1 })
        return
      }
      let offset = row.offset
      for (;;) {
        row.state = 'applying'
        const applied = await neutralImportApply(activeId.value, {
          ...common(), batchIndex: batch.index, planHash: planned.plan.planHash, limit: 25, offset,
        })
        if (applied.created > 0) committed = true
        if (token !== neutralGeneration) return
        offset = applied.complete ? applied.total : applied.nextOffset
        row.offset = offset
        if (applied.complete) break
      }
      row.state = 'applied'
    }
    neutralDone.value = true
    neutralConfirmed.value = false
  } catch (cause) {
    if (token === neutralGeneration) {
      const row = neutralProgress.value.find(item => item.state === 'applying')
      if (row) row.state = 'interrupted'
      neutralError.value = neutralMessage(cause)
      if (cause?.response?.data?.error === 'import_mapping_stale') {
        neutralReview.value = null
        neutralProgress.value = []
        neutralConfirmed.value = false
      }
    }
  } finally {
    // Accounts, contacts and other shared records may have been committed, even when a
    // later step failed: refresh the workspace lists and keep the result visible.
    if (committed) {
      try {
        await workspace.refreshCurrent({ preserveView: true })
      } catch (refreshFailure) {
        if (token === neutralGeneration) neutralError.value =
          t('librefinance', 'Batch imported; failed to refresh the interface records: {error}', { error: financeError(refreshFailure) }, { escape: false, sanitize: false })
      }
    }
    if (token === neutralGeneration) neutralBusy.value = false
  }
}
function neutralStateLabel(state) {
  return {
    pending: t('librefinance', 'Pending'), applying: t('librefinance', 'Applying'),
    applied: t('librefinance', 'Applied'), blocked: t('librefinance', 'Blocked'),
    interrupted: t('librefinance', 'Interrupted; run again to resume'),
  }[state] || state
}
</script>
<template>
  <div class="lf-view">
    <LfPageHeader :title="t('librefinance', 'Migration and review')" :eyebrow="t('librefinance', 'SETTINGS / DATA')"
      :description="t('librefinance', 'Import in stages and compare the source with records stored in Nextcloud.')">
      <template #actions><NcButton variant="secondary" @click="backToSettings">{{ t('librefinance', 'Back to features') }}</NcButton></template>
    </LfPageHeader>
    <NcNoteCard type="warning">
      {{ t('librefinance', 'Only import normalized data from authorized companies and review each preview before confirming. Source balances are kept for reference; no import posts journal entries automatically.') }}
    </NcNoteCard>
    <nav :aria-label="t('librefinance', 'Migration workflows')">
      <ol class="lf-import-progress" style="list-style:none;padding:0;margin:0">
        <li v-for="item in kinds" :key="item.id">
          <NcButton :variant="step===item.id?'primary':'tertiary'"
            :aria-current="step===item.id?'step':undefined"
            :pressed="step===item.id" :disabled="busy" @click="switchStep(item.id)">
            {{item.title}}
          </NcButton>
        </li>
      </ol>
    </nav>
    <NcNoteCard v-if="error" type="error" role="alert">{{error}}</NcNoteCard>
    <section class="lf-surface" data-testid="lf-source-providers">
      <div class="lf-section-heading">
        <div><h2>{{ t('librefinance', 'Source providers') }}</h2>
          <p>{{ t('librefinance', 'Providers registered by installed apps. The preview is read-only, bounded, and uses no network, credentials or automatic posting.') }}</p></div>
        <span class="lf-state">{{ t('librefinance', 'Read-only') }}</span>
      </div>
      <NcNoteCard v-if="providerError" type="error" role="alert">{{providerError}}</NcNoteCard>
      <ul class="lf-muted" data-testid="lf-source-provider-list">
        <li v-for="row in providers" :key="row.id + ':' + row.appId" :data-status="row.status">
          <strong>{{row.id}}</strong> · {{providerStatusLabels[row.status] || providerStatusLabels.invalid}}
          — {{providerReason(row)}}
        </li>
      </ul>
      <div class="lf-import-actions">
        <label class="lf-field">
          <span>{{ t('librefinance', 'Source provider') }}</span>
          <select class="lf-select" :value="providerId" :disabled="providerBusy || !providers.length"
            data-testid="lf-source-provider" @change="chooseProvider($event.target.value)">
            <option value="">{{ t('librefinance', 'Select a provider') }}</option>
            <option v-for="row in providers" :key="row.id + ':' + row.appId" :value="row.id"
              :disabled="!row.selectable">{{providerOptionLabel(row)}}</option>
          </select>
        </label>
        <label class="lf-field">
          <span>{{ t('librefinance', 'Source format') }}</span>
          <select v-model="providerFormat" class="lf-select" :disabled="providerBusy || !selectedProvider"
            data-testid="lf-source-format" @change="resetProviderPreview">
            <option v-for="format in selectedProvider?.formats || []" :key="format.id" :value="format.id">{{format.id}}</option>
          </select>
        </label>
      </div>
      <NcTextArea v-model="providerBundle" :label="t('librefinance', 'Exported source bundle (JSON)')"
        :disabled="providerBusy || !selectedProvider" @update:model-value="resetProviderPreview" />
      <div class="lf-form-actions">
        <NcButton variant="secondary" data-testid="lf-source-preview"
          :disabled="providerBusy || !selectedProvider || !providerFormat || !providerBundle.trim()"
          @click="previewProvider">{{ t('librefinance', 'Preview source (read-only)') }}</NcButton>
      </div>
      <div v-if="providerPreview" data-testid="lf-source-preview-result">
        <p class="lf-muted">
          {{ t('librefinance', 'Source: {system} {version} · cutoff {cutoff}', { system: providerPreview.sourceSystem, version: providerPreview.sourceVersion, cutoff: providerPreview.cutoff }, { escape: false, sanitize: false }) }}
          · {{providerPreview.complete ? t('librefinance', 'Complete inventory') : t('librefinance', 'Incomplete inventory')}}
        </p>
        <div v-for="entry in previewResources" :key="entry.workspaceId">
          <h3>{{entry.workspaceId}}</h3>
          <table class="lf-table">
            <thead><tr><th>{{ t('librefinance', 'Resource') }}</th><th>{{ t('librefinance', 'Status') }}</th><th>{{ t('librefinance', 'Records') }}</th></tr></thead>
            <tbody>
              <tr v-for="item in entry.rows" :key="item.name">
                <td>{{item.name}}</td><td>{{item.status}}</td><td>{{countLabel(item.count)}}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </section>
    <section class="lf-surface" data-testid="lf-source-binding" aria-labelledby="lf-source-binding-title">
      <div class="lf-section-heading">
        <div><h2 id="lf-source-binding-title">{{ t('librefinance', 'Source instance binding') }}</h2>
          <p>{{ t('librefinance', 'Historical mappings record the source system and company but not the instance. Confirm which inspected source instance owns a company so the historical preview can resolve its mappings. Confirming attributes every existing mapping of that company in this workspace to the instance, without checking where those mappings came from, and this cannot be rewritten later. All later imports into a bound company must come from the bound instance. Nothing is posted.') }}</p></div>
      </div>
      <NcNoteCard v-if="bindingError" type="error" role="alert">{{bindingError}}</NcNoteCard>
      <NcTextArea v-model="bindingBundle" :label="t('librefinance', 'Inspected source bundle (JSON)')"
        :disabled="bindingBusy" @update:model-value="bindingInputChanged" />
      <div class="lf-form-actions">
        <NcButton variant="secondary" data-testid="lf-binding-inspect"
          :disabled="bindingBusy || !bindingBundle.trim()" @click="inspectBinding">
          {{ t('librefinance', 'Inspect source evidence') }}
        </NcButton>
      </div>
      <div v-if="bindingEvidence" data-testid="lf-binding-evidence">
        <ul class="lf-muted">
          <li>{{ t('librefinance', 'Source system: {system}', { system: bindingEvidence.system }, { escape: false, sanitize: false }) }}</li>
          <li>{{ t('librefinance', 'Source instance: {instance}', { instance: bindingEvidence.instanceId }, { escape: false, sanitize: false }) }}</li>
          <li>{{ t('librefinance', 'Evidence digest: {digest}', { digest: bindingEvidence.evidenceDigest }, { escape: false, sanitize: false }) }}</li>
        </ul>
        <label class="lf-field">
          <span>{{ t('librefinance', 'Source company') }}</span>
          <select v-model="bindingCompany" class="lf-select" :disabled="bindingBusy" data-testid="lf-binding-company">
            <option value="">{{ t('librefinance', 'Select a source company') }}</option>
            <option v-for="company in bindingEvidence.companies" :key="company" :value="company">{{company}}</option>
          </select>
        </label>
        <NcCheckboxRadioSwitch v-model="bindingConfirmed" type="checkbox" :disabled="bindingBusy">
          {{ t('librefinance', 'I have verified that every existing mapping of the selected company in this workspace came from this source instance, and I understand this attribution is irreversible.') }}
        </NcCheckboxRadioSwitch>
        <div class="lf-form-actions">
          <NcButton variant="primary" data-testid="lf-binding-confirm"
            :disabled="bindingBusy || !bindingCompany || !bindingConfirmed" @click="confirmBinding">
            {{ t('librefinance', 'Confirm source instance') }}
          </NcButton>
        </div>
      </div>
      <NcNoteCard v-if="bindingResult" type="success" role="status" data-testid="lf-binding-result">
        {{ t('librefinance', 'Source instance confirmed (revision {revision}). No record, journal entry or payment was created.', { revision: bindingResult.revision }, { escape: false, sanitize: false }) }}
      </NcNoteCard>
    </section>
    <section class="lf-surface" data-testid="lf-neutral-import" aria-labelledby="lf-neutral-import-title">
      <div class="lf-section-heading">
        <div><h2 id="lf-neutral-import-title">{{ t('librefinance', 'Neutral bundle import') }}</h2>
          <p>{{ t('librefinance', 'Import verified catalog records and historical purchase bills from a neutral interchange bundle, in confirmed batches. The source instance of the selected company must be confirmed first. Settlements, payments and tax are never inferred or posted.') }}</p></div>
        <span class="lf-state">{{ t('librefinance', 'Neutral bundle') }}</span>
      </div>
      <NcNoteCard v-if="neutralError" type="error" role="alert">{{neutralError}}</NcNoteCard>
      <NcTextArea v-model="neutralBundle" :label="t('librefinance', 'Neutral bundle (JSON)')"
        :disabled="neutralBusy" @update:model-value="neutralBundleChanged" />
      <div class="lf-form-actions">
        <NcButton variant="secondary" data-testid="lf-neutral-inspect"
          :disabled="neutralBusy || !neutralBundle.trim()" @click="neutralInspect">
          {{ t('librefinance', 'Select neutral bundle') }}
        </NcButton>
      </div>
      <div v-if="neutralEvidence" data-testid="lf-neutral-selection">
        <p class="lf-muted">{{ t('librefinance', 'Source instance: {instance}', { instance: neutralEvidence.instanceId }, { escape: false, sanitize: false }) }}</p>
        <div class="lf-import-actions">
          <label class="lf-field">
            <span>{{ t('librefinance', 'Source workspace') }}</span>
            <select v-model="neutralWorkspace" class="lf-select" :disabled="neutralBusy" data-testid="lf-neutral-workspace">
              <option value="">{{ t('librefinance', 'Select a source workspace') }}</option>
              <option v-for="company in neutralEvidence.companies" :key="company" :value="company">{{company}}</option>
            </select>
          </label>
        </div>
        <div class="lf-form-actions">
          <NcButton variant="primary" data-testid="lf-neutral-review"
            :disabled="neutralBusy || !neutralWorkspace" @click="neutralRun">
            {{ t('librefinance', 'Review coverage') }}
          </NcButton>
        </div>
      </div>
      <div v-if="neutralReview" role="region" :aria-label="t('librefinance', 'Neutral coverage review')" data-testid="lf-neutral-review-result">
        <p class="lf-muted">
          {{ t('librefinance', 'Source: {system} · instance {instance} · workspace {workspace}', { system: neutralReview.source.system, instance: neutralReview.source.instanceId, workspace: neutralReview.source.workspaceId }, { escape: false, sanitize: false }) }}
        </p>
        <table class="lf-table">
          <thead><tr><th>{{ t('librefinance', 'Resource') }}</th><th>{{ t('librefinance', 'Status') }}</th><th>{{ t('librefinance', 'Coverage') }}</th></tr></thead>
          <tbody>
            <tr v-for="row in neutralReview.coverage" :key="row.resource">
              <td>{{row.resource}}</td><td>{{row.status}}</td>
              <td>{{row.state}}<span v-if="row.reason"> — {{row.reason}}</span></td>
            </tr>
          </tbody>
        </table>
        <h3 v-if="neutralReview.controls && neutralReview.controls.length">{{ t('librefinance', 'Control totals (minor units)') }}</h3>
        <ul v-if="neutralReview.controls && neutralReview.controls.length" class="lf-muted" data-testid="lf-neutral-controls">
          <li v-for="control in neutralReview.controls" :key="control.control + control.currency + control.scale">
            {{control.control}} · {{control.currency}} (10^-{{control.scale}}): {{control.minor}}
          </li>
        </ul>
        <h3>{{ t('librefinance', 'Items not imported') }}</h3>
        <p v-if="!neutralReview.diagnostics.length" class="lf-muted">{{ t('librefinance', 'No unavailable, unsupported or unqualified items were found.') }}</p>
        <ul v-else class="lf-muted" data-testid="lf-neutral-diagnostics">
          <li v-for="(item, index) in neutralReview.diagnostics" :key="index">
            {{item.code}} · {{item.resource}}<span v-if="item.recordId"> · {{item.recordId}}</span><span v-if="item.field"> · {{item.field}}</span><span v-if="item.detail"> — {{item.detail}}</span>
          </li>
        </ul>
        <p v-if="neutralReview.diagnosticsTruncated || neutralDiagnosticOffset > 0" class="lf-muted" data-testid="lf-neutral-diagnostics-range">
          {{ t('librefinance', 'Showing items {from} to {to} of {total}.', { from: neutralDiagnosticOffset + 1, to: neutralDiagnosticOffset + neutralReview.diagnostics.length, total: neutralReview.diagnosticTotal }, { escape: false, sanitize: false }) }}
        </p>
        <div v-if="neutralReview.diagnosticsTruncated || neutralDiagnosticOffset > 0" class="lf-form-actions">
          <NcButton data-testid="lf-neutral-diagnostics-prev"
            :disabled="neutralBusy || neutralDiagnosticOffset === 0"
            @click="neutralDiagnosticsPage(Math.max(0, neutralDiagnosticOffset - NEUTRAL_DIAGNOSTIC_PAGE))">
            {{ t('librefinance', 'Previous items') }}
          </NcButton>
          <NcButton data-testid="lf-neutral-diagnostics-next"
            :disabled="neutralBusy || !neutralReview.diagnosticsTruncated"
            @click="neutralDiagnosticsPage(neutralDiagnosticOffset + NEUTRAL_DIAGNOSTIC_PAGE)">
            {{ t('librefinance', 'Next items') }}
          </NcButton>
        </div>
        <h3>{{ t('librefinance', 'Batches') }}</h3>
        <ol data-testid="lf-neutral-batches">
          <li v-for="row in neutralProgress" :key="row.index" :data-state="row.state">
            {{ t('librefinance', 'Batch {number}: {records} records', { number: row.index + 1, records: row.total }, { escape: false, sanitize: false }) }}
            — {{neutralStateLabel(row.state)}}
            <ul v-if="row.conflicts?.length" class="lf-muted" data-testid="lf-neutral-conflicts">
              <li v-for="item in row.conflicts" :key="item.kind + ':' + item.sourceId">
                <span class="lf-code">{{item.sourceId}}</span> — {{item.reasons.join(', ')}}
              </li>
            </ul>
          </li>
        </ol>
        <NcCheckboxRadioSwitch v-if="neutralReview.batches.length && !neutralDone" v-model="neutralConfirmed" type="checkbox" :disabled="neutralBusy">
          {{ t('librefinance', 'I confirm the source workspace, the destination and the reviewed coverage, and authorize only these records. Nothing is posted.') }}
        </NcCheckboxRadioSwitch>
        <div v-if="neutralReview.batches.length && !neutralDone" class="lf-form-actions">
          <NcButton variant="primary" data-testid="lf-neutral-apply"
            :disabled="neutralBusy || !neutralConfirmed" @click="neutralApplyAll">
            {{ t('librefinance', 'Import confirmed batches') }}
          </NcButton>
        </div>
        <NcNoteCard v-if="neutralDone" type="success" role="status" data-testid="lf-neutral-done">
          {{ t('librefinance', 'Neutral import completed. No journal entry, payment or settlement was created.') }}
        </NcNoteCard>
        <h3>{{ t('librefinance', 'Financial effects') }}</h3>
        <div class="lf-form-actions">
          <NcButton variant="secondary" data-testid="lf-effects-plan" :disabled="neutralBusy" @click="effectsLoadPlan">
            {{ t('librefinance', 'Plan financial effects') }}
          </NcButton>
        </div>
        <div v-if="effectsPlan" data-testid="lf-effects-plan-result">
          <p v-if="!effectsPlan.effects" class="lf-muted">{{ t('librefinance', 'This bundle has no financial effects to apply.') }}</p>
          <template v-else>
            <p class="lf-muted">
              {{ t('librefinance', '{movements} movements, {transfers} transfers, {settlements} settlements, {reconciliations} reconciliations, {unresolved} unresolved.', {
                movements: effectsPlan.effects.movements.length, transfers: effectsPlan.effects.transfers.length,
                settlements: effectsPlan.effects.settlements.length, reconciliations: effectsPlan.effects.reconciliations.length,
                unresolved: effectsPlan.effects.unresolved.length }) }}
            </p>
            <ul v-if="effectsPlan.effects.unresolved.length" class="lf-muted" data-testid="lf-effects-unresolved">
              <li v-for="item in effectsPlan.effects.unresolved" :key="item.resource + ':' + item.recordId">
                <span class="lf-code">{{item.recordId}}</span> — {{item.reasons.join(', ')}}
              </li>
            </ul>
            <NcCheckboxRadioSwitch v-if="!effectsResult" v-model="effectsConfirmed" type="checkbox" :disabled="neutralBusy">
              {{ t('librefinance', 'I confirm these financial effects. Unresolved records are not applied and a replay never repeats an effect.') }}
            </NcCheckboxRadioSwitch>
            <div v-if="!effectsResult" class="lf-form-actions">
              <NcButton variant="primary" data-testid="lf-effects-apply"
                :disabled="neutralBusy || !effectsConfirmed" @click="effectsRun">
                {{ t('librefinance', 'Apply confirmed financial effects') }}
              </NcButton>
            </div>
          </template>
        </div>
        <NcNoteCard v-if="effectsResult" type="success" role="status" data-testid="lf-effects-done">
          {{ t('librefinance', 'Financial effects applied: {created} movements and transfers created, {settled} settlements and {reconciled} reconciliations applied, {replayed} replayed.', {
            created: effectsResult.result.movements.created + effectsResult.result.transfers.created,
            settled: effectsResult.result.settlements.applied, reconciled: effectsResult.result.reconciliations.applied,
            replayed: effectsResult.result.movements.skipped + effectsResult.result.transfers.skipped
              + effectsResult.result.settlements.replayed + effectsResult.result.reconciliations.replayed }) }}
        </NcNoteCard>
        <NcNoteCard v-if="effectsResult && effectsUnresolved.length > 0" type="warning" role="status"
          data-testid="lf-effects-unresolved">
          {{ t('librefinance', 'Some effects stayed unresolved because their destination account, bill or bank entry is missing. Import or map the targets, then plan and apply again.') }}
          <ul>
            <li v-for="item in effectsUnresolved" :key="item.kind + ':' + item.sourceId">
              {{ item.kind }} {{ item.sourceId }}: {{ item.reason }}
            </li>
          </ul>
        </NcNoteCard>
      </div>
    </section>
    <section class="lf-surface" data-testid="lf-staged-effects" aria-labelledby="lf-staged-effects-title">
      <div class="lf-section-heading">
        <div><h2 id="lf-staged-effects-title">{{ t('librefinance', 'Staged capture effects') }}</h2>
          <p>{{ t('librefinance', 'Review, plan and apply the movements and transfer legs of a retained capture, one page at a time. Applying stores the bank evidence and books each categorized movement and each transfer pair in the ledger on a cash basis, one journal per source transaction. No payment is made and nothing is applied automatically.') }}</p></div>
        <span class="lf-state">{{ t('librefinance', 'Retained capture') }}</span>
      </div>
      <NcNoteCard v-if="stagedError" type="error" role="alert" data-testid="lf-staged-error">{{stagedError}}</NcNoteCard>
      <div class="lf-import-actions">
        <NcTextField v-model="stagedCaptureId" :disabled="stagedBusy" data-testid="lf-staged-capture"
          :label="t('librefinance', 'Capture identifier (32 hexadecimal characters)')" />
        <label class="lf-field">
          <span>{{ t('librefinance', 'Resource') }}</span>
          <select v-model="stagedResource" class="lf-select" :disabled="stagedBusy" data-testid="lf-staged-resource">
            <option value="movements">{{ t('librefinance', 'Movements') }}</option>
            <option value="transfer_legs">{{ t('librefinance', 'Transfer legs') }}</option>
          </select>
        </label>
      </div>
      <p v-if="stagedCaptureId.trim() && !stagedCaptureValid" class="lf-muted" data-testid="lf-staged-capture-invalid">
        {{ t('librefinance', 'The capture identifier must have 32 lowercase hexadecimal characters.') }}
      </p>
      <p class="lf-muted">{{ t('librefinance', 'Retained captures are not listed here; enter the identifier of a capture already retained for this workspace.') }}</p>
      <div class="lf-form-actions">
        <NcButton variant="secondary" data-testid="lf-staged-review"
          :disabled="stagedBusy || !stagedCaptureValid" @click="stagedLoadReview(0)">
          {{ t('librefinance', 'Review first page') }}
        </NcButton>
      </div>
      <div v-if="stagedReview" role="region" :aria-label="t('librefinance', 'Staged effects review')" data-testid="lf-staged-review-result">
        <p class="lf-muted" data-testid="lf-staged-cursor">
          {{ t('librefinance', 'Capture {capture} · resource {resource} · cursor {after} · next cursor {next}', {
            capture: stagedReview.captureId, resource: stagedReview.resource, after: stagedReview.after,
            next: stagedReview.nextAfter === null ? t('librefinance', 'none (last page)') : stagedReview.nextAfter }, { escape: false, sanitize: false }) }}
        </p>
        <p class="lf-muted" data-testid="lf-staged-counts">
          {{ t('librefinance', '{verified} verified, {mapped} mapped, {withheld} withheld; {movements} movements, {transfers} transfers and {unresolved} unresolved records planned.', {
            verified: stagedReview.verified, mapped: stagedReview.mapped, withheld: stagedReview.withheld,
            movements: stagedReview.counts.movements, transfers: stagedReview.counts.transfers,
            unresolved: stagedReview.counts.unresolved }) }}
        </p>
        <NcNoteCard type="info" data-testid="lf-staged-evidence-note">
          {{ t('librefinance', 'These are stored pending bank evidence from the capture, not postings. The ledger changes only through the separate journal flows. The capture is not attested complete by the source.') }}
        </NcNoteCard>
        <ul v-if="stagedReview.effects.unresolved.length" class="lf-muted" data-testid="lf-staged-unresolved">
          <li v-for="item in stagedReview.effects.unresolved" :key="item.resource + ':' + item.recordId">
            <span class="lf-code">{{item.recordId}}</span> — {{item.reasons.join(', ')}}
          </li>
        </ul>
        <ul v-if="stagedReview.diagnostics.length" class="lf-muted" data-testid="lf-staged-diagnostics">
          <li v-for="(item, index) in stagedReview.diagnostics" :key="index">
            {{item.code}} · {{item.resource}}<span v-if="item.recordId"> · {{item.recordId}}</span><span v-if="item.detail"> — {{item.detail}}</span>
          </li>
        </ul>
        <table v-if="stagedReview.effects.movements.length" class="lf-table" data-testid="lf-staged-movements">
          <thead><tr><th>{{ t('librefinance', 'Source id') }}</th><th>{{ t('librefinance', 'Account') }}</th><th>{{ t('librefinance', 'Date') }}</th><th>{{ t('librefinance', 'Amount (minor units)') }}</th></tr></thead>
          <tbody>
            <tr v-for="row in stagedReview.effects.movements" :key="row.sourceId">
              <td class="lf-code">{{row.sourceId}}</td><td>{{row.accountSourceId}}</td><td>{{row.bookingDate}}</td><td>{{row.type}} {{row.amountMinor}} {{row.currency}}</td>
            </tr>
          </tbody>
        </table>
        <table v-if="stagedReview.effects.transfers.length" class="lf-table" data-testid="lf-staged-transfers">
          <thead><tr><th>{{ t('librefinance', 'Source id') }}</th><th>{{ t('librefinance', 'From account') }}</th><th>{{ t('librefinance', 'To account') }}</th><th>{{ t('librefinance', 'Amount (minor units)') }}</th></tr></thead>
          <tbody>
            <tr v-for="row in stagedReview.effects.transfers" :key="row.sourceId">
              <td class="lf-code">{{row.sourceId}}</td><td>{{row.fromAccountSourceId}}</td><td>{{row.toAccountSourceId}}</td><td>{{row.amountMinor}} {{row.currency}}</td>
            </tr>
          </tbody>
        </table>
        <div class="lf-form-actions">
          <NcButton variant="secondary" data-testid="lf-staged-plan"
            :disabled="stagedBusy || (stagedReview.counts.movements + stagedReview.counts.transfers) === 0" @click="stagedLoadPlan">
            {{ t('librefinance', 'Plan this page') }}
          </NcButton>
          <NcButton data-testid="lf-staged-next"
            :disabled="stagedBusy || stagedReview.nextAfter === null" @click="stagedLoadReview(stagedReview.nextAfter)">
            {{ t('librefinance', 'Review next page') }}
          </NcButton>
        </div>
        <div v-if="stagedPlan" data-testid="lf-staged-plan-result">
          <p class="lf-muted">
            {{ t('librefinance', 'Plan ready: {movements} movements and {transfers} transfers; {unresolved} unresolved records are not applied.', {
              movements: stagedPlan.plan.movements, transfers: stagedPlan.plan.transfers, unresolved: stagedPlan.plan.unresolved }) }}
          </p>
          <NcCheckboxRadioSwitch v-if="!stagedResult" v-model="stagedConfirmed" type="checkbox" :disabled="stagedBusy">
            {{ t('librefinance', 'I confirm this capture, resource and page. Unresolved records are preserved and not applied, the history is booked on a cash basis, and a replay never repeats an effect.') }}
          </NcCheckboxRadioSwitch>
          <div v-if="!stagedResult" class="lf-form-actions">
            <NcButton variant="primary" data-testid="lf-staged-apply"
              :disabled="stagedBusy || !stagedConfirmed || !stagedPlan.plan.ready" @click="stagedRun">
              {{ t('librefinance', 'Apply confirmed page') }}
            </NcButton>
          </div>
        </div>
        <NcNoteCard v-if="stagedResult" type="success" role="status" data-testid="lf-staged-done">
          {{ t('librefinance', 'Page applied: {created} bank evidence entries stored, {replayed} already present; {posted} journal entries posted on a cash basis, {booked} already posted.', {
            created: stagedResult.result.movements.created + stagedResult.result.transfers.created,
            replayed: stagedResult.result.movements.skipped + stagedResult.result.transfers.skipped,
            posted: stagedResult.result.ledger?.posted || 0, booked: stagedResult.result.ledger?.replayed || 0 }) }}
          <span v-if="!stagedResult.complete" data-testid="lf-staged-incomplete">
            {{ t('librefinance', 'The page is not complete: withheld or unresolved records remain.') }}
          </span>
        </NcNoteCard>
        <NcNoteCard v-if="stagedResult && stagedUnresolvedApplied.length > 0" type="warning" role="status" data-testid="lf-staged-applied-unresolved">
          {{ t('librefinance', 'Some effects stayed unresolved at application time. Import or map the targets, then review, plan and apply again.') }}
          <ul>
            <li v-for="item in stagedUnresolvedApplied" :key="item.kind + ':' + item.sourceId">
              {{ item.kind }} {{ item.sourceId }}: {{ item.reason }}
            </li>
          </ul>
        </NcNoteCard>
      </div>
    </section>
    <section class="lf-surface" data-testid="lf-opening-balances" aria-labelledby="lf-opening-balances-title">
      <div class="lf-section-heading">
        <div><h2 id="lf-opening-balances-title">{{ t('librefinance', 'Opening balances of imported bank accounts') }}</h2>
          <p>{{ t('librefinance', 'After the history of a source company is applied, post the source opening balance of each imported bank account against an equity account, one journal per account, dated on its first imported entry. A repeat only replays.') }}</p></div>
      </div>
      <NcNoteCard v-if="openingError" type="error" role="alert" data-testid="lf-opening-error">{{openingError}}</NcNoteCard>
      <div class="lf-import-actions">
        <NcTextField v-model="openingSourceCompany" :disabled="openingBusy" data-testid="lf-opening-company"
          :label="t('librefinance', 'Source company identifier')" />
        <select v-model="openingSourceSystem" class="lf-select" :disabled="openingBusy" data-testid="lf-opening-system"
          :aria-label="t('librefinance', 'Source system')">
          <option value="akaunting">Akaunting</option>
          <option value="generic">{{ t('librefinance', 'Generic') }}</option>
        </select>
        <NcButton variant="secondary" data-testid="lf-opening-accounts" :disabled="openingBusy" @click="openingLoadAccounts">
          {{ t('librefinance', 'Load equity accounts') }}
        </NcButton>
        <select v-if="openingAccounts.length" v-model="openingEquityId" class="lf-select" :disabled="openingBusy"
          data-testid="lf-opening-equity" :aria-label="t('librefinance', 'Equity account')">
          <option value="">{{ t('librefinance', 'Choose the equity account') }}</option>
          <option v-for="account in openingAccounts" :key="account.id" :value="String(account.id)">
            {{ account.code }} · {{ account.name }}
          </option>
        </select>
      </div>
      <!-- Offered only once an equity account is chosen: the import screen keeps a single consent otherwise. -->
      <NcCheckboxRadioSwitch v-if="openingEquityId" v-model="openingConfirmed" type="checkbox" :disabled="openingBusy">
        {{ t('librefinance', 'I confirm posting the source opening balances of this company against the chosen equity account.') }}
      </NcCheckboxRadioSwitch>
      <div class="lf-form-actions">
        <NcButton variant="primary" data-testid="lf-opening-post"
          :disabled="openingBusy || !openingConfirmed || !openingEquityId || !openingSourceCompany.trim()" @click="openingRun">
          {{ t('librefinance', 'Post opening balances') }}
        </NcButton>
      </div>
      <NcNoteCard v-if="openingResult" :type="openingResult.unresolved.length ? 'warning' : 'success'" role="status" data-testid="lf-opening-done">
        {{ t('librefinance', 'Opening balances: {posted} posted, {replayed} already posted, {zero} accounts with a zero opening, {unresolved} not posted.', {
          posted: openingResult.posted, replayed: openingResult.replayed, zero: openingResult.zero,
          unresolved: openingResult.unresolved.length }) }}
        <ul v-if="openingResult.unresolved.length">
          <li v-for="item in openingResult.unresolved" :key="item.accountId">{{ item.accountId }}: {{ item.reason }}</li>
        </ul>
      </NcNoteCard>
    </section>
    <section class="lf-surface">
      <div class="lf-section-heading">
        <div><h2>{{selected.title}}</h2><p>{{selected.detail}}</p></div>
        <span class="lf-state">{{ t('librefinance', 'Normalized file') }}</span>
      </div>
      <p class="lf-muted">
        {{isInventory?t('librefinance', 'Coverage manifest, up to 32 KiB. Does not write data.'):
          t('librefinance', 'Batch of records, up to 128 KiB. Review conflicts before confirming.')}}
      </p>
      <input ref="input" class="lf-visually-hidden"
        type="file" tabindex="-1" :aria-label="t('librefinance', 'Select JSON file')"
        accept=".json,application/json" :disabled="busy" @change="pickFile" />
      <div class="lf-import-actions">
        <NcButton variant="secondary" :disabled="busy" @click="input?.click()">
          <template #icon><NcIconSvgWrapper :path="mdiFileUploadOutline" :size="20" /></template>
          {{ t('librefinance', 'Select JSON file') }}
        </NcButton>
        <span class="lf-muted">{{fileName||t('librefinance', 'No file selected')}}</span>
      </div>
      <NcTextArea :model-value="sourceText" :label="t('librefinance', 'Or paste the normalized JSON')"
        :placeholder="t('librefinance', 'Paste a batch with the format, source company and authorized data')"
        :disabled="busy" @update:model-value="changed" />
      <div v-if="step === 'catalog'" class="lf-import-actions">
        <LfSearchField :model-value="destinationSearch" :disabled="busy" :searching="searching"
          :label="t('librefinance', 'Search destination company')" @typing="stopDestinationSearch" @search="searchDestination" />
        <label class="lf-field">
          <span>{{ t('librefinance', 'Destination company (optional)') }}</span>
          <select v-model.number="destinationCompanyId" class="lf-select" :disabled="busy">
            <option :value="0">{{ t('librefinance', 'None') }}</option>
            <option v-for="company in destinationOptions" :key="company.id" :value="Number(company.id)">{{ company.legal_name }}</option>
          </select>
        </label>
        <NcTextField v-model="cutoff" type="date" :label="t('librefinance', 'Cutoff date (optional)')" :disabled="busy" />
      </div>
      <NcNoteCard v-if="stale" type="warning" role="alert">
        {{ t('librefinance', 'The file, plan or destination changed. The confirmation and earlier results were cleared; validate again.') }}
      </NcNoteCard>
      <div class="lf-form-actions">
        <NcButton variant="primary" :disabled="busy||!sourceText.trim()"
          @click="review">{{ t('librefinance', 'Validate and preview') }}</NcButton>
      </div>
    </section>
    <section v-if="preview" class="lf-surface">
      <div class="lf-section-heading"><h2>{{ t('librefinance', 'Preview result') }}</h2>
        <span :class="readyForStep ? 'lf-state lf-state-good' : 'lf-state lf-state-warning'">
          {{isInventory?t('librefinance', 'Read-only'):readyForStep?t('librefinance', 'Ready to confirm'):t('librefinance', 'Conflicts found')}}
        </span>
      </div>
      <p v-if="preview.source" class="lf-muted">
        {{ t('librefinance', 'Source: {system} · Company {company}', { system: preview.source.system, company: preview.source.companyId }, { escape: false, sanitize: false }) }}
      </p>
      <div v-if="!isInventory" class="lf-kpis">
        <div class="lf-kpi"><span>{{ t('librefinance', 'New records') }}</span>
          <strong>{{countLabel(count.new)}}</strong></div>
        <div class="lf-kpi"><span>{{ t('librefinance', 'Existing records') }}</span>
          <strong>{{countLabel(count.unchanged)}}</strong></div>
        <div class="lf-kpi"><span>{{ t('librefinance', 'Conflicts') }}</span>
          <strong>{{countLabel(count.conflict)}}</strong></div>
      </div>
      <div v-else class="lf-kpis">
        <div class="lf-kpi"><span>{{ t('librefinance', 'Resources examined') }}</span>
          <strong>{{count.resourcesExamined ?? t('librefinance', 'Unknown')}}</strong></div>
        <div class="lf-kpi"><span>{{ t('librefinance', 'Unimplemented resources') }}</span>
          <strong>{{count.resourcesWithUnimplementedImports ?? t('librefinance', 'Unknown')}}</strong></div>
        <div class="lf-kpi"><span>{{ t('librefinance', 'Broken references') }}</span>
          <strong>{{count.brokenSourceMappings ?? t('librefinance', 'Unknown')}}</strong></div>
      </div>
      <NcNoteCard v-if="preview.issues?.length && !readyForStep" type="warning" role="alert">
        {{ t('librefinance', 'Conflicts: {count}. Import is blocked until they are resolved.', { count: preview.issues.length }, { escape: false, sanitize: false }) }}
      </NcNoteCard>
      <div class="lf-table-scroll"><table class="lf-data-table">
        <thead v-if="isInventory"><tr><th>{{ t('librefinance', 'Resource') }}</th>
            <th>{{ t('librefinance', 'Source origin') }}</th>
          <th>{{ t('librefinance', 'Present') }}</th>
            <th>{{ t('librefinance', 'Missing') }}</th>
            <th>{{ t('librefinance', 'State') }}</th></tr></thead>
        <thead v-else><tr><th>{{ t('librefinance', 'Type') }}</th>
            <th>{{ t('librefinance', 'Source ID') }}</th>
            <th>{{ t('librefinance', 'State') }}</th></tr></thead>
        <tbody v-if="isInventory"><tr v-for="item in rows" :key="item.resource">
          <td>{{item.resource}}</td><td>{{item.sourceCount ?? t('librefinance', 'Unknown')}}</td>
          <td>{{item.targetPresent ?? t('librefinance', 'Unknown')}}</td><td>{{item.missing ?? t('librefinance', 'Unknown')}}</td>
          <td :data-status="item.status">{{ statusLabels[item.status] || item.status }}</td>
        </tr></tbody>
        <tbody v-else><tr v-for="row in rows" :key="row.kind+':'+row.sourceId">
          <td :data-kind="row.kind">{{ kindLabels[row.kind] || row.kind || (step === 'movements' ? t('librefinance', 'Transaction') : t('librefinance', 'Transfer')) }}</td>
          <td class="lf-code">{{row.sourceId}}</td><td :data-status="row.status">{{ statusLabels[row.status] || row.status }}</td>
        </tr></tbody>
      </table></div>
      <div v-if="plan" class="lf-import-plan" role="region" :aria-label="t('librefinance', 'Mapping plan')">
        <h3>{{ t('librefinance', 'Mapping plan') }}</h3>
        <ul class="lf-muted">
          <li>{{ t('librefinance', 'Source profile: {system} · Company {company}', { system: plan.source.system, company: plan.source.companyId }, { escape: false, sanitize: false }) }}</li>
          <li>{{ plan.destination.companyId
            ? t('librefinance', 'Destination company: {name}', { name: destinationName || ('#' + plan.destination.companyId) }, { escape: false, sanitize: false })
            : t('librefinance', 'Destination company: none selected') }}</li>
          <li>{{ plan.cutoff ? t('librefinance', 'Cutoff: {date}', { date: plan.cutoff }, { escape: false, sanitize: false })
            : t('librefinance', 'Cutoff: not set') }}</li>
          <li>{{ t('librefinance', 'Mapped: {mapped} · To create: {create} · Conflicts: {conflict} · Missing relations: {missing}', { mapped: countLabel(plan.counts?.mapped), create: countLabel(plan.counts?.create_candidate), conflict: countLabel(plan.counts?.conflict), missing: countLabel(plan.counts?.missing_relation) }, { escape: false, sanitize: false }) }}</li>
        </ul>
        <section v-if="planConflicts.length" role="region" aria-labelledby="lf-import-conflicts-title" class="lf-import-conflicts">
          <h3 id="lf-import-conflicts-title">{{ t('librefinance', 'Conflict review') }}</h3>
          <p class="lf-muted" role="status">
            {{ t('librefinance', 'Resolve each conflict or missing relation in the source before applying. Nothing is written while conflicts remain.') }}
          </p>
          <ul>
            <li v-for="row in planConflicts" :key="'conflict:'+row.kind+':'+row.sourceId">
              <strong>{{ kindLabels[row.kind] || row.kind }}</strong>
              <span class="lf-code"> {{row.sourceId}}</span> — <span>{{row.state}}</span>
              <span v-if="row.reasons?.length"> ({{ row.reasons.join(', ') }})</span>
            </li>
          </ul>
        </section>
        <!-- A list, not a second table: the preview table above stays the only row per source record. -->
        <ul class="lf-import-plan-records" :aria-label="t('librefinance', 'Mapping state of every source record')">
          <li v-for="row in plan.records" :key="'plan:'+row.kind+':'+row.sourceId" :data-state="row.state">
            <strong>{{ kindLabels[row.kind] || row.kind }}</strong>
            <span class="lf-code"> {{row.sourceId}}</span> — <span>{{row.state}}</span>
            <span v-if="row.reasons?.length"> ({{ row.reasons.join(', ') }})</span>
            <span v-if="row.preserveOnly?.length"> {{ t('librefinance', 'Preserved only, not applied: {fields}', { fields: row.preserveOnly.join(', ') }, { escape: false, sanitize: false }) }}</span>
            <span v-if="row.unmappedFields?.length"> {{ t('librefinance', 'Unmapped source fields, not imported: {fields}', { fields: row.unmappedFields.join(', ') }, { escape: false, sanitize: false }) }}</span>
          </li>
        </ul>
        <NcNoteCard v-if="plan.unavailableResources?.length" type="info">
          {{ t('librefinance', 'Unsupported or unavailable resources are not imported and are not counted as zero:') }}
          <ul><li v-for="item in plan.unavailableResources" :key="item.resource">{{item.resource}}: {{item.state || t('librefinance', 'Unknown')}} — {{item.reason || t('librefinance', 'Unknown')}}<template v-if="'count' in item"> ({{ countLabel(item.count) }})</template></li></ul>
        </NcNoteCard>
        <NcNoteCard type="info">
          {{ t('librefinance', 'This plan writes nothing. Only the supported catalog scope can be applied, and only with exactly this plan.') }}
        </NcNoteCard>
      </div>
      <NcNoteCard v-if="isInventory" type="info">
        {{ t('librefinance', 'Matching counts do not demonstrate equality of amounts, accounting links, fiscal issuance or complete historical coverage.') }}
      </NcNoteCard>
      <template v-else-if="readyForStep">
        <NcNoteCard v-if="planHasBills" type="info">
          {{ t('librefinance', 'Purchase bills are created as commercial documents with a payable only for the evidenced outstanding amount. No payment, settlement, journal entry or fiscal document is created, and paid or unknown statuses stay in review.') }}
        </NcNoteCard>
        <NcNoteCard v-if="planHasSalesInvoices" type="info">
          {{ t('librefinance', 'Sales invoices are created as commercial documents with a receivable only for the evidenced outstanding amount. No payment, settlement, journal entry, fiscal document or collection is created; a paid status is recorded as evidence only, and unknown or inconsistent statuses stay in review.') }}
        </NcNoteCard>
        <NcCheckboxRadioSwitch v-model="confirmed" type="checkbox" :disabled="busy">
          {{ t('librefinance', 'I confirm the destination company and authorize only the records validated in this preview, leaving journal entries and reconciliations pending.') }}
        </NcCheckboxRadioSwitch>
        <div class="lf-form-actions">
          <NcButton variant="primary" :disabled="!canApply||busy" @click="apply">
            {{ resumeOffset > 0 ? t('librefinance', 'Resume import') : t('librefinance', 'Import validated batch') }}
          </NcButton>
        </div>
      </template>
      <NcNoteCard v-else-if="step === 'catalog' && plan && !plan.ready" type="warning" role="alert">
        {{ t('librefinance', 'The mapping plan is not ready: resolve conflicts and missing relations before applying.') }}
      </NcNoteCard>
    </section>
    <section v-if="result" class="lf-surface" aria-labelledby="lf-import-result-title">
      <h2 id="lf-import-result-title">{{ result.complete === false ? t('librefinance', 'Import in progress') : t('librefinance', 'Import completed') }}</h2>
      <NcNoteCard v-if="result.complete === false" type="warning" role="status">
        {{ t('librefinance', 'Applied up to position {offset} of {total}. Retry to resume from the same position; records already applied are not duplicated.', { offset: resumeOffset, total: result.total }, { escape: false, sanitize: false }) }}
      </NcNoteCard>
      <NcNoteCard type="success" role="status">
        {{ t('librefinance', 'New: {created}. Existing: {skipped}. No movement was posted automatically.', { created: result.created, skipped: (result.skipped || 0) + (result.replayed || 0) }, { escape: false, sanitize: false }) }}
      </NcNoteCard>
      <div v-if="appliedItems.length" class="lf-table-scroll">
        <h3>{{ t('librefinance', 'Result per record') }}</h3>
        <table class="lf-data-table">
          <thead><tr><th>{{ t('librefinance', 'Type') }}</th><th>{{ t('librefinance', 'Source ID') }}</th>
            <th>{{ t('librefinance', 'Result') }}</th><th>{{ t('librefinance', 'Reason') }}</th></tr></thead>
          <tbody><tr v-for="item in appliedItems" :key="item.kind+':'+item.sourceId">
            <td>{{ kindLabels[item.kind] || item.kind }}</td>
            <td class="lf-code">{{item.sourceId}}</td>
            <td :data-result="item.result">{{item.result}}</td>
            <td>{{item.reason || '—'}}</td>
          </tr></tbody>
        </table>
      </div>
      <div v-if="result.complete !== false && step === 'catalog'" class="lf-form-actions" role="group"
        :aria-label="t('librefinance', 'Open imported records')">
        <NcButton variant="secondary" @click="openCatalog('companies')">{{ t('librefinance', 'Companies') }}</NcButton>
        <NcButton variant="secondary" @click="openCatalog('accounts')">{{ t('librefinance', 'Accounts') }}</NcButton>
        <NcButton variant="secondary" @click="openCatalog('contacts')">{{ t('librefinance', 'Contacts') }}</NcButton>
        <NcButton variant="secondary" @click="openCatalog('categories')">{{ t('librefinance', 'Categories') }}</NcButton>
      </div>
      <NcNoteCard v-if="result.complete !== false" type="info">
        {{ t('librefinance', 'A successful catalog import is not proof of financial-history equivalence: balances, postings and reconciliations are not verified by it.') }}
      </NcNoteCard>
      <div v-if="coverage" class="lf-table-scroll">
        <h3>{{ t('librefinance', 'Destination coverage') }}</h3>
        <pre class="lf-technical-report">{{JSON.stringify(coverage,null,2)}}</pre>
        <p class="lf-muted">
          {{ t('librefinance', 'Persisted mappings do not prove functional equivalence or reconciliation of the source balance.') }}
        </p>
      </div>
    </section>
  </div>
</template>
