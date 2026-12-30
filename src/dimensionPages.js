/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/** Every page of a dimension list; `api` reads a path of the workspace. */
export async function dimensionPages(api, path, key, current = () => true) {
  const found = []
  for (let after = 0; after !== null && current();) {
    const page = await api(path + (after ? (path.includes('?') ? '&' : '?') + 'afterId=' + after : ''))
    found.push(...(page[key] ?? []))
    after = page.nextAfterId || null
  }
  return found
}
