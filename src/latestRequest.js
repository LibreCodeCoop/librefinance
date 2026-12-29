/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * The one request that matters for a list: starting another aborts the one in
 * progress. A caller whose `signal.aborted` is true must not touch the screen.
 */
export function latestRequest() {
  let controller = null
  const stop = () => {
    controller?.abort()
    controller = null
  }
  const start = () => {
    stop()
    controller = new AbortController()
    return controller.signal
  }
  return { start, stop }
}
