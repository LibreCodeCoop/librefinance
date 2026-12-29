// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'

const appVersion = readFileSync(resolve('appinfo/info.xml'), 'utf8').match(/<version>([^<]+)<\/version>/)[1]

export default defineConfig({
  plugins: [vue()],
  define: {
    // Read by @nextcloud/vue to name the app in its own strings and storage keys.
    appName: JSON.stringify('librefinance'),
    appVersion: JSON.stringify(appVersion),
    'process.env.NODE_ENV': JSON.stringify('production'),
    'process.env.NODE_DEBUG': JSON.stringify(''),
  },
  build: {
    outDir: 'js',
    emptyOutDir: false,
    cssCodeSplit: false,
    lib: {
      entry: resolve('src/admin/main.js'),
      name: 'LibreFinanceAdmin',
      formats: ['iife'],
      fileName: () => 'admin.js',
      cssFileName: 'admin-style',
    },
  },
})
