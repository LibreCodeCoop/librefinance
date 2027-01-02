<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import { getFilePickerBuilder } from '@nextcloud/dialogs'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import LfDateField from './LfDateField.vue'
import LfSelect from './LfSelect.vue'
import { businessToday } from '../date.js'
import { financeApi } from '../services/api.js'
import { blankItem, claimForm, claimPayload, expenseError, expenseModule } from '../expenses.js'

const props = defineProps({
  // An own draft to edit, or a declined claim to start a new one from (copy).
  claim: { type: Object, default: null },
  copy: { type: Boolean, default: false },
  advances: { type: Array, default: () => [] },
})
const emit = defineEmits(['close', 'saved'])
const w = inject('lfWorkspace')
const spaceId = Number(w.activeId.value)
const today = businessToday()
const editing = props.claim && !props.copy
const form = ref(claimForm(props.claim, { today, amountInput: w.amountInput }))
const busy = ref(false)
const error = ref('')
const kinds = [
  { value: 'expense', label: t('librefinance', 'Expense I already paid') },
  { value: 'advance', label: t('librefinance', 'Advance for a future expense') },
]
const advanceOptions = computed(() => [{ value: 0, label: t('librefinance', 'None') },
  ...props.advances.map(row => ({ value: row.id, label: row.title + ' · ' + w.money(row.availableMinor) }))])

function pick(item) {
  getFilePickerBuilder(t('librefinance', 'Select the receipt')).setMultiSelect(false)
    .addButton({ label: t('librefinance', 'Use this file'), variant: 'primary', callback: ([node]) => {
      if (!node?.fileid) return
      item.fileId = Number(node.fileid)
      item.receiptName = node.basename
    } }).build().pick().catch(() => {})
}
async function save() {
  if (busy.value) return
  busy.value = true
  error.value = ''
  try {
    const data = claimPayload(form.value, w.parseMoney)
    emit('saved', await financeApi(expenseModule, spaceId, '/expense-claims' + (editing ? '/' + props.claim.id : ''),
      editing ? 'PUT' : 'POST', editing ? { ...data, expectedVersion: props.claim.version } : data))
  } catch (cause) {
    error.value = expenseError(cause)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <NcDialog open size="large" content-classes="lf-finance-dialog-content"
    :name="editing ? t('librefinance', 'Edit claim') : t('librefinance', 'New claim')"
    @update:open="!$event && !busy && emit('close')">
    <form class="lf-dialog-form" data-testid="expense-form" @submit.prevent="save">
      <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
      <div class="lf-form-grid">
        <LfSelect id="lf-expense-kind" v-model="form.kind" :options="kinds" :label="t('librefinance', 'Type')" :disabled="Boolean(claim) || busy" />
        <NcTextField v-model="form.title" :label="t('librefinance', 'What the money is for')" maxlength="200" required :disabled="busy" />
        <NcTextField v-if="form.kind === 'advance'" v-model="form.amount" inputmode="decimal" required :label="t('librefinance', 'Amount')" :disabled="busy" />
        <LfSelect v-else-if="advances.length" id="lf-expense-advance" v-model="form.advanceId" :options="advanceOptions"
          :label="t('librefinance', 'Paid with an advance')" :disabled="busy" />
      </div>
      <template v-if="form.kind === 'expense'">
        <fieldset v-for="(item, index) in form.items" :key="index" class="lf-invoice-lines">
          <legend>{{ t('librefinance', 'Expense {number}', { number: index + 1 }) }}</legend>
          <div class="lf-form-grid">
            <LfDateField :id="'lf-expense-date-' + index" v-model="item.spentOn" :label="t('librefinance', 'Date')" :disabled="busy" />
            <NcTextField v-model="item.description" maxlength="200" required :label="t('librefinance', 'Description')" :disabled="busy" />
            <NcTextField v-model="item.amount" inputmode="decimal" required :label="t('librefinance', 'Amount')" :disabled="busy" />
          </div>
          <div class="lf-form-actions">
            <span v-if="item.receiptName">{{ item.receiptName }}</span>
            <NcButton variant="secondary" :disabled="busy" @click="pick(item)">
              {{ item.receiptName ? t('librefinance', 'Change the receipt') : t('librefinance', 'Attach a receipt from Files') }}
            </NcButton>
            <NcButton v-if="form.items.length > 1" variant="tertiary" :disabled="busy" @click="form.items.splice(index, 1)">
              {{ t('librefinance', 'Remove') }}
            </NcButton>
          </div>
        </fieldset>
        <div>
          <NcButton variant="secondary" :disabled="busy || form.items.length >= 50" @click="form.items.push(blankItem(today))">
            {{ t('librefinance', 'Add another expense') }}
          </NcButton>
        </div>
      </template>
      <NcTextArea v-model="form.notes" :label="t('librefinance', 'Notes')" :disabled="busy" />
      <div class="lf-form-actions">
        <NcButton variant="tertiary" :disabled="busy" @click="emit('close')">{{ t('librefinance', 'Cancel') }}</NcButton>
        <NcButton type="submit" variant="primary" :disabled="busy">{{ t('librefinance', 'Save draft') }}</NcButton>
      </div>
    </form>
  </NcDialog>
</template>
