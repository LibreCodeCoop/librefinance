<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { inject, nextTick, onMounted, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import LfSelect from './LfSelect.vue'
import { financeApi, financeError } from '../services/api.js'
import { receiptBlocks } from '../receipt.js'
import { printThermal, renderThermal } from '../thermalPrint.js'

const props = defineProps({ journalId: { type: Number, required: true } })
const emit = defineEmits(['close'])
const w = inject('lfWorkspace')
const spaceId = Number(w.activeId.value)
const route = '/journals/' + props.journalId + '/receipt'
const receipt = ref(null)
const layout = ref(null)
const frame = ref(null)
const height = ref(200)
const busy = ref(false)
const error = ref('')
const papers = [58, 80].map(value => ({ value, label: value + ' mm' }))
const documents = [
  { value: 'hidden', label: t('librefinance', 'Do not print') },
  { value: 'short', label: t('librefinance', 'Print only the last four characters') },
]

async function run(work) {
  if (busy.value) return
  busy.value = true
  error.value = ''
  try {
    await work()
  } catch (cause) {
    error.value = cause?.response?.data?.error === 'receipt_not_payment'
      ? t('librefinance', 'There is no receipt for this entry: it is a transfer, a reversal or not a payment.') : financeError(cause)
  } finally {
    busy.value = false
  }
}
async function draw(copy) {
  await nextTick()
  const { issuer } = receipt.value
  const logoUrl = issuer.logoCompanyId
    ? generateUrl('/apps/librefinance/api/spaces/' + spaceId + '/companies/' + issuer.logoCompanyId + '/logo') : ''
  const main = renderThermal(frame.value.contentDocument, { paperMm: receipt.value.layout.paperMm,
    title: t('librefinance', 'Payment receipt'), blocks: receiptBlocks(receipt.value, { copy, money: w.money, logoUrl }) })
  height.value = Math.ceil(main.getBoundingClientRect().height) + 90
}
const load = () => run(async () => {
  receipt.value = await financeApi('librefinance', spaceId, route)
  layout.value = { ...receipt.value.layout, footer: receipt.value.layout.footer || '' }
  await draw(receipt.value.prints > 0)
})
const print = () => run(async () => {
  // The payment may have been reversed while this window was open.
  receipt.value = await financeApi('librefinance', spaceId, route)
  const { copy } = await financeApi('librefinance', spaceId, route + '/prints', 'POST', {})
  await draw(copy)
  await printThermal(frame.value, receipt.value.layout.paperMm)
  receipt.value = { ...receipt.value, prints: receipt.value.prints + 1 }
  await draw(true)
})
const saveLayout = () => run(async () => {
  const saved = await financeApi('librefinance', spaceId, '/receipt-layout', 'PUT',
    { ...layout.value, footer: layout.value.footer.trim() || null })
  receipt.value = await financeApi('librefinance', spaceId, route)
  layout.value = { ...saved, footer: saved.footer || '' }
  await draw(receipt.value.prints > 0)
})
onMounted(load)
</script>

<template>
  <NcDialog open size="normal" content-classes="lf-finance-dialog-content" :name="t('librefinance', 'Payment receipt')"
    @update:open="!$event && emit('close')">
    <div class="lf-dialog-form" data-testid="payment-receipt">
      <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
      <NcLoadingIcon v-if="!receipt && busy" :size="28" />
      <template v-if="receipt">
        <iframe ref="frame" class="lf-receipt-frame" :title="t('librefinance', 'Receipt as it will be printed')"
          :style="{ width: receipt.layout.paperMm + 'mm', height: height + 'px' }" />
        <p v-if="receipt.prints" class="lf-muted">{{ t('librefinance', 'This receipt was already printed. It will say that it is a copy.') }}</p>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="emit('close')">{{ t('librefinance', 'Close') }}</NcButton>
          <NcButton variant="primary" :disabled="busy" @click="print">{{ t('librefinance', 'Print') }}</NcButton>
        </div>
        <details v-if="w.manager.value && layout">
          <summary>{{ t('librefinance', 'Receipt settings of this workspace') }}</summary>
          <form class="lf-dialog-form" @submit.prevent="saveLayout">
            <div class="lf-form-grid">
              <LfSelect id="lf-receipt-paper" v-model="layout.paperMm" :options="papers" :label="t('librefinance', 'Paper width')" :disabled="busy" />
              <LfSelect id="lf-receipt-document" v-model="layout.customerDocument" :options="documents" :label="t('librefinance', 'Customer document')" :disabled="busy" />
            </div>
            <NcTextField v-model="layout.footer" maxlength="200" :label="t('librefinance', 'Closing message')" :disabled="busy" />
            <NcCheckboxRadioSwitch v-model="layout.showLogo" type="switch" :disabled="busy">{{ t('librefinance', 'Print the logo of the company') }}</NcCheckboxRadioSwitch>
            <div class="lf-form-actions">
              <NcButton type="submit" variant="secondary" :disabled="busy">{{ t('librefinance', 'Save settings') }}</NcButton>
            </div>
          </form>
        </details>
      </template>
    </div>
  </NcDialog>
</template>
