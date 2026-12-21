<!-- SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
// Read-only details of one row of the activity feed. The row itself already
// carries what the list shows; the source record (journal or obligation) is read
// again through its own role-scoped endpoint, so the server decides what is visible.
import { computed, inject, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import LfAccountName from './LfAccountName.vue'
import LfContactName from './LfContactName.vue'
import { financeApi, financeError } from '../services/api.js'
import LfCategory from './LfCategory.vue'
import { formatLedgerDate } from '../date.js'

const props = defineProps({
  row: { type: Object, default: null },
  typeLabel: { type: String, default: '' },
  stateLabel: { type: String, default: '' },
})
const emit = defineEmits(['close'])
const w = inject('lfWorkspace')

const journal = ref(null)
const obligation = ref(null)
const fieldLabels = ref({})
const methodName = ref('')
const loading = ref(false)
const error = ref('')
let generation = 0

const money = minor => w.money(Number(minor), props.row)
const contactName = id => (w.contacts?.value || []).find(c => Number(c.id) === Number(id))?.name || '#' + id
const obligationStatus = status => ({
  open: t('librefinance', 'Open'),
  partial: t('librefinance', 'Partially paid'),
  paid: t('librefinance', 'Paid'),
  cancelled: t('librefinance', 'Cancelled'),
})[status] || status
const createdAt = value => {
  const seconds = Number(value)
  return Number.isFinite(seconds) && seconds > 0 ? new Date(seconds * 1000).toLocaleString() : ''
}

// A posting is a debit when positive and a credit when negative (double entry).
const postings = computed(() => (journal.value?.postings || []).map((posting, index) => ({
  key: index,
  account: w.accountNameById(posting.accountId),
  debit: posting.amountMinor > 0 ? money(posting.amountMinor) : '',
  credit: posting.amountMinor < 0 ? money(-posting.amountMinor) : '',
})))
const customValues = computed(() => {
  const values = journal.value?.custom_fields
  if (!values || Array.isArray(values)) return []
  return Object.entries(values)
    .filter(([, value]) => value !== null && value !== '')
    .map(([id, value]) => ({
      id,
      label: fieldLabels.value[id] || t('librefinance', 'Field #{id}', { id }, { escape: false, sanitize: false }),
      value: value === true ? t('librefinance', 'Yes') : value === false ? t('librefinance', 'No') : String(value),
    }))
})

async function loadJournal(spaceId, id, token) {
  const detail = await financeApi('librefinance', spaceId, '/journals/' + id)
  if (token !== generation) return
  journal.value = detail
  // Labels and names are optional context: a failure never hides the movement.
  if (detail.custom_fields && !Array.isArray(detail.custom_fields) && Object.keys(detail.custom_fields).length) {
    financeApi('librefinance', spaceId, '/custom-fields/journal').then(response => {
      if (token === generation) {
        fieldLabels.value = Object.fromEntries((response.fields || []).map(field => [String(field.id), field.label]))
      }
    }).catch(() => {})
  }
  if (detail.payment_method_id) {
    financeApi('librefinance', spaceId, '/payment-methods').then(response => {
      const method = (response.methods || response.paymentMethods || [])
        .find(item => Number(item.id) === Number(detail.payment_method_id))
      if (token === generation) methodName.value = method?.name || '#' + detail.payment_method_id
    }).catch(() => { if (token === generation) methodName.value = '#' + detail.payment_method_id })
  }
}

async function load() {
  const token = ++generation
  journal.value = null
  obligation.value = null
  fieldLabels.value = {}
  methodName.value = ''
  error.value = ''
  loading.value = false
  const row = props.row
  if (!row) return
  const spaceId = Number(w.activeId.value)
  loading.value = row.source === 'journal' || row.source === 'obligation'
  try {
    if (row.source === 'journal') await loadJournal(spaceId, Number(row.sourceId), token)
    else if (row.source === 'obligation') {
      const detail = await financeApi('librefinance_obligations', spaceId, '/obligations/' + Number(row.obligationId))
      if (token === generation) obligation.value = detail.obligation
    }
  } catch (cause) {
    if (token === generation) error.value = financeError(cause)
  } finally {
    if (token === generation) loading.value = false
  }
}
watch(() => props.row, load, { immediate: true })
watch(() => w.activeId.value, () => emit('close'))
</script>

<template>
  <NcDialog :open="Boolean(row)" size="normal" content-classes="lf-finance-dialog-content"
    :name="t('librefinance', 'Movement details')" data-testid="movement-details"
    @update:open="!$event && emit('close')">
    <div v-if="row" class="lf-dialog-form">
      <div class="lf-dialog-summary">
        <strong>{{ row.description || '—' }}</strong>
        <div class="lf-reconciliation-details">
          <span>{{ t('librefinance', 'Date') }}</span>
          <strong><time :datetime="row.date">{{ formatLedgerDate(row.date) }}</time></strong>
          <span>{{ t('librefinance', 'Type') }}</span>
          <strong>{{ typeLabel }}</strong>
          <span>{{ t('librefinance', 'Status') }}</span>
          <strong>{{ stateLabel }}</strong>
          <span>{{ t('librefinance', 'Account') }}</span>
          <strong><LfAccountName v-if="row.accountId" :id="row.accountId" /><template v-else>—</template></strong>
          <span>{{ row.state === 'planned' ? t('librefinance', 'Remaining amount') : t('librefinance', 'Amount') }}</span>
          <strong data-testid="movement-details-amount">{{ money(row.amountMinor) }}</strong>
          <template v-if="row.reference">
            <span>{{ t('librefinance', 'Reference') }}</span>
            <strong>{{ row.reference }}</strong>
          </template>
        </div>
      </div>

      <NcNoteCard v-if="row.source === 'statement'" type="info">
        {{ t('librefinance', 'Statement not yet reviewed; does not change the balance.') }}
      </NcNoteCard>
      <NcNoteCard v-if="row.kind === 'transfer'" type="info">
        {{ t('librefinance', 'Between own accounts · neither income nor expense') }}
      </NcNoteCard>
      <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
      <div v-if="loading" role="status" class="lf-loading">
        <NcLoadingIcon :size="24" /> {{ t('librefinance', 'Loading details…') }}
      </div>

      <template v-if="journal">
        <div class="lf-reconciliation-details" data-testid="movement-details-journal">
          <span>{{ t('librefinance', 'Category') }}</span>
          <strong><LfCategory :category-id="journal.category_id" :empty="t('librefinance', 'No category')" /></strong>
          <template v-if="journal.payment_method_id">
            <span>{{ t('librefinance', 'Payment method') }}</span>
            <strong>{{ methodName || '…' }}</strong>
          </template>
          <template v-if="journal.reversed_journal_id">
            <span>{{ t('librefinance', 'Reversal') }}</span>
            <strong>{{ t('librefinance', 'Reversal of #{id}', { id: journal.reversed_journal_id }) }}</strong>
          </template>
          <span>{{ t('librefinance', 'Recorded by') }}</span>
          <strong>{{ journal.created_by || '—' }}<template v-if="createdAt(journal.created_at)"> · {{ createdAt(journal.created_at) }}</template></strong>
          <span>{{ t('librefinance', 'Journal') }}</span>
          <strong>#{{ journal.id }}</strong>
        </div>
        <section v-if="journal.notes_md" data-testid="movement-details-notes">
          <h4>{{ t('librefinance', 'Notes') }}</h4>
          <p style="white-space:pre-wrap">{{ journal.notes_md }}</p>
        </section>
        <section v-if="customValues.length">
          <h4>{{ t('librefinance', 'Additional information') }}</h4>
          <div class="lf-reconciliation-details">
            <template v-for="field in customValues" :key="field.id">
              <span>{{ field.label }}</span>
              <strong>{{ field.value }}</strong>
            </template>
          </div>
        </section>
        <section v-if="postings.length">
          <h4>{{ t('librefinance', 'Ledger entries') }}</h4>
          <div class="lf-table-scroll">
            <table class="lf-data-table" data-testid="movement-details-postings">
              <thead><tr>
                <th>{{ t('librefinance', 'Account') }}</th>
                <th class="lf-numeric">{{ t('librefinance', 'Debit') }}</th>
                <th class="lf-numeric">{{ t('librefinance', 'Credit') }}</th>
              </tr></thead>
              <tbody><tr v-for="posting in postings" :key="posting.key">
                <td>{{ posting.account }}</td>
                <td class="lf-numeric">{{ posting.debit }}</td>
                <td class="lf-numeric">{{ posting.credit }}</td>
              </tr></tbody>
            </table>
          </div>
        </section>
      </template>

      <div v-if="obligation" class="lf-reconciliation-details" data-testid="movement-details-obligation">
        <span>{{ t('librefinance', 'Contact') }}</span>
        <strong><LfContactName v-if="obligation.contact_id" :id="obligation.contact_id" :name="contactName(obligation.contact_id)" /><template v-else>—</template></strong>
        <span>{{ t('librefinance', 'Issue date') }}</span>
        <strong>{{ formatLedgerDate(obligation.issued_on) }}</strong>
        <span>{{ t('librefinance', 'Due date') }}</span>
        <strong>{{ formatLedgerDate(obligation.due_on) }}</strong>
        <span>{{ t('librefinance', 'Total amount') }}</span>
        <strong>{{ money(obligation.amount_minor) }}</strong>
        <span>{{ t('librefinance', 'Already paid') }}</span>
        <strong>{{ money(obligation.paid_minor) }}</strong>
        <span>{{ t('librefinance', 'Obligation status') }}</span>
        <strong>{{ obligationStatus(obligation.status) }}</strong>
        <template v-if="obligation.linkedInvoiceId">
          <span>{{ t('librefinance', 'Document') }}</span>
          <strong>#{{ obligation.linkedInvoiceId }}</strong>
        </template>
      </div>
    </div>
  </NcDialog>
</template>
