<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Year-end closing: where the result goes, the review of the entry, and its confirmation.
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue'
import { t, n } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import LfSelect from './LfSelect.vue'
import { accrualAccountOptions } from '../accruals.js'
import { formatLedgerDate } from '../date.js'
import { financeApi, financeError } from '../services/api.js'
import { closingBlockerReason, closingError, closingRules } from '../yearEndClosing.js'

const props = defineProps({ year: { type: Object, default: null } })
const emit = defineEmits(['close'])
const w = inject('lfWorkspace')
const MAX_RULES = 10
const remainderAccountId = ref(0)
const rows = ref([])
const preview = ref(null)
const busy = ref(false)
const error = ref('')
const notice = ref('')
let nextRow = 0
let request = 0

const options = computed(() => accrualAccountOptions(w.accounts.value, 'equity'))
const rules = computed(() => closingRules(rows.value, remainderAccountId.value))
const ready = computed(() => Number(remainderAccountId.value) > 0 && rules.value !== null)
// Equity grows with a credit, stored as a negative amount: shown as what the account receives.
const destinations = computed(() => preview.value
  ? [...preview.value.shares, preview.value.remainder].filter(line => line.amountMinor !== 0) : [])

function reset() {
  request++
  remainderAccountId.value = 0
  rows.value = []
  preview.value = null
  busy.value = false
  error.value = ''
  notice.value = ''
}
watch([() => props.year?.id, w.activeId], reset)
onBeforeUnmount(() => { request++ })
// Another destination needs another review.
watch([remainderAccountId, rows], () => { preview.value = null }, { deep: true })

function close() {
  reset()
  emit('close')
}
async function run(work) {
  if (busy.value) return
  const token = ++request
  const current = () => token === request
  busy.value = true
  error.value = ''
  try {
    await work(Number(w.activeId.value), '/fiscal-years/' + props.year.id + '/closing/', current)
  } catch (cause) {
    if (!current()) return
    preview.value = null
    error.value = closingError(cause?.response?.data?.error) || financeError(cause)
  } finally {
    if (current()) busy.value = false
  }
}
const body = () => ({ remainderAccountId: Number(remainderAccountId.value), rules: rules.value })
const review = () => run(async (space, path, current) => {
  notice.value = ''
  const result = await financeApi('librefinance', space, path + 'preview', 'POST', body())
  if (current()) preview.value = result
})
const confirm = () => run(async (space, path, current) => {
  const sent = preview.value
  await financeApi('librefinance', space, path + 'confirm', 'POST',
    { ...body(), previewHash: sent.previewHash, confirmed: true })
  if (!current()) return
  preview.value = null
  notice.value = sent.finalStep
    ? t('librefinance', 'The result was closed. To undo it, return the year to draft.')
    : t('librefinance', 'This part was posted. Review again to close the remaining accounts.')
})
</script>
<template>
  <NcDialog size="normal" content-classes="lf-finance-dialog-content" :open="Boolean(year)" :no-close="busy"
    :name="t('librefinance', 'Close the result of the year')" @update:open="!$event && close()">
    <form v-if="year" class="lf-dialog-form" data-testid="year-end-closing" @submit.prevent="review">
      <p>{{ t('librefinance', 'The balances of the revenue and expense accounts go to equity in one entry dated {date}. You review it before it is posted.', { date: formatLedgerDate(year.endsOn) }, { escape: false, sanitize: false }) }}</p>
      <NcNoteCard v-if="!options.length" type="warning">{{ t('librefinance', 'Create an equity account in the chart of accounts first.') }}</NcNoteCard>
      <LfSelect id="lf-closing-remainder" v-model="remainderAccountId" :options="options" :disabled="busy"
        :label="t('librefinance', 'Account that receives the result')" />
      <h4>{{ t('librefinance', 'Reserves') }}</h4>
      <p>{{ t('librefinance', 'Optional. A percentage of a positive result goes to each reserve, and the rest to the account above.') }}</p>
      <div v-for="(row, index) in rows" :key="row.key" class="lf-form-grid" data-testid="closing-rule">
        <LfSelect :id="'lf-closing-rule-' + row.key" v-model="row.accountId" :options="options" :disabled="busy"
          :label="t('librefinance', 'Reserve account')" />
        <NcTextField v-model="row.percent" inputmode="decimal" :disabled="busy" :label="t('librefinance', 'Percentage')" />
        <NcButton variant="tertiary" :disabled="busy" @click="rows.splice(index, 1)">{{ t('librefinance', 'Remove') }}</NcButton>
      </div>
      <div><NcButton v-if="rows.length < MAX_RULES" variant="secondary" :disabled="busy" data-testid="closing-add-rule"
        @click="rows.push({ key: ++nextRow, accountId: 0, percent: '' })">{{ t('librefinance', 'Add reserve') }}</NcButton></div>
      <p v-if="rows.length && Number(remainderAccountId) > 0 && !ready">{{ t('librefinance', 'Use each account once, with percentages that add up to at most 100%.') }}</p>

      <section v-if="preview" class="lf-detail-section" data-testid="closing-preview">
        <NcNoteCard v-if="preview.blockerCount" type="error" data-testid="closing-blockers">
          <strong>{{ n('librefinance', '%n item must be solved before closing', '%n items must be solved before closing', preview.blockerCount) }}</strong>
          <ul>
            <li v-for="item in preview.blockers" :key="item.kind + item.id">
              {{ [item.reference, formatLedgerDate(item.date)].filter(Boolean).join(' · ') }} — {{ closingBlockerReason(item) }}
            </li>
          </ul>
          <p v-if="preview.blockerCount > preview.blockers.length">{{ t('librefinance', 'Only the first items are listed.') }}</p>
        </NcNoteCard>
        <NcNoteCard v-if="preview.unresolved.length" type="error">
          {{ t('librefinance', 'Some result accounts are in another currency and cannot be closed.') }}
          {{ preview.unresolved.map(item => item.code).join(', ') }}
        </NcNoteCard>
        <NcNoteCard v-if="!preview.lines.length" type="info">{{ t('librefinance', 'There is no result left to close in this year.') }}</NcNoteCard>
        <template v-else>
          <h4>{{ t('librefinance', 'Result of the year: {amount}', { amount: w.money(preview.netResultMinor) }, { escape: false, sanitize: false }) }}</h4>
          <div class="lf-detail-table-scroll"><table class="lf-detail-table">
            <thead><tr><th>{{ t('librefinance', 'Account') }}</th>
              <th class="lf-detail-number">{{ t('librefinance', 'Amount') }}</th></tr></thead>
            <tbody>
              <tr v-for="line in preview.lines" :key="'line-' + line.accountId">
                <td>{{ line.code }} · {{ line.name }}</td><td class="lf-detail-number">{{ w.money(line.amountMinor) }}</td>
              </tr>
            </tbody>
          </table></div>
          <h4>{{ t('librefinance', 'Where it goes') }}</h4>
          <div class="lf-detail-table-scroll"><table class="lf-detail-table" data-testid="closing-destinations">
            <thead><tr><th>{{ t('librefinance', 'Account') }}</th>
              <th class="lf-detail-number">{{ t('librefinance', 'Amount') }}</th></tr></thead>
            <tbody>
              <tr v-for="line in destinations" :key="'to-' + line.accountId">
                <td>{{ line.code }} · {{ line.name }}</td><td class="lf-detail-number">{{ w.money(-line.amountMinor) }}</td>
              </tr>
            </tbody>
          </table></div>
          <p v-if="!preview.finalStep">{{ t('librefinance', 'There are too many accounts for one entry. This one closes part of them; review again after posting.') }}</p>
        </template>
      </section>
      <NcNoteCard v-if="notice" type="success" role="status">{{ notice }}</NcNoteCard>
      <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
      <div class="lf-form-actions">
        <NcButton variant="tertiary" :disabled="busy" @click="close">{{ t('librefinance', 'Close') }}</NcButton>
        <NcButton :variant="preview?.canConfirm ? 'secondary' : 'primary'" type="submit" :disabled="busy || !ready"
          data-testid="closing-review">{{ t('librefinance', 'Review') }}</NcButton>
        <NcButton v-if="preview?.canConfirm" variant="primary" :disabled="busy" data-testid="closing-confirm"
          @click="confirm">{{ t('librefinance', 'Post the closing') }}</NcButton>
      </div>
    </form>
  </NcDialog>
</template>
