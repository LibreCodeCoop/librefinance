<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, onMounted, ref } from 'vue'
import { getCanonicalLocale, t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import EvidenceLinkPanel from './EvidenceLinkPanel.vue'
import LfSelect from './LfSelect.vue'
import { formatInstant, formatLedgerDate } from '../date.js'
import { describeRule } from '../recurrenceRule.js'
import { financeApi, listRecurringInvoiceTemplates } from '../services/api.js'
import { actionLabel, approval, attentionLabel, contractError, contractModule, renewalOptions, statusLabel } from '../contracts.js'

const props = defineProps({ contractId: { type: Number, required: true } })
const emit = defineEmits(['close', 'changed', 'edit', 'amend'])
const w = inject('lfWorkspace')
const spaceId = Number(w.activeId.value)
const root = '/contracts/' + props.contractId
const detail = ref(null)
const busy = ref(true)
const error = ref('')
const contract = computed(() => detail.value?.contract)
const totals = computed(() => contract.value.totals)
const terms = computed(() => contract.value.terms)
const canWrite = computed(() => w.writable.value)
const money = minor => w.money(minor)
const raw = { escape: false, sanitize: false }
const decimal = (1.5).toLocaleString(getCanonicalLocale()).charAt(1)
// What is being confirmed: { action: 'activate' | 'suspend' | 'resume' | 'end', preview? }
const asking = ref(null)
const reason = ref('')
const templates = ref([])
const templateId = ref(0)

const templateOptions = computed(() => [{ value: 0, label: t('librefinance', 'Create a new recurrence') },
  ...templates.value.map(row => ({ value: row.id, label: row.numberPrefix + '-' + row.id + ' · ' + row.lines[0].description }))])
const periodLabel = period => {
  if (period.document) {
    return { draft: t('librefinance', 'Draft created'), issued: t('librefinance', 'Issued'),
      partially_paid: t('librefinance', 'Partially paid'), paid: t('librefinance', 'Paid'),
      cancelled: t('librefinance', 'Cancelled') }[period.document.status] || t('librefinance', 'Removed')
  }
  return { pending: t('librefinance', 'Scheduled'), claimed: t('librefinance', 'Generating'),
    created: t('librefinance', 'Removed'), blocked: t('librefinance', 'Blocked'),
    cancelled: t('librefinance', 'Not billed') }[period.status] || period.status
}
const question = computed(() => ({
  activate: t('librefinance', 'Put this contract in force'),
  suspend: t('librefinance', 'Suspend this contract'),
  resume: t('librefinance', 'Resume this contract'),
  end: t('librefinance', 'End this contract'),
})[asking.value?.action])

async function run(work) {
  busy.value = true
  error.value = ''
  try {
    await work()
  } catch (cause) {
    error.value = contractError(cause)
  } finally {
    busy.value = false
  }
}
const load = () => run(async () => { detail.value = await financeApi(contractModule, spaceId, root) })
function ask(action) {
  reason.value = ''
  asking.value = { action }
}
const askActivation = () => run(async () => {
  const preview = await financeApi(contractModule, spaceId, root + '/billing-preview')
  const kind = contract.value.kind === 'supplier' ? 'bill' : 'invoice'
  const page = await listRecurringInvoiceTemplates(spaceId)
  templates.value = page.templates.filter(row => row.status === 'active' && !row.contractId
    && row.kind === kind && row.contactId === contract.value.contactId)
  templateId.value = 0
  asking.value = { action: 'activate', preview }
})
const confirm = () => run(async () => {
  const { action, preview } = asking.value
  const body = { expectedVersion: contract.value.version }
  detail.value = await financeApi(contractModule, spaceId, root + '/' + action, 'POST', action === 'activate'
    ? { ...body, ...(templateId.value ? { templateId: Number(templateId.value) } : approval(preview.occurrences)) }
    : { ...body, reason: reason.value.trim() })
  asking.value = null
  emit('changed')
})
onMounted(load)
</script>

<template>
  <NcDialog open size="large" content-classes="lf-finance-dialog-content"
    :name="contract ? t('librefinance', 'Contract {number}', { number: contract.number }, raw) : t('librefinance', 'Contract')"
    @update:open="!$event && !busy && emit('close')">
    <div class="lf-dialog-form" data-testid="contract-detail">
      <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
      <NcLoadingIcon v-if="!contract && busy" :size="28" />
      <form v-else-if="contract && asking" class="lf-dialog-form" data-testid="contract-confirm" @submit.prevent="confirm">
        <h3>{{ question }}</h3>
        <template v-if="asking.action === 'activate'">
          <LfSelect v-if="templates.length" id="lf-contract-template" v-model="templateId" :options="templateOptions"
            :label="t('librefinance', 'Recurrence')" :disabled="busy" />
          <template v-if="!templateId && asking.preview.occurrences.length">
            <p>{{ t('librefinance', 'A draft is created on each date below. Nothing is posted or paid automatically.') }}</p>
            <div class="lf-detail-table-scroll">
              <table class="lf-detail-table" data-testid="contract-billing-preview">
                <thead><tr>
                  <th scope="col">{{ t('librefinance', 'Issue date') }}</th>
                  <th scope="col">{{ t('librefinance', 'Due date') }}</th>
                  <th scope="col" class="lf-detail-number">{{ t('librefinance', 'Total') }}</th>
                </tr></thead>
                <tbody><tr v-for="row in asking.preview.occurrences" :key="row.index">
                  <td><time :datetime="row.issueOn">{{ formatLedgerDate(row.issueOn) }}</time></td>
                  <td><time :datetime="row.dueOn">{{ formatLedgerDate(row.dueOn) }}</time></td>
                  <td class="lf-detail-number">{{ money(row.totalMinor) }}</td>
                </tr></tbody>
              </table>
            </div>
            <p v-if="!asking.preview.complete" class="lf-muted">
              {{ t('librefinance', 'The rule continues after the dates below; the next ones are scheduled automatically as time goes by.') }}
            </p>
          </template>
          <p v-else-if="templateId">{{ t('librefinance', 'The contract takes the dates, items and prices of this recurrence.') }}</p>
          <p v-else>{{ t('librefinance', 'This contract has no recurring billing.') }}</p>
        </template>
        <template v-else>
          <p v-if="asking.action === 'suspend'">{{ t('librefinance', 'No new document is created while the contract is suspended. Existing documents stay.') }}</p>
          <p v-if="asking.action === 'resume'">{{ t('librefinance', 'Billing continues from today. The dates that passed during the suspension are not billed.') }}</p>
          <p v-if="asking.action === 'end'">{{ t('librefinance', 'The dates still open are cancelled for good. Existing documents stay and can still be paid.') }}</p>
          <NcTextField v-model="reason" maxlength="500" :required="asking.action !== 'resume'"
            :label="asking.action === 'resume' ? t('librefinance', 'Reason (optional)') : t('librefinance', 'Reason')" :disabled="busy" />
        </template>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" :disabled="busy" @click="asking = null">{{ t('librefinance', 'Back') }}</NcButton>
          <NcButton type="submit" :variant="asking.action === 'end' ? 'error' : 'primary'"
            :disabled="busy || (!['activate', 'resume'].includes(asking.action) && !reason.trim())">{{ t('librefinance', 'Confirm') }}</NcButton>
        </div>
      </form>
      <template v-else-if="contract">
        <div v-if="canWrite" class="lf-form-actions">
          <NcButton v-if="contract.status !== 'ended'" variant="secondary" :disabled="busy" @click="emit('edit', contract)">{{ t('librefinance', 'Edit') }}</NcButton>
          <NcButton v-if="contract.status === 'active'" variant="secondary" :disabled="busy" @click="emit('amend', contract)">{{ t('librefinance', 'Amend') }}</NcButton>
          <NcButton v-if="contract.status === 'active'" variant="tertiary" :disabled="busy" @click="ask('suspend')">{{ t('librefinance', 'Suspend') }}</NcButton>
          <NcButton v-if="contract.status !== 'ended'" variant="tertiary" :disabled="busy" @click="ask('end')">{{ t('librefinance', 'End') }}</NcButton>
          <NcButton v-if="contract.status === 'suspended'" variant="primary" :disabled="busy" @click="ask('resume')">{{ t('librefinance', 'Resume') }}</NcButton>
          <NcButton v-if="contract.status === 'draft'" variant="primary" :disabled="busy" @click="askActivation">{{ t('librefinance', 'Put in force') }}</NcButton>
        </div>
        <dl class="lf-invoice-view-grid">
          <div><dt>{{ contract.kind === 'supplier' ? t('librefinance', 'Supplier') : t('librefinance', 'Customer') }}</dt><dd>{{ contract.contactName }}</dd></div>
          <div><dt>{{ t('librefinance', 'What it is about') }}</dt><dd>{{ contract.title }}</dd></div>
          <div><dt>{{ t('librefinance', 'Status') }}</dt>
            <dd data-testid="contract-status">{{ statusLabel(contract.status) }}<small v-if="attentionLabel(contract)"> · {{ attentionLabel(contract) }}</small></dd></div>
          <div><dt>{{ t('librefinance', 'Dates') }}</dt>
            <dd>{{ formatLedgerDate(contract.startsOn) }} – {{ contract.endsOn ? formatLedgerDate(contract.endsOn) : t('librefinance', 'no end') }}</dd></div>
          <div><dt>{{ t('librefinance', 'Renewal') }}</dt>
            <dd>{{ renewalOptions().find(option => option.value === contract.renewal)?.label }}
              <small v-if="contract.noticeOn"> · {{ t('librefinance', 'warn from {date}', { date: formatLedgerDate(contract.noticeOn) }, raw) }}</small></dd></div>
          <div v-if="contract.responsible"><dt>{{ t('librefinance', 'Person responsible') }}</dt><dd>{{ contract.responsible }}</dd></div>
          <div v-if="terms"><dt>{{ t('librefinance', 'Billing') }}</dt>
            <dd>{{ describeRule({ ...terms, limitBy: contract.endsOn ? 'until' : 'never', untilOn: formatLedgerDate(contract.endsOn || '') }) }}
              <small> · {{ t('librefinance', 'due in {count} days', { count: terms.dueDays }) }}</small></dd></div>
          <div v-if="contract.notes" class="lf-invoice-view-grid__full"><dt>{{ t('librefinance', 'Notes') }}</dt><dd class="lf-detail-notes">{{ contract.notes }}</dd></div>
        </dl>
        <ul v-if="totals.templateId" class="lf-detail-list" data-testid="contract-totals" :aria-label="t('librefinance', 'Contract totals')">
          <li><span>{{ totals.agreedThrough
            ? t('librefinance', 'Agreed up to {date}', { date: formatLedgerDate(totals.agreedThrough) }, raw) : t('librefinance', 'Agreed') }}</span>
            <strong>{{ money(totals.agreedMinor) }}</strong></li>
          <li v-if="totals.draftMinor"><span>{{ t('librefinance', 'In drafts, not issued') }}</span><strong>{{ money(totals.draftMinor) }}</strong></li>
          <li><span>{{ t('librefinance', 'Invoiced') }}</span><strong>{{ money(totals.invoicedMinor) }}</strong></li>
          <li><span>{{ contract.kind === 'supplier' ? t('librefinance', 'Paid') : t('librefinance', 'Received') }}</span><strong>{{ money(totals.paidMinor) }}</strong></li>
          <li><span>{{ t('librefinance', 'Still open') }}</span><strong>{{ money(totals.openMinor) }}</strong></li>
        </ul>
        <details v-if="detail.periods.length" open>
          <summary>{{ t('librefinance', 'Periods') }}</summary>
          <div class="lf-detail-table-scroll"><table class="lf-detail-table" data-testid="contract-periods">
            <thead><tr>
              <th scope="col">{{ t('librefinance', 'Issue date') }}</th>
              <th scope="col">{{ t('librefinance', 'Due date') }}</th>
              <th scope="col" class="lf-detail-number">{{ t('librefinance', 'Agreed') }}</th>
              <th scope="col">{{ t('librefinance', 'Document') }}</th>
              <th scope="col">{{ t('librefinance', 'Status') }}</th>
            </tr></thead>
            <tbody><tr v-for="period in detail.periods" :key="period.index">
              <td><time :datetime="period.issueOn">{{ formatLedgerDate(period.issueOn) }}</time></td>
              <td><time :datetime="period.dueOn">{{ formatLedgerDate(period.dueOn) }}</time></td>
              <td class="lf-detail-number">{{ money(period.agreedMinor) }}</td>
              <td>{{ period.document ? period.document.number : '—' }}</td>
              <td>{{ periodLabel(period) }}</td>
            </tr></tbody>
          </table></div>
        </details>
        <details>
          <summary>{{ t('librefinance', 'Signed contract and amendments') }}</summary>
          <EvidenceLinkPanel :space-id="spaceId" subject-type="contract" :subject-id="'contract:' + contract.id"
            :subject-label="contract.number" :can-link="canWrite" :can-revoke="w.manager.value" />
        </details>
        <details>
          <summary>{{ t('librefinance', 'History') }}</summary>
          <ul class="lf-detail-list" data-testid="contract-history">
            <li v-for="version in detail.versions" :key="version.version">
              <span>{{ actionLabel(version.action) }}
                <template v-if="version.percent"> · {{ version.percent.replace('.', decimal) }}%{{ version.indexName ? ' ' + version.indexName : '' }}</template>
                <template v-if="version.action === 'amended'"> · {{ t('librefinance', 'from {date}', { date: formatLedgerDate(version.effectiveOn) }, raw) }}</template>
                <template v-if="version.reason"> · {{ version.reason }}</template></span>
              <small>{{ version.author }} · {{ formatInstant(version.createdAt) }}</small>
            </li>
          </ul>
        </details>
      </template>
    </div>
  </NcDialog>
</template>
