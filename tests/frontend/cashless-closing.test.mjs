// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { execFileSync, spawnSync } from 'node:child_process'
import { mkdtempSync, readFileSync, readdirSync, rmSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { businessDay, cents, closings } from '../../tools/cashless-closing.mjs'

const example = new URL('../../docs/examples/cashless-event.json', import.meta.url)
const source = () => JSON.parse(readFileSync(example, 'utf8'))
const options = { store: 'festival' }

test('the synthetic event becomes one day with the totals of the study', () => {
  const { closings: list, totals } = closings(source(), options)
  assert.deepEqual(list, [{ format: 'librefinance.daily-sales.v1', store: 'festival', closingId: 'event-42-2026-12-12', revision: 1,
    businessDate: '2026-12-12', currency: 'BRL', grossSalesMinor: 30000, cancellationsMinor: 1200, topUpsMinor: 40000,
    balanceRefundsMinor: 8200, paidWithBalanceMinor: 28800, cashDifferenceMinor: 0,
    payments: [{ method: 'Dinheiro', amountMinor: 21800 }, { method: 'Cartão', amountMinor: 10000 }],
    categories: [{ category: 'Barraca 1', amountMinor: 30000 }] }])
  // The same file the integration suite sends to LibreFinance.
  assert.deepEqual(JSON.parse(readFileSync(new URL('../../docs/examples/cashless-closing.json', import.meta.url), 'utf8')), list[0])
  assert.deepEqual(totals, { topUps: 40000, used: 28800, refunds: 8200, left: 3000 })
})

test('the main participant leaves the revenue of the sales and nothing to return', () => {
  const event = source()
  event.orders = event.orders.filter(order => order.customer_account_id === 501)
  event.moneyOverview.total_customer_account_balance = 0
  const [day] = closings(event, options).closings
  assert.equal(day.grossSalesMinor - day.cancellationsMinor, 6500)
  assert.equal(day.topUpsMinor - day.balanceRefundsMinor - day.paidWithBalanceMinor, 0)
})

test('no wristband, account, cashier or order number leaves the converter', () => {
  const text = JSON.stringify(closings(source(), options).closings)
  for (const order of source().orders) {
    for (const value of [order.uuid, order.customer_tag_uid_hex, order.customer_tag_uid, order.customer_tag_id, order.customer_account_id]) {
      if (value !== null) assert.ok(!text.includes(String(value)), String(value))
    }
  }
})

test('what the converter does not understand stops it', () => {
  const broken = (change, message) => {
    const event = source()
    change(event)
    assert.throws(() => closings(event, options), message)
  }
  broken(event => { event.orders[1].order_type = 'ticket' }, /type ticket/)
  broken(event => { event.orders[1].payment_method = 'voucher' }, /payment method voucher/)
  broken(event => { event.orders[1].total_price = 80.005 }, /two decimals/)
  broken(event => { event.orders[1].total_price = -80 }, /wrong sign/)
  broken(event => { event.orders[1].total_price = '80.00' }, /not a number/)
  broken(event => { event.orders.push(event.orders[1]) }, /twice/)
  broken(event => { event.orders.pop(); event.orders.splice(1, 1) }, /totals do not match/)
  broken(event => { event.orders[11].till_id = 99 }, /stall/)
  broken(event => { event.orders[1].booked_at = '2026-12-12T21:00:00' }, /valid time/)
  broken(event => { event.moneyOverview.total_cash_register_balance = 5 }, /still open/)
  broken(event => { event.tills[1].active_cash_register_id = 3 }, /still open/)
  broken(event => { event.event.event.currency_identifier = 'EUR' }, /EUR/)
  assert.throws(() => closings({}, options), /needs event/)
  assert.throws(() => closings(source(), {}), /--store/)
})

test('a cash shortage lowers the cash received and is shown apart', () => {
  const event = source()
  event.orders.find(order => order.order_type === 'money_transfer_imbalance').total_price = -5
  const [day] = closings(event, options).closings
  assert.equal(day.cashDifferenceMinor, -500)
  assert.equal(day.payments[0].amountMinor, 21300)
})

test('the night belongs to the day it started, in the time zone of the event', () => {
  assert.equal(businessDay('2026-12-13T08:59:00Z', '06:00:00', 'America/Sao_Paulo'), '2026-12-12')
  assert.equal(businessDay('2026-12-13T09:00:00Z', '06:00:00', 'America/Sao_Paulo'), '2026-12-13')
  assert.equal(businessDay('2027-01-01T02:00:00Z', null, 'America/Sao_Paulo'), '2026-12-31')
  assert.equal(cents(0.1 + 0.2), 30)
  assert.equal(cents(-15), -1500)
})

test('the command writes one file per day and never replaces one', () => {
  const folder = mkdtempSync(join(tmpdir(), 'lf-cashless-'))
  try {
    const args = [fileURLToPath(new URL('../../tools/cashless-closing.mjs', import.meta.url)), fileURLToPath(example), '--store', 'festival', '--out', folder]
    assert.match(execFileSync(process.execPath, args, { encoding: 'utf8' }), /Top-ups 400\.00 = sales with wristband 288\.00 \+ refunds 82\.00 \+ balances left 30\.00/)
    assert.equal(spawnSync(process.execPath, args).status, 1)
    execFileSync(process.execPath, [...args, '--revision', '2'])
    assert.deepEqual(readdirSync(folder).sort(), ['event-42-2026-12-12-r1.json', 'event-42-2026-12-12-r2.json'])
  } finally {
    rmSync(folder, { recursive: true })
  }
})
