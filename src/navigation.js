// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
// User-task navigation for a personal, collective or business finance space.
// These descriptors expose no server permissions: PHP remains authoritative.

import { t } from '@nextcloud/l10n'

export const PAGE_NAMES = Object.freeze({
  dashboard: t('librefinance', 'Overview'),
  transactions: t('librefinance', 'Accounting history'),
  banking: t('librefinance', 'Account statement'),
  bankAccounts: t('librefinance', 'Accounts and banks'),
  obligations: t('librefinance', 'Financial movements'), // historic bookmark
  reports: t('librefinance', 'Reports'),
  invoicing: t('librefinance', 'Invoices'), // legacy deep-link alias
  sales: t('librefinance', 'Invoices'),
  receivables: t('librefinance', 'Financial movements'),
  finance: t('librefinance', 'Financial movements'),
  documents: t('librefinance', 'Invoices'),
  quotes: t('librefinance', 'Quotes'),
  orders: t('librefinance', 'Orders'),
  payments: t('librefinance', 'Payments'),
  spaces: t('librefinance', 'Financial workspaces'),
  payables: t('librefinance', 'Financial movements'),
  purchases: t('librefinance', 'Invoices'),
  taxes: t('librefinance', 'Tax rules'),
  exchangeRates: t('librefinance', 'Exchange rates'),
  cooperativeProduction: t('librefinance', 'Cooperative production'),
  contacts: t('librefinance', 'Customers and suppliers'),
  items: t('librefinance', 'Products and services'),
  categories: t('librefinance', 'Categories'),
  accounts: t('librefinance', 'Chart of accounts'),
  companies: t('librefinance', 'Organization details'),
  ai: t('librefinance', 'Financial assistant'),
  settings: t('librefinance', 'Access and sharing'), // legacy route aliases access control
  access: t('librefinance', 'Access and sharing'),
  fields: t('librefinance', 'Custom fields'),
  paymentMethods: t('librefinance', 'Payment methods'),
  fileSettings: t('librefinance', 'Files and receipt numbers'),
  portalSettings: t('librefinance', 'Portal and home widgets'),
  modules: t('librefinance', 'Installed features'),
  data: t('librefinance', 'Data and migration'),
  import: t('librefinance', 'Data migration'),
})

// Icon names are mapped to local @mdi/js paths in the shell. No extension is
// allowed to supply remote JS, HTML, arbitrary URL or user-controlled markup;
// a module app installed on the server may add screens of its own through its
// script (moduleScreens.js), listed below only where the module is enabled.
export const MENU_STRUCTURE = Object.freeze([
  { id: 'operations', label: 'LIBREFINANCE', items: [
    { id: 'dashboard', icon: 'home', keywords: t('librefinance', 'home overview summary dashboard') },
    // Financial activity always works, even with optional extensions disabled.
    // The account statement is also reached from an account in the overview.
    { id: 'financeMenu', label: t('librefinance', 'Finance'), icon: 'obligations', children: [
      { id: 'finance', icon: 'transactions',
        keywords: t('librefinance', 'movements payables receivables inflows outflows payments collections balance statement') },
      { id: 'documents', icon: 'billing', module: 'librefinance_invoicing',
        keywords: t('librefinance', 'invoices sales purchases customers suppliers products services items taxes') },
      { id: 'quotes', icon: 'fiscal', module: 'librefinance_invoicing',
        keywords: t('librefinance', 'quotes proposals estimates customers accept decline') },
      { id: 'orders', icon: 'fiscal', module: 'librefinance_invoicing',
        keywords: t('librefinance', 'sales orders customers deliveries pending') },
      // Payment batches sent through a bank connection, with approval and a date.
      { id: 'payments', icon: 'payables', module: 'librefinance_banking',
        keywords: t('librefinance', 'payments batch Pix transfer TED pay suppliers members approval schedule') },
      { id: 'banking', icon: 'banking', module: 'librefinance_banking',
        keywords: t('librefinance', 'statements import review reconciliation by account') },
    ] },
    { id: 'reports', icon: 'reports', module: 'librefinance_reports',
      keywords: t('librefinance', 'reports statements cash flow results profit and loss trial balance') },
    // Optional external module (librefinance_coop_production): listed by the
    // server only when enabled for the space and the user has its manager role.
    { id: 'cooperativeProduction', icon: 'production', module: 'librefinance_coop_production', managerOnly: true,
      keywords: t('librefinance', 'cooperative production members hours withdrawals closing calculation memory') },
    { id: 'management', label: t('librefinance', 'Manage'), icon: 'settings', children: [
      { id: 'spaces', icon: 'spaces', group: 'workspaces', groupLabel: t('librefinance', 'Financial workspaces'),
        keywords: t('librefinance', 'workspaces finance areas create rename archive restore organization personal') },
      { id: 'companies', icon: 'companies', group: 'records', groupLabel: t('librefinance', 'Records'),
        keywords: t('librefinance', 'company tax ID fiscal details issuer legal identity registration logo color') },
      { id: 'contacts', icon: 'contacts', group: 'records', groupLabel: t('librefinance', 'Records'),
        keywords: t('librefinance', 'customers suppliers people contacts') },
      { id: 'items', icon: 'contacts', group: 'records', groupLabel: t('librefinance', 'Records'),
        keywords: t('librefinance', 'products services items price catalog') },
      { id: 'categories', icon: 'categories', group: 'records', groupLabel: t('librefinance', 'Records'),
        keywords: t('librefinance', 'categories classification income expenses') },

      { id: 'bankAccounts', icon: 'banking', group: 'records', groupLabel: t('librefinance', 'Records'),
        keywords: t('librefinance', 'accounts banks cash register bank details finance') },
      { id: 'accounts', icon: 'accounts', group: 'financeTax', groupLabel: t('librefinance', 'Finance and tax'),
        keywords: t('librefinance', 'chart of accounts accounting equity assets liabilities') },
      { id: 'transactions', icon: 'transactions', group: 'financeTax', groupLabel: t('librefinance', 'Finance and tax'),
        keywords: t('librefinance', 'accounting journal debit credit actual inflows outflows history') },
      { id: 'paymentMethods', icon: 'banking', group: 'financeTax', groupLabel: t('librefinance', 'Finance and tax'), managerOnly: true,
        keywords: t('librefinance', 'payment methods cash Pix bank slip card') },
      { id: 'fileSettings', icon: 'import', group: 'financeTax', groupLabel: t('librefinance', 'Finance and tax'), managerOnly: true,
        keywords: t('librefinance', 'files folders receipts NFS-e path template receipt number Nextcloud') },
      { id: 'exchangeRates', icon: 'transactions', group: 'financeTax', groupLabel: t('librefinance', 'Finance and tax'),
        keywords: t('librefinance', 'exchange rates currency foreign exchange history') },
      { id: 'taxes', icon: 'fiscal', group: 'financeTax', groupLabel: t('librefinance', 'Finance and tax'), module: 'librefinance_invoicing',
        keywords: t('librefinance', 'taxes jurisdiction rates withholding') },

      { id: 'access', icon: 'contacts', group: 'team', groupLabel: t('librefinance', 'Team and customization'), managerOnly: true,
        keywords: t('librefinance', 'access team permissions members users groups sharing') },
      { id: 'portalSettings', icon: 'contacts', group: 'team', groupLabel: t('librefinance', 'Team and customization'), managerOnly: true,
        keywords: t('librefinance', 'portal cooperative members clients guests widgets home profiles') },
      { id: 'fields', icon: 'categories', group: 'team', groupLabel: t('librefinance', 'Team and customization'), managerOnly: true,
        keywords: t('librefinance', 'custom fields forms entities') },

      { id: 'modules', icon: 'settings', group: 'features', groupLabel: t('librefinance', 'Features and data'), managerOnly: true,
        keywords: t('librefinance', 'installed features modules enable disable extensions settings') },
      { id: 'data', icon: 'import', group: 'features', groupLabel: t('librefinance', 'Features and data'), managerOnly: true,
        keywords: t('librefinance', 'data migration import export source files conversion') },
      { id: 'ai', icon: 'assistant', group: 'features', groupLabel: t('librefinance', 'Features and data'), managerOnly: true,
        keywords: t('librefinance', 'assistant artificial intelligence summary analysis') },
    ] },
  ] },
])

/** Context changes presentation labels, never server rights or stored kinds. */
export function pageNameForSpace(id, kind) {
  if (kind === 'personal') {
    if (id === 'contacts') return t('librefinance', 'People and businesses')
    if (id === 'companies') return t('librefinance', 'Organizations (optional)')
  }
  return PAGE_NAMES[id] || id
}

/** Recognized destinations for the six safely scoped Field Studio entities. */
export function fieldEntityKind(value) {
  return ['company', 'contact', 'item', 'journal', 'invoice', 'bill'].includes(value)
    ? value : 'company'
}

export function normalizeNavigationText(value) {
  return String(value ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '')
    .toLowerCase().trim().replace(/\s+/g, ' ')
}

/** Feature flags hide unavailable screens, but the always-available journal
 * and finance overview do not depend on optional modules. */
export function availableSections({ manager = false, modules = [], modulesLoaded = false, moduleScreens = [] } = {}) {
  const enabled = new Set(modulesLoaded ? modules.filter(m => m.enabled).map(m => m.id) : [])
  const allowed = item => (!item.managerOnly || manager)
    && (!item.module || enabled.has(item.module))
  return withModuleScreens(moduleScreens).map(section => ({
    ...section,
    items: section.items.map(item => item.children
      ? { ...item, children: item.children.filter(allowed) }
      : item).filter(item => item.children ? item.children.length > 0 : allowed(item)),
  })).filter(section => section.items.length > 0)
}

/** Who owns a screen id of the shell: undefined (free), a module id (static entry kept for that module) or null (core). */
export function staticScreenOwner(id) {
  const entry = menuEntries(MENU_STRUCTURE).find(item => item.id === id)
  if (entry) return entry.module || null
  return Object.hasOwn(PAGE_NAMES, id) ? null : undefined
}

function screenItem(screen) {
  return {
    id: screen.id, icon: screen.icon, module: screen.module, managerOnly: screen.managerOnly,
    keywords: screen.keywords, title: screen.label, moduleScreen: true,
    ...screen.group === 'financeTax' ? { group: 'financeTax', groupLabel: t('librefinance', 'Finance and tax') } : {},
  }
}

/**
 * The menu with the screens of module apps: a screen with the id of a static
 * entry of its module takes that place; the others go before Manage (top) or
 * at the end of Finance and tax.
 */
function withModuleScreens(screens) {
  if (!screens.length) return MENU_STRUCTURE
  const byId = new Map(screens.map(screen => [screen.id, screen]))
  const placed = new Set()
  const swap = item => {
    const screen = byId.get(item.id)
    if (!screen) return item
    placed.add(screen.id)
    return screenItem(screen)
  }
  const sections = MENU_STRUCTURE.map(section => ({
    ...section,
    items: section.items.map(item => item.children ? { ...item, children: item.children.map(swap) } : swap(item)),
  }))
  const rest = screens.filter(screen => !placed.has(screen.id))
  const top = rest.filter(screen => screen.group === 'top').map(screenItem)
  const tax = rest.filter(screen => screen.group === 'financeTax').map(screenItem)
  return sections.map(section => {
    const at = section.items.findIndex(item => item.id === 'management')
    if (at < 0) return section
    const management = section.items[at]
    const last = management.children.map(child => child.group).lastIndexOf('financeTax')
    const children = [...management.children]
    children.splice(last + 1, 0, ...tax)
    return { ...section, items: [...section.items.slice(0, at), ...top, { ...management, children }, ...section.items.slice(at + 1)] }
  })
}

export function menuEntries(sections) {
  return sections.flatMap(section => section.items.flatMap(item => item.children
    ? item.children.map(child => ({ ...child, section: section.label, parent: item.label, parentId: item.id }))
    : [{ ...item, section: section.label, parent: '', parentId: null }]))
}

// Preserve existing ?view=invoicing bookmarks while giving each operation
// a distinct, user-facing route. Never use freeform view names as URLs.
const LEGACY_SETTINGS = Object.freeze({
  access: 'access', fields: 'fields', payments: 'paymentMethods',
  modules: 'modules', data: 'data',
})
export function canonicalView(id, section = null) {
  if (id === 'settings') return LEGACY_SETTINGS[section] || 'access'
  if (id === 'import') return 'data'
  if (['invoicing', 'sales', 'purchases'].includes(id)) return 'documents'
  if (['obligations','payables','receivables'].includes(id)) return 'finance'
  return id
}

/** Existing links preserve their intended entry/exit direction as a filter. */
export function financeDirectionForView(id) {
  if (['invoicing', 'sales', 'receivables'].includes(id)) return 'receivable'
  if (['purchases', 'payables'].includes(id)) return 'payable'
  return 'all'
}

export function canOpenView(sections, id, { manager = false, migrationEnabled = false } = {}) {
  if (id === 'import') return manager && migrationEnabled
  const canonical = canonicalView(id)
  // The URL is only a closed screen key; permissions and optional module
  // availability must be checked against the authorized navigation.
  return menuEntries(sections).some(item => item.id === canonical)
}

export function navigationSearch(sections, query,
  { manager = false, migrationEnabled = false, spaceKind = null } = {}) {
  const search = normalizeNavigationText(query).slice(0, 90)
  if (!search) return []
  // A direct screen-name match is more useful than a keyword hit on a
  // different screen (e.g. "clientes" must prioritize customer records).
  const rank = item => {
    const title = normalizeNavigationText(item.title || pageNameForSpace(item.id, spaceKind))
    const parent = normalizeNavigationText(item.parent)
    const keywords = normalizeNavigationText(item.keywords)
    if (title === search) return 0
    if (title.startsWith(search)) return 1
    if (title.includes(search)) return 2
    if (parent === search || parent.includes(search)) return 3
    if (keywords.includes(search)) return 4
    return -1
  }
  return menuEntries(sections).filter(item => !item.hidden).map((item, order) => ({
    item, order, score: rank(item),
  })).filter(found => found.score >= 0)
    .sort((a, b) => a.score - b.score || a.order - b.order)
    .map(found => found.item)
}

/**
 * Where a screen sits in the menu, as links back to each level above it: home,
 * the menu area (Finance, Manage), its group (Records…) and the screen itself.
 * A level without a page of its own leads to its first visible screen.
 */
export function breadcrumbTrail(sections, view, labels = {}) {
  const crumbs = [{ key: 'home', id: 'dashboard', name: labels.dashboard || PAGE_NAMES.dashboard }]
  if (view === 'dashboard') return crumbs
  const entries = menuEntries(sections)
  const entry = entries.find(item => item.id === view)
  if (entry?.parentId) {
    const siblings = entries.filter(item => item.parentId === entry.parentId && !item.hidden)
    if (siblings.length) crumbs.push({ key: 'area:' + entry.parentId, id: siblings[0].id, name: entry.parent })
    const group = entry.group ? siblings.find(item => item.group === entry.group) : null
    if (group) crumbs.push({ key: 'group:' + entry.group, id: group.id, name: entry.groupLabel })
  }
  const name = labels[view] || entry?.title || PAGE_NAMES[view] || view
  // A group named after its only screen would say the same thing twice.
  if (crumbs.length > 1 && crumbs.at(-1).name === name) crumbs.pop()
  crumbs.push({ key: 'view:' + view, id: view, name })
  return crumbs
}

export function parentOfView(sections, id) {
  return menuEntries(sections).find(item => item.id === id)?.parentId ?? null
}

// Task-oriented primary areas are always visible. Only supplementary
// fiscal/register groups are collapsed by default for all workspace kinds.
export function defaultGroupOpen(id) {
  return id === 'financeMenu'
}
