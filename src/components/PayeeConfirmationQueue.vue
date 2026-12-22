<!-- SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
// Payment details cooperative members sent through the portal, waiting for the finance team's confirmation.
import { inject, onMounted, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import LfContactName from './LfContactName.vue'
import { financeApi, financeError } from '../services/api.js'
import { formatLedgerDate } from '../date.js'
import { REJECTION_REASON_MAX, rejectionReason } from '../payeeDestinations.js'

const w = inject('lfWorkspace')
const items = ref([])
const canManage = ref(false)
const allowed = ref(true)
const busy = ref(false)
const problem = ref('')
const notice = ref('')
const rejecting = ref(0)
const reason = ref('')
let sequence = 0

const methodLabels = {
  pix_key: t('librefinance', 'Pix key'),
  pix_account: t('librefinance', 'Pix to bank account'),
  ted: t('librefinance', 'TED bank transfer'),
  internal: t('librefinance', 'Transfer within the same bank'),
}
const localDay = seconds => {
  const date = new Date(seconds * 1000)
  return date.getFullYear() + '-' + String(date.getMonth() + 1).padStart(2, '0') + '-' + String(date.getDate()).padStart(2, '0')
}
const shown = d => d.pixKey || (d.account ? (d.bankCode || d.ispb || '') + ' ag ' + d.branch + ' cc ' + d.account
  + (d.accountDigit ? '-' + d.accountDigit : '') : d.masked)

async function load() {
  const token = ++sequence
  problem.value = ''
  try {
    const r = await financeApi('librefinance', Number(w.activeId.value), '/payment-destinations/pending')
    if (token !== sequence) return
    allowed.value = true
    items.value = r.destinations
    canManage.value = r.canManage
  } catch (e) {
    if (token !== sequence) return
    items.value = []
    // Without permission to see payee data the queue is simply not shown.
    allowed.value = e?.response?.status !== 403
    if (allowed.value) problem.value = financeError(e)
  }
}
onMounted(load)
watch(() => w.activeId.value, load)

async function act(item, action) {
  if (busy.value) return
  const d = item.destination
  const path = '/contacts/' + Number(d.contactId) + '/payment-destinations/' + Number(d.id) + '/' + action
  let body
  if (action === 'reject') {
    const text = rejectionReason(reason.value)
    if (!text) {
      problem.value = t('librefinance', 'Say why the payment details are rejected (up to 255 characters).')
      return
    }
    body = { reason: text }
  }
  busy.value = true
  problem.value = ''
  notice.value = ''
  try {
    await financeApi('librefinance', Number(w.activeId.value), path, 'POST', body)
    notice.value = action === 'confirm'
      ? t('librefinance', 'Payment details confirmed. They can now be used for payments.')
      : t('librefinance', 'Payment details rejected.')
    rejecting.value = 0
    reason.value = ''
    await load()
  } catch (e) {
    problem.value = financeError(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <section v-if="allowed" class="lf-payee-queue">
    <div class="lf-section-heading">
      <h2>{{ t('librefinance', 'Payment details waiting for confirmation') }}</h2>
      <p>{{ t('librefinance', 'Pix keys and bank accounts cooperative members sent through the portal. They are never used for payments before someone confirms them; check them with the member or the bank first.') }}</p>
    </div>
    <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
    <NcNoteCard v-if="notice" type="success" role="status">{{ notice }}</NcNoteCard>
    <table v-if="items.length" class="lf-table">
      <thead>
        <tr>
          <th>{{ t('librefinance', 'Contact') }}</th>
          <th>{{ t('librefinance', 'Method') }}</th>
          <th>{{ t('librefinance', 'Destination') }}</th>
          <th>{{ t('librefinance', 'Holder') }}</th>
          <th>{{ t('librefinance', 'Date') }}</th>
          <th v-if="canManage"><span class="hidden-visually">{{ t('librefinance', 'Actions') }}</span></th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="item in items" :key="item.destination.id">
          <td><LfContactName :id="item.destination.contactId" :name="item.contactName" /></td>
          <td>{{ methodLabels[item.destination.method] || item.destination.method }}</td>
          <td class="lf-code">{{ shown(item.destination) }}</td>
          <td>{{ item.destination.holderName || '—' }}<span v-if="item.destination.holderTaxId" class="lf-muted"> · {{ item.destination.holderTaxId }}</span></td>
          <td>{{ formatLedgerDate(localDay(item.destination.createdAt)) }}</td>
          <td v-if="canManage">
            <template v-if="rejecting === item.destination.id">
              <NcTextField v-model="reason" :label="t('librefinance', 'Reason')" :maxlength="REJECTION_REASON_MAX" />
              <NcButton variant="error" :disabled="busy" @click="act(item, 'reject')">{{ t('librefinance', 'Reject') }}</NcButton>
              <NcButton variant="tertiary" @click="rejecting = 0">{{ t('librefinance', 'Cancel') }}</NcButton>
            </template>
            <template v-else>
              <NcButton variant="primary" :disabled="busy" @click="act(item, 'confirm')">{{ t('librefinance', 'Confirm') }}</NcButton>
              <NcButton variant="tertiary" :disabled="busy" @click="rejecting = item.destination.id; reason = ''">{{ t('librefinance', 'Reject') }}</NcButton>
            </template>
          </td>
        </tr>
      </tbody>
    </table>
    <p v-else class="lf-muted">{{ t('librefinance', 'No payment details waiting for confirmation.') }}</p>
  </section>
</template>

<style scoped>
.lf-payee-queue { display: flex; flex-direction: column; gap: calc(var(--default-grid-baseline) * 3); }
</style>
