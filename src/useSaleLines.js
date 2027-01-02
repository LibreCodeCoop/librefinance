// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
// What the items of a quote or an order need besides the editor: taxes, catalogue and money in the workspace currency.
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import { formatContextMoney, formatMinorUnits, parseContextMoney, parseMinorUnits, resolveMoneyContext } from './money.js'
import { addCatalogLine, emptyQuoteLine, quoteFormLines, quoteLine } from './quotes.js'
import { buildInvoiceLinePayload, financeApi } from './services/api.js'

/** form is the ref of the open form, null while closed. */
export function useSaleLines(form) {
  const { activeId, space, items, amountInput } = inject('lfWorkspace')
  const taxes = ref([])
  const taxNext = ref(null)
  let alive = true
  onBeforeUnmount(() => { alive = false })
  const precision = () => {
    const context = resolveMoneyContext(space.value)
    if (!context) throw new Error(t('librefinance', 'Amount outside the permitted limits.'))
    return context.precision
  }
  const parsePrice = price => parseContextMoney(price, space.value, [], { allowZero: true })
  const parseDiscount = value => String(value ?? '').trim() === '' ? 0 : parseMinorUnits(value, precision())
  const label = rule => rule.label + ' (' + (rule.rate_bps / 100).toLocaleString() + '%)'
  const rules = computed(() => {
    const known = taxes.value.map(rule => ({ value: rule.id, label: label(rule) }))
    const ids = new Set(known.map(option => Number(option.value)))
    // A stored rule beyond the loaded page stays selectable.
    for (const id of (form.value?.lines || []).flatMap(line => [line.taxRuleId, ...line.taxRuleIds])) {
      if (Number(id) > 0 && !ids.has(Number(id))) { ids.add(Number(id)); known.push({ value: Number(id), label: t('librefinance', 'Tax') + ' #' + id }) }
    }
    return known
  })
  async function loadTaxes(more = false) {
    const id = Number(activeId.value)
    if (!id) return
    try {
      const data = await financeApi('librefinance_invoicing', id, '/tax-rules' + (more ? '?afterId=' + Number(taxNext.value) : ''))
      if (!alive || id !== Number(activeId.value)) return
      taxes.value = more ? [...taxes.value, ...data.rules] : data.rules
      taxNext.value = data.nextAfterId
    } catch { /* documents without tax still work */ }
  }
  watch(activeId, () => { taxes.value = []; loadTaxes() }, { immediate: true })

  return {
    rules, taxNext, loadTaxes, parsePrice, parseDiscount,
    money: minor => formatContextMoney(Number(minor), space.value),
    taxOptions: computed(() => [{ value: 0, label: t('librefinance', 'No tax') }, ...rules.value]),
    catalog: computed(() => [{ value: 0, label: t('librefinance', 'Add a registered product or service') },
      ...items.value.filter(item => item.active).map(item => ({ value: item.id, label: item.name }))]),
    addItem: id => {
      const item = items.value.find(entry => entry.id === id)
      if (item) form.value.lines = addCatalogLine(form.value.lines, item, amountInput)
    },
    addLine: () => form.value.lines.push(emptyQuoteLine()),
    formLines: lines => quoteFormLines(lines, { amountInput, discountInput: minor => formatMinorUnits(minor, precision()) }),
    payload: () => form.value.lines.map(line => quoteLine(buildInvoiceLinePayload(line, { parsePrice, parseDiscount }))),
  }
}
