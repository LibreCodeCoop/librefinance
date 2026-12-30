<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, onMounted, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import CommissionLines from './CommissionLines.vue'
import CommissionPlanDialog from './CommissionPlanDialog.vue'
import LfDateField from './LfDateField.vue'
import LfSelect from './LfSelect.vue'
import { commissionError, monthOptions } from '../commissions.js'
import { businessToday } from '../date.js'
import { financeApi } from '../services/api.js'

const w = inject('lfWorkspace')
const spaceId = Number(w.activeId.value)
const months = monthOptions(businessToday())
const month = ref(months[0].value)
const plan = ref(null)
const result = ref(null)
const selected = ref(null)
const editing = ref(false)
const closing = ref(null)
const dueOn = ref(businessToday())
const busy = ref(false)
const error = ref('')
const person = computed(() => result.value?.people.find(row => row.value === selected.value))
const money = minor => w.money(minor)
const total = computed(() => result.value.people.reduce((sum, row) => sum + row.payableMinor, 0))

async function run(work) {
  if (busy.value) return
  busy.value = true
  error.value = ''
  try {
    await work()
  } catch (cause) {
    error.value = commissionError(cause)
  } finally {
    busy.value = false
  }
}
async function read() {
  result.value = await financeApi('librefinance_invoicing', spaceId, '/commissions?month=' + month.value)
}
const load = () => run(read)
const reload = () => run(async () => {
  plan.value = await financeApi('librefinance_invoicing', spaceId, '/commission-plan')
  await read()
})
function choose(value) {
  month.value = value
  selected.value = null
  load()
}
const close = () => run(async () => {
  const row = closing.value
  closing.value = null
  try {
    result.value = await financeApi('librefinance_invoicing', spaceId, '/commissions/closings', 'POST',
      { month: month.value, value: JSON.stringify(row.value), previewHash: row.previewHash, dueOn: dueOn.value })
  } catch (cause) {
    // Show the amounts as they are now, so they can be reviewed again.
    await read()
    throw cause
  }
  selected.value = row.value
})
function saved(next) {
  plan.value = next
  load()
}
onMounted(reload)
</script>

<template>
  <section :aria-label="t('librefinance', 'Commissions')" data-testid="commissions">
    <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
    <div class="lf-filter-row">
      <LfSelect id="lf-commission-month" :model-value="month" :options="months" :label="t('librefinance', 'Month')" :disabled="busy"
        @update:model-value="choose" />
      <NcButton v-if="w.manager.value" :disabled="!plan" @click="editing = true">{{ t('librefinance', 'Rules and salespeople') }}</NcButton>
    </div>
    <NcEmptyContent v-if="plan && !plan.rules.length" :name="t('librefinance', 'No commission rule yet')"
      :description="t('librefinance', 'Choose the invoice field that says who sold, then add a percentage.')" />
    <NcEmptyContent v-else-if="result && !result.people.length" :name="t('librefinance', 'No commission in this month.')" />
    <template v-else-if="result">
      <p class="lf-muted">{{ t('librefinance', 'An open month also includes sales of earlier months that were not closed.') }}</p>
      <div class="lf-table-scroll"><table class="lf-data-table" :aria-busy="busy">
        <thead><tr><th scope="col">{{ t('librefinance', 'Salesperson') }}</th><th scope="col">{{ t('librefinance', 'Paid to') }}</th>
          <th scope="col">{{ t('librefinance', 'Status') }}</th><th scope="col" class="lf-numeric">{{ t('librefinance', 'Commission') }}</th>
          <th scope="col" class="lf-numeric">{{ t('librefinance', 'To pay') }}</th><th v-if="result.canClose" scope="col">{{ t('librefinance', 'Actions') }}</th></tr></thead>
        <tbody><tr v-for="row in result.people" :key="JSON.stringify(row.value)">
          <td><a href="#" class="lf-record-link" @click.prevent="selected = row.value">{{ row.label }}</a></td>
          <td>{{ row.contactName || '—' }}</td>
          <td>{{ row.status === 'closed' ? t('librefinance', 'Closed') : t('librefinance', 'Open obligation') }}</td>
          <td class="lf-numeric">{{ money(row.carryInMinor + row.linesMinor) }}</td>
          <td class="lf-numeric">{{ money(row.payableMinor) }}</td>
          <td v-if="result.canClose"><NcButton v-if="row.status === 'open'" :disabled="busy" @click="closing = row">{{ t('librefinance', 'Close month') }}</NcButton></td>
        </tr></tbody>
        <tfoot><tr><th scope="row" colspan="4">{{ t('librefinance', 'Total') }}</th><td class="lf-numeric">{{ money(total) }}</td><td v-if="result.canClose" /></tr></tfoot>
      </table></div>
      <template v-if="person">
        <h3>{{ person.label }}</h3>
        <CommissionLines :person="person" :money="money" />
      </template>
    </template>
    <CommissionPlanDialog v-if="editing" :plan="plan" @saved="saved" @close="editing = false" />
    <NcDialog v-if="closing" open content-classes="lf-finance-dialog-content" :name="t('librefinance', 'Close month')" @update:open="closing = null">
      <p>{{ t('librefinance', 'The amounts of {name} will be kept as they are now. Later cancellations appear in the next month.', { name: closing.label }) }}</p>
      <p v-if="closing.payableMinor">{{ t('librefinance', 'A payable of {amount} will be created for {contact}.', { amount: money(closing.payableMinor), contact: closing.contactName || '—' }) }}</p>
      <NcNoteCard v-if="closing.payableMinor && !closing.contactId" type="warning">{{ t('librefinance', 'Choose first the contact that receives this commission.') }}</NcNoteCard>
      <LfDateField v-if="closing.payableMinor" id="lf-commission-due" v-model="dueOn" :label="t('librefinance', 'Due date')" />
      <template #actions>
        <NcButton @click="closing = null">{{ t('librefinance', 'Cancel') }}</NcButton>
        <NcButton variant="primary" :disabled="closing.payableMinor > 0 && !closing.contactId" @click="close">{{ t('librefinance', 'Close month') }}</NcButton>
      </template>
    </NcDialog>
  </section>
</template>
