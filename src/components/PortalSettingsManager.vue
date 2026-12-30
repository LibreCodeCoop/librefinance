<!-- SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
import { computed, inject, onMounted, ref, watch } from 'vue'
import { n, t } from '@nextcloud/l10n'
import NcAvatar from '@nextcloud/vue/components/NcAvatar'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import LfContactName from './LfContactName.vue'
import LfSelect from './LfSelect.vue'
import LfContactSelect from './LfContactSelect.vue'
import LfUserField from './LfUserField.vue'
import PayeeConfirmationQueue from './PayeeConfirmationQueue.vue'
import { generateUrl } from '@nextcloud/router'
import { financeApi, financeError } from '../services/api.js'
import { formatInstantDate } from '../date.js'
import { portalWidgetLabels, memberWidgetLabels } from '../portalWidgets.js'
import { PROMPT_INTERVALS, promptSettingsPayload } from '../paymentDetailsPrompt.js'

const w = inject('lfWorkspace')
const { activeId } = w
const profileLabels = {
  viewer: t('librefinance', 'Viewer'),
  auditor: t('librefinance', 'Auditor'),
  operator: t('librefinance', 'Operator'),
  manager: t('librefinance', 'Manager'),
  owner: t('librefinance', 'Owner'),
  portal: t('librefinance', 'Portal (cooperative members and clients)'),
}
const kindLabels = {
  customer: t('librefinance', 'Customer'),
  vendor: t('librefinance', 'Supplier'),
  both: t('librefinance', 'Customer and supplier'),
  payee: t('librefinance', 'Payee (purchases only)'),
}
const grants = ref([])
// One line per account: the same person may be registered as more than one contact.
const accounts = computed(() => {
  const byUid = new Map()
  for (const grant of grants.value) {
    if (!byUid.has(grant.uid)) byUid.set(grant.uid, { uid: grant.uid, name: grant.displayName, enabled: grant.accountEnabled, grants: [] })
    byUid.get(grant.uid).grants.push(grant)
  }
  return [...byUid.values()].sort((a, b) => a.name.localeCompare(b.name))
})
const grantDetail = grant => (kindLabels[grant.contactKind] || grant.contactKind)
  + (grant.contactActive ? '' : ' · ' + t('librefinance', 'archived, shows nothing in the portal'))
const uploads = ref([])
const uid = ref('')
const contactId = ref(0)
const profiles = ref([])
const profile = ref('portal')
const draft = ref([])
const problem = ref('')
const saved = ref('')
const busy = ref(false)
let sequence = 0

// Asking portal members for their payment details when they open LibreFinance.
const promptMode = ref('off')
const promptInterval = ref(0)
const promptCanManage = ref(false)
const promptLoaded = ref(false)
const promptModeOptions = [
  { value: 'off', label: t('librefinance', 'Do not ask') },
  { value: 'missing', label: t('librefinance', 'Ask only members without payment details') },
  { value: 'missing_and_confirm', label: t('librefinance', 'Ask members without payment details and ask the others to confirm theirs') },
]
// A stored interval outside the usual choices (set through the API) stays selectable.
const promptIntervalOptions = computed(() => [...new Set([...PROMPT_INTERVALS, Number(promptInterval.value) || 0])]
  .sort((a, b) => a - b)
  .map(months => ({
    value: months,
    label: months === 0 ? t('librefinance', 'Only once') : n('librefinance', 'Again every %n month', 'Again every %n months', months),
  })))

async function loadPrompt() {
  promptLoaded.value = false
  try {
    const r = await financeApi('librefinance', Number(activeId.value), '/payment-details-prompt')
    promptMode.value = r.mode
    promptInterval.value = r.intervalMonths
    promptCanManage.value = r.canManage
    promptLoaded.value = true
  } catch {
    promptCanManage.value = false
  }
}

function savePrompt() {
  run(async () => {
    const r = await financeApi('librefinance', Number(activeId.value), '/payment-details-prompt', 'PUT',
      promptSettingsPayload(promptMode.value, promptInterval.value))
    promptMode.value = r.mode
    promptInterval.value = r.intervalMonths
  }, t('librefinance', 'Payment details request saved.'))
}

const profileOptions = computed(() => profiles.value.map(p => ({ value: p.profile, label: profileLabels[p.profile] || p.profile })))
const current = computed(() => profiles.value.find(p => p.profile === profile.value) || null)
const labels = computed(() => profile.value === 'portal' ? portalWidgetLabels() : memberWidgetLabels())

async function load() {
  const token = ++sequence
  problem.value = ''
  try {
    const space = Number(activeId.value)
    const [g, p, u] = await Promise.all([
      financeApi('librefinance', space, '/portal-grants'),
      financeApi('librefinance', space, '/dashboard-profiles'),
      financeApi('librefinance', space, '/portal-uploads?status=pending'),
    ])
    if (token !== sequence) return
    grants.value = g.grants
    uploads.value = u.uploads
    profiles.value = p.profiles
    resetDraft()
  } catch (e) { if (token === sequence) problem.value = financeError(e) }
}
watch(activeId, () => {
  contactId.value = 0
  load()
  loadPrompt()
})
watch(profile, () => resetDraft())
onMounted(() => {
  load()
  loadPrompt()
})

function resetDraft() {
  draft.value = (current.value?.widgets || []).map(item => ({ ...item }))
}

async function run(action, done) {
  busy.value = true
  problem.value = ''
  saved.value = ''
  try {
    await action()
    saved.value = done
  } catch (e) { problem.value = financeError(e) } finally { busy.value = false }
}

function addGrant() {
  if (!uid.value.trim() || !contactId.value) return
  run(async () => {
    const r = await financeApi('librefinance', Number(activeId.value), '/portal-grants', 'POST',
      { uid: uid.value.trim(), contactId: Number(contactId.value) })
    grants.value = r.grants
    uid.value = ''
    contactId.value = 0
  }, t('librefinance', 'Portal access granted.'))
}

function review(upload, decision) {
  run(async () => {
    const r = await financeApi('librefinance', Number(activeId.value), '/portal-uploads/' + Number(upload.id) + '/review',
      'POST', { decision })
    uploads.value = r.uploads.filter(item => item.status === 'pending')
  }, decision === 'accept' ? t('librefinance', 'File accepted.') : t('librefinance', 'File rejected.'))
}

function uploadUrl(upload) {
  return generateUrl('/apps/librefinance/api/evidence/v1/spaces/' + Number(activeId.value) + '/evidence/'
    + encodeURIComponent(upload.evidenceId) + '/download?subjectType=document&subjectId=invoice:' + Number(upload.documentId))
}

function revoke(grant) {
  run(async () => {
    const r = await financeApi('librefinance', Number(activeId.value), '/portal-grants/' + Number(grant.id), 'DELETE')
    grants.value = r.grants
  }, t('librefinance', 'Portal access revoked.'))
}

function move(index, delta) {
  const target = index + delta
  if (target < 0 || target >= draft.value.length) return
  const list = [...draft.value]
  const [item] = list.splice(index, 1)
  list.splice(target, 0, item)
  draft.value = list
}

function toggle(item) {
  if (item.visible && draft.value.filter(i => i.visible).length === 1) return
  item.visible = !item.visible
}

function saveSet() {
  run(async () => {
    const r = await financeApi('librefinance', Number(activeId.value), '/dashboard-profiles/' + profile.value, 'PUT',
      { widgets: draft.value.map(({ id, width, visible }) => ({ id, width, visible })) })
    profiles.value = r.profiles
    resetDraft()
  }, t('librefinance', 'Widget set saved.'))
}

function resetSet() {
  run(async () => {
    const r = await financeApi('librefinance', Number(activeId.value), '/dashboard-profiles/' + profile.value, 'DELETE')
    profiles.value = r.profiles
    resetDraft()
  }, t('librefinance', 'Widget set restored to the defaults.'))
}
</script>

<template>
  <div class="lf-portal-settings">
    <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
    <NcNoteCard v-if="saved" type="success" role="status">{{ saved }}</NcNoteCard>

    <section class="lf-portal-settings__block">
      <div class="lf-section-heading">
        <h2>{{ t('librefinance', 'Portal access') }}</h2>
      </div>
      <p class="lf-muted">{{ t('librefinance', 'People listed here can sign in and see only the invoices and bills of their own contact. This access alone shows nothing else of this workspace.') }}</p>
      <p class="lf-muted">{{ t('librefinance', 'The access is created when you choose the Nextcloud account in the contact record. Someone registered twice, for example as customer and as supplier, has both contacts on the same line.') }}</p>
      <table v-if="accounts.length" class="lf-table lf-portal-access">
        <thead>
          <tr>
            <th>{{ t('librefinance', 'Who signs in') }}</th>
            <th>{{ t('librefinance', 'Sees the documents of') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="account in accounts" :key="account.uid">
            <td>
              <span class="lf-portal-access__account">
                <NcAvatar :user="account.uid" :display-name="account.name" :size="32" disable-menu disable-tooltip hide-status aria-hidden="true" />
                <span>
                  {{ account.name }}
                  <small class="lf-muted">{{ account.uid }}</small>
                  <small v-if="!account.enabled" class="lf-muted">{{ t('librefinance', 'Account disabled in Nextcloud: cannot sign in') }}</small>
                </span>
              </span>
            </td>
            <td>
              <ul class="lf-portal-access__contacts">
                <li v-for="grant in account.grants" :key="grant.id">
                  <span>
                    <LfContactName :id="grant.contactId" :name="grant.contactName" />
                    <small class="lf-muted">{{ grantDetail(grant) }}</small>
                  </span>
                  <NcButton variant="tertiary" :disabled="busy"
                    :aria-label="t('librefinance', 'Remove the access of {account} to {contact} ({detail})', { account: account.name, contact: grant.contactName, detail: grantDetail(grant) }, { escape: false, sanitize: false })"
                    @click="revoke(grant)">
                    {{ t('librefinance', 'Remove access') }}
                  </NcButton>
                </li>
              </ul>
            </td>
          </tr>
        </tbody>
      </table>
      <p v-else class="lf-muted">{{ t('librefinance', 'No account has portal access yet.') }}</p>
      <h3>{{ t('librefinance', 'Give access to another account') }}</h3>
      <p class="lf-muted">{{ t('librefinance', 'For example, for the accountant of a customer to see that customer’s documents.') }}</p>
      <form class="lf-portal-settings__grant" @submit.prevent="addGrant">
        <LfUserField id="lf-portal-account" v-model="uid" :label="t('librefinance', 'Nextcloud account')" />
        <LfContactSelect id="lf-portal-contact" v-model="contactId"
          :label="t('librefinance', 'Contact')" />
        <NcButton type="submit" variant="primary" :disabled="busy || !uid.trim() || !contactId">
          {{ t('librefinance', 'Grant portal access') }}
        </NcButton>
      </form>
    </section>

    <section class="lf-portal-settings__block">
      <div class="lf-section-heading">
        <h2>{{ t('librefinance', 'Files sent through the portal') }}</h2>
        <p>{{ t('librefinance', 'Files cooperative members and clients sent for their documents. Accept to keep them on the document; reject to remove them from it (the file stays in the folder).') }}</p>
      </div>
      <table v-if="uploads.length" class="lf-table">
        <thead>
          <tr>
            <th>{{ t('librefinance', 'Document') }}</th>
            <th>{{ t('librefinance', 'Contact') }}</th>
            <th>{{ t('librefinance', 'Sent by') }}</th>
            <th>{{ t('librefinance', 'Date') }}</th>
            <th><span class="hidden-visually">{{ t('librefinance', 'Actions') }}</span></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="upload in uploads" :key="upload.id">
            <td><a :href="uploadUrl(upload)" download>{{ upload.documentNumber }}</a></td>
            <td><LfContactName :id="upload.contactId" :name="upload.contactName" /></td>
            <td>{{ upload.displayName }}</td>
            <td>{{ formatInstantDate(upload.createdAt) }}</td>
            <td>
              <NcButton variant="primary" :disabled="busy" @click="review(upload, 'accept')">{{ t('librefinance', 'Accept') }}</NcButton>
              <NcButton variant="tertiary" :disabled="busy" @click="review(upload, 'reject')">{{ t('librefinance', 'Reject') }}</NcButton>
            </td>
          </tr>
        </tbody>
      </table>
      <p v-else class="lf-muted">{{ t('librefinance', 'No file waiting for review.') }}</p>
    </section>

    <PayeeConfirmationQueue class="lf-portal-settings__block" />

    <section v-if="promptLoaded" class="lf-portal-settings__block" aria-labelledby="lf-portal-prompt-heading">
      <div class="lf-section-heading">
        <h2 id="lf-portal-prompt-heading">{{ t('librefinance', 'Ask members for their payment details') }}</h2>
        <p>{{ t('librefinance', 'When a member with portal access opens LibreFinance, a short wizard asks for the Pix key or bank account where the cooperative pays them, or asks them to confirm the registered one. Details they send still wait for your confirmation. Members who do not open LibreFinance get a Nextcloud notification.') }}</p>
      </div>
      <form class="lf-portal-settings__grant" @submit.prevent="savePrompt">
        <LfSelect id="lf-portal-prompt-mode" v-model="promptMode" :options="promptModeOptions"
          :label="t('librefinance', 'Ask for payment details')" :disabled="!promptCanManage" />
        <LfSelect v-if="promptMode === 'missing_and_confirm'" id="lf-portal-prompt-interval" v-model="promptInterval"
          :options="promptIntervalOptions" :label="t('librefinance', 'Confirmation')" :disabled="!promptCanManage" />
        <NcButton v-if="promptCanManage" type="submit" variant="primary" :disabled="busy">
          {{ t('librefinance', 'Save') }}
        </NcButton>
      </form>
      <p v-if="!promptCanManage" class="lf-muted">{{ t('librefinance', 'Only who manages payment details can change this.') }}</p>
    </section>

    <section class="lf-portal-settings__block">
      <div class="lf-section-heading">
        <h2>{{ t('librefinance', 'Home widgets by profile') }}</h2>
        <p>{{ t('librefinance', 'Choose which widgets each profile sees on its home, and in which order. Members can still arrange their own home; a widget set never grants access to anything.') }}</p>
      </div>
      <LfSelect id="lf-portal-profile" v-model="profile" :options="profileOptions" :label="t('librefinance', 'Profile')" />
      <p v-if="current" class="lf-muted">
        {{ current.isDefault ? t('librefinance', 'This profile uses the default widgets.') : t('librefinance', 'This profile has its own widget set.') }}
      </p>
      <ol class="lf-portal-settings__widgets">
        <li v-for="(item, index) in draft" :key="item.id">
          <NcCheckboxRadioSwitch :model-value="item.visible" @update:model-value="toggle(item)">
            {{ labels[item.id] || item.id }}
          </NcCheckboxRadioSwitch>
          <NcCheckboxRadioSwitch :model-value="item.width === 2" @update:model-value="item.width = $event ? 2 : 1">
            {{ t('librefinance', 'Wide') }}
          </NcCheckboxRadioSwitch>
          <NcButton variant="tertiary" :disabled="index === 0"
            :aria-label="t('librefinance', 'Move {widget} up', { widget: labels[item.id] || item.id }, { escape: false, sanitize: false })"
            @click="move(index, -1)">↑</NcButton>
          <NcButton variant="tertiary" :disabled="index === draft.length - 1"
            :aria-label="t('librefinance', 'Move {widget} down', { widget: labels[item.id] || item.id }, { escape: false, sanitize: false })"
            @click="move(index, 1)">↓</NcButton>
        </li>
      </ol>
      <div class="lf-portal-settings__actions">
        <NcButton variant="primary" :disabled="busy || !current" @click="saveSet">{{ t('librefinance', 'Save widget set') }}</NcButton>
        <NcButton variant="secondary" :disabled="busy || !current || current.isDefault" @click="resetSet">
          {{ t('librefinance', 'Restore defaults') }}
        </NcButton>
      </div>
    </section>
  </div>
</template>

<style scoped>
.lf-portal-settings { display: flex; flex-direction: column; gap: calc(var(--default-grid-baseline) * 6); }
.lf-portal-settings__block { display: flex; flex-direction: column; gap: calc(var(--default-grid-baseline) * 3); }
.lf-portal-settings__grant { display: flex; flex-wrap: wrap; align-items: flex-end; gap: calc(var(--default-grid-baseline) * 3); }
.lf-portal-settings__grant > * { width: auto; min-width: 220px; max-width: 320px; }
.lf-portal-access { width: 100%; border-collapse: collapse; }
.lf-portal-access th, .lf-portal-access td { padding: calc(var(--default-grid-baseline) * 2) var(--default-grid-baseline); border-bottom: 1px solid var(--color-border); vertical-align: top; }
.lf-portal-access th { color: var(--color-text-maxcontrast); font-weight: 600; }
.lf-portal-access small { display: block; }
.lf-portal-access__account { display: inline-flex; align-items: center; gap: calc(var(--default-grid-baseline) * 2); }
.lf-portal-access__contacts { display: flex; flex-direction: column; gap: calc(var(--default-grid-baseline) * 2); margin: 0; padding: 0; list-style: none; }
.lf-portal-access__contacts li { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: calc(var(--default-grid-baseline) * 2); }
.lf-portal-settings__widgets { display: flex; flex-direction: column; gap: var(--default-grid-baseline); padding: 0; list-style: none; }
.lf-portal-settings__widgets li { display: flex; flex-wrap: wrap; align-items: center; gap: calc(var(--default-grid-baseline) * 3); }
.lf-portal-settings__actions { display: flex; gap: calc(var(--default-grid-baseline) * 2); }
</style>
