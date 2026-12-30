<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { inject, onBeforeUnmount, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import LfDateField from './LfDateField.vue'
import { businessToday, formatInstant, formatLedgerDate } from '../date.js'
import { formatContextMoney } from '../money.js'
import { orderFromQuote } from '../salesOrdersApi.js'
import { convertQuote, createQuoteLink, moveQuote, quoteError, quoteStates, readQuote, revokeQuoteLink } from '../quotesApi.js'

const props = defineProps({
  quote: { type: Object, required: true },
  busy: { type: Boolean, default: false },
})
const emit = defineEmits(['close', 'edit', 'duplicate', 'changed'])
const { activeId, writable, space } = inject('lfWorkspace')
const working = ref(false)
const problem = ref('')
const notice = ref('')
const url = ref('')
const answering = ref(false)
const person = ref('')
const note = ref('')
const invoice = ref(null)
let alive = true
onBeforeUnmount(() => { alive = false })
const money = minor => formatContextMoney(Number(minor), space.value)
const can = action => writable.value && props.quote.actions.includes(action)
const id = () => Number(activeId.value)

async function run(task) {
  if (working.value) return
  working.value = true
  problem.value = ''
  notice.value = ''
  try {
    const changed = await task()
    if (alive && changed) emit('changed', changed)
  } catch (cause) { if (alive) problem.value = quoteError(cause) } finally { working.value = false }
}
const move = (action, data) => run(async () => {
  const changed = await moveQuote(id(), props.quote, action, data)
  answering.value = false
  url.value = ''
  return changed
})
const answer = value => move('answer', { answer: value, person: person.value.trim() || null, note: note.value.trim() || null })
const link = () => run(async () => {
  const made = await createQuoteLink(id(), props.quote.id)
  if (alive) url.value = made.url
  return readQuote(id(), props.quote.id)
})
const revoke = linkId => run(async () => {
  url.value = ''
  return revokeQuoteLink(id(), props.quote.id, linkId)
})
async function copy() {
  try {
    await navigator.clipboard.writeText(url.value)
    notice.value = t('librefinance', 'Link copied.')
  } catch { problem.value = t('librefinance', 'Select the link and copy it.') }
}
function beginInvoice() {
  invoice.value = { number: '', issueOn: businessToday(), dueOn: businessToday() }
}
const convert = () => run(async () => {
  const made = await convertQuote(id(), props.quote.id, invoice.value)
  if (!alive) return null
  invoice.value = null
  notice.value = made.totalMinor === made.quoteTotalMinor ? t('librefinance', 'Draft invoice created. Review it in Invoices before issuing it.')
    : t('librefinance', 'Draft invoice created, but the tax rules of its date changed the total from {quote} to {invoice}. Review it in Invoices.',
      { quote: money(made.quoteTotalMinor), invoice: money(made.totalMinor) }, { escape: false, sanitize: false })
  return readQuote(id(), props.quote.id)
})
const order = () => run(async () => {
  const made = await orderFromQuote(id(), props.quote.id)
  notice.value = t('librefinance', 'Order {number} created.', { number: made.number }, { escape: false, sanitize: false })
  return readQuote(id(), props.quote.id)
})
</script>

<template>
  <NcDialog size="large" content-classes="lf-finance-dialog-content" :open="true"
    :name="quote.isTemplate ? t('librefinance', 'Template {number}', { number: quote.number }, { escape: false, sanitize: false })
      : t('librefinance', 'Quote {number}, version {version}', { number: quote.number, version: quote.version }, { escape: false, sanitize: false })"
    @update:open="!$event && emit('close')">
    <div class="lf-dialog-form" data-testid="quote-detail">
      <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
      <NcNoteCard v-if="notice" type="success" role="status">{{ notice }}</NcNoteCard>
      <p><strong v-if="!quote.isTemplate" data-testid="quote-state">{{ quoteStates[quote.state] }}</strong>
        <template v-if="quote.contactName"> · {{ quote.contactName }}</template>
        <template v-if="!quote.isTemplate"> · {{ t('librefinance', 'Valid until {date}', { date: formatLedgerDate(quote.validUntil) }, { escape: false, sanitize: false }) }}</template></p>
      <NcNoteCard v-if="quote.invoiceId" type="info">{{ t('librefinance', 'This quote already became an invoice.') }}</NcNoteCard>
      <NcNoteCard v-else-if="quote.orderId && !notice" type="info">{{ t('librefinance', 'This quote already became an order.') }}</NcNoteCard>
      <div class="lf-detail-table-scroll"><table class="lf-detail-table">
        <thead><tr><th>{{ t('librefinance', 'Description') }}</th><th class="lf-detail-number">{{ t('librefinance', 'Quantity') }}</th>
          <th class="lf-detail-number">{{ t('librefinance', 'Unit price') }}</th><th class="lf-detail-number">{{ t('librefinance', 'Total') }}</th></tr></thead>
        <tbody><tr v-for="(line, index) in quote.details" :key="index"><td>{{ line.description }}</td><td class="lf-detail-number">{{ line.quantity }}</td>
          <td class="lf-detail-number">{{ money(line.unitPriceMinor) }}</td><td class="lf-detail-number">{{ money(line.totalMinor) }}</td></tr></tbody>
      </table></div>
      <dl class="lf-invoice-totals">
        <div v-if="quote.taxMinor"><dt>{{ t('librefinance', 'Taxes') }}</dt><dd>{{ money(quote.taxMinor) }}</dd></div>
        <div v-if="quote.withheldMinor"><dt>{{ t('librefinance', 'Withholdings') }}</dt><dd>{{ money(quote.withheldMinor) }}</dd></div>
        <div class="lf-invoice-totals__total"><dt>{{ t('librefinance', 'Total') }}</dt><dd data-testid="quote-total">{{ money(quote.totalMinor) }}</dd></div>
      </dl>
      <p v-if="quote.terms" class="lf-invoice-items__description">{{ quote.terms }}</p>

      <template v-if="!quote.isTemplate">
        <h3>{{ t('librefinance', 'Versions and answers') }}</h3>
        <ul class="lf-detail-list"><li v-for="version in quote.versions" :key="version.version">
          <span>{{ t('librefinance', 'Version {version}', { version: version.version }) }} ·
            {{ version.sentAt ? t('librefinance', 'sent on {date}', { date: formatInstant(version.sentAt) }, { escape: false, sanitize: false }) : t('librefinance', 'not sent') }}</span>
          <span v-if="version.answer">{{ quoteStates[version.answer.answer] }} · {{ formatInstant(version.answer.answeredAt) }} ·
            {{ version.answer.origin === 'link' ? t('librefinance', 'by the private link') : t('librefinance', 'recorded by {user}', { user: version.answer.actorUid }, { escape: false, sanitize: false }) }}
            <template v-if="version.answer.person"> · {{ version.answer.person }}</template><template v-if="version.answer.note"> · {{ version.answer.note }}</template></span>
        </li></ul>
      </template>
      <template v-if="can('link') || url">
        <h3>{{ t('librefinance', 'Private link') }}</h3>
        <p class="lf-muted">{{ t('librefinance', 'Whoever has the link sees only this version and can answer it. Send it to the customer yourself.') }}</p>
        <div v-if="url" class="lf-form-grid">
          <NcTextField :model-value="url" :label="t('librefinance', 'Shown only now')" readonly data-testid="quote-url" />
          <NcButton variant="secondary" @click="copy">{{ t('librefinance', 'Copy link') }}</NcButton>
        </div>
        <ul v-if="quote.links.length" class="lf-detail-list"><li v-for="item in quote.links" :key="item.id">
          <span>{{ t('librefinance', 'Version {version}', { version: item.version }) }} · {{ t('librefinance', 'until {date}', { date: formatLedgerDate(item.expiresOn) }, { escape: false, sanitize: false }) }}</span>
          <span v-if="item.revokedAt">{{ t('librefinance', 'Revoked') }}</span>
          <NcButton v-else variant="tertiary" :disabled="working" @click="revoke(item.id)">{{ t('librefinance', 'Revoke') }}</NcButton></li></ul>
        <NcButton v-if="can('link')" variant="secondary" :disabled="working" data-testid="quote-link" @click="link">{{ t('librefinance', 'Create private link') }}</NcButton>
      </template>

      <form v-if="answering && can('answer')" class="lf-form-grid" @submit.prevent>
        <NcTextField v-model="person" :label="t('librefinance', 'Who answered (optional)')" maxlength="160" />
        <NcTextField v-model="note" :label="t('librefinance', 'Note (optional)')" maxlength="500" />
        <NcButton variant="primary" :disabled="working" data-testid="quote-accept" @click="answer('accepted')">{{ t('librefinance', 'Customer accepted') }}</NcButton>
        <NcButton variant="secondary" :disabled="working" @click="answer('declined')">{{ t('librefinance', 'Customer declined') }}</NcButton>
      </form>
      <form v-if="invoice && can('convert')" class="lf-form-grid" data-testid="quote-invoice" @submit.prevent="convert">
        <NcTextField v-model="invoice.number" :label="t('librefinance', 'Invoice number')" maxlength="80" required />
        <LfDateField id="lf-quote-invoice-date" v-model="invoice.issueOn" :label="t('librefinance', 'Issue date')" />
        <LfDateField id="lf-quote-invoice-due" v-model="invoice.dueOn" :label="t('librefinance', 'Due date')" />
        <NcButton variant="primary" type="submit" :disabled="working">{{ t('librefinance', 'Create draft invoice') }}</NcButton>
      </form>
      <div v-if="writable" class="lf-form-actions">
        <NcButton v-if="can('cancel')" variant="tertiary" :disabled="working" @click="move('cancel')">{{ quote.isTemplate ? t('librefinance', 'Discard template') : t('librefinance', 'Cancel quote') }}</NcButton>
        <NcButton v-if="!quote.isTemplate" variant="tertiary" :disabled="working || busy" @click="emit('duplicate', true)">{{ t('librefinance', 'Save as template') }}</NcButton>
        <NcButton variant="secondary" :disabled="working || busy" data-testid="quote-duplicate" @click="emit('duplicate', false)">
          {{ quote.isTemplate ? t('librefinance', 'Use this template') : t('librefinance', 'Duplicate quote') }}</NcButton>
        <NcButton v-if="can('revise')" variant="secondary" :disabled="working" @click="move('versions')">{{ t('librefinance', 'New version') }}</NcButton>
        <NcButton v-if="can('answer')" variant="secondary" :disabled="working" data-testid="quote-answer" @click="answering = !answering">{{ t('librefinance', 'Record answer') }}</NcButton>
        <NcButton v-if="can('edit')" variant="secondary" :disabled="working" @click="emit('edit')">{{ t('librefinance', 'Edit draft') }}</NcButton>
        <NcButton v-if="can('send') && !quote.isTemplate" variant="primary" :disabled="working" data-testid="quote-send" @click="move('send')">{{ t('librefinance', 'Mark as sent') }}</NcButton>
        <NcButton v-if="can('convert')" variant="secondary" :disabled="working" data-testid="quote-order" @click="order">{{ t('librefinance', 'Turn into order') }}</NcButton>
        <NcButton v-if="can('convert') && !invoice" variant="primary" :disabled="working" data-testid="quote-convert" @click="beginInvoice">{{ t('librefinance', 'Turn into invoice') }}</NcButton>
      </div>
    </div>
  </NcDialog>
</template>
