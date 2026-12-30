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
import LfContactSelect from '../components/LfContactSelect.vue'
import LfDateField from '../components/LfDateField.vue'
import LfPageHeader from '../components/LfPageHeader.vue'
import LfSelect from '../components/LfSelect.vue'
import { accrualAccountOptions } from '../accruals.js'
import { movementCategoryOptions } from '../categories.js'
import { businessToday, formatLedgerDate } from '../date.js'
import { loanError, loanEvent, loanStatus, monthlyRate, newestEvent, nextInstallment } from '../loans.js'
import { parseContextMoney } from '../money.js'
import { financeApi, financeError } from '../services/api.js'

const { activeId, manager, writable, money, space, accounts, categoryRecords } = inject('lfWorkspace')
// The shell mounts this view again for another workspace.
const spaceId = Number(activeId.value)
const loans = ref([])
const compared = ref([])
const chosen = ref(null)
const dialog = ref('') // new, pay, early or undo
const form = ref({})
const plan = ref(null)
const busy = ref(true)
const error = ref('')
let alive = true

const api = (path, method = 'GET', body) => financeApi('librefinance', spaceId, path, method, body)
const amount = (minor, record = chosen.value ?? loans.value[0]) => money(minor, record)
const parse = text => Number(parseContextMoney(String(text || '0'), space.value, [], { allowZero: true }))
async function run(work) {
  busy.value = true
  error.value = ''
  try {
    await work()
  } catch (cause) {
    if (alive) error.value = cause?.message === 'rate' ? loanError('invalid_loan_rate') : loanError(cause?.response?.data?.error) || financeError(cause)
  } finally {
    if (alive) busy.value = false
  }
}
async function read() {
  const list = await api('/loans')
  const ledger = await api('/loan-reconciliation')
  if (!alive) return
  loans.value = list.loans
  compared.value = ledger.accounts
}
const differences = computed(() => compared.value.filter(row => row.differenceMinor !== 0))
const liabilities = computed(() => accrualAccountOptions(accounts.value, 'liability'))
const feeAccounts = computed(() => accrualAccountOptions(accounts.value, 'expense', t('librefinance', 'The same account as the interest')))
const bankAccounts = computed(() => (accounts.value || []).filter(a => a.active && a.is_bank).map(a => ({ value: Number(a.id), label: a.name })))
const releaseAccounts = computed(() => [{ value: 0, label: t('librefinance', 'Nothing to post: the balance is already in the ledger') }, ...bankAccounts.value])
const expenseCategories = computed(() => movementCategoryOptions(categoryRecords.value, 'out'))
const next = computed(() => nextInstallment(chosen.value))
const newest = computed(() => newestEvent(chosen.value))

function openNew() {
  error.value = ''
  plan.value = null
  form.value = { name: '', contactId: 0, method: 'fixed', principal: '', rate: '', count: '12', fee: '', upfront: '', releasedOn: businessToday(),
    firstDueOn: businessToday(30), loanAccountId: 0, categoryId: 0, feeAccountId: 0, bankAccountId: 0, operationKey: 'loan:' + crypto.randomUUID() }
  dialog.value = 'new'
}
function terms() {
  const rate = monthlyRate(form.value.rate)
  if (rate === null) throw new Error('rate')
  return { method: form.value.method, principalMinor: parse(form.value.principal), monthlyRate: rate, count: Number(form.value.count),
    firstDueOn: form.value.firstDueOn, feeMinor: parse(form.value.fee) }
}
const preview = () => run(async () => {
  plan.value = null
  const read = await api('/loan-schedule?' + new URLSearchParams(terms()))
  if (alive) plan.value = read
})
const record = () => run(async () => {
  const f = form.value
  await api('/loans', 'POST', { ...terms(), name: f.name, contactId: Number(f.contactId) || 0, releasedOn: f.releasedOn, loanAccountId: Number(f.loanAccountId),
    categoryId: Number(f.categoryId), feeAccountId: Number(f.feeAccountId), bankAccountId: Number(f.bankAccountId),
    upfrontFeeMinor: f.bankAccountId ? parse(f.upfront) : 0, operationKey: f.operationKey })
  dialog.value = ''
  await read()
})
const open = id => run(async () => { const loan = await api('/loans/' + id); if (alive) chosen.value = loan })
function begin(kind) {
  error.value = ''
  form.value = { paidOn: businessToday(), bankAccountId: bankAccounts.value[0]?.value ?? 0, principal: '', interest: '', reduce: 'installment',
    operationKey: 'loan-' + kind + ':' + crypto.randomUUID() }
  dialog.value = kind
}
const act = (path, body) => run(async () => {
  const loan = await api('/loans/' + chosen.value.id + path, 'POST', body)
  if (!alive) return
  chosen.value = loan.status === 'removed' ? null : loan
  dialog.value = ''
  await read()
})
const pay = () => act('/payments', { installmentId: next.value.id, bankAccountId: Number(form.value.bankAccountId), paidOn: form.value.paidOn,
  operationKey: form.value.operationKey })
const payEarly = () => act('/early-payments', { principalMinor: parse(form.value.principal), interestMinor: parse(form.value.interest), reduce: form.value.reduce,
  bankAccountId: Number(form.value.bankAccountId), paidOn: form.value.paidOn, operationKey: form.value.operationKey })
const undo = () => act('/events/' + newest.value.id + '/undo', { expectedRevision: chosen.value.revision })
run(read)
onBeforeUnmount(() => { alive = false })
</script>

<template>
  <section data-testid="loans-view">
    <LfPageHeader :title="t('librefinance', 'Loans')" :description="t('librefinance', 'How much is still owed and how much of each payment is interest.')">
      <template #actions><NcButton v-if="writable" variant="primary" :disabled="busy" data-testid="loan-new" @click="openNew">{{ t('librefinance', 'New loan') }}</NcButton></template>
    </LfPageHeader>
    <NcNoteCard v-if="error && !dialog" type="error" role="alert">{{ error }}</NcNoteCard>
    <NcNoteCard v-if="differences.length" type="warning" data-testid="loan-differences">
      <p>{{ t('librefinance', 'What is owed and the ledger differ. An entry was probably posted in these accounts outside the loans:') }}</p>
      <ul><li v-for="row in differences" :key="row.accountId">{{ row.name }}: {{ amount(row.differenceMinor) }}</li></ul>
    </NcNoteCard>
    <div v-if="busy && !loans.length" class="lf-loading" role="status"><NcLoadingIcon :size="30" /></div>
    <div v-else-if="loans.length" class="lf-table-scroll"><table class="lf-data-table">
      <thead><tr>
        <th>{{ t('librefinance', 'Loan') }}</th><th>{{ t('librefinance', 'Next installment') }}</th>
        <th class="lf-numeric">{{ t('librefinance', 'Open installments') }}</th><th class="lf-numeric">{{ t('librefinance', 'Interest to come') }}</th>
        <th class="lf-numeric">{{ t('librefinance', 'Still owed') }}</th>
      </tr></thead>
      <tbody><tr v-for="loan in loans" :key="loan.id" data-testid="loan-row">
        <td><NcButton variant="tertiary" :disabled="busy" @click="open(loan.id)">{{ loan.name }}</NcButton>
          <small v-if="loan.status !== 'active'" class="lf-state">{{ loanStatus(loan.status) }}</small></td>
        <td>{{ loan.nextDueOn ? formatLedgerDate(loan.nextDueOn) : '—' }}</td>
        <td class="lf-numeric">{{ loan.openInstallments }}</td>
        <td class="lf-numeric">{{ amount(loan.futureInterestMinor, loan) }}</td>
        <td class="lf-numeric"><strong>{{ amount(loan.outstandingMinor, loan) }}</strong></td>
      </tr></tbody>
    </table></div>
    <NcEmptyContent v-else-if="!error" :name="t('librefinance', 'No loans yet')" />

    <NcDialog v-if="chosen && !dialog" size="large" content-classes="lf-finance-dialog-content" open :name="chosen.name" @update:open="chosen = null">
      <div class="lf-dialog-form" data-testid="loan-detail">
        <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
        <p>{{ loanStatus(chosen.status) }} · {{ t('librefinance', 'Still owed') }}: <strong>{{ amount(chosen.outstandingMinor) }}</strong></p>
        <div class="lf-form-actions">
          <NcButton v-if="writable && next" variant="primary" :disabled="busy" data-testid="loan-pay" @click="begin('pay')">{{ t('librefinance', 'Pay installment {number}', { number: next.number }, { escape: false, sanitize: false }) }}</NcButton>
          <NcButton v-if="manager && next" variant="secondary" :disabled="busy" data-testid="loan-early" @click="begin('early')">{{ t('librefinance', 'Pay early') }}</NcButton>
          <NcButton v-if="manager && newest" variant="tertiary" :disabled="busy" @click="begin('undo')">{{ newest.kind === 'release' ? t('librefinance', 'Remove the loan') : t('librefinance', 'Undo the newest payment') }}</NcButton>
        </div>
        <div class="lf-table-scroll"><table class="lf-data-table">
          <thead><tr><th>{{ t('librefinance', 'Installment') }}</th><th>{{ t('librefinance', 'Due date') }}</th><th class="lf-numeric">{{ t('librefinance', 'Principal') }}</th>
            <th class="lf-numeric">{{ t('librefinance', 'Interest') }}</th><th class="lf-numeric">{{ t('librefinance', 'Fees') }}</th>
            <th class="lf-numeric">{{ t('librefinance', 'Total') }}</th><th class="lf-numeric">{{ t('librefinance', 'Balance') }}</th></tr></thead>
          <tbody><tr v-for="item in chosen.installments" :key="item.id" data-testid="loan-installment">
            <td>{{ item.number }} <small v-if="item.status === 'paid'" class="lf-state">{{ t('librefinance', 'Paid') }}</small></td>
            <td>{{ formatLedgerDate(item.dueOn) }}</td><td class="lf-numeric">{{ amount(item.principalMinor) }}</td>
            <td class="lf-numeric">{{ amount(item.interestMinor) }}</td><td class="lf-numeric">{{ amount(item.feeMinor) }}</td>
            <td class="lf-numeric"><strong>{{ amount(item.totalMinor) }}</strong></td><td class="lf-numeric">{{ amount(item.balanceMinor) }}</td>
          </tr></tbody>
        </table></div>
        <h3>{{ t('librefinance', 'History') }}</h3>
        <ul><li v-for="event in chosen.events" :key="event.id">
          {{ formatLedgerDate(event.effectiveOn) }} · {{ loanEvent(event.kind) }} · {{ amount(event.principalMinor + (event.kind === 'release' ? 0 : event.interestMinor + event.feeMinor)) }}
          <small v-if="event.undoneOn" class="lf-state">{{ t('librefinance', 'Undone') }}</small>
        </li></ul>
      </div>
    </NcDialog>

    <NcDialog v-if="dialog === 'new'" size="large" content-classes="lf-finance-dialog-content" open :name="t('librefinance', 'New loan')" @update:open="dialog = ''">
      <form class="lf-dialog-form" data-testid="loan-form" @submit.prevent="plan ? record() : preview()">
        <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
        <NcTextField v-model="form.name" :label="t('librefinance', 'Name')" required maxlength="160" />
        <LfContactSelect id="lf-loan-contact" v-model="form.contactId" :label="t('librefinance', 'Lender')" :none="t('librefinance', 'No lender')" />
        <LfSelect id="lf-loan-method" v-model="form.method" :label="t('librefinance', 'Installments')" @update:model-value="plan = null"
          :options="[{ value: 'fixed', label: t('librefinance', 'Equal installments') }, { value: 'constant', label: t('librefinance', 'Constant amortization: installments that decrease') }]" />
        <div class="lf-filter-row">
          <NcTextField v-model="form.principal" :label="t('librefinance', 'Amount borrowed')" inputmode="decimal" required @update:model-value="plan = null" />
          <NcTextField v-model="form.rate" :label="t('librefinance', 'Interest a month (%)')" inputmode="decimal" required @update:model-value="plan = null" />
          <NcTextField v-model="form.count" :label="t('librefinance', 'Number of installments')" type="number" min="1" max="600" required @update:model-value="plan = null" />
          <NcTextField v-model="form.fee" :label="t('librefinance', 'Fees in each installment')" inputmode="decimal" @update:model-value="plan = null" />
        </div>
        <p class="lf-muted">{{ t('librefinance', 'For a loan that is already being paid, enter what is still owed and the installments that are left.') }}</p>
        <div class="lf-filter-row">
          <LfDateField id="lf-loan-released" v-model="form.releasedOn" :label="t('librefinance', 'Received on')" required />
          <LfDateField id="lf-loan-first" v-model="form.firstDueOn" :label="t('librefinance', 'First installment on')" required @update:model-value="plan = null" />
        </div>
        <LfSelect id="lf-loan-account" v-model="form.loanAccountId" :label="t('librefinance', 'Loan account')" :options="liabilities" />
        <LfSelect id="lf-loan-category" v-model="form.categoryId" :label="t('librefinance', 'Interest category')" :options="expenseCategories" />
        <LfSelect id="lf-loan-fees" v-model="form.feeAccountId" :label="t('librefinance', 'Fee account')" :options="feeAccounts" />
        <LfSelect id="lf-loan-bank" v-model="form.bankAccountId" :label="t('librefinance', 'Money received in')" :options="releaseAccounts" />
        <NcTextField v-if="form.bankAccountId" v-model="form.upfront" :label="t('librefinance', 'Fees kept by the lender from this money')" inputmode="decimal" />
        <template v-if="plan">
          <p data-testid="loan-plan">{{ t('librefinance', 'Total to pay: {total}, of which {interest} is interest and {fees} is fees.', { total: amount(plan.totalMinor), interest: amount(plan.interestMinor), fees: amount(plan.feeMinor) }, { escape: false, sanitize: false }) }}</p>
          <div class="lf-table-scroll lf-loan-plan"><table class="lf-data-table">
            <thead><tr><th>{{ t('librefinance', 'Installment') }}</th><th>{{ t('librefinance', 'Due date') }}</th><th class="lf-numeric">{{ t('librefinance', 'Principal') }}</th>
              <th class="lf-numeric">{{ t('librefinance', 'Interest') }}</th><th class="lf-numeric">{{ t('librefinance', 'Total') }}</th></tr></thead>
            <tbody><tr v-for="row in plan.installments" :key="row.number">
            <td>{{ row.number }}</td><td>{{ formatLedgerDate(row.dueOn) }}</td><td class="lf-numeric">{{ amount(row.principalMinor) }}</td>
            <td class="lf-numeric">{{ amount(row.interestMinor) }}</td><td class="lf-numeric"><strong>{{ amount(row.totalMinor) }}</strong></td>
          </tr></tbody></table></div>
          <p class="lf-muted">{{ t('librefinance', 'Compare it with the contract. The lender may round or count days in another way.') }}</p>
        </template>
        <div class="lf-form-actions"><NcButton variant="primary" type="submit" data-testid="loan-save"
          :disabled="busy || (Boolean(plan) && (!form.loanAccountId || !form.categoryId))">{{ plan ? t('librefinance', 'Record loan') : t('librefinance', 'See installments') }}</NcButton></div>
      </form>
    </NcDialog>

    <NcDialog v-if="dialog === 'pay' || dialog === 'early'" content-classes="lf-finance-dialog-content" open
      :name="dialog === 'pay' ? t('librefinance', 'Pay installment {number}', { number: next.number }, { escape: false, sanitize: false }) : t('librefinance', 'Pay early')" @update:open="dialog = ''">
      <form class="lf-dialog-form" data-testid="loan-pay-form" @submit.prevent="dialog === 'pay' ? pay() : payEarly()">
        <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
        <p v-if="dialog === 'pay'">{{ t('librefinance', '{total}: {principal} of principal, {interest} of interest and {fees} of fees.', { total: amount(next.totalMinor), principal: amount(next.principalMinor), interest: amount(next.interestMinor), fees: amount(next.feeMinor) }, { escape: false, sanitize: false }) }}</p>
        <template v-else>
          <NcTextField v-model="form.principal" :label="t('librefinance', 'Principal paid')" inputmode="decimal" required />
          <NcTextField v-model="form.interest" :label="t('librefinance', 'Interest charged by the lender since the last installment')" inputmode="decimal" />
          <LfSelect id="lf-loan-reduce" v-model="form.reduce" :label="t('librefinance', 'What changes')"
            :options="[{ value: 'installment', label: t('librefinance', 'Smaller installments') }, { value: 'term', label: t('librefinance', 'Fewer installments') }]" />
        </template>
        <LfDateField id="lf-loan-paid" v-model="form.paidOn" :label="t('librefinance', 'Paid on')" required />
        <LfSelect id="lf-loan-paying" v-model="form.bankAccountId" :label="t('librefinance', 'Paid from')" :options="bankAccounts" />
        <div class="lf-form-actions"><NcButton variant="primary" type="submit" data-testid="loan-pay-confirm" :disabled="busy || !form.bankAccountId">{{ t('librefinance', 'Confirm') }}</NcButton></div>
      </form>
    </NcDialog>
    <NcDialog v-if="dialog === 'undo'" content-classes="lf-finance-dialog-content" open :name="t('librefinance', 'Undo')" @update:open="dialog = ''">
      <div class="lf-dialog-form">
        <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
        <p>{{ t('librefinance', 'The entry is reversed today and the installments go back to what they were. The history stays.') }}</p>
        <div class="lf-form-actions"><NcButton variant="error" :disabled="busy" @click="undo">{{ t('librefinance', 'Confirm') }}</NcButton></div>
      </div>
    </NcDialog>
  </section>
</template>

<style scoped>
/* A dialog lives outside the app container, where the shared table styles do not reach. */
.lf-dialog-form table { width: 100%; border-collapse: collapse; }
.lf-dialog-form :is(th, td) { padding: 6px 10px; border-bottom: 1px solid var(--color-border); text-align: start; }
.lf-dialog-form .lf-numeric { text-align: end; font-variant-numeric: tabular-nums; }
.lf-loan-plan { max-height: 320px; overflow-y: auto; }
</style>
