<!-- SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
// "Meus dados de pagamento": the Pix keys and bank accounts the workspace pays the granted contact with.
// Only masked values come from the server; details the member sends wait for the finance team's confirmation.
import { computed, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import LfSelect from './LfSelect.vue'
import { KNOWN_BANKS, destinationPayload, emptyDestinationDraft, portalPaymentSummary } from '../payeeDestinations.js'

const props = defineProps({
  grant: { type: Object, required: true },
})
// After details were sent, preferred or removed (the payment details wizard follows it); busy while a form
// is open or a request is saving.
const emit = defineEmits(['changed', 'busy'])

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
const statusLabels = {
  confirmed: t('librefinance', 'Confirmed'),
  pending: t('librefinance', 'Waiting for finance confirmation'),
}

const destinations = ref([])
const maxPending = ref(0)
const loading = ref(false)
const working = ref(false)
const problem = ref('')
const notice = ref('')
const draft = ref(null)
let sequence = 0

watch(() => Boolean(working.value || draft.value), value => emit('busy', value), { immediate: true })

const summary = computed(() => portalPaymentSummary(destinations.value, maxPending.value))
const base = computed(() => '/apps/librefinance/api/portal/spaces/' + Number(props.grant.spaceId) + '/contacts/'
  + Number(props.grant.contactId) + '/payment-destinations')
const methodLabel = value => methods.find(m => m.value === value)?.label || value
const keyTypeLabel = value => keyTypes.find(k => k.value === value)?.label || value

function message(error) {
  switch (error?.response?.data?.error) {
  case 'invalid_pix_key':
    return t('librefinance', 'Check the Pix key and its type.')
  case 'invalid_payment_destination':
    return t('librefinance', 'Check the bank details: bank, branch, account, account type, holder name and CPF/CNPJ.')
  case 'payee_holder_tax_id_mismatch':
    return t('librefinance', 'The account or CPF/CNPJ key must be in your own name (your CPF/CNPJ registered with the cooperative).')
  case 'payee_destination_duplicate':
    return t('librefinance', 'These payment details are already registered.')
  case 'portal_destination_limit':
    return t('librefinance', 'Several payment details are already waiting for confirmation. Wait for the finance team.')
  case 'portal_destination_read_only':
    return t('librefinance', 'Payment details registered by the finance team can only be changed by the finance team.')
  default:
    return t('librefinance', 'The payment details could not be saved. Try again later or ask the finance team.')
  }
}

async function load() {
  const token = ++sequence
  loading.value = true
  problem.value = ''
  try {
    const { data } = await axios.get(generateUrl(base.value))
    if (token !== sequence) return
    destinations.value = data.destinations
    maxPending.value = data.maxPending
  } catch {
    if (token === sequence) {
      destinations.value = []
      problem.value = t('librefinance', 'Your payment details could not be loaded. Try again later.')
    }
  } finally {
    if (token === sequence) loading.value = false
  }
}
watch(() => props.grant.spaceId + ':' + props.grant.contactId, () => {
  draft.value = null
  notice.value = ''
  load()
}, { immediate: true })

function begin() {
  problem.value = ''
  notice.value = ''
  draft.value = emptyDestinationDraft(props.grant.contactName, '')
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
  const token = sequence
  try {
    await action()
    if (token !== sequence) return
    notice.value = done
    emit('changed')
    await load()
  } catch (error) {
    if (token === sequence) problem.value = message(error)
  } finally {
    working.value = false
  }
}

function send() {
  const current = draft.value
  if (!current) return
  run(async () => {
    await axios.post(generateUrl(base.value), { ...destinationPayload(current), preferred: current.preferred })
    draft.value = null
  }, t('librefinance', 'Payment details sent. The finance team will confirm them before any payment.'))
}

function prefer(destination) {
  run(() => axios.post(generateUrl(base.value + '/' + Number(destination.id) + '/preferred')),
    destination.status === 'confirmed'
      ? t('librefinance', 'Payments will use these details.')
      : t('librefinance', 'Payments will use these details once the finance team confirms them.'))
}

function archive(destination) {
  run(() => axios.delete(generateUrl(base.value + '/' + Number(destination.id))),
    t('librefinance', 'Payment details removed.'))
}
</script>

<template>
  <div class="lf-portal-payment">
    <p class="lf-muted">
      {{ t('librefinance', 'Where the cooperative pays you. Details you send are used only after the finance team confirms them.') }}
    </p>
    <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
    <NcNoteCard v-if="notice" type="success" role="status">{{ notice }}</NcNoteCard>
    <NcLoadingIcon v-if="loading && !destinations.length" :size="20" />
    <p v-else-if="!destinations.length" class="lf-muted">{{ t('librefinance', 'No payment details registered.') }}</p>
    <ul v-else class="lf-portal-payment__list">
      <li v-for="d in destinations" :key="d.id">
        <span>{{ methodLabel(d.method) }}<span v-if="d.keyType" class="lf-muted"> · {{ keyTypeLabel(d.keyType) }}</span></span>
        <span class="lf-code">{{ d.masked }}</span>
        <strong v-if="d.preferred">{{ t('librefinance', 'Used for payments') }}</strong>
        <span v-else-if="d.preferenceRequested" class="lf-muted">{{ t('librefinance', 'Will be used once confirmed') }}</span>
        <span :class="d.status === 'pending' ? 'lf-portal-payment__pending' : 'lf-muted'">{{ statusLabels[d.status] || d.status }}</span>
        <NcButton v-if="!d.preferred && !d.preferenceRequested" variant="tertiary" :disabled="working" @click="prefer(d)">
          {{ t('librefinance', 'Use for payments') }}
        </NcButton>
        <NcButton v-if="d.sentByMember" variant="tertiary" :disabled="working" @click="archive(d)">
          {{ t('librefinance', 'Remove') }}
        </NcButton>
      </li>
    </ul>
    <NcButton v-if="!draft && summary.canSend" variant="secondary" :disabled="working || loading" @click="begin">
      {{ t('librefinance', 'Add payment details') }}
    </NcButton>
    <p v-else-if="!draft && !loading && maxPending" class="lf-muted">
      {{ t('librefinance', 'Several payment details are already waiting for confirmation. Wait for the finance team.') }}
    </p>
    <form v-if="draft" class="lf-portal-payment__form" @submit.prevent="send">
      <LfSelect id="lf-portal-payee-method" v-model="draft.method" :options="methods" :label="t('librefinance', 'Payment method')" />
      <template v-if="draft.method === 'pix_key'">
        <LfSelect id="lf-portal-payee-key-type" v-model="draft.keyType" :options="keyTypes" :label="t('librefinance', 'Pix key type')" />
        <NcTextField v-model="draft.pixKey" :label="t('librefinance', 'Pix key')" maxlength="80" autocomplete="off" />
      </template>
      <template v-else>
        <NcTextField v-model="draft.bankCode" :label="t('librefinance', 'Bank code (3 digits)')" maxlength="3"
          inputmode="numeric" :required="draft.method === 'ted'" @update:model-value="bankCodeChanged" />
        <NcTextField v-model="draft.ispb" :label="t('librefinance', 'Bank ISPB (8 digits)')" maxlength="8" inputmode="numeric" />
        <NcTextField v-model="draft.branch" :label="t('librefinance', 'Branch (without digit)')" maxlength="4" inputmode="numeric" />
        <NcTextField v-model="draft.account" :label="t('librefinance', 'Account number (without digit)')" maxlength="20"
          inputmode="numeric" autocomplete="off" />
        <NcTextField v-model="draft.accountDigit" :label="t('librefinance', 'Account digit')" maxlength="2" />
        <LfSelect id="lf-portal-payee-account-type" v-model="draft.accountType" :options="accountTypes" :label="t('librefinance', 'Account type')" />
        <NcTextField v-model="draft.holderName" :label="t('librefinance', 'Account holder name')" maxlength="140" />
        <NcTextField v-model="draft.holderTaxId" :label="t('librefinance', 'Account holder CPF/CNPJ')" maxlength="18" autocomplete="off" />
      </template>
      <NcCheckboxRadioSwitch v-model="draft.preferred" type="checkbox">
        {{ t('librefinance', 'Use for payments once confirmed') }}
      </NcCheckboxRadioSwitch>
      <div class="lf-form-actions">
        <NcButton variant="tertiary" @click="draft = null">{{ t('librefinance', 'Cancel') }}</NcButton>
        <NcButton type="submit" variant="primary" :disabled="working">{{ t('librefinance', 'Send payment details') }}</NcButton>
      </div>
    </form>
  </div>
</template>

<style scoped>
.lf-portal-payment { display: flex; flex-direction: column; gap: calc(var(--default-grid-baseline) * 2); }
.lf-portal-payment__list { margin: 0; padding: 0; list-style: none; display: flex; flex-direction: column; gap: var(--default-grid-baseline); }
.lf-portal-payment__list li { display: flex; flex-wrap: wrap; align-items: center; gap: calc(var(--default-grid-baseline) * 2); }
.lf-portal-payment__pending { color: var(--color-warning-text, var(--color-main-text)); }
.lf-portal-payment__form { display: grid; gap: calc(var(--default-grid-baseline) * 2); max-width: 520px; }
</style>
