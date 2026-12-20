<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Screens of the optional cooperative production module. The module has no
// page of its own: it exposes a JSON API (librefinance_coop_production) that
// this core view calls through financeApi(); the PHP gate stays authoritative.
import { computed, inject, onBeforeUnmount, provide, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import LfPageHeader from '../components/LfPageHeader.vue'
import CoopRuns from '../components/coop/CoopRuns.vue'
import CoopHours from '../components/coop/CoopHours.vue'
import CoopMembers from '../components/coop/CoopMembers.vue'
import CoopOverrides from '../components/coop/CoopOverrides.vue'
import CoopSectorContacts from '../components/coop/CoopSectorContacts.vue'
import CoopClosingsImport from '../components/coop/CoopClosingsImport.vue'
import CoopSettings from '../components/coop/CoopSettings.vue'
import { coopProductionApi, coopRouting, isCompetence, previousCompetence } from '../services/coopProductionApi.js'

const w = inject('lfWorkspace')
const navigate = inject('lfNavigate', () => {})
const focusedInvoice = inject('lfFocusedInvoice', ref(null))
const directionHint = inject('lfFinanceDirectionHint', ref('all'))
const spaceId = Number(w.activeId.value)
// The module's capabilities say which optional app serves which screen. A
// module without them (or a failed read) keeps its own routes and every tab.
const routing = ref(coopRouting(null))
const ready = ref(false)
const api = coopProductionApi(spaceId, () => routing.value)
let alive = true
api.capabilities()
  .then(capabilities => { if (alive) routing.value = coopRouting(capabilities) })
  .catch(() => {})
  .finally(() => { if (alive) ready.value = true })
onBeforeUnmount(() => { alive = false })
const tabs = computed(() => [
  { id: 'runs', label: t('librefinance', 'Closings') },
  { id: 'hours', label: t('librefinance', 'Hours') },
  { id: 'members', label: t('librefinance', 'Cooperative members') },
  ...routing.value.revenueModel ? [
    { id: 'overrides', label: t('librefinance', 'Overrides') },
    { id: 'sectors', label: t('librefinance', 'Sector contacts') },
  ] : [],
  { id: 'closings', label: t('librefinance', 'Historical closings') },
  { id: 'settings', label: t('librefinance', 'Settings') },
])
const tab = ref('runs')
const competence = ref(previousCompetence())
const validCompetence = computed(() => isCompetence(competence.value) ? competence.value : '')

function contactName(id) {
  if (id === null || id === undefined) return '—'
  return w.contacts.value.find(c => Number(c.id) === Number(id))?.name || '#' + id
}
function categoryName(id) {
  if (id === null || id === undefined) return '—'
  const category = w.categoryRecords.value.find(c => Number(c.id) === Number(id))
  return category ? [category.code, category.name].filter(Boolean).join(' · ') : '#' + id
}
// Core documents open in the native documents screen, never by a URL.
function openDocument(document) {
  if (!document) return
  directionHint.value = document.kind === 'bill' ? 'payable' : 'receivable'
  focusedInvoice.value = { spaceId, id: Number(document.id), kind: document.kind }
  navigate('documents', { preserveDirection: true })
}
provide('lfCoop', { api, spaceId, routing, contactName, categoryName, money: w.money, openDocument })
</script>
<template>
  <div class="lf-view lf-coop">
    <LfPageHeader :title="t('librefinance', 'Cooperative production')"
      :eyebrow="t('librefinance', 'COOPERATIVE EXTENSION')"
      :description="t('librefinance', 'Monthly production of the members: worked hours, calculation memory, approval and publication of the withdrawals.')" />
    <div class="lf-coop-toolbar">
      <nav class="lf-coop-tabs" :aria-label="t('librefinance', 'Cooperative production sections')">
        <NcButton v-for="item in tabs" :key="item.id"
          :variant="tab === item.id ? 'primary' : 'tertiary'"
          :aria-current="tab === item.id ? 'page' : undefined"
          :data-testid="'coop-tab-' + item.id" @click="tab = item.id">
          {{ item.label }}
        </NcButton>
      </nav>
      <label v-if="['runs', 'hours', 'members'].includes(tab)" class="lf-coop-competence">
        <span>{{ t('librefinance', 'Worked month') }}</span>
        <input v-model="competence" type="month" required data-testid="coop-competence">
      </label>
    </div>
    <p v-if="!ready" class="lf-muted" role="status">{{ t('librefinance', 'Loading…') }}</p>
    <CoopRuns v-else-if="tab === 'runs'" :competence="validCompetence" />
    <CoopHours v-else-if="tab === 'hours'" :competence="validCompetence" />
    <CoopMembers v-else-if="tab === 'members'" :competence="validCompetence" />
    <CoopOverrides v-else-if="tab === 'overrides'" />
    <CoopSectorContacts v-else-if="tab === 'sectors'" />
    <CoopClosingsImport v-else-if="tab === 'closings'" />
    <CoopSettings v-else />
  </div>
</template>
<style scoped>
.lf-coop-toolbar { display: flex; flex-wrap: wrap; gap: 12px; align-items: end; justify-content: space-between; margin-bottom: 12px; }
.lf-coop-tabs { display: flex; flex-wrap: wrap; gap: 4px; }
.lf-coop-competence { display: flex; flex-direction: column; gap: 4px; font-weight: 600; }
@media print {
  .lf-coop-toolbar, .lf-coop :deep(.lf-page-header) { display: none; }
}
</style>
