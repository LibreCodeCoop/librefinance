<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Where the income came from and where the money went: totals of the period by category.
import { computed } from 'vue'
import { getCanonicalLocale, t } from '@nextcloud/l10n'
import LfCategory from './LfCategory.vue'
import { categoryTotals } from '../categoryTotals.js'
import { formatGeneralLedgerAmount } from '../generalLedger.js'

const props = defineProps({
  rows: { type: Array, default: () => [] },
  currencies: { type: Array, default: () => [] },
})
const amount = (minor, currency) => formatGeneralLedgerAmount(String(minor), currency,
  props.currencies.find(entry => entry.currency === currency)?.currencyPrecision)
const share = percent => new Intl.NumberFormat(getCanonicalLocale(),
  { style: 'percent', minimumFractionDigits: 1, maximumFractionDigits: 1 }).format(Number(percent) / 100)
const sections = computed(() => [
  { key: 'income', title: t('librefinance', 'Income by category'), rows: categoryTotals(props.rows, 'incomeMinor') },
  { key: 'expense', title: t('librefinance', 'Expenses by category'), rows: categoryTotals(props.rows, 'expenseMinor') },
].filter(section => section.rows.length))
</script>

<template>
  <section v-for="section in sections" :key="section.key" class="lf-category-totals" :data-breakdown="section.key">
    <h3>{{ section.title }}</h3>
    <div class="lf-table-scroll"><table class="lf-data-table">
      <thead><tr>
        <th>{{ t('librefinance', 'Category') }}</th>
        <th class="lf-numeric">{{ t('librefinance', 'Amount') }}</th>
        <th class="lf-numeric">{{ t('librefinance', 'Share') }}</th>
      </tr></thead>
      <tbody><tr v-for="row in section.rows" :key="row.currency + row.categoryId">
        <td><LfCategory :category-id="row.categoryId || null" :empty="t('librefinance', 'No category')" /></td>
        <td class="lf-numeric">{{ amount(row.minor, row.currency) }}</td>
        <td class="lf-numeric lf-muted">{{ row.share === null ? '—' : share(row.share) }}</td>
      </tr></tbody>
    </table></div>
  </section>
</template>
