<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Account name for table cells and summaries, preceded by the account's own icon if it has one.
import { computed, inject } from 'vue'
import LfRecordLogo from './LfRecordLogo.vue'

const props = defineProps({
  id: { type: [Number, String], required: true },
  // Text to show when the caller already resolves the name.
  name: { type: String, default: '' },
})
const w = inject('lfWorkspace')
const account = computed(() => w.accountById(props.id))
</script>
<template>
  <span class="lf-account-name">
    <LfRecordLogo v-if="account?.logo_version" :record="account" :size="20" />
    <span>{{ name || w.accountNameById(id) }}</span>
  </span>
</template>
<style scoped>
.lf-account-name { display: inline-flex; align-items: center; gap: 6px; }
</style>
