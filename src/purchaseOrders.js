// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import { t } from '@nextcloud/l10n'

/** A key per attempt: sending it again after a lost answer records nothing new. */
export function purchaseRequestKey() {
  const bytes = globalThis.crypto.getRandomValues(new Uint8Array(16))
  return 'purchase:' + Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('')
}

/** Whole units as people type them; null when it is not one. */
export function wholeQuantity(text) {
  const value = /^\d{1,7}$/.test(String(text ?? '').trim()) ? Number(text) : 0
  return value >= 1 && value <= 1000000 ? value : null
}

/** What is proposed: what is left to receive; to bill, what arrived and was not billed, or what is left when nothing arrived. */
export function proposed(line, kind) {
  if (kind === 'receipt') return Math.max(line.quantity - line.received, 0)
  return Math.max((line.received > 0 ? line.received : line.quantity) - line.billed, 0)
}

/** More units than ordered or a higher price: the person has to decide it. */
export function exceeds(line, kind, quantity, unitPriceMinor = line.unitPriceMinor) {
  return (kind === 'receipt' ? line.received : line.billed) + quantity > line.quantity || unitPriceMinor > line.unitPriceMinor
}

/** The buttons an order offers; the server decides who may use them. */
export function orderActions(order) {
  return { draft: ['request', 'edit', 'cancel'], pending: ['approve', 'reject', 'edit', 'cancel'],
    approved: ['receive', 'bill', 'edit', 'close', 'cancel'], closed: ['reopen'], cancelled: [] }[order.status]
    .filter(action => action !== 'cancel' || (order.received === 'none' && order.billed === 'none'))
}

export const statusNames = () => ({
  draft: t('librefinance', 'Draft order'), pending: t('librefinance', 'Waiting for approval'), approved: t('librefinance', 'Approved order'),
  closed: t('librefinance', 'Closed order'), cancelled: t('librefinance', 'Cancelled order'),
})
export const progressNames = () => ({ none: t('librefinance', 'Nothing yet'), part: t('librefinance', 'In part'), all: t('librefinance', 'In full') })
export const eventNames = () => ({
  created: t('librefinance', 'Order created'), changed: t('librefinance', 'Order changed'), requested: t('librefinance', 'Approval requested'),
  approved: t('librefinance', 'Order approved'), rejected: t('librefinance', 'Approval refused'), closed: t('librefinance', 'Order closed'),
  reopened: t('librefinance', 'Order reopened'), cancelled: t('librefinance', 'Order cancelled'), received: t('librefinance', 'Receipt recorded'),
  receipt_undone: t('librefinance', 'Receipt undone'), billed: t('librefinance', 'Draft bill created'),
})
