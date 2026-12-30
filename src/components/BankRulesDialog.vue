<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Rules that suggest a category or a contact for statement lines. They never record or review anything.
import { computed, inject, nextTick, ref, watch } from 'vue'
import { t, n } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import LfContactSelect from './LfContactSelect.vue'
import LfSelect from './LfSelect.vue'
import { categoryOptions } from '../categories.js'
import { formatLedgerDate } from '../date.js'
import { bankRuleError, bankRules, deleteBankRule, saveBankRule, testBankRule } from '../services/bankRules.js'
import { parseContextMoney } from '../money.js'
import { recordableCategory } from '../statementRecord.js'

const props = defineProps({ open: { type: Boolean, default: false } })
const emit = defineEmits(['close'])
const w = inject('lfWorkspace')
const rules = ref([])
const loading = ref(false)
const busy = ref(false)
const error = ref('')
const notice = ref('')
const form = ref(null) // null shows the list
const tested = ref(null)
const canManage = computed(() => Boolean(w.manager.value) && w.writable.value)
let generation = 0

const blank = () => ({ id: 0, name: '', text: '', direction: 'any', bankAccountId: 0, amountMin: '', amountMax: '',
  categoryId: 0, contactId: 0, position: (rules.value.at(-1)?.position ?? 0) + 10, active: true })
const directions = computed(() => [
  { value: 'any', label: t('librefinance', 'Money in or out') },
  { value: 'in', label: t('librefinance', 'Money in') },
  { value: 'out', label: t('librefinance', 'Money out') },
])
const banks = computed(() => [{ value: 0, label: t('librefinance', 'All accounts') },
  ...w.banks.value.map(bank => ({ value: Number(bank.id), label: bank.name, account: bank }))])
const categories = computed(() => {
  const fits = [1, -1].filter(sign => form.value?.direction === 'any' || (form.value?.direction === 'in') === (sign > 0))
    .map(sign => recordableCategory(w.categoryRecords.value, sign))
  return [{ value: 0, label: t('librefinance', 'No category') },
    ...categoryOptions(w.categoryRecords.value, category => fits.some(fit => fit(category)))]
})
// undefined marks text that is not an amount; null is an empty field.
function minor(text) {
  if (!String(text).trim()) return null
  try { return parseContextMoney(text, w.space.value) } catch { return undefined }
}
const conditions = computed(() => ({
  text: form.value.text.trim(), direction: form.value.direction, bankAccountId: Number(form.value.bankAccountId) || null,
  amountMin: minor(form.value.amountMin), amountMax: minor(form.value.amountMax),
}))
const complete = computed(() => {
  const { text, amountMin, amountMax } = conditions.value
  return amountMin !== undefined && amountMax !== undefined && Boolean(text || amountMin || amountMax)
})
const valid = computed(() => complete.value && Boolean(form.value.name.trim())
  && Boolean(Number(form.value.categoryId) || Number(form.value.contactId))
  && Number.isInteger(Number(form.value.position)) && Number(form.value.position) >= 0)

function describe(rule) {
  const parts = []
  if (rule.text) parts.push(t('librefinance', 'contains “{text}”', { text: rule.text }, { escape: false, sanitize: false }))
  if (rule.direction !== 'any') parts.push(directions.value.find(item => item.value === rule.direction)?.label)
  if (rule.bankAccountId) parts.push(banks.value.find(item => item.value === rule.bankAccountId)?.label ?? t('librefinance', 'account removed'))
  if (rule.amountMin !== null) parts.push(t('librefinance', 'from {amount}', { amount: w.money(rule.amountMin) }, { escape: false, sanitize: false }))
  if (rule.amountMax !== null) parts.push(t('librefinance', 'up to {amount}', { amount: w.money(rule.amountMax) }, { escape: false, sanitize: false }))
  return parts.join(' · ')
}
const categoryName = id => w.categoryRecords.value.find(category => Number(category.id) === id)?.name
  ?? t('librefinance', 'category removed')
const contactName = id => [...w.contacts.value, ...w.otherContacts.value].find(contact => Number(contact.id) === id)?.name
  ?? t('librefinance', 'Contact') + ' #' + id

async function run(work) {
  const token = ++generation
  const spaceId = Number(w.activeId.value)
  error.value = ''
  try {
    const result = await work(spaceId)
    return token === generation ? { result } : null
  } catch (cause) {
    if (token === generation) error.value = bankRuleError(cause)
    return null
  } finally {
    if (token === generation) { busy.value = false; loading.value = false }
  }
}
async function load() {
  loading.value = true
  const answer = await run(spaceId => bankRules(spaceId))
  if (answer) rules.value = answer.result.rules
}
watch(() => [props.open, Number(w.activeId.value)], ([open]) => {
  generation++
  rules.value = []
  form.value = null
  tested.value = null
  notice.value = error.value = ''
  busy.value = loading.value = false
  if (open) load()
}, { immediate: true })
watch(() => form.value && conditions.value, () => { tested.value = null })

function edit(rule = null) {
  notice.value = error.value = ''
  tested.value = null
  form.value = rule ? { ...rule, bankAccountId: rule.bankAccountId ?? 0, categoryId: rule.categoryId ?? 0,
    contactId: rule.contactId ?? 0, amountMin: rule.amountMin === null ? '' : w.amountInput(rule.amountMin),
    amountMax: rule.amountMax === null ? '' : w.amountInput(rule.amountMax) } : blank()
  nextTick(() => document.getElementById('lf-bank-rule-name')?.focus())
}
async function test() {
  if (!complete.value || busy.value) return
  busy.value = true
  const answer = await run(spaceId => testBankRule(spaceId, conditions.value))
  if (answer) tested.value = answer.result
}
async function save() {
  if (!valid.value || busy.value) return
  busy.value = true
  const answer = await run(spaceId => saveBankRule(spaceId, form.value.id, { ...conditions.value, name: form.value.name.trim(),
    categoryId: Number(form.value.categoryId) || null, contactId: Number(form.value.contactId) || null,
    position: Number(form.value.position), active: form.value.active }))
  if (!answer) return
  form.value = null
  notice.value = t('librefinance', 'Rule saved. Movements already reviewed did not change.')
  await load()
}
async function remove() {
  busy.value = true
  const answer = await run(spaceId => deleteBankRule(spaceId, form.value.id))
  if (!answer) return
  form.value = null
  notice.value = t('librefinance', 'Rule deleted. Movements already reviewed did not change.')
  await load()
}
</script>

<template>
  <NcDialog size="normal" content-classes="lf-finance-dialog-content" :open="open" :no-close="busy"
    :name="!form ? t('librefinance', 'Classification rules') : form.id ? t('librefinance', 'Edit rule') : t('librefinance', 'New rule')"
    @update:open="!$event && emit('close')">
    <div class="lf-dialog-form" data-testid="bank-rules">
      <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
      <NcNoteCard v-if="notice" type="success" role="status">{{ notice }}</NcNoteCard>
      <template v-if="!form">
        <p class="lf-muted">{{ t('librefinance', 'A rule only suggests a category or a contact when you review a movement of the statement. You always confirm. The first rule that fits is used.') }}</p>
        <NcLoadingIcon v-if="loading" :size="28" />
        <NcEmptyContent v-else-if="!rules.length && !error" :name="t('librefinance', 'No rules yet')"
          :description="t('librefinance', 'Create one for a payment that repeats, such as rent or a bank fee.')" />
        <ul v-else class="lf-bank-rules">
          <li v-for="rule in rules" :key="rule.id" :data-rule-id="rule.id">
            <span>
              <strong>{{ rule.name }}</strong>
              <small v-if="!rule.active"> · {{ t('librefinance', 'Inactive') }}</small>
              <small class="lf-rule-line">{{ describe(rule) }}</small>
              <small class="lf-rule-line">{{ t('librefinance', 'Suggests:') }}
                {{ [rule.categoryId && categoryName(rule.categoryId), rule.contactId && contactName(rule.contactId)].filter(Boolean).join(' · ') }}</small>
            </span>
            <NcButton v-if="canManage" variant="tertiary" :aria-label="t('librefinance', 'Edit rule {name}', { name: rule.name }, { escape: false, sanitize: false })"
              @click="edit(rule)">{{ t('librefinance', 'Edit') }}</NcButton>
          </li>
        </ul>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="emit('close')">{{ t('librefinance', 'Close') }}</NcButton>
          <NcButton v-if="canManage" variant="primary" :disabled="loading" data-testid="bank-rule-new" @click="edit()">{{ t('librefinance', 'New rule') }}</NcButton>
        </div>
      </template>
      <form v-else class="lf-dialog-form" @submit.prevent="save">
        <NcTextField id="lf-bank-rule-name" v-model="form.name" maxlength="120" :label="t('librefinance', 'Rule name')" :disabled="busy" />
        <h3 class="lf-dialog-section-heading">{{ t('librefinance', 'When the movement') }}</h3>
        <NcTextField id="lf-bank-rule-text" v-model="form.text" maxlength="160" :disabled="busy"
          :label="t('librefinance', 'Has this text in the description or name')" />
        <div class="lf-rule-pair">
          <LfSelect id="lf-bank-rule-direction" v-model="form.direction" :label="t('librefinance', 'Direction')" :options="directions" :disabled="busy" />
          <LfSelect id="lf-bank-rule-account" v-model="form.bankAccountId" :label="t('librefinance', 'Account')" :options="banks" :disabled="busy" />
          <NcTextField id="lf-bank-rule-min" v-model="form.amountMin" inputmode="decimal" :disabled="busy"
            :error="conditions.amountMin === undefined" :label="t('librefinance', 'Smallest amount (optional)')" />
          <NcTextField id="lf-bank-rule-max" v-model="form.amountMax" inputmode="decimal" :disabled="busy"
            :error="conditions.amountMax === undefined" :label="t('librefinance', 'Largest amount (optional)')" />
        </div>
        <div>
          <NcButton variant="secondary" type="button" :disabled="busy || !complete" data-testid="bank-rule-test" @click="test">
            {{ t('librefinance', 'Test on past movements') }}
          </NcButton>
        </div>
        <section v-if="tested" role="status" data-testid="bank-rule-tested" :aria-label="t('librefinance', 'Test result')">
          <p>{{ n('librefinance', '%n movement fits, of the {scanned} most recent.', '%n movements fit, of the {scanned} most recent.', tested.matched, { scanned: tested.scanned }) }}</p>
          <ul class="lf-bank-rules lf-rule-tested">
            <li v-for="line in tested.lines" :key="line.id">
              <span>{{ formatLedgerDate(line.date) }} · {{ line.description }} · {{ w.money(line.amountMinor) }}
                <small class="lf-rule-line">{{ line.category ?? (line.reviewed ? t('librefinance', 'Reviewed without a category') : t('librefinance', 'Not reviewed yet')) }}</small></span>
            </li>
          </ul>
        </section>
        <h3 class="lf-dialog-section-heading">{{ t('librefinance', 'Suggest') }}</h3>
        <LfSelect id="lf-bank-rule-category" v-model="form.categoryId" :label="t('librefinance', 'Category')" :options="categories" :disabled="busy" />
        <LfContactSelect id="lf-bank-rule-contact" v-model="form.contactId" :label="t('librefinance', 'Customer or supplier')"
          :none="t('librefinance', 'No contact')" :disabled="busy" />
        <NcTextField id="lf-bank-rule-position" v-model="form.position" type="number" min="0" max="9999" :disabled="busy"
          :label="t('librefinance', 'Order (the smallest number is tried first)')" />
        <NcCheckboxRadioSwitch v-model="form.active" type="switch" :disabled="busy">{{ t('librefinance', 'Active') }}</NcCheckboxRadioSwitch>
        <div class="lf-form-actions">
          <NcButton v-if="form.id" variant="error" type="button" :disabled="busy" @click="remove">{{ t('librefinance', 'Delete') }}</NcButton>
          <NcButton variant="tertiary" type="button" :disabled="busy" @click="form = null">{{ t('librefinance', 'Back') }}</NcButton>
          <NcButton variant="primary" type="submit" :disabled="busy || !valid">{{ t('librefinance', 'Save rule') }}</NcButton>
        </div>
      </form>
    </div>
  </NcDialog>
</template>

<style scoped>
.lf-bank-rules { display: grid; gap: 8px; margin: 0; padding: 0; list-style: none; }
.lf-bank-rules li {
  display: flex; align-items: center; justify-content: space-between; gap: 12px; overflow-wrap: anywhere;
  padding: 9px 12px; border: 1px solid var(--color-border); border-radius: var(--border-radius-large);
}
.lf-rule-tested { max-height: 220px; overflow: auto; }
.lf-rule-line { display: block; color: var(--color-text-maxcontrast); }
.lf-rule-pair { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 12px; align-items: end; }
</style>
