// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

// The user's own theme for the LibreFinance screens. Nextcloud serves every
// theme on every page, scoped to `[data-theme-<id>]`, so that an app can show
// a part of the page in another theme (what NcThemeProvider does). Nothing is
// set outside the app: the Nextcloud header and other apps keep their theme.
import { reactive, watch } from 'vue'
import { loadState } from '@nextcloud/initial-state'

export const THEMES = ['nextcloud', 'light', 'dark']
const OVERLAYS = '.modal-mask, .v-popper__popper, .vs__dropdown-menu, .toastify'

/**
 * Nextcloud themes to apply to the app, none to follow Nextcloud. Accessibility
 * settings of Nextcloud and of the system always remain: high contrast selects
 * the high-contrast variant, and reduced motion stays on.
 */
export function appliedThemes({ theme, enforced = false }, { nextcloudThemes = [], moreContrast = false, reducedMotion = false } = {}) {
  if (enforced || !['light', 'dark'].includes(theme)) return []
  const contrast = moreContrast || nextcloudThemes.some(id => id.endsWith('-highcontrast'))
  return [
    theme,
    ...(contrast ? [theme + '-highcontrast'] : []),
    ...(reducedMotion || nextcloudThemes.includes('reduced-motion') ? ['reduced-motion'] : []),
  ]
}

export const themeAttributes = themes =>
  Object.fromEntries(themes.map(id => ['data-theme-' + id, id]))

function setThemes(element, themes) {
  for (const name of element.getAttributeNames()) {
    if (name.startsWith('data-theme-')) element.removeAttribute(name)
  }
  for (const [name, value] of Object.entries(themeAttributes(themes))) element.setAttribute(name, value)
  element.classList.toggle('lf-themed', themes.length > 0)
}

export const appearance = reactive({ theme: THEMES[0], enforced: false, applied: [] })

/** Applies the saved theme before the app is mounted, and keeps it applied. */
export function startAppearance(root) {
  Object.assign(appearance, loadState('librefinance', 'appearance', { theme: THEMES[0], enforced: false }))
  const contrast = window.matchMedia('(prefers-contrast: more)')
  const motion = window.matchMedia('(prefers-reduced-motion: reduce)')
  const refresh = () => {
    appearance.applied = appliedThemes(appearance, {
      nextcloudThemes: (document.body.dataset.themes || '').split(','),
      moreContrast: contrast.matches, reducedMotion: motion.matches,
    })
    for (const element of [root, ...document.querySelectorAll('body > .lf-themed')]) setThemes(element, appearance.applied)
  }
  refresh()
  watch(() => [appearance.theme, appearance.enforced], refresh)
  contrast.addEventListener('change', refresh)
  motion.addEventListener('change', refresh)

  // Dialogs, menus and messages are added to the end of the page, outside the app.
  // This runs before they are painted. Those opened from the Nextcloud header are not ours.
  new MutationObserver(records => {
    if (!appearance.applied.length || document.activeElement?.closest('#header')) return
    for (const node of records.flatMap(record => [...record.addedNodes])) {
      if (node instanceof Element && node.matches(OVERLAYS)) setThemes(node, appearance.applied)
    }
  }).observe(document.body, { childList: true })
}
