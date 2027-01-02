// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
// Quantities of a sales order; no browser globals.

/** What is left of each line for a delivery or an invoice, ready for the form. */
export const partsForm = (lines, done) => lines.map(line => ({ lineId: line.id, description: line.description, left: Math.max(0, line.quantity - line[done]),
  quantity: String(Math.max(0, line.quantity - line[done])) }))

/** The parts to send: whole quantities above zero. Returns null when something is not a quantity or nothing was asked. */
export function partsPayload(rows) {
  if (rows.some(row => !/^\d{1,7}$/.test(String(row.quantity).trim() || '0'))) return null
  const parts = rows.map(row => ({ lineId: row.lineId, quantity: Number(String(row.quantity).trim() || 0) })).filter(part => part.quantity > 0)
  return parts.length ? parts : null
}

export const exceeds = rows => rows.some(row => Number(row.quantity) > row.left)
