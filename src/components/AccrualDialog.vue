<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Accrual posting: from which date, to which accounts, and the documents that wait.
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue'
import { t, n } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import LfDateField from './LfDateField.vue'
import LfSelect from './LfSelect.vue'
import { accrualAccountOptions, accrualError, accrualReason } from '../accruals.js'
import { formatLedgerDate } from '../date.js'
import { financeApi, financeError } from '../services/api.js'

const props = defineProps({
  open: { type: Boolean, default: false },
  manager: { type: Boolean, default: false },
})
const emit = defineEmits(['close', 'changed'])
const w = inject('lfWorkspace')
const spaceId = computed(() => Number(w.activeId.value))

const loading = ref(false)
const busy = ref(false)
const error = ref('')
const notice = ref('')
const settings = ref(null)
const pending = ref([])
const nextAfterId = ref(null)
const form = ref({})
let alive = true
// The screen behind reloads only when this window closes: reloading it would close this window too.
let changed = false
let request = 0
onBeforeUnmount(() => { alive = false })

const OPTIONAL = ['salesTaxAccountId', 'withheldAssetAccountId', 'withheldDebtAccountId', 'openingAccountId']
const unset = computed(() => t('librefinance', 'Not used'))
const fields = computed(() => [
  { key: 'receivableAccountId', class: 'asset', label: t('librefinance', 'What customers owe (receivables)') },
  { key: 'payableAccountId', class: 'liability', label: t('librefinance', 'What is owed to suppliers (payables)') },
  { key: 'salesTaxAccountId', class: 'liability', label: t('librefinance', 'Taxes charged on sales') },
  { key: 'withheldAssetAccountId', class: 'asset', label: t('librefinance', 'Taxes that customers withheld from us') },
  { key: 'withheldDebtAccountId', class: 'liability', label: t('librefinance', 'Taxes withheld from suppliers, to pay') },
  { key: 'openingAccountId', class: 'equity', label: t('librefinance', 'Opening balance of documents still open at the start') },
].map(field => ({ ...field, options: accrualAccountOptions(w.accounts.value, field.class,
  OPTIONAL.includes(field.key) ? unset.value : '') })))
const valid = computed(() => /^\d{4}-\d{2}-\d{2}$/.test(form.value.startOn || '')
  && Number(form.value.receivableAccountId) > 0 && Number(form.value.payableAccountId) > 0)

function fill(value) {
  settings.value = value
  form.value = { startOn: value.startOn || '',
    ...Object.fromEntries(fields.value.map(field => [field.key, Number(value[field.key]) || 0])) }
}
function fail(cause) {
  error.value = accrualError(cause?.response?.data?.error) || financeError(cause)
}
async function run(work) {
  const token = ++request
  const space = spaceId.value
  const current = () => alive && token === request && space === spaceId.value
  error.value = ''
  try {
    await work(space, current)
  } catch (cause) {
    if (current()) fail(cause)
  } finally {
    if (current()) {
      loading.value = false
      busy.value = false
    }
  }
}
async function readPending(space, current, afterId = 0) {
  const page = await financeApi('librefinance', space, '/accruals/pending?afterId=' + afterId)
  if (!current()) return
  pending.value = afterId ? [...pending.value, ...page.items] : page.items
  nextAfterId.value = page.nextAfterId
}
function load() {
  loading.value = true
  return run(async (space, current) => {
    const value = await financeApi('librefinance', space, '/accruals/settings')
    if (!current()) return
    fill(value)
    await readPending(space, current)
  })
}
watch(() => props.open, open => {
  if (!open) return
  notice.value = ''
  settings.value = null
  pending.value = []
  load()
}, { immediate: true })

function save() {
  if (!valid.value || busy.value) return
  busy.value = true
  notice.value = ''
  return run(async (space, current) => {
    const value = await financeApi('librefinance', space, '/accruals/settings', 'PUT', {
      startOn: form.value.startOn, expectedVersion: settings.value.version,
      ...Object.fromEntries(fields.value.map(({ key }) => [key, Number(form.value[key]) || null])),
    })
    if (!current()) return
    fill(value)
    notice.value = t('librefinance', 'Settings saved.')
    changed = true
    await readPending(space, current)
  })
}
function turnOff() {
  busy.value = true
  notice.value = ''
  return run(async (space, current) => {
    const value = await financeApi('librefinance', space, '/accruals/settings', 'DELETE')
    if (!current()) return
    fill(value)
    pending.value = []
    notice.value = t('librefinance', 'Revenue and expense are recorded at the payment again.')
    changed = true
  })
}
function postAll() {
  busy.value = true
  notice.value = ''
  return run(async (space, current) => {
    let posted = 0
    for (let afterId = 0; afterId !== null;) {
      const result = await financeApi('librefinance', space, '/accruals/post', 'POST', { afterId })
      if (!current()) return
      posted += result.posted
      afterId = result.nextAfterId
    }
    if (posted) notice.value = n('librefinance', '%n document posted.', '%n documents posted.', posted)
    else error.value = t('librefinance', 'No document could be posted. See the reason of each one below.')
    changed ||= posted > 0
    await readPending(space, current)
  })
}
function more() {
  busy.value = true
  return run((space, current) => readPending(space, current, nextAfterId.value))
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
    :name="t('librefinance', 'Record revenue and expense at the issue')" @update:open="close">
    <div class="lf-dialog-form" data-testid="accrual-dialog">
      <p class="lf-dialog-help">
        {{ t('librefinance', 'From the start date on, each invoice or bill is recorded as revenue or expense on its issue date, even before the money moves (accrual basis). The payment then only settles what was owed. Cash basis reports keep showing what was received and paid.') }}
      </p>
      <NcLoadingIcon v-if="loading" />
      <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
      <NcNoteCard v-if="notice" type="success" role="status">{{ notice }}</NcNoteCard>
      <form v-if="settings" class="lf-dialog-form" @submit.prevent="save">
        <NcNoteCard v-if="!settings.enabled" type="info">
          {{ t('librefinance', 'Not in use: revenue and expense are recorded when the money moves.') }}
        </NcNoteCard>
        <LfDateField id="lf-accrual-start" v-model="form.startOn" :label="t('librefinance', 'Start date')"
          :disabled="!manager || busy" />
        <LfSelect v-for="field in fields" :id="'lf-accrual-' + field.key" :key="field.key" v-model="form[field.key]"
          :label="field.label" :options="field.options" :disabled="!manager || busy" />
        <p class="lf-dialog-help">
          {{ t('librefinance', 'Without this account, documents issued before the start date stay on the cash basis. With it, what was still open the day before the start enters the opening balance, and its payment only settles it.') }}
        </p>
        <div v-if="manager" class="lf-form-actions">
          <NcButton v-if="settings.enabled" variant="tertiary" :disabled="busy" @click="turnOff">
            {{ t('librefinance', 'Stop using') }}
          </NcButton>
          <NcButton variant="primary" type="submit" :disabled="!valid || busy">{{ t('librefinance', 'Save') }}</NcButton>
        </div>
      </form>
      <section v-if="settings?.enabled" data-testid="accrual-pending">
        <h4 class="lf-dialog-section-heading">{{ t('librefinance', 'Documents waiting to be posted') }}</h4>
        <p v-if="!pending.length && !loading" class="lf-dialog-help" role="status">
          {{ t('librefinance', 'None: the ledger has every document since the start date.') }}
        </p>
        <template v-else>
          <ul class="lf-accrual-pending">
            <li v-for="item in pending" :key="item.invoiceId" data-testid="accrual-pending-item">
              <div>
                <strong>{{ item.number }}</strong>
                <span class="lf-muted"> · {{ formatLedgerDate(item.issueOn) }}<template v-if="item.contactName"> · {{ item.contactName }}</template></span>
                <p class="lf-dialog-help">{{ accrualReason(item.reason) }}</p>
              </div>
              <span :class="item.kind === 'invoice' ? 'lf-amount-in' : 'lf-amount-out'">{{ w.money(item.totalMinor, item) }}</span>
            </li>
          </ul>
          <div class="lf-form-actions">
            <NcButton v-if="nextAfterId" variant="tertiary" :disabled="busy" @click="more">{{ t('librefinance', 'Load more') }}</NcButton>
            <NcButton v-if="w.writable.value" variant="secondary" :disabled="busy" @click="postAll">
              {{ t('librefinance', 'Post now') }}
            </NcButton>
          </div>
        </template>
      </section>
    </div>
  </NcDialog>
</template>
<style scoped>
.lf-accrual-pending { display: grid; gap: 8px; margin: 0; padding: 0; list-style: none; }
.lf-accrual-pending li { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 8px 12px; border: 1px solid var(--color-border); border-radius: var(--border-radius-element, 8px); }
.lf-accrual-pending li > div { min-width: 0; overflow-wrap: anywhere; }
.lf-accrual-pending li > span { flex-shrink: 0; }
</style>
