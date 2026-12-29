<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Journal book: every entry of a period in date order, with its debits and credits.
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import LfDateField from './LfDateField.vue'
import { businessToday, formatLedgerDate } from '../date.js'
import { formatGeneralLedgerAmount, retryLedgerExportPage } from '../generalLedger.js'
import { createJournalBookExport } from '../journalBook.js'
import { saveCsv, saveXlsx } from '../saveFile.js'
import { financeApi, financeError } from '../services/api.js'

const w = inject('lfWorkspace')
const today = businessToday()
const from = ref(today.slice(0, 4) + '-01-01')
const through = ref(today)
const book = ref(null)
const journals = ref([])
const cursor = ref(null)
const busy = ref(false)
const exporting = ref(false)
const error = ref('')
let generation = 0
const valid = computed(() => Boolean(from.value) && Boolean(through.value) && from.value <= through.value)
const exportAllowed = computed(() => ['auditor', 'operator', 'manager', 'owner'].includes(w.space.value?.role))
// A side without a value stays empty, as in a printed book.
const amount = value => value === '0' ? '' : formatGeneralLedgerAmount(value, book.value.currency, book.value.currencyPrecision)

function path(route, period, next) {
  const query = new URLSearchParams({ from: period.from, through: period.through })
  if (period.snapshot) query.set('snapshot', period.snapshot)
  if (next) {
    query.set('afterDate', next.afterDate)
    query.set('afterId', String(next.afterId))
  }
  return route + '?' + query
}
function fail(cause) {
  const code = cause?.response?.data?.error
  if (code === 'ledger_report_changed') error.value = t('librefinance', 'The ledger changed. Apply the report again before continuing.')
  else if (code === 'ledger_report_busy') error.value = t('librefinance', 'The ledger is busy. Try again in a moment.')
  else error.value = financeError(cause)
}
async function load(next = null) {
  if (!valid.value && !next) return
  const token = ++generation
  const space = Number(w.activeId.value)
  const period = next ? book.value : { from: from.value, through: through.value }
  busy.value = true
  exporting.value = false
  error.value = ''
  try {
    const page = await financeApi('librefinance_reports', space, path('/journal-book', period, next))
    if (token !== generation) return
    journals.value = next ? [...journals.value, ...page.journals] : page.journals
    book.value = page
    cursor.value = page.nextCursor
  } catch (cause) {
    if (token === generation) fail(cause)
  } finally {
    if (token === generation) busy.value = false
  }
}
async function download(spreadsheet) {
  const token = generation
  const space = Number(w.activeId.value)
  const applied = book.value
  exporting.value = true
  error.value = ''
  try {
    const file = createJournalBookExport(applied)
    let next = null
    do {
      const page = await retryLedgerExportPage(
        () => financeApi('librefinance_reports', space, path('/journal-book/export', applied, next)),
        () => token === generation && exportAllowed.value)
      if (!page || token !== generation) return
      file.append(page)
      next = page.nextCursor
    } while (next !== null)
    const name = 'librefinance-journal-book-' + applied.from + '-' + applied.through
    if (spreadsheet) {
      saveXlsx(name, file.sheet({
        title: t('librefinance', 'Journal book'),
        period: t('librefinance', '{start} to {end}', { start: formatLedgerDate(applied.from), end: formatLedgerDate(applied.through) }, { escape: false, sanitize: false }),
        currency: t('librefinance', 'Amounts in {currency}', { currency: applied.currency }),
        columns: [t('librefinance', 'Number'), t('librefinance', 'Date'), t('librefinance', 'Description'), t('librefinance', 'Code'),
          t('librefinance', 'Account'), t('librefinance', 'Debit'), t('librefinance', 'Credit')],
        total: t('librefinance', 'Total of the period'),
      }))
    } else saveCsv(name, file.finish())
  } catch (cause) {
    if (token === generation) fail(cause)
  } finally {
    if (token === generation) exporting.value = false
  }
}
watch(w.activeId, () => {
  book.value = null
  journals.value = []
  cursor.value = null
  load()
}, { immediate: true })
onBeforeUnmount(() => { generation++ })
</script>
<template>
  <section :aria-label="t('librefinance', 'Journal book')">
    <form class="lf-filter-row lf-report-period" @submit.prevent="load()">
      <LfDateField id="lf-journal-book-from" v-model="from" :label="t('librefinance', 'Starts on')" />
      <LfDateField id="lf-journal-book-through" v-model="through" :label="t('librefinance', 'Ends on')" />
      <NcButton variant="secondary" type="submit" :disabled="busy || !valid">{{ t('librefinance', 'Apply') }}</NcButton>
      <NcButton v-if="book?.journalCount && exportAllowed" variant="tertiary" :disabled="busy || exporting" @click="download(false)">
        {{ exporting ? t('librefinance', 'Exporting…') : t('librefinance', 'Export CSV') }}
      </NcButton>
      <NcButton v-if="book?.journalCount && exportAllowed" variant="tertiary" :disabled="busy || exporting" @click="download(true)">
        {{ t('librefinance', 'Export XLSX') }}
      </NcButton>
    </form>
    <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
    <div v-if="busy && !book" class="lf-loading" role="status"><NcLoadingIcon :size="30" /><p>{{ t('librefinance', 'Calculating report…') }}</p></div>
    <template v-if="book">
      <NcEmptyContent v-if="!book.journalCount" :name="t('librefinance', 'No amounts in this period')" />
      <template v-else>
        <p class="lf-muted">{{ t('librefinance', '{shown} of {total} entries from {start} to {end}. The number is the position in this period.', { shown: journals.length, total: book.journalCount, start: formatLedgerDate(book.from), end: formatLedgerDate(book.through) }, { escape: false, sanitize: false }) }}</p>
        <div class="lf-table-scroll"><table class="lf-data-table">
          <thead><tr><th>{{ t('librefinance', 'Account') }}</th>
            <th class="lf-numeric">{{ t('librefinance', 'Debit') }}</th>
            <th class="lf-numeric">{{ t('librefinance', 'Credit') }}</th></tr></thead>
          <tbody v-for="journal in journals" :key="journal.id" :data-journal-number="journal.number">
            <tr><th colspan="3" scope="rowgroup" class="lf-journal-heading">{{ journal.number }} · {{ formatLedgerDate(journal.date) }} · {{ journal.memo }}</th></tr>
            <tr v-for="(posting, index) in journal.postings" :key="index">
              <td>{{ posting.code }} · {{ posting.name }}</td>
              <td class="lf-numeric">{{ amount(posting.debitMinor) }}</td>
              <td class="lf-numeric">{{ amount(posting.creditMinor) }}</td>
            </tr>
          </tbody>
          <tfoot><tr data-journal-book-total>
            <td><strong>{{ t('librefinance', 'Total of the period') }}</strong></td>
            <td class="lf-numeric"><strong>{{ amount(book.debitMinor) }}</strong></td>
            <td class="lf-numeric"><strong>{{ amount(book.creditMinor) }}</strong></td>
          </tr></tfoot>
        </table></div>
        <NcButton v-if="cursor" variant="tertiary" :disabled="busy" @click="load(cursor)">{{ t('librefinance', 'Load more') }}</NcButton>
      </template>
    </template>
  </section>
</template>
<style scoped>
#librefinance-app .lf-data-table .lf-journal-heading { white-space: normal; overflow-wrap: anywhere; }
</style>
