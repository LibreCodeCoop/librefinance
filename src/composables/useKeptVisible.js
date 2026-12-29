// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { computed, ref, watch } from 'vue'

/**
 * A filter bar that appears stays until the scope (the workspace) changes:
 * clearing a search without results must not remove the field being typed in.
 */
export function useKeptVisible(condition, scope) {
  const kept = ref(false)
  watch(scope, () => { kept.value = false }, { flush: 'sync' })
  watch(condition, value => { if (value) kept.value = true }, { immediate: true, flush: 'sync' })
  return computed(() => kept.value || Boolean(condition.value))
}
