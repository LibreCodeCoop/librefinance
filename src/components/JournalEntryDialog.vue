<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// An entry with any number of debits and credits, filled in by hand or from a saved template.
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import CustomFieldsPanel from './CustomFieldsPanel.vue'
import LfDateField from './LfDateField.vue'
import LfSelect from './LfSelect.vue'
import { businessToday } from '../date.js'
import { emptyLine, entryError, entryLines, entryTotals, fromTemplate, toTemplate, usedLines } from '../journalEntry.js'
import { parseContextMoney } from '../money.js'
import { financeApi, financeError } from '../services/api.js'

const emit = defineEmits(['close', 'posted'])
const w = inject('lfWorkspace')
const spaceId = Number(w.activeId.value)
const MAX_LINES = 50
let alive = true
onBeforeUnmount(() => { alive = false })

const templates = ref([])
const templateId = ref(0)
const template = computed(() => templates.value.find(item => item.id === Number(templateId.value)) ?? null)
const templateName = ref('')
const date = ref(businessToday())
const memo = ref('')
const lines = ref([emptyLine(), emptyLine()])
const customFields = ref({})
const busy = ref(false)
const error = ref('')
const notice = ref('')

const usable = computed(() => (w.accounts.value || []).filter(account => account.active && account.kind !== 'group'))
const accountOptions = computed(() => usable.value.map(account => ({ value: Number(account.id), label: account.code + ' · ' + account.name })))
const parse = text => Number(parseContextMoney(String(text), w.space.value, [], { allowZero: true }))
const used = computed(() => usedLines(lines.value))
const parsed = computed(() => entryLines(used.value, parse))
const totals = computed(() => entryTotals(parsed.value))
const ready = computed(() => totals.value.ready && Boolean(memo.value.trim()) && /^\d{4}-\d{2}-\d{2}$/.test(date.value))
const canSave = computed(() => templateName.value.trim() && used.value.length >= 2 && used.value.every(line => Number(line.accountId) > 0))

// The same content keeps its key, so sending again after a lost answer never posts twice.
let key = ''
watch([date, memo, lines, customFields], () => { key = ''; notice.value = '' }, { deep: true, flush: 'sync' })

const api = (path, method = 'GET', body) => financeApi('librefinance', spaceId, path, method, body)
async function run(work) {
  if (busy.value) return
  busy.value = true
  error.value = ''
  notice.value = ''
  try {
    await work()
  } catch (cause) {
    if (alive) error.value = entryError(cause?.response?.data?.error) || financeError(cause)
  } finally {
    if (alive) busy.value = false
  }
}
async function readTemplates(select = 0) {
  const found = (await api('/journal-templates')).templates
  if (!alive) return
  templates.value = found
  templateId.value = found.some(item => item.id === select) ? select : 0
}
run(readTemplates)
function useTemplate(id) {
  templateId.value = id
  templateName.value = template.value?.name ?? ''
  if (!template.value) return
  memo.value = template.value.memo
  lines.value = fromTemplate(template.value, new Set(usable.value.map(account => Number(account.id))), minor => w.amountInput(minor))
}
const saveTemplate = asNew => run(async () => {
  const body = { name: templateName.value.trim(), memo: memo.value.trim(), lines: toTemplate(used.value, parsed.value) }
  const saved = asNew ? await api('/journal-templates', 'POST', body)
    : await api('/journal-templates/' + template.value.id, 'PUT', { ...body, expectedRevision: template.value.revision })
  await readTemplates(saved.id)
  if (alive) notice.value = t('librefinance', 'Template saved.')
})
const deleteTemplate = () => run(async () => {
  await api('/journal-templates/' + template.value.id + '?expectedRevision=' + template.value.revision, 'DELETE')
  templateName.value = ''
  await readTemplates()
  if (alive) notice.value = t('librefinance', 'Template deleted. The entries made from it stay.')
})
const post = () => run(async () => {
  if (!ready.value) return
  key ||= 'entry:' + crypto.randomUUID()
  await api('/journal-entries', 'POST', { date: date.value, memo: memo.value.trim(), operationKey: key, customFields: customFields.value,
    lines: parsed.value.map(({ accountId, debitMinor, creditMinor }) => ({ accountId, debitMinor, creditMinor })) })
  emit('posted')
  emit('close')
})
</script>

<template>
  <NcDialog open size="large" content-classes="lf-finance-dialog-content" :name="t('librefinance', 'Journal entry')"
    @update:open="emit('close')">
    <form class="lf-dialog-form" data-testid="journal-entry" @submit.prevent="post">
      <p class="lf-dialog-help">{{ t('librefinance', 'For adjustments and other entries with several accounts. To correct a posted entry, reverse it.') }}</p>
      <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
      <NcNoteCard v-if="notice" type="success" role="status">{{ notice }}</NcNoteCard>
      <LfSelect v-if="templates.length" id="lf-entry-template" :model-value="templateId" :label="t('librefinance', 'Template')" :disabled="busy"
        :options="[{ value: 0, label: t('librefinance', 'No template') }, ...templates.map(item => ({ value: item.id, label: item.name }))]"
        @update:model-value="useTemplate" />
      <div class="lf-filter-row">
        <LfDateField id="lf-entry-date" v-model="date" :label="t('librefinance', 'Date')" required />
        <NcTextField v-model="memo" :label="t('librefinance', 'Description')" maxlength="255" />
      </div>
      <div v-for="(line, i) in lines" :key="i" class="lf-entry-line" role="group" data-testid="entry-line"
        :aria-label="t('librefinance', 'Line {number}', { number: i + 1 })">
        <LfSelect :id="'lf-entry-account-' + i" v-model="line.accountId" :label="t('librefinance', 'Account')" :options="accountOptions" :disabled="busy" />
        <NcTextField v-model="line.debit" inputmode="decimal" :label="t('librefinance', 'Debit')" :disabled="busy" />
        <NcTextField v-model="line.credit" inputmode="decimal" :label="t('librefinance', 'Credit')" :disabled="busy" />
        <NcButton variant="tertiary" :disabled="busy || lines.length <= 2" @click="lines.splice(i, 1)">{{ t('librefinance', 'Remove line') }}</NcButton>
      </div>
      <NcButton variant="secondary" :disabled="busy || lines.length >= MAX_LINES" data-testid="entry-add" @click="lines.push(emptyLine())">
        {{ t('librefinance', 'Add line') }}
      </NcButton>
      <p role="status" data-testid="entry-totals">
        {{ t('librefinance', 'Debits: {debit} · Credits: {credit}', { debit: w.money(totals.debitMinor), credit: w.money(totals.creditMinor) }, { escape: false, sanitize: false }) }}
        <strong v-if="totals.differenceMinor">{{ t('librefinance', 'Difference: {amount}', { amount: w.money(Math.abs(totals.differenceMinor)) }, { escape: false, sanitize: false }) }}</strong>
      </p>
      <CustomFieldsPanel v-model="customFields" entity-kind="journal" />
      <details data-testid="entry-template-panel">
        <summary>{{ t('librefinance', 'Save as a template') }}</summary>
        <p class="lf-dialog-help">{{ t('librefinance', 'Type zero on the side of an amount that changes every time.') }}</p>
        <NcTextField v-model="templateName" :label="t('librefinance', 'Name of the template')" maxlength="120" />
        <div class="lf-form-actions">
          <NcButton v-if="template" variant="error" :disabled="busy" @click="deleteTemplate">{{ t('librefinance', 'Delete template') }}</NcButton>
          <NcButton v-if="template" variant="secondary" :disabled="busy || !canSave" @click="saveTemplate(false)">{{ t('librefinance', 'Change this template') }}</NcButton>
          <NcButton variant="secondary" :disabled="busy || !canSave" data-testid="entry-template-save" @click="saveTemplate(true)">{{ t('librefinance', 'Save a new template') }}</NcButton>
        </div>
      </details>
      <div class="lf-form-actions">
        <NcButton variant="tertiary" :disabled="busy" @click="emit('close')">{{ t('librefinance', 'Close') }}</NcButton>
        <NcButton variant="primary" type="submit" :disabled="busy || !ready" data-testid="entry-post">{{ t('librefinance', 'Post entry') }}</NcButton>
      </div>
    </form>
  </NcDialog>
</template>

<style scoped>
.lf-entry-line { display: grid; grid-template-columns: minmax(200px, 2fr) minmax(100px, 1fr) minmax(100px, 1fr) auto; gap: 8px; align-items: end; }
@media (max-width: 700px) {
  .lf-entry-line { grid-template-columns: 1fr 1fr; padding-bottom: 12px; border-bottom: 1px solid var(--color-border); }
  .lf-entry-line > :first-child { grid-column: 1 / -1; }
}
</style>
