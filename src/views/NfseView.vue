<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import { mdiPlus, mdiFileDocumentOutline } from '@mdi/js'
import LfPageHeader from '../components/LfPageHeader.vue'
import LfSelect from '../components/LfSelect.vue'
import LfDateField from '../components/LfDateField.vue'
import { financeApi, financeError, nfseIssuerProfile, nfseIssuerReadiness } from '../services/api.js'
import { ledgerLocale, toMinorUnits } from '../money.js'
import { formatLedgerDate } from '../date.js'
const amountPlaceholder = new Intl.NumberFormat(ledgerLocale(), { minimumFractionDigits: 2 }).format(0)

const w = inject('lfWorkspace')
const { activeId, companies, writable, money } = w
const today = new Date().toLocaleDateString('sv-SE')
const drafts = ref([])
const next = ref(null)
const busy = ref(false)
const error = ref('')
const success = ref('')
const dialog = ref(false)
const form = ref({
  companyId: 0, municipalityCode: '', competence: today,
  serviceCode: '', description: '', amount: '',
})
const issuers = computed(() => companies.value.filter(c =>
  c.active && c.country === 'BR' && /^[0-9]{14}$/.test(c.tax_id))
  .map(c => ({ value: c.id, label: c.legal_name })))
let generation = 0
async function load() {
  const token = ++generation
  busy.value = true
  error.value = ''
  try {
    const result = await financeApi('librefinance_nfse', activeId.value, '/drafts')
    if (token !== generation) return
    drafts.value = result.drafts
    next.value = result.nextAfterId
  } catch (cause) {
    if (token === generation) error.value = financeError(cause)
  } finally {
    if (token === generation) busy.value = false
  }
}
async function more() {
  if (!next.value || busy.value) return
  const token = generation
  busy.value = true
  try {
    const result = await financeApi('librefinance_nfse', activeId.value,
      '/drafts?afterId=' + next.value)
    if (token !== generation) return
    drafts.value = [...drafts.value, ...result.drafts]
    next.value = result.nextAfterId
  } catch (cause) {
    if (token === generation) error.value = financeError(cause)
  } finally {
    if (token === generation) busy.value = false
  }
}
async function save() {
  const issuer = companies.value.find(c => c.id === Number(form.value.companyId)
    && c.active && c.country === 'BR' && /^[0-9]{14}$/.test(c.tax_id))
  if (!issuer || busy.value) {
    error.value = t('librefinance', 'Select a service provider company with a registered CNPJ.')
    return
  }
  const token = ++generation
  busy.value = true
  error.value = ''
  success.value = ''
  try {
    await financeApi('librefinance_nfse', activeId.value, '/drafts', 'POST', {
      operationKey: 'nfse:draft:' + crypto.randomUUID(),
      issuerCnpj: issuer.tax_id,
      companyId: issuer.id,
      municipalityCode: form.value.municipalityCode.trim(),
      competence: form.value.competence,
      serviceCode: form.value.serviceCode.trim(),
      description: form.value.description.trim(),
      amountMinor: toMinorUnits(form.value.amount),
    })
    if (token !== generation) return
    success.value = t('librefinance', 'Draft saved. No DPS was submitted and no fiscal invoice was issued.')
    dialog.value = false
    form.value = {companyId:0,municipalityCode:'',competence:today,
      serviceCode:'',description:'',amount:''}
    await load()
  } catch (cause) {
    if (token === generation) error.value = financeError(cause)
  } finally {
    if (token === generation) busy.value = false
  }
}

// Issuer profile and OFFLINE readiness (read-only). Independent of the draft
// generation so a profile failure never touches the draft banner or list.
const profileCompanyId = ref(0)
const profileState = ref('idle') // idle | loading | ready | unavailable
const profileReason = ref('')
const profileData = ref(null)
const readinessData = ref(null)
let profileGeneration = 0
const profileFields = ['companyId', 'revision', 'schemaVersion', 'issuerCnpj', 'municipalityCode',
  'serviceCode', 'municipalRegistration', 'simplesOption', 'simplesApuration', 'specialRegime',
  'issqnTaxation', 'credentialRef', 'createdAt']
const readinessFields = ['companyId', 'revision', 'profileComplete', 'codes', 'emissionBlockers',
  'eligibleToEmit', 'officialSchemaVerified', 'authorizationStatus', 'emissionAvailable']
const safeCode = /^[a-z][a-z0-9_]{0,63}$/
const credentialShape = /^nc-secret:[1-9][0-9]{0,9}:[1-9][0-9]{0,9}:[A-Za-z0-9_.-]{8,64}$/
const unavailableMessages = {
  denied: () => t('librefinance', 'Issuer profile unavailable: access denied or the NFS-e module is disabled.'),
  not_found: () => t('librefinance', 'Issuer profile unavailable: company or module not found, or the installed NFS-e module does not support issuer profiles.'),
  unauthenticated: () => t('librefinance', 'Issuer profile unavailable: sign in again.'),
  mismatch: () => t('librefinance', 'Issuer profile unavailable: the CNPJ does not match the selected company.'),
  invalid: () => t('librefinance', 'Issuer profile unavailable: the request was rejected as invalid.'),
  unsupported: () => t('librefinance', 'Issuer profile unavailable: not supported by the installed NFS-e module.'),
  network: () => t('librefinance', 'Issuer profile unavailable: the service did not respond.'),
  shape: () => t('librefinance', 'Issuer profile unavailable: the response was not in the expected format and was discarded.'),
}
const codeMessages = {
  issuer_profile_missing: () => t('librefinance', 'No issuer profile is registered for this company.'),
  invalid_cnpj: () => t('librefinance', 'The issuer CNPJ is invalid.'),
  invalid_municipality_code: () => t('librefinance', 'The IBGE municipality code is invalid.'),
  invalid_service_code: () => t('librefinance', 'The service code is invalid.'),
  invalid_municipal_registration: () => t('librefinance', 'The municipal registration is invalid.'),
  simples_option_missing: () => t('librefinance', 'The Simples Nacional option is not informed.'),
  invalid_simples_option: () => t('librefinance', 'The Simples Nacional option is invalid.'),
  simples_apuration_missing: () => t('librefinance', 'The Simples Nacional apuration regime is required and not informed.'),
  invalid_simples_apuration: () => t('librefinance', 'The Simples Nacional apuration regime is invalid.'),
  special_regime_missing: () => t('librefinance', 'The special tax regime is not informed.'),
  invalid_special_regime: () => t('librefinance', 'The special tax regime is invalid.'),
  issqn_taxation_missing: () => t('librefinance', 'The ISSQN taxation is not informed.'),
  invalid_issqn_taxation: () => t('librefinance', 'The ISSQN taxation is invalid.'),
  issqn_details_unsupported: () => t('librefinance', 'The ISSQN taxation details are not yet supported.'),
  special_regime_requires_none: () => t('librefinance', 'The special tax regime conflicts with the other facts of the profile.'),
  credential_reference_missing: () => t('librefinance', 'The credential reference is not informed.'),
  invalid_credential_reference: () => t('librefinance', 'The credential reference is invalid.'),
  credential_scope_mismatch: () => t('librefinance', 'The credential reference belongs to another workspace or company.'),
  company_not_found: () => t('librefinance', 'The company was not found in this workspace.'),
  issuer_company_mismatch: () => t('librefinance', 'The profile CNPJ does not match the company.'),
  invalid_company_issuer: () => t('librefinance', 'The company is not a valid issuer.'),
  credential_binding_unresolved: () => t('librefinance', 'Blocker: the credential binding is not resolved.'),
  official_schema_unverified: () => t('librefinance', 'Blocker: the official schema is not verified.'),
  municipality_catalog_unverified: () => t('librefinance', 'Blocker: the municipality catalog is not verified.'),
  service_catalog_unverified: () => t('librefinance', 'Blocker: the service catalog is not verified.'),
}
// Unknown codes are shown as the raw code, which is validated as a safe token.
const codeLabel = code => Object.hasOwn(codeMessages, code) ? codeMessages[code]() : code
const informed = value => value !== null && value !== undefined && value !== ''
const profileRows = computed(() => {
  const p = profileData.value
  if (!p) return []
  return [
    [t('librefinance', 'Schema version'), p.schemaVersion],
    [t('librefinance', 'Revision'), p.revision],
    [t('librefinance', 'Issuer CNPJ'), p.issuerCnpj],
    [t('librefinance', 'IBGE municipality code'), p.municipalityCode],
    [t('librefinance', 'Service code'), p.serviceCode],
    [t('librefinance', 'Municipal registration'), p.municipalRegistration],
    [t('librefinance', 'Simples Nacional option'), p.simplesOption],
    [t('librefinance', 'Simples Nacional apuration regime'), p.simplesApuration],
    [t('librefinance', 'Special tax regime'), p.specialRegime],
    [t('librefinance', 'ISSQN taxation'), p.issqnTaxation],
    [t('librefinance', 'Credential reference (non-secret label)'), p.credentialRef],
  ].map(([label, value]) => ({ label, text: informed(value) ? String(value) : t('librefinance', 'Not informed') }))
})
function resetProfile(state = 'idle', reason = '') {
  profileState.value = state
  profileReason.value = reason
  profileData.value = null
  readinessData.value = null
}
const exactKeys = (value, allowed) => value !== null && typeof value === 'object' && !Array.isArray(value)
  && Object.keys(value).every(key => allowed.includes(key))
const isInt = value => Number.isSafeInteger(value) && value >= 0
const isCodeList = value => Array.isArray(value) && value.length <= 64 && value.every(c => typeof c === 'string' && safeCode.test(c))
function validProfile(result, readiness, issuer) {
  if (!exactKeys(result, ['profile', 'emissionAvailable']) || result.emissionAvailable !== false) return false
  if (!exactKeys(readiness, readinessFields) || readiness.companyId !== issuer.id
    || typeof readiness.profileComplete !== 'boolean' || !isCodeList(readiness.codes)
    || !isCodeList(readiness.emissionBlockers) || readiness.eligibleToEmit !== false
    || readiness.officialSchemaVerified !== false || readiness.authorizationStatus !== null
    || readiness.emissionAvailable !== false
    || !(readiness.revision === null || isInt(readiness.revision))) return false
  const p = result.profile
  if (p === null) return readiness.revision === null && readiness.codes.includes('issuer_profile_missing')
  return exactKeys(p, profileFields) && p.companyId === issuer.id && isInt(p.revision) && p.revision >= 1
    && isInt(p.schemaVersion) && p.schemaVersion >= 1 && p.issuerCnpj === issuer.cnpj
    && typeof p.credentialRef === 'string' && credentialShape.test(p.credentialRef)
    && ['municipalityCode', 'serviceCode', 'simplesOption', 'specialRegime', 'issqnTaxation']
      .every(key => p[key] === null || typeof p[key] === 'string')
    && ['municipalRegistration', 'simplesApuration']
      .every(key => p[key] === null || typeof p[key] === 'string')
    && readiness.revision === p.revision
}
function failureReason(cause) {
  const status = Number(cause?.response?.status)
  if (status === 401) return 'unauthenticated'
  if (status === 403) return 'denied'
  if (status === 404) return 'not_found'
  if (status === 422) return cause?.response?.data?.error === 'issuer_company_mismatch' ? 'mismatch' : 'invalid'
  if (status === 501) return 'unsupported'
  return 'network'
}
async function loadProfile() {
  const token = ++profileGeneration
  resetProfile()
  const company = companies.value.find(c => c.id === Number(profileCompanyId.value))
  if (!company || !issuers.value.some(i => i.value === company.id)) return
  const issuer = { id: company.id, cnpj: company.tax_id }
  const space = activeId.value
  profileState.value = 'loading'
  try {
    const [result, readiness] = await Promise.all([
      nfseIssuerProfile(space, issuer.id, issuer.cnpj),
      nfseIssuerReadiness(space, issuer.id, issuer.cnpj),
    ])
    if (token !== profileGeneration) return
    if (!validProfile(result, readiness, issuer)) {
      resetProfile('unavailable', 'shape')
      return
    }
    profileData.value = result.profile
    readinessData.value = readiness
    profileState.value = 'ready'
  } catch (cause) {
    if (token === profileGeneration) resetProfile('unavailable', failureReason(cause))
  }
}
function selectDefaultIssuer() {
  const current = issuers.value.some(i => i.value === Number(profileCompanyId.value))
  if (!current) profileCompanyId.value = issuers.value[0]?.value ?? 0
}
// The load identity is the workspace, the company and its CNPJ: a refresh that
// keeps the company ID but changes its tax ID invalidates and reloads the panel,
// while re-emitting identical companies does nothing.
const profileIdentity = computed(() => {
  const company = companies.value.find(c => c.id === Number(profileCompanyId.value))
  return company && issuers.value.some(i => i.value === company.id)
    ? activeId.value + ':' + company.id + ':' + company.tax_id : ''
})
watch(profileIdentity, loadProfile)
watch(issuers, selectDefaultIssuer)
watch(activeId, () => {
  // A workspace switch invalidates any pending and any displayed profile.
  ++profileGeneration
  resetProfile()
  profileCompanyId.value = 0
  selectDefaultIssuer()
})

onMounted(() => {
  load()
  selectDefaultIssuer()
  if (!profileCompanyId.value) resetProfile()
})
onBeforeUnmount(() => { ++generation; ++profileGeneration })
</script>
<template>
  <div class="lf-view">
    <LfPageHeader :title="t('librefinance', 'Brazilian NFS-e')" :eyebrow="t('librefinance', 'FISCAL EXTENSION')"
      :description="t('librefinance', 'Preparation of service tax information. Issuance is not yet qualified.')">
      <template #actions>
        <NcButton v-if="writable" variant="primary" :disabled="!issuers.length"
          @click="dialog = true">
          <template #icon><NcIconSvgWrapper :path="mdiPlus" :size="20" /></template>
          {{ t('librefinance', 'New draft') }}
        </NcButton>
      </template>
    </LfPageHeader>
    <NcNoteCard type="warning">
      {{ t('librefinance', 'This application does NOT yet sign XML, submit DPS or issue NFS-e. No record here can be treated as an authorized fiscal invoice.') }}
    </NcNoteCard>
    <NcNoteCard v-if="!issuers.length" type="info">
      {{ t('librefinance', 'To create drafts, register a Brazilian company with a valid CNPJ in Companies.') }}
    </NcNoteCard>
    <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
    <NcNoteCard v-if="success" type="success" role="status">{{ success }}</NcNoteCard>
    <section class="lf-surface">
      <div class="lf-section-heading">
        <h2>{{ t('librefinance', 'Service drafts') }}</h2>
        <p class="lf-muted">{{ t('librefinance', 'Documents not yet transmitted') }}</p>
      </div>
      <div v-if="drafts.length" class="lf-table-scroll">
        <table class="lf-data-table">
          <thead><tr><th>{{ t('librefinance', 'Identifier') }}</th>
            <th>{{ t('librefinance', 'Service provider') }}</th>
            <th>{{ t('librefinance', 'Tax competence date') }}</th>
            <th>{{ t('librefinance', 'Service code') }}</th>
            <th>{{ t('librefinance', 'Description') }}</th>
            <th class="lf-numeric">{{ t('librefinance', 'Amount') }}</th>
            <th>{{ t('librefinance', 'State') }}</th></tr></thead>
          <tbody><tr v-for="row in drafts" :key="row.id">
            <td class="lf-code">#{{ row.id }}</td>
            <td>{{ companies.find(c => c.id === row.company_id)?.legal_name || '—' }}</td>
            <td><time :datetime="row.competence">{{ formatLedgerDate(row.competence) }}</time></td>
            <td>{{ row.service_code }}</td>
            <td><strong>{{ row.description }}</strong></td>
            <td class="lf-numeric">{{ money(row.amount_minor) }}</td>
            <td><span class="lf-state lf-state-warning">{{ t('librefinance', 'Draft') }}</span></td>
          </tr></tbody>
        </table>
      </div>
      <NcEmptyContent v-else-if="!busy" :name="t('librefinance', 'No service drafts')"
        :description="t('librefinance', 'Create a draft using the button above, without submitting a fiscal invoice.')" />
      <div v-if="next" class="lf-table-footer">
        <NcButton :disabled="busy" @click="more">{{ t('librefinance', 'Load more') }}</NcButton>
      </div>
    </section>
    <section class="lf-surface" data-testid="nfse-issuer-profile" :aria-busy="profileState === 'loading'">
      <div class="lf-section-heading">
        <h2>{{ t('librefinance', 'Issuer profile and offline readiness') }}</h2>
        <p class="lf-muted">{{ t('librefinance', 'Read-only local record of the fiscal facts of the issuer. No secret material is shown or requested.') }}</p>
      </div>
      <NcNoteCard type="info" data-testid="nfse-readiness-note">
        {{ t('librefinance', 'Readiness is offline and local only. eligibleToEmit is false, officialSchemaVerified is false, there is no authorization status and no emission. A complete profile never means that an invoice is authorized.') }}
      </NcNoteCard>
      <LfSelect v-if="issuers.length" id="lf-nfse-profile-company" v-model="profileCompanyId"
        :options="issuers" :label="t('librefinance', 'Service provider company')" />
      <p v-if="profileState === 'loading'" class="lf-muted" role="status">
        {{ t('librefinance', 'Loading issuer profile…') }}
      </p>
      <NcNoteCard v-else-if="profileState === 'unavailable'" type="warning" role="alert"
        data-testid="nfse-profile-unavailable" :data-reason="profileReason">
        {{ unavailableMessages[profileReason]() }}
      </NcNoteCard>
      <div v-else-if="profileState === 'ready'" data-testid="nfse-profile-ready">
        <p v-if="!profileData" class="lf-muted" data-testid="nfse-profile-missing">
          {{ t('librefinance', 'No issuer profile registered') }}
        </p>
        <dl v-else class="lf-detail-list" data-testid="nfse-profile-fields">
          <template v-for="row in profileRows" :key="row.label">
            <dt>{{ row.label }}</dt>
            <dd>{{ row.text }}</dd>
          </template>
        </dl>
        <h3>{{ t('librefinance', 'Readiness') }}</h3>
        <p data-testid="nfse-profile-complete">
          {{ t('librefinance', 'Profile complete (local facts only)') }}:
          {{ readinessData.profileComplete ? t('librefinance', 'Yes') : t('librefinance', 'No') }}
        </p>
        <ul v-if="readinessData.codes.length" data-testid="nfse-readiness-codes">
          <li v-for="code in readinessData.codes" :key="code"><span class="lf-code">{{ code }}</span> — {{ codeLabel(code) }}</li>
        </ul>
        <p v-else class="lf-muted">{{ t('librefinance', 'No readiness codes reported.') }}</p>
        <h3>{{ t('librefinance', 'Emission blockers') }}</h3>
        <ul data-testid="nfse-emission-blockers">
          <li v-for="code in readinessData.emissionBlockers" :key="code"><span class="lf-code">{{ code }}</span> — {{ codeLabel(code) }}</li>
        </ul>
      </div>
    </section>
    <NcDialog size="normal" content-classes="lf-finance-dialog-content" :open="dialog" :name="t('librefinance', 'Prepare service for NFS-e')"
      @update:open="dialog = $event">
      <form class="lf-dialog-form" @submit.prevent="save">
        <NcNoteCard type="warning">{{ t('librefinance', 'This action saves a draft without submission.') }}</NcNoteCard>
        <LfSelect id="lf-nfse-company" v-model="form.companyId"
          :options="issuers" :label="t('librefinance', 'Service provider company')" />
        <NcTextField v-model="form.municipalityCode" :label="t('librefinance', 'IBGE municipality code')"
          required maxlength="7" />
        <LfDateField id="lf-nfse-competence" v-model="form.competence"
          :label="t('librefinance', 'Tax competence date')" />
        <NcTextField v-model="form.serviceCode" :label="t('librefinance', 'Service tax code')"
          required maxlength="15" />
        <NcTextField v-model="form.description" :label="t('librefinance', 'Service description')"
          required maxlength="255" />
        <NcTextField v-model="form.amount" :label="t('librefinance', 'Amount (BRL)')"
          :placeholder="amountPlaceholder" inputmode="decimal" required />
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="dialog=false">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton variant="primary" type="submit" :disabled="busy">
            {{ t('librefinance', 'Save draft') }}
          </NcButton>
        </div>
      </form>
    </NcDialog>
  </div>
</template>
