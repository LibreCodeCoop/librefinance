// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
// Display labels of the cooperative production module's stable codes. Unknown
// codes are shown as the code itself (they come from a closed server vocabulary).

import { t } from '@nextcloud/l10n'

const statuses = {
  calculated: () => t('librefinance', 'Calculated'),
  blocked: () => t('librefinance', 'Blocked'),
  approved: () => t('librefinance', 'Approved'),
  superseded: () => t('librefinance', 'Superseded'),
  pending: () => t('librefinance', 'Pending'),
  published: () => t('librefinance', 'Published'),
  voided: () => t('librefinance', 'Voided'),
}
const indicators = {
  total_receipts: () => t('librefinance', 'Total receipts (T)'),
  total_fixed_receipts: () => t('librefinance', 'Receipts with fixed discount (F)'),
  total_variable_receipts: () => t('librefinance', 'Variable receipts (M)'),
  total_fixed_discount: () => t('librefinance', 'Total fixed discount'),
  fixed_customers_surplus: () => t('librefinance', 'Surplus of fixed-discount customers'),
  customer_costs: () => t('librefinance', 'Customer costs (C)'),
  variable_base_after_costs: () => t('librefinance', 'Variable base after costs (A)'),
  internal_expenses: () => t('librefinance', 'Internal expenses (D)'),
  minimum_fee: () => t('librefinance', 'Minimum fee'),
  maximum_fee: () => t('librefinance', 'Maximum fee'),
  safety_value: () => t('librefinance', 'Safety value'),
  administrative_fee: () => t('librefinance', 'Administrative fee'),
  production_base: () => t('librefinance', 'Production base'),
  reserve: () => t('librefinance', 'Management reserve'),
  month_surplus: () => t('librefinance', 'Month surplus'),
  surplus_invoices: () => t('librefinance', 'Surplus invoices'),
  underwork_retained: () => t('librefinance', 'Retained by underwork'),
  distributed_total: () => t('librefinance', 'Distributed total'),
  capital_total: () => t('librefinance', 'Capital total'),
  reference_percent: () => t('librefinance', 'Reference percent'),
  effective_percent: () => t('librefinance', 'Effective percent'),
  worked_seconds: () => t('librefinance', 'Worked hours'),
  member_count: () => t('librefinance', 'Members with hours'),
  business_days: () => t('librefinance', 'Business days'),
  possible_hours: () => t('librefinance', 'Possible hours'),
  imported_production: () => t('librefinance', 'Imported production'),
  imported_discounts: () => t('librefinance', 'Imported discounts'),
  imported_net: () => t('librefinance', 'Imported net'),
  imported_transfer: () => t('librefinance', 'Imported transfer'),
  imported_shifts: () => t('librefinance', 'Imported shifts'),
}
const lineKinds = {
  receipt: () => t('librefinance', 'Customer receipts'),
  general_income: () => t('librefinance', 'General income'),
  customer_cost: () => t('librefinance', 'Customer costs'),
  internal_expense: () => t('librefinance', 'Internal expenses'),
  surplus: () => t('librefinance', 'Surplus invoices'),
  work: () => t('librefinance', 'Worked hours'),
  excluded: () => t('librefinance', 'Excluded entries'),
  work_excluded: () => t('librefinance', 'Hours not counted'),
}
const reasons = {
  no_countable_income: () => t('librefinance', 'customer without receipt in the revenue month'),
  unpaid: () => t('librefinance', 'unpaid'),
  draft: () => t('librefinance', 'draft'),
  cancelled: () => t('librefinance', 'cancelled'),
  ignore: () => t('librefinance', 'ignored by override'),
  ignored: () => t('librefinance', 'ignored by override'),
  capital: () => t('librefinance', 'capital'),
  archived: () => t('librefinance', 'archived'),
  reversed: () => t('librefinance', 'reversed'),
  refund: () => t('librefinance', 'refund'),
  income_outflow: () => t('librefinance', 'outflow on an income category'),
  not_classified: () => t('librefinance', 'category without a production role'),
  uncategorized: () => t('librefinance', 'without category'),
  surplus_by_document: () => t('librefinance', 'surplus counted by its document'),
  already_appropriated: () => t('librefinance', 'already distributed in another competence'),
}
export const memberFields = () => ({
  productionCents: t('librefinance', 'Production'),
  surplusCents: t('librefinance', 'Surplus share'),
  frraCents: t('librefinance', 'FRRA'),
  allowanceCents: t('librefinance', 'Allowance'),
  grossCents: t('librefinance', 'Gross'),
  taxableCents: t('librefinance', 'Taxable gross'),
  inssCents: t('librefinance', 'INSS'),
  irpfBaseCents: t('librefinance', 'IRPF base'),
  irpfCents: t('librefinance', 'IRPF'),
  otherDiscountsCents: t('librefinance', 'Other discounts'),
  capitalCents: t('librefinance', 'Capital (quota)'),
  discountsCents: t('librefinance', 'Discounts'),
  netCents: t('librefinance', 'Net'),
  transferCents: t('librefinance', 'Transfer'),
})
// Formula keys of the member statement (memberFormulas) by statement field.
export const memberFormulaKeys = {
  productionCents: 'production', frraCents: 'frra', allowanceCents: 'allowance', grossCents: 'gross',
  inssCents: 'inss', irpfCents: 'irpf', otherDiscountsCents: 'other_discounts', capitalCents: 'capital',
  netCents: 'net', discountsCents: 'discounts', transferCents: 'transfer',
}
const pick = (map, code) => (Object.hasOwn(map, code) ? map[code]() : String(code ?? ''))
export const statusLabel = code => pick(statuses, code)
export const indicatorLabel = code => pick(indicators, code)
export const lineKindLabel = code => pick(lineKinds, code)
export const reasonLabel = code => pick(reasons, code)
export function statusClass(code) {
  if (['approved', 'published'].includes(code)) return 'lf-state lf-state-good'
  if (['blocked', 'voided'].includes(code)) return 'lf-state lf-state-warning'
  return 'lf-state'
}

/** Indicator value by unit: exact cents as money, seconds as h:mm. */
export function indicatorValue(indicator, money, formatSeconds) {
  const value = String(indicator?.value ?? '')
  if (indicator?.unit === 'cents' && /^-?[0-9]+$/.test(value)) return money(Number(value))
  if (indicator?.unit === 'seconds' && /^-?[0-9]+$/.test(value)) return formatSeconds(Number(value))
  if (indicator?.unit === 'percent') return value + ' %'
  return value
}
