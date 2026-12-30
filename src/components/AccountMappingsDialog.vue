<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Codes of external charts for each account, the accounts still without one, and the nature in reports.
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import LfDateField from './LfDateField.vue'
import LfSelect from './LfSelect.vue'
import { derivedNature, mappingError, mappingRows, natureLabel } from '../accountMappings.js'
import { businessToday, formatLedgerDate } from '../date.js'
import { financeApi, financeError } from '../services/api.js'

const props = defineProps({
  open: { type: Boolean, default: false },
  manager: { type: Boolean, default: false },
})
const emit = defineEmits(['close', 'changed'])
const w = inject('lfWorkspace')

const schemes = ref([])
const scheme = ref('')
const date = ref('')
const mappings = ref([])
const loaded = ref(false)
const loading = ref(false)
const busy = ref(false)
const error = ref('')
const onlyMissing = ref(false)
const chosenId = ref(0)
const form = ref({ code: '', validFrom: '', validThrough: '' })
// Overrides saved here, until the screen behind reloads: reloading it would close this window too.
const natures = ref({})
let changed = false
let request = 0
onBeforeUnmount(() => { request++ })

const schemeOptions = computed(() => schemes.value.map(item => ({ value: item.id, label: item.label })))
const rows = computed(() => mappingRows(w.accounts.value, mappings.value, date.value))
const required = computed(() => rows.value.filter(row => row.required))
const missing = computed(() => required.value.filter(row => !row.mapping))
const shown = computed(() => onlyMissing.value ? missing.value : rows.value)
const chosen = computed(() => (w.accounts.value || []).find(account => Number(account.id) === chosenId.value) ?? null)
const chosenMappings = computed(() => mappings.value.filter(item => item.accountId === chosenId.value)
  .sort((a, b) => b.validFrom.localeCompare(a.validFrom)))
const override = computed(() => chosen.value
  ? natures.value[chosenId.value] ?? chosen.value.nature_override ?? '' : '')
const natureOptions = computed(() => [
  { value: '', label: t('librefinance', 'By class: {nature}', { nature: natureLabel(derivedNature(chosen.value?.class)) }, { escape: false, sanitize: false }) },
  ...['asset', 'liability', 'equity', 'result', 'memorandum', 'other'].map(value => ({ value, label: natureLabel(value) })),
])
const period = item => item.validThrough
  ? t('librefinance', '{start} to {end}', { start: formatLedgerDate(item.validFrom), end: formatLedgerDate(item.validThrough) }, { escape: false, sanitize: false })
  : t('librefinance', 'From {start}', { start: formatLedgerDate(item.validFrom) }, { escape: false, sanitize: false })

async function run(work) {
  const token = ++request
  const space = Number(w.activeId.value)
  const current = () => token === request && space === Number(w.activeId.value)
  error.value = ''
  try {
    await work(space, current)
  } catch (cause) {
    if (current()) error.value = mappingError(cause?.response?.data?.error) || financeError(cause)
  } finally {
    if (current()) {
      loading.value = false
      busy.value = false
    }
  }
}
async function readMappings(space, current) {
  const found = []
  let after = 0
  do {
    const page = await financeApi('librefinance', space,
      '/account-mappings?scheme=' + encodeURIComponent(scheme.value) + '&afterId=' + after)
    if (!current()) return
    found.push(...page.mappings)
    after = page.nextAfterId
  } while (after !== null)
  mappings.value = found
  loaded.value = true
}
watch([() => props.open, w.activeId], ([open]) => {
  request++
  loaded.value = false
  mappings.value = []
  chosenId.value = 0
  onlyMissing.value = false
  natures.value = {}
  busy.value = false
  if (!open) return
  date.value = businessToday()
  loading.value = true
  run(async (space, current) => {
    const result = await financeApi('librefinance', space, '/account-schemes')
    if (!current()) return
    schemes.value = result.schemes
    // An installed official list is what the person came for; free codes are the fallback.
    scheme.value = (result.schemes.find(item => item.id !== 'custom') ?? result.schemes[0])?.id ?? ''
    await readMappings(space, current)
  })
}, { immediate: true })
function changeScheme(value) {
  scheme.value = value
  loaded.value = false
  loading.value = true
  run(readMappings)
}
function edit(account) {
  error.value = ''
  chosenId.value = Number(account.id)
  form.value = { code: '', validFrom: date.value.slice(0, 4) + '-01-01', validThrough: '' }
}
function add() {
  if (busy.value || !form.value.code.trim() || !form.value.validFrom) return
  busy.value = true
  run(async (space, current) => {
    const created = await financeApi('librefinance', space, '/account-mappings', 'POST', { accountId: chosenId.value,
      scheme: scheme.value, code: form.value.code.trim(), validFrom: form.value.validFrom,
      validThrough: form.value.validThrough || null })
    if (!current()) return
    mappings.value = [...mappings.value, created]
    form.value.code = ''
  })
}
function remove(item) {
  busy.value = true
  run(async (space, current) => {
    await financeApi('librefinance', space, '/account-mappings/' + item.id, 'DELETE')
    if (current()) mappings.value = mappings.value.filter(other => other.id !== item.id)
  })
}
function setNature(value) {
  busy.value = true
  const id = chosenId.value
  run(async (space, current) => {
    const saved = await financeApi('librefinance', space, '/accounts/' + id + '/nature', 'PUT', { nature: value || null })
    if (!current()) return
    natures.value = { ...natures.value, [id]: saved.natureOverride ?? '' }
    changed = true
  })
}
function close() {
  if (busy.value) return
  emit('close')
  if (changed) emit('changed')
  changed = false
}
</script>
<template>
  <NcDialog :open="open" size="large" content-classes="lf-finance-dialog-content"
    :name="t('librefinance', 'Codes for accounting reports')" @update:open="close">
    <div class="lf-dialog-form" data-testid="account-mappings-dialog">
      <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
      <template v-if="!chosen">
        <p>{{ t('librefinance', 'Give each account the code it has in another chart, such as the one your accountant or a tax authority uses. Balances and entries do not change.') }}</p>
        <div class="lf-form-grid">
          <LfSelect id="lf-mapping-scheme" :model-value="scheme" :options="schemeOptions" :disabled="loading"
            :label="t('librefinance', 'List of codes')" @update:model-value="changeScheme" />
          <LfDateField id="lf-mapping-date" v-model="date" :label="t('librefinance', 'Reference date')" />
        </div>
        <NcLoadingIcon v-if="loading" />
        <template v-if="loaded">
          <NcNoteCard :type="missing.length ? 'warning' : 'success'" data-testid="mapping-completeness">
            {{ t('librefinance', '{done} of {total} accounts have a code on this date.', { done: required.length - missing.length, total: required.length }) }}
          </NcNoteCard>
          <NcCheckboxRadioSwitch v-model="onlyMissing">{{ t('librefinance', 'Show only accounts without a code') }}</NcCheckboxRadioSwitch>
          <div v-if="shown.length" class="lf-detail-table-scroll"><table class="lf-detail-table">
            <thead><tr><th>{{ t('librefinance', 'Account') }}</th><th>{{ t('librefinance', 'Code') }}</th>
              <th><span class="hidden-visually">{{ t('librefinance', 'Actions') }}</span></th></tr></thead>
            <tbody>
              <tr v-for="{ account, mapping } in shown" :key="account.id" :data-account-code="account.code">
                <td>{{ account.code }} · {{ account.name }}</td>
                <td><template v-if="mapping">{{ mapping.code }}<small v-if="mapping.codeLabel" class="lf-muted"> {{ mapping.codeLabel }}</small></template>
                  <span v-else class="lf-muted">{{ t('librefinance', 'Without a code') }}</span></td>
                <td class="lf-detail-number"><NcButton variant="tertiary"
                  :aria-label="t('librefinance', 'Codes of {account}', { account: account.name }, { escape: false, sanitize: false })"
                  @click="edit(account)">{{ manager ? t('librefinance', 'Edit') : t('librefinance', 'Details') }}</NcButton></td>
              </tr>
            </tbody>
          </table></div>
        </template>
        <div class="lf-form-actions"><NcButton variant="tertiary" @click="close">{{ t('librefinance', 'Close') }}</NcButton></div>
      </template>
      <template v-else>
        <h4>{{ chosen.code }} · {{ chosen.name }}</h4>
        <section class="lf-detail-section">
          <p v-if="!chosenMappings.length" class="lf-muted">{{ t('librefinance', 'Without a code') }}</p>
          <ul v-else class="lf-detail-list" data-testid="account-codes">
            <li v-for="item in chosenMappings" :key="item.id">
              <span><strong>{{ item.code }}</strong> {{ item.codeLabel }}<br><small class="lf-muted">{{ period(item) }}</small></span>
              <NcButton v-if="manager" variant="tertiary" :disabled="busy"
                :aria-label="t('librefinance', 'Remove code {code}', { code: item.code }, { escape: false, sanitize: false })"
                @click="remove(item)">{{ t('librefinance', 'Remove') }}</NcButton>
            </li>
          </ul>
        </section>
        <form v-if="manager && chosen.kind !== 'group'" class="lf-dialog-form" data-testid="account-code-form" @submit.prevent="add">
          <h4>{{ t('librefinance', 'New code') }}</h4>
          <NcTextField v-model="form.code" :label="t('librefinance', 'Code')" maxlength="64" :disabled="busy" />
          <div class="lf-form-grid">
            <LfDateField id="lf-mapping-from" v-model="form.validFrom" :label="t('librefinance', 'Starts on')" :disabled="busy" />
            <LfDateField id="lf-mapping-through" v-model="form.validThrough" :label="t('librefinance', 'Ends on (optional)')" :disabled="busy" />
          </div>
          <div><NcButton variant="primary" type="submit" :disabled="busy || !form.code.trim() || !form.validFrom">{{ t('librefinance', 'Add code') }}</NcButton></div>
        </form>
        <LfSelect id="lf-account-nature" :model-value="override" :options="natureOptions" :disabled="!manager || busy"
          :label="t('librefinance', 'Nature in accounting reports')" @update:model-value="setNature" />
        <p class="lf-dialog-help">{{ t('librefinance', 'Saved when chosen. Change it only when the class of the account does not say where it belongs, as in memorandum accounts.') }}</p>
        <div class="lf-form-actions"><NcButton variant="tertiary" :disabled="busy" @click="chosenId = 0">{{ t('librefinance', 'Back') }}</NcButton></div>
      </template>
    </div>
  </NcDialog>
</template>
