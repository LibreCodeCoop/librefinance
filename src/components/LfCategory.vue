<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// A category as people know it: colour and name (the full path is the tooltip).
import { computed, inject } from 'vue'
import { categoryColor, categoryIndex, categoryPath } from '../categories.js'
import LfColorDot from './LfColorDot.vue'

const props = defineProps({
  categoryId: { type: [Number, String], default: null },
  // Shown when there is no category.
  empty: { type: String, default: '—' },
})
const w = inject('lfWorkspace')
const index = computed(() => categoryIndex(w.categoryRecords?.value))
const category = computed(() => index.value.get(Number(props.categoryId)) || null)
</script>

<template>
  <span v-if="category" class="lf-category" :title="categoryPath(category, index)">
    <LfColorDot :color="categoryColor(category)" />
    <span>{{ category.name }}</span>
  </span>
  <template v-else>{{ categoryId ? '#' + categoryId : empty }}</template>
</template>

<style>
.lf-category { display: inline-flex; align-items: center; gap: 8px; min-width: 0; }
</style>
