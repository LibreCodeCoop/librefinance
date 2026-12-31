<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { inject, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import LfSelect from './LfSelect.vue'
import { DOCUMENT_LANGUAGES } from '../customerDocuments.js'
import { formatInstantDate } from '../date.js'
import { createInvoicePdf, invoicePdfError, invoicePdfUrl, listInvoicePdfs, saveContactLanguage,
  saveInvoicePdf } from '../invoicePdfs.js'

const props = defineProps({
  invoice: { type: Object, required: true },
})
const emit = defineEmits(['saved'])
const { activeId, writable, manager } = inject('lfWorkspace')
const versions = ref([])
const language = ref('pt_BR')
const contactLanguage = ref(null)
const remember = ref(false)
const problem = ref('')
const notice = ref('')
const warning = ref('')
const busy = ref(false)
let generation = 0
let alive = true
const languageLabel = value => DOCUMENT_LANGUAGES.find(option => option.value === value)?.label || value

async function run(task) {
  if (busy.value) return
  const token = ++generation
  busy.value = true
  problem.value = ''
  notice.value = ''
  try {
    const message = await task(() => alive && token === generation)
    if (alive && token === generation && message) notice.value = message
  } catch (cause) {
    if (alive && token === generation) problem.value = invoicePdfError(cause)
  } finally {
    if (alive && token === generation) busy.value = false
  }
}
async function read(current) {
  const data = await listInvoicePdfs(Number(activeId.value), props.invoice.id)
  if (!current()) return
  versions.value = data.versions
  language.value = data.language
  contactLanguage.value = data.contactLanguage
}
watch(() => [props.invoice.id, props.invoice.version, props.invoice.status], () => {
  busy.value = false
  warning.value = ''
  run(read)
}, { immediate: true })
onBeforeUnmount(() => { alive = false })

function make() {
  return run(async current => {
    const space = Number(activeId.value)
    if (remember.value && language.value !== contactLanguage.value) {
      await saveContactLanguage(space, props.invoice.contact_id, language.value)
    }
    const chosen = language.value
    const made = await createInvoicePdf(space, props.invoice.id, chosen)
    if (!current()) return ''
    warning.value = made.warnings.includes('unsupported_characters')
      ? t('librefinance', 'Some text uses a script that this PDF cannot print correctly, such as Arabic, Hebrew or Chinese. Review it before sending.') : ''
    await read(current)
    return made.created ? t('librefinance', 'Version {version} is ready.', { version: made.version.version })
      : t('librefinance', 'Nothing changed since version {version}.', { version: made.version.version })
  })
}
function save(version) {
  return run(async current => {
    const saved = await saveInvoicePdf(Number(activeId.value), props.invoice.id, version)
    if (current()) emit('saved')
    return t('librefinance', 'Saved in {path}', { path: saved.path }, undefined, { escape: false, sanitize: false })
  })
}
</script>

<template>
  <section class="lf-invoice-pdf" data-testid="invoice-pdf">
    <h4>{{ t('librefinance', 'PDF for the customer') }}</h4>
    <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
    <NcNoteCard v-if="notice" type="success" role="status">{{ notice }}</NcNoteCard>
    <NcNoteCard v-if="warning" type="warning">{{ warning }}</NcNoteCard>
    <div class="lf-invoice-pdf__make">
      <LfSelect id="lf-invoice-pdf-language" v-model="language" :label="t('librefinance', 'Document language')"
        :options="DOCUMENT_LANGUAGES" />
      <NcButton v-if="invoice.status === 'draft'" :href="invoicePdfUrl(activeId, invoice.id, { language })" target="_blank"
        data-testid="invoice-pdf-preview">
        {{ t('librefinance', 'Preview PDF') }}
      </NcButton>
      <NcButton v-else-if="writable" :disabled="busy" data-testid="invoice-pdf-make" @click="make">
        {{ versions.length ? t('librefinance', 'Make new version') : t('librefinance', 'Make PDF') }}
      </NcButton>
      <NcLoadingIcon v-if="busy" :size="20" />
    </div>
    <NcCheckboxRadioSwitch v-if="invoice.status !== 'draft' && manager && language !== contactLanguage" v-model="remember">
      {{ t('librefinance', 'Always use this language for this customer') }}
    </NcCheckboxRadioSwitch>
    <p class="lf-muted">
      {{ invoice.status === 'draft'
        ? t('librefinance', 'The preview is marked as a draft and is not saved. It is not a tax document.')
        : t('librefinance', 'Each version is kept as it was made. It is not a tax document.') }}
    </p>
    <ul v-if="versions.length" class="lf-detail-list">
      <li v-for="item in versions" :key="item.version" data-testid="invoice-pdf-version">
        <span>
          <a :href="invoicePdfUrl(activeId, invoice.id, { version: item.version })" download>{{ t('librefinance', 'Version {version}', { version: item.version }) }}</a>
          <span class="lf-muted"> · {{ languageLabel(item.language) }} · {{ formatInstantDate(item.createdAt) }}
            <template v-if="item.outdated"> · {{ t('librefinance', 'The invoice changed after this version') }}</template></span>
        </span>
        <NcButton v-if="writable" variant="tertiary" :disabled="busy" @click="save(item.version)">
          {{ t('librefinance', 'Save in Files') }}
        </NcButton>
      </li>
    </ul>
  </section>
</template>

<style scoped>
.lf-invoice-pdf__make { display: flex; flex-wrap: wrap; align-items: flex-end; gap: calc(var(--default-grid-baseline) * 2); }
.lf-invoice-pdf li { display: flex; align-items: center; justify-content: space-between; gap: calc(var(--default-grid-baseline) * 2); }
</style>
