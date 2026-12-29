<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// One document may be paid by several movements: choose the ones that already happened. Posted
// movements are only linked; bank lines not recorded yet are recorded as payments of the document.
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import LfAccountName from './LfAccountName.vue'
import LfContactName from './LfContactName.vue'
import LfSearchField from './LfSearchField.vue'
import LfSelect from './LfSelect.vue'
import { defaultCounterpart, documentCounterparts } from '../categories.js'
import { formatLedgerDate } from '../date.js'
import { chosenTotal, documentOpen, movementChoices, shiftDate } from '../movementLinks.js'
import { latestRequest } from '../latestRequest.js'
import { financeError, financeRead } from '../services/api.js'
import { createMovementLinker, movementLinkError, openDocument } from '../services/movementLinks.js'

const props = defineProps({
  // The document header; null keeps the dialog closed.
  record: { type: Object, default: null },
  // False when a bank line cannot become its payment by itself (taxes not posted at the issue).
  recordLines: { type: Boolean, default: true },
})
const emit = defineEmits(['close', 'linked'])
const w = inject('lfWorkspace')
// Payments usually come after the issue; an advance may come some weeks before.
const DAYS_BEFORE = 45
const MAX_PAGES = 3

const items = ref([])
const chosen = ref([])
const search = ref('')
const everywhere = ref(false)
const more = ref(false)
const loading = ref(false)
const saving = ref(false)
const error = ref('')
const counterId = ref(0)
const linked = ref(0)
// A draft was confirmed: the lists behind are out of date even when nothing was linked.
const confirmed = ref(false)
const current = ref(null)
let generation = 0
const request = latestRequest()
let link = createMovementLinker()

const purchase = computed(() => current.value?.kind === 'bill')
const open = computed(() => current.value ? documentOpen(current.value) : 0)
const contactName = computed(() => [...w.contacts.value, ...(w.otherContacts?.value || [])]
  .find(contact => Number(contact.id) === Number(current.value?.contact_id))?.name || '')
const choices = computed(() => {
  const picked = chosen.value.filter(item => !items.value.some(other => other.key === item.key))
  return [...picked, ...movementChoices(items.value, open.value, contactName.value, props.recordLines)]
})
const isChosen = item => chosen.value.some(other => other.key === item.key)
const total = computed(() => chosenTotal(chosen.value))
const left = computed(() => open.value - total.value)
const draft = computed(() => current.value?.status === 'draft')

const counterChoices = computed(() => documentCounterparts(w.accounts.value, w.categoryRecords.value,
  purchase.value ? 'expense' : 'income', current.value?.category_id)
  .map(account => ({ value: Number(account.id), label: account.name })))
const needsCounter = computed(() => chosen.value.some(item => item.source === 'statement'))
const valid = computed(() => chosen.value.length > 0 && left.value >= 0
  && (!needsCounter.value || counterChoices.value.some(option => option.value === Number(counterId.value))))
const money = minor => w.money(minor, current.value)

async function look() {
  if (!current.value) return
  const token = ++generation
  const signal = request.start()
  const spaceId = Number(w.activeId.value)
  const term = search.value.trim()
  const query = new URLSearchParams({ unlinked: '1', direction: purchase.value ? 'out' : 'in',
    amountMax: String(open.value) })
  if (term) query.set('search', term)
  if (!everywhere.value && !term) query.set('from', shiftDate(current.value.issue_on, -DAYS_BEFORE))
  loading.value = true
  error.value = ''
  try {
    const found = []
    more.value = false
    for (let page = 0; page < MAX_PAGES; page++) {
      const result = await financeRead('librefinance', spaceId, '/activity?' + query.toString(), signal)
      if (token !== generation) return
      found.push(...result.items)
      if (!result.nextCursor) break
      query.set('cursor', result.nextCursor)
      more.value = page === MAX_PAGES - 1
    }
    items.value = found.map(item => ({ ...item, key: item.source + ':' + item.sourceId }))
  } catch (cause) {
    if (token === generation) error.value = financeError(cause)
  } finally {
    if (token === generation) loading.value = false
  }
}
// Typing again abandons the search in progress; the field always sends the final text next.
function interruptSearch() {
  if (!loading.value) return
  generation++
  request.stop()
}
function applySearch(value) {
  if (value === search.value && !loading.value) return
  search.value = value
  look()
}
function lookEverywhere() {
  everywhere.value = true
  look()
}
function reset() {
  generation++
  request.stop()
  link = createMovementLinker()
  items.value = []
  chosen.value = []
  search.value = ''
  everywhere.value = false
  more.value = false
  loading.value = false
  saving.value = false
  error.value = ''
  linked.value = 0
  confirmed.value = false
  current.value = props.record
  counterId.value = defaultCounterpart(counterChoices.value, w.categoryRecords.value, current.value?.category_id)
  look()
}
watch(() => [Number(w.activeId.value), props.record], reset, { immediate: true })
onBeforeUnmount(() => { generation++; request.stop() })

function toggle(item, on) {
  chosen.value = on ? [...chosen.value.filter(other => other.key !== item.key), item]
    : chosen.value.filter(other => other.key !== item.key)
}
function close() {
  if (saving.value) return
  // Some may have been linked before a failure: the caller refreshes then.
  if (linked.value) emit('linked', linked.value)
  else emit('close', confirmed.value)
}
async function submit() {
  if (!valid.value || saving.value || !w.writable.value) return
  const spaceId = Number(w.activeId.value)
  const token = ++generation
  loading.value = false
  saving.value = true
  error.value = ''
  try {
    const detail = await openDocument(spaceId, current.value, draft.value, needsCounter.value)
    if (token !== generation) return
    if (current.value.status !== detail.invoice.status) confirmed.value = true
    // After a lost answer the server may already count a movement that is still selected here: the
    // outstanding amount goes down only as each link is confirmed.
    current.value = { ...current.value, ...detail.invoice, remaining_minor: open.value }
    for (const item of [...chosen.value]) {
      await link(spaceId, detail, item, counterId.value)
      if (token !== generation) return
      linked.value++
      toggle(item, false)
      items.value = items.value.filter(other => other.key !== item.key)
      current.value = { ...current.value, remaining_minor: open.value - Math.abs(Number(item.amountMinor)) }
    }
    saving.value = false
    emit('linked', linked.value)
  } catch (cause) {
    if (token !== generation) return
    error.value = movementLinkError(cause)
  } finally {
    if (token === generation) saving.value = false
  }
}
</script>

<template>
  <NcDialog v-if="current" :open="true" size="normal" content-classes="lf-finance-dialog-content"
    :name="t('librefinance', 'Link movements')" :no-close="saving" @update:open="!$event && close()">
    <form class="lf-dialog-form" data-testid="link-movements" @submit.prevent="submit">
      <p>{{ purchase
        ? t('librefinance', 'Select every movement that paid this purchase. The money already left the account: nothing is sent to the bank or counted twice.')
        : t('librefinance', 'Select every movement that paid this sale. The money already entered the account: nothing is counted twice.') }}</p>
      <div class="lf-dialog-summary">
        <strong>{{ current.number }}</strong>
        <LfContactName :id="current.contact_id" />
        <span>{{ t('librefinance', 'Outstanding') }}: <strong>{{ money(open) }}</strong></span>
      </div>
      <NcNoteCard v-if="linked && error" type="info">
        {{ t('librefinance', '{count} movements were already linked. Review the one that failed.', { count: linked }) }}
      </NcNoteCard>
      <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
      <LfSearchField :model-value="search" :disabled="saving" :searching="loading"
        :label="t('librefinance', 'Search by name or description')" @typing="interruptSearch" @search="applySearch" />
      <NcLoadingIcon v-if="loading && !choices.length" :size="24" />
      <div v-else :class="{ 'lf-refreshing': loading }" :aria-busy="loading" :inert="loading">
        <p v-if="!choices.length" class="lf-dialog-help" role="status">
          {{ t('librefinance', 'No unlinked movement fits in the outstanding amount.') }}
        </p>
        <ul v-else class="lf-link-list" :aria-label="t('librefinance', 'Movements')">
          <li v-for="item in choices" :key="item.key" :data-movement="item.key">
            <NcCheckboxRadioSwitch :model-value="isChosen(item)" type="checkbox" :disabled="saving"
              @update:model-value="toggle(item, $event)">
              <span class="lf-link-row">
                <span>
                  <strong>{{ item.counterparty || item.description }}</strong>
                  <small v-if="item.counterparty">{{ item.description }}</small>
                  <small>{{ formatLedgerDate(item.date) }} · <LfAccountName :id="item.accountId" /></small>
                  <small v-if="item.source === 'statement'">{{ t('librefinance', 'From the bank, not reviewed yet: it will be recorded as this payment.') }}</small>
                </span>
                <strong :class="purchase ? 'lf-amount-out' : 'lf-amount-in'">{{ money(Math.abs(item.amountMinor)) }}</strong>
              </span>
            </NcCheckboxRadioSwitch>
          </li>
        </ul>
        <p v-if="more" class="lf-dialog-help">{{ t('librefinance', 'There are more movements. Search by name to find an older one.') }}</p>
        <NcButton v-if="!everywhere && !search.trim()" variant="tertiary" size="small" :disabled="saving" @click="lookEverywhere">
          {{ t('librefinance', 'Show older movements') }}
        </NcButton>
      </div>
      <LfSelect v-if="needsCounter && counterChoices.length > 1" id="lf-link-counter" v-model="counterId"
        :label="purchase ? t('librefinance', 'Expense account') : t('librefinance', 'Income account')"
        :options="counterChoices" :disabled="saving" />
      <p v-if="chosen.length" class="lf-link-total" role="status" data-testid="link-total">
        {{ left < 0
          ? t('librefinance', 'Selected {amount}, {excess} more than what is outstanding.', { amount: money(total), excess: money(-left) }, { escape: false, sanitize: false })
          : left === 0
            ? t('librefinance', 'Selected {amount}: settles the document.', { amount: money(total) }, { escape: false, sanitize: false })
            : t('librefinance', 'Selected {amount}, {left} stays outstanding.', { amount: money(total), left: money(left) }, { escape: false, sanitize: false }) }}
      </p>
      <p v-if="draft" class="lf-dialog-help">{{ t('librefinance', 'This document is a draft. It will be confirmed before the movements are linked.') }}</p>
      <div class="lf-form-actions">
        <NcButton variant="tertiary" :disabled="saving" @click="close">{{ t('librefinance', 'Cancel') }}</NcButton>
        <NcButton variant="primary" type="submit" data-testid="link-confirm" :disabled="saving || !valid">
          {{ saving ? t('librefinance', 'Linking…') : draft ? t('librefinance', 'Confirm and link') : t('librefinance', 'Link') }}
        </NcButton>
      </div>
    </form>
  </NcDialog>
</template>

<style scoped>
.lf-link-list { display: grid; gap: 2px; max-height: 340px; margin: 0; padding: 0; overflow: auto; list-style: none; }
.lf-link-list :deep(.checkbox-content) { width: 100%; max-width: none; }
.lf-link-list :deep(.checkbox-content__wrapper), .lf-link-list :deep(.checkbox-content__text) { flex: 1; min-width: 0; }
.lf-link-row { display: flex; align-items: center; justify-content: space-between; gap: 12px; width: 100%; }
.lf-link-row > span { display: grid; flex: 1; min-width: 0; overflow-wrap: anywhere; }
.lf-link-row > strong { flex-shrink: 0; white-space: nowrap; }
.lf-link-row small { color: var(--color-text-maxcontrast); }
.lf-dialog-form > .lf-link-total { color: var(--color-main-text); font-weight: 700; }
</style>
