<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Uploaded image of an account, a contact or a company, or a generic symbol when it has none.
// Decorative by default: the record name is always shown beside it.
import { computed, inject, ref, watch } from 'vue'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import { mdiAccountOutline, mdiBankOutline, mdiCash, mdiDomain } from '@mdi/js'
import { recordLogoUrl } from '../recordLogo.js'

const props = defineProps({
  kind: { type: String, default: 'accounts', validator: value => ['accounts', 'contacts', 'companies'].includes(value) },
  record: { type: Object, default: null },
  // Image to show instead of the stored one (for example, a file not saved yet).
  src: { type: String, default: '' },
  size: { type: Number, default: 24 },
  alt: { type: String, default: '' },
})
const { activeId } = inject('lfWorkspace')
const url = computed(() => props.src || recordLogoUrl(activeId.value, props.kind, props.record))
const symbol = computed(() => props.kind === 'contacts' ? mdiAccountOutline
  : props.kind === 'companies' ? mdiDomain
  : props.record?.institution_name ? mdiBankOutline : mdiCash)
const failed = ref(false)
watch(url, () => { failed.value = false })
</script>
<template>
  <img v-if="url && !failed" class="lf-record-logo" :src="url" :alt="alt"
    :width="size" :height="size" loading="lazy" @error="failed = true" />
  <NcIconSvgWrapper v-else :path="symbol" :size="size" />
</template>
<style scoped>
.lf-record-logo { flex: 0 0 auto; object-fit: contain; border-radius: var(--border-radius-small, 4px); }
</style>
