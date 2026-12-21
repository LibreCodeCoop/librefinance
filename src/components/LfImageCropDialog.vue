<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Crops a chosen image before it is used. The whole image starts inside the frame, so
// confirming right away keeps all of it.
import { onBeforeUnmount, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import { Cropper } from 'vue-advanced-cropper'
import 'vue-advanced-cropper/dist/style.css'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import { mdiFitToPageOutline, mdiMagnifyMinusOutline, mdiMagnifyPlusOutline } from '@mdi/js'
import { LOGO_MAX_SIDE, croppedLogoFile } from '../recordLogo.js'

const props = defineProps({
  file: { type: Object, required: true },
  freeform: { type: Boolean, default: false },
})
const emit = defineEmits(['crop', 'cancel', 'error'])
const url = URL.createObjectURL(props.file)
onBeforeUnmount(() => URL.revokeObjectURL(url))
const cropper = ref(null)
const ready = ref(false)
const busy = ref(false)
// The frame may leave the image, but at least part of the image must stay inside it.
const empty = ref(false)
const canvas = { maxWidth: LOGO_MAX_SIDE, maxHeight: LOGO_MAX_SIDE }
function wholeImage({ imageSize }) {
  const side = Math.max(imageSize.width, imageSize.height)
  return props.freeform ? { width: imageSize.width, height: imageSize.height } : { width: side, height: side }
}
function changed({ coordinates, image }) {
  empty.value = coordinates.left >= image.width || coordinates.top >= image.height
    || coordinates.left + coordinates.width <= 0 || coordinates.top + coordinates.height <= 0
}
async function confirm() {
  const result = cropper.value?.getResult()
  if (busy.value || !result?.canvas) return
  busy.value = true
  try {
    emit('crop', await croppedLogoFile(result.canvas, props.file.type))
  } catch {
    emit('error')
  } finally {
    busy.value = false
  }
}
</script>
<template>
  <NcDialog open :name="t('librefinance', 'Crop image')" size="normal"
    @update:open="value => { if (!value) emit('cancel') }">
    <div class="lf-image-crop">
      <Cropper ref="cropper" class="lf-image-crop__area" :src="url" :canvas="canvas" :check-orientation="false"
        :stencil-props="freeform ? {} : { aspectRatio: 1 }" :default-size="wholeImage"
        image-restriction="none" @ready="ready = true" @change="changed" @error="emit('error')" />
      <div class="lf-image-crop__tools">
        <NcButton variant="tertiary" :disabled="!ready" :aria-label="t('librefinance', 'Zoom out')"
          :title="t('librefinance', 'Zoom out')" @click="cropper.zoom(0.8)">
          <template #icon><NcIconSvgWrapper :path="mdiMagnifyMinusOutline" :size="20" /></template>
        </NcButton>
        <NcButton variant="tertiary" :disabled="!ready" :aria-label="t('librefinance', 'Zoom in')"
          :title="t('librefinance', 'Zoom in')" @click="cropper.zoom(1.25)">
          <template #icon><NcIconSvgWrapper :path="mdiMagnifyPlusOutline" :size="20" /></template>
        </NcButton>
        <NcButton variant="tertiary" :disabled="!ready" @click="cropper.reset()">
          <template #icon><NcIconSvgWrapper :path="mdiFitToPageOutline" :size="20" /></template>
          {{ t('librefinance', 'Whole image') }}
        </NcButton>
      </div>
      <small class="lf-muted">{{ t('librefinance', 'Drag the frame or its corners to choose the part to keep.') }}</small>
    </div>
    <template #actions>
      <NcButton variant="tertiary" @click="emit('cancel')">{{ t('librefinance', 'Cancel') }}</NcButton>
      <NcButton variant="primary" :disabled="!ready || busy || empty" @click="confirm">{{ t('librefinance', 'Use image') }}</NcButton>
    </template>
  </NcDialog>
</template>
<style scoped>
.lf-image-crop { display: flex; flex-direction: column; gap: 8px; }
.lf-image-crop__area { height: min(50vh, 380px); background: var(--color-background-dark); border-radius: var(--border-radius-large); }
.lf-image-crop__area :deep(.vue-advanced-cropper__background),
.lf-image-crop__area :deep(.vue-advanced-cropper__foreground) { background: var(--color-background-dark); }
.lf-image-crop__area :deep(.vue-simple-handler) { background: var(--color-primary-element); }
.lf-image-crop__area :deep(.vue-simple-line) { border-color: var(--color-primary-element); }
.lf-image-crop__area :deep(img) { max-width: none !important; }
.lf-image-crop__tools { display: flex; flex-wrap: wrap; align-items: center; gap: 4px; }
</style>
