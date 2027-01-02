/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Gives each payment of a list its idempotency key: the same bill, amount, accounts and date
 * always get the same key, and any change gets a new one.
 */
export function paymentKeys(random = () => globalThis.crypto.randomUUID()) {
  const keys = new Map()
  return (row, bankAccountId, paidOn) => {
    const payment = [row.obligationId, row.amountMinor, row.counterAccountId, bankAccountId, paidOn].join(':')
    if (!keys.has(payment)) keys.set(payment, 'several:' + random())
    return keys.get(payment)
  }
}
