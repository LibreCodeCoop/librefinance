<!-- SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
// A "(?)" button beside a field that opens a short explanation of what the
// field is for. The button is named for screen readers and shows the same
// text as a native tooltip on hover.
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcPopover from '@nextcloud/vue/components/NcPopover'
import { mdiHelpCircleOutline } from '@mdi/js'

defineProps({
  // Name of the field the help is about.
  field: { type: String, required: true },
  text: { type: String, required: true },
})
</script>
<template>
  <NcPopover popup-role="dialog" class="lf-field-help">
    <template #trigger>
      <NcButton variant="tertiary-no-background" size="small" data-testid="field-help"
        :aria-label="t('librefinance', 'Help: {field}', { field }, { escape: false, sanitize: false })" :title="text">
        <template #icon><NcIconSvgWrapper :path="mdiHelpCircleOutline" :size="18" /></template>
      </NcButton>
    </template>
    <p class="lf-field-help__text" role="note">{{ text }}</p>
  </NcPopover>
</template>
<style scoped>
.lf-field-help { display: inline-flex; vertical-align: middle; }
.lf-field-help__text { max-width: 320px; margin: 0; padding: calc(2 * var(--default-grid-baseline)); }
</style>
