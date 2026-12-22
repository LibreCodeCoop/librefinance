<!-- SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
/**
 * Lets the user choose which columns a list shows and in which order.
 * A required column cannot be hidden. Order changes use buttons, so they work
 * with the keyboard and screen readers as well as with a pointer.
 */
import { computed } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcPopover from '@nextcloud/vue/components/NcPopover'
import { mdiArrowDown, mdiArrowUp, mdiViewColumnOutline } from '@mdi/js'
import { arrangeColumns, moveColumn } from '../listColumns.js'

const props = defineProps({
  id: { type: String, required: true },
  columns: { type: Array, required: true },
  layout: { type: Array, required: true },
})
const emit = defineEmits(['update:layout'])
const byKey = computed(() => new Map(props.columns.map(column => [column.key, column])))
const entries = computed(() => props.layout
  .filter(item => byKey.value.has(item.key))
  .map(item => ({ ...item, column: byKey.value.get(item.key) })))
function toggle(key, visible) {
  emit('update:layout', props.layout.map(item => item.key === key ? { ...item, visible } : item))
}
function move(key, step) {
  emit('update:layout', moveColumn(props.layout, key, step))
}
function restore() {
  emit('update:layout', arrangeColumns(props.columns))
}
</script>
<template>
  <NcPopover popup-role="dialog">
    <template #trigger>
      <NcButton :id="id + '-columns'" variant="tertiary" size="small"
        :aria-label="t('librefinance', 'Choose columns')" :title="t('librefinance', 'Choose columns')">
        <template #icon><NcIconSvgWrapper :path="mdiViewColumnOutline" :size="20" /></template>
      </NcButton>
    </template>
    <div class="lf-columns-menu" role="group" :aria-label="t('librefinance', 'Columns')">
      <h3 class="lf-columns-menu__title">{{ t('librefinance', 'Columns') }}</h3>
      <ol class="lf-columns-menu__list">
        <li v-for="(entry, index) in entries" :key="entry.key" class="lf-columns-menu__item"
          :data-column="entry.key">
          <NcCheckboxRadioSwitch :model-value="entry.visible" :disabled="entry.column.required"
            @update:model-value="value => toggle(entry.key, value)">
            {{ entry.column.label }}
          </NcCheckboxRadioSwitch>
          <span class="lf-columns-menu__moves">
            <NcButton variant="tertiary" size="small" :disabled="index === 0"
              :aria-label="t('librefinance', 'Move {column} up', { column: entry.column.label }, { escape: false, sanitize: false })"
              @click="move(entry.key, -1)">
              <template #icon><NcIconSvgWrapper :path="mdiArrowUp" :size="18" /></template>
            </NcButton>
            <NcButton variant="tertiary" size="small" :disabled="index === entries.length - 1"
              :aria-label="t('librefinance', 'Move {column} down', { column: entry.column.label }, { escape: false, sanitize: false })"
              @click="move(entry.key, 1)">
              <template #icon><NcIconSvgWrapper :path="mdiArrowDown" :size="18" /></template>
            </NcButton>
          </span>
        </li>
      </ol>
      <NcButton variant="tertiary" wide @click="restore">{{ t('librefinance', 'Restore default columns') }}</NcButton>
    </div>
  </NcPopover>
</template>
<style scoped>
.lf-columns-menu { padding: calc(var(--default-grid-baseline) * 2); min-width: 260px; max-width: min(360px, 90vw); }
.lf-columns-menu__title { margin: 0 0 var(--default-grid-baseline); font-size: 1em; }
.lf-columns-menu__list { list-style: none; margin: 0 0 var(--default-grid-baseline); padding: 0; }
.lf-columns-menu__item { display: flex; align-items: center; justify-content: space-between; gap: var(--default-grid-baseline); }
.lf-columns-menu__moves { display: inline-flex; flex: none; }
</style>
