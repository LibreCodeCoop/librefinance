/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * How long a search field waits after the last key before it searches.
 * Every field that asks the server while the user types uses this one value.
 */
export const SEARCH_DELAY_MS = 500

/**
 * A call that runs once the user stops typing: each schedule() restarts the
 * wait, flush() runs a pending call now (Enter) and cancel() drops it.
 *
 * @param {(...args: any[]) => void} run
 * @param {number} [delay]
 */
export function debounced(run, delay = SEARCH_DELAY_MS) {
  let timer = null
  let pending = null
  const cancel = () => {
    if (timer) clearTimeout(timer)
    timer = null
    pending = null
  }
  const flush = () => {
    if (!pending) return
    const args = pending
    cancel()
    run(...args)
  }
  const schedule = (...args) => {
    if (timer) clearTimeout(timer)
    pending = args
    timer = setTimeout(flush, delay)
  }
  return { schedule, flush, cancel, get pending() { return pending !== null } }
}
