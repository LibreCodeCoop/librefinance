<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import LfDateField from './LfDateField.vue'
import LfSelect from './LfSelect.vue'
import { statementCsv } from '../contactStatement.js'
import { DOCUMENT_LANGUAGES } from '../customerDocuments.js'
import { mailError, mailReason, mailStatusLabel } from '../customerMails.js'
import { businessToday, formatInstant, formatLedgerDate } from '../date.js'
import { formatLedgerMoney } from '../money.js'
import { financeApi, newChargeKey } from '../services/api.js'

const props = defineProps({
  contact: { type: Object, required: true },
})
const emit = defineEmits(['close'])
const { activeId, writable } = inject('lfWorkspace')
const direction = ref(props.contact.kind === 'vendor' ? 'payable' : 'receivable')
const through = ref(businessToday())
const from = ref(through.value.slice(0, 4) + '-01-01')
const language = ref('')
const statement = ref(null)
const mails = ref([])
const problem = ref('')
const notice = ref('')
const busy = ref(false)
let requestKey = newChargeKey()
let generation = 0
let alive = true
const directions = [{ value: 'receivable', label: t('librefinance', 'As a customer') }, { value: 'payable', label: t('librefinance', 'As a supplier') }]
const languages = [{ value: '', label: t('librefinance', 'Language of the contact') }, ...DOCUMENT_LANGUAGES]
const path = '/contacts/' + Number(props.contact.id) + '/statement'
const query = () => new URLSearchParams({ from: from.value, through: through.value, direction: direction.value })
const pdfUrl = computed(() => generateUrl('/apps/librefinance/api/spaces/' + Number(activeId.value) + path) + '/pdf?' + query()
  + (language.value ? '&language=' + encodeURIComponent(language.value) : ''))
const money = (minor, account) => formatLedgerMoney(Number(minor), account.currency, undefined, account.currencyPrecision)

function entryLabel(entry) {
  const options = { escape: false, sanitize: false }
  if (entry.type === 'document') return t('librefinance', '{number}, due on {date}', { number: entry.number, date: formatLedgerDate(entry.dueOn) }, undefined, options)
  return entry.type === 'payment' ? t('librefinance', 'Payment of {number}', { number: entry.number }, undefined, options)
    : t('librefinance', 'Paid before the import of {number}, no date', { number: entry.number }, undefined, options)
}
async function load() {
  const token = ++generation
  const space = Number(activeId.value)
  busy.value = true
  problem.value = ''
  notice.value = ''
  statement.value = null
  requestKey = newChargeKey()
  try {
    const [data, history] = await Promise.all([financeApi('librefinance', space, path + '?' + query()),
      financeApi('librefinance_invoicing', space, path + '/mails').catch(() => ({ mails: [] }))])
    if (!alive || token !== generation) return
    statement.value = data
    mails.value = history.mails
  } catch (cause) {
    if (alive && token === generation) problem.value = statementError(cause)
  } finally {
    if (alive && token === generation) busy.value = false
  }
}
function statementError(cause) {
  return { statement_too_large: t('librefinance', 'This period has too many lines. Choose a shorter one.'),
    statement_inconsistent: t('librefinance', 'The payments of a document do not add up. Review it before making the statement.'),
    invalid_period: t('librefinance', 'The first day must not be after the last day.') }[cause?.response?.data?.error] ?? mailError(cause)
}
watch([from, through, direction], load, { immediate: true })
onBeforeUnmount(() => { alive = false })

function downloadCsv() {
  const url = URL.createObjectURL(new Blob([statementCsv(statement.value)], { type: 'text/csv;charset=utf-8' }))
  const anchor = document.createElement('a')
  anchor.href = url
  anchor.download = 'librefinance-statement-' + statement.value.contactId + '-' + statement.value.through + '.csv'
  document.body.appendChild(anchor)
  anchor.click()
  anchor.remove()
  URL.revokeObjectURL(url)
}
async function send() {
  if (busy.value) return
  const token = generation
  busy.value = true
  problem.value = ''
  notice.value = ''
  try {
    const mail = await financeApi('librefinance_invoicing', Number(activeId.value), path + '/mails', 'POST', { from: from.value, through: through.value,
      direction: direction.value, requestKey, ...(language.value ? { language: language.value } : {}) })
    if (!alive || token !== generation) return
    requestKey = newChargeKey()
    mails.value = [mail, ...mails.value.filter(item => item.id !== mail.id)]
    if (mail.status === 'sent') notice.value = t('librefinance', 'Handed to the e-mail server. This does not mean that the customer read it.')
    else problem.value = mail.error ? mailReason(mail.error) : mailStatusLabel(mail.status)
  } catch (cause) {
    if (alive && token === generation) problem.value = statementError(cause)
  } finally {
    if (alive && token === generation) busy.value = false
  }
}
</script>

<template>
  <NcDialog size="large" content-classes="lf-finance-dialog-content" :open="true"
    :name="t('librefinance', 'Statement of {name}', { name: contact.name }, undefined, { escape: false, sanitize: false })"
    @update:open="!$event && emit('close')">
    <div class="lf-dialog-form" data-testid="contact-statement">
      <div class="lf-form-grid">
        <LfDateField id="lf-statement-from" v-model="from" :label="t('librefinance', 'First day')" />
        <LfDateField id="lf-statement-through" v-model="through" :label="t('librefinance', 'Last day')" />
        <LfSelect id="lf-statement-direction" v-model="direction" :label="t('librefinance', 'Account')" :options="directions" />
        <LfSelect id="lf-statement-language" v-model="language" :label="t('librefinance', 'Document language')" :options="languages" />
      </div>
      <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
      <NcNoteCard v-if="notice" type="success" role="status">{{ notice }}</NcNoteCard>
      <NcLoadingIcon v-if="busy && !statement" :size="24" />
      <template v-if="statement">
        <p v-if="!statement.accounts.length">{{ t('librefinance', 'There are no documents up to this day.') }}</p>
        <section v-for="account in statement.accounts" :key="account.currency" :data-currency="account.currency">
          <h3>{{ account.currency }}</h3>
          <dl class="lf-invoice-totals">
            <div><dt>{{ t('librefinance', 'Previous balance') }}</dt><dd>{{ money(account.openingMinor, account) }}</dd></div>
            <div><dt>{{ t('librefinance', 'Billed in the period') }}</dt><dd>{{ money(account.billedMinor, account) }}</dd></div>
            <div><dt>{{ t('librefinance', 'Paid in the period') }}</dt><dd>{{ money(account.paidMinor, account) }}</dd></div>
            <div class="lf-invoice-totals__total"><dt>{{ t('librefinance', 'Balance on the last day') }}</dt>
              <dd data-testid="statement-balance">{{ money(account.closingMinor, account) }}</dd></div>
            <div><dt>{{ t('librefinance', 'Of which overdue') }}</dt><dd>{{ money(account.overdueMinor, account) }}</dd></div>
          </dl>
          <div v-if="account.entries.length" class="lf-detail-table-scroll"><table class="lf-detail-table">
            <thead><tr><th>{{ t('librefinance', 'Date') }}</th><th>{{ t('librefinance', 'Description') }}</th>
              <th class="lf-detail-number">{{ t('librefinance', 'Amount') }}</th><th class="lf-detail-number">{{ t('librefinance', 'Balance') }}</th></tr></thead>
            <tbody><tr v-for="(entry, index) in account.entries" :key="index">
              <td>{{ formatLedgerDate(entry.date) }}</td><td>{{ entryLabel(entry) }}</td>
              <td class="lf-detail-number">{{ money(entry.amountMinor, account) }}</td><td class="lf-detail-number">{{ money(entry.balanceMinor, account) }}</td>
            </tr></tbody>
          </table></div>
          <h4>{{ t('librefinance', 'Open on the last day') }}</h4>
          <ul v-if="account.open.length" class="lf-detail-list">
            <li v-for="item in account.open" :key="item.documentId"><span>{{ item.number }} · {{ formatLedgerDate(item.dueOn) }}
              <template v-if="item.overdue"> · {{ t('librefinance', 'overdue') }}</template></span><strong>{{ money(item.openMinor, account) }}</strong></li>
          </ul>
          <p v-else class="lf-muted">{{ t('librefinance', 'Nothing is open.') }}</p>
        </section>
        <template v-if="mails.length"><h4>{{ t('librefinance', 'Sent before') }}</h4>
          <ul class="lf-detail-list"><li v-for="mail in mails" :key="mail.id">
            <span>{{ formatInstant(mail.createdAt) }} · {{ mail.recipient }}</span>
            <span>{{ mailStatusLabel(mail.status) }}<template v-if="mail.error"> · {{ mailReason(mail.error) }}</template></span></li></ul></template>
        <p class="lf-muted">{{ statement.recipient
          ? t('librefinance', 'Goes only to the registered address: {address}', { address: statement.recipient }, undefined, { escape: false, sanitize: false })
          : mailReason('mail_no_address') }}</p>
        <div class="lf-form-actions">
          <NcButton variant="secondary" @click="downloadCsv">{{ t('librefinance', 'Download CSV') }}</NcButton>
          <NcButton variant="secondary" :href="pdfUrl" target="_blank" data-testid="statement-pdf">{{ t('librefinance', 'Open PDF') }}</NcButton>
          <NcButton v-if="writable" variant="primary" :disabled="busy || !statement.recipient" data-testid="statement-send" @click="send">
            {{ t('librefinance', 'Send by e-mail') }}</NcButton>
        </div>
      </template>
    </div>
  </NcDialog>
</template>
