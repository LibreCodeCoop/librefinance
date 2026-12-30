// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { defineConfig } from 'vite'
import { resolve } from 'node:path'

// The conditions of LibreFinance in the Nextcloud Flow settings: a small script of its own.
export default defineConfig({
  define: { 'process.env.NODE_ENV': JSON.stringify('production') },
  build: {
    outDir: 'js',
    emptyOutDir: false,
    lib: {
      entry: resolve('src/flow/main.js'),
      name: 'LibreFinanceFlow',
      formats: ['iife'],
      fileName: () => 'flow.js',
    },
  },
})
