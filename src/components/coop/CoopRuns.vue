<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Monthly closing (legacy "Fechamento"): runs of a competence and their
// calculate, approve, supersede, publish, unpublish and payment batch actions.
import { formatInstant } from '../../date.js'
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import CoopRunDetail from './CoopRunDetail.vue'
import CoopStatement from './CoopStatement.vue'
import CoopPaymentBatch from './CoopPaymentBatch.vue'
import { coopProductionError, runActions } from '../../services/coopProductionApi.js'
import { statusClass, statusLabel } from './coopLabels.js'

const props = defineProps({ competence: { type: String, default: '' } })
const { api } = inject('lfCoop')
const runs = ref([])
const published = ref({})
const busy = ref(false)
const error = ref('')
const success = ref('')
const selectedRun = ref(null)
const statementMember = ref(null)
const confirm = ref(null)
const reason = ref('')
const supersede = ref(false)
const paying = ref(null)
let generation = 0

const approvedByCompetence = computed(() => Object.fromEntries(runs.value
  .filter(run => run.status === 'approved').map(run => [run.competence, run.id])))
function actions(run) {
  return runActions(run, {
    approvedRunId: approvedByCompetence.value[run.competence] ?? null,
    published: published.value[run.id] ?? null,
  })
}
function when(seconds) {
  return seconds ? formatInstant(seconds) : '—'
}

async function load() {
  const token = ++generation
  busy.value = true
  error.value = ''
  try {
    const result = await api.runs(props.competence || null)
    if (token !== generation) return
    runs.value = result.runs
    const states = {}
    // Publication state only matters for approved calculated runs.
    await Promise.all(result.runs.filter(run => run.status === 'approved' && run.source === 'calculated')
      .map(async run => {
        const list = await api.publications(run.id)
        // 'published' wins; a 'pending' publication had an unknown outcome and may be published again (replay) or withdrawn.
        const active = list.publications.map(p => p.status)
        states[run.id] = active.includes('published') ? 'published' : (active.includes('pending') ? 'pending' : null)
      }))
    if (token === generation) published.value = states
  } catch (cause) {
    if (token === generation) error.value = coopProductionError(cause)
  } finally {
    if (token === generation) busy.value = false
  }
}
async function act(work, message) {
  if (busy.value) return
  const token = ++generation
  busy.value = true
  error.value = ''
  success.value = ''
  try {
    await work()
    if (token !== generation) return
    success.value = message
  } catch (cause) {
    if (token === generation) error.value = coopProductionError(cause)
  } finally {
    if (token === generation) busy.value = false
  }
  await load()
}
function calculate() {
  if (!props.competence) return
  act(async () => {
    const result = await api.calculate(props.competence)
    selectedRun.value = result.run?.id ?? null
  }, t('librefinance', 'Competence calculated. Review the calculation memory before approving.'))
}
function ask(kind, run) {
  reason.value = ''
  // Replacing an approved run needs an explicit choice in the dialog.
  supersede.value = false
  confirm.value = { kind, run }
}
const confirmText = computed(() => {
  const kind = confirm.value?.kind
  if (kind === 'approve') return t('librefinance', 'Approving makes the run immutable and closes the competence: hours and overrides of the entries it read can no longer change.')
  if (kind === 'supersede') return t('librefinance', 'The competence already has an approved run. Approving this run supersedes it. A published run must be withdrawn first.')
  if (kind === 'publish') return t('librefinance', 'Publishing creates LibreFinance bills (payables) for each member, FRRA and withheld taxes from this run.')
  return t('librefinance', 'Withdrawing voids the unpaid bills of the publication. Paid or settled bills prevent the withdrawal.')
})
function run() {
  const { kind, run: target } = confirm.value
  if ((kind === 'unpublish' && reason.value.trim() === '') || (kind === 'supersede' && !supersede.value)) return
  confirm.value = null
  if (kind === 'approve' || kind === 'supersede') {
    act(() => api.approve(target.id, kind === 'supersede'), t('librefinance', 'Run approved.'))
  } else if (kind === 'publish') {
    act(() => api.publish(target.id), t('librefinance', 'Run published as bills.'))
  } else {
    act(() => api.unpublish(target.id, reason.value), t('librefinance', 'Publication withdrawn.'))
  }
}
watch(() => props.competence, () => { selectedRun.value = null; statementMember.value = null; load() }, { immediate: true })
onBeforeUnmount(() => { ++generation })
</script>
<template>
  <div>
    <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
    <NcNoteCard v-if="success" type="success" role="status">{{ success }}</NcNoteCard>
    <CoopStatement v-if="selectedRun && statementMember" :run-id="selectedRun" :member-id="statementMember"
      @close="statementMember = null" />
    <CoopRunDetail v-else-if="selectedRun" :key="selectedRun" :run-id="selectedRun"
      @close="selectedRun = null" @statement="statementMember = $event" />
    <section v-else class="lf-surface" data-testid="coop-runs">
      <div class="lf-section-heading">
        <h2>{{ t('librefinance', 'Production runs') }}</h2>
        <NcButton variant="primary" :disabled="busy || !competence" data-testid="coop-calculate" @click="calculate">
          {{ t('librefinance', 'Calculate competence') }}
        </NcButton>
      </div>
      <p class="lf-muted">{{ t('librefinance', 'A run calculates the worked month from the receipts, costs and expenses of the next month. The same inputs return the same run.') }}</p>
      <div v-if="runs.length" class="lf-table-scroll">
        <table class="lf-data-table">
          <thead><tr>
            <th>{{ t('librefinance', 'Run') }}</th>
            <th>{{ t('librefinance', 'Worked month') }}</th>
            <th>{{ t('librefinance', 'Revenue month') }}</th>
            <th>{{ t('librefinance', 'Status') }}</th>
            <th>{{ t('librefinance', 'Source') }}</th>
            <th>{{ t('librefinance', 'Calculated at') }}</th>
            <th>{{ t('librefinance', 'Actions') }}</th>
          </tr></thead>
          <tbody>
            <tr v-for="row in runs" :key="row.id">
              <td class="lf-code">#{{ row.id }}</td>
              <td>{{ row.competence }}</td>
              <td>{{ row.revenueCompetence }}</td>
              <td>
                <span :class="statusClass(row.status)">{{ statusLabel(row.status) }}</span>
                <span v-if="published[row.id] === 'published'" class="lf-state lf-state-good"> · {{ statusLabel('published') }}</span>
                <span v-else-if="published[row.id] === 'pending'" class="lf-muted"> · {{ t('librefinance', 'Publication pending') }}</span>
                <span v-if="row.blockers.length" class="lf-muted"> · {{ t('librefinance', 'Blockers: {count}', { count: row.blockers.length }) }}</span>
              </td>
              <td>{{ row.source === 'imported' ? t('librefinance', 'Imported') + (row.importSource ? ' (' + row.importSource + ')' : '') : t('librefinance', 'Calculated') }}</td>
              <td>{{ when(row.createdAt) }}</td>
              <td class="lf-coop-actions">
                <NcButton variant="tertiary" @click="selectedRun = row.id">{{ t('librefinance', 'Calculation memory') }}</NcButton>
                <NcButton v-if="actions(row).approve && !actions(row).supersede" :disabled="busy" @click="ask('approve', row)">{{ t('librefinance', 'Approve') }}</NcButton>
                <NcButton v-if="actions(row).supersede" :disabled="busy" @click="ask('supersede', row)">{{ t('librefinance', 'Approve and supersede') }}</NcButton>
                <NcButton v-if="actions(row).publish" :disabled="busy" @click="ask('publish', row)">{{ t('librefinance', 'Publish') }}</NcButton>
                <NcButton v-if="actions(row).unpublish" :disabled="busy" @click="ask('unpublish', row)">{{ t('librefinance', 'Withdraw publication') }}</NcButton>
                <NcButton v-if="actions(row).payBatch" :disabled="busy" data-testid="coop-pay-batch" @click="paying = row">{{ t('librefinance', 'Generate payment batch') }}</NcButton>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <NcEmptyContent v-else-if="!busy" :name="t('librefinance', 'No runs')"
        :description="t('librefinance', 'Calculate the competence after importing the hours.')" />
    </section>
    <CoopPaymentBatch v-if="paying" :run="paying" @close="paying = null" />
    <NcDialog v-if="confirm" :open="true" size="normal" content-classes="lf-finance-dialog-content"
      :name="t('librefinance', 'Confirm run #{id}', { id: confirm.run.id })" @update:open="$event || (confirm = null)">
      <form class="lf-dialog-form" @submit.prevent="run">
        <NcNoteCard type="warning">{{ confirmText }}</NcNoteCard>
        <p>{{ t('librefinance', 'Worked month') }}: <strong>{{ confirm.run.competence }}</strong></p>
        <NcCheckboxRadioSwitch v-if="confirm.kind === 'supersede'" v-model="supersede" type="checkbox">
          {{ t('librefinance', 'Supersede the approved run of this competence') }}
        </NcCheckboxRadioSwitch>
        <NcTextField v-if="confirm.kind === 'unpublish'" v-model="reason" :label="t('librefinance', 'Reason')"
          required maxlength="500" />
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="confirm = null">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton variant="primary" type="submit"
            :disabled="(confirm.kind === 'supersede' && !supersede) || (confirm.kind === 'unpublish' && !reason.trim())">
            {{ t('librefinance', 'Confirm') }}
          </NcButton>
        </div>
      </form>
    </NcDialog>
  </div>
</template>
<style scoped>
.lf-coop-actions { display: flex; flex-wrap: wrap; gap: 4px; }
</style>
