<!-- SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
import { inject, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import { getFilePickerBuilder } from '@nextcloud/dialogs'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { financeApi, financeError } from '../services/api.js'

const w = inject('lfWorkspace')
const { activeId, manager } = w
const kindLabels = {
  receipt: t('librefinance', 'Payment receipt'),
  supplier_document: t('librefinance', 'Supplier bill or invoice'),
  nfse: t('librefinance', 'NFS-e (PDF and XML)'),
  portal_upload: t('librefinance', 'Sent through the portal (waiting for review)'),
  sales_invoice: t('librefinance', 'Sales invoice PDF'),
}
const placeholders = '{year} {yy} {month} {month_name} {month_short} {day} {yyyymm} {yyyymmdd} {number} {document_number} {description} {category} {contact} {contact_tax_id} {bank_account} {kind} {space} {cnpj} {nfse_number} {chave_acesso} {rps_number} {customer_name} {customer_tax_id}'
const receipt = ref({ format: '{seq}', yearlyReset: true, inUse: false })
const layouts = ref([])
const previews = ref({})
const problem = ref('')
const saved = ref('')
const busy = ref(false)
let sequence = 0
const timers = {}
const previewSeq = {}

async function load() {
  const token = ++sequence
  problem.value = ''
  try {
    const space = Number(activeId.value)
    const [numbers, files] = await Promise.all([
      financeApi('librefinance', space, '/receipt-numbers/settings'),
      financeApi('librefinance', space, '/file-layouts'),
    ])
    if (token !== sequence) return
    receipt.value = numbers
    layouts.value = files.layouts.map(layout => ({ ...layout, draft: layout.template, pickedId: null, pickedPath: null }))
    layouts.value.forEach(layout => preview(layout))
  } catch (e) { if (token === sequence) problem.value = financeError(e) }
}
watch(activeId, () => load())
onMounted(() => load())
onBeforeUnmount(() => Object.values(timers).forEach(clearTimeout))

function preview(layout) {
  clearTimeout(timers[layout.kind])
  timers[layout.kind] = setTimeout(async () => {
    // Only the latest preview of this kind, in this workspace, is shown.
    const token = sequence
    const mine = previewSeq[layout.kind] = (previewSeq[layout.kind] || 0) + 1
    const current = () => token === sequence && mine === previewSeq[layout.kind]
    try {
      const result = await financeApi('librefinance', Number(activeId.value),
        '/file-layouts/' + layout.kind + '/preview', 'POST', { template: layout.draft })
      if (current()) previews.value = { ...previews.value, [layout.kind]: { path: result.path } }
    } catch (e) {
      if (current()) previews.value = { ...previews.value, [layout.kind]: { error: financeError(e) } }
    }
  }, 300)
}

function pickFolder() {
  return new Promise(resolve => {
    try {
      const picker = getFilePickerBuilder(t('librefinance', 'Choose the root folder'))
        .setMultiSelect(false)
        .allowDirectories(true)
        .setMimeTypeFilter(['httpd/unix-directory'])
        .addButton({
          label: t('librefinance', 'Use this folder'),
          variant: 'primary',
          callback: nodes => resolve(nodes?.[0] ?? null),
        })
        .build()
      picker.pick().then(() => resolve(null), () => resolve(null))
    } catch {
      resolve(null)
    }
  })
}

async function chooseRoot(layout) {
  const node = await pickFolder()
  if (!node) return
  layout.pickedId = Number(node.fileid)
  layout.pickedPath = node.path
}

async function saveLayout(layout) {
  if (busy.value) return
  busy.value = true
  problem.value = ''
  saved.value = ''
  try {
    const body = { template: layout.draft }
    if (layout.pickedId) body.rootFileId = layout.pickedId
    const result = await financeApi('librefinance', Number(activeId.value), '/file-layouts/' + layout.kind, 'PUT', body)
    // Only the saved kind is refreshed: unsaved drafts of the other kinds stay as they are.
    const fresh = result.layouts.find(item => item.kind === layout.kind)
    if (fresh) Object.assign(layout, fresh, { draft: fresh.template, pickedId: null, pickedPath: null })
    saved.value = t('librefinance', 'File layout saved.')
  } catch (e) { problem.value = financeError(e) } finally { busy.value = false }
}

async function saveReceipt() {
  if (busy.value) return
  busy.value = true
  problem.value = ''
  saved.value = ''
  try {
    receipt.value = await financeApi('librefinance', Number(activeId.value), '/receipt-numbers/settings', 'PUT',
      { format: receipt.value.format, yearlyReset: receipt.value.yearlyReset })
    saved.value = t('librefinance', 'Receipt number format saved.')
  } catch (e) { problem.value = financeError(e) } finally { busy.value = false }
}
</script>

<template>
  <div class="lf-file-settings" data-testid="file-settings">
    <NcNoteCard v-if="problem" type="error">{{ problem }}</NcNoteCard>
    <NcNoteCard v-if="saved" type="success">{{ saved }}</NcNoteCard>

    <div class="lf-section-heading"><div><h2>{{ t('librefinance', 'Payment receipt number') }}</h2>
      <p>{{ t('librefinance', 'Assigned by the server when a payment is posted; never typed or reused. Use {seq} or {seq:N} and optionally {year} or {yy}.') }}</p></div></div>
    <div class="lf-file-settings__row">
      <NcTextField v-model="receipt.format" :label="t('librefinance', 'Number format')" :disabled="!manager" />
      <NcCheckboxRadioSwitch v-model="receipt.yearlyReset" :disabled="!manager || receipt.inUse">
        {{ t('librefinance', 'Restart every year') }}
      </NcCheckboxRadioSwitch>
      <NcButton v-if="manager" :disabled="busy" @click="saveReceipt">{{ t('librefinance', 'Save') }}</NcButton>
    </div>

    <div class="lf-section-heading"><div><h2>{{ t('librefinance', 'Where files are saved') }}</h2>
      <p>{{ t('librefinance', 'Each / makes a folder and the last part is the file name. {x:N} pads digits or cuts text; {x?text} is used when the value is empty. Changing a template never moves files already saved.') }}</p></div></div>
    <p class="lf-file-settings__help"><code>{{ placeholders }}</code></p>
    <div v-for="layout in layouts" :key="layout.kind" class="lf-file-settings__layout" :data-testid="'file-layout-' + layout.kind">
      <h3>{{ kindLabels[layout.kind] || layout.kind }}</h3>
      <NcTextField v-model="layout.draft" :label="t('librefinance', 'Path template')" :disabled="!manager"
        @update:model-value="preview(layout)" />
      <p v-if="previews[layout.kind]?.path" class="lf-file-settings__preview">
        {{ t('librefinance', 'Example:') }} <code>{{ previews[layout.kind].path }}</code>
      </p>
      <NcNoteCard v-else-if="previews[layout.kind]?.error" type="warning">{{ previews[layout.kind].error }}</NcNoteCard>
      <p>
        {{ t('librefinance', 'Root folder:') }}
        <strong v-if="layout.pickedPath">{{ layout.pickedPath }}</strong>
        <strong v-else-if="layout.rootPath">{{ layout.rootPath }}</strong>
        <span v-else-if="layout.rootFileId">{{ t('librefinance', 'set, but not visible to you') }}</span>
        <span v-else>{{ t('librefinance', 'not chosen yet') }}</span>
      </p>
      <div v-if="manager" class="lf-file-settings__row">
        <NcButton @click="chooseRoot(layout)">{{ t('librefinance', 'Choose folder') }}</NcButton>
        <NcButton variant="primary" :disabled="busy" @click="saveLayout(layout)">{{ t('librefinance', 'Save') }}</NcButton>
      </div>
    </div>
  </div>
</template>

<style scoped>
.lf-file-settings__row { display: flex; gap: 12px; align-items: flex-end; flex-wrap: wrap; margin-bottom: 16px; }
.lf-file-settings__layout { border-top: 1px solid var(--color-border); padding: 12px 0; }
.lf-file-settings__help code, .lf-file-settings__preview code { white-space: normal; word-break: break-word; }
</style>
