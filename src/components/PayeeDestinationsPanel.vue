<!-- SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
import { computed, inject, onMounted, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import { mdiPlus, mdiPencilOutline, mdiStarOutline, mdiShieldCheckOutline, mdiArchiveOutline, mdiCheck, mdiClose } from '@mdi/js'
import LfSelect from './LfSelect.vue'
import { financeApi, financeError } from '../services/api.js'
import { KNOWN_BANKS, REJECTION_REASON_MAX, destinationDraft, destinationPayload, emptyDestinationDraft, rejectionReason } from '../payeeDestinations.js'

const props = defineProps({
  contactId: { type: Number, required: true },
  contactName: { type: String, default: '' },
  contactTaxId: { type: String, default: '' },
})
const w = inject('lfWorkspace')
const spaceId = computed(() => Number(w.activeId.value))
const base = computed(() => '/contacts/' + Number(props.contactId) + '/payment-destinations')

const methods = [
  { value: 'pix_key', label: t('librefinance', 'Pix key') },
  { value: 'pix_account', label: t('librefinance', 'Pix to bank account') },
  { value: 'ted', label: t('librefinance', 'TED bank transfer') },
  { value: 'internal', label: t('librefinance', 'Transfer within the same bank') },
]
const keyTypes = [
  { value: 'cpf', label: t('librefinance', 'CPF') },
  { value: 'cnpj', label: t('librefinance', 'CNPJ') },
  { value: 'email', label: t('librefinance', 'Email') },
  { value: 'phone', label: t('librefinance', 'Mobile phone') },
  { value: 'evp', label: t('librefinance', 'Random key') },
]
const accountTypes = [
  { value: 'checking', label: t('librefinance', 'Checking account') },
  { value: 'savings', label: t('librefinance', 'Savings account') },
  { value: 'payment', label: t('librefinance', 'Payment account') },
  { value: 'salary', label: t('librefinance', 'Salary account') },
]

const destinations = ref([])
const full = ref(false)
const canManage = ref(false)
const loading = ref(false)
const working = ref(false)
const problem = ref('')
const notice = ref('')
const draft = ref(null)
const archiveTarget = ref(null)
const rejectTarget = ref(null)
const reason = ref('')
let sequence = 0

function message(error) {
  const code = error?.response?.data?.error
  switch (code) {
  case 'invalid_pix_key':
    return t('librefinance', 'Check the Pix key and its type.')
  case 'invalid_payment_destination':
    return t('librefinance', 'Check the bank details: bank, branch, account, account type, holder name and CPF/CNPJ.')
  case 'payee_destination_duplicate':
    return t('librefinance', 'This contact already has these payment details.')
  case 'payee_destination_archived':
    return t('librefinance', 'These payment details were archived. Refresh the list.')
  case 'payee_destination_unconfirmed':
    return t('librefinance', 'Confirm the payment details the member sent before using them.')
  case 'payee_destination_not_pending':
    return t('librefinance', 'These payment details are not waiting for confirmation. Refresh the list.')
  case 'payee_rejection_reason_invalid':
    return t('librefinance', 'Say why the payment details are rejected (up to 255 characters).')
  case 'payment_capability_unsupported':
    return t('librefinance', 'No connected bank can check Pix keys. Confirm the key with the payee.')
  case 'pix_key_not_found':
    return t('librefinance', 'The bank did not find this Pix key.')
  case 'payment_rate_limited':
    return t('librefinance', 'The bank limited requests. Try again in a moment.')
  case 'payment_provider_unavailable':
    return t('librefinance', 'The bank is temporarily unavailable. Try again later.')
  default:
    return financeError(error)
  }
}

async function load() {
  const token = ++sequence
  loading.value = true
  try {
    const result = await financeApi('librefinance', spaceId.value, base.value)
    if (token !== sequence) return
    destinations.value = result.destinations
    full.value = result.full
    canManage.value = result.canManage
  } catch (error) {
    if (token === sequence) problem.value = message(error)
  } finally {
    if (token === sequence) loading.value = false
  }
}
onMounted(load)

const methodLabel = value => methods.find(method => method.value === value)?.label || value
const keyTypeLabel = value => keyTypes.find(type => type.value === value)?.label || value

function begin(destination = null) {
  problem.value = ''
  notice.value = ''
  archiveTarget.value = null
  rejectTarget.value = null
  draft.value = destination ? destinationDraft(destination) : emptyDestinationDraft(props.contactName, props.contactTaxId)
}

function bankCodeChanged(code) {
  const known = KNOWN_BANKS[String(code).trim()]
  if (known && draft.value && !draft.value.ispb) draft.value.ispb = known
}

async function run(action, done) {
  if (working.value) return
  working.value = true
  problem.value = ''
  notice.value = ''
  try {
    await action()
    if (done) notice.value = done
    await load()
  } catch (error) {
    problem.value = message(error)
  } finally {
    working.value = false
  }
}

function save() {
  const current = draft.value
  if (!current) return
  const body = destinationPayload(current)
  run(async () => {
    if (current.id) {
      await financeApi('librefinance', spaceId.value, base.value + '/' + Number(current.id), 'PUT', body)
    } else {
      await financeApi('librefinance', spaceId.value, base.value, 'POST', { ...body, preferred: current.preferred })
    }
    draft.value = null
  }, t('librefinance', 'Payment details saved.'))
}

function prefer(destination) {
  run(() => financeApi('librefinance', spaceId.value, base.value + '/' + Number(destination.id) + '/preferred', 'POST'),
    t('librefinance', 'Preferred payment details changed.'))
}

function verify(destination) {
  run(() => financeApi('librefinance', spaceId.value, base.value + '/' + Number(destination.id) + '/verify', 'POST'),
    t('librefinance', 'Pix key checked with the bank.'))
}

function confirm(destination) {
  run(() => financeApi('librefinance', spaceId.value, base.value + '/' + Number(destination.id) + '/confirm', 'POST'),
    t('librefinance', 'Payment details confirmed. They can now be used for payments.'))
}

function beginReject(destination) {
  draft.value = null
  archiveTarget.value = null
  reason.value = ''
  rejectTarget.value = destination
}

function reject() {
  const target = rejectTarget.value
  const text = rejectionReason(reason.value)
  if (!target) return
  if (!text) {
    problem.value = t('librefinance', 'Say why the payment details are rejected (up to 255 characters).')
    return
  }
  run(async () => {
    await financeApi('librefinance', spaceId.value, base.value + '/' + Number(target.id) + '/reject', 'POST', { reason: text })
    rejectTarget.value = null
  }, t('librefinance', 'Payment details rejected.'))
}

function archive() {
  const target = archiveTarget.value
  if (!target) return
  run(async () => {
    await financeApi('librefinance', spaceId.value, base.value + '/' + Number(target.id), 'DELETE')
    archiveTarget.value = null
  }, t('librefinance', 'Payment details archived.'))
}
</script>
<template>
  <section class="lf-payee-destinations" :aria-label="t('librefinance', 'Payment details')">
    <div class="lf-section-heading">
      <h3>{{ t('librefinance', 'Payment details') }}</h3>
      <NcButton v-if="canManage && !draft" variant="secondary" :disabled="working" @click="begin()">
        <template #icon><NcIconSvgWrapper :path="mdiPlus" :size="20" /></template>
        {{ t('librefinance', 'Add payment details') }}
      </NcButton>
    </div>
    <p class="lf-muted">
      {{ t('librefinance', 'Pix keys and bank accounts used to pay this contact. Payments use the preferred one.') }}
    </p>
    <NcNoteCard v-if="!full && destinations.length" type="info">
      {{ t('librefinance', 'Keys and account numbers are partly hidden. Full payment details require permission to see payee data.') }}
    </NcNoteCard>
    <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
    <NcNoteCard v-if="notice" type="success" role="status">{{ notice }}</NcNoteCard>
    <p v-if="loading && !destinations.length" class="lf-muted" role="status">{{ t('librefinance', 'Loading payment details…') }}</p>
    <p v-else-if="!destinations.length" class="lf-muted">{{ t('librefinance', 'No payment details registered.') }}</p>
    <div v-else class="lf-table-scroll">
      <table class="lf-data-table">
        <thead><tr>
          <th>{{ t('librefinance', 'Method') }}</th>
          <th>{{ t('librefinance', 'Destination') }}</th>
          <th>{{ t('librefinance', 'Holder') }}</th>
          <th>{{ t('librefinance', 'Status') }}</th>
          <th v-if="canManage">{{ t('librefinance', 'Actions') }}</th>
        </tr></thead>
        <tbody><tr v-for="d in destinations" :key="d.id">
          <td>{{ methodLabel(d.method) }}<span v-if="d.keyType" class="lf-muted"> · {{ keyTypeLabel(d.keyType) }}</span></td>
          <td class="lf-code">{{ full && d.pixKey ? d.pixKey : d.masked }}</td>
          <td>{{ d.verification?.holderName || d.holderName || '—' }}</td>
          <td class="lf-payee-status">
            <strong v-if="d.preferred">{{ t('librefinance', 'Preferred') }}</strong>
            <span v-if="d.status === 'pending'" class="lf-payee-warning">{{ t('librefinance', 'Sent by the member, waiting for confirmation') }}</span>
            <span v-if="d.status === 'pending' && d.preferenceRequested" class="lf-muted">{{ t('librefinance', 'Member asked to be paid with it') }}</span>
            <span v-if="d.status === 'confirmed' && d.source === 'portal'" class="lf-muted">{{ t('librefinance', 'Sent by the member, confirmed') }}</span>
            <span v-if="d.verification && d.verification.taxIdMatch !== false">{{ t('librefinance', 'Checked with the bank') }}</span>
            <span v-else-if="d.verification" class="lf-payee-warning">{{ t('librefinance', 'Holder CPF/CNPJ differs from the contact') }}</span>
            <span v-else-if="d.method === 'pix_key'" class="lf-muted">{{ t('librefinance', 'Not checked') }}</span>
          </td>
          <td v-if="canManage">
            <NcActions :aria-label="t('librefinance', 'Actions for payment details {destination}', { destination: d.masked }, { escape: false, sanitize: false })" :force-menu="true">
              <NcActionButton v-if="d.status === 'pending'" close-after-click @click="confirm(d)">
                <template #icon><NcIconSvgWrapper :path="mdiCheck" :size="20" /></template>
                {{ t('librefinance', 'Confirm') }}
              </NcActionButton>
              <NcActionButton v-if="d.status === 'pending'" close-after-click @click="beginReject(d)">
                <template #icon><NcIconSvgWrapper :path="mdiClose" :size="20" /></template>
                {{ t('librefinance', 'Reject') }}
              </NcActionButton>
              <NcActionButton close-after-click @click="begin(d)">
                <template #icon><NcIconSvgWrapper :path="mdiPencilOutline" :size="20" /></template>
                {{ t('librefinance', 'Edit') }}
              </NcActionButton>
              <NcActionButton v-if="!d.preferred && d.status !== 'pending'" close-after-click @click="prefer(d)">
                <template #icon><NcIconSvgWrapper :path="mdiStarOutline" :size="20" /></template>
                {{ t('librefinance', 'Make preferred') }}
              </NcActionButton>
              <NcActionButton v-if="d.method === 'pix_key'" close-after-click @click="verify(d)">
                <template #icon><NcIconSvgWrapper :path="mdiShieldCheckOutline" :size="20" /></template>
                {{ t('librefinance', 'Check Pix key with the bank') }}
              </NcActionButton>
              <NcActionButton close-after-click @click="draft = null; rejectTarget = null; archiveTarget = d">
                <template #icon><NcIconSvgWrapper :path="mdiArchiveOutline" :size="20" /></template>
                {{ t('librefinance', 'Archive') }}
              </NcActionButton>
            </NcActions>
          </td>
        </tr></tbody>
      </table>
    </div>

    <div v-if="archiveTarget" class="lf-dialog-form" role="group" :aria-label="t('librefinance', 'Archive payment details')">
      <NcNoteCard type="warning">
        {{ t('librefinance', 'Archive {destination}? It will no longer be used for new payments and stays in the history.', { destination: archiveTarget.masked }, { escape: false, sanitize: false }) }}
      </NcNoteCard>
      <div class="lf-form-actions">
        <NcButton variant="tertiary" @click="archiveTarget = null">{{ t('librefinance', 'Cancel') }}</NcButton>
        <NcButton variant="error" :disabled="working" @click="archive">{{ t('librefinance', 'Archive') }}</NcButton>
      </div>
    </div>

    <div v-if="rejectTarget" class="lf-dialog-form" role="group" :aria-label="t('librefinance', 'Reject payment details')">
      <NcNoteCard type="warning">
        {{ t('librefinance', 'Reject {destination}? It will be archived and never used for payments.', { destination: rejectTarget.masked }, { escape: false, sanitize: false }) }}
      </NcNoteCard>
      <NcTextField v-model="reason" :label="t('librefinance', 'Reason')" :maxlength="REJECTION_REASON_MAX" />
      <div class="lf-form-actions">
        <NcButton variant="tertiary" @click="rejectTarget = null">{{ t('librefinance', 'Cancel') }}</NcButton>
        <NcButton variant="error" :disabled="working" @click="reject">{{ t('librefinance', 'Reject') }}</NcButton>
      </div>
    </div>

    <div v-if="draft" class="lf-dialog-form" role="group"
      :aria-label="draft.id ? t('librefinance', 'Edit payment details') : t('librefinance', 'Add payment details')">
      <LfSelect id="lf-payee-method" v-model="draft.method" :options="methods" :label="t('librefinance', 'Payment method')" />
      <template v-if="draft.method === 'pix_key'">
        <LfSelect id="lf-payee-key-type" v-model="draft.keyType" :options="keyTypes" :label="t('librefinance', 'Pix key type')" />
        <NcTextField v-model="draft.pixKey" :label="t('librefinance', 'Pix key')" maxlength="80" autocomplete="off" />
      </template>
      <template v-else>
        <NcTextField v-model="draft.bankCode" :label="t('librefinance', 'Bank code (3 digits)')" maxlength="3"
          inputmode="numeric" :required="draft.method === 'ted'" @update:model-value="bankCodeChanged" />
        <NcTextField v-model="draft.ispb" :label="t('librefinance', 'Bank ISPB (8 digits)')" maxlength="8"
          inputmode="numeric" />
        <NcTextField v-model="draft.branch" :label="t('librefinance', 'Branch (without digit)')" maxlength="4" inputmode="numeric" />
        <NcTextField v-model="draft.account" :label="t('librefinance', 'Account number (without digit)')" maxlength="20"
          inputmode="numeric" autocomplete="off" />
        <NcTextField v-model="draft.accountDigit" :label="t('librefinance', 'Account digit')" maxlength="2" />
        <LfSelect id="lf-payee-account-type" v-model="draft.accountType" :options="accountTypes" :label="t('librefinance', 'Account type')" />
        <NcTextField v-model="draft.holderName" :label="t('librefinance', 'Account holder name')" maxlength="140" />
        <NcTextField v-model="draft.holderTaxId" :label="t('librefinance', 'Account holder CPF/CNPJ')" maxlength="18" autocomplete="off" />
      </template>
      <NcNoteCard v-if="draft.id" type="info">
        {{ t('librefinance', 'Changing the key or account removes the bank check.') }}
      </NcNoteCard>
      <NcNoteCard v-if="draft.id && destinations.find(d => d.id === draft.id)?.status === 'pending'" type="info">
        {{ t('librefinance', 'Saving your correction confirms these payment details.') }}
      </NcNoteCard>
      <NcCheckboxRadioSwitch v-if="!draft.id" v-model="draft.preferred" type="checkbox">
        {{ t('librefinance', 'Use for new payments (preferred)') }}
      </NcCheckboxRadioSwitch>
      <div class="lf-form-actions">
        <NcButton variant="tertiary" @click="draft = null">{{ t('librefinance', 'Cancel') }}</NcButton>
        <NcButton variant="primary" :disabled="working" @click="save">{{ t('librefinance', 'Save payment details') }}</NcButton>
      </div>
    </div>
  </section>
</template>
<style scoped>
.lf-payee-destinations { display: grid; gap: 8px; margin-top: 16px; }
.lf-payee-status { display: flex; flex-wrap: wrap; gap: 4px 10px; }
.lf-payee-warning { color: var(--color-warning-text, var(--color-main-text)); }
</style>
