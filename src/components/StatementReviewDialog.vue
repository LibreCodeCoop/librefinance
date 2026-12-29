<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import LfAccountName from './LfAccountName.vue'
import StatementRecordPanel from './StatementRecordPanel.vue'
import { formatLedgerDate } from '../date.js'
import { financeApi, statementRecordError } from '../services/api.js'
import { loadedEntries } from '../statementRecord.js'

// Review of one bank statement line: match it with an entry that exists, or record it here.
const props = defineProps({
  // A pending statement row of the movements list; null keeps the dialog closed.
  row: { type: Object, default: null },
})
const emit = defineEmits(['close', 'reviewed'])
const w = inject('lfWorkspace')
const FIRST_WINDOW = 7
const LAST_WINDOW = 30
const line = computed(() => props.row && {
  id: Number(props.row.sourceId), accountId: Number(props.row.accountId),
  amountMinor: Number(props.row.amountMinor), date: props.row.date, description: props.row.description,
  counterparty: props.row.counterparty || '',
})
const found = ref([])
const selected = ref(0)
const windowDays = ref(FIRST_WINDOW)
const loading = ref(false)
// Recording is offered only after a complete search, so an unseen entry is never duplicated.
const looked = ref(false)
const loadingMore = ref(false)
const matching = ref(false)
const recordBusy = ref(false)
const recordStep = ref('')
const recordOpen = ref(false)
const error = ref('')
const busy = computed(() => matching.value || recordBusy.value)
let generation = 0

// Entries near the date come from the server; a wider search adds the ones already loaded.
const entries = computed(() => {
  if (!line.value) return []
  const known = new Set(found.value.map(entry => entry.journalId))
  const older = windowDays.value === LAST_WINDOW
    ? loadedEntries(w.journals.value, line.value.accountId, line.value.amountMinor).filter(entry => !known.has(entry.journalId))
    : []
  return [...found.value, ...older]
})
const canLookFurther = computed(() => windowDays.value < LAST_WINDOW || Boolean(w.nextBeforeId.value))

async function look() {
  const token = ++generation
  const target = line.value
  const spaceId = Number(w.activeId.value)
  loading.value = true
  looked.value = false
  error.value = ''
  try {
    const list = []
    let afterId = 0
    // Fifty per page: more than a few pages of the same amount cannot be told apart anyway.
    for (let page = 0; page < 3; page++) {
      const result = await financeApi('librefinance_banking', spaceId, '/transactions/' + target.id
        + '/reconciliation-candidates?windowDays=' + windowDays.value + '&afterId=' + afterId)
      if (token !== generation) return
      list.push(...result.candidates)
      afterId = result.nextAfterId
      if (!afterId) break
    }
    found.value = list
    looked.value = true
    // The only possibility comes selected; confirming it is still the user's action.
    if (!selected.value && list.length === 1) selected.value = list[0].journalId
  } catch (cause) {
    if (token === generation) error.value = statementRecordError(cause)
  } finally {
    if (token === generation) loading.value = false
  }
}
// The search unmounts the recording panel, so its step is reset here.
function lookAgain() {
  recordStep.value = ''
  look()
}
async function lookFurther() {
  if (windowDays.value < LAST_WINDOW) {
    windowDays.value = LAST_WINDOW
    await look()
  } else {
    loadingMore.value = true
    try { await w.loadMore() } finally { loadingMore.value = false }
  }
}
watch(() => [Number(w.activeId.value), line.value?.id], () => {
  generation++
  found.value = []
  selected.value = 0
  windowDays.value = FIRST_WINDOW
  loading.value = false
  matching.value = false
  recordBusy.value = false
  recordStep.value = ''
  recordOpen.value = false
  error.value = ''
  if (line.value) look()
}, { immediate: true })
onBeforeUnmount(() => { generation++ })

function close() {
  if (!busy.value) emit('close')
}
async function confirm() {
  if (busy.value || !w.writable.value || !entries.value.some(entry => entry.journalId === selected.value)) return
  const token = ++generation
  matching.value = true
  loading.value = false
  error.value = ''
  try {
    const result = await financeApi('librefinance_banking', Number(w.activeId.value),
      '/transactions/' + line.value.id + '/match', 'POST', { journalId: selected.value })
    if (token === generation) emit('reviewed', { recorded: false, bothSides: Boolean(result.otherSideId) })
  } catch (cause) {
    if (token === generation) error.value = statementRecordError(cause)
  } finally {
    if (token === generation) matching.value = false
  }
}
</script>

<template>
  <NcDialog :open="Boolean(row)" size="normal" content-classes="lf-finance-dialog-content"
    :name="t('librefinance', 'Review movement')" :no-close="busy" @update:open="!$event && close()">
    <div v-if="line" class="lf-dialog-form lf-statement-review">
      <p>{{ t('librefinance', 'This line came from the bank. To review it, tell which LibreFinance entry it is, so the balance here stays equal to the bank balance.') }}</p>
      <div class="lf-dialog-summary">
        <strong>{{ line.description }}</strong>
        <span v-if="line.counterparty">{{ line.counterparty }}</span>
        <div class="lf-reconciliation-details">
          <span>{{ t('librefinance', 'Date') }}</span>
          <strong>{{ formatLedgerDate(line.date) }}</strong>
          <span>{{ t('librefinance', 'Account') }}</span>
          <strong><LfAccountName :id="line.accountId" /></strong>
          <span>{{ t('librefinance', 'Amount') }}</span>
          <strong :class="line.amountMinor >= 0 ? 'lf-amount-in' : 'lf-amount-out'">{{ w.money(line.amountMinor, row) }}</strong>
        </div>
      </div>
      <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>

      <template v-if="!recordStep">
        <h3 class="lf-dialog-section-heading">{{ t('librefinance', 'Is it already recorded?') }}</h3>
        <NcLoadingIcon v-if="loading" :size="24" />
        <template v-else>
          <p v-if="entries.length" class="lf-dialog-help">
            {{ t('librefinance', 'These entries have the same account and amount. Select the right one and confirm.') }}
          </p>
          <p v-else-if="looked" class="lf-dialog-help" role="status">
            {{ t('librefinance', 'No, nothing with this amount is recorded near this date. Record it below.') }}
          </p>
          <div v-if="entries.length" class="lf-statement-entries" role="radiogroup"
            :aria-label="t('librefinance', 'Entries with the same amount')">
            <NcCheckboxRadioSwitch v-for="entry in entries" :key="entry.journalId" v-model="selected" type="radio"
              name="lf-statement-entry" :value="entry.journalId" :data-journal-id="entry.journalId" :disabled="busy">
              {{ formatLedgerDate(entry.effectiveOn) }} · {{ entry.description || t('librefinance', 'Movement') }}
            </NcCheckboxRadioSwitch>
          </div>
          <NcButton v-if="!looked" variant="secondary" :disabled="busy" @click="look">{{ t('librefinance', 'Try again') }}</NcButton>
          <NcButton v-else-if="canLookFurther" variant="tertiary" size="small" :disabled="busy || loadingMore" @click="lookFurther">
            {{ t('librefinance', 'Search further back and ahead') }}
          </NcButton>
        </template>
      </template>

      <template v-if="looked && w.writable.value">
        <NcButton v-if="entries.length && !recordOpen && !recordStep" variant="tertiary" :disabled="busy"
          data-testid="statement-record-open" @click="recordOpen = true">
          {{ t('librefinance', 'It is none of these: record now') }}
        </NcButton>
        <template v-else>
          <h3 v-if="!recordStep" class="lf-dialog-section-heading">{{ t('librefinance', 'Not recorded yet? Record it now') }}</h3>
          <StatementRecordPanel :key="w.activeId.value + ':' + line.id" :line="line" :disabled="matching"
            @step="value => { recordStep = value }" @busy="value => { recordBusy = value }" @outdated="lookAgain"
            @recorded="result => emit('reviewed', { recorded: true, bothSides: Boolean(result.otherSideId) })" />
        </template>
      </template>

      <div v-if="!recordStep" class="lf-form-actions">
        <NcButton variant="tertiary" :disabled="busy" @click="close">{{ t('librefinance', 'Cancel') }}</NcButton>
        <NcButton v-if="entries.length" variant="primary"
          :disabled="busy || !entries.some(entry => entry.journalId === selected)" @click="confirm">
          {{ matching ? t('librefinance', 'Reviewing…') : t('librefinance', 'Confirm review') }}
        </NcButton>
      </div>
    </div>
  </NcDialog>
</template>

<style scoped>
.lf-statement-review h3 { font-size: 1.05rem; }
.lf-statement-entries { display: grid; max-height: 240px; overflow: auto; }
.lf-statement-review > :deep(.button-vue) { justify-self: start; align-self: flex-start; }
</style>
