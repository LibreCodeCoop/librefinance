// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { test, expect } from "@playwright/test"
import { login, makeSpace } from "./helpers.mjs"

// Presentation-contract mock: two module apps listed as enabled and the
// screens their scripts would register (docs/MODULE_SCREENS.md). One takes the
// menu entry core keeps for its module (cooperative production); the other
// brings an id of its own. Clicking either menu entry must open the screen.
const MODULES = [
  { id: "librefinance_coop_production", screen: "cooperativeProduction", label: "Produção cooperativista" },
  { id: "librefinance_e2e_screens", screen: "e2eModuleScreen", label: "Tela de módulo E2E" },
]

test.afterEach(async ({ page }) => {
  await page.waitForLoadState("networkidle")
  await page.unrouteAll({ behavior: "wait" })
})

test("a module screen opens from its left menu entry", async ({ page }) => {
  await login(page)
  await makeSpace(page, "personal")
  await page.route("**/apps/librefinance/api/spaces/*/modules", async route => {
    if (route.request().method() !== "GET") return route.continue()
    const response = await route.fetch()
    const body = await response.json()
    const modules = body.modules || []
    const template = modules.find(module => module.contractVersion === 1) || {}
    const extra = MODULES.filter(fake => !modules.some(module => module.id === fake.id))
      .map(fake => ({ ...template, id: fake.id, name: fake.label, enabled: true, blockedByPolicy: false }))
    return route.fulfill({ response, json: { ...body, modules: [...modules.map(module => MODULES.some(fake => fake.id === module.id)
      ? { ...module, enabled: true, blockedByPolicy: false } : module), ...extra] } })
  })
  // A module script runs after Nextcloud's own scripts set up window.OCA, so
  // the mock registers once the page's scripts ran, as a late module would.
  await page.addInitScript(entries => document.addEventListener("DOMContentLoaded", () => {
    const namespace = ((window.OCA ??= {}).LibreFinance ??= {})
    for (const entry of entries) {
      (namespace.moduleScreens ??= []).push({
        id: entry.screen, module: entry.id, label: entry.label, group: "top",
        mount(element) {
          const mark = document.createElement("p")
          mark.dataset.testid = "mounted-" + entry.screen
          mark.textContent = entry.label + " montada"
          element.appendChild(mark)
          return () => mark.remove()
        },
      })
    }
  }), MODULES)
  await page.reload()
  const nav = page.getByRole("navigation", { name: "Navegação do LibreFinance" })
  await expect(nav).toBeVisible()
  for (const entry of MODULES) {
    await nav.getByRole("link", { name: entry.label }).first().click()
    await expect(page.getByTestId("mounted-" + entry.screen)).toBeVisible()
    await expect(page).toHaveURL(new RegExp("view=" + entry.screen))
  }
})
