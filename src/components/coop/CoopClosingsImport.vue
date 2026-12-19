<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Historical closings of another system imported as read-only approved runs,
// with the result per competence or the row errors (nothing imported).
import { inject, onBeforeUnmount, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import CoopImportErrors from './CoopImportErrors.vue'
import { closingsImportBody, coopProductionError, importErrorRows } from '../../services/coopProductionApi.js'
import { statusLabel } from './coopLabels.js'

const { api } = inject('lfCoop')
const source = ref('')
const competence = ref('')
const externalKey = ref('')
const file = ref(null)
const busy = ref(false)
const error = ref('')
const errors = ref([])
const result = ref(null)
let alive = true

function chooseFile(event) {
  file.value = event.target.files?.[0] ?? null
}
async function submit() {
  if (busy.value || !file.value || !source.value.trim()) return
  busy.value = true
  error.value = ''
  errors.value = []
  result.value = null
  try {
    const body = closingsImportBody(source.value, file.value.name, await file.value.text(),
      { competence: competence.value.trim(), externalKey: externalKey.value })
    const answer = await api.importClosings(body)
    if (alive) result.value = answer
  } catch (cause) {
    if (!alive) return
    error.value = cause?.response ? coopProductionError(cause) : cause.message
    errors.value = importErrorRows(cause)
  } finally {
    if (alive) busy.value = false
  }
}
onBeforeUnmount(() => { alive = false })
</script>
<template>
  <div data-testid="coop-closings">
    <section class="lf-surface">
      <h2>{{ t('librefinance', 'Import historical closings') }}</h2>
      <p class="lf-muted">{{ t('librefinance', 'Competences closed in another system become read-only approved runs. Members are matched by member ID or CPF/CNPJ. Any error refuses the whole file; the same file again is a replay.') }}</p>
      <form class="lf-form-grid" @submit.prevent="submit">
        <NcTextField v-model="source" :label="t('librefinance', 'Source system identifier')" required maxlength="32"
          :helper-text="t('librefinance', 'Lowercase letters, digits, dot, underscore or hyphen.')" />
        <label class="lf-field">
          <span class="lf-field-label">{{ t('librefinance', 'CSV or JSON file') }}</span>
          <input type="file" accept=".csv,.json,.txt,text/csv,application/json" data-testid="coop-closings-file" @change="chooseFile">
        </label>
        <NcTextField v-model="competence" :label="t('librefinance', 'Competence of every row (CSV without a competence column)')" maxlength="7" />
        <NcTextField v-model="externalKey" :label="t('librefinance', 'External key (CSV, optional)')" maxlength="64" />
        <div class="lf-form-actions">
          <NcButton variant="primary" type="submit" :disabled="busy || !file || !source.trim()">{{ t('librefinance', 'Import closings') }}</NcButton>
        </div>
      </form>
    </section>
    <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
    <CoopImportErrors :errors="errors" />
    <section v-if="result" class="lf-surface">
      <h2>{{ t('librefinance', 'Imported competences') }}</h2>
      <table class="lf-data-table">
        <thead><tr><th>{{ t('librefinance', 'Competence') }}</th><th>{{ t('librefinance', 'External key') }}</th>
          <th>{{ t('librefinance', 'Run') }}</th><th>{{ t('librefinance', 'Status') }}</th>
          <th class="lf-numeric">{{ t('librefinance', 'Cooperative members') }}</th><th>{{ t('librefinance', 'Result') }}</th></tr></thead>
        <tbody><tr v-for="c in result.closings" :key="c.competence + c.externalKey">
          <td>{{ c.competence }}</td><td class="lf-code">{{ c.externalKey }}</td><td>#{{ c.runId }}</td>
          <td>{{ statusLabel(c.status) }}</td><td class="lf-numeric">{{ c.memberCount }}</td>
          <td>{{ c.replayed ? t('librefinance', 'Already imported (replay)') : t('librefinance', 'Imported') }}</td>
        </tr></tbody>
      </table>
    </section>
  </div>
</template>
