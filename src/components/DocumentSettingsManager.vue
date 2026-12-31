<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import LfSelect from './LfSelect.vue'
import { DOCUMENT_LANGUAGES } from '../customerDocuments.js'
import { financeApi } from '../services/api.js'
import { invoicePdfError, readDocumentSettings, saveDocumentSettings } from '../invoicePdfs.js'

const { activeId, manager } = inject('lfWorkspace')
const form = ref(null)
const companies = ref([])
const problem = ref('')
const saved = ref(false)
const busy = ref(false)
let sequence = 0
const bankFields = [
  ['holder', t('librefinance', 'Account holder'), 180],
  ['bank', t('librefinance', 'Bank'), 180],
  ['iban', t('librefinance', 'IBAN'), 42],
  ['account', t('librefinance', 'Account number'), 60],
  ['swift', t('librefinance', 'SWIFT/BIC'), 11],
]
const companyOptions = computed(() => [{ value: 0, label: t('librefinance', 'The only active company') },
  ...companies.value.map(company => ({ value: company.id, label: company.legal_name }))])

function show(settings) {
  form.value = { ...settings, companyId: settings.companyId ?? 0, notes: settings.notes ?? '', footer: settings.footer ?? '',
    bank: Object.fromEntries(Object.entries(settings.bank).map(([key, value]) => [key, value ?? ''])) }
}
async function load() {
  const token = ++sequence
  form.value = null
  problem.value = ''
  saved.value = false
  busy.value = false
  const space = Number(activeId.value)
  if (!space) return
  try {
    const [settings, list] = await Promise.all([readDocumentSettings(space), financeApi('librefinance', space, '/companies')])
    if (token !== sequence) return
    companies.value = list.companies.filter(company => company.active)
    show(settings)
  } catch (cause) { if (token === sequence) problem.value = invoicePdfError(cause) }
}
watch(activeId, load, { immediate: true })
async function save() {
  if (busy.value) return
  const token = sequence
  busy.value = true
  problem.value = ''
  saved.value = false
  try {
    const settings = await saveDocumentSettings(Number(activeId.value), form.value)
    if (token !== sequence) return
    show(settings)
    saved.value = true
  } catch (cause) { if (token === sequence) problem.value = invoicePdfError(cause) } finally {
    if (token === sequence) busy.value = false
  }
}
</script>

<template>
  <div data-testid="document-settings">
    <div class="lf-section-heading"><div><h2>{{ t('librefinance', 'Documents for customers') }}</h2>
      <p>{{ t('librefinance', 'Printed on the PDF of your sales invoices. Versions already made do not change.') }}</p></div></div>
    <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
    <NcNoteCard v-if="saved" type="success" role="status">{{ t('librefinance', 'Document settings saved.') }}</NcNoteCard>
    <form v-if="form" class="lf-dialog-form" @submit.prevent="save">
      <div class="lf-form-grid">
        <LfSelect id="lf-document-language" v-model="form.language" :label="t('librefinance', 'Default language')"
          :options="DOCUMENT_LANGUAGES" :disabled="!manager" />
        <LfSelect id="lf-document-company" v-model="form.companyId" :label="t('librefinance', 'Issuer')"
          :options="companyOptions" :disabled="!manager" />
      </div>
      <h3>{{ t('librefinance', 'Bank details for transfers') }}</h3>
      <div class="lf-form-grid">
        <NcTextField v-for="[field, label, limit] in bankFields" :key="field" v-model="form.bank[field]" :label="label"
          :maxlength="limit" :disabled="!manager" />
      </div>
      <NcTextArea v-model="form.bank.details" :label="t('librefinance', 'Other payment details')" maxlength="500" :disabled="!manager" />
      <NcTextArea v-model="form.notes" :label="t('librefinance', 'Notes')" maxlength="2000" :disabled="!manager" />
      <NcTextArea v-model="form.footer" :label="t('librefinance', 'Footer')" maxlength="300" :disabled="!manager" />
      <div v-if="manager" class="lf-form-actions">
        <NcButton variant="primary" type="submit" :disabled="busy">{{ t('librefinance', 'Save') }}</NcButton>
      </div>
    </form>
  </div>
</template>
