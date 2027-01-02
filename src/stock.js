// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { t } from '@nextcloud/l10n'

/** A key per attempt: sending it again after a lost answer records nothing new. */
export function stockRequestKey() {
  const bytes = globalThis.crypto.getRandomValues(new Uint8Array(16))
  return 'stock:' + Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('')
}

/** What a person types ("1,5" or "1.5") as the exact text of the API; null when it is not a quantity. */
export function parseQuantity(text, decimals) {
  const match = /^(\d{1,9})(?:[.,](\d{1,3}))?$/.exec(String(text).trim())
  if (!match) return null
  const fraction = (match[2] ?? '').replace(/0+$/, '')
  if (fraction.length > decimals) return null
  return String(Number(match[1])) + (fraction ? '.' + fraction : '')
}

/** Exact text of the API with the decimal separator of the person, digits untouched. */
export function formatQuantity(quantity, locale = undefined) {
  if (quantity === null || quantity === undefined) return ''
  const separator = new Intl.NumberFormat(locale ?? document.documentElement.lang ?? undefined)
    .formatToParts(1.5).find(part => part.type === 'decimal')?.value ?? '.'
  return String(quantity).replace('.', separator)
}

// The choices of the form. An adjustment has two directions; the API has one kind with a sign.
export const movementKinds = () => ({
  in: { label: t('librefinance', 'Stock in'), kind: 'in', sign: '', reasons: ['purchase', 'customer_return', 'production', 'other'] },
  out: { label: t('librefinance', 'Stock out'), kind: 'out', sign: '', reasons: ['sale', 'supplier_return', 'use', 'other'] },
  more: { label: t('librefinance', 'Adjustment: more than recorded'), kind: 'adjustment', sign: '', reasons: ['count', 'found', 'other'], manager: true },
  less: { label: t('librefinance', 'Adjustment: less than recorded'), kind: 'adjustment', sign: '-', reasons: ['count', 'loss', 'other'], manager: true },
  opening: { label: t('librefinance', 'Opening quantity'), kind: 'opening', sign: '', reasons: ['opening'], manager: true },
})
export const kindNames = () => ({
  in: t('librefinance', 'Stock in'), out: t('librefinance', 'Stock out'), adjustment: t('librefinance', 'Adjustment'),
  opening: t('librefinance', 'Opening quantity'), correction: t('librefinance', 'Correction'),
})
export const reasonNames = () => ({
  purchase: t('librefinance', 'Purchase'), customer_return: t('librefinance', 'Customer return'), production: t('librefinance', 'Production'),
  sale: t('librefinance', 'Sale'), supplier_return: t('librefinance', 'Return to supplier'), use: t('librefinance', 'Own use'),
  count: t('librefinance', 'Stock count'), loss: t('librefinance', 'Loss or damage'), found: t('librefinance', 'Found'),
  opening: t('librefinance', 'Opening quantity'), correction: t('librefinance', 'Correction'), other: t('librefinance', 'Other'),
})
