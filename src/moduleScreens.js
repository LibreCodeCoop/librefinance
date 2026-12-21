// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
// Screens that module apps bring in their own script (see docs/MODULE_SCREENS.md).
// The server adds the script of an enabled module app; the script registers
// each screen here, before or after this shell starts:
//
//   (window.OCA ??= {}).LibreFinance ??= {}
//   ;(OCA.LibreFinance.moduleScreens ??= []).push({ id, module, label, mount, apps })
//
// A screen mounts its own Vue app into the element the shell gives it and
// returns a function that unmounts it. The shell lists a screen only where the
// server lists its module as enabled for the workspace; the module's PHP API
// stays authoritative for every read and write.

import { shallowRef } from 'vue'

const ID = /^[a-z][A-Za-z0-9]{2,40}$/
const MODULE = /^librefinance_[a-z0-9_]{1,48}$/
const ICON = /^[a-z][a-zA-Z]{1,30}$/
export const SCREEN_GROUPS = Object.freeze(['top', 'financeTax'])
export const MAX_SCREENS = 40
export const MAX_SCREEN_APPS = 5

/**
 * The screen as the shell keeps it, or null when it is invalid. `owner(id)`
 * says who owns an id the shell already has: undefined when free, the module
 * id of a static entry kept for that module, or null for a core screen.
 */
export function moduleScreen(entry, owner = () => undefined) {
  if (!entry || typeof entry !== 'object') return null
  const { id, module, label, mount } = entry
  if (typeof id !== 'string' || !ID.test(id) || typeof module !== 'string' || !MODULE.test(module)
    || typeof label !== 'string' || !label.trim() || label.length > 80 || typeof mount !== 'function') return null
  const taken = owner(id)
  if (taken !== undefined && taken !== module) return null
  const group = entry.group === undefined ? 'financeTax' : entry.group
  if (!SCREEN_GROUPS.includes(group)) return null
  const keywords = typeof entry.keywords === 'string' ? entry.keywords.slice(0, 300) : ''
  const icon = typeof entry.icon === 'string' && ICON.test(entry.icon) ? entry.icon : 'settings'
  // Other module apps whose routes the screen calls (its connectors), never the core.
  const apps = entry.apps === undefined ? [] : entry.apps
  if (!Array.isArray(apps) || apps.length > MAX_SCREEN_APPS
    || apps.some(app => typeof app !== 'string' || !MODULE.test(app) || app === module)) return null
  return Object.freeze({
    id, module, label: label.trim(), mount, group, keywords, icon,
    managerOnly: entry.managerOnly === true, apps: Object.freeze([...new Set(apps)]),
  })
}

/**
 * Installs the browser registry on `win` and returns the reactive list of
 * accepted screens. Screens queued before the shell started are taken too.
 */
export function installModuleScreens(win, owner = () => undefined) {
  const screens = shallowRef([])
  const register = entry => {
    const screen = moduleScreen(entry, owner)
    if (!screen || screens.value.length >= MAX_SCREENS || screens.value.some(s => s.id === screen.id)) {
      console.warn('LibreFinance: module screen refused', entry?.id)
      return false
    }
    screens.value = [...screens.value, screen]
    return true
  }
  win.OCA = win.OCA || {}
  const namespace = win.OCA.LibreFinance = win.OCA.LibreFinance || {}
  const queued = Array.isArray(namespace.moduleScreens) ? namespace.moduleScreens : []
  namespace.moduleScreens = Object.freeze({ push: (...entries) => entries.map(register).filter(Boolean).length })
  queued.forEach(register)
  return screens
}
