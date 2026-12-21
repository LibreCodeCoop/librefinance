<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// CBS DARF of the Brazilian accounting module: asks the Receita for the guide
// of a period and shows its Pix code, bar code, PDF link, deadline and amounts.
// Paying it stays with the finance team. Hidden when the module is older.
import { onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { formatLedgerDate } from '../date.js'
import { formatLedgerMoney } from '../money.js'
import { brAccountingError, cbsStatusLabel, darfOpen, parseCents, previousMonth } from '../services/brAccountingApi.js'

const props = defineProps({
  api: { type: Object, required: true },
  company: { type: Object, required: true },
  canConfigure: { type: Boolean, default: false },
  ready: { type: Boolean, default: false },
  today: { type: String, required: true },
})

const available = ref(true)
const darfs = ref([])
const period = ref(previousMonth(props.today))
const amount = ref('')
const busy = ref(false)
const error = ref('')
const success = ref('')
let alive = true
let generation = 0
onBeforeUnmount(() => { alive = false })

const money = minor => minor === null ? '' : formatLedgerMoney(minor, 'BRL')
const when = seconds => new Date(seconds * 1000).toLocaleString()

async function load() {
  const current = ++generation
  error.value = ''
  busy.value = true
  try {
    const list = await props.api.darfs(props.company)
    if (!alive || current !== generation) return
    available.value = true
    darfs.value = list.darfs.slice(0, 24)
  } catch (cause) {
    if (!alive || current !== generation) return
    if ([403, 404].includes(Number(cause?.response?.status))) available.value = false
    else error.value = brAccountingError(cause)
  } finally {
    if (alive && current === generation) busy.value = false
  }
}
watch(() => props.company.id, load, { immediate: true })

async function run(work, message) {
  busy.value = true
  error.value = ''
  success.value = ''
  try {
    await work()
    if (!alive) return
    success.value = message
    await load()
  } catch (cause) {
    if (alive) error.value = brAccountingError(cause)
  } finally {
    if (alive) busy.value = false
  }
}
function request() {
  let cents
  try {
    cents = parseCents(amount.value)
  } catch {
    error.value = brAccountingError({ response: { data: { error: 'invalid_amount' } } })
    return
  }
  run(() => props.api.darfRequest(props.company, period.value, cents),
    t('librefinance', 'DARF requested from the Receita Federal. It is read automatically when it is ready.'))
}
function refresh(darf) {
  run(() => props.api.darfRefresh(props.company, darf.id), t('librefinance', 'Request checked.'))
}
async function copy(text) {
  try {
    await navigator.clipboard.writeText(text)
    success.value = t('librefinance', 'Copied.')
  } catch {
    error.value = t('librefinance', 'Could not copy. Select the text and copy it.')
  }
}
</script>
<template>
  <section v-if="available" class="lf-surface" data-testid="br-darf">
    <h2>{{ t('librefinance', 'CBS DARF') }}</h2>
    <p class="lf-muted">{{ t('librefinance', 'The Receita Federal issues the DARF of the CBS balance of a period. Paying it is up to the finance team.') }}</p>
    <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
    <NcNoteCard v-if="success" type="success" role="status">{{ success }}</NcNoteCard>
    <form v-if="canConfigure" class="lf-br-period" data-testid="br-darf-form" @submit.prevent="request">
      <NcTextField v-model="period" :label="t('librefinance', 'Period (YYYY-MM)')" inputmode="numeric" />
      <NcTextField v-model="amount" :label="t('librefinance', 'Partial amount in reais (leave empty for the whole balance)')" inputmode="decimal" />
      <NcButton type="submit" variant="secondary" :disabled="busy || !ready">{{ t('librefinance', 'Ask for the DARF') }}</NcButton>
    </form>
    <p v-if="!darfs.length" class="lf-muted">{{ t('librefinance', 'No DARF requested yet.') }}</p>
    <article v-for="darf in darfs" :key="darf.id" class="lf-br-darf" :data-testid="'br-darf-' + darf.id">
      <h3>{{ darf.period }} · {{ cbsStatusLabel(darf.status) }}</h3>
      <p class="lf-muted">{{ t('librefinance', 'Requested at {when}', { when: when(darf.requestedAt) }, { escape: false }) }}{{ darf.partialAmount ? ' · ' + t('librefinance', 'partial: {amount}', { amount: money(darf.partialAmount) }, { escape: false }) : '' }}</p>
      <NcButton v-if="darfOpen(darf) && canConfigure" variant="tertiary" :disabled="busy" @click="refresh(darf)">{{ t('librefinance', 'Check now') }}</NcButton>
      <template v-if="darf.generated">
        <p>{{ t('librefinance', 'Due date') }}: {{ formatLedgerDate(darf.dueDate) }} · {{ t('librefinance', 'Total') }}: <strong>{{ money(darf.total) }}</strong>
          ({{ t('librefinance', 'principal {principal}, fine {fine}, interest {interest}', { principal: money(darf.principal), fine: money(darf.fine), interest: money(darf.interest) }, { escape: false }) }})</p>
        <p v-if="darf.pixCode">{{ t('librefinance', 'Pix code') }}: <code class="lf-br-code">{{ darf.pixCode }}</code>
          <NcButton variant="tertiary" @click="copy(darf.pixCode)">{{ t('librefinance', 'Copy') }}</NcButton></p>
        <p v-if="darf.barcode">{{ t('librefinance', 'Bar code') }}: <code class="lf-br-code">{{ darf.barcode }}</code>
          <NcButton variant="tertiary" @click="copy(darf.barcode)">{{ t('librefinance', 'Copy') }}</NcButton></p>
        <p v-if="darf.pdfUrl"><a :href="darf.pdfUrl" target="_blank" rel="noopener noreferrer">{{ t('librefinance', 'Open the DARF PDF') }}</a></p>
      </template>
      <p v-else-if="darf.message || darf.errorCode" class="lf-muted">{{ darf.message || brAccountingError({ response: { data: { error: darf.errorCode } } }) }}</p>
    </article>
  </section>
</template>
<style scoped>
.lf-br-period { display: flex; flex-wrap: wrap; align-items: end; gap: 8px; }
.lf-br-darf { border-top: 1px solid var(--color-border); padding: 8px 0; }
.lf-br-code { word-break: break-all; }
</style>
