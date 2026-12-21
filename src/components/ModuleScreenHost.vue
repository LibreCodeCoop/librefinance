<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Hosts one screen of a module app (moduleScreens.js): gives it an element and
// a frozen context of plain values, and unmounts it when the screen or the
// workspace changes (the shell remounts this host by key). The context only
// calls the module's own API and the core API through financeApi(), with the
// selected workspace and financial context; the PHP gates stay authoritative.
import { inject, onBeforeUnmount, onMounted, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { financeApi, financeError } from '../services/api.js'
import { businessToday, formatInstant, formatLedgerDate } from '../date.js'
import { formatLedgerMoney } from '../money.js'

const props = defineProps({
  screen: { type: Object, required: true },
})

const w = inject('lfWorkspace')
const navigate = inject('lfNavigate', () => {})
const paymentBatchFocus = inject('lfPaymentBatchFocus', ref(0))
const host = ref(null)
const failed = ref(false)
let unmount = null

function context() {
  const spaceId = Number(w.activeId.value)
  const space = w.space.value
  return Object.freeze({
    spaceId,
    space: Object.freeze({ id: spaceId, name: String(space?.name ?? ''), kind: String(space?.kind ?? ''), role: String(space?.role ?? '') }),
    manager: w.manager.value === true,
    writable: w.writable.value === true,
    companies: Object.freeze((w.companies.value || []).map(c => Object.freeze({ ...c }))),
    // The module's own routes, under /apps/<module>/api/spaces/{spaceId}.
    request: (route, method = 'GET', data) => financeApi(props.screen.module, spaceId, route, method, data),
    // Core routes, under /apps/librefinance/api/spaces/{spaceId}.
    coreRequest: (route, method = 'GET', data) => financeApi('librefinance', spaceId, route, method, data),
    // Routes of another module app the screen declared in `apps` (a connector).
    appRequest: (app, route, method = 'GET', data) => {
      if (!props.screen.apps.includes(app)) throw new Error('LibreFinance: app not declared by the screen')
      return financeApi(app, spaceId, route, method, data)
    },
    errorMessage: financeError,
    // Opens another screen; `payments` can open a draft payment batch the module prepared.
    navigate: (id, params = {}) => {
      const batch = Number(params?.paymentBatch)
      if (String(id) === 'payments' && Number.isSafeInteger(batch) && batch > 0) paymentBatchFocus.value = batch
      navigate(String(id))
    },
    businessToday: () => businessToday(),
    formatMoney: (minor, currency = 'BRL') => formatLedgerMoney(minor, currency),
    formatDate: value => formatLedgerDate(value),
    formatInstant: seconds => formatInstant(seconds),
  })
}

onMounted(() => {
  try {
    const result = props.screen.mount(host.value, context())
    unmount = typeof result === 'function' ? result : null
  } catch (cause) {
    console.error('LibreFinance: module screen failed', props.screen.id, cause)
    failed.value = true
  }
})
onBeforeUnmount(() => {
  try {
    unmount?.()
  } catch (cause) {
    console.error('LibreFinance: module screen did not unmount', props.screen.id, cause)
  }
})
</script>
<template>
  <div class="lf-module-screen" :data-testid="'module-screen-' + screen.id">
    <NcNoteCard v-if="failed" type="error" role="alert">{{ t('librefinance', 'This screen of an installed feature could not be opened. Ask the administrator to update it.') }}</NcNoteCard>
    <div ref="host" />
  </div>
</template>
