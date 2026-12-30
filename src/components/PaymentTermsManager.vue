<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { inject, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { bpsToPercent, emptyTerm, equalShares, holidayText, parseHolidays, termDefinition, termForm } from '../paymentTerms.js'
import { paymentTermError, readPaymentTerms, saveHolidays, savePaymentTerm } from '../paymentTermsApi.js'

const { activeId, manager } = inject('lfWorkspace')
const terms = ref([])
const holidays = ref('')
const form = ref(null)
const problem = ref('')
const dialogProblem = ref('')
const saved = ref(false)
const busy = ref(false)
let sequence = 0
const summary = term => term.installments.map(row => t('librefinance', '{share} in {days} days', { share: bpsToPercent(row.shareBps) + '%', days: row.days })).join(' · ')

function show(data) {
  terms.value = data.terms
  holidays.value = holidayText(data.holidays)
}
async function load() {
  const token = ++sequence
  terms.value = []
  form.value = null
  problem.value = ''
  saved.value = false
  busy.value = false
  try {
    const data = await readPaymentTerms(Number(activeId.value))
    if (token === sequence) show(data)
  } catch (cause) { if (token === sequence) problem.value = paymentTermError(cause) }
}
watch(activeId, load, { immediate: true })
function open(term = null) {
  dialogProblem.value = ''
  form.value = term ? termForm(term) : emptyTerm()
}
function splitEqually() {
  equalShares(form.value.rows.length).forEach((bps, index) => { form.value.rows[index].percent = bpsToPercent(bps) })
}
function addRow() {
  const last = Number(form.value.rows.at(-1)?.days) || 0
  form.value.rows.push({ days: String(last + 30), percent: '' })
  splitEqually()
}
function removeRow(index) {
  form.value.rows.splice(index, 1)
  splitEqually()
}
async function save() {
  const definition = termDefinition(form.value)
  if (!definition) {
    dialogProblem.value = t('librefinance', 'Review the term: the shares must add up to 100%, the days must grow, and rates have at most two decimals.')
    return
  }
  await run(dialogProblem, async current => {
    await savePaymentTerm(Number(activeId.value), form.value, definition)
    if (current()) await load()
  })
}
async function storeHolidays() {
  const list = parseHolidays(holidays.value)
  if (!list) {
    problem.value = t('librefinance', 'Write one holiday per line, starting with the date as YYYY-MM-DD.')
    return
  }
  await run(problem, async current => {
    const data = await saveHolidays(Number(activeId.value), list)
    if (!current()) return
    show(data)
    saved.value = true
  })
}
async function run(target, task) {
  if (busy.value) return
  const token = sequence
  busy.value = true
  target.value = ''
  saved.value = false
  try { await task(() => token === sequence) } catch (cause) {
    if (token === sequence) target.value = paymentTermError(cause)
  } finally { if (token === sequence) busy.value = false }
}
</script>

<template>
  <div data-testid="payment-terms">
    <div class="lf-section-heading"><div><h2>{{ t('librefinance', 'Payment terms') }}</h2>
      <p>{{ t('librefinance', 'Installments, early discount and late charges to reuse in documents. A document keeps the term it received, even if you change it here.') }}</p></div>
      <NcButton v-if="manager" variant="secondary" @click="open()">{{ t('librefinance', 'New payment term') }}</NcButton></div>
    <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
    <NcNoteCard v-if="saved" type="success" role="status">{{ t('librefinance', 'Holidays saved.') }}</NcNoteCard>
    <p v-if="!terms.length" class="lf-muted">{{ t('librefinance', 'No payment terms yet.') }}</p>
    <ul v-else class="lf-detail-list">
      <li v-for="term in terms" :key="term.id">
        <span><strong>{{ term.name }}</strong> · {{ summary(term) }}
          <template v-if="term.late"> · {{ t('librefinance', 'with late charges') }}</template>
          <template v-if="!term.active"> · {{ t('librefinance', 'Inactive') }}</template></span>
        <NcButton v-if="manager" variant="tertiary" :aria-label="t('librefinance', 'Edit {name}', { name: term.name }, { escape: false, sanitize: false })"
          @click="open(term)">{{ t('librefinance', 'Edit') }}</NcButton>
      </li>
    </ul>
    <form class="lf-dialog-form" @submit.prevent="storeHolidays">
      <NcTextArea v-model="holidays" :label="t('librefinance', 'Holidays')" :disabled="!manager" rows="4"
        :helper-text="t('librefinance', 'One per line, such as 2027-01-01 New Year. A due date on a weekend or on one of these days moves to the next business day, unless the term says otherwise.')" />
      <div v-if="manager" class="lf-form-actions">
        <NcButton variant="secondary" type="submit" :disabled="busy">{{ t('librefinance', 'Save holidays') }}</NcButton>
      </div>
    </form>
    <NcDialog v-if="form" size="normal" content-classes="lf-finance-dialog-content" :open="true"
      :name="form.id ? t('librefinance', 'Edit payment term') : t('librefinance', 'New payment term')" @update:open="!$event && (form = null)">
      <form class="lf-dialog-form" data-testid="payment-term-form" @submit.prevent="save">
        <NcNoteCard v-if="dialogProblem" type="error" role="alert">{{ dialogProblem }}</NcNoteCard>
        <NcTextField v-model="form.name" :label="t('librefinance', 'Name')" maxlength="80" required />
        <div v-for="(row, index) in form.rows" :key="index" class="lf-form-grid">
          <NcTextField v-model="row.days" inputmode="numeric" :label="t('librefinance', 'Days after issue, installment {number}', { number: index + 1 })" required />
          <NcTextField v-model="row.percent" inputmode="decimal" :label="t('librefinance', 'Share (%), installment {number}', { number: index + 1 })" required />
          <NcButton v-if="form.rows.length > 1" variant="tertiary" @click="removeRow(index)">
            {{ t('librefinance', 'Remove installment {number}', { number: index + 1 }) }}</NcButton>
        </div>
        <div class="lf-form-actions">
          <NcButton variant="secondary" :disabled="form.rows.length >= 36" @click="addRow">{{ t('librefinance', 'Add installment') }}</NcButton>
          <NcButton variant="tertiary" @click="splitEqually">{{ t('librefinance', 'Split equally') }}</NcButton>
        </div>
        <p class="lf-muted">{{ t('librefinance', 'Use 0 days for a down payment on the issue date.') }}</p>
        <NcCheckboxRadioSwitch :model-value="form.businessDays === 'next'" @update:model-value="form.businessDays = $event ? 'next' : 'none'">
          {{ t('librefinance', 'Move due dates on weekends and holidays to the next business day') }}</NcCheckboxRadioSwitch>
        <NcCheckboxRadioSwitch v-model="form.discountOn">{{ t('librefinance', 'Discount for early payment') }}</NcCheckboxRadioSwitch>
        <div v-if="form.discountOn" class="lf-form-grid">
          <NcTextField v-model="form.discountDays" inputmode="numeric" :label="t('librefinance', 'Paid in full within (days)')" required />
          <NcTextField v-model="form.discountPercent" inputmode="decimal" :label="t('librefinance', 'Discount (%)')" required />
        </div>
        <NcCheckboxRadioSwitch v-model="form.lateOn">{{ t('librefinance', 'Late charges') }}</NcCheckboxRadioSwitch>
        <template v-if="form.lateOn">
          <p class="lf-muted">{{ t('librefinance', 'Agree on the rates with your customer and check the legal limits. Nothing is charged by itself: a person reviews each amount.') }}</p>
          <div class="lf-form-grid">
            <NcTextField v-model="form.graceDays" inputmode="numeric" :label="t('librefinance', 'Grace period (days)')" required />
            <NcTextField v-model="form.finePercent" inputmode="decimal" :label="t('librefinance', 'Late fee (%)')" />
            <NcTextField v-model="form.interestPercent" inputmode="decimal" :label="t('librefinance', 'Simple interest per month (%)')" />
          </div>
        </template>
        <NcCheckboxRadioSwitch v-if="form.id" v-model="form.active">{{ t('librefinance', 'Available for new documents') }}</NcCheckboxRadioSwitch>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="form = null">{{ t('librefinance', 'Cancel') }}</NcButton>
          <NcButton variant="primary" type="submit" :disabled="busy">{{ t('librefinance', 'Save') }}</NcButton>
        </div>
      </form>
    </NcDialog>
  </div>
</template>
