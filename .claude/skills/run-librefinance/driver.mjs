// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
// Reads one command per line from stdin and drives the lab started by lab.sh.
// Exits 1 on the first failing command, after saving failure.png.
import { existsSync, mkdirSync, readFileSync } from 'node:fs'
import { createInterface } from 'node:readline'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { chromium } from '@playwright/test'

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../../..')
const lab = resolve(root, 'build/run-lab')
for (const line of readFileSync(resolve(lab, 'lab.env'), 'utf8').split('\n')) {
  const at = line.indexOf('=')
  if (at > 0) process.env[line.slice(0, at)] ??= line.slice(at + 1)
}
const helpers = await import(resolve(root, 'tests/e2e/helpers.mjs'))
const shots = resolve(lab, 'shots')
mkdirSync(shots, { recursive: true })

const executablePath = [process.env.LF_E2E_CHROMIUM_PATH, chromium.executablePath(),
  '/usr/bin/chromium', '/usr/bin/google-chrome'].find(path => path && existsSync(path))
const browser = await chromium.launch({ executablePath })
const context = await browser.newContext({
  baseURL: process.env.LF_E2E_URL, locale: 'pt-BR', viewport: { width: 1280, height: 860 },
})
const page = await context.newPage()
page.setDefaultTimeout(12_000)
const errors = []
page.on('pageerror', error => errors.push('pageerror: ' + error.message))
page.on('console', message => message.type() === 'error' && errors.push('console: ' + message.text()))
page.on('response', response => response.status() >= 400
  && errors.push(response.status() + ' ' + response.request().method() + ' ' + response.url()))

const shot = async name => {
  const path = resolve(shots, name + '.png')
  await page.screenshot({ path })
  return path
}
const commands = {
  login: () => helpers.login(page),
  space: kind => helpers.makeSpace(page, kind || 'organization'),
  view: name => helpers.goToView(page, name),
  goto: path => page.goto(path).then(response => response.status()),
  click: selector => page.locator(selector).first().click(),
  fill: rest => {
    const [selector, value] = rest.split(' => ')
    return page.locator(selector).first().fill(value)
  },
  press: key => page.keyboard.press(key),
  wait: selector => page.locator(selector).first().waitFor(),
  gone: selector => page.locator(selector).first().waitFor({ state: 'hidden' }),
  text: selector => page.locator(selector || '[data-testid="librefinance-workspace"]').first().innerText(),
  // Same-origin GET with the browser session, e.g. "api /api/spaces".
  api: path => page.evaluate(async url => {
    const response = await fetch(url, { headers: { requesttoken: OC.requestToken, Accept: 'application/json' } })
    return response.status + ' ' + (await response.text()).slice(0, 2000)
  }, '/index.php/apps/librefinance' + path),
  eval: code => page.evaluate(code),
  ss: name => shot(name || 'shot'),
  errors: () => errors.length ? errors.splice(0).join('\n') : 'none',
}

let failed = false
let started = Date.now()
for await (const raw of createInterface({ input: process.stdin })) {
  const line = raw.trim()
  if (!line || line.startsWith('#')) continue
  if (line === 'quit') break
  const at = line.indexOf(' ')
  const name = at < 0 ? line : line.slice(0, at)
  const rest = at < 0 ? '' : line.slice(at + 1).trim()
  started = Date.now()
  try {
    if (!commands[name]) throw new Error('Unknown command; use: ' + Object.keys(commands).join(' '))
    const result = await commands[name](rest)
    console.log('ok ' + line + ' (' + (Date.now() - started) + 'ms)' + (result === undefined ? '' : '\n' + (typeof result === 'string' ? result : JSON.stringify(result))))
  } catch (error) {
    console.error('FAIL ' + line + '\n' + error.message + '\nscreenshot: ' + await shot('failure')
      + '\nerrors:\n' + errors.join('\n'))
    failed = true
    break
  }
}
await browser.close()
process.exit(failed ? 1 : 0)
