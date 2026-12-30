<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Approval rule of payment batches: one rule for the whole workspace and an
// optional rule per bank connection that replaces it. Exempt members may
// approve alone, including batches they prepared themselves.
import { computed, inject, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import { PasswordConfirmationCancelledError, confirmPassword } from '@nextcloud/password-confirmation'
import '@nextcloud/password-confirmation/style.css'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import LfSelect from './LfSelect.vue'
import { formatMinorUnits, parseMinorUnits } from '../money.js'
import {
  deletePaymentApprovalRule, listPaymentApprovalRules, paymentError, savePaymentApprovalRule,
} from '../services/paymentBatches.js'

const props = defineProps({
  open: { type: Boolean, default: false },
  spaceId: { type: Number, required: true },
  connections: { type: Array, default: () => [] },
})
const emit = defineEmits(['close'])
const w = inject('lfWorkspace')

const loading = ref(false)
const busy = ref(false)
const error = ref('')
const notice = ref('')
const rules = ref(null)
const scope = ref(0) // 0 = whole workspace, otherwise a connection id
const form = ref(blank())

function blank() {
  return { requiredApprovals: 1, twoFrom: '', preparerMayApprove: false, exemptUserIds: [] }
}
const scopeOptions = computed(() => [
  { value: 0, label: t('librefinance', 'Whole workspace') },
  ...props.connections.filter(c => c.status !== 'revoked').map(c => ({ value: c.id,
    label: t('librefinance', 'Only {account}', { account: (w.accountNameById?.(c.bankAccountId) || '#' + c.bankAccountId) + ' · ' + c.providerName }) })),
])
const requiredOptions = computed(() => [
  { value: 1, label: t('librefinance', 'One approver') },
  { value: 2, label: t('librefinance', 'Two approvers') },
])
const stored = computed(() => {
  if (!rules.value) return null
  return Number(scope.value) === 0 ? rules.value.global
    : rules.value.connections.find(r => Number(r.connectionId) === Number(scope.value)) || null
})
const twoFromCents = computed(() => {
  if (String(form.value.twoFrom).trim() === '') return 0
  try { return parseMinorUnits(form.value.twoFrom) } catch { return -1 }
})
const memberOptions = computed(() => w.members.value.map(m => m.uid))

function fill() {
  const rule = stored.value
  form.value = rule
    ? { requiredApprovals: rule.requiredApprovals, twoFrom: rule.twoApprovalsFromCents ? formatMinorUnits(rule.twoApprovalsFromCents) : '',
      preparerMayApprove: rule.preparerMayApprove, exemptUserIds: [...rule.exemptUserIds] }
    : blank()
}
async function load() {
  loading.value = true
  error.value = ''
  try {
    rules.value = await listPaymentApprovalRules(props.spaceId)
    fill()
  } catch (cause) {
    error.value = paymentError(cause)
  } finally {
    loading.value = false
  }
}
watch(() => props.open, open => {
  if (!open) return
  scope.value = 0
  notice.value = ''
  load()
}, { immediate: true })
watch(scope, () => {
  notice.value = ''
  fill()
})
function toggleExempt(uid, on) {
  const set = new Set(form.value.exemptUserIds)
  if (on) set.add(uid)
  else set.delete(uid)
  form.value.exemptUserIds = [...set].sort()
}
async function save() {
  if (twoFromCents.value < 0) return
  busy.value = true
  error.value = ''
  notice.value = ''
  try {
    // Rules decide who may move money: Nextcloud asks for the password again.
    await confirmPassword()
    await savePaymentApprovalRule(props.spaceId, {
      connectionId: scope.value, requiredApprovals: form.value.requiredApprovals,
      twoApprovalsFromCents: twoFromCents.value || null, preparerMayApprove: form.value.preparerMayApprove,
      exemptUserIds: form.value.exemptUserIds,
    })
    rules.value = await listPaymentApprovalRules(props.spaceId)
    fill()
    notice.value = t('librefinance', 'Approval rule saved.')
  } catch (cause) {
    if (!(cause instanceof PasswordConfirmationCancelledError)) error.value = paymentError(cause)
  } finally {
    busy.value = false
  }
}
async function remove() {
  busy.value = true
  error.value = ''
  notice.value = ''
  try {
    await confirmPassword()
    rules.value = await deletePaymentApprovalRule(props.spaceId, scope.value)
    fill()
    notice.value = t('librefinance', 'Approval rule removed.')
  } catch (cause) {
    if (!(cause instanceof PasswordConfirmationCancelledError)) error.value = paymentError(cause)
  } finally {
    busy.value = false
  }
}
</script>
<template>
  <NcDialog size="normal" content-classes="lf-finance-dialog-content" :open="open" :no-close="busy"
    :name="t('librefinance', 'Payment approval rules')" @update:open="!$event && emit('close')">
    <form class="lf-dialog-form" data-test="payment-approval-rules" @submit.prevent="save">
      <p class="lf-muted">
        {{ t('librefinance', 'Without a rule, each batch needs one approver other than whoever prepared it. A rule for one bank connection replaces the workspace rule for that connection.') }}
      </p>
      <NcLoadingIcon v-if="loading" />
      <template v-else>
        <LfSelect id="lf-pay-rule-scope" v-model="scope" :options="scopeOptions" :label="t('librefinance', 'Applies to')"
          :disabled="busy" />
        <p class="lf-muted">
          {{ stored ? t('librefinance', 'Last changed by {user}.', { user: stored.updatedBy }) : t('librefinance', 'No rule saved yet: the default applies.') }}
        </p>
        <LfSelect id="lf-pay-rule-required" v-model="form.requiredApprovals" :options="requiredOptions"
          :label="t('librefinance', 'Approvals required')" :disabled="busy" />
        <NcTextField v-if="form.requiredApprovals === 1" v-model="form.twoFrom" inputmode="decimal" :disabled="busy"
          :error="twoFromCents < 0"
          :label="t('librefinance', 'Require two approvers from this batch total (optional)')" />
        <NcCheckboxRadioSwitch v-model="form.preparerMayApprove" :disabled="busy">
          {{ t('librefinance', 'Whoever prepared the batch may also approve it') }}
        </NcCheckboxRadioSwitch>
        <fieldset class="lf-pay-exempt">
          <legend>{{ t('librefinance', 'Members who approve alone') }}</legend>
          <p class="lf-muted">{{ t('librefinance', 'Their approval is enough on its own, even for batches they prepared.') }}</p>
          <NcCheckboxRadioSwitch v-for="uid in memberOptions" :key="uid" :model-value="form.exemptUserIds.includes(uid)"
            :disabled="busy" :data-exempt="uid" @update:model-value="toggleExempt(uid, $event)">
            {{ uid }}
          </NcCheckboxRadioSwitch>
          <p v-if="!memberOptions.length" class="lf-muted">{{ t('librefinance', 'No members to show.') }}</p>
        </fieldset>
      </template>
      <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
      <NcNoteCard v-if="notice" type="success">{{ notice }}</NcNoteCard>
      <div class="lf-form-actions">
        <NcButton v-if="stored" type="button" variant="tertiary" :disabled="busy || loading" @click="remove">
          {{ t('librefinance', 'Remove rule') }}
        </NcButton>
        <NcButton type="submit" variant="primary" :disabled="busy || loading || twoFromCents < 0">
          {{ t('librefinance', 'Save rule') }}
        </NcButton>
      </div>
    </form>
  </NcDialog>
</template>
<style scoped>
.lf-pay-exempt { border: 1px solid var(--color-border); border-radius: var(--border-radius-large); padding: 8px 12px; }
</style>
