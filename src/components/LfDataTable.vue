<!-- SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later -->
<script setup>
/**
 * The standard list table: the columns the user chose, in their order,
 * sortable headers and a row actions column with the column chooser.
 *
 * Each column is { key, label, class?, sortable?, required?, hidden?, title?(row) };
 * `hidden` columns start unchecked. A cell renders the slot `cell-<key>` with
 * the row, or the row's value under the key. Sorting is the parent's job: a
 * paginated list asks the server, a list loaded whole may sort in memory
 * (`sort-scope="loaded"` labels the headers so).
 */
import { computed } from 'vue'
import { t } from '@nextcloud/l10n'
import LfColumnsMenu from './LfColumnsMenu.vue'
import LfSortableHeader from './LfSortableHeader.vue'

const props = defineProps({
  id: { type: String, required: true },
  columns: { type: Array, required: true },
  rows: { type: Array, required: true },
  rowKey: { type: Function, required: true },
  layout: { type: Array, required: true },
  sortKey: { type: String, default: '' },
  sortDirection: { type: String, default: 'asc' },
  sortScope: { type: String, default: 'all' },
  // The list is being read again: its rows wait dimmed and cannot be used, the headers keep working.
  refreshing: { type: Boolean, default: false },
  actionsAttrs: { type: Function, default: () => ({}) },
})
const emit = defineEmits(['sort', 'update:layout'])
const shown = computed(() => {
  const byKey = new Map(props.columns.map(column => [column.key, column]))
  return props.layout.filter(item => item.visible && byKey.has(item.key)).map(item => byKey.get(item.key))
})
function ariaSort(column) {
  if (!column.sortable) return undefined
  return props.sortKey === column.key ? (props.sortDirection === 'asc' ? 'ascending' : 'descending') : 'none'
}
</script>
<template>
  <div class="lf-table-scroll">
    <table :id="id" class="lf-data-table" :aria-busy="refreshing">
      <thead><tr>
        <th v-for="column in shown" :key="column.key" :class="column.class" :aria-sort="ariaSort(column)"
          :data-column="column.key">
          <LfSortableHeader v-if="column.sortable" :label="column.label" :column="column.key"
            :active-column="sortKey" :direction="sortDirection" :scope="sortScope"
            @sort="key => emit('sort', key)" />
          <template v-else>{{ column.label }}</template>
        </th>
        <th>
          <span class="lf-data-table__actions-head">
            {{ t('librefinance', 'Actions') }}
            <LfColumnsMenu :id="id" :columns="columns" :layout="layout"
              @update:layout="value => emit('update:layout', value)" />
          </span>
        </th>
      </tr></thead>
      <tbody :class="{ 'lf-refreshing': refreshing }" :inert="refreshing">
        <tr v-for="row in rows" :key="rowKey(row)">
          <td v-for="column in shown" :key="column.key" :class="column.class" :title="column.title?.(row) || undefined">
            <slot :name="'cell-' + column.key" :row="row">{{ row[column.key] }}</slot>
          </td>
          <td class="lf-row-actions" v-bind="actionsAttrs(row)"><slot name="actions" :row="row" /></td>
        </tr>
      </tbody>
    </table>
  </div>
</template>
<style scoped>
.lf-data-table__actions-head { display: inline-flex; align-items: center; gap: var(--default-grid-baseline); white-space: nowrap; }
</style>
