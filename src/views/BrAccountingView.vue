<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Screens of the optional Brazilian accounting module (librefinance_br_accounting).
// The module has no page of its own: this core view calls its JSON API through
// financeApi(); the PHP gate stays authoritative and secrets are never read back.
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import LfPageHeader from '../components/LfPageHeader.vue'
import LfSelect from '../components/LfSelect.vue'
import BrDarfPanel from '../components/BrDarfPanel.vue'
import BrPostingsPanel from '../components/BrPostingsPanel.vue'
import { businessToday, formatLedgerDate } from '../date.js'
import { formatLedgerMoney } from '../money.js'
import {
  brAccountingApi, brAccountingError, brazilianCompanies, cbsKindLabel, cbsKindState, cbsStatusLabel, credentialLabel,
  environmentLabel, monthWindow, setupSteps, taxRegimeLabel, TAX_REGIMES,
} from '../services/brAccountingApi.js'

const w = inject('lfWorkspace')
const navigate = inject('lfNavigate', () => {})
const spaceId = Number(w.activeId.value)
const api = brAccountingApi(spaceId)
const companies = computed(() => brazilianCompanies(w.companies.value))
const companyOptions = computed(() => companies.value.map(c => ({ value: Number(c.id), label: c.legal_name })))
const companyId = ref(companies.value[0] ? Number(companies.value[0].id) : 0)
const company = computed(() => companies.value.find(c => Number(c.id) === Number(companyId.value)) || null)

const profiles = ref([])
const productionAvailable = ref(false)
const credentials = ref([])
const obligations = ref([])
const cbsPeriods = ref([])
const cbsRequests = ref([])
const canConfigure = ref(false)
const step = ref('company')
const busy = ref(false)
const error = ref('')
const success = ref('')
const form = ref(blankForm())
const secretForms = ref({ rfb_integra: { clientId: '', clientSecret: '' }, cgibs: { clientId: '', clientSecret: '' } })
let alive = true
let generation = 0
const todayValue = businessToday()
onBeforeUnmount(() => { alive = false })

const profile = computed(() => profiles.value.find(p => p.companyId === Number(companyId.value)) || null)
const steps = computed(() => setupSteps(company.value, profile.value, credentials.value))
const stepLabels = {
  company: t('librefinance', 'Company'),
  regime: t('librefinance', 'Tax regime'),
  rfb_integra: t('librefinance', 'Receita Federal'),
  cgibs: t('librefinance', 'CGIBS'),
  review: t('librefinance', 'Review and deadlines'),
}
const regimeOptions = TAX_REGIMES.map(value => ({ value, label: taxRegimeLabel(value) }))
const environmentOptions = computed(() => [
  { value: 'restricted', label: environmentLabel('restricted') },
  ...productionAvailable.value || form.value.environment === 'production'
    ? [{ value: 'production', label: environmentLabel('production') }] : [],
])
const environment = computed(() => profile.value?.environment || 'restricted')
const cbsKinds = computed(() => cbsKindState(cbsRequests.value))
const rfbReady = computed(() => Boolean(credentialOf('rfb_integra')?.secretSet))
const money = minor => formatLedgerMoney(minor, 'BRL')
// Instants in the browser's zone (the request time, not a business date).
const when = seconds => new Date(seconds * 1000).toLocaleString()
const credentialOf = kind => credentials.value.find(c => c.kind === kind && c.environment === environment.value) || null
const help = {
  rfb_integra: t('librefinance', 'The legal representative or an attorney of the company signs in to the Receita Federal portal with gov.br, registers an application for the CBS assisted assessment (Receita Integra) and copies its client ID and client secret here.'),
  cgibs: t('librefinance', 'The legal representative or an attorney of the company enables API access in the portal of the IBS Management Committee (CGIBS) and copies the client ID and client secret here.'),
}

function blankForm() {
  return { taxRegime: 'lucro_presumido', cooperative: false, cooperativeRegimeYear: '', environment: 'restricted' }
}
function today() {
  const now = new Date()
  return now.getFullYear() + '-' + String(now.getMonth() + 1).padStart(2, '0') + '-' + String(now.getDate()).padStart(2, '0')
}

async function load() {
  const current = ++generation
  error.value = ''
  credentials.value = []
  obligations.value = []
  cbsPeriods.value = []
  cbsRequests.value = []
  canConfigure.value = false
  if (!company.value) return
  busy.value = true
  try {
    const list = await api.profiles()
    if (!alive || current !== generation) return
    profiles.value = list.profiles
    productionAvailable.value = list.productionAvailable === true
    const saved = profile.value
    form.value = saved ? {
      taxRegime: saved.taxRegime, cooperative: saved.cooperative,
      cooperativeRegimeYear: saved.cooperativeRegimeYear === null ? '' : String(saved.cooperativeRegimeYear),
      environment: saved.environment,
    } : blankForm()
    if (!saved) {
      step.value = 'regime'
      return
    }
    const window = monthWindow(today(), 3)
    const [creds, calendar, summary, requests] = await Promise.all([
      // Credentials need workspace.configure: other roles see the profile, the deadlines and the balances only.
      api.credentials(company.value).catch(cause => {
        if (Number(cause?.response?.status) === 403) return null
        throw cause
      }),
      api.obligations(company.value, window.from, window.to),
      api.cbsSummary(company.value),
      api.cbsRequests(company.value),
    ])
    if (!alive || current !== generation) return
    canConfigure.value = creds !== null
    credentials.value = creds?.credentials || []
    obligations.value = calendar.obligations
    cbsPeriods.value = summary.periods
    cbsRequests.value = requests.requests
    for (const kind of ['rfb_integra', 'cgibs']) {
      secretForms.value[kind] = { clientId: credentialOf(kind)?.clientId || '', clientSecret: '' }
    }
  } catch (cause) {
    if (alive && current === generation) error.value = brAccountingError(cause)
  } finally {
    if (alive && current === generation) busy.value = false
  }
}
watch(companyId, load, { immediate: true })

async function act(work, message) {
  busy.value = true
  error.value = ''
  success.value = ''
  try {
    await work()
    if (!alive) return
    success.value = message
    await load()
  } catch (cause) {
    if (alive) error.value = brAccountingError(cause)
  } finally {
    if (alive) busy.value = false
  }
}
function saveProfile() {
  act(async () => {
    await api.saveProfile(company.value, { ...form.value, cooperativeRegimeYear: form.value.cooperativeRegimeYear || null })
    step.value = 'rfb_integra'
  }, t('librefinance', 'Fiscal profile saved.'))
}
function saveCredential(kind) {
  const value = secretForms.value[kind]
  act(async () => {
    await api.saveCredential(company.value, kind, environment.value, value.clientId, value.clientSecret)
    step.value = kind === 'rfb_integra' ? 'cgibs' : 'review'
  }, t('librefinance', 'Credential saved. The secret is stored encrypted and is never shown again.'))
}
function askCbs(kind) {
  act(() => api.cbsRequest(company.value, kind), t('librefinance', 'Request sent to the Receita Federal. The answer is read automatically when it is ready.'))
}
function refreshCbs(request) {
  act(() => api.cbsRefresh(company.value, request.id), t('librefinance', 'Request checked.'))
}
function removeCredential(kind) {
  act(() => api.deleteCredential(company.value, kind, environment.value), t('librefinance', 'Credential removed.'))
}
</script>
<template>
  <div class="lf-view lf-br-accounting" data-testid="br-accounting">
    <LfPageHeader :title="t('librefinance', 'Brazilian accounting')"
      :eyebrow="t('librefinance', 'TAX REFORM')"
      :description="t('librefinance', 'Fiscal profile, government credentials and the legal deadlines of the federal obligations of each company.')" />
    <NcNoteCard type="info">{{ t('librefinance', 'Nothing is sent to the government until someone with workspace configuration permission asks for it here.') }}</NcNoteCard>
    <NcNoteCard v-if="!companies.length" type="warning">
      {{ t('librefinance', 'Register an active Brazilian company with its CNPJ first.') }}
      <NcButton variant="tertiary" @click="navigate('companies')">{{ t('librefinance', 'Organization details') }}</NcButton>
    </NcNoteCard>
    <template v-else>
      <LfSelect id="lf-br-company" v-model="companyId" :options="companyOptions" :label="t('librefinance', 'Company')" />
      <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
      <NcNoteCard v-if="success" type="success" role="status">{{ success }}</NcNoteCard>

      <section v-if="profile" class="lf-surface" data-testid="br-deadlines">
        <h2>{{ t('librefinance', 'Next deadlines') }}</h2>
        <p v-if="!obligations.length" class="lf-muted">{{ t('librefinance', 'No obligation falls due in the next three months.') }}</p>
        <table v-else class="lf-table">
          <thead><tr>
            <th>{{ t('librefinance', 'Due date') }}</th><th>{{ t('librefinance', 'Obligation') }}</th>
            <th>{{ t('librefinance', 'Period') }}</th><th>{{ t('librefinance', 'Legal source') }}</th>
          </tr></thead>
          <tbody>
            <tr v-for="item in obligations" :key="item.id + item.period">
              <td>{{ formatLedgerDate(item.dueDate) }}</td><td>{{ item.name }}</td>
              <td>{{ item.period }}</td><td class="lf-muted">{{ item.source }}</td>
            </tr>
          </tbody>
        </table>
      </section>

      <section v-if="profile" class="lf-surface" data-testid="br-cbs">
        <h2>{{ t('librefinance', 'CBS assisted assessment') }}</h2>
        <p class="lf-muted">{{ t('librefinance', 'Balances per period from the files of the Receita Federal ({environment}).', { environment: environmentLabel(environment) }, { escape: false }) }}</p>
        <p v-if="!cbsPeriods.length" class="lf-muted">{{ t('librefinance', 'No file of the Receita received yet.') }}</p>
        <table v-else class="lf-table" data-testid="br-cbs-periods">
          <thead><tr>
            <th>{{ t('librefinance', 'Period') }}</th><th>{{ t('librefinance', 'Assessed debits') }}</th>
            <th>{{ t('librefinance', 'Outstanding debits') }}</th><th>{{ t('librefinance', 'Credit balance') }}</th>
            <th>{{ t('librefinance', 'Paid') }}</th>
          </tr></thead>
          <tbody>
            <tr v-for="item in cbsPeriods" :key="item.period">
              <td>{{ item.period }}</td><td>{{ money(item.debitAssessed) }}</td><td>{{ money(item.debitBalance) }}</td>
              <td>{{ money(item.creditBalance) }}</td><td>{{ money(item.paidTotal + item.acquirerTotal) }}</td>
            </tr>
          </tbody>
        </table>
        <template v-if="canConfigure">
          <NcNoteCard v-if="!rfbReady" type="info">{{ t('librefinance', 'Save the Receita Federal credential of the company first.') }}</NcNoteCard>
          <table class="lf-table" data-testid="br-cbs-requests">
            <thead><tr>
              <th>{{ t('librefinance', 'Data') }}</th><th>{{ t('librefinance', 'Last request') }}</th><th></th>
            </tr></thead>
            <tbody>
              <tr v-for="item in cbsKinds" :key="item.kind">
                <td>{{ cbsKindLabel(item.kind) }}</td>
                <td>{{ item.last ? cbsStatusLabel(item.last.status) + ' · ' + when(item.last.requestedAt) : t('librefinance', 'Never requested') }}</td>
                <td>
                  <NcButton v-if="item.open" variant="tertiary" :disabled="busy" @click="refreshCbs(item.last)">{{ t('librefinance', 'Check now') }}</NcButton>
                  <NcButton v-else variant="secondary" :disabled="busy || !rfbReady" :data-testid="'br-cbs-ask-' + item.kind" @click="askCbs(item.kind)">
                    {{ t('librefinance', 'Ask the Receita') }}
                  </NcButton>
                </td>
              </tr>
            </tbody>
          </table>
        </template>
      </section>

      <template v-if="profile && company">
        <BrPostingsPanel :key="'postings-' + company.id" :api="api" :company="company" :can-configure="canConfigure" :today="todayValue" />
        <BrDarfPanel :key="'darf-' + company.id" :api="api" :company="company" :can-configure="canConfigure" :ready="rfbReady" :today="todayValue" />
      </template>

      <nav class="lf-br-steps" :aria-label="t('librefinance', 'Setup steps')">
        <NcButton v-for="(item, index) in steps" :key="item.id" :variant="step === item.id ? 'primary' : 'tertiary'"
          :aria-current="step === item.id ? 'step' : undefined" :data-testid="'br-step-' + item.id"
          @click="step = item.id">
          {{ (item.done ? '✓ ' : (index + 1) + '. ') + stepLabels[item.id] }}
        </NcButton>
      </nav>
      <p v-if="busy" class="lf-muted" role="status">{{ t('librefinance', 'Loading…') }}</p>

      <section v-if="step === 'company' && company" class="lf-surface">
        <h2>{{ company.legal_name }}</h2>
        <p>{{ t('librefinance', 'CNPJ') }}: {{ company.tax_id }}</p>
        <p class="lf-muted">{{ t('librefinance', 'The company data comes from the organization details. The certificate and credentials stay with the company: this screen only stores references and encrypted secrets.') }}</p>
        <NcButton variant="primary" @click="step = 'regime'">{{ t('librefinance', 'Next') }}</NcButton>
      </section>

      <section v-else-if="step === 'regime'" class="lf-surface">
        <h2>{{ stepLabels.regime }}</h2>
        <form class="lf-form-grid" data-testid="br-profile-form" @submit.prevent="saveProfile">
          <LfSelect id="lf-br-regime" v-model="form.taxRegime" :options="regimeOptions" :label="t('librefinance', 'Tax regime')" />
          <NcCheckboxRadioSwitch v-model="form.cooperative">{{ t('librefinance', 'The company is a cooperative') }}</NcCheckboxRadioSwitch>
          <NcTextField v-if="form.cooperative" v-model="form.cooperativeRegimeYear" inputmode="numeric"
            :label="t('librefinance', 'First year of the cooperative specific regime of CBS/IBS (leave empty if not opted)')" />
          <LfSelect id="lf-br-environment" v-model="form.environment" :options="environmentOptions" :label="t('librefinance', 'Environment')" />
          <NcButton type="submit" variant="primary" :disabled="busy">{{ t('librefinance', 'Save fiscal profile') }}</NcButton>
        </form>
      </section>

      <section v-else-if="step === 'rfb_integra' || step === 'cgibs'" class="lf-surface" :data-testid="'br-credential-' + step">
        <h2>{{ credentialLabel(step) }}</h2>
        <NcNoteCard v-if="!profile" type="info">{{ t('librefinance', 'Save the fiscal profile of the company first.') }}</NcNoteCard>
        <template v-else>
          <p>{{ help[step] }}</p>
          <p class="lf-muted">{{ t('librefinance', 'These credentials are not the e-CNPJ certificate. Environment: {environment}.', { environment: environmentLabel(environment) }, { escape: false }) }}</p>
          <p>{{ credentialOf(step)?.secretSet ? t('librefinance', 'A secret is stored for client ID {clientId}.', { clientId: credentialOf(step).clientId }, { escape: false }) : t('librefinance', 'No credential stored.') }}</p>
          <form class="lf-form-grid" @submit.prevent="saveCredential(step)">
            <NcTextField v-model="secretForms[step].clientId" :label="t('librefinance', 'Client ID')" required autocomplete="off" />
            <NcTextField v-model="secretForms[step].clientSecret" type="password" autocomplete="new-password"
              :label="credentialOf(step)?.secretSet ? t('librefinance', 'New client secret (leave empty to keep the stored one)') : t('librefinance', 'Client secret')" />
            <NcButton type="submit" variant="primary" :disabled="busy">{{ t('librefinance', 'Save credential') }}</NcButton>
            <NcButton v-if="credentialOf(step)" variant="error" :disabled="busy" @click="removeCredential(step)">
              {{ t('librefinance', 'Remove credential') }}
            </NcButton>
          </form>
        </template>
      </section>

      <section v-else-if="step === 'review'" class="lf-surface">
        <h2>{{ stepLabels.review }}</h2>
        <NcNoteCard v-if="!profile" type="info">{{ t('librefinance', 'Save the fiscal profile of the company first.') }}</NcNoteCard>
        <ul v-else>
          <li>{{ t('librefinance', 'Tax regime') }}: {{ taxRegimeLabel(profile.taxRegime) }}</li>
          <li v-if="profile.cooperative">{{ profile.cooperativeRegimeYear ? t('librefinance', 'Cooperative specific regime from {year}', { year: profile.cooperativeRegimeYear }, { escape: false }) : t('librefinance', 'Cooperative, specific regime not opted') }}</li>
          <li>{{ t('librefinance', 'Environment') }}: {{ environmentLabel(profile.environment) }}</li>
          <li v-for="kind in ['rfb_integra', 'cgibs']" :key="kind">
            {{ credentialLabel(kind) }}: {{ credentialOf(kind)?.secretSet ? t('librefinance', 'configured') : t('librefinance', 'missing') }}
          </li>
        </ul>
      </section>
    </template>
  </div>
</template>
<style scoped>
.lf-br-steps { display: flex; flex-wrap: wrap; gap: 4px; margin: 12px 0; }
.lf-br-accounting .lf-table { width: 100%; }
</style>
