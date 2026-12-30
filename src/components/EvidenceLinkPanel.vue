<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import { getFilePickerBuilder } from '@nextcloud/dialogs'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import EvidenceBulkPreview from './EvidenceBulkPreview.vue'
import EvidenceSignature from './EvidenceSignature.vue'
import {
  confirmEvidenceLinks, financeApi, evidenceErrorCode, financeError, listEvidence, previewEvidenceLinks,
  readEvidence, revokeEvidence, uploadErrorMessage, uploadEvidenceFile,
} from '../services/api.js'

// Links existing Nextcloud files to ONE explicit record. Files are chosen with
// the native Files picker and identified only by their numeric file ID; the
// server decides permission, availability and the exact observed version.
// Selecting a file never grants financial or download permission.
const props = defineProps({
  spaceId: { type: Number, required: true },
  subjectType: { type: String, required: true },
  subjectId: { type: String, required: true },
  subjectLabel: { type: String, default: '' },
  canLink: { type: Boolean, default: false },
  canRevoke: { type: Boolean, default: false },
  // receipt or supplier_document: also offer to upload a file, saved at that kind's layout path.
  uploadKind: { type: String, default: '' },
})

const emit = defineEmits(['update:busy'])
const refreshSeq = new Map()
// Logical clock of local row changes, so an older list snapshot never overwrites a newer row.
let changeClock = 0
const changedAt = new Map()
function markChanged(evidenceId) { changedAt.set(evidenceId, ++changeClock) }
// Start order of status reads and list requests (see loadLinked).
let orderClock = 0
const readStart = new Map()
const refusedResults = ref([])
const selectedIds = ref([])
const preview = ref(null)
const linked = ref([])
const phase = ref('idle') // idle | previewing | review | confirming
const error = ref('')
const notice = ref('')
const staleKind = ref('')
let generation = 0
let listGeneration = 0
// Per-reference mutation counters: a status read started before a revocation is discarded.
const mutations = new Map()
function mutationMark(evidenceId) { return mutations.get(evidenceId) ?? 0 }
function bumpMutation(evidenceId) { mutations.set(evidenceId, mutationMark(evidenceId) + 1) }

// Saved references of the current workspace and record, so reopening the panel shows them.
const hasMore = ref(false)
const nextCursor = ref(null)
const listFailed = ref(false)
const firstPagePending = ref(false)

// Pages are newest first; `more` appends the next page by cursor without overlap.
async function loadLinked(more = false) {
  const token = ++listGeneration
  const startClock = changeClock
  const listStart = ++orderClock
  const spaceId = props.spaceId
  const type = props.subjectType
  const id = props.subjectId
  const cursor = more ? nextCursor.value : null
  listFailed.value = false
  // A pending first-page refresh blocks "load more": its answer replaces the cursor.
  if (!more) firstPagePending.value = true
  try {
    const result = await listEvidence(spaceId, type, id, cursor)
    if (token !== listGeneration || spaceId !== props.spaceId
      || type !== props.subjectType || id !== props.subjectId) return
    // A row changed locally (redacted, revoked, replaced) after this request started is newer
    // than the snapshot: the local row is kept instead of the older server answer.
    // A server row applied here supersedes every status read still in flight for it, so an older
    // answer can never restore details this snapshot redacted.
    // Only reads that started before this list request are superseded; a read started later
    // (during the reload) keeps its sequence and still applies.
    for (const row of result.evidence || []) {
      if ((readStart.get(row.evidenceId) ?? 0) < listStart) {
        refreshSeq.set(row.evidenceId, (refreshSeq.get(row.evidenceId) ?? 0) + 1)
      }
    }
    const local = new Map(linked.value.map(row => [row.evidenceId, row]))
    const rows = (result.evidence || []).map(row => (
      (changedAt.get(row.evidenceId) ?? 0) > startClock && local.has(row.evidenceId)
        ? local.get(row.evidenceId)
        : { ...row, checked: '' }))
    if (more) {
      const known = new Set(linked.value.map(row => row.evidenceId))
      linked.value = [...linked.value, ...rows.filter(row => !known.has(row.evidenceId))]
        .map(row => (revokedIds.has(row.evidenceId) ? revokedRow(row.evidenceId) : row))
    } else {
      // References just confirmed by the server stay visible even if this list is older.
      const fresh = new Set(rows.map(row => row.evidenceId))
      const merged = [...rows, ...confirmedRows.filter(row => !fresh.has(row.evidenceId))]
      // A snapshot taken before a revocation must not bring the revoked row back as active.
      linked.value = merged.map(row => (revokedIds.has(row.evidenceId) ? revokedRow(row.evidenceId) : row))
      // Once the list acknowledges a confirmed row, the list is the source of truth.
      confirmedRows = confirmedRows.filter(row => !fresh.has(row.evidenceId))
    }
    hasMore.value = Boolean(result.hasMore)
    nextCursor.value = result.nextCursor ?? null
  } catch (cause) {
    if (token !== listGeneration || spaceId !== props.spaceId) return
    listFailed.value = true
    if (denyOnPermissionLoss(cause)) return
    // An unknown confirmation outcome stays visible: a failed reload must not hide it.
    if (!submissionUnknown) error.value = failureMessage(cause)
  } finally {
    // Only the newest list request ends the pending state; a superseded one leaves it to its successor.
    if (token === listGeneration) firstPagePending.value = false
  }
}

let confirmedRows = []
// References revoked in this session stay revoked whatever an older snapshot says.
const revokedIds = new Set()
function revokedRow(evidenceId) {
  return { evidenceId, state: 'revoked', status: 'unavailable', checked: 'redacted' }
}

// 401/403 or a lost workspace (404 space_not_found): discard everything that could disclose
// file details and invalidate pending work. A missing file or reference stays separate.
function denyOnPermissionLoss(cause) {
  const status = Number(cause?.response?.status)
  if (![401, 403].includes(status)
    && !(status === 404 && cause?.response?.data?.error === 'space_not_found')) return false
  ++generation
  ++listGeneration
  firstPagePending.value = false
  submissionUnknown = false
  mutations.clear()
  refreshSeq.clear()
  revokedIds.clear()
  confirmedRows = []
  linked.value = []
  refusedResults.value = []
  selectedIds.value = []
  preview.value = null
  hasMore.value = false
  nextCursor.value = null
  phase.value = 'idle'
  error.value = failureMessage(cause)
  return true
}

function reset(keepLinked = false) {
  ++generation
  // Cancelling a selection must not discard an in-flight saved-reference load.
  if (!keepLinked) ++listGeneration
  // Cancel keeps the revocation guards so a stale read cannot restore a revoked row.
  if (!keepLinked) {
    // An unknown confirmation outcome belongs to the record/workspace that produced it.
    submissionUnknown = false
    mutations.clear()
    refreshSeq.clear()
    revokedIds.clear()
  }
  selectedIds.value = []
  refusedResults.value = []
  preview.value = null
  phase.value = 'idle'
  error.value = ''
  notice.value = ''
  staleKind.value = ''
  if (!keepLinked) {
    linked.value = []
    confirmedRows = []
    hasMore.value = false
    nextCursor.value = null
    listFailed.value = false
    firstPagePending.value = false
  }
}
// A different workspace or record invalidates every selection, preview and token.
watch(() => [props.spaceId, props.subjectType, props.subjectId], () => {
  reset()
  loadLinked()
})
onMounted(loadLinked)

// Signature requests in LibreSign. Files and evidence work the same when this cannot be read.
const signatures = ref({ available: false, requests: [] })
let signatureSequence = 0
async function loadSignatures() {
  const token = ++signatureSequence
  const query = new URLSearchParams({ subjectType: props.subjectType, subjectId: props.subjectId })
  try {
    const result = await financeApi('librefinance', props.spaceId, '/signatures?' + query, 'GET')
    if (token === signatureSequence) signatures.value = result
  } catch {
    if (token === signatureSequence) signatures.value = { available: false, requests: [] }
  }
}
watch(() => linked.value.map(item => item.evidenceId + item.state).join(), ids => { if (ids) loadSignatures() }, { immediate: true })
const signatureOf = item => signatures.value.requests.find(request => request.evidenceId === item.evidenceId) || null
const showSignature = item => item.fileId && item.state === 'active' && (signatureOf(item) || (signatures.value.available && props.canLink))
onBeforeUnmount(() => { ++generation; ++listGeneration })

const busy = computed(() => ['previewing', 'confirming', 'uploading'].includes(phase.value))
// The parent keeps the dialog open while a preview or confirmation is in flight.
watch(busy, value => emit('update:busy', value), { immediate: true })
onBeforeUnmount(() => emit('update:busy', false))
const items = computed(() => selectedIds.value.map(fileId => ({
  fileId, subjectType: props.subjectType, subjectId: props.subjectId,
})))

function failureMessage(cause) {
  switch (evidenceErrorCode(cause)) {
    case 'evidence_stale_workspace':
      return t('librefinance', 'The workspace or your permissions changed. Nothing was linked; review the files again.')
    case 'evidence_stale_revision':
      return t('librefinance', 'A selected file changed since the preview. Nothing was linked; review the files again.')
    case 'evidence_ambiguous_selection':
      return t('librefinance', 'The selection is ambiguous. Nothing was linked.')
    case 'file_not_found':
      return t('librefinance', 'A selected file is no longer available to you. Nothing was linked.')
    case 'evidence_too_large':
      return t('librefinance', 'A selected file is too large to be used as evidence.')
    default:
      return financeError(cause)
  }
}
function unknownMessage() {
  return t('librefinance', 'The result of the confirmation is unknown. Reload the saved references and check them before trying again.')
}
// Per-item reason of a refused confirmation; unknown codes fall back to a generic message.
function refusalReason(code) {
  switch (code) {
    case 'evidence_stale_revision':
      return t('librefinance', 'The file changed after the preview.')
    case 'evidence_stale_workspace':
      return t('librefinance', 'The workspace or your permissions changed.')
    case 'file_not_found':
      return t('librefinance', 'The file is no longer available to you.')
    default:
      return t('librefinance', 'The server refused this file.')
  }
}
function handleFailure(cause) {
  const code = evidenceErrorCode(cause)
  staleKind.value = ['evidence_stale_workspace', 'evidence_stale_revision', 'file_not_found'].includes(code)
    ? 'stale' : ''
  error.value = failureMessage(cause)
  // Permission loss: discard everything that could disclose file details.
  if (denyOnPermissionLoss(cause)) return true
  // A stale token is never reused: the preview is dropped so the actor reviews again.
  if (staleKind.value) preview.value = null
  phase.value = selectedIds.value.length && staleKind.value ? 'idle' : (preview.value ? 'review' : 'idle')
  return false
}

function pickFiles() {
  return new Promise(resolve => {
    try {
      const picker = getFilePickerBuilder(t('librefinance', 'Select files as evidence'))
        .setMultiSelect(true)
        .addButton({
          label: t('librefinance', 'Use selected files'),
          variant: 'primary',
          callback: nodes => resolve(nodes),
        })
        .build()
      // A closed picker rejects; selection is then simply cancelled.
      picker.pick().then(() => resolve(null), () => resolve(null))
    } catch {
      resolve(null)
    }
  })
}

const uploadInput = ref(null)
function pickUpload() {
  if (busy.value || !props.canLink || !props.uploadKind) return
  uploadInput.value?.click()
}
async function upload(event) {
  const file = event?.target?.files?.[0]
  if (event?.target) event.target.value = ''
  if (!file || busy.value || !props.canLink || !props.uploadKind) return
  error.value = ''
  notice.value = ''
  const startGeneration = generation
  const spaceId = props.spaceId
  phase.value = 'uploading'
  try {
    const result = await uploadEvidenceFile(spaceId, props.uploadKind, props.subjectType, props.subjectId, file)
    if (startGeneration !== generation || spaceId !== props.spaceId) return
    notice.value = t('librefinance', 'Saved as {path}', { path: String(result?.path ?? '') })
    loadLinked()
  } catch (cause) {
    if (startGeneration !== generation || spaceId !== props.spaceId) return
    error.value = uploadErrorMessage(cause) || failureMessage(cause)
  } finally {
    if (startGeneration === generation) phase.value = 'idle'
  }
}

async function choose() {
  if (busy.value || !props.canLink) return
  error.value = ''
  notice.value = ''
  // The context is captured before the picker opens: a result is only used for the very
  // record, workspace and generation it was started for.
  const startGeneration = generation
  const startSpace = props.spaceId
  const startType = props.subjectType
  const startSubject = props.subjectId
  const nodes = await pickFiles()
  if (startGeneration !== generation || startSpace !== props.spaceId
    || startType !== props.subjectType || startSubject !== props.subjectId || !props.canLink) {
    // Discard silently for state, but tell the actor nothing was selected for this record.
    if (startGeneration !== generation || startSpace !== props.spaceId
      || startType !== props.subjectType || startSubject !== props.subjectId) {
      notice.value = t('librefinance', 'The record changed while choosing files. The selection was discarded; nothing was linked.')
    }
    return
  }
  if (!nodes || !nodes.length) {
    notice.value = t('librefinance', 'No file was selected. Nothing was linked.')
    return
  }
  // Only the actual native node identity is used, never a name.
  const ids = nodes
    .filter(node => node && node.type !== 'folder')
    .map(node => Number(node.fileid))
    .filter(id => Number.isSafeInteger(id) && id > 0)
  if (!ids.length) {
    error.value = t('librefinance', 'The selection has no file that can be linked.')
    return
  }
  // Duplicates are kept on purpose: the server reports the same file picked twice as ambiguous.
  const unique = [...selectedIds.value, ...ids]
  if (unique.length > 50) {
    // Never drop files silently: the whole selection is refused so the batch stays exact.
    error.value = t('librefinance', 'At most 50 files can be linked in one batch. Nothing was added; choose fewer files.')
    return
  }
  selectedIds.value = unique
  preview.value = null
  await review()
}

async function review() {
  if (busy.value || !selectedIds.value.length) return
  const token = ++generation
  const spaceId = props.spaceId
  error.value = ''
  staleKind.value = ''
  phase.value = 'previewing'
  try {
    const result = await previewEvidenceLinks(spaceId, items.value)
    if (token !== generation || spaceId !== props.spaceId) return
    preview.value = result
    phase.value = 'review'
  } catch (cause) {
    if (token !== generation || spaceId !== props.spaceId) return
    handleFailure(cause)
  }
}

async function confirm(accepted) {
  if (busy.value || !preview.value || !accepted.length) return
  const token = ++generation
  const spaceId = props.spaceId
  const revision = preview.value.workspaceRevision
  error.value = ''
  phase.value = 'confirming'
  try {
    const result = await confirmEvidenceLinks(spaceId, revision, accepted)
    if (token !== generation || spaceId !== props.spaceId) return
    submissionUnknown = false
    const done = (result.results || []).filter(row => row.result === 'linked' && row.evidence)
    const refused = (result.results || []).length - done.length
    notice.value = refused
      ? t('librefinance', '{linked} linked, {refused} refused by the server.', { linked: done.length, refused }, { escape: false, sanitize: false })
      : t('librefinance', '{linked} file(s) linked as immutable evidence.', { linked: done.length }, { escape: false, sanitize: false })
    // Refused files stay selected so a new review (retry) can be offered for exactly them.
    const refusedRows = (result.results || []).filter(row => row.result !== 'linked')
    selectedIds.value = refusedRows.map(row => row.fileId)
    // Each refusal keeps its file ID and error code so the actor sees which file failed and why.
    refusedResults.value = refusedRows.map(row => ({ fileId: row.fileId, error: row.error ?? '' }))
    preview.value = null
    phase.value = 'idle'
    // Rows the server just confirmed are shown at once, even if the list reload fails.
    // The newest server answer wins by evidenceId; a redacted answer drops earlier details.
    const answers = new Map(done.map(row => {
      const evidence = row.evidence
      const shaped = evidence.sha256
        ? { ...evidence, checked: '' }
        : { evidenceId: evidence.evidenceId, state: evidence.state, status: 'unavailable', checked: 'redacted' }
      return [evidence.evidenceId, revokedIds.has(evidence.evidenceId) ? revokedRow(evidence.evidenceId) : shaped]
    }))
    for (const id of answers.keys()) markChanged(id)
    const known = new Set(linked.value.map(row => row.evidenceId))
    const added = [...answers.values()].filter(row => !known.has(row.evidenceId))
    confirmedRows = [...added.filter(row => row.checked !== 'redacted'),
      ...confirmedRows.filter(row => !answers.has(row.evidenceId))]
    linked.value = [...added, ...linked.value.map(row => answers.get(row.evidenceId) ?? row)]
    // The saved references come from the server, so a later reopen shows the same list.
    await loadLinked()
  } catch (cause) {
    if (token !== generation || spaceId !== props.spaceId) return
    const denied = handleFailure(cause)
    if (denied) return
    // Only an explicit domain refusal proves that nothing was written. No answer, a 5xx or a
    // gateway error (the server may have committed before the proxy failed) leaves the outcome
    // unknown, so the saved references are reloaded instead of claiming that nothing was linked.
    const status = Number(cause?.response?.status)
    const refusal = ['evidence_stale_workspace', 'evidence_stale_revision', 'file_not_found']
      .includes(evidenceErrorCode(cause))
    if (!refusal && (!cause?.response || !Number.isFinite(status) || status >= 500)) {
      submissionUnknown = true
      // The old preview token is not reused after an unknown outcome.
      preview.value = null
      phase.value = 'idle'
      // Set before and after the reload: a failing list request never replaces this warning,
      // and the saved references are not claimed as reloaded.
      error.value = unknownMessage()
      await loadLinked()
      if (token !== generation || spaceId !== props.spaceId) return
      if (submissionUnknown) error.value = unknownMessage()
    }
  }
}

// True after a confirmation whose outcome the client never learned.
let submissionUnknown = false

function cancel() {
  const unknown = submissionUnknown
  reset(true)
  submissionUnknown = false
  notice.value = unknown
    ? t('librefinance', 'Cancelled. The result of the last confirmation was unknown; check the saved references.')
    : t('librefinance', 'Cancelled. Nothing was linked.')
  if (unknown) loadLinked()
}

function kindLabel(evidence) {
  if (!evidence.kind) return '—'
  return evidence.kind === 'derivative'
    ? t('librefinance', 'Derived version')
    : t('librefinance', 'Original version')
}
function stateLabel(evidence) {
  if (evidence.state === 'revoked') return t('librefinance', 'Revoked')
  if (evidence.status === 'available') return t('librefinance', 'Available')
  if (evidence.status === 'unverified') return t('librefinance', 'Not yet verified')
  return t('librefinance', 'Unavailable')
}

async function refresh(index) {
  const current = linked.value[index]
  if (!current || busy.value) return
  const spaceId = props.spaceId
  const evidenceId = current.evidenceId
  // A revocation that finishes while this read is in flight must not be undone by it.
  const mark = mutationMark(evidenceId)
  // A local change (for example a redacted confirm answer) made while the read is pending wins.
  const changeMark = changedAt.get(evidenceId) ?? 0
  // Only the newest read of one reference may write: an older, slower answer is dropped.
  const seq = (refreshSeq.get(evidenceId) ?? 0) + 1
  refreshSeq.set(evidenceId, seq)
  // The start order lets a list snapshot supersede only reads that began before its request.
  readStart.set(evidenceId, ++orderClock)
  error.value = ''
  try {
    const fresh = await readEvidence(spaceId, evidenceId)
    if (spaceId !== props.spaceId || mutationMark(evidenceId) !== mark
      || (changedAt.get(evidenceId) ?? 0) !== changeMark
      || refreshSeq.get(evidenceId) !== seq) return
    const at = linked.value.findIndex(row => row.evidenceId === evidenceId)
    if (at < 0) return
    // The original hash recorded at link time is kept; a redacted answer drops details.
    const next = [...linked.value]
    next[at] = fresh.sha256
      ? { ...fresh, checked: 'ok' }
      : { evidenceId: fresh.evidenceId, state: fresh.state, status: 'unavailable', checked: 'redacted' }
    linked.value = next
    markChanged(evidenceId)
    // A redacted answer must not be undone by a retained confirmed row with details.
    confirmedRows = fresh.sha256
      ? confirmedRows.map(row => (row.evidenceId === evidenceId ? next[at] : row))
      : confirmedRows.filter(row => row.evidenceId !== evidenceId)
  } catch (cause) {
    if (spaceId !== props.spaceId) return
    if (!denyOnPermissionLoss(cause)) error.value = failureMessage(cause)
  }
}
async function revoke(index) {
  const current = linked.value[index]
  if (!current || busy.value || !props.canRevoke) return
  const spaceId = props.spaceId
  const evidenceId = current.evidenceId
  bumpMutation(evidenceId)
  error.value = ''
  try {
    await revokeEvidence(spaceId, evidenceId)
    bumpMutation(evidenceId)
    if (spaceId !== props.spaceId) return
    revokedIds.add(evidenceId)
    markChanged(evidenceId)
    confirmedRows = confirmedRows.filter(row => row.evidenceId !== evidenceId)
    const at = linked.value.findIndex(row => row.evidenceId === evidenceId)
    if (at < 0) return
    const next = [...linked.value]
    next[at] = revokedRow(evidenceId)
    linked.value = next
  } catch (cause) {
    bumpMutation(evidenceId)
    if (spaceId !== props.spaceId) return
    if (!denyOnPermissionLoss(cause)) error.value = failureMessage(cause)
  }
}
</script>

<template>
  <section class="lf-evidence-panel" data-testid="evidence-panel"
    :aria-label="t('librefinance', 'Evidence files')">
    <p v-if="subjectLabel"><strong>{{ t('librefinance', 'Selected record') }}:</strong>
      <span data-testid="evidence-subject">{{ subjectLabel }}</span></p>
    <NcNoteCard type="info">
      {{ t('librefinance', 'Selecting a file in Files does not grant financial or download permission. Only files you can already read are linked; the exact version and its SHA-256 are recorded and never change. Link only files that you are authorized to use as evidence for this record.') }}
    </NcNoteCard>
    <NcNoteCard v-if="!canLink" type="warning" role="status">
      {{ t('librefinance', 'You do not have permission to link evidence in this workspace.') }}
    </NcNoteCard>
    <NcNoteCard v-if="error" type="error" role="alert" data-testid="evidence-error">{{ error }}</NcNoteCard>
    <NcNoteCard v-if="notice" type="success" role="status" data-testid="evidence-notice">{{ notice }}</NcNoteCard>

    <NcNoteCard v-if="refusedResults.length" type="warning" role="status" data-testid="evidence-refused">
      <strong>{{ t('librefinance', 'Refused by the server') }}</strong>
      <ul>
        <li v-for="item in refusedResults" :key="item.fileId" data-testid="evidence-refused-item">
          {{ t('librefinance', 'File ID') }} <code>{{ item.fileId }}</code>: {{ refusalReason(item.error) }}
        </li>
      </ul>
    </NcNoteCard>

    <div v-if="canLink" class="lf-form-actions">
      <NcButton variant="secondary" type="button" data-testid="evidence-pick"
        :disabled="busy" @click="choose">
        {{ t('librefinance', 'Choose files from Files') }}
      </NcButton>
      <template v-if="uploadKind">
        <NcButton variant="primary" type="button" data-testid="evidence-upload"
          :disabled="busy" @click="pickUpload">
          {{ uploadKind === 'receipt' ? t('librefinance', 'Upload receipt') : t('librefinance', 'Upload document') }}
        </NcButton>
        <input ref="uploadInput" type="file" class="hidden-visually" data-testid="evidence-upload-input"
          @change="upload">
      </template>
      <NcButton v-if="selectedIds.length && !preview && phase === 'idle'" variant="tertiary"
        type="button" data-testid="evidence-retry" @click="review">
        {{ staleKind ? t('librefinance', 'Review again') : t('librefinance', 'Retry') }}
      </NcButton>
    </div>
    <p v-if="busy" role="status">
      <NcLoadingIcon :size="20" />
      {{ phase === 'previewing' ? t('librefinance', 'Checking files…') : phase === 'uploading' ? t('librefinance', 'Saving file…') : t('librefinance', 'Linking files…') }}
    </p>

    <EvidenceBulkPreview v-if="preview" :preview="preview" :subject-label="subjectLabel"
      :busy="busy" @confirm="confirm" @cancel="cancel" />

    <div v-if="linked.length" class="lf-table-scroll">
      <table class="lf-data-table" data-testid="evidence-linked">
        <thead><tr>
          <th scope="col">{{ t('librefinance', 'File ID') }}</th>
          <th scope="col">{{ t('librefinance', 'Version and SHA-256') }}</th>
          <th scope="col">{{ t('librefinance', 'Kind') }}</th>
          <th scope="col">{{ t('librefinance', 'Status') }}</th>
          <th scope="col">{{ t('librefinance', 'Actions') }}</th>
        </tr></thead>
        <tbody>
          <tr v-for="(item, index) in linked" :key="item.evidenceId" data-testid="evidence-linked-row">
            <td>{{ item.fileId ?? '—' }}</td>
            <td>
              <template v-if="item.sha256"><code>{{ item.versionId }}</code><br><code>{{ item.sha256 }}</code></template>
              <span v-else class="lf-muted">{{ t('librefinance', 'Details hidden: you no longer have access to this file.') }}</span>
            </td>
            <td>{{ kindLabel(item) }}</td>
            <td data-testid="evidence-state">{{ stateLabel(item) }}</td>
            <td class="lf-row-actions">
              <NcButton variant="tertiary" size="small" @click="refresh(index)">
                {{ t('librefinance', 'Check status') }}
              </NcButton>
              <NcButton v-if="canRevoke && item.state !== 'revoked'" variant="tertiary" size="small"
                @click="revoke(index)">{{ t('librefinance', 'Revoke link') }}</NcButton>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <!-- Outside the table: on a phone, its width would push the form off the screen. -->
    <section v-for="item in linked.filter(showSignature)" :key="item.evidenceId">
      <p><strong>{{ t('librefinance', 'File ID') }}: {{ item.fileId }}</strong></p>
      <EvidenceSignature :space-id="spaceId" :file="item" :request="signatureOf(item)"
        :available="signatures.available" :can-request="canLink" @changed="loadSignatures" />
    </section>
    <div class="lf-form-actions">
      <NcButton v-if="listFailed" variant="tertiary" type="button" data-testid="evidence-list-retry"
        @click="loadLinked()">
        {{ t('librefinance', 'Reload saved references') }}
      </NcButton>
      <NcButton v-if="hasMore" variant="tertiary" type="button" data-testid="evidence-load-more"
        :disabled="firstPagePending" @click="loadLinked(true)">
        {{ t('librefinance', 'Load more references') }}
      </NcButton>
    </div>
  </section>
</template>
