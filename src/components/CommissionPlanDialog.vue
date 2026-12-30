<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, onMounted, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import LfContactSelect from './LfContactSelect.vue'
import LfSelect from './LfSelect.vue'
import { basisLabel, commissionError, formatRate, monthOptions, parseRate } from '../commissions.js'
import { businessToday } from '../date.js'
import { financeApi } from '../services/api.js'

const props = defineProps({ plan: { type: Object, required: true } })
const emit = defineEmits(['close', 'saved'])
const w = inject('lfWorkspace')
const spaceId = Number(w.activeId.value)
const fields = ref([])
const who = ref('')
const contactWho = ref(0)
const product = ref('')
const basis = ref('received')
const rate = ref('')
const open = month => !props.plan.lastClosedMonth || month > props.plan.lastClosedMonth
const months = monthOptions(businessToday()).filter(item => open(item.value))
const starts = ref(months[0]?.value ?? '')
const busy = ref(false)
const error = ref('')
const byContact = computed(() => props.plan.fieldType === 'contact')
const bases = ['received', 'invoiced'].map(value => ({ value, label: basisLabel(value) }))
const people = computed(() => [{ value: '', label: t('librefinance', 'Every salesperson') },
  ...props.plan.options.map(value => ({ value, label: value }))])
const paid = value => props.plan.people.find(row => row.value === value)?.contactId ?? 0
const nameOf = value => value === null ? t('librefinance', 'Every salesperson')
  : byContact.value ? w.contacts.value.find(row => row.id === value)?.name ?? '#' + value : value
const monthLabel = value => monthOptions(value + '-01', 1)[0].label

async function send(method, path, data) {
  busy.value = true
  error.value = ''
  try {
    emit('saved', await financeApi('librefinance_invoicing', spaceId, '/commission-plan' + path, method, data))
    return true
  } catch (cause) {
    error.value = commissionError(cause)
    return false
  } finally {
    busy.value = false
  }
}
async function add() {
  const rateBps = parseRate(rate.value)
  if (rateBps === null) {
    error.value = t('librefinance', 'Enter a percentage from 0.01 to 100, with up to two decimal places.')
    return
  }
  const value = byContact.value ? contactWho.value || null : who.value || null
  if (await send('POST', '/rules', { basis: basis.value, rateBps, startsMonth: starts.value,
    value: value === null ? null : JSON.stringify(value), product: product.value.trim() || null })) {
    rate.value = ''
    product.value = ''
  }
}
onMounted(async () => {
  try {
    fields.value = (await financeApi('librefinance', spaceId, '/custom-fields/invoice')).fields
      .filter(field => field.active && ['select', 'contact'].includes(field.type)).map(field => ({ value: field.id, label: field.label }))
  } catch (cause) {
    error.value = commissionError(cause)
  }
})
</script>

<template>
  <NcDialog open size="large" content-classes="lf-finance-dialog-content" :name="t('librefinance', 'Rules and salespeople')" @update:open="emit('close')">
    <div class="lf-dialog-form">
    <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
    <LfSelect id="lf-commission-field" class="lf-field" :model-value="plan.fieldId ?? ''" :options="fields" :disabled="busy || !!plan.lastClosedMonth"
      :label="t('librefinance', 'Invoice field that says who sold')" @update:model-value="fieldId => send('PUT', '', { fieldId })" />
    <template v-if="plan.fieldId">
      <template v-if="plan.options.length">
        <h4>{{ t('librefinance', 'Who receives') }}</h4>
        <div class="lf-form-grid"><LfContactSelect v-for="(value, index) in plan.options" class="lf-field" :id="'lf-commission-person-' + index" :key="value" :model-value="paid(value)"
          :label="value" :disabled="busy" :none="t('librefinance', 'No contact')"
          @update:model-value="contactId => send('PUT', '/people', { value: JSON.stringify(value), contactId: contactId || null })" /></div>
      </template>
      <h4>{{ t('librefinance', 'Rules') }}</h4>
      <p class="lf-muted">{{ t('librefinance', 'The most specific rule wins. A rule counts by the month the invoice was issued, and closed months never change.') }}</p>
      <div v-if="plan.rules.length" class="lf-detail-table-scroll"><table class="lf-detail-table" data-testid="commission-rules">
        <thead><tr><th scope="col">{{ t('librefinance', 'Salesperson') }}</th><th scope="col">{{ t('librefinance', 'Item') }}</th><th scope="col">{{ t('librefinance', 'Rule') }}</th>
          <th scope="col">{{ t('librefinance', 'From') }}</th><th scope="col">{{ t('librefinance', 'Through') }}</th></tr></thead>
        <tbody><tr v-for="rule in plan.rules" :key="rule.id">
          <td>{{ nameOf(rule.value) }}</td><td>{{ rule.product || t('librefinance', 'Every item') }}</td>
          <td>{{ formatRate(rule.rateBps) }} {{ basisLabel(rule.basis) }}</td><td>{{ monthLabel(rule.startsMonth) }}</td>
          <td><template v-if="rule.endsMonth">{{ monthLabel(rule.endsMonth) }}</template>
            <NcButton v-else :disabled="busy" @click="send('POST', '/rules/' + rule.id + '/end', { endsMonth: businessToday().slice(0, 7) })">{{ t('librefinance', 'End this month') }}</NcButton></td>
        </tr></tbody>
      </table></div>
      <form class="lf-form-grid" @submit.prevent="add">
        <LfContactSelect v-if="byContact" class="lf-field" id="lf-commission-who" v-model="contactWho" :label="t('librefinance', 'Salesperson')" :none="t('librefinance', 'Every salesperson')" />
        <LfSelect v-else class="lf-field" id="lf-commission-who" v-model="who" :options="people" :label="t('librefinance', 'Salesperson')" />
        <NcTextField v-model="product" :label="t('librefinance', 'Item description (empty for every item)')" maxlength="255" />
        <NcTextField v-model="rate" :label="t('librefinance', 'Percentage')" inputmode="decimal" />
        <LfSelect class="lf-field" id="lf-commission-basis" v-model="basis" :options="bases" :label="t('librefinance', 'Calculated on')" />
        <LfSelect class="lf-field" id="lf-commission-starts" v-model="starts" :options="months" :label="t('librefinance', 'Invoices issued from')" />
        <NcButton variant="primary" type="submit" :disabled="busy || !starts">{{ t('librefinance', 'Add rule') }}</NcButton>
      </form>
    </template>
    </div>
    <template #actions><NcButton @click="emit('close')">{{ t('librefinance', 'Close') }}</NcButton></template>
  </NcDialog>
</template>
