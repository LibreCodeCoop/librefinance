// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { test, expect } from "@playwright/test"
import { login, makeSpace, goToView, selectFinanceSpace } from "./helpers.mjs"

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

// ---- NFS-e issuer profile and offline readiness (core consumer) ----
// The profile routes are synthetic fixtures that follow the candidate payload
// shapes of the paired optional module. Installed paired qualification against
// the real module is owned by the coordinator and is not asserted here.

function syntheticCnpj(base12) {
  let cnpj = base12
  for (const weights of [[5,4,3,2,9,8,7,6,5,4,3,2], [6,5,4,3,2,9,8,7,6,5,4,3,2]]) {
    const remainder = [...cnpj].reduce((sum, digit, i) => sum + Number(digit) * weights[i], 0) % 11
    cnpj += remainder < 2 ? "0" : String(11 - remainder)
  }
  return cnpj
}

async function registerBrCompany(page, legalName, cnpj) {
  await goToView(page, "Dados da organização")
  await page.getByRole("button", { name: "Cadastrar empresa" }).click()
  const dialog = page.getByRole("dialog", { name: "Cadastrar empresa" })
  await dialog.getByRole("textbox", { name: "Nome legal" }).fill(legalName)
  await dialog.locator("#lf-company-country").click()
  await page.getByRole("option").filter({ hasText: "Brasil (BR)" }).click()
  await dialog.getByText("Outras informações (opcionais)").click()
  await dialog.getByRole("textbox", { name: "Identificador fiscal local" }).fill(cnpj)
  await dialog.getByRole("button", { name: "Salvar empresa" }).click()
  await expect(dialog).toHaveCount(0)
}

function candidateProfile({ spaceId, companyId, cnpj }, overrides = {}) {
  return {
    companyId, revision: 3, schemaVersion: 2, issuerCnpj: cnpj,
    municipalityCode: "3304557", serviceCode: "01.01", municipalRegistration: null,
    simplesOption: "3", simplesApuration: null, specialRegime: "0", issqnTaxation: "1",
    credentialRef: `nc-secret:${spaceId}:${companyId}:synthetic-ref-01`, createdAt: 1767225600,
    ...overrides,
  }
}

function candidateReadiness({ companyId }, overrides = {}) {
  return {
    companyId, revision: 3, profileComplete: false,
    codes: ["simples_apuration_missing", "future_unknown_code"],
    emissionBlockers: ["credential_binding_unresolved", "official_schema_unverified",
      "municipality_catalog_unverified", "service_catalog_unverified"],
    eligibleToEmit: false, officialSchemaVerified: false, authorizationStatus: null,
    emissionAvailable: false, ...overrides,
  }
}

/** Route-mock only the two read-only profile endpoints; record every call. */
async function mockIssuerProfile(page, respond) {
  const calls = []
  await page.route("**/apps/librefinance_nfse/api/spaces/*/companies/*/issuer-*", async route => {
    const request = route.request()
    const url = new URL(request.url())
    const match = /spaces\/(\d+)\/companies\/(\d+)\/issuer-(profile|readiness)$/.exec(url.pathname)
    const ctx = {
      method: request.method(), spaceId: Number(match[1]), companyId: Number(match[2]),
      kind: match[3], cnpj: url.searchParams.get("issuerCnpj"),
    }
    calls.push(ctx)
    const out = await respond(ctx)
    return route.fulfill({ status: out.status ?? 200, json: out.json ?? {} })
  })
  return calls
}

const compatible = ctx => ({
  json: ctx.kind === "profile"
    ? { profile: candidateProfile(ctx), emissionAvailable: false }
    : candidateReadiness(ctx),
})

async function openNfse(page) {
  await goToView(page, "NFS-e Brasil")
  await expect(page.getByRole("heading", { name: "Perfil do emissor e prontidão offline" })).toBeVisible()
}

async function nfseSpaceWithCompany(page, label = "Synthetic Issuer", base = "999999990001") {
  await login(page)
  const spaceName = await makeSpace(page, "organization")
  const cnpj = syntheticCnpj(base)
  await registerBrCompany(page, label, cnpj)
  return { spaceName, cnpj }
}

async function expectFailClosed(page, reason) {
  const panel = page.locator("[data-testid=\"nfse-profile-unavailable\"]")
  await expect(panel).toHaveAttribute("data-reason", reason)
  await expect(page.locator("[data-testid=\"nfse-profile-fields\"]")).toHaveCount(0)
  await expect(page.locator("[data-testid=\"nfse-readiness-codes\"]")).toHaveCount(0)
  // The draft banner is never used for profile failures.
  await expect(page.locator(".lf-view").getByRole("alert").filter({ hasNotText: "Perfil do emissor indisponível" }))
    .toHaveCount(0)
}

test("NFS-e issuer profile shows the versioned profile and offline readiness without implying authorization", async ({ page }, testInfo) => {
  await nfseSpaceWithCompany(page)
  const calls = await mockIssuerProfile(page, compatible)
  await openNfse(page)
  const fields = page.locator("[data-testid=\"nfse-profile-fields\"]")
  const value = label => fields.locator("dt", { hasText: label }).locator("xpath=following-sibling::dd[1]")
  await expect(value("Versão do esquema")).toHaveText("2")
  await expect(value("Revisão")).toHaveText("3")
  await expect(value("Código município IBGE")).toHaveText("3304557")
  await expect(value("Código serviço")).toHaveText("01.01")
  // Absent facts are explicit and the special regime is the stored value, never a default.
  await expect(value("Regime de apuração do Simples Nacional")).toHaveText("Não informado")
  await expect(value("Inscrição municipal")).toHaveText("Não informado")
  await expect(value("Referência da credencial")).toContainText("nc-secret:")
  const codes = page.locator("[data-testid=\"nfse-readiness-codes\"]")
  await expect(codes).toContainText("simples_apuration_missing")
  await expect(codes).toContainText("future_unknown_code")
  await expect(page.locator("[data-testid=\"nfse-emission-blockers\"] li")).toHaveCount(4)
  await expect(page.locator("[data-testid=\"nfse-profile-complete\"]")).toContainText("Não")
  const note = page.locator("[data-testid=\"nfse-readiness-note\"]")
  await expect(note).toContainText("eligibleToEmit é falso")
  await expect(note).toContainText("officialSchemaVerified é falso")
  await expect(page.getByText("NÃO assina XML", { exact: false })).toBeVisible()
  expect(calls.length).toBe(2)
  expect(calls.every(call => call.method === "GET")).toBe(true)
  // Redacted capture: CNPJ and credential reference are masked.
  const screenshot = await page.screenshot({
    mask: [value("CNPJ do emissor"), value("Referência da credencial"), page.locator(".lf-context-identity")],
  })
  await testInfo.attach("nfse-issuer-profile-redacted", { body: screenshot, contentType: "image/png" })
})

test("NFS-e issuer profile follows the selected company and shows a missing profile", async ({ page }) => {
  const cnpjB = syntheticCnpj("999999990002")
  await nfseSpaceWithCompany(page, "Synthetic Issuer A", "999999990001")
  await registerBrCompany(page, "Synthetic Issuer B", cnpjB)
  const calls = await mockIssuerProfile(page, ctx => {
    if (ctx.cnpj === cnpjB) {
      return ctx.kind === "profile"
        ? { json: { profile: null, emissionAvailable: false } }
        : { json: candidateReadiness(ctx, { revision: null, codes: ["issuer_profile_missing"] }) }
    }
    return compatible(ctx)
  })
  await openNfse(page)
  const select = page.locator("#lf-nfse-profile-company")
  await select.click()
  await page.getByRole("option", { name: "Synthetic Issuer A" }).click()
  await expect(page.locator("[data-testid=\"nfse-profile-fields\"]")).toBeVisible()
  await select.click()
  await page.getByRole("option", { name: "Synthetic Issuer B" }).click()
  await expect(page.locator("[data-testid=\"nfse-profile-missing\"]")).toHaveText("Nenhum perfil do emissor registrado")
  await expect(page.locator("[data-testid=\"nfse-readiness-codes\"]")).toContainText("issuer_profile_missing")
  await expect(page.locator("[data-testid=\"nfse-profile-fields\"]")).toHaveCount(0)
  // Each request carried the CNPJ of exactly one authorized company, read-only.
  expect(new Set(calls.map(call => call.companyId)).size).toBe(2)
  expect(calls.every(call => call.method === "GET" && /^\d{14}$/.test(call.cnpj))).toBe(true)
})

test("NFS-e issuer profile drops a delayed response after a workspace switch", async ({ page }) => {
  await login(page)
  const otherSpace = await makeSpace(page, "personal")
  await makeSpace(page, "organization")
  await registerBrCompany(page, "Synthetic Issuer", syntheticCnpj("999999990001"))
  let release
  const gate = new Promise(resolve => { release = resolve })
  await mockIssuerProfile(page, async ctx => {
    await gate
    return compatible(ctx)
  })
  await goToView(page, "NFS-e Brasil")
  await expect(page.locator("[data-testid=\"nfse-profile-fields\"]")).toHaveCount(0)
  await selectFinanceSpace(page, otherSpace)
  release()
  await page.waitForLoadState("networkidle")
  await expect(page.locator("[data-testid=\"nfse-profile-fields\"]")).toHaveCount(0)
  await expect(page.locator("[data-testid=\"nfse-readiness-codes\"]")).toHaveCount(0)
})

test("NFS-e issuer profile reloads with the new CNPJ while the view stays mounted", async ({ page }) => {
  const { cnpj: oldCnpj } = await nfseSpaceWithCompany(page)
  const newCnpj = syntheticCnpj("999999990003")
  let releaseProfile
  const profileGate = new Promise(resolve => { releaseProfile = resolve })
  let releaseSave
  const saveGate = new Promise(resolve => { releaseSave = resolve })
  let changed = false
  let companyReads = 0
  await page.route("**/apps/librefinance/api/spaces/*/companies*", async route => {
    if (route.request().method() !== "GET" || !changed) return route.continue()
    companyReads++
    const response = await route.fetch()
    const body = await response.json()
    const companies = (body.companies || []).map(company => company.tax_id === oldCnpj
      ? { ...company, tax_id: newCnpj } : company)
    return route.fulfill({ response, json: { ...body, companies } })
  })
  // A delayed catalog save finishes after the user moved to NFS-e. Its
  // refreshCurrent({ preserveView: true }) replaces the companies WITHOUT
  // unmounting the NFS-e view, which is the only path that reaches the
  // profile identity watcher (the global refresh button remounts the view).
  await page.route("**/apps/librefinance/api/spaces/*/items", async route => {
    if (route.request().method() !== "POST") return route.continue()
    await saveGate
    return route.continue()
  })
  const calls = await mockIssuerProfile(page, async ctx => {
    // The response for the old identity is delayed past the identity change.
    if (ctx.cnpj === oldCnpj) await profileGate
    return compatible(ctx)
  })
  try {
    await goToView(page, "Produtos e serviços")
    await page.getByRole("button", { name: "Novo produto ou serviço" }).click()
    const dialog = page.getByRole("dialog", { name: "Novo produto ou serviço" })
    await dialog.getByRole("textbox", { name: "Nome", exact: true }).fill("Synthetic delayed item")
    await dialog.getByRole("textbox", { name: "Código/SKU" }).fill("SYN-" + Date.now().toString(36))
    await dialog.getByRole("textbox", { name: "Preço unitário" }).fill("10,00")
    await dialog.getByRole("button", { name: "Salvar cadastro" }).click()
    await page.keyboard.press("Escape")
    await expect(dialog).toHaveCount(0)
    await openNfse(page)
    await expect.poll(() => calls.some(call => call.cnpj === oldCnpj)).toBe(true)
    const heading = await page.getByRole("heading", { name: "Perfil do emissor e prontidão offline" }).elementHandle()
    changed = true
    releaseSave()
    await expect.poll(() => companyReads).toBeGreaterThan(0)
    await expect.poll(() => calls.some(call => call.cnpj === newCnpj)).toBe(true)
    // The same view instance survived the company refresh (no remount).
    expect(await heading.evaluate(node => node.isConnected)).toBe(true)
    releaseProfile()
    const fields = page.locator("[data-testid=\"nfse-profile-fields\"]")
    await expect(fields.locator("dt", { hasText: "CNPJ do emissor" }).locator("xpath=following-sibling::dd[1]"))
      .toHaveText(newCnpj)
    // The stale old-identity response is never rendered.
    await expect(fields).not.toContainText(oldCnpj)
    expect(calls.every(call => call.method === "GET")).toBe(true)
  } finally {
    releaseSave()
    releaseProfile()
  }
})

for (const [label, status, error, reason] of [
  ["access is denied", 403, "permission_denied", "denied"],
  ["the module is disabled", 403, "module_disabled", "denied"],
  // A 401 is intentionally not mocked here: Nextcloud's own session-expiry handling
  // reacts to a real 401 in the browser (navigation), which prevents the suite's
  // network-idle teardown from settling. The view maps 401 to a fail-closed state.
  ["the CNPJ does not match the company", 422, "issuer_company_mismatch", "mismatch"],
  ["the input is invalid", 422, "invalid_cnpj", "invalid"],
  ["the endpoint is not implemented", 501, "not_implemented", "unsupported"],
]) {
  test(`NFS-e issuer profile fails closed when ${label}`, async ({ page }) => {
    await nfseSpaceWithCompany(page)
    await mockIssuerProfile(page, () => ({ status, json: { error } }))
    await openNfse(page)
    await expectFailClosed(page, reason)
  })
}

test("NFS-e older module without profile routes fails closed and drafts keep working", async ({ page }) => {
  await nfseSpaceWithCompany(page)
  await mockIssuerProfile(page, () => ({ status: 404, json: { error: "module_not_found" } }))
  await openNfse(page)
  await expectFailClosed(page, "not_found")
  await expect(page.getByText("NÃO assina XML", { exact: false })).toBeVisible()
  // Draft create/list regression: the draft workflow is unaffected.
  await page.getByRole("button", { name: "Novo rascunho" }).click()
  const draft = page.getByRole("dialog", { name: "Preparar serviço para NFS-e" })
  await draft.locator("#lf-nfse-company").click()
  await page.getByRole("option").first().click()
  await draft.getByRole("textbox", { name: "Código município IBGE" }).fill("3304557")
  await draft.getByRole("textbox", { name: "Código de serviço" }).fill("01.01")
  await draft.getByRole("textbox", { name: "Descrição do serviço" }).fill("Synthetic profile regression")
  await draft.getByRole("textbox", { name: "Valor (BRL)" }).fill("80,00")
  await draft.getByRole("button", { name: "Salvar rascunho" }).click()
  await expect(page.getByText("Nenhuma DPS foi enviada", { exact: false })).toBeVisible()
  const row = page.getByRole("row", { name: /Synthetic profile regression/ })
  await expect(row).toContainText("Rascunho")
  await expect(row).toContainText("R$")
  await expectFailClosed(page, "not_found")
})

test("NFS-e issuer profile discards malformed or secret-bearing responses", async ({ page }) => {
  await nfseSpaceWithCompany(page)
  await mockIssuerProfile(page, ctx => ({
    json: ctx.kind === "profile"
      ? { profile: { ...candidateProfile(ctx), privateKey: "synthetic" }, emissionAvailable: false }
      : candidateReadiness(ctx),
  }))
  await openNfse(page)
  await expectFailClosed(page, "shape")
})
