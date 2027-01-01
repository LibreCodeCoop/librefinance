// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

// Vite writes the style sheet next to the script; Nextcloud reads it from css/.
// Node does it instead of mkdir and mv, which do not exist in a Windows shell.
// Usage: node scripts/move-css.mjs <name in js/> <name in css/>
import { mkdirSync, renameSync } from 'node:fs'

const [from, to] = process.argv.slice(2)
if (!from || !to) {
  throw new Error('Usage: node scripts/move-css.mjs <name in js/> <name in css/>')
}
mkdirSync('css', { recursive: true })
renameSync(`js/${from}.css`, `css/${to}.css`)
