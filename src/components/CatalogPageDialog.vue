<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// The public catalog page: what it says, which items it shows, and its link.
import { computed, inject, onBeforeUnmount, onMounted, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import { mdiPackageVariantClosed } from '@mdi/js'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import LfImageCropDialog from './LfImageCropDialog.vue'
import LfSearchField from './LfSearchField.vue'
import LfSelect from './LfSelect.vue'
import { LOGO_TYPES, acceptedLogoFile, readLogoFile, recordLogoUrl } from '../recordLogo.js'
import { financeRead } from '../services/api.js'
import { catalogPage, catalogPageError, previewUrl, publishItem, replaceCatalogLink, revokeCatalogLink, saveCatalogPage, saveItemImage } from '../services/catalogPage.js'

const emit = defineEmits(['close'])
const w = inject('lfWorkspace')
const spaceId = Number(w.activeId.value)
const page = ref(null)
const form = ref({})
const found = ref([])
const term = ref('')
const busy = ref(false)
const problem = ref('')
const notice = ref('')
const confirming = ref('')
const input = ref(null)
const target = ref(null)
const crop = ref(null)
let alive = true
onBeforeUnmount(() => { alive = false })

const contactOptions = [{ value: 'none', label: t('librefinance', 'No contact') }, { value: 'email', label: t('librefinance', 'E-mail') },
  { value: 'phone', label: t('librefinance', 'Phone') }, { value: 'website', label: t('librefinance', 'Website') }]
const logoOptions = computed(() => [{ value: 0, label: t('librefinance', 'No logo') },
  ...w.companies.value.filter(company => company.logo_version && company.active).map(company => ({ value: company.id, label: company.trade_name || company.legal_name }))])
const published = computed(() => new Set((page.value?.items ?? []).map(item => item.id)))

async function run(work, done = '') {
  if (busy.value) return null
  busy.value = true
  problem.value = notice.value = ''
  try {
    const result = await work()
    if (!alive) return null
    notice.value = done
    return result
  } catch (error) {
    if (alive) problem.value = catalogPageError(error)
    return null
  } finally { busy.value = false }
}
function show(result, fill = false) {
  if (!result) return
  page.value = result
  if (fill) {
    form.value = { title: result.title || w.space.value?.name || '', contactKind: result.contactKind, contactValue: result.contactValue, showPrices: result.showPrices, logoCompanyId: result.logoCompanyId ?? 0 }
  }
}
onMounted(async () => show(await run(() => catalogPage(spaceId)), true))
const save = async enabled => show(await run(() => saveCatalogPage(spaceId, { ...form.value, title: form.value.title.trim(), contactValue: form.value.contactKind === 'none' ? '' : form.value.contactValue.trim(),
  logoCompanyId: Number(form.value.logoCompanyId) || null, enabled }),
enabled ? t('librefinance', 'The page is on. Anyone with the link sees it.') : t('librefinance', 'Saved. The page is off.')), true)
const publish = async (id, on) => show(await run(() => publishItem(spaceId, id, on)))
async function link(action) {
  confirming.value = ''
  show(await run(() => (action === 'replace' ? replaceCatalogLink(spaceId) : revokeCatalogLink(spaceId)),
    action === 'replace' ? t('librefinance', 'New link created. The previous one no longer works.') : t('librefinance', 'Link revoked and page turned off.')))
}
async function copy() {
  await run(() => navigator.clipboard.writeText(page.value.url), t('librefinance', 'Link copied.'))
}
async function find(text) {
  term.value = text
  if (!text) { found.value = []; return }
  try {
    const result = await financeRead('librefinance', spaceId, '/items?' + new URLSearchParams({ search: text }))
    if (alive && term.value === text) found.value = result.items.filter(item => item.active).slice(0, 8)
  } catch (error) { if (alive) problem.value = catalogPageError(error) }
}
function pick(item) {
  target.value = item
  input.value.click()
}
function select(event) {
  const file = event.target.files?.[0]
  event.target.value = ''
  if (!file) return
  if (acceptedLogoFile(file)) crop.value = file
  else problem.value = t('librefinance', 'Select a PNG, JPG or WebP image up to 20 MB.')
}
async function cropped(file) {
  crop.value = null
  await image(target.value, () => readLogoFile(file))
}
const image = (item, content) => run(async () => {
  const saved = await saveItemImage(spaceId, item.id, content ? await content() : '')
  page.value = { ...page.value, items: page.value.items.map(row => (row.id === item.id ? { ...row, logoVersion: saved.logoVersion } : row)) }
})
</script>

<template>
  <NcDialog size="large" content-classes="lf-finance-dialog-content" :open="true" :no-close="busy" :name="t('librefinance', 'Public catalog page')" @update:open="!$event && emit('close')">
    <div class="lf-dialog-form" data-testid="catalog-page">
      <NcNoteCard v-if="notice" type="success" role="status">{{ notice }}</NcNoteCard>
      <NcNoteCard v-if="problem" type="error" role="alert">{{ problem }}</NcNoteCard>
      <template v-if="page">
        <NcNoteCard v-if="!page.allowed" type="warning">{{ page.enabled
          ? t('librefinance', 'Visitors cannot open the page now: the administrator does not allow this kind of public link, or the person who published it no longer may. Save it again to check.')
          : t('librefinance', 'The administrator does not allow this kind of public link.') }}</NcNoteCard>
        <p>{{ t('librefinance', 'Anyone with the link sees the published items, without an account. Only the name, type, description, unit, image and, if you choose, the sale price are shown.') }}</p>

        <section v-if="page.url" class="lf-catalog-link">
          <strong>{{ page.enabled ? t('librefinance', 'The page is on') : t('librefinance', 'The page is off') }}</strong>
          <code data-testid="catalog-link">{{ page.url }}</code>
          <div class="lf-catalog-row">
            <NcButton variant="secondary" :disabled="busy" @click="copy">{{ t('librefinance', 'Copy link') }}</NcButton>
            <NcButton variant="tertiary" :disabled="busy" @click="confirming = 'replace'">{{ t('librefinance', 'Replace the link') }}</NcButton>
            <NcButton variant="tertiary" :disabled="busy" @click="confirming = 'revoke'">{{ t('librefinance', 'Revoke the link') }}</NcButton>
          </div>
          <div v-if="confirming" class="lf-catalog-row" role="alert">
            <span>{{ t('librefinance', 'The current link stops working at once, for everyone.') }}</span>
            <NcButton variant="error" :disabled="busy" data-testid="catalog-link-confirm" @click="link(confirming)">{{ confirming === 'replace' ? t('librefinance', 'Replace the link') : t('librefinance', 'Revoke the link') }}</NcButton>
            <NcButton variant="tertiary" @click="confirming = ''">{{ t('librefinance', 'Cancel') }}</NcButton>
          </div>
        </section>

        <form class="lf-dialog-form" @submit.prevent="save(page.enabled)">
          <NcTextField id="lf-catalog-title" v-model="form.title" maxlength="120" :label="t('librefinance', 'Name shown on the page')" :disabled="busy" />
          <LfSelect id="lf-catalog-logo" v-model="form.logoCompanyId" :label="t('librefinance', 'Logo of a company')" :options="logoOptions" :disabled="busy" />
          <LfSelect id="lf-catalog-contact" v-model="form.contactKind" :label="t('librefinance', 'Contact shown')" :options="contactOptions" :disabled="busy" />
          <NcTextField v-if="form.contactKind !== 'none'" id="lf-catalog-contact-value" v-model="form.contactValue" maxlength="190" :label="t('librefinance', 'Contact')" :disabled="busy" />
          <NcCheckboxRadioSwitch v-model="form.showPrices" type="switch" :disabled="busy">{{ t('librefinance', 'Show the sale price of the items that have one') }}</NcCheckboxRadioSwitch>
          <div class="lf-form-actions">
            <NcButton v-if="page.saved" variant="tertiary" :href="previewUrl(spaceId)" target="_blank">{{ t('librefinance', 'Preview the saved page') }}</NcButton>
            <NcButton variant="secondary" type="submit" :disabled="busy || !form.title.trim()">{{ t('librefinance', 'Save') }}</NcButton>
            <NcButton v-if="page.enabled" variant="secondary" type="button" :disabled="busy" @click="save(false)">{{ t('librefinance', 'Turn the page off') }}</NcButton>
            <NcButton v-else variant="primary" type="button" :disabled="busy || !page.allowed || !form.title.trim()" @click="save(true)">{{ t('librefinance', 'Turn the page on') }}</NcButton>
          </div>
        </form>

        <section>
          <h3>{{ t('librefinance', 'Published items') }}</h3>
          <LfSearchField :model-value="term" :label="t('librefinance', 'Find an item to publish')" @search="find($event.trim())" />
          <ul v-if="found.length" class="lf-catalog-list"><li v-for="item in found" :key="item.id"><span class="lf-catalog-name">{{ item.name }} <small class="lf-code">{{ item.sku }}</small></span>
            <span v-if="published.has(item.id)" class="lf-state">{{ t('librefinance', 'Published') }}</span>
            <NcButton v-else size="small" variant="secondary" :disabled="busy" :aria-label="t('librefinance', 'Publish {name}', { name: item.name }, { escape: false, sanitize: false })" @click="publish(item.id, true)">{{ t('librefinance', 'Publish') }}</NcButton></li></ul>
          <ul v-if="page.items.length" class="lf-catalog-list" data-testid="catalog-published"><li v-for="item in page.items" :key="item.id">
            <img v-if="item.logoVersion" :src="recordLogoUrl(spaceId, 'items', { id: item.id, logo_version: item.logoVersion })" alt="" width="48" height="48">
            <NcIconSvgWrapper v-else :path="mdiPackageVariantClosed" :size="48" />
            <span class="lf-catalog-name">{{ item.name }}
              <small v-if="!item.active">{{ t('librefinance', 'Inactive: visitors do not see it') }}</small>
              <small v-else-if="form.showPrices && !item.hasSalePrice">{{ t('librefinance', 'Without a sale price') }}</small></span>
            <NcButton size="small" variant="tertiary" :disabled="busy" :aria-label="t('librefinance', 'Choose the image of {name}', { name: item.name }, { escape: false, sanitize: false })" @click="pick(item)">{{ item.logoVersion ? t('librefinance', 'Change image') : t('librefinance', 'Upload image') }}</NcButton>
            <NcButton v-if="item.logoVersion" size="small" variant="tertiary" :disabled="busy" :aria-label="t('librefinance', 'Remove the image of {name}', { name: item.name }, { escape: false, sanitize: false })" @click="image(item)">{{ t('librefinance', 'Remove image') }}</NcButton>
            <NcButton size="small" variant="secondary" :disabled="busy" :aria-label="t('librefinance', 'Take {name} off the page', { name: item.name }, { escape: false, sanitize: false })" @click="publish(item.id, false)">{{ t('librefinance', 'Unpublish') }}</NcButton></li></ul>
          <p v-else class="lf-muted">{{ t('librefinance', 'No item is published. New items are never published on their own.') }}</p>
        </section>
      </template>
      <input ref="input" type="file" :accept="LOGO_TYPES" class="hidden-visually" tabindex="-1" :aria-label="t('librefinance', 'Image of the item')" data-testid="catalog-image" @change="select">
    </div>
    <LfImageCropDialog v-if="crop" :file="crop" freeform @crop="cropped" @cancel="crop = null" @error="crop = null; problem = t('librefinance', 'Invalid image.')" />
  </NcDialog>
</template>

<style scoped>
.lf-catalog-link { display: grid; gap: 8px; padding: 12px; border: 1px solid var(--color-border); border-radius: var(--border-radius-large); }
.lf-catalog-link code { overflow-wrap: anywhere; user-select: all; }
.lf-catalog-row { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
.lf-catalog-list { display: grid; gap: 8px; margin: 8px 0; padding: 0; list-style: none; }
.lf-catalog-list + .lf-catalog-list { margin-top: 24px; }
.lf-catalog-list li {
  display: flex; flex-wrap: wrap; align-items: center; gap: 12px; padding: 8px 12px;
  border: 1px solid var(--color-border); border-radius: var(--border-radius-large); overflow-wrap: anywhere;
}
.lf-catalog-name { flex: 1 1 160px; }
.lf-catalog-name small { display: block; color: var(--color-text-maxcontrast); }
.lf-catalog-list img { object-fit: contain; border-radius: var(--border-radius-small, 4px); }
</style>
