#!/usr/bin/env node
// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

// Adds up one closed cashless event, exported from the administration API of StuStaPay, into the
// closings of docs/DAILY-SALES.md: one file per business day, totals only (docs/CASHLESS-EVENT.md).
//
//   node tools/cashless-closing.mjs event.json --store festival [--revision 2] [--time-zone America/Sao_Paulo] [--out folder]
import { readFileSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'
import { pathToFileURL } from 'node:url'

const FORMAT = 'librefinance.daily-sales.v1'
/** Names the external payment methods get in the closing; the wristband is not money received. */
export const METHODS = Object.freeze({ cash: 'Dinheiro', sumup: 'Cartão', sumup_online: 'Cartão online' })
/** Internal movements of cash between people and the vault: they change no total of the event. */
const IGNORED = new Set(['money_transfer', 'cashier_shift_start', 'cashier_shift_end'])

function refuse(message) {
  throw new Error(message)
}

/** An amount of the API, a decimal number, in cents. A value with more than two decimals is refused. */
export function cents(value) {
  if (typeof value !== 'number' || !Number.isFinite(value)) refuse('An amount is not a number.')
  const minor = Math.round(value * 100)
  // Sums of binary fractions, such as 0.1 + 0.2, miss the cent by far less than this.
  if (!Number.isSafeInteger(minor) || Math.abs(value * 100 - minor) > 1e-4) refuse('The amount ' + value + ' has more than two decimals.')
  return minor || 0
}

/** The day an order belongs to: a night that ends at 6:00 belongs to the day before. */
export function businessDay(bookedAt, dayEnd, timeZone) {
  const instant = new Date(bookedAt)
  const end = /^([01]\d|2[0-3]):([0-5]\d)/.exec(dayEnd || '00:00')
  // Without an offset the same text means different moments on different computers.
  if (Number.isNaN(instant.getTime()) || !/(Z|[+-]\d\d:?\d\d)$/.test(bookedAt) || !end) refuse('An order has no valid time.')
  const part = Object.fromEntries(new Intl.DateTimeFormat('en-CA', { timeZone, hourCycle: 'h23', year: 'numeric', month: '2-digit',
    day: '2-digit', hour: '2-digit', minute: '2-digit' }).formatToParts(instant).map(({ type, value }) => [type, value]))
  const day = new Date(Date.UTC(Number(part.year), Number(part.month) - 1, Number(part.day)))
  if (Number(part.hour) * 60 + Number(part.minute) < Number(end[1]) * 60 + Number(end[2])) day.setUTCDate(day.getUTCDate() - 1)
  return day.toISOString().slice(0, 10)
}

/**
 * @param {{event: object, tills: object[], orders: object[], moneyOverview: object}} source answers of the API
 * @param {{store: string, revision?: number, timeZone?: string, currency?: string}} options
 */
export function closings(source, { store, revision = 1, timeZone = 'America/Sao_Paulo', currency = 'BRL' }) {
  const { event, tills, orders, moneyOverview } = source ?? {}
  if (!event?.event || !Array.isArray(tills) || !Array.isArray(orders) || !moneyOverview) refuse('The file needs event, tills, orders and moneyOverview.')
  if (!/^[A-Za-z0-9][A-Za-z0-9._-]{0,39}$/.test(store || '')) refuse('Give the code of the store with --store.')
  if (!Number.isInteger(revision) || revision < 1) refuse('The revision is a whole number from 1.')
  if (event.event.currency_identifier !== currency) refuse('The event is in ' + event.event.currency_identifier + ', not in ' + currency + '.')
  if (cents(moneyOverview.total_cash_register_balance) !== 0 || tills.some(till => till.active_cash_register_id != null)) {
    refuse('The event is still open: a cash register has not been closed.')
  }
  const stalls = new Map(tills.map(till => [till.id, String(till.name)]))
  const days = new Map()
  const totals = { topUps: 0, refunds: 0, used: 0 }
  const seen = new Set()
  for (const order of orders) {
    // The same order in two pages of the export would count twice.
    if (seen.has(order.id)) refuse('The order ' + order.id + ' is in the file twice.')
    seen.add(order.id)
    if (IGNORED.has(order.order_type)) continue
    const date = businessDay(order.booked_at, event.event.daily_end_time, timeZone)
    if (!days.has(date)) days.set(date, { sales: new Map(), cancelled: 0, topUps: 0, refunds: 0, used: 0, difference: 0, payments: new Map() })
    const day = days.get(date)
    const amount = cents(order.total_price)
    const external = () => {
      const method = METHODS[order.payment_method] ?? refuse('The payment method ' + order.payment_method + ' is not known.')
      day.payments.set(method, (day.payments.get(method) ?? 0) + amount)
    }
    const sign = (valid, name) => { if (!valid) refuse('The ' + name + ' ' + order.id + ' has an amount with the wrong sign.') }
    switch (order.order_type) {
      case 'sale': {
        sign(amount >= 0, 'sale')
        const stall = stalls.get(order.till_id) ?? refuse('The sale ' + order.id + ' has a stall that is not in the file.')
        day.sales.set(stall, (day.sales.get(stall) ?? 0) + amount)
        if (order.payment_method === 'tag') { day.used += amount; totals.used += amount } else external()
        break
      }
      case 'cancel_sale':
        sign(amount <= 0, 'cancellation')
        if (order.payment_method !== 'tag') refuse('The cancellation ' + order.id + ' was not paid with a wristband.')
        day.cancelled -= amount
        day.used += amount
        totals.used += amount
        break
      case 'top_up':
        sign(amount >= 0, 'top-up')
        day.topUps += amount
        totals.topUps += amount
        external()
        break
      case 'pay_out':
        sign(amount <= 0, 'refund')
        day.refunds -= amount
        totals.refunds -= amount
        external()
        break
      case 'money_transfer_imbalance':
        day.difference += amount
        external()
        break
      default:
        refuse('Orders of type ' + order.order_type + ' are not supported yet.')
    }
  }
  const left = cents(moneyOverview.total_customer_account_balance)
  if (totals.topUps !== totals.used + totals.refunds + left) {
    refuse('The totals do not match: top-ups ' + totals.topUps + ', sales with wristband ' + totals.used + ', refunds ' + totals.refunds
      + ', balances left ' + left + ' (in cents). Refunds by bank transfer and tickets are not supported yet.')
  }
  const result = [...days].sort(([a], [b]) => a < b ? -1 : 1).map(([date, day]) => ({
    format: FORMAT, store, closingId: 'event-' + event.id + '-' + date, revision, businessDate: date, currency,
    grossSalesMinor: [...day.sales.values()].reduce((sum, value) => sum + value, 0), cancellationsMinor: day.cancelled,
    topUpsMinor: day.topUps, balanceRefundsMinor: day.refunds, paidWithBalanceMinor: day.used, cashDifferenceMinor: day.difference,
    payments: [...day.payments].filter(([, amountMinor]) => amountMinor !== 0).map(([method, amountMinor]) => ({ method, amountMinor })),
    categories: [...day.sales].filter(([, amountMinor]) => amountMinor !== 0).map(([category, amountMinor]) => ({ category, amountMinor })),
  }))
  return { closings: result, totals: { ...totals, left } }
}

function main(args) {
  const options = { out: '.' }
  const names = { '--store': 'store', '--revision': 'revision', '--time-zone': 'timeZone', '--currency': 'currency', '--out': 'out' }
  let file = ''
  for (let index = 0; index < args.length; index++) {
    if (Object.hasOwn(names, args[index])) options[names[args[index]]] = args[++index]
    else if (!file && !args[index].startsWith('--')) file = args[index]
    else refuse('Unknown option ' + args[index] + '.')
  }
  if (!file) refuse('Give the exported file of the event.')
  if (options.revision !== undefined) options.revision = Number(options.revision)
  const { closings: list, totals } = closings(JSON.parse(readFileSync(file, 'utf8')), options)
  for (const closing of list) {
    const path = join(options.out, closing.closingId + '-r' + closing.revision + '.json')
    // Never over an earlier file: it may already have been sent.
    writeFileSync(path, JSON.stringify(closing, null, 2) + '\n', { flag: 'wx' })
    console.log(path)
  }
  const show = minor => (minor / 100).toFixed(2)
  console.log('Top-ups ' + show(totals.topUps) + ' = sales with wristband ' + show(totals.used) + ' + refunds ' + show(totals.refunds)
    + ' + balances left ' + show(totals.left))
  console.log('The card fee is not in the export. Enter it when the deposit reaches the bank.')
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  try {
    main(process.argv.slice(2))
  } catch (error) {
    console.error(error.message)
    process.exitCode = 1
  }
}
