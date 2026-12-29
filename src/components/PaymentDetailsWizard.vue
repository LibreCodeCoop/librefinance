<!-- SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
// Asks a portal member, step by step, for the payment details of each granted contact the workspace asks for:
// confirm the details payments use, or send new ones (they still wait for the finance team's confirmation).
// The server decides who is asked and why (GET /api/portal/payment-details/prompt); "Not now" waits a day.
import { computed, onMounted, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import PortalPaymentDetails from './PortalPaymentDetails.vue'
import { destinationToConfirm, nextPrompt, nextStep, promptKey, promptSteps } from '../paymentDetailsPrompt.js'

const emit = defineEmits(['changed'])

const PROMPT_URL = '/apps/librefinance/api/portal/payment-details/prompt'
const open = ref(false)
const prompts = ref([])
const handled = ref([])
const step = ref('intro')
const destinations = ref([])
const loadingList = ref(false)
const working = ref(false)
const problem = ref('')
// The embedded form is saving, or holds details not sent yet: finishing the step would lose them.
const formBusy = ref(false)
// A close asked while a confirmation is saved: postponed once it settles.
let closeRequested = false

const current = computed(() => nextPrompt(prompts.value, handled.value))
const grant = computed(() => current.value
  ? { spaceId: current.value.spaceId, contactId: current.value.contactId, contactName: current.value.contactName,
      spaceName: current.value.spaceName }
  : null)
const steps = computed(() => promptSteps(current.value))
const stepNumber = computed(() => Math.max(1, steps.value.indexOf(step.value) + 1))
const toConfirm = computed(() => destinationToConfirm(current.value, destinations.value))
const others = computed(() => destinations.value.filter(d => !toConfirm.value || d.id !== toConfirm.value.id))
const showsSpace = computed(() => new Set(prompts.value.map(p => p.spaceId)).size > 1)
const title = computed(() => current.value?.reason === 'confirm'
  ? t('librefinance', 'Confirm your payment details')
  : t('librefinance', 'Complete your payment details'))
const methodLabels = {
  pix_key: t('librefinance', 'Pix key'),
  pix_account: t('librefinance', 'Pix to bank account'),
  ted: t('librefinance', 'TED bank transfer'),
  internal: t('librefinance', 'Transfer within the same bank'),
}
const statusLabels = {
  confirmed: t('librefinance', 'Confirmed'),
  pending: t('librefinance', 'Waiting for finance confirmation'),
}

onMounted(async () => {
  try {
    const { data } = await axios.get(generateUrl(PROMPT_URL))
    if (data.show && data.prompts.length) {
      prompts.value = data.prompts
      begin()
      open.value = true
    }
  } catch {
    // The portal works without the wizard.
  }
})

function begin() {
  step.value = 'intro'
  formBusy.value = false
  problem.value = ''
  destinations.value = []
}

async function loadDestinations() {
  const g = grant.value
  if (!g) return
  loadingList.value = true
  problem.value = ''
  try {
    const { data } = await axios.get(generateUrl('/apps/librefinance/api/portal/spaces/' + Number(g.spaceId)
      + '/contacts/' + Number(g.contactId) + '/payment-destinations'))
    if (promptKey(grant.value) === promptKey(g)) destinations.value = data.destinations
  } catch {
    problem.value = t('librefinance', 'Your payment details could not be loaded. Try again later.')
  } finally {
    loadingList.value = false
  }
}

async function go(options = {}) {
  problem.value = ''
  step.value = nextStep(current.value, step.value, options)
  if (step.value === 'confirm') await loadDestinations()
}

async function confirmCorrect() {
  const target = toConfirm.value
  const g = grant.value
  if (!target || !g || working.value) return
  working.value = true
  problem.value = ''
  try {
    await axios.post(generateUrl('/apps/librefinance/api/portal/spaces/' + Number(g.spaceId) + '/contacts/'
      + Number(g.contactId) + '/payment-destinations/' + Number(target.id) + '/confirm'),
    { updatedAt: Number(target.updatedAt) })
    emit('changed')
    await go({ confirmed: true })
  } catch (error) {
    if (error?.response?.data?.error === 'concurrent_change') {
      // The finance team changed these details meanwhile: show them again before any confirmation.
      await loadDestinations()
      problem.value = t('librefinance', 'These payment details changed meanwhile. Check them again.')
    } else {
      problem.value = t('librefinance', 'Your confirmation could not be saved. Try again later.')
    }
  } finally {
    working.value = false
    if (closeRequested) {
      closeRequested = false
      postpone()
    }
  }
}

// After the last step of a contact: the next contact asked for, or the end.
function nextContact() {
  if (current.value) handled.value = [...handled.value, promptKey(current.value)]
  if (current.value) {
    begin()
  } else {
    open.value = false
  }
}

async function postpone() {
  if (working.value) {
    closeRequested = true
    return
  }
  working.value = true
  try {
    await axios.post(generateUrl('/apps/librefinance/api/portal/payment-details/postpone'))
  } catch {
    // Closing still closes; the wizard comes back next time.
  } finally {
    working.value = false
    open.value = false
  }
}

// Closing the dialog before the end is "not now"; after the last step it only closes.
function onOpen(value) {
  if (value) return
  if (step.value === 'done' && !nextPrompt(prompts.value, [...handled.value, promptKey(current.value)])) {
    open.value = false
    return
  }
  postpone()
}
</script>

<template>
  <NcDialog v-if="current" :open="open" :name="title" size="normal" content-classes="lf-finance-dialog-content"
    @update:open="onOpen">
    <div class="lf-payment-wizard">
      <p class="lf-muted" aria-live="polite">
        {{ t('librefinance', 'Step {step} of {steps}', { step: stepNumber, steps: steps.length }) }}
        <span v-if="prompts.length > 1"> · {{ current.contactName }}<span v-if="showsSpace"> ({{ current.spaceName }})</span></span>
      </p>
      <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>

      <template v-if="step === 'intro'">
        <p v-if="current.reason === 'confirm'">
          {{ t('librefinance', 'The cooperative asks you to check that the details where it pays you are still correct. It takes less than a minute.') }}
        </p>
        <p v-else>
          {{ t('librefinance', 'The cooperative has no Pix key or bank account to pay you. Tell us where you want to be paid.') }}
        </p>
        <p class="lf-muted">{{ t('librefinance', 'Details you send are used only after the finance team confirms them.') }}</p>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" :disabled="working" @click="postpone">{{ t('librefinance', 'Not now') }}</NcButton>
          <NcButton variant="primary" :disabled="working" @click="go()">{{ t('librefinance', 'Continue') }}</NcButton>
        </div>
      </template>

      <template v-else-if="step === 'confirm'">
        <NcLoadingIcon v-if="loadingList" :size="20" />
        <template v-else>
          <section v-if="toConfirm" class="lf-payment-wizard__current" aria-labelledby="lf-payment-wizard-current">
            <h3 id="lf-payment-wizard-current">{{ t('librefinance', 'Payments use these details') }}</h3>
            <p>
              {{ methodLabels[toConfirm.method] || toConfirm.method }}
              <span class="lf-code">{{ toConfirm.masked }}</span>
            </p>
            <p v-if="toConfirm.holderName" class="lf-muted">{{ toConfirm.holderName }}</p>
          </section>
          <p v-else class="lf-muted">{{ t('librefinance', 'No payment details registered.') }}</p>
          <template v-if="others.length">
            <h3>{{ t('librefinance', 'Other registered details') }}</h3>
            <ul class="lf-payment-wizard__list">
              <li v-for="d in others" :key="d.id">
                {{ methodLabels[d.method] || d.method }} <span class="lf-code">{{ d.masked }}</span>
                <span class="lf-muted"> · {{ statusLabels[d.status] || d.status }}</span>
              </li>
            </ul>
          </template>
        </template>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" :disabled="working" @click="postpone">{{ t('librefinance', 'Not now') }}</NcButton>
          <NcButton variant="secondary" :disabled="working || loadingList" @click="go()">
            {{ t('librefinance', 'Send other details') }}
          </NcButton>
          <NcButton variant="primary" :disabled="working || loadingList || !toConfirm" @click="confirmCorrect">
            {{ t('librefinance', 'It is correct') }}
          </NcButton>
        </div>
      </template>

      <template v-else-if="step === 'details' && grant">
        <PortalPaymentDetails :grant="grant" @changed="emit('changed')" @busy="formBusy = $event" />
        <p v-if="formBusy" class="lf-muted">{{ t('librefinance', 'Send or cancel the details you are filling in to finish.') }}</p>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" :disabled="working" @click="postpone">{{ t('librefinance', 'Not now') }}</NcButton>
          <NcButton variant="primary" :disabled="working || formBusy" @click="go()">{{ t('librefinance', 'Done') }}</NcButton>
        </div>
      </template>

      <template v-else-if="step === 'done'">
        <p role="status">{{ t('librefinance', 'Thank you. You can review your payment details at any time in the portal.') }}</p>
        <div class="lf-form-actions">
          <NcButton variant="primary" @click="nextContact">
            {{ nextPrompt(prompts, [...handled, promptKey(current)]) ? t('librefinance', 'Next contact') : t('librefinance', 'Close') }}
          </NcButton>
        </div>
      </template>
    </div>
  </NcDialog>
</template>

<style scoped>
.lf-payment-wizard { display: flex; flex-direction: column; gap: calc(var(--default-grid-baseline) * 3); }
.lf-payment-wizard__current { padding: calc(var(--default-grid-baseline) * 3); border: 1px solid var(--color-border);
  border-radius: var(--border-radius-large); }
.lf-payment-wizard__current h3 { margin-top: 0; }
.lf-payment-wizard__list { margin: 0; padding-inline-start: 1.2em; list-style: disc; }
</style>
