<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { onMounted, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import RecurringInvoiceTemplateDialog from './RecurringInvoiceTemplateDialog.vue'
import {
  changeRecurringInvoice, listRecurringInvoiceTemplates, recurringInvoiceError,
} from '../services/api.js'

const props = defineProps({
  spaceId: { type: Number, required: true },
  taxes: { type: Array, default: () => [] },
  canWrite: { type: Boolean, default: false },
  parseMoney: { type: Function, required: true },
  formatMoney: { type: Function, required: true },
})
const emit = defineEmits(['changed'])

const templates = ref([])
const next = ref(null)
const error = ref('')
const status = ref('')
const busy = ref(false)
const creating = ref(false)
const stopTarget = ref(null)

const stateLabel = state => ({
  active: t('librefinance', 'Active'), paused: t('librefinance', 'Paused'), stopped: t('librefinance', 'Stopped'),
})[state] || state
const occurrenceLabel = state => ({
  pending: t('librefinance', 'Scheduled'), claimed: t('librefinance', 'Generating'),
  created: t('librefinance', 'Draft created'), blocked: t('librefinance', 'Blocked'),
  cancelled: t('librefinance', 'Cancelled'),
})[state] || state
const blockedLabel = reason => ({
  permission_denied: t('librefinance', 'The approver no longer has permission. Resume as someone with permission.'),
  approver_unavailable: t('librefinance', 'The approver is unavailable. Resume as another user.'),
  currency_mismatch: t('librefinance', 'The workspace currency changed.'),
  amount_changed: t('librefinance', 'Taxes changed the approved amount. Create a new recurrence.'),
  invoice_number_conflict: t('librefinance', 'The document number is already used.'),
  contact_not_found: t('librefinance', 'The customer or supplier is no longer available.'),
  tax_rule_not_found: t('librefinance', 'An applicable tax rule is no longer available.'),
})[reason] || t('librefinance', 'Generation was blocked. Review the recurrence and resume it.')

async function load(after = 0) {
  busy.value = true
  error.value = ''
  try {
    const page = await listRecurringInvoiceTemplates(props.spaceId, after)
    templates.value = after ? [...templates.value, ...page.templates] : page.templates
    next.value = page.nextAfterId
  } catch (e) {
    error.value = recurringInvoiceError(e)
  } finally {
    busy.value = false
  }
}

async function act(template, action) {
  busy.value = true
  error.value = ''
  status.value = ''
  try {
    const updated = await changeRecurringInvoice(props.spaceId, template.id, action)
    templates.value = templates.value.map(item => item.id === updated.id ? updated : item)
    status.value = {
      pause: t('librefinance', 'Recurrence paused. No drafts are generated while paused.'),
      resume: t('librefinance', 'Recurrence resumed. Blocked dates will be retried.'),
      stop: t('librefinance', 'Recurrence stopped. Existing drafts were kept.'),
    }[action]
    emit('changed')
  } catch (e) {
    error.value = recurringInvoiceError(e)
  } finally {
    busy.value = false
    stopTarget.value = null
  }
}

function approved(template) {
  creating.value = false
  templates.value = [...templates.value.filter(item => item.id !== template.id), template]
  status.value = t('librefinance', 'Recurrence approved. Drafts are generated on their issue dates; nothing is issued or paid automatically.')
  emit('changed')
}

onMounted(() => load())
watch(() => props.spaceId, () => load())
</script>

<template>
  <section class="lf-surface" aria-labelledby="lf-rec-heading" data-testid="invoice-recurrence">
    <div class="lf-section-heading">
      <h3 id="lf-rec-heading">{{ t('librefinance', 'Recurring invoices and bills') }}</h3>
      <NcButton v-if="canWrite" variant="secondary" @click="creating = true">
        {{ t('librefinance', 'New recurrence') }}
      </NcButton>
    </div>
    <p class="lf-muted">
      {{ t('librefinance', 'Approved recurrences only create drafts. Issuing, posting and payment stay manual.') }}
    </p>
    <div role="alert" aria-live="assertive" data-testid="recurrence-list-error">
      <NcNoteCard v-if="error" type="error">{{ error }}</NcNoteCard>
    </div>
    <div role="status" aria-live="polite" data-testid="recurrence-status">
      <NcNoteCard v-if="status" type="success">{{ status }}</NcNoteCard>
    </div>
    <div v-for="template in templates" :key="template.id" class="lf-recurrence-item"
      :data-testid="'recurrence-' + template.id">
      <h4>
        {{ template.kind === 'invoice' ? t('librefinance', 'Sale') : t('librefinance', 'Purchase') }}
        {{ template.numberPrefix }}-{{ template.id }} ·
        <span class="lf-state">{{ stateLabel(template.status) }}</span>
      </h4>
      <p v-if="template.contractId" class="lf-muted">{{ t('librefinance', 'Controlled by a contract. Suspend, resume or end it in Contracts.') }}</p>
      <div v-if="canWrite" class="lf-form-actions">
        <NcButton v-if="template.status === 'active' && !template.contractId" size="small" variant="secondary" :disabled="busy"
          @click="act(template, 'pause')">{{ t('librefinance', 'Pause') }}</NcButton>
        <NcButton v-if="(template.status === 'paused' && !template.contractId) || (template.status === 'active' && template.occurrences.some(o => o.status === 'blocked'))"
          size="small" variant="secondary" :disabled="busy"
          @click="act(template, 'resume')">{{ t('librefinance', 'Resume') }}</NcButton>
        <NcButton v-if="template.status !== 'stopped' && !template.contractId" size="small" variant="tertiary" :disabled="busy"
          @click="stopTarget = template">{{ t('librefinance', 'Stop') }}</NcButton>
      </div>
      <div class="lf-table-scroll">
        <table class="lf-data-table">
          <caption>{{ t('librefinance', 'Occurrences') }}</caption>
          <thead><tr>
            <th scope="col">{{ t('librefinance', 'Issue date') }}</th>
            <th scope="col">{{ t('librefinance', 'Due date') }}</th>
            <th scope="col" class="lf-numeric">{{ t('librefinance', 'Total') }}</th>
            <th scope="col">{{ t('librefinance', 'Status') }}</th>
          </tr></thead>
          <tbody><tr v-for="o in template.occurrences" :key="o.index">
            <td><time :datetime="o.issueOn">{{ o.issueOn }}</time></td>
            <td><time :datetime="o.dueOn">{{ o.dueOn }}</time></td>
            <td class="lf-numeric">{{ formatMoney(o.expectedTotalMinor, template) }}</td>
            <td>
              {{ occurrenceLabel(o.status) }}
              <span v-if="o.status === 'blocked'" class="lf-muted">· {{ blockedLabel(o.blockedReason) }}</span>
            </td>
          </tr></tbody>
        </table>
      </div>
    </div>
    <p v-if="!templates.length && !busy" class="lf-muted">{{ t('librefinance', 'No recurrences approved yet.') }}</p>
    <div v-if="next" class="lf-table-footer">
      <NcButton :disabled="busy" @click="load(next)">{{ t('librefinance', 'Load more') }}</NcButton>
    </div>

    <RecurringInvoiceTemplateDialog :open="creating" :space-id="spaceId" :taxes="taxes"
      :parse-money="parseMoney" :format-money="formatMoney" @close="creating = false" @approved="approved" />
    <NcDialog :open="Boolean(stopTarget)" :name="t('librefinance', 'Stop this recurrence?')"
      @update:open="!$event && (stopTarget = null)">
      <p>{{ t('librefinance', 'Open dates are cancelled for good. Drafts already generated are kept.') }}</p>
      <template #actions>
        <NcButton variant="tertiary" @click="stopTarget = null">{{ t('librefinance', 'Cancel') }}</NcButton>
        <NcButton variant="error" :disabled="busy" @click="act(stopTarget, 'stop')">
          {{ t('librefinance', 'Stop recurrence') }}
        </NcButton>
      </template>
    </NcDialog>
  </section>
</template>
