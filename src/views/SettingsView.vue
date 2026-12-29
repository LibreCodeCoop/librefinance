<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, onMounted, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import { mdiAccountPlusOutline, mdiAccountRemoveOutline, mdiPuzzleOutline } from '@mdi/js'
import LfSelect from '../components/LfSelect.vue'
import LfPageHeader from '../components/LfPageHeader.vue'
import FieldStudioManager from '../components/FieldStudioManager.vue'
import PaymentMethodsManager from '../components/PaymentMethodsManager.vue'
import FileSettingsManager from '../components/FileSettingsManager.vue'
import PortalSettingsManager from '../components/PortalSettingsManager.vue'
import YearEndClosingDialog from '../components/YearEndClosingDialog.vue'
import { financeApi, financeError } from '../services/api.js'
const w=inject('lfWorkspace')
const {activeId, manager, members, membersGrantRevision, canManageMembers, groupGrants, modules,
  shareUid, shareRole, groupGid, groupRole, shareUser, shareGroup,
  toggleModule, refreshCurrent, busy}=w
const props = defineProps({
  sectionKey: { type: String, default: 'access' },
})
const sections = {
  access: {
    panel: 'access', title: t('librefinance', 'Access and sharing'),
    description: t('librefinance', 'Define who can view and operate this financial workspace.'),
  },
  fields: {
    panel: 'fields', title: t('librefinance', 'Custom fields'),
    description: t('librefinance', 'Customize records according to the data used by the organization.'),
  },
  paymentMethods: {
    panel: 'payments', title: t('librefinance', 'Payment methods'),
    description: t('librefinance', 'Manage payment methods available for entries.'),
  },
  fileSettings: {
    panel: 'files', title: t('librefinance', 'Files and receipt numbers'),
    description: t('librefinance', 'Choose where receipts, supplier documents and NFS-e files are saved in Nextcloud, and how receipts are numbered.'),
  },
  portalSettings: {
    panel: 'portal', title: t('librefinance', 'Portal and home widgets'),
    description: t('librefinance', 'Grant cooperative members and clients a view of their own documents, and choose the home widgets of each profile.'),
  },
  modules: {
    panel: 'modules', title: t('librefinance', 'Installed features'),
    description: t('librefinance', 'Activate or deactivate the features available in this financial workspace.'),
  },
}
const coreModuleLabels = {
  librefinance_banking: { name: t('librefinance', 'Banking and reconciliation'), description: t('librefinance', 'Bank statements, transfers and reconciliation') },
  librefinance_obligations: { name: t('librefinance', 'Payables and receivables'), description: t('librefinance', 'Bills, obligations, due dates and settlements') },
  librefinance_invoicing: { name: t('librefinance', 'Sales, purchases and taxes'), description: t('librefinance', 'Commercial invoices and jurisdiction-specific tax rules') },
  librefinance_reports: { name: t('librefinance', 'Financial reports'), description: t('librefinance', 'Profit and loss, cash flow, trial balance and saved reports') },
  librefinance_import: { name: t('librefinance', 'Data import and migration'), description: t('librefinance', 'Approved imports, source identity mapping and reconciliation') },
}
const current = computed(() => sections[props.sectionKey] || sections.access)
const section = computed(() => current.value.panel)
const shareDialog=ref('')
const removeTarget=ref(null)
const governanceGroup=ref(null)
const canChangeGroupGrants=ref(false)
const canGrantManager=ref(false)
let governanceRequest=0
async function loadGovernance() {
  const token=++governanceRequest
  governanceGroup.value=null
  canChangeGroupGrants.value=false
  canGrantManager.value=false
  if (!activeId.value) return
  const target=Number(activeId.value)
  try {
    const data=await financeApi('librefinance',target,'/governance')
    if (token!==governanceRequest || target!==Number(activeId.value)) return
    governanceGroup.value=data.governanceGroup
    canChangeGroupGrants.value=Boolean(data.canChangeGroupGrants)
    canGrantManager.value=Boolean(data.canGrantManager)
  } catch {}
}
onMounted(loadGovernance)
watch(activeId,loadGovernance)
onBeforeUnmount(()=>{governanceRequest++})
const problem=ref('')
const removing=ref(false)
const selectedRole=computed({
  get:()=>shareDialog.value==='member'?shareRole.value:groupRole.value,
  set:(value)=>{if(shareDialog.value==='member')shareRole.value=value;else groupRole.value=value},
})
const roleLabels = {
  owner: t('librefinance', 'Owner'),
  manager: t('librefinance', 'Manager'),
  operator: t('librefinance', 'Operator'),
  auditor: t('librefinance', 'Auditor'),
  viewer: t('librefinance', 'Viewer'),
}
const roles=computed(()=>[
  {value:'viewer',label:t('librefinance', 'Viewer')},{value:'auditor',label:t('librefinance', 'Auditor')},
  {value:'operator',label:t('librefinance', 'Operator')},
  ...(canGrantManager.value?[{value:'manager',label:t('librefinance', 'Manager')}]:[]),
])
async function share() {
  if (!shareDialog.value) return
  if (shareDialog.value==='member' && !shareUid.value.trim()) return
  if (shareDialog.value==='group' && !groupGid.value.trim()) return
  if (shareDialog.value==='member') await shareUser()
  else await shareGroup()
  if (!w.error.value) shareDialog.value=''
}
// Accounting periods (administrators only). Definitions never block posting; a
// closed period denies new entries dated inside it. All state comes from the server.
const fiscalYears = ref([])
const fiscalLoaded = ref(false)
const fiscalProblem = ref('')
const fiscalBusy = ref(false)
const fiscalForm = ref(null)
const fiscalDelete = ref(null)
const fiscalClosure = ref(null)
const fiscalReopen = ref(null)
const fiscalResult = ref(null)
let fiscalRequest = 0
const fiscalStale = ['revision_conflict', 'fiscal_period_already_closed', 'fiscal_period_not_closed']
const fiscalMessages = {
  fiscal_year_overlap: () => t('librefinance', 'The dates overlap another fiscal year.'),
  fiscal_period_overlap: () => t('librefinance', 'The dates overlap another period.'),
  fiscal_key_conflict: () => t('librefinance', 'This key is already used in the workspace.'),
  fiscal_year_not_draft: () => t('librefinance', 'A prepared year is read-only. Return it to draft to change it.'),
  fiscal_year_not_prepared: () => t('librefinance', 'The year is not prepared.'),
  fiscal_year_not_contiguous: () => t('librefinance', 'Periods must cover the whole year without gaps or overlaps.'),
  fiscal_period_outside_year: () => t('librefinance', 'The dates must stay inside the fiscal year.'),
  fiscal_period_limit: () => t('librefinance', 'The year has reached the period limit.'),
  invalid_fiscal_date: () => t('librefinance', 'Use valid calendar dates.'),
  invalid_fiscal_range: () => t('librefinance', 'The end date must not be before the start date.'),
  invalid_fiscal_key: () => t('librefinance', 'Use lowercase letters, digits, dots, hyphens or underscores for the key.'),
  invalid_fiscal_label: () => t('librefinance', 'Enter a label of up to 120 characters.'),
  revision_conflict: () => t('librefinance', 'The definitions changed. The list was refreshed; review it and try again.'),
  fiscal_period_closed: () => t('librefinance', 'This period is closed. Reopen it with a reason, or post the correction in an open period.'),
  fiscal_period_already_closed: () => t('librefinance', 'The period is already closed. The list was refreshed.'),
  fiscal_period_not_closed: () => t('librefinance', 'The period is already open. The list was refreshed.'),
  fiscal_year_has_closed_periods: () => t('librefinance', 'Reopen the closed periods before returning the year to draft.'),
  invalid_fiscal_reason: () => t('librefinance', 'Enter a reason of up to 255 characters.'),
}
const fiscalError = (e) => {
  const code = e.response?.data?.error
  return (fiscalMessages[code]?.() ?? financeError(e))
}
async function loadFiscal() {
  const token = ++fiscalRequest
  fiscalYears.value = []
  fiscalLoaded.value = false
  fiscalProblem.value = ''
  if (!activeId.value || !manager.value) return
  const target = Number(activeId.value)
  try {
    const years = []
    let after = 0
    do {
      const page = await financeApi('librefinance', target, '/fiscal-years?afterId=' + after)
      if (token !== fiscalRequest || target !== Number(activeId.value)) return
      years.push(...page.years)
      after = page.nextAfterId
    } while (after !== null && years.length < 500)
    fiscalYears.value = years
    fiscalLoaded.value = true
  } catch (e) {
    if (token === fiscalRequest) fiscalProblem.value = fiscalError(e)
  }
}
onMounted(loadFiscal)
watch([activeId, manager], loadFiscal)
onBeforeUnmount(() => { fiscalRequest++ })
function openFiscalForm(kind, mode, year, item) {
  fiscalProblem.value = ''
  fiscalForm.value = {
    kind, mode, year, item,
    key: item?.key ?? '', label: item?.label ?? '',
    startsOn: item?.startsOn ?? '', endsOn: item?.endsOn ?? '',
  }
}
async function fiscalCall(path, method, body) {
  if (fiscalBusy.value) return false
  fiscalBusy.value = true
  fiscalProblem.value = ''
  const initiatingForm = fiscalForm.value
  const initiatingDelete = fiscalDelete.value
  const initiatingClosure = fiscalClosure.value
  try {
    await financeApi('librefinance', activeId.value, path, method, body)
    await loadFiscal()
    return true
  } catch (e) {
    const message = fiscalError(e)
    if (fiscalStale.includes(e.response?.data?.error)) {
      // Targets hold pre-refresh revisions; require reopening from the refreshed list.
      // Clear only the dialogs that initiated this request; keep replacements.
      if (fiscalForm.value === initiatingForm) fiscalForm.value = null
      if (fiscalDelete.value === initiatingDelete) fiscalDelete.value = null
      if (fiscalClosure.value === initiatingClosure) fiscalClosure.value = null
      await loadFiscal()
    }
    fiscalProblem.value = message
    return false
  } finally {
    fiscalBusy.value = false
  }
}
async function saveFiscalForm() {
  const f = fiscalForm.value
  if (!f) return
  const dates = { startsOn: f.startsOn, endsOn: f.endsOn }
  let ok
  if (f.kind === 'year' && f.mode === 'create') {
    ok = await fiscalCall('/fiscal-years', 'POST', { key: f.key.trim(), label: f.label, ...dates })
  } else if (f.kind === 'year') {
    ok = await fiscalCall('/fiscal-years/' + f.item.id, 'PUT',
      { label: f.label, ...dates, expectedRevision: f.item.revision })
  } else if (f.mode === 'create') {
    ok = await fiscalCall('/fiscal-years/' + f.year.id + '/periods', 'POST',
      { key: f.key.trim(), label: f.label, ...dates, expectedRevision: f.year.revision })
  } else {
    ok = await fiscalCall('/fiscal-periods/' + f.item.id, 'PUT',
      { label: f.label, ...dates, expectedRevision: f.item.revision })
  }
  if (ok && fiscalForm.value === f) fiscalForm.value = null
}
const prepareFiscalYear = (year) => fiscalCall('/fiscal-years/' + year.id + '/prepare', 'POST', { expectedRevision: year.revision })
async function reopenFiscalYear() {
  const year = fiscalReopen.value
  if (!year) return
  await fiscalCall('/fiscal-years/' + year.id + '/reopen', 'POST', { expectedRevision: year.revision })
  // A failure is explained on the page, beside the refreshed list.
  if (fiscalReopen.value === year) fiscalReopen.value = null
}
function openFiscalClosure(mode, year, period) {
  fiscalProblem.value = ''
  fiscalClosure.value = { mode, year, period, reason: '' }
}
async function confirmFiscalClosure() {
  const c = fiscalClosure.value
  if (!c) return
  const ok = await fiscalCall('/fiscal-periods/' + c.period.id + '/' + c.mode, 'POST',
    { expectedRevision: c.period.revision, reason: c.reason })
  if (ok && fiscalClosure.value === c) fiscalClosure.value = null
}
const hasClosedPeriod = (year) => year.periods.some((period) => period.status === 'closed')
async function confirmFiscalDelete() {
  const target = fiscalDelete.value
  if (!target) return
  const path = target.kind === 'year' ? '/fiscal-years/' + target.item.id : '/fiscal-periods/' + target.item.id
  if (await fiscalCall(path + '?expectedRevision=' + target.item.revision, 'DELETE') && fiscalDelete.value === target) fiscalDelete.value = null
}
async function confirmRemoval() {
  if (!removeTarget.value || removing.value) return
  removing.value=true
  problem.value=''
  try {
    const target=removeTarget.value
    const expected = target.type === 'member' && Number.isSafeInteger(membersGrantRevision.value)
      ? '?expectedRevision=' + membersGrantRevision.value : ''
    await financeApi('librefinance',activeId.value,
      '/' + (target.type==='member'?'members/':'groups/') + encodeURIComponent(target.id) + expected,'DELETE')
    removeTarget.value=null
    await refreshCurrent()
  } catch(e) {
    if (e.response?.data?.error === 'revision_conflict') {
      try { await refreshCurrent() } catch { /* Keep the original failure visible. */ }
      problem.value = t('librefinance', 'Access grants changed. Check the refreshed list before revoking again.')
    } else {
      problem.value = financeError(e)
    }
  } finally {removing.value=false}
}
</script>
<template>
  <div class="lf-view">
    <LfPageHeader :title="current.title" :eyebrow="t('librefinance', 'MANAGE')"
      :description="current.description" />
    <section v-if="section==='access'" class="lf-surface">
      <div class="lf-section-heading"><div><h2>{{ t('librefinance', 'Workspace access') }}</h2>
        <p>{{ t('librefinance', 'People and groups with access to this workspace. Administrators of the server or of a group may also open workspaces they manage.') }}</p></div>
        <div class="lf-header-actions">
          <NcButton v-if="canManageMembers" variant="secondary" @click="shareDialog='member'">
            <template #icon><NcIconSvgWrapper :path="mdiAccountPlusOutline" :size="20" /></template>
            {{ t('librefinance', 'User') }}
          </NcButton>
          <NcButton v-if="canChangeGroupGrants" variant="secondary" @click="shareDialog='group'">{{ t('librefinance', 'Group') }}</NcButton>
        </div>
      </div>
      <NcNoteCard v-if="!canManageMembers" type="info">
        {{ t('librefinance', 'Only users with financial role management permission can grant or revoke individual access. Environment administrators do not automatically receive this permission.') }}
      </NcNoteCard>
      <NcNoteCard v-if="governanceGroup" type="info">
        {{ t('librefinance', 'This context is administered by Nextcloud group {name}. Delegated administrators can grant access only to users belonging to the authorized group.', { name: governanceGroup }, { escape: false, sanitize: false }) }}
      </NcNoteCard>
      <div v-if="members.length || groupGrants.length" class="lf-table-scroll">
        <table class="lf-data-table">
          <thead><tr><th>{{ t('librefinance', 'Type') }}</th>
            <th>{{ t('librefinance', 'Name') }}</th>
            <th>{{ t('librefinance', 'Permission') }}</th>
            <th>{{ t('librefinance', 'Actions') }}</th></tr></thead>
          <tbody>
            <tr v-for="member in members" :key="'user-'+member.uid">
              <td>{{ t('librefinance', 'User') }}</td><td><strong>{{ member.displayName || member.uid }}</strong>
                <small v-if="member.displayName && member.displayName !== member.uid" class="lf-muted">{{ member.uid }}</small></td><td :data-role="member.role">{{ roleLabels[member.role] || member.role }}</td>
              <td><NcButton v-if="canManageMembers && member.role!=='owner'" variant="tertiary"
                :aria-label="t('librefinance', 'Revoke access for {name}', { name: member.uid }, { escape: false, sanitize: false })"
                @click="removeTarget={type:'member',id:member.uid}">
                <template #icon><NcIconSvgWrapper :path="mdiAccountRemoveOutline" :size="20" /></template>
              </NcButton></td>
            </tr>
            <tr v-for="group in groupGrants" :key="'group-'+group.group_gid">
              <td>{{ t('librefinance', 'Group') }}</td><td><strong>{{group.group_gid}}</strong></td><td :data-role="group.role">{{ roleLabels[group.role] || group.role }}</td>
              <td><NcButton v-if="canChangeGroupGrants" variant="tertiary"
                :aria-label="t('librefinance', 'Revoke access for group {name}', { name: group.group_gid }, { escape: false, sanitize: false })"
                @click="removeTarget={type:'group',id:group.group_gid}">
                <template #icon><NcIconSvgWrapper :path="mdiAccountRemoveOutline" :size="20" /></template>
              </NcButton></td>
            </tr>
          </tbody>
        </table>
      </div>
      <NcEmptyContent v-else :name="t('librefinance', 'No other access grants')"
        :description="t('librefinance', 'Invite people or groups when you need to collaborate.')" />
    </section>
    <section v-if="section==='access' && manager" class="lf-surface" data-testid="fiscal-periods">
      <div class="lf-section-heading"><div><h2>{{ t('librefinance', 'Fiscal periods') }}</h2>
        <p>{{ t('librefinance', 'Versioned accounting period definitions with inclusive start and end dates. They are separate from bank review periods, due dates and agreement eligibility.') }}</p></div>
        <div class="lf-header-actions">
          <NcButton variant="secondary" data-testid="fiscal-year-create" @click="openFiscalForm('year','create')">
            {{ t('librefinance', 'New fiscal year') }}
          </NcButton>
        </div>
      </div>
      <NcNoteCard type="info" data-testid="fiscal-notice">
        {{ t('librefinance', 'Defining or preparing a period does not block posting. Closing a prepared period denies new entries dated inside it until a manager reopens it with a reason; existing entries are never changed.') }}
      </NcNoteCard>
      <NcNoteCard v-if="fiscalProblem && !fiscalForm && !fiscalDelete && !fiscalClosure" type="error" role="alert">{{ fiscalProblem }}</NcNoteCard>
      <div v-for="year in fiscalYears" :key="year.id" class="lf-settings-module" :data-fiscal-year="year.key">
        <div class="lf-module-descriptor">
          <div><strong>{{ year.label }}</strong>
            <small>{{ year.startsOn }} – {{ year.endsOn }}</small>
            <small>{{ year.status === 'draft' ? t('librefinance', 'Draft') : t('librefinance', 'Prepared for closure') }}
              · {{ year.contiguous ? t('librefinance', 'Periods cover the whole year') : t('librefinance', 'Periods do not yet cover the whole year') }}</small>
            <table v-if="year.periods.length" class="lf-data-table">
              <thead><tr><th>{{ t('librefinance', 'Key') }}</th><th>{{ t('librefinance', 'Label') }}</th>
                <th>{{ t('librefinance', 'Starts on') }}</th><th>{{ t('librefinance', 'Ends on') }}</th>
                <th>{{ t('librefinance', 'Status') }}</th>
                <th>{{ t('librefinance', 'Actions') }}</th></tr></thead>
              <tbody>
                <tr v-for="period in year.periods" :key="period.id" :data-fiscal-period="period.key"
                  :data-fiscal-status="period.status">
                  <td>{{ period.key }}</td><td>{{ period.label }}</td><td>{{ period.startsOn }}</td><td>{{ period.endsOn }}</td>
                  <td data-testid="fiscal-period-status">
                    <strong>{{ period.status === 'closed' ? t('librefinance', 'Closed to posting') : t('librefinance', 'Open for posting') }}</strong>
                    <template v-if="period.status === 'closed'">
                      <small>{{ t('librefinance', 'Closed by {user}; cutoff {cutoff}; revision {revision}', { user: period.closedBy, cutoff: period.cutoff, revision: period.closeRevision }, { escape: false, sanitize: false }) }}</small>
                      <small>{{ t('librefinance', 'Reason: {reason}', { reason: period.reason }, { escape: false, sanitize: false }) }}</small>
                    </template>
                  </td>
                  <td v-if="year.status === 'draft'">
                    <NcButton variant="tertiary" @click="openFiscalForm('period','edit',year,period)">{{ t('librefinance', 'Edit') }}</NcButton>
                    <NcButton variant="tertiary" @click="fiscalDelete={kind:'period',item:period}">{{ t('librefinance', 'Delete') }}</NcButton>
                  </td>
                  <td v-else>
                    <NcButton v-if="period.status === 'closed'" variant="secondary" :disabled="fiscalBusy"
                      data-testid="fiscal-period-reopen" @click="openFiscalClosure('reopen', year, period)">
                      {{ t('librefinance', 'Reopen period') }}
                    </NcButton>
                    <NcButton v-else variant="secondary" :disabled="fiscalBusy"
                      data-testid="fiscal-period-close" @click="openFiscalClosure('close', year, period)">
                      {{ t('librefinance', 'Close period') }}
                    </NcButton>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
        <div class="lf-header-actions">
          <template v-if="year.status === 'draft'">
            <NcButton variant="tertiary" @click="openFiscalForm('year','edit',year,year)">{{ t('librefinance', 'Edit') }}</NcButton>
            <NcButton variant="secondary" @click="openFiscalForm('period','create',year)">{{ t('librefinance', 'Add period') }}</NcButton>
            <NcButton variant="primary" :disabled="fiscalBusy || !year.contiguous" data-testid="fiscal-year-prepare"
              @click="prepareFiscalYear(year)">{{ t('librefinance', 'Prepare for closure') }}</NcButton>
            <NcButton variant="tertiary" data-testid="fiscal-year-delete" @click="fiscalDelete={kind:'year',item:year}">{{ t('librefinance', 'Delete') }}</NcButton>
          </template>
          <template v-else>
            <NcButton variant="primary" :disabled="fiscalBusy" data-testid="fiscal-year-close-result" @click="fiscalResult = year">
              {{ t('librefinance', 'Close result') }}
            </NcButton>
            <NcButton variant="secondary" :disabled="fiscalBusy || hasClosedPeriod(year)" @click="fiscalReopen = year">
              {{ t('librefinance', 'Return to draft') }}
            </NcButton>
          </template>
        </div>
      </div>
      <NcEmptyContent v-if="fiscalLoaded && !fiscalYears.length" :name="t('librefinance', 'No fiscal years defined')"
        :description="t('librefinance', 'Create a fiscal year, then add contiguous periods inside it.')" />
    </section>
    <NcDialog content-classes="lf-finance-dialog-content" :open="Boolean(fiscalForm)"
      :name="fiscalForm?.kind === 'year' ? (fiscalForm.mode === 'create' ? t('librefinance', 'New fiscal year') : t('librefinance', 'Edit fiscal year')) : (fiscalForm?.mode === 'create' ? t('librefinance', 'Add period') : t('librefinance', 'Edit period'))"
      @update:open="fiscalForm = $event ? fiscalForm : null">
      <form v-if="fiscalForm" class="lf-dialog-form" @submit.prevent="saveFiscalForm">
        <NcTextField v-if="fiscalForm.mode === 'create'" v-model="fiscalForm.key" :label="t('librefinance', 'Key')" required />
        <NcTextField v-model="fiscalForm.label" :label="t('librefinance', 'Label')" required />
        <NcTextField v-model="fiscalForm.startsOn" type="date" :label="t('librefinance', 'Starts on')" required />
        <NcTextField v-model="fiscalForm.endsOn" type="date" :label="t('librefinance', 'Ends on')" required />
        <NcNoteCard v-if="fiscalProblem" type="error" role="alert">{{ fiscalProblem }}</NcNoteCard>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="fiscalForm = null">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton variant="primary" type="submit" :disabled="fiscalBusy">{{ t('librefinance', 'Save') }}</NcButton>
        </div>
      </form>
    </NcDialog>
    <NcDialog content-classes="lf-finance-dialog-content" :open="Boolean(fiscalClosure)"
      :name="fiscalClosure?.mode === 'reopen' ? t('librefinance', 'Reopen period') : t('librefinance', 'Close period')"
      @update:open="fiscalClosure = $event ? fiscalClosure : null">
      <form v-if="fiscalClosure" class="lf-dialog-form" data-testid="fiscal-closure-dialog" @submit.prevent="confirmFiscalClosure">
        <p v-if="fiscalClosure.mode === 'close'">{{ t('librefinance', 'Closing {name} denies new entries dated from {start} to {end}. Existing entries are not changed; correct them with a reversal or adjustment in an open period.', { name: fiscalClosure.period.label, start: fiscalClosure.period.startsOn, end: fiscalClosure.period.endsOn }, { escape: false, sanitize: false }) }}</p>
        <p v-else>{{ t('librefinance', 'Reopening {name} allows new entries dated inside it again. The action is recorded in the audit trail and grants no additional access.', { name: fiscalClosure.period.label }, { escape: false, sanitize: false }) }}</p>
        <NcTextField v-model="fiscalClosure.reason" :label="t('librefinance', 'Reason')" maxlength="255" required />
        <NcNoteCard v-if="fiscalProblem" type="error" role="alert">{{ fiscalProblem }}</NcNoteCard>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="fiscalClosure = null">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton variant="primary" type="submit" :disabled="fiscalBusy || !fiscalClosure.reason.trim()"
            data-testid="fiscal-closure-confirm">
            {{ fiscalClosure.mode === 'reopen' ? t('librefinance', 'Reopen period') : t('librefinance', 'Close period') }}
          </NcButton>
        </div>
      </form>
    </NcDialog>
    <YearEndClosingDialog :year="fiscalResult" @close="fiscalResult = null" />
    <NcDialog content-classes="lf-finance-dialog-content" :open="Boolean(fiscalReopen)" :name="t('librefinance', 'Return year to draft')"
      @update:open="fiscalReopen = $event ? fiscalReopen : null">
      <div v-if="fiscalReopen" class="lf-dialog-form">
        <p>{{ t('librefinance', 'The definitions of {name} can be changed again. If the result of the year was closed, that closing is reversed.', { name: fiscalReopen.label }, { escape: false, sanitize: false }) }}</p>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="fiscalReopen = null">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton variant="primary" :disabled="fiscalBusy" data-testid="fiscal-year-reopen-confirm" @click="reopenFiscalYear">
            {{ t('librefinance', 'Return to draft') }}
          </NcButton>
        </div>
      </div>
    </NcDialog>
    <NcDialog content-classes="lf-finance-dialog-content" :open="Boolean(fiscalDelete)" :name="t('librefinance', 'Delete definition')"
      @update:open="fiscalDelete = $event ? fiscalDelete : null">
      <div v-if="fiscalDelete" class="lf-dialog-form">
        <p>{{ t('librefinance', 'Delete the definition {name}? Posted entries are not affected.', { name: fiscalDelete.item.label }, { escape: false, sanitize: false }) }}</p>
        <NcNoteCard v-if="fiscalProblem" type="error" role="alert">{{ fiscalProblem }}</NcNoteCard>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="fiscalDelete = null">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton variant="error" :disabled="fiscalBusy" data-testid="fiscal-delete-confirm" @click="confirmFiscalDelete">
            {{ t('librefinance', 'Delete') }}
          </NcButton>
        </div>
      </div>
    </NcDialog>
    <section v-if="section==='fields'" class="lf-surface">
      <FieldStudioManager />
    </section>
    <section v-if="section==='payments'" class="lf-surface">
      <PaymentMethodsManager />
    </section>
    <section v-if="section==='files'" class="lf-surface">
      <FileSettingsManager />
    </section>
    <section v-if="section==='portal'" class="lf-surface">
      <PortalSettingsManager />
    </section>
    <section v-if="section==='modules'" class="lf-surface">
      <div class="lf-section-heading"><h2>{{ t('librefinance', 'Available features') }}</h2>
        <p>{{ t('librefinance', 'LibreFinance capabilities installed by the Nextcloud administrator.') }}</p></div>
      <NcNoteCard type="info">
        {{ t('librefinance', 'Activating a feature in this workspace does not install new code or grant additional permission. Regional apps such as NFS-e remain optional.') }}
      </NcNoteCard>
      <div v-for="module in modules" :key="module.id" class="lf-settings-module" :data-module-id="module.id">
        <div class="lf-module-descriptor">
          <NcIconSvgWrapper :path="mdiPuzzleOutline" :size="22" />
          <div><strong>{{ coreModuleLabels[module.id]?.name || module.name }}</strong><small>{{ coreModuleLabels[module.id]?.description || module.description }}</small>
            <small v-if="module.blockedByPolicy">
              {{ t('librefinance', 'Blocked by administrative policy. Local activation does not remove the restriction.') }}
            </small>
            <small v-else>{{module.enabled?t('librefinance', 'Available in this workspace'):t('librefinance', 'Deactivated in this workspace')}}</small></div>
        </div>
        <NcButton :disabled="busy || !manager || module.blockedByPolicy"
          :variant="module.enabled?'tertiary':'primary'"
          @click="toggleModule(module)">{{ module.blockedByPolicy ? t('librefinance', 'Blocked by policy') : (module.enabled ? t('librefinance', 'Deactivate') : t('librefinance', 'Activate')) }}</NcButton>
      </div>
      <NcEmptyContent v-if="!modules.length" :name="t('librefinance', 'No additional features available')" />
    </section>
    <NcDialog size="normal" content-classes="lf-finance-dialog-content" :open="Boolean(shareDialog)"
      :name="shareDialog==='member'?t('librefinance', 'Grant access to user'):t('librefinance', 'Grant access to group')"
      @update:open="shareDialog=$event?shareDialog:''">
      <form class="lf-dialog-form" @submit.prevent="share">
        <NcTextField v-if="shareDialog==='member'" v-model="shareUid"
          :label="t('librefinance', 'Nextcloud user')" required />
        <NcTextField v-else v-model="groupGid" :label="t('librefinance', 'Nextcloud group')" required />
        <LfSelect id="lf-sharing-role" v-model="selectedRole"
          :options="roles" :label="t('librefinance', 'Workspace role')" />
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="shareDialog=''">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton variant="primary" type="submit" :disabled="busy">{{ t('librefinance', 'Grant access') }}</NcButton>
        </div>
      </form>
    </NcDialog>
    <NcDialog content-classes="lf-finance-dialog-content" :open="Boolean(removeTarget)" :name="t('librefinance', 'Revoke access')"
      @update:open="removeTarget = $event ? removeTarget : null">
      <div class="lf-dialog-form">
        <p>{{ t('librefinance', 'Revoke access for {name} to this financial workspace?', { name: removeTarget?.id }, { escape: false, sanitize: false }) }}</p>
        <NcNoteCard v-if="problem" type="error" role="alert">{{problem}}</NcNoteCard>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="removeTarget=null">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton variant="error" :disabled="removing" @click="confirmRemoval">
            {{ t('librefinance', 'Revoke access') }}
          </NcButton>
        </div>
      </div>
    </NcDialog>
  </div>
</template>
