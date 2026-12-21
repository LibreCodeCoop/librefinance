<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Contact name preceded by the contact's own logo or photo, if it has one.
import { computed, inject } from 'vue'
import LfRecordLogo from './LfRecordLogo.vue'

const props = defineProps({
  id: { type: [Number, String], default: 0 },
  // Text the caller already resolved (the contact may be beyond the loaded page).
  name: { type: String, required: true },
})
const w = inject('lfWorkspace')
const contact = computed(() => w.contacts.value.find(c => Number(c.id) === Number(props.id)))
</script>
<template>
  <span class="lf-contact-name">
    <LfRecordLogo v-if="contact?.logo_version" kind="contacts" :record="contact" :size="20" />
    <span>{{ name }}</span>
  </span>
</template>
<style scoped>
.lf-contact-name { display: inline-flex; align-items: center; gap: 6px; }
</style>
