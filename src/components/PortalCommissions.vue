<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// The own commissions of the granted contact. Nothing is shown to a contact that never sold.
import { ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import CommissionLines from './CommissionLines.vue'
import LfSelect from './LfSelect.vue'
import { monthOptions } from '../commissions.js'
import { businessToday } from '../date.js'
import { formatLedgerMoney } from '../money.js'

const props = defineProps({ grant: { type: Object, required: true } })
const months = monthOptions(businessToday())
const month = ref(months[0].value)
const result = ref(null)
const shown = ref(false)
const problem = ref(false)
let sequence = 0
const money = minor => formatLedgerMoney(minor, result.value.currency, undefined, result.value.currencyPrecision)

async function read(value) {
  const { data } = await axios.get(generateUrl('/apps/librefinance/api/portal/spaces/{spaceId}/contacts/{contactId}/commissions',
    { spaceId: props.grant.spaceId, contactId: props.grant.contactId }), { params: { month: value } })
  return data
}
async function load(first = false) {
  const request = ++sequence
  problem.value = false
  try {
    let data = await read(month.value)
    // A new month may have no sale yet: start with the last one instead.
    if (first && !data.people.length) {
      const last = await read(months[1].value)
      if (request === sequence && last.people.length) {
        data = last
        month.value = months[1].value
      }
    }
    if (request !== sequence) return
    result.value = data
    shown.value = shown.value || data.people.length > 0
  } catch {
    if (request === sequence) problem.value = true
  }
}
watch(() => props.grant.spaceId + ':' + props.grant.contactId, () => {
  shown.value = false
  result.value = null
  month.value = months[0].value
  load(true)
}, { immediate: true })
function choose(value) {
  month.value = value
  load()
}
</script>

<template>
  <section v-if="shown" class="lf-surface" data-testid="portal-commissions">
    <h3>{{ t('librefinance', 'My commissions') }}</h3>
    <NcNoteCard v-if="problem" type="error">{{ t('librefinance', 'The commissions could not be loaded.') }}</NcNoteCard>
    <LfSelect id="lf-portal-commission-month" :model-value="month" :options="months" :label="t('librefinance', 'Month')"
      @update:model-value="choose" />
    <p v-if="!result.people.length" class="lf-muted">{{ t('librefinance', 'No commission in this month.') }}</p>
    <template v-for="person in result.people" :key="String(person.value)">
      <p><strong>{{ money(person.carryInMinor + person.linesMinor) }}</strong>
        <span class="lf-muted"> · {{ person.status === 'closed' ? t('librefinance', 'Closed') : t('librefinance', 'Estimate until the month is closed') }}</span></p>
      <CommissionLines :person="person" :money="money" />
    </template>
  </section>
</template>
