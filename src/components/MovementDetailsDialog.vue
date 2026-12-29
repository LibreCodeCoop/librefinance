<!-- SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
// Read-only details of one row of the activity feed. The row itself already
// carries what the list shows; the source record (journal or obligation) is read
// again through its own role-scoped endpoint, so the server decides what is visible.
import { computed, inject, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import LfAccountName from './LfAccountName.vue'
import LfContactName from './LfContactName.vue'
import LfContactSelect from './LfContactSelect.vue'
import LfSelect from './LfSelect.vue'
import { financeApi, financeError, movementCategoryError } from '../services/api.js'
import { movementCategoryOptions } from '../categories.js'
import LfCategory from './LfCategory.vue'
import { formatInstant, formatLedgerDate } from '../date.js'
import LfCustomFieldValues from './LfCustomFieldValues.vue'

const props = defineProps({
  row: { type: Object, default: null },
  typeLabel: { type: String, default: '' },
  stateLabel: { type: String, default: '' },
  stateClass: { type: String, default: '' },
  linkable: { type: Boolean, default: false },
  canOpenInvoice: { type: Boolean, default: false },
})
const emit = defineEmits(['close', 'changed', 'link', 'open-invoice'])
const w = inject('lfWorkspace')

const journal = ref(null)
const obligation = ref(null)
const methodName = ref('')
const loading = ref(false)
const error = ref('')
// The customer whose cost or revenue the movement is; beside the posting, which never changes.
const attributedId = ref(0)
const attributionSaving = ref(false)
const attributionProblem = ref('')
// The category is shown once: as the editable field when the user may change it. A reversal
// follows the movement it reverses, and a transfer between own accounts has no category.
const categoryId = ref(0)
const categorySaving = ref(false)
const categoryProblem = ref('')
const categoryEditable = computed(() => Boolean(w.writable.value && journal.value
  && journal.value.reversed_journal_id === null && ['in', 'out'].includes(props.row?.kind)))
const categoryChoices = computed(() => {
  const stored = journal.value?.category_id ?? null
  const options = movementCategoryOptions(w.categoryRecords.value, props.row?.kind, stored)
  return [{ value: 0, label: t('librefinance', 'No category') }, ...options,
    ...(stored !== null && !options.some(option => option.value === stored) ? [{ value: stored, label: '#' + stored }] : [])]
})
let generation = 0

const money = minor => w.money(Number(minor), props.row)
// Same colour as the amount in the list: inflow green, outflow red.
const amountClass = computed(() => ({ in: 'lf-amount-in', out: 'lf-amount-out' })[props.row?.kind] || '')
const obligationStatus = status => ({
  open: t('librefinance', 'Open'),
  partial: t('librefinance', 'Partially paid'),
  paid: t('librefinance', 'Paid'),
  cancelled: t('librefinance', 'Cancelled'),
})[status] || status
// Instants follow the user's language and time zone, as everywhere else in Nextcloud.
const createdAt = value => formatInstant(value)
const createdIso = value => {
  const seconds = Number(value)
  return Number.isFinite(seconds) && seconds > 0 ? new Date(seconds * 1000).toISOString() : ''
}

// A posting is a debit when positive and a credit when negative (double entry).
const postings = computed(() => (journal.value?.postings || []).map((posting, index) => ({
  key: index,
  account: w.accountNameById(posting.accountId),
  debit: posting.amountMinor > 0 ? money(posting.amountMinor) : '',
  credit: posting.amountMinor < 0 ? money(-posting.amountMinor) : '',
})))
async function loadJournal(spaceId, id, token) {
  const detail = await financeApi('librefinance', spaceId, '/journals/' + id)
  if (token !== generation) return
  journal.value = detail
  attributedId.value = Number(detail.attributed_contact_id) || 0
  categoryId.value = Number(detail.category_id) || 0
  // The method name is optional context: a failure never hides the movement.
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
  methodName.value = ''
  attributionProblem.value = ''
  categoryProblem.value = ''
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
async function saveAttribution() {
  if (!journal.value || attributionSaving.value) return
  const token = generation
  const spaceId = Number(w.activeId.value)
  const id = Number(journal.value.id)
  attributionSaving.value = true
  attributionProblem.value = ''
  try {
    const saved = await financeApi('librefinance', spaceId, '/journals/' + id + '/attributed-contact', 'PUT',
      { attributedContactId: Number(attributedId.value) || null })
    if (token === generation && journal.value?.id === id) {
      journal.value = { ...journal.value, attributed_contact_id: saved.attributed_contact_id }
    }
  } catch (cause) {
    if (token === generation) attributionProblem.value = financeError(cause)
  } finally {
    attributionSaving.value = false
  }
}
async function saveCategory() {
  if (!journal.value || categorySaving.value) return
  const token = generation
  const spaceId = Number(w.activeId.value)
  const id = Number(journal.value.id)
  categorySaving.value = true
  categoryProblem.value = ''
  try {
    const saved = await financeApi('librefinance', spaceId, '/journals/' + id + '/category', 'PUT',
      { categoryId: Number(categoryId.value) || null })
    if (token === generation && journal.value?.id === id) {
      journal.value = { ...journal.value, category_id: saved.category_id }
    }
    // The list shows and filters by category.
    if (spaceId === Number(w.activeId.value)) emit('changed')
  } catch (cause) {
    if (token === generation) categoryProblem.value = movementCategoryError(cause)
  } finally {
    categorySaving.value = false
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
      <div class="lf-invoice-detail-title">
        <h3>{{ row.description || '—' }}</h3>
        <strong v-if="row.counterparty">{{ row.counterparty }}</strong>
        <span :class="['lf-state', stateClass]">{{ stateLabel }}</span>
        <span class="lf-muted">{{ typeLabel }}</span>
      </div>

      <NcNoteCard v-if="row.source === 'statement'" type="info">
        {{ t('librefinance', 'Statement not yet reviewed; does not change the balance.') }}
      </NcNoteCard>
      <NcNoteCard v-if="row.kind === 'transfer'" type="info">
        {{ t('librefinance', 'Between own accounts · neither income nor expense') }}
      </NcNoteCard>
      <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>

      <dl class="lf-invoice-view-grid" data-testid="movement-details-summary">
        <div><dt>{{ t('librefinance', 'Date') }}</dt>
          <dd><time :datetime="row.date">{{ formatLedgerDate(row.date) }}</time></dd></div>
        <div><dt>{{ t('librefinance', 'Account') }}</dt>
          <dd><LfAccountName v-if="row.accountId" :id="row.accountId" /><template v-else>—</template></dd></div>
        <div><dt>{{ row.state === 'planned' ? t('librefinance', 'Remaining amount') : t('librefinance', 'Amount') }}</dt>
          <dd :class="['lf-detail-amount', amountClass]" data-testid="movement-details-amount">{{ money(row.amountMinor) }}</dd></div>
        <div v-if="row.reference"><dt>{{ t('librefinance', 'Reference') }}</dt><dd>{{ row.reference }}</dd></div>
        <template v-if="journal">
          <div v-if="!categoryEditable"><dt>{{ t('librefinance', 'Category') }}</dt>
            <dd data-testid="movement-details-category"><LfCategory :category-id="journal.category_id" :empty="t('librefinance', 'No category')" /></dd></div>
          <div v-if="journal.payment_method_id"><dt>{{ t('librefinance', 'Payment method') }}</dt>
            <dd>{{ methodName || '…' }}</dd></div>
          <div v-if="journal.reversed_journal_id"><dt>{{ t('librefinance', 'Reversal') }}</dt>
            <dd>{{ t('librefinance', 'Reversal of #{id}', { id: journal.reversed_journal_id }) }}</dd></div>
          <div><dt>{{ t('librefinance', 'Recorded by') }}</dt>
            <dd data-testid="movement-details-recorded">{{ journal.created_by || '—' }}<template v-if="createdAt(journal.created_at)">
              <br><small class="lf-muted"><time :datetime="createdIso(journal.created_at)">{{ createdAt(journal.created_at) }}</time></small></template></dd></div>
          <div><dt>{{ t('librefinance', 'Journal') }}</dt><dd>#{{ journal.id }}</dd></div>
          <div v-if="!w.writable.value"><dt>{{ t('librefinance', 'Attributed customer') }}</dt>
            <dd data-testid="movement-details-attributed"><LfContactName v-if="journal.attributed_contact_id"
              :id="journal.attributed_contact_id" /><template v-else>—</template></dd></div>
        </template>
        <template v-if="obligation">
          <div><dt>{{ t('librefinance', 'Contact') }}</dt>
            <dd><LfContactName v-if="obligation.contact_id" :id="obligation.contact_id" /><template v-else>—</template></dd></div>
          <div><dt>{{ t('librefinance', 'Issue date') }}</dt><dd>{{ formatLedgerDate(obligation.issued_on) }}</dd></div>
          <div><dt>{{ t('librefinance', 'Due date') }}</dt><dd>{{ formatLedgerDate(obligation.due_on) }}</dd></div>
          <div><dt>{{ t('librefinance', 'Obligation status') }}</dt><dd>{{ obligationStatus(obligation.status) }}</dd></div>
          <div v-if="obligation.linkedInvoiceId"><dt>{{ t('librefinance', 'Document') }}</dt>
            <dd>#{{ obligation.linkedInvoiceId }}</dd></div>
        </template>
      </dl>

      <div v-if="linkable || (row.source === 'journal' && row.invoiceId && canOpenInvoice)" class="lf-invoice-detail-actions" data-testid="movement-details-document">
        <NcButton v-if="row.invoiceId" variant="secondary" @click="emit('open-invoice', row)">
          {{ t('librefinance', 'Open invoice') }}
        </NcButton>
        <NcButton v-else variant="secondary" data-testid="movement-details-link" @click="emit('link', row)">
          {{ t('librefinance', 'Link to an invoice') }}
        </NcButton>
      </div>

      <form v-if="categoryEditable" class="lf-category-form lf-invoice-category-form"
        data-testid="movement-category-form" @submit.prevent="saveCategory">
        <NcNoteCard v-if="categoryProblem" type="error" role="alert">{{ categoryProblem }}</NcNoteCard>
        <LfSelect id="lf-movement-category" v-model="categoryId" :label="t('librefinance', 'Category')"
          :options="categoryChoices" />
        <NcButton type="submit" variant="secondary"
          :disabled="categorySaving || Number(categoryId) === (Number(journal.category_id) || 0)">
          {{ t('librefinance', 'Save category') }}
        </NcButton>
      </form>
      <form v-if="journal && w.writable.value" class="lf-category-form lf-invoice-category-form"
        data-testid="movement-attributed-form" @submit.prevent="saveAttribution">
        <NcNoteCard v-if="attributionProblem" type="error" role="alert">{{ attributionProblem }}</NcNoteCard>
        <LfContactSelect id="lf-movement-attributed" v-model="attributedId"
          :label="t('librefinance', 'Attributed customer')" :none="t('librefinance', 'No attributed customer')" />
        <NcButton type="submit" variant="secondary"
          :disabled="attributionSaving || Number(attributedId) === (Number(journal.attributed_contact_id) || 0)">
          {{ t('librefinance', 'Save attributed customer') }}
        </NcButton>
      </form>

      <div v-if="loading" role="status" class="lf-loading">
        <NcLoadingIcon :size="24" /> {{ t('librefinance', 'Loading details…') }}
      </div>

      <dl v-if="obligation" class="lf-invoice-totals lf-detail-totals" data-testid="movement-details-obligation">
        <div><dt>{{ t('librefinance', 'Total amount') }}</dt><dd>{{ money(obligation.amount_minor) }}</dd></div>
        <div><dt>{{ t('librefinance', 'Already paid') }}</dt><dd>{{ money(obligation.paid_minor) }}</dd></div>
      </dl>

      <template v-if="journal">
        <section v-if="postings.length" class="lf-detail-section">
          <h4>{{ t('librefinance', 'Ledger entries') }}</h4>
          <div class="lf-detail-table-scroll">
            <table class="lf-detail-table" data-testid="movement-details-postings">
              <thead><tr>
                <th scope="col">{{ t('librefinance', 'Account') }}</th>
                <th scope="col" class="lf-detail-number">{{ t('librefinance', 'Debit') }}</th>
                <th scope="col" class="lf-detail-number">{{ t('librefinance', 'Credit') }}</th>
              </tr></thead>
              <tbody><tr v-for="posting in postings" :key="posting.key">
                <td>{{ posting.account }}</td>
                <td class="lf-detail-number">{{ posting.debit }}</td>
                <td class="lf-detail-number">{{ posting.credit }}</td>
              </tr></tbody>
            </table>
          </div>
        </section>
        <section v-if="journal.notes_md" class="lf-detail-section" data-testid="movement-details-notes">
          <h4>{{ t('librefinance', 'Notes') }}</h4>
          <p class="lf-detail-notes">{{ journal.notes_md }}</p>
        </section>
        <LfCustomFieldValues class="lf-detail-section" entity-kind="journal" :values="journal.custom_fields" />
      </template>
    </div>
  </NcDialog>
</template>
