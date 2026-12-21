// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'

const { installModuleScreens, moduleScreen, MAX_SCREENS } = await import('../../src/moduleScreens.js')
const { availableSections, menuEntries, staticScreenOwner, canOpenView, navigationSearch } = await import('../../src/navigation.js')

const mount = () => () => {}
const screen = (extra = {}) => ({ id: 'brAccounting', module: 'librefinance_br_accounting', label: 'Contabilidade', mount, ...extra })
const quiet = t => {
  const warn = console.warn
  console.warn = () => {}
  t.after(() => { console.warn = warn })
}

test('a screen needs a safe id, a module app, a label and a mount function', () => {
  assert.equal(moduleScreen(screen()).group, 'financeTax')
  assert.equal(moduleScreen(screen()).icon, 'settings')
  assert.equal(moduleScreen(screen({ icon: 'fiscal', group: 'top', managerOnly: true })).managerOnly, true)
  for (const bad of [
    { id: 'x' }, { id: '../x' }, { id: 'Upper' }, { module: 'files' }, { module: 'librefinance' },
    { label: '' }, { label: 'x'.repeat(81) }, { mount: 'https://example.org/screen.js' }, { group: 'sidebar' },
  ]) assert.equal(moduleScreen(screen(bad)), null, JSON.stringify(bad))
  assert.ok(Object.isFrozen(moduleScreen(screen())))
})

test('a module may take only its own static entry, never a core screen', () => {
  assert.equal(staticScreenOwner('reports'), 'librefinance_reports')
  assert.equal(staticScreenOwner('nfse'), undefined, 'the NFS-e app brings its own screen')
  assert.equal(staticScreenOwner('brAccounting'), undefined, 'the accounting app brings its own screen')
  assert.equal(staticScreenOwner('accounts'), null)
  assert.equal(staticScreenOwner('settings'), null)
  assert.equal(staticScreenOwner('somethingNew'), undefined)
  assert.ok(moduleScreen(screen(), staticScreenOwner))
  assert.ok(moduleScreen(screen({ id: 'reports', module: 'librefinance_reports' }), staticScreenOwner))
  assert.equal(moduleScreen(screen({ id: 'reports', module: 'librefinance_other' }), staticScreenOwner), null)
  assert.ok(moduleScreen(screen({ id: 'nfse', module: 'librefinance_nfse' }), staticScreenOwner))
  assert.equal(moduleScreen(screen({ id: 'accounts' }), staticScreenOwner), null)
  assert.ok(moduleScreen(screen({ id: 'somethingNew' }), staticScreenOwner))
})

test('the registry takes screens queued before the shell and after it', (t) => {
  quiet(t)
  const win = { OCA: { LibreFinance: { moduleScreens: [screen(), screen({ id: 'accounts' })] } } }
  const screens = installModuleScreens(win, staticScreenOwner)
  assert.deepEqual(screens.value.map(s => s.id), ['brAccounting'])
  assert.equal(win.OCA.LibreFinance.moduleScreens.push(screen({ id: 'reformReports', module: 'librefinance_br_accounting' })), 1)
  assert.equal(win.OCA.LibreFinance.moduleScreens.push(screen()), 0, 'duplicate id')
  assert.deepEqual(screens.value.map(s => s.id), ['brAccounting', 'reformReports'])
  const empty = {}
  const many = installModuleScreens(empty)
  for (let i = 0; i < MAX_SCREENS + 3; i++) empty.OCA.LibreFinance.moduleScreens.push(screen({ id: 'screen' + i }))
  assert.equal(many.value.length, MAX_SCREENS)
})

test('module screens appear only where their module is enabled', () => {
  const screens = [
    moduleScreen(screen({ keywords: 'CBS IBS DARF' })),
    moduleScreen(screen({ id: 'coopReports', module: 'librefinance_coop_production', label: 'Coop', group: 'top', managerOnly: true })),
    moduleScreen(screen({ id: 'taxExtra', module: 'librefinance_br_accounting', label: 'Extra' })),
    moduleScreen(screen({ id: 'nfse', module: 'librefinance_nfse', label: 'NFS-e app' })),
    moduleScreen(screen({ id: 'reports', module: 'librefinance_reports', label: 'Reports app', group: 'top' })),
  ]
  const sections = (ids, manager = true) => availableSections({
    modules: ids.map(id => ({ id, enabled: true })), modulesLoaded: true, manager, moduleScreens: screens,
  })
  const entries = menuEntries(sections(['librefinance_br_accounting', 'librefinance_coop_production', 'librefinance_nfse',
    'librefinance_reports']))
  const br = entries.find(item => item.id === 'brAccounting')
  assert.equal(br.title, 'Contabilidade')
  assert.equal(br.moduleScreen, true)
  assert.equal(br.group, 'financeTax')
  assert.equal(entries.filter(item => item.id === 'brAccounting').length, 1)
  const nfse = entries.filter(item => item.id === 'nfse')
  assert.equal(nfse.length, 1, 'only from the app')
  assert.equal(nfse[0].group, 'financeTax')
  const reports = entries.filter(item => item.id === 'reports')
  assert.equal(reports.length, 1, 'takes the place of the static entry')
  assert.equal(reports[0].title, 'Reports app')
  assert.equal(nfse[0].title, 'NFS-e app')
  assert.equal(nfse[0].moduleScreen, true)
  assert.equal(entries.find(item => item.id === 'taxExtra').group, 'financeTax')
  const top = sections(['librefinance_coop_production'])[0].items.map(item => item.id)
  assert.ok(top.indexOf('coopReports') >= 0 && top.indexOf('coopReports') < top.indexOf('management'))
  assert.ok(!menuEntries(sections([])).some(item => ['brAccounting', 'taxExtra', 'coopReports'].includes(item.id)))
  assert.ok(!menuEntries(sections(['librefinance_coop_production'], false)).some(item => item.id === 'coopReports'))
  assert.ok(canOpenView(sections(['librefinance_br_accounting']), 'taxExtra'))
  assert.equal(navigationSearch(sections(['librefinance_br_accounting']), 'darf')[0].id, 'brAccounting')
  assert.equal(navigationSearch(sections(['librefinance_br_accounting']), 'extra')[0].id, 'taxExtra')
})

test('a screen may declare a few other module apps, never the core or itself', () => {
  const base = { id: 'coopProduction', module: 'librefinance_coop_production', label: 'Production', mount: () => {} }
  assert.deepEqual(moduleScreen(base).apps, [])
  assert.deepEqual(moduleScreen({ ...base, apps: ['librefinance_kimai', 'librefinance_kimai'] }).apps, ['librefinance_kimai'])
  assert.equal(moduleScreen({ ...base, apps: ['librefinance'] }), null)
  assert.equal(moduleScreen({ ...base, apps: ['librefinance_coop_production'] }), null)
  assert.equal(moduleScreen({ ...base, apps: 'librefinance_kimai' }), null)
  assert.equal(moduleScreen({ ...base, apps: ['a', 'b', 'c', 'd', 'e', 'f'].map(x => 'librefinance_' + x) }), null)
})
