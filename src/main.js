// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { createApp, h } from 'vue'
import NcThemeProvider from '@nextcloud/vue/components/NcThemeProvider'
import App from './App.vue'
import { appearance, startAppearance, themeAttributes } from './appearance.js'
import './style.css'
import './navigation.css'
import './dialog.css'

const root = document.getElementById('librefinance-app')
if (root) {
  startAppearance(root)
  createApp(() => h(NcThemeProvider, {
    light: appearance.applied.includes('light'), dark: appearance.applied.includes('dark'),
    style: 'display: contents', ...themeAttributes(appearance.applied),
  }, () => h(App))).mount(root)
}
