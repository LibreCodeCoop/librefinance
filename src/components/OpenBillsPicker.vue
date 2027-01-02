<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { inject } from 'vue'
import { t } from '@nextcloud/l10n'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import LfSearchField from './LfSearchField.vue'
import LfSelect from './LfSelect.vue'
import { formatLedgerDate } from '../date.js'

const props = defineProps({
  // The result of useOpenBills().
  picker: { type: Object, required: true },
  incoming: { type: Boolean, default: false },
  disabled: { type: Boolean, default: false },
  // Why a bill was refused, by obligation id.
  refused: { type: Object, default: () => ({}) },
})
const w = inject('lfWorkspace')
const { loading, loadError, search, more, interruptSearch, applySearch, entryOf, shown, toggle, amountValid,
  counterId, counterChoices, asksCounter } = props.picker
</script>

<template>
  <LfSearchField :model-value="search" :disabled="disabled" :searching="loading"
    :label="t('librefinance', 'Search all open bills')" @typing="interruptSearch" @search="applySearch" />
  <NcNoteCard v-if="loadError" type="error" role="alert">{{ loadError }}</NcNoteCard>
  <NcLoadingIcon v-else-if="loading && !shown.length" :size="24" />
  <p v-else-if="!shown.length" class="lf-dialog-help" role="status">{{ t('librefinance', 'No open bill found.') }}</p>
  <ul v-if="shown.length" class="lf-open-bills" :aria-busy="loading">
    <li v-for="bill in shown" :key="bill.obligationId" :data-obligation-id="bill.obligationId">
      <NcCheckboxRadioSwitch type="checkbox" :model-value="Boolean(entryOf(bill))" :disabled="disabled"
        @update:model-value="on => toggle(bill, on)">
        <span class="lf-open-bill">
          <strong>{{ bill.description }}</strong>
          <small>{{ t('librefinance', 'Due on {date}', { date: formatLedgerDate(bill.date) }) }} · {{ w.money(Math.abs(bill.amountMinor)) }}</small>
        </span>
      </NcCheckboxRadioSwitch>
      <p v-if="refused[bill.obligationId]" class="lf-open-bill-refused">{{ refused[bill.obligationId] }}</p>
      <NcTextField v-if="entryOf(bill)" v-model="entryOf(bill).text" inputmode="decimal" :disabled="disabled"
        :label="t('librefinance', 'Amount')" :error="!amountValid(entryOf(bill))"
        :helper-text="amountValid(entryOf(bill)) ? '' : t('librefinance', 'Up to {amount}', { amount: w.money(Math.abs(bill.amountMinor)) }, { escape: false, sanitize: false })" />
    </li>
  </ul>
  <p v-if="more" class="lf-dialog-help">{{ t('librefinance', 'There are more open bills. Use the search to find them.') }}</p>
  <LfSelect v-if="asksCounter" id="lf-open-bills-counter" v-model="counterId"
    :label="incoming ? t('librefinance', 'Income account of bills without a category') : t('librefinance', 'Expense account of bills without a category')"
    :options="counterChoices" :disabled="disabled" />
</template>

<style scoped>
.lf-open-bills { display: grid; gap: 8px; margin: 0; padding: 0; list-style: none; max-height: 45vh; overflow-y: auto; }
.lf-open-bills li {
  display: grid; grid-template-columns: minmax(0, 1fr); gap: 6px; padding: 6px 12px;
  border: 1px solid var(--color-border); border-radius: var(--border-radius-large);
}
.lf-open-bill { display: grid; min-width: 0; overflow-wrap: anywhere; }
.lf-open-bill small { color: var(--color-text-maxcontrast); }
.lf-open-bill-refused { margin: 0; color: var(--color-error-text); font-weight: 600; }
</style>
