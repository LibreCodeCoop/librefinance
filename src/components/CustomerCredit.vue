<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// What a customer owes and, for who may see it, the credit limit. With a draft sale it also takes the approval;
// with editable it sets the limit.
import { inject, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import LfSelect from './LfSelect.vue'
import { formatInstant } from '../date.js'
import { latestRequest } from '../latestRequest.js'
import { parseContextMoney } from '../money.js'
import { approveCredit, creditError, readCredit, saveCredit } from '../creditLimitApi.js'

const props = defineProps({
  contactId: { type: Number, required: true },
  invoiceId: { type: Number, default: 0 },
  editable: { type: Boolean, default: false },
})
const { activeId, space, money, amountInput } = inject('lfWorkspace')
const credit = ref(null)
const problem = ref('')
const notice = ref('')
const reason = ref('')
const limit = ref('')
const mode = ref('approval')
const busy = ref(false)
const requests = latestRequest()
const raw = { escape: false, sanitize: false }
const modes = [{ value: 'approval', label: t('librefinance', 'Require approval') }, { value: 'warn', label: t('librefinance', 'Only warn') }]

function show(data) {
  credit.value = data
  limit.value = data.limit ? amountInput(data.limit.limitMinor) : ''
  mode.value = data.limit?.mode || 'approval'
}
watch(() => [activeId.value, props.contactId, props.invoiceId], async () => {
  const signal = requests.start()
  credit.value = null
  problem.value = ''
  notice.value = ''
  if (!props.contactId) return
  try {
    const data = await readCredit(Number(activeId.value), props.contactId, props.invoiceId)
    if (!signal.aborted) show(data)
  } catch (cause) { if (!signal.aborted) problem.value = creditError(cause) }
}, { immediate: true })

async function run(task, done) {
  if (busy.value) return
  const signal = requests.start()
  busy.value = true
  problem.value = ''
  notice.value = ''
  try {
    const data = await task()
    if (!signal.aborted) { show(data); notice.value = done; reason.value = '' }
  } catch (cause) {
    if (signal.aborted) return
    problem.value = creditError(cause)
    if (cause?.response?.status === 409) {
      try {
        const data = await readCredit(Number(activeId.value), props.contactId, props.invoiceId)
        if (!signal.aborted) show(data)
      } catch { /* the first problem stays */ }
    }
  } finally { busy.value = false }
}
const approve = () => run(() => approveCredit(Number(activeId.value), props.contactId,
  { invoiceId: props.invoiceId, exposureMinor: credit.value.exposureMinor, reason: reason.value.trim() }), t('librefinance', 'Exception recorded. The sale can be confirmed.'))
function save() {
  let value = null
  if (limit.value.trim() !== '') {
    try { value = parseContextMoney(limit.value, space.value, [], { allowZero: true }) } catch { problem.value = t('librefinance', 'Enter a valid amount, or leave it empty for no limit.'); return }
  }
  return run(() => saveCredit(Number(activeId.value), props.contactId, value, mode.value),
    value === null ? t('librefinance', 'This customer has no credit limit.') : t('librefinance', 'Credit limit saved.'))
}
</script>

<template>
  <section v-if="credit || problem" class="lf-dialog-form" data-testid="customer-credit" :aria-label="t('librefinance', 'Customer credit')">
    <h3 v-if="editable">{{ t('librefinance', 'Customer credit') }}</h3>
    <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
    <NcNoteCard v-if="notice" type="success" role="status">{{ notice }}</NcNoteCard>
    <template v-if="credit">
      <NcNoteCard v-if="credit.exceeded" type="warning" data-testid="credit-exceeded">
        {{ t('librefinance', 'Above the credit limit: {exposure} for a limit of {limit}.', { exposure: money(credit.exposureMinor), limit: money(credit.limit.limitMinor) }, raw) }}
        <template v-if="credit.limit.mode === 'approval' && invoiceId"> {{ t('librefinance', 'An approval is needed to confirm it.') }}</template></NcNoteCard>
      <p class="lf-muted">{{ t('librefinance', 'This customer owes {open}, of which {overdue} overdue.', { open: money(credit.openMinor), overdue: money(credit.overdueMinor) }, raw) }}</p>
      <ul v-if="credit.approvals.length" class="lf-detail-list"><li v-for="approval in credit.approvals" :key="approval.approvedAt + ':' + approval.exposureMinor">
        {{ t('librefinance', 'Up to {amount} approved by {user} on {date}: {reason}', { amount: money(approval.exposureMinor), user: approval.approvedBy, date: formatInstant(approval.approvedAt), reason: approval.reason }, raw) }}</li></ul>
      <!-- Not a form of its own: it may sit inside the form of the contact. -->
      <div v-if="invoiceId && credit.exceeded && credit.limit.mode === 'approval' && !credit.approvals.some(approval => approval.exposureMinor >= credit.exposureMinor)" class="lf-form-grid">
        <NcTextField v-model="reason" :label="t('librefinance', 'Reason for the exception')" maxlength="500" />
        <NcButton variant="secondary" :disabled="busy || !reason.trim()" @click="approve">{{ t('librefinance', 'Approve exception') }}</NcButton>
      </div>
      <div v-if="editable && credit.visible" class="lf-form-grid">
        <NcTextField v-model="limit" :label="t('librefinance', 'Credit limit (empty for none)')" inputmode="decimal" />
        <LfSelect :id="'lf-credit-mode-' + contactId" v-model="mode" :label="t('librefinance', 'Above the limit')" :options="modes" />
        <NcButton variant="secondary" :disabled="busy" @click="save">{{ t('librefinance', 'Save credit limit') }}</NcButton>
      </div>
    </template>
  </section>
</template>
