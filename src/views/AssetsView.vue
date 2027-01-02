<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, onBeforeUnmount, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import EvidenceLinkPanel from '../components/EvidenceLinkPanel.vue'
import LfDateField from '../components/LfDateField.vue'
import LfPageHeader from '../components/LfPageHeader.vue'
import LfSelect from '../components/LfSelect.vue'
import { accrualAccountOptions } from '../accruals.js'
import { assetChanges, assetConditions, assetError, assetMovement, assetSituations, assetStatus, disposalResult } from '../assets.js'
import { movementCategoryOptions } from '../categories.js'
import { businessToday, formatLedgerDate } from '../date.js'
import { parseContextMoney } from '../money.js'
import { financeApi, financeError } from '../services/api.js'

const w = inject('lfWorkspace')
const { activeId, manager, writable, money, space, accounts, categoryRecords } = w
// The shell mounts this view again for another workspace.
const spaceId = Number(activeId.value)
const assets = ref([])
const accountRows = ref([])
const chosen = ref(null)
const dialog = ref('') // new, move, end or depreciation
const form = ref({})
const plan = ref(null)
const month = ref(businessToday().slice(0, 7))
const busy = ref(true)
const error = ref('')
let alive = true

const api = (path, method = 'GET', body) => financeApi('librefinance', spaceId, path, method, body)
const amount = (minor, record = assets.value[0]) => money(minor, record)
const parse = text => Number(parseContextMoney(String(text || '0'), space.value, [], { allowZero: true }))
async function run(work) {
  busy.value = true
  error.value = ''
  try {
    await work()
  } catch (cause) {
    if (alive) error.value = assetError(cause?.response?.data?.error) || financeError(cause)
  } finally {
    if (alive) busy.value = false
  }
}
async function read() {
  const list = await api('/assets')
  const compared = await api('/asset-reconciliation')
  if (!alive) return
  assets.value = list.assets
  accountRows.value = compared.accounts
}
const differences = computed(() => accountRows.value.filter(row => row.differenceMinor !== 0))
const assetAccounts = computed(() => accrualAccountOptions(accounts.value, 'asset'))
const fundingAccounts = computed(() => [{ value: 0, label: t('librefinance', 'Nothing to post: it is already in the ledger') },
  ...(accounts.value || []).filter(a => a.active && a.kind !== 'group').map(a => ({ value: Number(a.id), label: a.code + ' · ' + a.name }))])
const proceedsAccounts = computed(() => (accounts.value || []).filter(a => a.active && a.kind !== 'group' && a.class === 'asset')
  .map(a => ({ value: Number(a.id), label: a.code + ' · ' + a.name })))
const expenseCategories = computed(() => movementCategoryOptions(categoryRecords.value, 'out'))
const result = computed(() => {
  if (dialog.value !== 'end') return null
  try {
    return disposalResult(chosen.value, form.value.kind === 'sale' ? parse(form.value.proceeds) : 0)
  } catch { return null }
})
const resultCategories = computed(() => movementCategoryOptions(categoryRecords.value, result.value > 0 ? 'in' : 'out'))

function openNew() {
  error.value = ''
  form.value = { name: '', reference: '', location: '', responsible: '', condition: '', situation: '', cost: '', residual: '', lifeMonths: '60', acquiredOn: businessToday(),
    inServiceOn: businessToday(), assetAccountId: 0, accumulatedAccountId: 0, categoryId: 0, fundingAccountId: 0, opening: '', openingMonths: '0',
    postOn: businessToday(), operationKey: 'asset:' + crypto.randomUUID() }
  dialog.value = 'new'
}
const register = () => run(async () => {
  const f = form.value
  await api('/assets', 'POST', { name: f.name, reference: f.reference, location: f.location, responsible: f.responsible, condition: f.condition, situation: f.situation, costMinor: parse(f.cost),
    residualMinor: parse(f.residual), lifeMonths: Number(f.lifeMonths), acquiredOn: f.acquiredOn, inServiceOn: f.inServiceOn,
    assetAccountId: Number(f.assetAccountId), accumulatedAccountId: Number(f.accumulatedAccountId), categoryId: Number(f.categoryId),
    fundingAccountId: Number(f.fundingAccountId), openingMinor: parse(f.opening), openingMonths: Number(f.openingMonths || 0),
    postOn: f.fundingAccountId ? f.postOn : '', operationKey: f.operationKey })
  dialog.value = ''
  await read()
})
const open = id => run(async () => { const asset = await api('/assets/' + id); if (alive) chosen.value = asset })
function openMove() {
  form.value = { name: chosen.value.name, reference: chosen.value.reference || '', location: chosen.value.location || '',
    responsible: chosen.value.responsible || '', condition: chosen.value.condition || '', situation: chosen.value.situation || '', movedOn: businessToday(), note: '' }
  dialog.value = 'move'
}
const act = (path, method, body = {}) => run(async () => {
  const asset = await api('/assets/' + chosen.value.id + path, method, { expectedRevision: chosen.value.revision, ...body })
  if (!alive) return
  chosen.value = asset.status === 'removed' ? null : asset
  dialog.value = ''
  await read()
})
const move = () => act('', 'PUT', form.value)
function openEnd() {
  form.value = { kind: 'sale', endedOn: businessToday(), proceeds: '', proceedsAccountId: 0, categoryId: 0, note: '' }
  dialog.value = 'end'
}
const end = () => act('/disposal', 'POST', { kind: form.value.kind, endedOn: form.value.endedOn, note: form.value.note,
  proceedsMinor: form.value.kind === 'sale' ? parse(form.value.proceeds) : 0,
  proceedsAccountId: form.value.kind === 'sale' ? Number(form.value.proceedsAccountId) : 0,
  categoryId: result.value ? Number(form.value.categoryId) : 0 })
const remove = () => run(async () => {
  await api('/assets/' + chosen.value.id + '?expectedRevision=' + chosen.value.revision, 'DELETE')
  if (!alive) return
  chosen.value = null
  await read()
})
const preview = () => run(async () => {
  plan.value = null
  const read = await api('/asset-depreciation?through=' + month.value)
  if (alive) plan.value = read
})
function openDepreciation() { dialog.value = 'depreciation'; preview() }
const approve = () => run(async () => {
  await api('/asset-depreciation', 'POST', { through: plan.value.through, previewHash: plan.value.previewHash })
  dialog.value = ''
  await read()
})
const newest = computed(() => assets.value.map(asset => asset.depreciatedThrough).filter(Boolean).sort().at(-1) || '')
const undoNewest = () => run(async () => { await api('/asset-depreciation/undo', 'POST', { month: newest.value }); await read() })
run(read)
onBeforeUnmount(() => { alive = false })
</script>

<template>
  <section data-testid="assets-view">
    <LfPageHeader :title="t('librefinance', 'Fixed assets')" :description="t('librefinance', 'What the organization owns, where it is, who answers for it and what it is worth in the books.')">
      <template #actions>
        <NcButton v-if="assets.length" variant="secondary" :disabled="busy" data-testid="asset-depreciation" @click="openDepreciation">{{ t('librefinance', 'Depreciation') }}</NcButton>
        <NcButton v-if="writable" variant="primary" :disabled="busy" data-testid="asset-new" @click="openNew">{{ t('librefinance', 'New asset') }}</NcButton>
      </template>
    </LfPageHeader>
    <NcNoteCard v-if="error && !dialog" type="error" role="alert">{{ error }}</NcNoteCard>
    <NcNoteCard v-if="differences.length" type="warning" data-testid="asset-differences">
      <p>{{ t('librefinance', 'The register and the ledger differ. An entry was probably posted in these accounts outside the register:') }}</p>
      <ul><li v-for="row in differences" :key="row.accountId">{{ row.name }}: {{ amount(row.differenceMinor) }}</li></ul>
    </NcNoteCard>
    <div v-if="busy && !assets.length" class="lf-loading" role="status"><NcLoadingIcon :size="30" /></div>
    <div v-else-if="assets.length" class="lf-table-scroll"><table class="lf-data-table">
      <thead><tr>
        <th>{{ t('librefinance', 'Asset') }}</th><th>{{ t('librefinance', 'Location') }}</th><th>{{ t('librefinance', 'Responsible') }}</th>
        <th class="lf-numeric">{{ t('librefinance', 'Cost') }}</th><th class="lf-numeric">{{ t('librefinance', 'Depreciated') }}</th>
        <th class="lf-numeric">{{ t('librefinance', 'Book value') }}</th>
      </tr></thead>
      <tbody><tr v-for="asset in assets" :key="asset.id" data-testid="asset-row">
        <td><NcButton variant="tertiary" :disabled="busy" @click="open(asset.id)">{{ asset.name }}</NcButton>
          <small v-if="asset.reference">{{ asset.reference }}</small>
          <small v-if="asset.status !== 'active'" class="lf-state">{{ assetStatus(asset.status) }}</small></td>
        <td>{{ asset.location }}<small v-if="asset.situation && asset.situation !== 'in_use'" class="lf-state">{{ assetSituations().find(option => option.value === asset.situation)?.label }}</small></td><td>{{ asset.responsible }}</td>
        <td class="lf-numeric">{{ amount(asset.costMinor, asset) }}</td>
        <td class="lf-numeric">{{ amount(asset.accumulatedMinor, asset) }}</td>
        <td class="lf-numeric"><strong>{{ asset.status === 'active' ? amount(asset.bookMinor, asset) : '—' }}</strong></td>
      </tr></tbody>
    </table></div>
    <NcEmptyContent v-else-if="!error" :name="t('librefinance', 'No fixed assets yet')" />

    <NcDialog v-if="chosen && !['move', 'end'].includes(dialog)" size="large" content-classes="lf-finance-dialog-content" open :name="chosen.name" @update:open="chosen = null">
      <div class="lf-dialog-form" data-testid="asset-detail">
        <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
        <p>{{ assetStatus(chosen.status) }}<template v-if="chosen.endedOn"> · {{ formatLedgerDate(chosen.endedOn) }}</template><template v-if="chosen.reference"> · {{ chosen.reference }}</template></p>
        <p v-if="chosen.condition || chosen.situation">{{ assetConditions().find(option => option.value === (chosen.condition || ''))?.label }} · {{ assetSituations().find(option => option.value === (chosen.situation || ''))?.label }}</p>
        <dl class="lf-report-metrics">
          <div><dt>{{ t('librefinance', 'Cost') }}</dt><dd>{{ amount(chosen.costMinor, chosen) }}</dd></div>
          <div><dt>{{ t('librefinance', 'Residual value') }}</dt><dd>{{ amount(chosen.residualMinor, chosen) }}</dd></div>
          <div><dt>{{ t('librefinance', 'Depreciated') }}</dt><dd>{{ amount(chosen.accumulatedMinor, chosen) }}</dd></div>
          <div><dt>{{ t('librefinance', 'Useful life') }}</dt><dd>{{ t('librefinance', '{used} of {total} months', { used: chosen.depreciatedMonths, total: chosen.lifeMonths }, { escape: false, sanitize: false }) }}</dd></div>
        </dl>
        <h3>{{ t('librefinance', 'History') }}</h3>
        <div class="lf-table-scroll"><table class="lf-data-table"><tbody>
          <tr v-for="item in chosen.movements" :key="item.id">
            <td>{{ formatLedgerDate(item.effectiveOn) }}</td>
            <td>{{ assetMovement(item.kind) }} <small v-if="item.undoneOn" class="lf-state">{{ t('librefinance', 'Undone') }}</small></td>
            <td><div v-for="change in assetChanges(item.changes)" :key="change">{{ change }}</div>{{ item.note }}</td><td class="lf-numeric">{{ ['transfer', 'update'].includes(item.kind) ? '' : amount(item.amountMinor, chosen) }}</td>
          </tr>
        </tbody></table></div>
        <details data-testid="asset-files">
          <summary>{{ t('librefinance', 'Files') }}</summary>
          <EvidenceLinkPanel :key="chosen.id" :space-id="spaceId" subject-type="asset" :subject-id="'asset:' + chosen.id"
            :subject-label="chosen.name" :can-link="writable" :can-revoke="manager" />
        </details>
        <div class="lf-form-actions">
          <template v-if="chosen.status === 'active'">
            <NcButton v-if="writable" variant="secondary" :disabled="busy" data-testid="asset-move" @click="openMove">{{ t('librefinance', 'Edit or transfer') }}</NcButton>
            <NcButton v-if="manager" variant="secondary" :disabled="busy" data-testid="asset-end" @click="openEnd">{{ t('librefinance', 'Sell or write off') }}</NcButton>
            <NcButton v-if="manager && chosen.depreciatedMonths === chosen.openingMonths" variant="error" :disabled="busy" @click="remove">{{ t('librefinance', 'Remove and reverse its entry') }}</NcButton>
          </template>
          <NcButton v-else-if="manager" variant="secondary" :disabled="busy" @click="act('/disposal/undo', 'POST')">{{ t('librefinance', 'Undo and use again') }}</NcButton>
        </div>
      </div>
    </NcDialog>

    <NcDialog v-if="dialog === 'new'" size="large" content-classes="lf-finance-dialog-content" open :name="t('librefinance', 'New asset')" @update:open="dialog = ''">
      <form class="lf-dialog-form" data-testid="asset-form" @submit.prevent="register">
        <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
        <NcTextField v-model="form.name" :label="t('librefinance', 'Name')" required maxlength="160" />
        <div class="lf-filter-row">
          <NcTextField v-model="form.cost" :label="t('librefinance', 'Cost')" inputmode="decimal" required />
          <NcTextField v-model="form.residual" :label="t('librefinance', 'Residual value')" inputmode="decimal" />
          <NcTextField v-model="form.lifeMonths" :label="t('librefinance', 'Useful life in months')" type="number" min="1" max="1200" required />
        </div>
        <p class="lf-muted">{{ t('librefinance', 'Ask an accountant for the useful life and the residual value. The month the asset enters service counts as a whole month.') }}</p>
        <div class="lf-filter-row">
          <LfDateField id="lf-asset-acquired" v-model="form.acquiredOn" :label="t('librefinance', 'Acquired on')" required />
          <LfDateField id="lf-asset-service" v-model="form.inServiceOn" :label="t('librefinance', 'In service since')" required />
        </div>
        <div class="lf-filter-row">
          <NcTextField v-model="form.reference" :label="t('librefinance', 'Tag or serial number')" maxlength="64" />
          <NcTextField v-model="form.location" :label="t('librefinance', 'Location')" maxlength="160" />
          <NcTextField v-model="form.responsible" :label="t('librefinance', 'Responsible')" maxlength="160" />
        </div>
        <div class="lf-filter-row">
          <LfSelect id="lf-asset-condition" v-model="form.condition" :label="t('librefinance', 'State of conservation')" :options="assetConditions()" />
          <LfSelect id="lf-asset-situation" v-model="form.situation" :label="t('librefinance', 'Situation')" :options="assetSituations()" />
        </div>
        <LfSelect id="lf-asset-account" v-model="form.assetAccountId" :label="t('librefinance', 'Asset account')" :options="assetAccounts" />
        <LfSelect id="lf-asset-accumulated" v-model="form.accumulatedAccountId" :label="t('librefinance', 'Accumulated depreciation account')" :options="assetAccounts" />
        <LfSelect id="lf-asset-category" v-model="form.categoryId" :label="t('librefinance', 'Depreciation category')" :options="expenseCategories" />
        <LfSelect id="lf-asset-funding" v-model="form.fundingAccountId" :label="t('librefinance', 'Post the cost against')" :options="fundingAccounts" />
        <LfDateField v-if="form.fundingAccountId" id="lf-asset-post" v-model="form.postOn" :label="t('librefinance', 'Date of the entry')" required />
        <details>
          <summary>{{ t('librefinance', 'Already depreciated before') }}</summary>
          <div class="lf-filter-row">
            <NcTextField v-model="form.opening" :label="t('librefinance', 'Depreciation already recorded')" inputmode="decimal" />
            <NcTextField v-model="form.openingMonths" :label="t('librefinance', 'Months already used')" type="number" min="0" />
          </div>
        </details>
        <div class="lf-form-actions"><NcButton variant="primary" type="submit" data-testid="asset-save"
          :disabled="busy || !form.assetAccountId || !form.accumulatedAccountId || !form.categoryId">{{ t('librefinance', 'Register asset') }}</NcButton></div>
      </form>
    </NcDialog>

    <NcDialog v-if="dialog === 'move'" content-classes="lf-finance-dialog-content" open :name="t('librefinance', 'Edit or transfer')" @update:open="dialog = ''">
      <form class="lf-dialog-form" @submit.prevent="move">
        <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
        <NcTextField v-model="form.name" :label="t('librefinance', 'Name')" required maxlength="160" />
        <NcTextField v-model="form.reference" :label="t('librefinance', 'Tag or serial number')" maxlength="64" />
        <NcTextField v-model="form.location" :label="t('librefinance', 'Location')" maxlength="160" />
        <NcTextField v-model="form.responsible" :label="t('librefinance', 'Responsible')" maxlength="160" />
        <div class="lf-filter-row">
          <LfSelect id="lf-asset-move-condition" v-model="form.condition" :label="t('librefinance', 'State of conservation')" :options="assetConditions()" />
          <LfSelect id="lf-asset-move-situation" v-model="form.situation" :label="t('librefinance', 'Situation')" :options="assetSituations()" />
        </div>
        <LfDateField id="lf-asset-moved" v-model="form.movedOn" :label="t('librefinance', 'Date')" required />
        <NcTextField v-model="form.note" :label="t('librefinance', 'Note')" maxlength="400" />
        <div class="lf-form-actions"><NcButton variant="primary" type="submit" :disabled="busy">{{ t('librefinance', 'Save') }}</NcButton></div>
      </form>
    </NcDialog>

    <NcDialog v-if="dialog === 'end'" content-classes="lf-finance-dialog-content" open :name="t('librefinance', 'Sell or write off')" @update:open="dialog = ''">
      <form class="lf-dialog-form" data-testid="asset-end-form" @submit.prevent="end">
        <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
        <LfSelect id="lf-asset-end-kind" v-model="form.kind" :label="t('librefinance', 'Type')"
          :options="[{ value: 'sale', label: t('librefinance', 'Sale') }, { value: 'write_off', label: t('librefinance', 'Write-off') }]" />
        <LfDateField id="lf-asset-ended" v-model="form.endedOn" :label="t('librefinance', 'Date')" required />
        <template v-if="form.kind === 'sale'">
          <NcTextField v-model="form.proceeds" :label="t('librefinance', 'Sale amount')" inputmode="decimal" required />
          <LfSelect id="lf-asset-proceeds" v-model="form.proceedsAccountId" :label="t('librefinance', 'Received in')" :options="proceedsAccounts" />
        </template>
        <p v-if="result !== null" role="status">{{ result >= 0 ? t('librefinance', 'Gain: {amount}', { amount: amount(result, chosen) }, { escape: false, sanitize: false })
          : t('librefinance', 'Loss: {amount}', { amount: amount(-result, chosen) }, { escape: false, sanitize: false }) }}</p>
        <LfSelect v-if="result" id="lf-asset-result" v-model="form.categoryId" :label="t('librefinance', 'Category of the gain or loss')" :options="resultCategories" />
        <NcTextField v-model="form.note" :label="t('librefinance', 'Reason')" maxlength="1000" />
        <div class="lf-form-actions"><NcButton variant="error" type="submit" :disabled="busy || result === null">{{ t('librefinance', 'Confirm') }}</NcButton></div>
      </form>
    </NcDialog>

    <NcDialog v-if="dialog === 'depreciation'" size="large" content-classes="lf-finance-dialog-content" open :name="t('librefinance', 'Depreciation')" @update:open="dialog = ''">
      <div class="lf-dialog-form" data-testid="asset-plan">
        <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
        <form class="lf-filter-row" @submit.prevent="preview">
          <NcTextField v-model="month" type="month" :max="businessToday().slice(0, 7)" :label="t('librefinance', 'Through')" required />
          <NcButton variant="secondary" type="submit" :disabled="busy">{{ t('librefinance', 'Preview') }}</NcButton>
        </form>
        <template v-if="plan">
          <div v-if="plan.entries.length" class="lf-table-scroll"><table class="lf-data-table"><tbody v-for="entry in plan.entries" :key="entry.month + entry.categoryId + ':' + entry.accumulatedAccountId">
            <tr><th scope="row">{{ formatLedgerDate(entry.postingDate) }}</th><td class="lf-numeric"><strong>{{ amount(entry.amountMinor, plan) }}</strong></td></tr>
            <tr v-for="part in entry.assets" :key="part.assetId"><td>{{ part.name }}</td><td class="lf-numeric">{{ amount(part.amountMinor, plan) }}</td></tr>
          </tbody></table></div>
          <p v-else>{{ t('librefinance', 'There is nothing to depreciate.') }}</p>
          <div v-if="manager" class="lf-form-actions">
            <NcButton v-if="newest" variant="tertiary" :disabled="busy" @click="undoNewest">{{ t('librefinance', 'Undo {month}', { month: newest }, { escape: false, sanitize: false }) }}</NcButton>
            <NcButton variant="primary" :disabled="busy || !plan.entries.length" data-testid="asset-approve" @click="approve">
              {{ t('librefinance', 'Approve and post {amount}', { amount: amount(plan.totalMinor, plan) }, { escape: false, sanitize: false }) }}
            </NcButton>
          </div>
        </template>
      </div>
    </NcDialog>
  </section>
</template>
<style scoped>
/* A dialog lives outside the app container, where the shared table styles do not reach. */
.lf-dialog-form table { width: 100%; border-collapse: collapse; }
.lf-dialog-form :is(th, td) { padding: 6px 10px; border-bottom: 1px solid var(--color-border); text-align: start; }
.lf-dialog-form .lf-numeric { text-align: end; font-variant-numeric: tabular-nums; }
</style>
