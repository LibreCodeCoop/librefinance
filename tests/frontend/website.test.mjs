// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { existsSync, readFileSync } from 'node:fs'

const root = new URL('../../', import.meta.url)
const pages = { 'pt-BR': 'website/index.html', en: 'website/en/index.html' }
const repository = 'https://github.com/LibreCodeCoop/librefinance'
const values = (html, name) => [...html.matchAll(new RegExp('\\s' + name + '="([^"]*)"', 'g'))].map(match => match[1])

for (const [lang, path] of Object.entries(pages)) {
  const html = readFileSync(new URL(path, root), 'utf8')

  test(path + ' loads nothing from other sites and runs no script', () => {
    assert.doesNotMatch(html, /<(script|iframe|object|embed|form|style)\b|\son[a-z]+=|@import/i)
    assert.match(html, /http-equiv="Content-Security-Policy" content="default-src 'none'; img-src 'self'; style-src 'self'/)
    const loaded = [...values(html, 'src'), ...[...html.matchAll(/<link [^>]*href="([^"]+)"/g)].map(match => match[1])]
    assert.ok(loaded.length > 3)
    for (const address of loaded) {
      assert.doesNotMatch(address, /^(https?:)?\/\//)
      assert.ok(existsSync(new URL(address, new URL(path, root))), address)
    }
  })

  test(path + ' has a language, one main heading, a way to skip and text for every image', () => {
    assert.match(html, new RegExp('<html lang="' + lang + '">'))
    assert.equal(html.match(/<h1\b/g).length, 1)
    const levels = [...html.matchAll(/<h([1-6])\b/g)].map(match => Number(match[1]))
    levels.forEach((level, index) => assert.ok(index === 0 || level <= levels[index - 1] + 1, 'heading ' + index))
    for (const image of html.match(/<img [^>]+>/g)) assert.match(image, / width="\d+" height="\d+".* alt="/)
    const ids = new Set(values(html, 'id'))
    const targets = values(html, 'href').filter(address => address.startsWith('#'))
    assert.ok(targets.length >= 5)
    for (const target of targets) assert.ok(ids.has(target.slice(1)), target)
  })

  test(path + ' says it is a preview before the features and links to files that exist', () => {
    const notice = html.indexOf(lang === 'en' ? 'Development preview.</strong>' : 'Versão de desenvolvimento.</strong>')
    assert.ok(notice > 0 && notice < html.indexOf(lang === 'en' ? 'id="features"' : 'id="recursos"'))
    for (const address of values(html, 'href').filter(value => value.startsWith('http'))) {
      assert.ok(address.startsWith(repository), address)
      const file = address.startsWith(repository + '/blob/main/') ? address.slice((repository + '/blob/main/').length).split('#')[0] : ''
      if (file) assert.ok(existsSync(new URL(file, root)), file)
    }
  })
}

test('both languages have the same parts', () => {
  const shape = path => [...readFileSync(new URL(path, root), 'utf8').matchAll(/<(h[1-6]|figure|ol|table|tr)\b/g)].map(match => match[1])
  assert.deepEqual(shape(pages.en), shape(pages['pt-BR']))
})
