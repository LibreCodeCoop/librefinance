<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import LfDateField from '../components/LfDateField.vue'
import LfPageHeader from '../components/LfPageHeader.vue'
import LfSelect from '../components/LfSelect.vue'
import { approvalLabel, cashError, countDifference, needsExplanation } from '../cashRegister.js'
import { formatLedgerDate } from '../date.js'
import { parseContextMoney } from '../money.js'
import { financeApi, financeError } from '../services/api.js'

const { activeId, manager, writable, money, space, accounts } = inject('lfWorkspace')
// The shell mounts this view again for another workspace.
const spaceId = Number(activeId.value)
const PAGE = 20
const accountId = ref(0)
const register = ref(null)
const current = ref(null)
const sessions = ref([])
const more = ref(false)
const chosen = ref(null)
const dialog = ref('') // open, in, out, close or approve
const form = ref({})
const busy = ref(false)
const error = ref('')
let alive = true
let round = 0

const api = (path, method = 'GET', body) => financeApi('librefinance', spaceId, path, method, body)
const amount = minor => money(minor, current.value ?? sessions.value[0])
const registers = computed(() => (accounts.value || []).filter(a => a.active && a.is_bank && a.class === 'asset').map(a => ({ value: Number(a.id), label: a.name })))
const leaves = classes => (accounts.value || []).filter(a => a.active && a.kind !== 'group' && classes.includes(a.class) && Number(a.id) !== Number(accountId.value))
  .map(a => ({ value: Number(a.id), label: a.code + ' · ' + a.name }))
const otherAccounts = computed(() => leaves(['asset', 'liability', 'equity']))
const differenceAccounts = computed(() => leaves(['expense', 'revenue', 'asset', 'liability']))
const closed = computed(() => sessions.value.filter(session => session.status === 'closed'))
const typed = computed(() => dialog.value === 'open' ? countDifference(form.value.amount, register.value?.bookMinor ?? 0, parse)
  : dialog.value === 'close' ? countDifference(form.value.amount, current.value.expectedMinor, parse) : null)

async function run(work) {
  busy.value = true
  error.value = ''
  try {
    await work()
  } catch (cause) {
    const code = cause?.response?.data?.error
    if (alive) error.value = cashError(code) || financeError(cause)
    if (alive && code === 'cash_session_changed') current.value = await api('/cash-sessions/' + current.value.id).catch(() => current.value)
  } finally {
    if (alive) busy.value = false
  }
}
async function read() {
  const mine = ++round
  const id = Number(accountId.value)
  if (!id) return
  const [state, list] = await Promise.all([api('/cash-registers/' + id), api('/cash-sessions?accountId=' + id + '&limit=' + PAGE)])
  const open = state.openSessionId ? await api('/cash-sessions/' + state.openSessionId) : null
  if (!alive || mine !== round) return
  register.value = state
  current.value = open
  sessions.value = list.sessions
  more.value = list.sessions.length === PAGE
}
const older = () => run(async () => {
  const list = await api('/cash-sessions?accountId=' + accountId.value + '&limit=' + PAGE + '&beforeId=' + sessions.value.at(-1).id)
  if (!alive) return
  sessions.value = [...sessions.value, ...list.sessions]
  more.value = list.sessions.length === PAGE
})
function begin(kind) {
  error.value = ''
  form.value = { amount: '', memo: kind === 'in' ? t('librefinance', 'Cash addition') : t('librefinance', 'Cash withdrawal'), explanation: '',
    otherAccountId: 0, postedOn: chosen.value?.closedOn ?? '', operationKey: 'cash:' + crypto.randomUUID() }
  dialog.value = kind
}
const parse = text => Number(parseContextMoney(String(text || '0'), space.value, [], { allowZero: true }))
const minor = () => parse(form.value.amount)
const send = (path, body) => run(async () => {
  const session = await api('/cash-sessions' + path, 'POST', body)
  if (!alive) return
  if (chosen.value) chosen.value = session
  dialog.value = ''
  await read()
})
const confirm = () => ({
  open: () => send('', { accountId: Number(accountId.value), openingMinor: minor(), operationKey: form.value.operationKey }),
  close: () => send('/' + current.value.id + '/close', { countedMinor: minor(), expectedMinor: current.value.expectedMinor, explanation: form.value.explanation }),
  approve: () => send('/' + chosen.value.id + '/approval', { accountId: Number(form.value.otherAccountId), differenceMinor: chosen.value.differenceMinor, postedOn: form.value.postedOn }),
}[dialog.value] ?? (() => send('/' + current.value.id + '/movements', { direction: dialog.value, amountMinor: minor(), otherAccountId: Number(form.value.otherAccountId),
  memo: form.value.memo, operationKey: form.value.operationKey })))()
const undo = () => send('/' + chosen.value.id + '/approval/undo', { journalId: chosen.value.adjustmentJournalId })
const details = id => run(async () => { const session = await api('/cash-sessions/' + id); if (alive) chosen.value = session })
const title = computed(() => ({ open: t('librefinance', 'Open register'), in: t('librefinance', 'Add money'), out: t('librefinance', 'Withdraw money'),
  close: t('librefinance', 'Close register'), approve: t('librefinance', 'Approve difference') })[dialog.value] || '')

watch(registers, list => { if (!accountId.value && list.length) accountId.value = list[0].value }, { immediate: true })
watch(accountId, () => {
  register.value = null
  current.value = null
  sessions.value = []
  more.value = false
  run(read)
}, { immediate: true })
onBeforeUnmount(() => { alive = false })
</script>

<template>
  <section data-testid="cash-register-view">
    <LfPageHeader :title="t('librefinance', 'Cash register')" :description="t('librefinance', 'Compare the money in the drawer with what was recorded.')" />
    <NcEmptyContent v-if="!registers.length" :name="t('librefinance', 'No cash account yet')" :description="t('librefinance', 'Add an account for the cash drawer in Bank accounts first.')" />
    <template v-else>
      <LfSelect id="lf-cash-account" v-model="accountId" :label="t('librefinance', 'Register')" :options="registers" :disabled="busy" />
      <NcNoteCard v-if="error && !dialog && !chosen" type="error" role="alert">{{ error }}</NcNoteCard>
      <div v-if="current" class="lf-cash-now" data-testid="cash-current">
        <h3>{{ t('librefinance', 'Open since {date}', { date: formatLedgerDate(current.openedOn) }, { escape: false, sanitize: false }) }}</h3>
        <dl class="lf-cash-numbers">
          <div><dt>{{ t('librefinance', 'Opening amount') }}</dt><dd>{{ amount(current.openingMinor) }}</dd></div>
          <div><dt>{{ t('librefinance', 'Money in') }}</dt><dd>{{ amount(current.inMinor) }}</dd></div>
          <div><dt>{{ t('librefinance', 'Money out') }}</dt><dd>{{ amount(current.outMinor) }}</dd></div>
          <div><dt>{{ t('librefinance', 'Expected now') }}</dt><dd data-testid="cash-expected"><strong>{{ amount(current.expectedMinor) }}</strong></dd></div>
        </dl>
        <NcNoteCard v-if="current.openingDifferenceMinor" type="warning">{{ t('librefinance', 'The opening count was {amount} different from what was recorded.', { amount: amount(current.openingDifferenceMinor) }, { escape: false, sanitize: false }) }}</NcNoteCard>
        <div v-if="writable" class="lf-form-actions lf-cash-actions">
          <NcButton :disabled="busy" data-testid="cash-in" @click="begin('in')">{{ t('librefinance', 'Add money') }}</NcButton>
          <NcButton :disabled="busy" data-testid="cash-out" @click="begin('out')">{{ t('librefinance', 'Withdraw money') }}</NcButton>
          <NcButton :disabled="busy" @click="run(read)">{{ t('librefinance', 'Refresh') }}</NcButton>
          <NcButton variant="primary" :disabled="busy" data-testid="cash-close" @click="begin('close')">{{ t('librefinance', 'Close register') }}</NcButton>
        </div>
        <div v-if="current.entries.length" class="lf-table-scroll"><table class="lf-data-table"><tbody>
          <tr v-for="entry in current.entries" :key="entry.journalId" data-testid="cash-entry"><td>{{ formatLedgerDate(entry.date) }}</td><td>{{ entry.memo }}</td><td class="lf-numeric">{{ amount(entry.amountMinor) }}</td></tr>
        </tbody></table></div>
        <p v-if="current.moreEntries" class="lf-muted">{{ t('librefinance', 'Only the newest entries are listed; the totals include all of them.') }}</p>
      </div>
      <div v-else-if="register" class="lf-cash-now">
        <p>{{ t('librefinance', 'The register is closed. It should hold {amount}.', { amount: money(register.bookMinor, sessions[0]) }, { escape: false, sanitize: false }) }}</p>
        <NcButton v-if="writable" variant="primary" :disabled="busy" data-testid="cash-open" @click="begin('open')">{{ t('librefinance', 'Open register') }}</NcButton>
      </div>
      <template v-if="closed.length">
        <h3>{{ t('librefinance', 'Closed sessions') }}</h3>
        <div class="lf-table-scroll"><table class="lf-data-table">
          <thead><tr><th>{{ t('librefinance', 'Closed on') }}</th><th class="lf-numeric">{{ t('librefinance', 'Expected') }}</th><th class="lf-numeric">{{ t('librefinance', 'Counted') }}</th><th>{{ t('librefinance', 'Difference') }}</th></tr></thead>
          <tbody><tr v-for="session in closed" :key="session.id" data-testid="cash-closed">
            <td><NcButton variant="tertiary" :disabled="busy" @click="details(session.id)">{{ formatLedgerDate(session.closedOn) }}</NcButton></td>
            <td class="lf-numeric">{{ amount(session.expectedMinor) }}</td><td class="lf-numeric">{{ amount(session.countedMinor) }}</td>
            <td><template v-if="session.differenceMinor">{{ amount(session.differenceMinor) }} · </template>{{ approvalLabel(session.approval) }}</td>
          </tr></tbody>
        </table></div>
        <NcButton v-if="more" variant="tertiary" :disabled="busy" @click="older">{{ t('librefinance', 'Load more') }}</NcButton>
      </template>
    </template>

    <NcDialog v-if="chosen && !dialog" content-classes="lf-finance-dialog-content" open :name="t('librefinance', 'Session closed on {date}', { date: formatLedgerDate(chosen.closedOn) }, { escape: false, sanitize: false })" @update:open="chosen = null">
      <div class="lf-dialog-form" data-testid="cash-detail">
        <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
        <p>{{ t('librefinance', 'Opened by {opened}, closed by {closed}.', { opened: chosen.openedBy, closed: chosen.closedBy }, { escape: false, sanitize: false }) }}</p>
        <dl class="lf-cash-numbers">
          <div><dt>{{ t('librefinance', 'Opening amount') }}</dt><dd>{{ amount(chosen.openingMinor) }}</dd></div>
          <div v-if="chosen.openingDifferenceMinor"><dt>{{ t('librefinance', 'Difference at opening') }}</dt><dd>{{ amount(chosen.openingDifferenceMinor) }}</dd></div>
          <div><dt>{{ t('librefinance', 'Money in') }}</dt><dd>{{ amount(chosen.inMinor) }}</dd></div>
          <div><dt>{{ t('librefinance', 'Money out') }}</dt><dd>{{ amount(chosen.outMinor) }}</dd></div>
          <div><dt>{{ t('librefinance', 'Expected') }}</dt><dd>{{ amount(chosen.expectedMinor) }}</dd></div>
          <div><dt>{{ t('librefinance', 'Counted') }}</dt><dd>{{ amount(chosen.countedMinor) }}</dd></div>
          <div><dt>{{ t('librefinance', 'Difference') }}</dt><dd><strong>{{ amount(chosen.differenceMinor) }}</strong></dd></div>
        </dl>
        <p v-if="chosen.explanation">{{ chosen.explanation }}</p>
        <p v-if="chosen.approval === 'posted'">{{ t('librefinance', 'Difference posted, approved by {user}.', { user: chosen.approvedBy }, { escape: false, sanitize: false }) }}</p>
        <div v-if="manager" class="lf-form-actions">
          <NcButton v-if="chosen.approval === 'pending'" variant="primary" :disabled="busy" data-testid="cash-approve" @click="begin('approve')">{{ t('librefinance', 'Approve difference') }}</NcButton>
          <NcButton v-else-if="chosen.approval === 'posted'" variant="tertiary" :disabled="busy" @click="undo">{{ t('librefinance', 'Undo approval') }}</NcButton>
        </div>
      </div>
    </NcDialog>

    <NcDialog v-if="dialog" content-classes="lf-finance-dialog-content" open :name="title" @update:open="dialog = ''">
      <form class="lf-dialog-form" data-testid="cash-form" @submit.prevent="confirm">
        <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
        <p v-if="dialog === 'approve'">{{ t('librefinance', 'Post {amount} so that the ledger holds what was counted.', { amount: amount(chosen.differenceMinor) }, { escape: false, sanitize: false }) }}</p>
        <p v-else-if="dialog === 'close'">{{ t('librefinance', 'Expected now') }}: <strong>{{ amount(current.expectedMinor) }}</strong></p>
        <NcTextField v-if="dialog !== 'approve'" v-model="form.amount" :label="dialog === 'open' || dialog === 'close' ? t('librefinance', 'Money counted in the drawer') : t('librefinance', 'Amount')" inputmode="decimal" required />
        <p v-if="typed !== null" :class="{ 'lf-muted': typed === 0 }" aria-live="polite" data-testid="cash-difference">
          {{ typed === 0 ? t('librefinance', 'It matches what was recorded.') : t('librefinance', 'Difference from what was recorded: {amount}', { amount: amount(typed) }, { escape: false, sanitize: false }) }}</p>
        <LfSelect v-if="dialog === 'in' || dialog === 'out' || dialog === 'approve'" id="lf-cash-other" v-model="form.otherAccountId"
          :label="{ in: t('librefinance', 'Money comes from'), out: t('librefinance', 'Money goes to'), approve: t('librefinance', 'Account for the difference') }[dialog]"
          :options="dialog === 'approve' ? differenceAccounts : otherAccounts" />
        <NcTextField v-if="dialog === 'in' || dialog === 'out'" v-model="form.memo" :label="t('librefinance', 'Description')" required maxlength="255" />
        <NcTextField v-if="dialog === 'close' && needsExplanation(current, typed)" v-model="form.explanation" :label="t('librefinance', 'What explains the difference?')" required maxlength="500" />
        <LfDateField v-if="dialog === 'approve'" id="lf-cash-posted" v-model="form.postedOn" :label="t('librefinance', 'Posting date')" required />
        <div class="lf-form-actions"><NcButton variant="primary" type="submit" data-testid="cash-confirm"
          :disabled="busy || (['open', 'close'].includes(dialog) && typed === null) || (['in', 'out', 'approve'].includes(dialog) && !form.otherAccountId)">{{ t('librefinance', 'Confirm') }}</NcButton></div>
      </form>
    </NcDialog>
  </section>
</template>

<style scoped>
.lf-cash-now { margin-block: 16px; }
.lf-cash-numbers { display: flex; flex-wrap: wrap; gap: 12px 32px; margin-block: 12px; }
.lf-cash-numbers dt { color: var(--color-text-maxcontrast); }
.lf-cash-numbers dd { margin: 0; font-variant-numeric: tabular-nums; }
.lf-cash-actions { flex-wrap: wrap; margin-block-end: 12px; }
</style>
