<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
defineProps({ color: { type: String, required: true } })
</script>

<template>
  <span class="lf-category-dot" :style="{ backgroundColor: color }" aria-hidden="true" />
</template>

<style>
/* Not scoped to the app root: selects, popovers and dialogs render elsewhere in the page. */
.lf-category-dot {
  display: inline-block; flex-shrink: 0; width: 12px; height: 12px;
  border: 1px solid var(--color-border); border-radius: 50%;
}
</style>
