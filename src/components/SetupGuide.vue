<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { mdiCheckCircle, mdiCircleOutline, mdiMinusCircleOutline } from '@mdi/js'
import { financeApi, financeError } from '../services/api.js'
import { setupState, withSkipped } from '../setupGuide.js'

// First steps in a new workspace. The server says which steps this person can do and
// which are done, from the records of the workspace.
const props = defineProps({ spaceId: { type: Number, required: true } })
const emit = defineEmits(['open'])

const guide = ref(null)
const busy = ref(false)
const problem = ref('')
const state = computed(() => setupState(guide.value))
let sequence = 0

const purposes = [
  { value: 'personal', label: t('librefinance', 'My home') },
  { value: 'business', label: t('librefinance', 'A small business') },
  { value: 'organization', label: t('librefinance', 'An organization with several people') },
]
const texts = {
  company: { name: t('librefinance', 'Register the company'), help: t('librefinance', 'Name and tax ID used in invoices and reports.') },
  account: { name: t('librefinance', 'Add a bank account'), help: t('librefinance', 'Cash already exists. Add each bank account that you use.') },
  opening: { name: t('librefinance', 'Enter the opening balances'), help: t('librefinance', 'How much each account had when you started. Do this before the first entry of the account.') },
  categories: { name: t('librefinance', 'Create categories'), help: t('librefinance', 'Groups such as rent or sales, to see where the money goes.') },
  contacts: { name: t('librefinance', 'Add a customer or supplier'), help: t('librefinance', 'People and companies that you pay or that pay you.') },
  people: { name: t('librefinance', 'Invite someone'), help: t('librefinance', 'Choose what each person can see and do.') },
  entry: { name: t('librefinance', 'Record the first entry'), help: t('librefinance', 'An expense that you paid or money that you received.') },
}
const stateLabel = step => step.done ? t('librefinance', 'Done')
  : step.skipped ? t('librefinance', 'Skipped') : t('librefinance', 'To do')

async function load() {
  const token = ++sequence
  guide.value = null
  problem.value = ''
  try {
    const data = await financeApi('librefinance', props.spaceId, '/setup-guide')
    if (token === sequence) guide.value = data
  } catch {
    // The checklist is only help: without it the overview still works.
  }
}
watch(() => props.spaceId, load, { immediate: true })

async function save(change) {
  if (busy.value || !guide.value) return
  const token = sequence
  busy.value = true
  problem.value = ''
  try {
    const data = await financeApi('librefinance', props.spaceId, '/setup-guide', 'PUT', {
      purpose: guide.value.purpose, hidden: guide.value.hidden,
      skipped: guide.value.steps.filter(step => step.skipped).map(step => step.id), ...change,
    })
    if (token === sequence) guide.value = data
  } catch (error) {
    if (token === sequence) problem.value = financeError(error)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <section v-if="state.shown" class="lf-section lf-setup" data-testid="setup-guide" aria-labelledby="lf-setup-heading">
    <div class="lf-setup-head">
      <div>
        <h3 id="lf-setup-heading">{{ t('librefinance', 'First steps') }}</h3>
        <p class="lf-muted" role="status">{{ state.finished
          ? t('librefinance', 'All steps are done or skipped.')
          : t('librefinance', '{done} of {total} steps done or skipped. All of them are optional.', { done: state.handled, total: state.total }) }}</p>
      </div>
      <NcButton variant="tertiary" :disabled="busy" @click="save({ hidden: true })">{{ t('librefinance', 'Hide first steps') }}</NcButton>
    </div>
    <NcNoteCard v-if="problem" type="error">{{ problem }}</NcNoteCard>
    <fieldset class="lf-setup-purpose">
      <legend>{{ t('librefinance', 'What is this workspace for?') }}</legend>
      <NcCheckboxRadioSwitch v-for="item in purposes" :key="item.value" type="radio" name="lf-setup-purpose"
        :value="item.value" :model-value="guide.purpose" @update:model-value="save({ purpose: $event })">{{ item.label }}</NcCheckboxRadioSwitch>
    </fieldset>
    <ol class="lf-setup-steps">
      <li v-for="step in guide.steps" :key="step.id" :data-step="step.id" :data-done="step.done">
        <NcIconSvgWrapper :size="22" :name="stateLabel(step)"
          :path="step.done ? mdiCheckCircle : step.skipped ? mdiMinusCircleOutline : mdiCircleOutline" />
        <div><strong>{{ texts[step.id].name }}</strong><span class="lf-muted">{{ texts[step.id].help }}</span></div>
        <div v-if="!step.done" class="lf-setup-actions">
          <NcButton variant="tertiary" :disabled="busy" :aria-label="(step.skipped
              ? t('librefinance', 'Do not skip: {step}', { step: texts[step.id].name }, { escape: false, sanitize: false })
              : t('librefinance', 'Skip: {step}', { step: texts[step.id].name }, { escape: false, sanitize: false }))"
            @click="save({ skipped: withSkipped(guide, step.id, !step.skipped) })">
            {{ step.skipped ? t('librefinance', 'Do not skip') : t('librefinance', 'Skip') }}</NcButton>
          <NcButton variant="secondary" :aria-label="t('librefinance', 'Open: {step}', { step: texts[step.id].name }, { escape: false, sanitize: false })"
            @click="emit('open', step.id)">{{ t('librefinance', 'Open') }}</NcButton>
        </div>
      </li>
    </ol>
  </section>
  <NcButton v-else-if="state.available && !state.finished" variant="tertiary" class="lf-setup-reopen" :disabled="busy"
    @click="save({ hidden: false })">{{ t('librefinance', 'Show first steps') }}</NcButton>
</template>

<style scoped>
.lf-setup-head { display: flex; flex-wrap: wrap; align-items: flex-start; justify-content: space-between; gap: calc(2 * var(--default-grid-baseline)); }
.lf-setup-purpose { border: 0; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: 0 calc(4 * var(--default-grid-baseline)); }
.lf-setup-purpose legend { font-weight: bold; }
.lf-setup-steps { list-style: none; margin: 0; padding: 0; }
.lf-setup-steps li {
  display: flex; align-items: center; gap: calc(3 * var(--default-grid-baseline));
  padding: calc(2 * var(--default-grid-baseline)) 0; border-block-start: 1px solid var(--color-border);
}
.lf-setup-steps li > div:nth-child(2) { flex: 1; min-width: 0; display: grid; }
.lf-setup-steps li[data-done=true] :deep(.icon-vue) { color: var(--color-success-text); }
.lf-setup-actions { display: flex; gap: var(--default-grid-baseline); }
@media (max-width: 600px) {
  .lf-setup-steps li { flex-wrap: wrap; }
  .lf-setup-steps li > div:nth-child(2) { flex-basis: 70%; }
  .lf-setup-actions { margin-inline-start: auto; }
}
</style>
