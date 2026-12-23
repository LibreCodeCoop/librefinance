<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// One search field for a list. Focusing it (or the filter button) opens the
// list's filters, as in the Nextcloud unified search; every applied filter is
// shown as a removable chip, as in the Files app. The parent owns the values
// (and keeps them in the URL); this component only edits and displays them.
import { debounced } from '../searchDelay.js'
import { searchText } from '../listFilterOptions.js'
import { contactRows } from '../contactChoices.js'
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { t, n } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcChip from '@nextcloud/vue/components/NcChip'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcPopover from '@nextcloud/vue/components/NcPopover'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { mdiFilterVariant } from '@mdi/js'
import LfDateField from './LfDateField.vue'
import LfColorDot from './LfColorDot.vue'
import LfRecordLogo from './LfRecordLogo.vue'
import { businessToday, formatLedgerDate } from '../date.js'
import { matchingPreset, periodPresets } from '../filterPresets.js'
import { AMOUNT_OPERATORS, PERIOD_OPERATORS, amountFromInput, amountInput, periodFromInput, periodInput } from '../filterOperators.js'

const props = defineProps({
  id: { type: String, required: true },
  search: { type: String, default: '' },
  searchLabel: { type: String, required: true },
  placeholder: { type: String, default: '' },
  // [{ id, label, icon, type: 'choice'|'period'|'amount', value, defaultValue,
  //    options?: [{ value, label, color?, account?, contact? }], searchable?, searchLabel?,
  //    contacts? (choice: opens with the contacts in use, see contactChoices.js),
  //    negatable?, negated? (choice: "is not"),
  //    parse?(text) -> minor|null, format?(minor) -> text }]
  // Period values are { from, through, op? } and amounts { min, max, op? }: the
  // range the server filters on plus the operator the user chose (filterOperators.js).
  filters: { type: Array, default: () => [] },
  disabled: { type: Boolean, default: false },
})
// 'negate' (id, boolean) switches a choice filter between "is" and "is not".
const emit = defineEmits(['update:search', 'update', 'negate', 'clear', 'open-filter'])

const root = ref(null)
const open = ref(false)
const shown = reactive({})
const draftSearch = ref(props.search)
watch(() => props.search, value => { if (value !== draftSearch.value.trim()) draftSearch.value = value })
// The list searches once the user stops typing, or at once on Enter.
const searchLater = debounced(() => emit('update:search', draftSearch.value.trim()))
function onSearchInput(value) {
  draftSearch.value = value
  searchLater.schedule()
}
function clearSearch() {
  searchLater.cancel()
  draftSearch.value = ''
  emit('update:search', '')
}

const presets = computed(() => periodPresets(businessToday()))
const same = (a, b) => JSON.stringify(a ?? null) === JSON.stringify(b ?? null)
const isActive = filter => filter.type === 'period' ? Boolean(filter.value?.from || filter.value?.through)
  : filter.type === 'amount' ? Boolean(filter.value?.min || filter.value?.max)
    : !same(filter.value, filter.defaultValue)
const activeCount = computed(() => props.filters.filter(isActive).length)

const operatorLabels = {
  between: t('librefinance', 'Between'), eq: t('librefinance', 'Equal to'), neq: t('librefinance', 'Different from'),
  gt: t('librefinance', 'Greater than'), lt: t('librefinance', 'Less than'),
}
const dateOperatorLabels = {
  between: t('librefinance', 'Between'), eq: t('librefinance', 'On'),
  gt: t('librefinance', 'After'), lt: t('librefinance', 'Before'),
}
const symbols = { eq: '=', neq: '≠', gt: '>', lt: '<' }
function periodText(value) {
  const typed = periodInput(value)
  if (typed.op === 'eq') return '= ' + formatLedgerDate(typed.first)
  if (typed.op === 'gt' || typed.op === 'lt') return symbols[typed.op] + ' ' + formatLedgerDate(typed.first)
  const preset = matchingPreset(presets.value, value?.from, value?.through)
  if (preset) return preset.label
  if (value?.from && value?.through) return formatLedgerDate(value.from) + ' – ' + formatLedgerDate(value.through)
  if (value?.from) return t('librefinance', 'From {date}', { date: formatLedgerDate(value.from) })
  return t('librefinance', 'Until {date}', { date: formatLedgerDate(value?.through) })
}
function amountText(filter) {
  const typed = amountInput(filter.value)
  if (typed.op !== 'between') return symbols[typed.op] + ' ' + filter.format(typed.first)
  const { min, max } = filter.value || {}
  if (min && max) return filter.format(min) + ' – ' + filter.format(max)
  if (min) return t('librefinance', 'From {amount}', { amount: filter.format(min) }, { escape: false, sanitize: false })
  return t('librefinance', 'Up to {amount}', { amount: filter.format(max) }, { escape: false, sanitize: false })
}
function valueText(filter) {
  if (filter.type === 'period') return periodText(filter.value)
  if (filter.type === 'amount') return amountText(filter)
  const label = filter.options?.find(option => same(option.value, filter.value))?.label ?? String(filter.value)
  return filter.negated ? '≠ ' + label : label
}
const chips = computed(() => props.filters.filter(isActive).map(filter => ({
  id: filter.id, icon: filter.icon, text: valueText(filter),
  title: filter.label + ': ' + valueText(filter),
})))

function choose(filter, value) {
  emit('update', filter.id, value)
  shown[filter.id] = false
}
function reset(filter) {
  emit('update', filter.id, filter.defaultValue)
}

// Choice filters with many entries (categories, contacts) get their own search box.
const optionSearch = reactive({})
const showingAll = reactive({})
function visibleOptions(filter) {
  if (filter.contacts) {
    return contactRows(filter.options || [], { search: optionSearch[filter.id], all: showingAll[filter.id], selected: filter.value })
  }
  const needle = searchText(optionSearch[filter.id])
  const options = filter.options || []
  return needle ? options.filter(option => searchText(option.label).includes(needle)) : options
}

// Period and amount edit a draft (operator and typed values) and apply it as a
// whole, so a reversed or empty range is never sent.
const drafts = reactive({})
const valid = reactive({})
function openDraft(filter) {
  if (filter.type === 'period') {
    const typed = isActive(filter) ? periodInput(filter.value) : { op: 'between', first: '', second: '' }
    drafts[filter.id] = { op: typed.op, from: typed.first || '', through: typed.second || '' }
    valid[filter.id] = { from: true, through: true }
  } else if (filter.type === 'amount') {
    const typed = isActive(filter) ? amountInput(filter.value) : { op: 'between', first: 0, second: 0 }
    drafts[filter.id] = { op: typed.op,
      min: typed.first ? filter.format(typed.first) : '', max: typed.second ? filter.format(typed.second) : '' }
  }
}
function periodValue(filter) {
  const draft = drafts[filter.id]
  if (!draft || !valid[filter.id]?.from || (draft.op === 'between' && !valid[filter.id]?.through)) return null
  return periodFromInput(draft.op, draft.from, draft.op === 'between' ? draft.through : '')
}
const periodInvalid = filter => periodValue(filter) === null
function applyPeriod(filter) {
  const value = periodValue(filter)
  if (value) choose(filter, value)
}
function amountValue(filter) {
  const draft = drafts[filter.id] || {}
  const parse = text => (text?.trim() ? filter.parse(text) : 0)
  const first = parse(draft.min)
  const second = draft.op === 'between' ? parse(draft.max) : 0
  if (first === null || second === null) return null
  return amountFromInput(draft.op, first, second)
}
const amountInvalid = filter => amountValue(filter) === null
function applyAmount(filter) {
  const value = amountValue(filter)
  if (value) choose(filter, value)
}
function onShown(filter, value) {
  shown[filter.id] = value
  if (!value) showingAll[filter.id] = false
  if (value) {
    openDraft(filter)
    // The page may load the rest of the choices now (e.g. contacts past the first page).
    emit('open-filter', filter.id)
  }
}

// The panel closes on Escape or a click outside it; a click inside an open
// filter popover (rendered elsewhere in the page) keeps it open.
function onDocumentPointer(event) {
  if (!open.value || root.value?.contains(event.target)) return
  if (Object.values(shown).some(Boolean)) return
  open.value = false
}
onMounted(() => document.addEventListener('mousedown', onDocumentPointer))
onBeforeUnmount(() => {
  document.removeEventListener('mousedown', onDocumentPointer)
  searchLater.cancel()
})
</script>

<template>
  <div ref="root" class="lf-filter-bar" @keydown.esc="open = false">
    <div class="lf-filter-bar__field" role="search">
      <NcTextField :id="id + '-search'" :model-value="draftSearch" :label="searchLabel"
        :placeholder="placeholder" type="search" :disabled="disabled"
        :show-trailing-button="!!draftSearch" trailing-button-icon="close"
        :trailing-button-label="t('librefinance', 'Clear search')"
        @update:model-value="onSearchInput" @trailing-button-click="clearSearch"
        @keydown.enter.prevent="searchLater.flush()" @focus="open = true" />
      <span v-if="filters.length" class="lf-filter-bar__toggle">
        <NcButton :id="id + '-toggle'" variant="tertiary"
          :pressed="open" :aria-expanded="open ? 'true' : 'false'" :aria-controls="id + '-panel'"
          :aria-label="t('librefinance', 'Filters')" @click="open = !open">
          <template #icon><NcIconSvgWrapper :path="mdiFilterVariant" :size="20" /></template>
        </NcButton>
        <span v-if="activeCount" class="lf-filter-bar__count" aria-hidden="true">{{ activeCount }}</span>
      </span>
    </div>
    <div class="lf-filter-bar__anchor">
      <ul v-if="chips.length" :id="id + '-chips'" class="lf-filter-bar__chips" :aria-label="t('librefinance', 'Active filters')">
        <li v-for="chip in chips" :key="chip.id" :title="chip.title">
          <NcChip :text="chip.text" :icon-path="chip.icon"
            :aria-label-close="t('librefinance', 'Remove filter') + ': ' + chip.title"
            @close="reset(filters.find(filter => filter.id === chip.id))" />
        </li>
        <li v-if="chips.length > 1 || (chips.length && search)">
          <NcButton variant="tertiary" @click="emit('clear')">{{ t('librefinance', 'Clear filters') }}</NcButton>
        </li>
      </ul>
      <div v-if="open && filters.length" :id="id + '-panel'" class="lf-filter-bar__panel"
        role="group" :aria-label="t('librefinance', 'Filters')">
        <NcPopover v-for="filter in filters" :key="filter.id" :shown="!!shown[filter.id]"
          popup-role="dialog" @update:shown="value => onShown(filter, value)">
          <template #trigger>
            <NcButton :id="id + '-' + filter.id" :variant="isActive(filter) ? 'primary' : 'secondary'"
              :disabled="disabled" class="lf-filter-bar__trigger">
              <template #icon><NcIconSvgWrapper :path="filter.icon" :size="20" /></template>
              {{ filter.label }}
            </NcButton>
          </template>
          <div class="lf-filter-bar__popover" role="group" :aria-label="filter.label">
            <template v-if="filter.type === 'choice'">
              <div v-if="filter.negatable" class="lf-filter-bar__operators" role="group"
                :aria-label="t('librefinance', 'Condition')">
                <NcButton :id="id + '-' + filter.id + '-is'" variant="tertiary" :pressed="!filter.negated"
                  @click="emit('negate', filter.id, false)">{{ t('librefinance', 'Is') }}</NcButton>
                <NcButton :id="id + '-' + filter.id + '-not'" variant="tertiary" :pressed="!!filter.negated"
                  @click="emit('negate', filter.id, true)">{{ t('librefinance', 'Is not') }}</NcButton>
              </div>
              <NcTextField v-if="filter.searchable" v-model="optionSearch[filter.id]"
                :label="filter.searchLabel || filter.label" type="search" class="lf-filter-bar__option-search" />
              <div class="lf-filter-bar__options">
                <template v-for="option in visibleOptions(filter)"
                  :key="option.heading || (option.showAll ? 'show-all' : String(option.value))">
                <p v-if="option.heading" class="lf-contact-heading lf-filter-bar__heading">{{ option.heading === 'recent'
                  ? t('librefinance', 'Used recently') : t('librefinance', 'Other contacts') }}</p>
                <NcButton v-else-if="option.showAll" :id="id + '-' + filter.id + '-show-all'" variant="tertiary"
                  alignment="start" wide class="lf-filter-bar__option" @click="showingAll[filter.id] = true">
                  <span class="lf-contact-all">{{ t('librefinance', 'Show all') }}
                    <small>{{ n('librefinance', '%n contact not used recently', '%n contacts not used recently', option.showAll) }}</small></span>
                </NcButton>
                <NcButton v-else variant="tertiary" alignment="start" wide class="lf-filter-bar__option" :title="option.label"
                  :pressed="same(option.value, filter.value)" @click="choose(filter, option.value)">
                  <span class="lf-select-colored">
                    <LfColorDot v-if="option.color" :color="option.color" />
                    <LfRecordLogo v-if="option.account" :record="option.account" :size="20" />
                    <LfRecordLogo v-else-if="option.contact" kind="contacts" :record="option.contact" :size="20" />
                    <!-- A category shows its own name, with the parents smaller below it, wrapping instead of cut. -->
                    <span v-if="option.name" class="lf-filter-bar__option-text">
                      <span>{{ option.name }}</span>
                      <small v-if="option.parents" class="lf-filter-bar__option-parents">{{ option.parents }}</small>
                    </span>
                    <span v-else class="lf-filter-bar__option-text">{{ option.label }}<small v-if="option.idle"
                      class="lf-filter-bar__option-parents">{{ option.archived ? t('librefinance', 'Archived')
                        : t('librefinance', 'Not used recently') }}</small></span>
                  </span>
                </NcButton>
                </template>
                <p v-if="!visibleOptions(filter).length" class="lf-muted">{{ t('librefinance', 'No results') }}</p>
              </div>
            </template>
            <template v-else-if="filter.type === 'period' && drafts[filter.id]">
              <NcButton v-for="preset in presets" :key="preset.id" variant="tertiary" alignment="start" wide
                :pressed="filter.value?.from === preset.from && filter.value?.through === preset.through"
                @click="choose(filter, { op: 'between', from: preset.from, through: preset.through })">
                {{ preset.label }}
              </NcButton>
              <form class="lf-filter-bar__range" @submit.prevent="applyPeriod(filter)">
                <div class="lf-filter-bar__operators" role="group" :aria-label="t('librefinance', 'Condition')">
                  <NcButton v-for="op in PERIOD_OPERATORS" :id="id + '-' + filter.id + '-op-' + op" :key="op"
                    variant="tertiary" :pressed="drafts[filter.id].op === op"
                    @click="drafts[filter.id].op = op">{{ dateOperatorLabels[op] }}</NcButton>
                </div>
                <LfDateField :id="id + '-' + filter.id + '-from'" v-model="drafts[filter.id].from"
                  :label="drafts[filter.id].op === 'between' ? t('librefinance', 'From') : t('librefinance', 'Date')"
                  @validity-change="value => valid[filter.id].from = value" />
                <LfDateField v-if="drafts[filter.id].op === 'between'" :id="id + '-' + filter.id + '-through'"
                  v-model="drafts[filter.id].through"
                  :label="t('librefinance', 'Through')" @validity-change="value => valid[filter.id].through = value" />
                <p v-if="periodInvalid(filter) && (drafts[filter.id].from || drafts[filter.id].through
                  || !valid[filter.id].from || !valid[filter.id].through)" class="lf-error" role="alert">
                  {{ t('librefinance', 'Enter a valid date.') }}
                </p>
                <NcButton type="submit" variant="secondary" :disabled="periodInvalid(filter)">
                  {{ t('librefinance', 'Apply period') }}
                </NcButton>
              </form>
            </template>
            <form v-else-if="filter.type === 'amount' && drafts[filter.id]" class="lf-filter-bar__range"
              @submit.prevent="applyAmount(filter)">
              <div class="lf-filter-bar__operators" role="group" :aria-label="t('librefinance', 'Condition')">
                <NcButton v-for="op in AMOUNT_OPERATORS" :id="id + '-' + filter.id + '-op-' + op" :key="op"
                  variant="tertiary" :pressed="drafts[filter.id].op === op" :aria-label="operatorLabels[op]"
                  :title="operatorLabels[op]" @click="drafts[filter.id].op = op">
                  {{ op === 'between' ? operatorLabels.between : symbols[op] }}
                </NcButton>
              </div>
              <NcTextField :id="id + '-' + filter.id + '-min'" v-model="drafts[filter.id].min"
                :label="drafts[filter.id].op === 'between' ? t('librefinance', 'Minimum') : t('librefinance', 'Amount')"
                inputmode="decimal" />
              <NcTextField v-if="drafts[filter.id].op === 'between'" :id="id + '-' + filter.id + '-max'"
                v-model="drafts[filter.id].max" :label="t('librefinance', 'Maximum')" inputmode="decimal" />
              <NcButton type="submit" variant="secondary" :disabled="amountInvalid(filter)">
                {{ t('librefinance', 'Apply') }}
              </NcButton>
            </form>
            <NcButton v-if="isActive(filter)" variant="tertiary" wide @click="reset(filter); shown[filter.id] = false">
              {{ t('librefinance', 'Remove filter') }}
            </NcButton>
          </div>
        </NcPopover>
      </div>
    </div>
  </div>
</template>

<style scoped>
.lf-filter-bar { display: flex; flex-direction: column; gap: calc(var(--default-grid-baseline) * 2); margin-bottom: 12px; }
.lf-filter-bar__field { display: flex; align-items: flex-end; gap: var(--default-grid-baseline); max-width: 720px; }
.lf-filter-bar__field > :first-child { flex: 1 1 auto; }
.lf-filter-bar__panel {
  /* Floats over the list, so opening or closing it never moves what is under the pointer. */
  position: absolute; top: calc(100% + var(--default-grid-baseline)); inset-inline-start: 0; z-index: 20;
  width: min(720px, 100%); box-sizing: border-box;
  display: grid; grid-template-columns: repeat(auto-fill, minmax(160px, 1fr));
  gap: calc(var(--default-grid-baseline) * 2);
  padding: calc(var(--default-grid-baseline) * 2); border-radius: var(--border-radius-large);
  background: var(--color-main-background); box-shadow: 0 0 10px var(--color-box-shadow);
}
.lf-filter-bar__anchor { position: relative; }
.lf-filter-bar__trigger { width: 100%; }
.lf-filter-bar__toggle { position: relative; display: inline-flex; }
.lf-filter-bar__count {
  position: absolute; top: -4px; inset-inline-end: -4px; min-width: 16px; height: 16px; padding: 0 4px;
  border-radius: 8px; background: var(--color-primary-element); color: var(--color-primary-element-text);
  font-size: 11px; line-height: 16px; text-align: center; pointer-events: none;
}
.lf-filter-bar__popover {
  display: flex; flex-direction: column; gap: var(--default-grid-baseline);
  padding: calc(var(--default-grid-baseline) * 2); min-width: 260px; max-width: min(480px, 90vw);
}
/* Long names wrap: an option never hides the end of its name behind an ellipsis. */
.lf-filter-bar__option { height: auto !important; min-height: var(--default-clickable-area); }
.lf-filter-bar__option :deep(.button-vue__text) { white-space: normal; overflow: visible; text-overflow: clip; text-align: start; }
/* The dot or logo sits in the middle of the name and its parents line. */
.lf-filter-bar__option .lf-select-colored { display: flex; align-items: center; gap: 8px; min-width: 0; }
.lf-filter-bar__option .lf-select-colored > :not(.lf-filter-bar__option-text) { flex: none; }
/* Beats the shared ellipsis rule of .lf-select-colored's last span. */
.lf-filter-bar__option .lf-select-colored > .lf-filter-bar__option-text { display: grid; min-width: 0; white-space: normal;
  overflow: visible; text-overflow: clip; overflow-wrap: anywhere; padding-block: 4px; }
.lf-filter-bar__option-parents { color: var(--color-text-maxcontrast); font-size: 11px; line-height: 1.35; }
.lf-filter-bar__heading { margin: 0; padding: 8px 12px 2px; }
.lf-filter-bar__options { display: flex; flex-direction: column; max-height: 320px; overflow-y: auto; }
.lf-filter-bar__range { display: flex; flex-direction: column; gap: calc(var(--default-grid-baseline) * 2); margin-top: var(--default-grid-baseline); }
.lf-filter-bar__operators { display: flex; flex-wrap: wrap; gap: 2px; }
.lf-filter-bar__chips { display: flex; flex-wrap: wrap; align-items: center; gap: var(--default-grid-baseline); margin: 0; padding: 0; list-style: none; }
</style>
