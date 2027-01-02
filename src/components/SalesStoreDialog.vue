<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { inject, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import LfSelect from './LfSelect.vue'
import { accountOptions, categoryName, roleClasses, roleName, salesError, storeForm, storePayload } from '../dailySales.js'
import { formatInstantDate } from '../date.js'
import { financeApi } from '../services/api.js'

const props = defineProps({
  store: { type: Object, default: null },
  // Names a waiting closing needs an account for.
  missing: { type: Object, default: null },
})
const emit = defineEmits(['close', 'saved', 'changed'])
const w = inject('lfWorkspace')
const spaceId = Number(w.activeId.value)
const form = ref(storeForm(props.store, props.missing))
const tokens = ref(props.store?.tokens || [])
const tokenName = ref('')
const secret = ref('')
const busy = ref(false)
const error = ref('')
const options = classes => accountOptions(w.accounts.value, classes)
const groups = [
  { key: 'methods', title: t('librefinance', 'Payment methods'), classes: ['asset'], add: t('librefinance', 'Add a payment method'),
    help: t('librefinance', 'A cash or bank account means that the money is already there. Any other account waits for the deposit.') },
  { key: 'categories', title: t('librefinance', 'Sales categories'), classes: ['revenue'], add: t('librefinance', 'Add a category'),
    help: t('librefinance', 'Use the names of the file. The name “sales” is used when the file has no categories.') },
]

async function run(work) {
  if (busy.value) return
  busy.value = true
  error.value = ''
  try {
    await work()
  } catch (cause) {
    error.value = salesError(cause)
  } finally {
    busy.value = false
  }
}
const save = () => run(async () => {
  const data = storePayload(form.value)
  await financeApi('librefinance', spaceId, '/sales-stores' + (props.store ? '/' + props.store.id : ''), props.store ? 'PUT' : 'POST',
    props.store ? { ...data, active: form.value.active, expectedVersion: props.store.version } : { ...data, code: form.value.code.trim() })
  emit('saved')
})
const createToken = () => run(async () => {
  const created = await financeApi('librefinance', spaceId, '/sales-stores/' + props.store.id + '/tokens', 'POST', { name: tokenName.value })
  secret.value = created.token
  tokenName.value = ''
  tokens.value = [...tokens.value, { id: created.id, name: created.name, createdAt: Math.floor(Date.now() / 1000), lastUsedAt: null }]
  emit('changed')
})
const revoke = token => run(async () => {
  await financeApi('librefinance', spaceId, '/sales-stores/' + props.store.id + '/tokens/' + token.id, 'DELETE')
  tokens.value = tokens.value.filter(row => row.id !== token.id)
  secret.value = ''
  emit('changed')
})
</script>

<template>
  <NcDialog open size="large" content-classes="lf-finance-dialog-content" :name="store ? store.name : t('librefinance', 'New store')"
    @update:open="!$event && emit('close')">
    <form class="lf-dialog-form" data-testid="sales-store" @submit.prevent="save">
      <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
      <div class="lf-form-grid">
        <NcTextField v-model="form.name" maxlength="120" required :label="t('librefinance', 'Name of the store')" />
        <NcTextField v-model="form.code" maxlength="40" required :disabled="Boolean(store)" :label="t('librefinance', 'Code in the sales system')" />
      </div>
      <fieldset v-for="group in groups" :key="group.key" class="lf-sales-map">
        <legend>{{ group.title }}</legend>
        <p class="lf-muted">{{ group.help }}</p>
        <div v-for="(row, index) in form[group.key]" :key="index" class="lf-form-grid">
          <NcTextField v-model="row.name" maxlength="40" :label="t('librefinance', 'Name in the file')"
            :helper-text="group.key === 'categories' && row.name === 'sales' ? categoryName('sales') : ''" />
          <LfSelect :id="'lf-sales-' + group.key + '-' + index" v-model="row.accountId" :options="options(group.classes)" :label="t('librefinance', 'Account')" />
        </div>
        <NcButton variant="secondary" @click="form[group.key].push({ name: '', accountId: 0 })">{{ group.add }}</NcButton>
      </fieldset>
      <details :open="Boolean(missing?.roles.length)">
        <summary>{{ t('librefinance', 'Discounts, fees and other totals') }}</summary>
        <div class="lf-form-grid">
          <LfSelect v-for="(classes, role) in roleClasses" :id="'lf-sales-role-' + role" :key="role" v-model="form.roles[role]"
            :options="options(classes)" :label="roleName(role)" />
        </div>
      </details>
      <details v-if="store">
        <summary>{{ t('librefinance', 'Credentials to send automatically') }}</summary>
        <p class="lf-muted">{{ t('librefinance', 'A credential only sends the sales of this store. It reads nothing.') }}</p>
        <NcNoteCard v-if="secret" type="success">{{ t('librefinance', 'Copy it now. It is not shown again:') }} <code class="lf-sales-secret">{{ secret }}</code></NcNoteCard>
        <div v-if="tokens.length" class="lf-detail-table-scroll"><table class="lf-detail-table">
          <thead><tr><th scope="col">{{ t('librefinance', 'Name') }}</th><th scope="col">{{ t('librefinance', 'Last used') }}</th><th scope="col" /></tr></thead>
          <tbody><tr v-for="token in tokens" :key="token.id"><td>{{ token.name }}</td>
            <td>{{ token.lastUsedAt ? formatInstantDate(token.lastUsedAt) : t('librefinance', 'Never') }}</td>
            <td><NcButton variant="tertiary" :disabled="busy" @click="revoke(token)">{{ t('librefinance', 'Revoke') }}</NcButton></td></tr></tbody>
        </table></div>
        <div class="lf-form-grid">
          <NcTextField v-model="tokenName" maxlength="80" :label="t('librefinance', 'What will use it')" @keydown.enter.prevent="createToken" />
          <NcButton :disabled="busy || !tokenName.trim()" @click="createToken">{{ t('librefinance', 'Create credential') }}</NcButton>
        </div>
        <NcCheckboxRadioSwitch v-model="form.active" type="switch">{{ t('librefinance', 'This store may send sales') }}</NcCheckboxRadioSwitch>
      </details>
      <div class="lf-form-actions">
        <NcButton variant="tertiary" @click="emit('close')">{{ t('librefinance', 'Cancel') }}</NcButton>
        <NcButton type="submit" variant="primary" :disabled="busy">{{ t('librefinance', 'Save') }}</NcButton>
      </div>
    </form>
  </NcDialog>
</template>
