<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import InvoiceLinesEditor from './InvoiceLinesEditor.vue'
import LfContactSelect from './LfContactSelect.vue'
import LfDateField from './LfDateField.vue'
import LfSelect from './LfSelect.vue'
import { businessToday } from '../date.js'
import { frequencyOptions } from '../recurrenceRule.js'
import { financeApi } from '../services/api.js'
import { contractError, contractForm, contractModule, contractPayload, kindOptions, renewalOptions } from '../contracts.js'

const props = defineProps({
  contract: { type: Object, default: null },
  taxes: { type: Array, default: () => [] },
})
const emit = defineEmits(['close', 'saved'])
const w = inject('lfWorkspace')
const spaceId = Number(w.activeId.value)
const form = ref(contractForm(props.contract, { today: businessToday(), amountInput: w.amountInput,
  country: w.companies.value.find(company => company.country)?.country || '' }))
// Parties, dates and amounts of a contract in force change by an amendment.
const locked = computed(() => Boolean(props.contract) && props.contract.status !== 'draft')
const busy = ref(false)
const error = ref('')

async function save() {
  if (busy.value) return
  busy.value = true
  error.value = ''
  try {
    const data = contractPayload(form.value, { parsePrice: w.parseMoney,
      parseDiscount: value => String(value ?? '').trim() ? w.parseMoney(value) : 0 })
    const saved = await financeApi(contractModule, spaceId, '/contracts' + (props.contract ? '/' + props.contract.id : ''),
      props.contract ? 'PUT' : 'POST', props.contract ? { ...data, expectedVersion: props.contract.version } : data)
    emit('saved', saved)
  } catch (cause) {
    error.value = contractError(cause)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <NcDialog open size="large" content-classes="lf-finance-dialog-content"
    :name="contract ? t('librefinance', 'Edit contract') : t('librefinance', 'New contract')"
    @update:open="!$event && !busy && emit('close')">
    <form class="lf-dialog-form" data-testid="contract-form" @submit.prevent="save">
      <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
      <NcNoteCard v-if="locked" type="info">
        {{ t('librefinance', 'This contract is in force. To change its dates, items or prices, record an amendment.') }}
      </NcNoteCard>
      <div class="lf-form-grid">
        <LfSelect id="lf-contract-kind" v-model="form.kind" :options="kindOptions()" :label="t('librefinance', 'Type')" :disabled="locked || busy" />
        <NcTextField v-model="form.number" :label="t('librefinance', 'Contract number')" maxlength="60" required :disabled="locked || busy" />
        <LfContactSelect id="lf-contract-contact" v-model="form.contactId" :disabled="locked || busy"
          :label="form.kind === 'supplier' ? t('librefinance', 'Supplier') : t('librefinance', 'Customer')" />
        <NcTextField v-model="form.title" :label="t('librefinance', 'What it is about')" maxlength="200" required :disabled="busy" />
        <LfDateField id="lf-contract-start" v-model="form.startsOn" :label="t('librefinance', 'Start date')" :disabled="locked || busy" />
        <LfDateField id="lf-contract-end" v-model="form.endsOn" :label="t('librefinance', 'End date (empty when it has none)')" :disabled="locked || busy" />
        <LfSelect id="lf-contract-renewal" v-model="form.renewal" :options="renewalOptions()" :label="t('librefinance', 'Renewal')" :disabled="busy" />
        <NcTextField v-model="form.noticeDays" type="number" min="0" max="730" :label="t('librefinance', 'Warn how many days before the end')" :disabled="busy" />
        <NcTextField v-model="form.responsible" :label="t('librefinance', 'Person responsible')" maxlength="120" :disabled="busy" />
      </div>
      <NcTextArea v-model="form.notes" :label="t('librefinance', 'Notes')" :disabled="busy" />
      <template v-if="!locked">
        <NcCheckboxRadioSwitch v-model="form.billed" type="switch" :disabled="busy">
          {{ form.kind === 'supplier' ? t('librefinance', 'It has a recurring bill') : t('librefinance', 'It has a recurring invoice') }}
        </NcCheckboxRadioSwitch>
        <template v-if="form.billed">
          <div class="lf-form-grid">
            <LfDateField id="lf-contract-first" v-model="form.firstIssueOn" :label="t('librefinance', 'First billing date')" :disabled="busy" />
            <LfSelect id="lf-contract-frequency" v-model="form.frequency" :options="frequencyOptions()" :label="t('librefinance', 'Repeats')" :disabled="busy" />
            <NcTextField v-model="form.interval" type="number" min="1" required :label="t('librefinance', 'Every how many (days, weeks, months or years)')" :disabled="busy" />
            <NcTextField v-model="form.dueDays" type="number" min="0" max="365" required :label="t('librefinance', 'Days until due')" :disabled="busy" />
            <NcTextField v-model="form.leadDays" type="number" min="0" max="365" :label="t('librefinance', 'Create how many days before the issue date')" :disabled="busy" />
            <NcTextField v-model="form.country" maxlength="2" required :label="t('librefinance', 'Country (ISO 2, required)')" :disabled="busy" />
          </div>
          <NcCheckboxRadioSwitch v-model="form.autoIssue" type="switch" :disabled="busy">
            {{ t('librefinance', 'Issue each document automatically on its issue date') }}
          </NcCheckboxRadioSwitch>
          <InvoiceLinesEditor v-model="form.lines" id-prefix="lf-contract" :title="t('librefinance', 'Items')"
            :tax-options="taxes" :parse-price="w.parseMoney" :format-amount="minor => w.money(minor)" :disabled="busy"
            @add="form.lines.push({ description: '', quantity: 1, price: '', taxRuleId: 0 })" />
        </template>
      </template>
      <div class="lf-form-actions">
        <NcButton variant="tertiary" :disabled="busy" @click="emit('close')">{{ t('librefinance', 'Cancel') }}</NcButton>
        <NcButton type="submit" variant="primary" :disabled="busy || !form.contactId">{{ t('librefinance', 'Save contract') }}</NcButton>
      </div>
    </form>
  </NcDialog>
</template>
