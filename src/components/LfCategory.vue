<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// A category as people know it: colour, its own name and, smaller, the parents above it.
// Long names are cut with an ellipsis; the tooltip always has the full path.
import { computed, inject } from 'vue'
import { categoryColor, categoryIndex, categoryOwnName, categoryTrail } from '../categories.js'
import LfColorDot from './LfColorDot.vue'

const props = defineProps({
  categoryId: { type: [Number, String], default: null },
  // Shown when there is no category.
  empty: { type: String, default: '—' },
  // Leaves the parents to the tooltip, for a list that shows the category below its parent.
  nameOnly: { type: Boolean, default: false },
})
const w = inject('lfWorkspace')
const index = computed(() => categoryIndex(w.categoryRecords?.value))
const category = computed(() => index.value.get(Number(props.categoryId)) || null)
const trail = computed(() => category.value ? categoryTrail(category.value, index.value) : [])
</script>

<template>
  <span v-if="category" class="lf-category" :title="trail.join(' › ')">
    <LfColorDot :color="categoryColor(category)" />
    <span class="lf-category__text">
      <span class="lf-category__name">{{ nameOnly ? categoryOwnName(category, index) : trail.at(-1) }}</span>
      <small v-if="!nameOnly && trail.length > 1" class="lf-category__parents">{{ trail.slice(0, -1).join(' › ') }}</small>
    </span>
  </span>
  <template v-else>{{ categoryId ? '#' + categoryId : empty }}</template>
</template>

<style>
.lf-category { display: inline-flex; align-items: baseline; gap: 8px; min-width: 0; max-width: 100%; vertical-align: middle; }
.lf-category__text { display: grid; min-width: 0; }
.lf-category__name, .lf-category__parents { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.lf-category__parents { color: var(--color-text-maxcontrast); font-size: 11px; font-weight: normal; line-height: 1.35; }
</style>
