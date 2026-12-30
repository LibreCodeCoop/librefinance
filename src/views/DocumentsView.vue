<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { inject, nextTick, provide, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import { mdiPlus } from '@mdi/js'
import LfPageHeader from '../components/LfPageHeader.vue'
import SupplierInvoicesDialog from '../components/SupplierInvoicesDialog.vue'
import InvoicesView from './InvoicesView.vue'
import { useUrlFilters } from '../composables/useUrlFilters.js'
import { oneOf } from '../urlFilters.js'

const w = inject('lfWorkspace')
const navigate = inject('lfNavigate', () => {})
const hint = inject('lfFinanceDirectionHint', ref('all'))
const newDetailed = inject('lfNewDetailed', ref(false))
// Filter and creation kind are independent: selecting a purchase in the list
// must not silently turn the next new document into a purchase.
const filterKind = ref(hint.value === 'payable' ? 'bill'
  : hint.value === 'receivable' ? 'invoice' : 'all')
const filterAvailable = ref(false)
const received = ref(false)
const listRound = ref(0)
provide('lfInvoiceFilter', filterKind)
// This page owns the invoice list filters kept in the URL.
provide('lfInvoiceUrlFilters', true)
useUrlFilters({ kind: { default: 'all', parse: oneOf(['all', 'invoice', 'bill']) } },
  { kind: filterKind })
provide('lfInvoiceFilterAvailable', filterAvailable)
provide('lfFlowContext', {
  newDetailed,
  showAccounts() { navigate('finance') },
})
watch(w.activeId, () => {
  filterKind.value = 'all'
  filterAvailable.value = false
  newDetailed.value = false
  received.value = false
})
async function start() {
  newDetailed.value = false
  await nextTick()
  newDetailed.value = true
}
</script>
<template>
  <div class="lf-view lf-documents-view">
    <LfPageHeader :title="t('librefinance', 'Invoices')" :eyebrow="t('librefinance', 'FINANCE')"
      :description="t('librefinance', 'To itemize products or services, record a sale or purchase here. Amounts receivable or payable automatically appear in Financial movements.')">
      <template #actions>
        <NcButton v-if="w.space.value?.currency === 'BRL'" variant="secondary" data-testid="supplier-invoices-open" @click="received = true">
          {{ t('librefinance', 'Invoices from suppliers') }}
        </NcButton>
        <NcButton v-if="w.writable.value" variant="primary" @click="start">
          <template #icon><NcIconSvgWrapper :path="mdiPlus" :size="20" /></template>
          {{ t('librefinance', 'New invoice') }}
        </NcButton>
      </template>
    </LfPageHeader>
    <InvoicesView :key="listRound" :embedded="true" />
    <SupplierInvoicesDialog v-if="received" @close="received = false" @billed="listRound++" />
  </div>
</template>
