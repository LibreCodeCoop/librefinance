<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// What a draft purchase does to the approved budget, before someone confirms it. It informs and never blocks.
import { inject, onBeforeUnmount, ref, watch } from 'vue'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { budgetEffectText } from '../budgets.js'
import { financeApi } from '../services/api.js'

const props = defineProps({ invoice: { type: Object, required: true } })
const w = inject('lfWorkspace')
const effect = ref(null)
let request = 0
onBeforeUnmount(() => { request++ })
watch(() => [props.invoice.id, props.invoice.version], async () => {
  const mine = ++request
  effect.value = null
  try {
    const answer = await financeApi('librefinance_reports', Number(w.activeId.value), '/budgets/bill-effect/' + Number(props.invoice.id))
    if (mine === request) effect.value = answer.effect
  } catch {
    // Without reports, or without permission to read them, confirming works as before.
  }
}, { immediate: true })
</script>

<template>
  <NcNoteCard v-if="effect && effect.state !== 'no_budget'" data-testid="invoice-budget"
    :type="effect.state === 'ok' ? 'info' : 'warning'" role="status">
    {{ budgetEffectText(effect, amount => w.money(amount, { currency: effect.currency })) }}
  </NcNoteCard>
</template>
