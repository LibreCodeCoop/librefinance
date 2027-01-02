<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Form field to choose, crop, preview and remove the image of an account, a contact or a company.
// The parent receives the cropped image, uploads it and handles removal.
import { ref } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { mdiUpload } from '@mdi/js'
import LfImageCropDialog from './LfImageCropDialog.vue'
import LfRecordLogo from './LfRecordLogo.vue'
import { LOGO_TYPES, acceptedLogoFile, logoPreviewUrl } from '../recordLogo.js'

defineProps({
  id: { type: String, required: true },
  label: { type: String, required: true },
  kind: { type: String, required: true },
  record: { type: Object, default: null },
  // Base64 content of a chosen file that is not saved yet.
  staged: { type: String, default: '' },
  removable: { type: Boolean, default: false },
  disabled: { type: Boolean, default: false },
  problem: { type: String, default: '' },
  // Free proportions instead of a square, for wide logos.
  freeform: { type: Boolean, default: false },
})
const emit = defineEmits(['select', 'remove'])
const input = ref(null)
const source = ref(null)
// One dialog per chosen file: a dialog reports its closing 300 ms after it is hidden, and that
// late notice must not discard an image chosen meanwhile.
const selection = ref(0)
const sourceProblem = ref('')
function select(event) {
  const file = event.target.files?.[0]
  // The same file can be chosen again after an error or a removal.
  event.target.value = ''
  if (!file) return
  sourceProblem.value = ''
  if (acceptedLogoFile(file)) {
    selection.value++
    source.value = file
  } else sourceProblem.value = t('librefinance', 'Select a PNG, JPG or WebP image up to 20 MB.')
}
function cropped(image) {
  source.value = null
  emit('select', image)
}
function unreadable() {
  source.value = null
  sourceProblem.value = t('librefinance', 'Invalid image.')
}
function remove() {
  sourceProblem.value = ''
  emit('remove')
}
</script>
<template>
  <div class="lf-logo-field">
    <span class="lf-logo-field__preview">
      <LfRecordLogo :kind="kind" :record="record" :src="logoPreviewUrl(staged)" :size="48"
        :alt="staged ? t('librefinance', 'Selected image') : t('librefinance', 'Current image')" />
    </span>
    <div class="lf-logo-field__controls">
      <strong :id="id + '-label'">{{ label }}</strong>
      <div class="lf-logo-field__buttons">
        <NcButton variant="secondary" :disabled="disabled" @click.prevent="input?.click()">
          <template #icon><NcIconSvgWrapper :path="mdiUpload" :size="20" /></template>
          {{ record?.logo_version || staged ? t('librefinance', 'Change image') : t('librefinance', 'Upload image') }}
        </NcButton>
        <NcButton v-if="removable" variant="tertiary" :disabled="disabled"
          @click.prevent="remove">{{ t('librefinance', 'Remove image') }}</NcButton>
      </div>
      <input :id="id" ref="input" type="file" :accept="LOGO_TYPES" class="hidden-visually" tabindex="-1"
        :aria-labelledby="id + '-label'" @change="select" />
      <small class="lf-muted" role="status">{{ staged ? t('librefinance', 'Image selected for saving.') : '' }}</small>
      <small class="lf-muted">{{ t('librefinance', 'PNG, JPG or WebP. You can crop the image after choosing it.') }}</small>
      <NcNoteCard v-if="sourceProblem || problem" type="error">{{ sourceProblem || problem }}</NcNoteCard>
    </div>
    <LfImageCropDialog v-if="source" :key="selection" :file="source" :freeform="freeform"
      @crop="cropped" @cancel="source = null" @error="unreadable" />
  </div>
</template>
<style scoped>
.lf-logo-field { display: flex; align-items: flex-start; gap: 14px; }
.lf-logo-field__preview {
  display: inline-flex; align-items: center; justify-content: center; flex: 0 0 64px; height: 64px;
  border: 1px solid var(--color-border); border-radius: var(--border-radius-large);
}
.lf-logo-field__controls { display: flex; flex-direction: column; gap: 6px; min-width: 0; }
.lf-logo-field__buttons { display: flex; flex-wrap: wrap; gap: 8px; }
</style>
