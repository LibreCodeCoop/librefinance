<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import LfSelect from './LfSelect.vue'
import { budgetError, budgetLines, budgetPeriod, budgetState, budgetTexts } from '../budgets.js'
import { categoryIndex, categoryPath, movementCategoryOptions } from '../categories.js'
import { businessToday } from '../date.js'
import { projectedMonthLabel } from '../projectedCashFlow.js'
import { parseContextMoney } from '../money.js'
import { financeApi, financeError } from '../services/api.js'

const w = inject('lfWorkspace')
const { activeId, manager, money } = w
const budgets = ref([])
const budgetId = ref(0)
const detail = ref(null)
const comparison = ref(null)
const basis = ref('accrual')
const month = ref('')
const dimensions = ref([])
const values = ref([])
const busy = ref(false)
const error = ref('')
const mode = ref('') // new, edit or delete
const form = ref({})
let generation = 0

const thisYear = Number(businessToday().slice(0, 4))
const statuses = { draft: t('librefinance', 'Draft'), approved: t('librefinance', 'Approved'), replaced: t('librefinance', 'Replaced') }
const budgetOptions = computed(() => budgets.value.map(b => ({ value: b.id,
  label: b.label + ' · ' + b.firstMonth.slice(0, 4) + ' · ' + t('librefinance', 'Version {number}', { number: b.version }, { escape: false, sanitize: false }) + ' · ' + statuses[b.status] })))
const budget = computed(() => budgets.value.find(b => b.id === Number(budgetId.value)) ?? null)
const monthOptions = computed(() => [{ value: '', label: t('librefinance', 'Whole year') },
  ...(comparison.value?.months ?? []).map(value => ({ value, label: projectedMonthLabel(value) }))])
const rows = computed(() => budgetPeriod(comparison.value, month.value))
const total = direction => month.value
  ? rows.value.filter(row => row.direction === direction).reduce((sum, row) => sum + row.cell.actualMinor, 0)
  : comparison.value.totals[direction].actualMinor
const planned = direction => {
  const cells = rows.value.filter(row => row.direction === direction && row.cell.budgetMinor !== null)
  return cells.length ? cells.reduce((sum, row) => sum + row.cell.budgetMinor, 0) : null
}
// Open bills are told apart from the actual amounts on the cash basis only.
const showsCommitted = computed(() => comparison.value?.totals.expense.committedMinor != null || comparison.value?.totals.income.committedMinor != null)
const committed = direction => rows.value.filter(row => row.direction === direction).reduce((sum, row) => sum + (row.cell.committedMinor ?? 0), 0)
const amount = minor => minor === null ? '—' : money(minor, comparison.value.budget)
const index = computed(() => categoryIndex(w.categoryRecords.value))
const nameOf = row => {
  const category = index.value.get(row.categoryId)
  const name = category ? categoryPath(category, index.value) : t('librefinance', 'Unclassified')
  if (!budget.value?.dimensionId) return name
  return name + ' · ' + (values.value.find(value => Number(value.id) === row.valueId)?.label ?? t('librefinance', 'Without dimension'))
}
const categoryChoices = computed(() => [...movementCategoryOptions(w.categoryRecords.value, 'out'),
  ...movementCategoryOptions(w.categoryRecords.value, 'in')])
const valueOptions = computed(() => values.value.map(value => ({ value: Number(value.id), label: value.label })))
const copyOptions = [{ value: '', label: t('librefinance', 'Start empty') },
  { value: 'current', label: t('librefinance', 'Copy the approved budget of this year') },
  { value: 'previous_budget', label: t('librefinance', 'Copy the budget of the year before') },
  { value: 'previous_actual', label: t('librefinance', 'Copy what happened in the year before') }]
const yearOptions = [thisYear - 1, thisYear, thisYear + 1].map(value => ({ value, label: String(value) }))

const api = (path, method = 'GET', body) => financeApi('librefinance_reports', Number(activeId.value), path, method, body)
/** Every page of a dimension list. */
async function pages(path, key, current) {
  const found = []
  for (let after = 0; after !== null && current();) {
    const page = await api(path + (after ? (path.includes('?') ? '&' : '?') + 'afterId=' + after : ''))
    found.push(...(page[key] ?? []))
    after = page.nextAfterId || null
  }
  return found
}
/** Runs one request at a time and ignores its answer after the workspace changed. */
async function run(work) {
  const token = ++generation
  busy.value = true
  error.value = ''
  try {
    return await work(() => token === generation)
  } catch (cause) {
    if (token === generation) error.value = budgetError(cause?.response?.data?.error) || financeError(cause)
  } finally {
    if (token === generation) busy.value = false
  }
}
async function readList(current, select) {
  const list = (await api('/budgets')).budgets
  if (!current()) return
  budgets.value = list
  budgetId.value = list.some(b => b.id === select) ? select
    : (list.find(b => b.status === 'approved') ?? list[0])?.id ?? 0
  await readBudget(current)
}
async function readBudget(current) {
  const chosen = budget.value
  detail.value = null
  if (!chosen) { comparison.value = null; return }
  if (chosen.dimensionId) {
    basis.value = 'accrual'
    const found = await pages('/dimensions/' + chosen.dimensionId + '/values?includeArchived=1', 'values', current)
    if (!current()) return
    values.value = found
  }
  const read = await api('/budgets/' + chosen.id)
  const compared = await api('/budgets/' + chosen.id + '/comparison?basis=' + basis.value)
  if (!current()) return
  detail.value = read
  comparison.value = compared
  if (month.value && !compared.months.includes(month.value)) month.value = ''
}
const reload = (select = Number(budgetId.value)) => run(current => readList(current, select))
function choose(id) { budgetId.value = id; mode.value = ''; run(readBudget) }
function chooseBasis(value) { basis.value = value; run(readBudget) }

async function beginNew() {
  mode.value = 'new'
  form.value = { label: t('librefinance', 'Budget'), year: thisYear, dimensionId: 0, warnPercent: '80', copyFrom: '' }
  await run(async current => {
    const found = await pages('/dimensions', 'definitions', current)
    if (current()) dimensions.value = found.filter(d => d.status === 'active')
  })
}
const create = () => run(async current => {
  const created = await api('/budgets', 'POST', { firstMonth: form.value.year + '-01', label: form.value.label,
    dimensionId: Number(form.value.dimensionId), warnPercent: Number(form.value.warnPercent), copyFrom: form.value.copyFrom })
  if (!current()) return
  mode.value = ''
  await readList(current, created.id)
})
function beginEdit(row = null) {
  mode.value = 'edit'
  form.value = { categoryId: row?.categoryId ?? 0, valueId: row?.valueId ?? 0, texts: detail.value.months.map(() => '') }
  if (row) fill()
}
function fill() {
  form.value.texts = budgetTexts(detail.value.months, detail.value.lines, Number(form.value.categoryId),
    Number(form.value.valueId), minor => w.amountInput(minor, detail.value))
}
const repeat = () => { form.value.texts = form.value.texts.map(() => form.value.texts[0]) }
const save = () => run(async current => {
  const lines = budgetLines(detail.value.months, form.value.texts, Number(form.value.categoryId), Number(form.value.valueId),
    text => Number(parseContextMoney(text, w.space.value, [detail.value], { allowZero: true })))
  await api('/budgets/' + detail.value.id, 'PUT', { expectedRevision: detail.value.revision, label: detail.value.label,
    warnPercent: detail.value.warnPercent, lines })
  if (!current()) return
  mode.value = ''
  await readList(current, Number(budgetId.value))
})
const approve = () => run(async current => {
  await api('/budgets/' + detail.value.id + '/approve', 'POST', { expectedRevision: detail.value.revision })
  if (current()) await readList(current, Number(budgetId.value))
})
const remove = () => run(async current => {
  await api('/budgets/' + detail.value.id + '?expectedRevision=' + detail.value.revision, 'DELETE')
  if (!current()) return
  mode.value = ''
  await readList(current, 0)
})
const draft = computed(() => Boolean(manager.value) && detail.value?.status === 'draft')
const editable = row => draft.value && row.categoryId > 0 && (!budget.value.dimensionId || row.valueId !== null)

watch(activeId, () => {
  generation++
  budgets.value = []
  budgetId.value = 0
  detail.value = comparison.value = null
  values.value = []
  mode.value = ''
  reload()
})
reload()
onBeforeUnmount(() => { generation++ })
</script>

<template>
  <section data-testid="budget-report" :aria-label="t('librefinance', 'Budget and actual')">
    <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
    <div class="lf-filter-row">
      <LfSelect v-if="budgets.length" id="lf-budget" :model-value="budgetId" :label="t('librefinance', 'Budget')"
        :options="budgetOptions" :disabled="busy" @update:model-value="choose" />
      <LfSelect v-if="comparison" id="lf-budget-month" v-model="month" :label="t('librefinance', 'Period')" :options="monthOptions" />
      <LfSelect v-if="comparison && !budget?.dimensionId" id="lf-budget-basis" :model-value="basis" :label="t('librefinance', 'Basis')" :disabled="busy"
        :options="[{ value: 'accrual', label: t('librefinance', 'Accrual basis') }, { value: 'cash', label: t('librefinance', 'Cash basis') }]"
        @update:model-value="chooseBasis" />
      <NcButton v-if="manager" variant="secondary" :disabled="busy" data-testid="budget-new" @click="beginNew">
        {{ t('librefinance', 'New budget') }}
      </NcButton>
    </div>
    <form v-if="mode === 'new'" class="lf-dialog-form" data-testid="budget-new-form" @submit.prevent="create">
      <h3>{{ t('librefinance', 'New budget') }}</h3>
      <NcTextField v-model="form.label" :label="t('librefinance', 'Name')" required maxlength="120" />
      <LfSelect id="lf-budget-year" v-model="form.year" :label="t('librefinance', 'Year')" :options="yearOptions" />
      <LfSelect id="lf-budget-copy" v-model="form.copyFrom" :label="t('librefinance', 'Starting point')" :options="copyOptions" />
      <LfSelect v-if="dimensions.length" id="lf-budget-dimension" v-model="form.dimensionId" :label="t('librefinance', 'Divide by')"
        :options="[{ value: 0, label: t('librefinance', 'Categories only') }, ...dimensions.map(d => ({ value: Number(d.id), label: d.label }))]" />
      <NcTextField v-model="form.warnPercent" type="number" min="1" max="100" required
        :label="t('librefinance', 'Warn when an expense reaches this percentage of the budget')" />
      <div class="lf-form-actions">
        <NcButton variant="tertiary" :disabled="busy" @click="mode = ''">{{ t('librefinance', 'Cancel') }}</NcButton>
        <NcButton variant="primary" type="submit" :disabled="busy">{{ t('librefinance', 'Create draft') }}</NcButton>
      </div>
    </form>
    <form v-else-if="mode === 'edit'" class="lf-dialog-form" data-testid="budget-edit-form" @submit.prevent="save">
      <h3>{{ t('librefinance', 'Plan a category') }}</h3>
      <p class="lf-muted">{{ t('librefinance', 'An empty month has no budget. Zero means that nothing should be spent.') }}</p>
      <LfSelect id="lf-budget-category" v-model="form.categoryId" :label="t('librefinance', 'Category')" :options="categoryChoices" @update:model-value="fill" />
      <LfSelect v-if="budget?.dimensionId" id="lf-budget-value" v-model="form.valueId" :label="t('librefinance', 'Dimension value')" :options="valueOptions" @update:model-value="fill" />
      <div class="lf-budget-months">
        <NcTextField v-for="(name, i) in detail.months" :key="name" v-model="form.texts[i]" inputmode="decimal"
          :label="projectedMonthLabel(name)" />
      </div>
      <div class="lf-form-actions">
        <NcButton variant="tertiary" :disabled="busy || !form.texts[0]" @click="repeat">{{ t('librefinance', 'Repeat the first month') }}</NcButton>
        <NcButton variant="tertiary" :disabled="busy" @click="mode = ''">{{ t('librefinance', 'Cancel') }}</NcButton>
        <NcButton variant="primary" type="submit" data-testid="budget-save"
          :disabled="busy || !form.categoryId || (Boolean(budget?.dimensionId) && !form.valueId)">{{ t('librefinance', 'Save') }}</NcButton>
      </div>
    </form>
    <NcNoteCard v-else-if="mode === 'delete'" type="warning">
      <p>{{ t('librefinance', 'Delete this draft? Approved versions are kept.') }}</p>
      <div class="lf-form-actions">
        <NcButton variant="tertiary" :disabled="busy" @click="mode = ''">{{ t('librefinance', 'Cancel') }}</NcButton>
        <NcButton variant="error" :disabled="busy" @click="remove">{{ t('librefinance', 'Delete draft') }}</NcButton>
      </div>
    </NcNoteCard>
    <div v-if="draft && !mode" class="lf-form-actions">
      <NcButton variant="secondary" :disabled="busy" data-testid="budget-plan" @click="beginEdit()">{{ t('librefinance', 'Plan a category') }}</NcButton>
      <NcButton variant="tertiary" :disabled="busy" @click="mode = 'delete'">{{ t('librefinance', 'Delete draft') }}</NcButton>
      <NcButton variant="primary" :disabled="busy || !detail.lines.length" data-testid="budget-approve" @click="approve">{{ t('librefinance', 'Approve budget') }}</NcButton>
    </div>
    <div v-if="busy && !comparison" class="lf-loading" role="status"><NcLoadingIcon :size="30" /><p>{{ t('librefinance', 'Calculating report…') }}</p></div>
    <template v-if="comparison">
      <NcNoteCard v-if="comparison.otherCurrencies.length" type="info">
        {{ t('librefinance', 'Entries in {currencies} are not part of this comparison.', { currencies: comparison.otherCurrencies.join(', ') }, { escape: false, sanitize: false }) }}
      </NcNoteCard>
      <div v-if="rows.length" class="lf-table-scroll"><table class="lf-data-table">
        <thead><tr>
          <th>{{ t('librefinance', 'Category') }}</th>
          <th class="lf-numeric">{{ t('librefinance', 'Budget') }}</th>
          <th class="lf-numeric">{{ t('librefinance', 'Actual') }}</th>
          <th class="lf-numeric">{{ t('librefinance', 'Difference') }}</th>
          <th class="lf-numeric">{{ t('librefinance', 'Used') }}</th>
          <template v-if="showsCommitted">
            <th class="lf-numeric">{{ t('librefinance', 'Still open') }}</th>
            <th class="lf-numeric">{{ t('librefinance', 'Available') }}</th>
          </template>
          <th v-if="draft">{{ t('librefinance', 'Actions') }}</th>
        </tr></thead>
        <tbody v-for="direction in ['income', 'expense']" :key="direction">
          <tr v-for="row in rows.filter(item => item.direction === direction)" :key="row.categoryId + ':' + row.valueId" data-testid="budget-row">
            <td>{{ nameOf(row) }}
              <small v-if="budgetState(row.cell.state)" class="lf-state" :class="{ 'lf-state-warning': row.cell.state !== 'no_budget' }">{{ budgetState(row.cell.state) }}</small></td>
            <td class="lf-numeric">{{ amount(row.cell.budgetMinor) }}</td>
            <td class="lf-numeric">{{ amount(row.cell.actualMinor) }}</td>
            <td class="lf-numeric">{{ amount(row.cell.differenceMinor) }}</td>
            <td class="lf-numeric">{{ row.cell.usedPercent === null ? '—' : row.cell.usedPercent + '%' }}</td>
            <template v-if="showsCommitted">
              <td class="lf-numeric">{{ amount(row.cell.committedMinor) }}</td>
              <td class="lf-numeric">{{ amount(row.cell.availableMinor) }}
                <small v-if="direction === 'expense' && row.cell.availableMinor < 0 && row.cell.state !== 'over'" class="lf-state lf-state-warning">{{ t('librefinance', 'Will exceed the budget') }}</small></td>
            </template>
            <td v-if="draft"><NcButton v-if="editable(row)" variant="tertiary" :disabled="busy" @click="beginEdit(row)">{{ t('librefinance', 'Edit') }}</NcButton></td>
          </tr>
          <tr :data-testid="'budget-total-' + direction">
            <th scope="row">{{ direction === 'income' ? t('librefinance', 'Total income') : t('librefinance', 'Total expenses') }}</th>
            <td class="lf-numeric"><strong>{{ amount(planned(direction)) }}</strong></td>
            <td class="lf-numeric"><strong>{{ amount(total(direction)) }}</strong></td>
            <td /><td />
            <template v-if="showsCommitted"><td class="lf-numeric"><strong>{{ amount(committed(direction)) }}</strong></td><td /></template>
            <td v-if="draft" />
          </tr>
        </tbody>
      </table></div>
      <NcEmptyContent v-else :name="t('librefinance', 'Nothing planned or recorded in this period')" />
      <p class="lf-muted">{{ t('librefinance', 'Actual amounts are those of the income and expense summary. Differences and percentages count only the months that have a budget.') }}</p>
      <p v-if="showsCommitted" class="lf-muted">{{ t('librefinance', 'Still open: bills not paid or received yet, in the month they are due. Overdue ones count in the current month.') }}</p>
    </template>
    <NcEmptyContent v-else-if="!busy && !error && !mode" :name="t('librefinance', 'No budget yet')"
      :description="t('librefinance', 'Plan revenue and expenses by month and compare them with what happens.')" />
  </section>
</template>

<style scoped>
.lf-budget-months { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 8px; }
</style>
