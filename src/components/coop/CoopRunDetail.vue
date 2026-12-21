<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Calculation memory of one run (legacy "Memória de cálculo", "Produção por
// cooperado" and "Entradas e saídas"): blockers and warnings, indicators with
// their formulas, members, input lines counted or excluded and publications.
import { computed, inject, onBeforeUnmount, onMounted, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import LfCategory from '../LfCategory.vue'
import {
  coopProductionError, downloadText, formatSeconds, groupRunLines, lineDocument, runMembersCsv,
} from '../../services/coopProductionApi.js'
import {
  indicatorLabel, indicatorValue, lineKindLabel, memberFields, reasonLabel, statusClass, statusLabel,
} from './coopLabels.js'

const props = defineProps({ runId: { type: Number, required: true } })
const emit = defineEmits(['close', 'statement'])
const { api, contactName, money, openDocument } = inject('lfCoop')
const detail = ref(null)
const publications = ref([])
const members = ref({})
const error = ref('')
const busy = ref(true)
let alive = true
const fields = memberFields()
const columns = ['productionCents', 'frraCents', 'allowanceCents', 'grossCents', 'inssCents', 'irpfCents',
  'capitalCents', 'discountsCents', 'netCents']
const groups = computed(() => groupRunLines(detail.value?.lines))
const run = computed(() => detail.value?.run)

function memberName(memberId) {
  const contactId = members.value[memberId]
  return contactId ? contactName(contactId) : '#' + memberId
}
function amount(value) {
  return value === null || value === undefined ? '—' : money(value)
}
function lineFacts(line) {
  const d = line.detail || {}
  const facts = []
  if (d.bookedOn) facts.push(d.bookedOn)
  if (d.fixedDiscountPercent) facts.push(t('librefinance', 'fixed discount {percent} %', { percent: d.fixedDiscountPercent }))
  if (d.discountPercent) facts.push(t('librefinance', 'discount {percent} %', { percent: d.discountPercent }))
  if (Number.isSafeInteger(d.allocatedCostCents) && d.allocatedCostCents !== 0) facts.push(t('librefinance', 'cost {amount}', { amount: money(d.allocatedCostCents) }))
  if (Number.isSafeInteger(d.baseCents)) facts.push(t('librefinance', 'base {amount}', { amount: money(d.baseCents) }))
  if (Number.isSafeInteger(d.seconds)) facts.push(formatSeconds(d.seconds))
  if (d.weight) facts.push(t('librefinance', 'weight {weight}', { weight: d.weight }))
  if (Number.isSafeInteger(d.contractedSeconds)) facts.push(t('librefinance', 'contracted {hours}', { hours: formatSeconds(d.contractedSeconds) }))
  if (d.reason) facts.push(reasonLabel(d.reason))
  return facts.join(' · ')
}
async function load() {
  busy.value = true
  error.value = ''
  try {
    const [result, pubs, list] = await Promise.all([
      api.run(props.runId), api.publications(props.runId), api.members(),
    ])
    if (!alive) return
    detail.value = result
    publications.value = pubs.publications
    members.value = Object.fromEntries(list.members.map(entry => [entry.member.id, entry.member.contactId]))
  } catch (cause) {
    if (alive) error.value = coopProductionError(cause)
  } finally {
    if (alive) busy.value = false
  }
}
function exportMembers() {
  downloadText(runMembersCsv(run.value, detail.value.members, memberName),
    'producao-' + run.value.competence + '-run' + run.value.id + '.csv')
}
onMounted(load)
onBeforeUnmount(() => { alive = false })
</script>
<template>
  <div data-testid="coop-run-detail">
    <div class="lf-form-actions lf-coop-noprint">
      <NcButton variant="tertiary" @click="emit('close')">{{ t('librefinance', 'Back to runs') }}</NcButton>
      <NcButton v-if="detail?.members.length" @click="exportMembers">{{ t('librefinance', 'Export CSV') }}</NcButton>
    </div>
    <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
    <NcLoadingIcon v-if="busy" :size="32" />
    <template v-if="run">
      <section class="lf-surface">
        <div class="lf-section-heading">
          <h2>{{ t('librefinance', 'Calculation memory of run #{id}', { id: run.id }) }}</h2>
          <span :class="statusClass(run.status)">{{ statusLabel(run.status) }}</span>
        </div>
        <dl class="lf-detail-list">
          <dt>{{ t('librefinance', 'Worked month') }}</dt><dd>{{ run.competence }}</dd>
          <dt>{{ t('librefinance', 'Revenue month') }}</dt><dd>{{ run.revenueCompetence }}</dd>
          <dt>{{ t('librefinance', 'Source') }}</dt>
          <dd>{{ run.source === 'imported' ? t('librefinance', 'Imported') + ' · ' + (run.importSource || '') + ' · ' + (run.externalKey || '') : t('librefinance', 'Calculated') }}</dd>
          <dt>{{ t('librefinance', 'Kernel version') }}</dt><dd class="lf-code">{{ run.kernelVersion }}</dd>
          <dt>{{ t('librefinance', 'Input hash') }}</dt><dd class="lf-code">{{ run.inputHash.slice(0, 16) }}</dd>
          <dt>{{ t('librefinance', 'Calculated by') }}</dt><dd>{{ run.createdBy }}</dd>
          <template v-if="run.approvedBy"><dt>{{ t('librefinance', 'Approved by') }}</dt><dd>{{ run.approvedBy }}</dd></template>
          <template v-if="run.supersededBy"><dt>{{ t('librefinance', 'Superseded by run') }}</dt><dd>#{{ run.supersededBy }}</dd></template>
        </dl>
        <NcNoteCard v-if="run.blockers.length" type="error">
          <p><strong>{{ t('librefinance', 'The competence could not be calculated:') }}</strong></p>
          <ul><li v-for="(b, i) in run.blockers" :key="'b' + i"><span class="lf-code">{{ b.code }}</span>
            <span v-if="b.reference"> — {{ b.reference }}</span><span v-if="b.message"> — {{ b.message }}</span></li></ul>
        </NcNoteCard>
        <NcNoteCard v-if="run.warnings.length" type="warning">
          <ul><li v-for="(w, i) in run.warnings" :key="'w' + i"><span class="lf-code">{{ w.code }}</span>
            <span v-if="w.reference"> — {{ w.reference }}</span></li></ul>
        </NcNoteCard>
      </section>

      <section v-if="detail.indicators.length" class="lf-surface">
        <h2>{{ t('librefinance', 'Indicators') }}</h2>
        <div class="lf-table-scroll"><table class="lf-data-table">
          <thead><tr><th>{{ t('librefinance', 'Indicator') }}</th><th class="lf-numeric">{{ t('librefinance', 'Value') }}</th>
            <th>{{ t('librefinance', 'Formula') }}</th></tr></thead>
          <tbody><tr v-for="ind in detail.indicators" :key="ind.key">
            <td><strong>{{ indicatorLabel(ind.key) }}</strong> <span class="lf-code lf-muted">{{ ind.key }}</span></td>
            <td class="lf-numeric">{{ indicatorValue(ind, money, formatSeconds) }}</td>
            <td class="lf-code">{{ ind.formula || '—' }}</td>
          </tr></tbody>
        </table></div>
      </section>

      <section v-if="detail.members.length" class="lf-surface">
        <h2>{{ t('librefinance', 'Production per member') }}</h2>
        <div class="lf-table-scroll"><table class="lf-data-table">
          <thead><tr><th>{{ t('librefinance', 'Cooperative member') }}</th><th class="lf-numeric">{{ t('librefinance', 'Hours') }}</th>
            <th v-for="key in columns" :key="key" class="lf-numeric">{{ fields[key] }}</th><th /></tr></thead>
          <tbody><tr v-for="m in detail.members" :key="m.memberId">
            <td><strong>{{ memberName(m.memberId) }}</strong><br><span class="lf-code lf-muted">{{ m.taxId }}</span></td>
            <td class="lf-numeric">{{ formatSeconds(m.seconds) }}</td>
            <td v-for="key in columns" :key="key" class="lf-numeric">{{ amount(m[key]) }}</td>
            <td><NcButton variant="tertiary" @click="emit('statement', m.memberId)">{{ t('librefinance', 'Statement') }}</NcButton></td>
          </tr></tbody>
        </table></div>
      </section>

      <section class="lf-surface">
        <h2>{{ t('librefinance', 'Inputs read from LibreFinance') }}</h2>
        <p class="lf-muted">{{ t('librefinance', 'Every entry of the revenue month, counted or excluded with its reason.') }}</p>
        <details v-for="group in groups" :key="group.kind" class="lf-coop-lines" :open="group.kind !== 'work'">
          <summary><strong>{{ lineKindLabel(group.kind) }}</strong> · {{ group.lines.length }} · {{ money(group.totalCents) }}</summary>
          <div class="lf-table-scroll"><table class="lf-data-table">
            <thead><tr><th>#</th><th>{{ t('librefinance', 'Entry') }}</th><th>{{ t('librefinance', 'Customer or contact') }}</th>
              <th>{{ t('librefinance', 'Category') }}</th><th>{{ t('librefinance', 'Details') }}</th>
              <th class="lf-numeric">{{ t('librefinance', 'Amount') }}</th></tr></thead>
            <tbody><tr v-for="line in group.lines" :key="line.lineNo">
              <td class="lf-code">{{ line.lineNo }}</td>
              <td>
                <NcButton v-if="lineDocument(line)" variant="tertiary" @click="openDocument(lineDocument(line))">
                  {{ t('librefinance', 'Document #{id}', { id: line.documentId }) }}
                </NcButton>
                <span v-else class="lf-code">{{ line.key }}</span>
                <span v-if="line.memberId" class="lf-muted"> · {{ memberName(line.memberId) }}</span>
              </td>
              <td>{{ line.contactId ? contactName(line.contactId) : '—' }}</td>
              <td><LfCategory :category-id="line.categoryId" /></td>
              <td>{{ lineFacts(line) }}</td>
              <td class="lf-numeric">{{ money(line.amountCents) }}</td>
            </tr></tbody>
          </table></div>
        </details>
      </section>

      <section v-if="publications.length" class="lf-surface">
        <h2>{{ t('librefinance', 'Publications') }}</h2>
        <div v-for="p in publications" :key="p.id">
          <h3>{{ t('librefinance', 'Revision {revision}', { revision: p.revision }) }} ·
            <span :class="statusClass(p.status)">{{ statusLabel(p.status) }}</span></h3>
          <p v-if="p.voidReason" class="lf-muted">{{ p.voidReason }}</p>
          <div class="lf-table-scroll"><table class="lf-data-table">
            <thead><tr><th>{{ t('librefinance', 'Number') }}</th><th>{{ t('librefinance', 'Contact') }}</th>
              <th>{{ t('librefinance', 'Due date') }}</th><th class="lf-numeric">{{ t('librefinance', 'Withheld') }}</th>
              <th class="lf-numeric">{{ t('librefinance', 'Total') }}</th></tr></thead>
            <tbody><tr v-for="bill in p.bills" :key="bill.seq">
              <td>
                <NcButton v-if="bill.invoiceId" variant="tertiary" @click="openDocument({ id: bill.invoiceId, kind: 'bill' })">{{ bill.number }}</NcButton>
                <span v-else class="lf-code">{{ bill.number }}</span>
              </td>
              <td>{{ contactName(bill.contactId) }}</td>
              <td>{{ bill.dueOn }}</td>
              <td class="lf-numeric">{{ money(bill.withheldCents) }}</td>
              <td class="lf-numeric">{{ money(bill.totalCents) }}</td>
            </tr></tbody>
          </table></div>
        </div>
      </section>
    </template>
  </div>
</template>
<style scoped>
.lf-coop-lines { margin-top: 12px; }
.lf-coop-lines summary { cursor: pointer; padding: 6px 0; }
@media print { .lf-coop-noprint { display: none; } }
</style>
