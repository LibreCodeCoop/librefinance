<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// One member's statement in a run (demonstrativo de produção): hours per
// customer and every value of the withdrawal with its rule. Printable.
import { computed, inject, onBeforeUnmount, onMounted, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { coopProductionError, downloadText, formatSeconds, statementCsv } from '../../services/coopProductionApi.js'
import { memberFields, memberFormulaKeys, statusLabel } from './coopLabels.js'

const props = defineProps({
  runId: { type: Number, required: true },
  memberId: { type: Number, required: true },
})
const emit = defineEmits(['close'])
const { api, contactName, money } = inject('lfCoop')
const statement = ref(null)
const contactId = ref(null)
const error = ref('')
const busy = ref(true)
let alive = true
const fields = memberFields()
const name = computed(() => contactId.value ? contactName(contactId.value) : '#' + props.memberId)
const rows = computed(() => Object.keys(fields)
  .filter(key => statement.value?.member[key] !== null && statement.value?.member[key] !== undefined)
  .map(key => ({ key, label: fields[key], value: statement.value.member[key],
    formula: statement.value.formulas?.[memberFormulaKeys[key]] || '' })))

async function load() {
  try {
    const [result, member] = await Promise.all([api.statement(props.runId, props.memberId), api.member(props.memberId)])
    if (!alive) return
    statement.value = result
    contactId.value = member.member.contactId
  } catch (cause) {
    if (alive) error.value = coopProductionError(cause)
  } finally {
    if (alive) busy.value = false
  }
}
function exportCsv() {
  const s = statement.value
  downloadText(statementCsv(s.run, s.member, name.value, fields),
    'demonstrativo-' + s.run.competence + '-' + props.memberId + '.csv')
}
// Only the statement is printed: the shell's chrome is hidden while printing.
function print() {
  document.body.classList.add('lf-coop-printing')
  try {
    window.print()
  } finally {
    document.body.classList.remove('lf-coop-printing')
  }
}
onMounted(load)
onBeforeUnmount(() => { alive = false })
</script>
<template>
  <div class="lf-coop-statement" data-testid="coop-statement">
    <div class="lf-form-actions lf-coop-noprint">
      <NcButton variant="tertiary" @click="emit('close')">{{ t('librefinance', 'Back to the calculation memory') }}</NcButton>
      <NcButton v-if="statement" @click="exportCsv">{{ t('librefinance', 'Export CSV') }}</NcButton>
      <NcButton v-if="statement" variant="primary" @click="print">{{ t('librefinance', 'Print') }}</NcButton>
    </div>
    <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
    <NcLoadingIcon v-if="busy" :size="32" />
    <section v-if="statement" class="lf-surface">
      <h2>{{ t('librefinance', 'Production statement') }}</h2>
      <dl class="lf-detail-list">
        <dt>{{ t('librefinance', 'Cooperative member') }}</dt><dd><strong>{{ name }}</strong></dd>
        <dt>{{ t('librefinance', 'CPF/CNPJ') }}</dt><dd class="lf-code">{{ statement.member.taxId }}</dd>
        <dt>{{ t('librefinance', 'Worked month') }}</dt><dd>{{ statement.run.competence }}</dd>
        <dt>{{ t('librefinance', 'Revenue month') }}</dt><dd>{{ statement.run.revenueCompetence }}</dd>
        <dt>{{ t('librefinance', 'Run') }}</dt><dd>#{{ statement.run.id }} · {{ statusLabel(statement.run.status) }}</dd>
        <dt>{{ t('librefinance', 'Hours') }}</dt><dd>{{ formatSeconds(statement.member.seconds) }}</dd>
        <template v-if="statement.member.dependents !== null"><dt>{{ t('librefinance', 'Dependents') }}</dt><dd>{{ statement.member.dependents }}</dd></template>
        <template v-if="statement.member.weight"><dt>{{ t('librefinance', 'Weight') }}</dt><dd>{{ statement.member.weight }}</dd></template>
      </dl>
      <h3>{{ t('librefinance', 'Withdrawal') }}</h3>
      <table class="lf-data-table">
        <thead><tr><th>{{ t('librefinance', 'Item') }}</th><th class="lf-numeric">{{ t('librefinance', 'Amount') }}</th>
          <th>{{ t('librefinance', 'Rule') }}</th></tr></thead>
        <tbody><tr v-for="row in rows" :key="row.key" :class="{ 'lf-coop-total': row.key === 'netCents' }">
          <td>{{ row.label }}</td><td class="lf-numeric">{{ money(row.value) }}</td>
          <td class="lf-muted">{{ row.formula }}</td>
        </tr></tbody>
      </table>
      <template v-if="statement.work.length">
        <h3>{{ t('librefinance', 'Hours per customer') }}</h3>
        <table class="lf-data-table">
          <thead><tr><th>{{ t('librefinance', 'Customer') }}</th><th class="lf-numeric">{{ t('librefinance', 'Hours') }}</th>
            <th class="lf-numeric">{{ t('librefinance', 'Contracted') }}</th></tr></thead>
          <tbody><tr v-for="line in statement.work" :key="line.lineNo">
            <td>{{ contactName(line.contactId) }}</td>
            <td class="lf-numeric">{{ formatSeconds(line.detail?.seconds) }}</td>
            <td class="lf-numeric">{{ Number.isSafeInteger(line.detail?.contractedSeconds) ? formatSeconds(line.detail.contractedSeconds) : '—' }}</td>
          </tr></tbody>
        </table>
      </template>
    </section>
  </div>
</template>
<style scoped>
.lf-coop-total td { font-weight: 700; }
</style>
<style>
@media print {
  body.lf-coop-printing #header, body.lf-coop-printing .app-navigation, body.lf-coop-printing .lf-context-bar,
  body.lf-coop-printing .lf-coop-toolbar, body.lf-coop-printing .lf-page-header,
  body.lf-coop-printing .lf-coop-noprint { display: none !important; }
}
</style>
