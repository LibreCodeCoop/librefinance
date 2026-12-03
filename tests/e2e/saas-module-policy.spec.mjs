// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { test, expect } from "@playwright/test"
import { login, makeSpace, goToView } from "./helpers.mjs"

// Deterministic teardown boundary: the module-list interceptors call route.fetch().
// Let outstanding requests settle, then wait for in-flight route handlers (errors
// are still surfaced, not ignored) before the test ends.
test.afterEach(async ({ page }) => {
  await page.waitForLoadState("networkidle")
  await page.unrouteAll({ behavior: "wait" })
})

test("SaaS module policy explains denial and cannot be overridden by a local toggle", async ({ page }) => {
  await login(page)
  await makeSpace(page, "personal")
  let policyDenied = true
  // This mock exercises only the presentation contract. The real server-side
  // ACL and restrictive policy are tested against installed Nextcloud in
  // tests/integration/saas-access.php and tests/integration/modules.php.
  await page.route("**/apps/librefinance/api/spaces/*/modules", async route => {
    if (route.request().method() !== "GET") return route.continue()
    const response = await route.fetch()
    const body = await response.json()
    const modules = (body.modules || []).map(module => module.id === "librefinance_reports"
      ? { ...module, enabled: false, blockedByPolicy: policyDenied }
      : module)
    return route.fulfill({ response, json: { ...body, modules } })
  })
  await page.reload()
  await goToView(page, "Recursos instalados")
  const module = page.locator(".lf-settings-module[data-module-id=\"librefinance_reports\"]")
  await expect(module.getByText("Bloqueado por política administrativa. A ativação local não remove a restrição.")).toBeVisible()
  await expect(module.getByRole("button", { name: "Bloqueado por política" })).toBeDisabled()
  await expect(module.getByRole("button", { name: "Ativar" })).toHaveCount(0)

  // A normal local disablement is different: the owner may activate it again.
  policyDenied = false
  await page.reload()
  await goToView(page, "Recursos instalados")
  await expect(module.getByText("Bloqueado por política administrativa.", { exact: false })).toHaveCount(0)
  await expect(module.getByRole("button", { name: "Ativar" })).toBeEnabled()
})

test("native module navigation stays in the authorized app route and exposes no injected code", async ({ page }) => {
  await login(page)
  await makeSpace(page, "personal")
  let served = []
  // Presentation-contract mock: a disabled and a policy-blocked module plus an
  // incompatible (future) and an absent descriptor that core never lists. Real
  // discovery, version and authorization are covered by tests/integration/modules.php.
  await page.route("**/apps/librefinance/api/spaces/*/modules", async route => {
    if (route.request().method() !== "GET") return route.continue()
    const response = await route.fetch()
    const body = await response.json()
    served = (body.modules || []).filter(module => module.contractVersion === 1)
      .map(module => module.id === "librefinance_reports"
        ? { ...module, enabled: false, blockedByPolicy: true }
        : module.id === "librefinance_obligations" ? { ...module, enabled: false, blockedByPolicy: false } : module)
    return route.fulfill({ response, json: { ...body, modules: served } })
  })
  await page.reload()
  await goToView(page, "Recursos instalados")

  // Incompatible or absent descriptors are never listed.
  for (const hidden of ["librefinance_syntheticfuture", "librefinance_syntheticgone"]) {
    await expect(page.locator(`.lf-settings-module[data-module-id="${hidden}"]`)).toHaveCount(0)
  }
  // A disabled or policy-blocked module has no navigation action.
  for (const id of ["librefinance_reports", "librefinance_obligations"]) {
    const card = page.locator(`.lf-settings-module[data-module-id="${id}"]`)
    await expect(card).toBeVisible()
    await expect(card.locator("a[href]")).toHaveCount(0)
  }
  // Rendered module descriptions are text only: no script or inline handler.
  const injected = await page.evaluate(() => ({
    scripts: document.querySelectorAll("#librefinance-app script").length,
    handlers: [...document.querySelectorAll("#librefinance-app *")]
      .filter(el => [...el.attributes].some(attribute => /^on/i.test(attribute.name))).length,
  }))
  expect(injected).toEqual({ scripts: 0, handlers: 0 })

  // Follow the native URL the server derived with IURLGenerator::linkToRoute.
  const enabledModule = served.find(module => module.enabled === true && module.blockedByPolicy === false)
  expect(enabledModule).toBeTruthy()
  // The installed-resources card currently renders no module link (the descriptor
  // URL is API data only), so there is no rendered anchor to click. Assert that
  // explicitly instead of silently bypassing the UI, then follow the server URL.
  const enabledCard = page.locator(`.lf-settings-module[data-module-id="${enabledModule.id}"]`)
  await expect(enabledCard).toBeVisible()
  await expect(enabledCard.locator("a[href]")).toHaveCount(0)
  const target = new URL(enabledModule.url, page.url())
  expect(target.origin).toBe(new URL(page.url()).origin)
  expect(target.pathname).toContain("/apps/librefinance")
  await page.goto(target.toString())
  await expect(page).toHaveURL(/\/apps\/librefinance(\/|\?|$)/)
  expect(new URL(page.url()).origin).toBe(target.origin)
  // The destination must render real app content, not an empty shell.
  // The mount element is a layout wrapper that may have no box of its own, so
  // visibility is asserted on the rendered shell it contains (as login() does).
  const appRoot = page.locator("#librefinance-app")
  await expect(appRoot).toBeAttached()
  await expect(page.locator(".lf-product-name")).toHaveText("LibreFinance")
  await expect(page.locator("[data-testid=\"librefinance-workspace\"]")).toBeVisible()
  expect(await appRoot.locator("*").count()).toBeGreaterThan(0)
  expect(await page.locator("#librefinance-app [onclick], #librefinance-app script").count()).toBe(0)
})
