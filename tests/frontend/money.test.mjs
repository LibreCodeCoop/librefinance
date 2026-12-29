// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

import test from 'node:test'
import assert from 'node:assert/strict'
import { t } from '@nextcloud/l10n'
import { formatLedgerMoney, journalDebitTotal, ledgerLocale, toMinorUnits } from '../../src/money.js'

test('exact conversion of common Brazilian amounts', () => {
  assert.equal(toMinorUnits('0,01'), 1)
  assert.equal(toMinorUnits('123,45'), 12345)
  assert.equal(toMinorUnits('1000.99'), 100099)
  assert.equal(toMinorUnits('5'), 500)
  assert.equal(toMinorUnits('7.2'), 720)
})

test('never guesses separators or rounds malformed money', () => {
  for (const sample of ['', ' ', '1.999', '1.234,56', '12,345', '-1', '1e8', 'NaN', 'R$ 5', '0']) {
    assert.throws(() => toMinorUnits(sample), Error, sample)
  }
})

test('rejects values larger than the core ledger maximum', () => {
  assert.throws(() => toMinorUnits('90000000000.01'), Error)
})

test('parses opt-in precisions from decimal digits', () => {
  assert.equal(toMinorUnits(' 1234 ', 0), 1234)
  assert.equal(toMinorUnits('7,2', 1), 72)
  assert.equal(toMinorUnits('7.2', 2), 720)
  assert.equal(toMinorUnits('7.2', 3), 7200)
  assert.equal(toMinorUnits('0,001', 3), 1)
  assert.equal(toMinorUnits('12.345', 3), 12345)
})

test('rejects invalid amounts with the existing translated errors', () => {
  const limitsError = { message: t('librefinance', 'Amount outside the permitted limits.') }
  assert.throws(() => toMinorUnits('1.234'), {
    message: t('librefinance', 'Enter a valid amount with up to two decimal places.'),
  })
  assert.throws(() => toMinorUnits('0'), limitsError)
  assert.throws(() => toMinorUnits('1.0', 0), limitsError)
  assert.throws(() => toMinorUnits('1.20', 1), limitsError)
  for (const sample of ['', '1.234,567', '1,234.567', '1 234', '1e3', '-1', '+1', '.1', '1.', '0.000', '1.2340']) {
    assert.throws(() => toMinorUnits(sample, 3), limitsError, sample)
  }
})

test('enforces the same minor-unit limit at each precision', () => {
  const limitsError = { message: t('librefinance', 'Amount outside the permitted limits.') }
  for (const [precision, maximum, overflow] of [
    [0, '9000000000000', '9000000000001'],
    [1, '900000000000.0', '900000000000.1'],
    [2, '90000000000.00', '90000000000.01'],
    [3, '9000000000.000', '9000000000.001'],
  ]) {
    assert.equal(toMinorUnits(maximum, precision), 9000000000000)
    assert.throws(() => toMinorUnits(overflow, precision), limitsError)
  }
  assert.equal(toMinorUnits('8999999999.999', 3), 8999999999999)
})

test('both helpers reject invalid precisions', () => {
  const limitsError = { message: t('librefinance', 'Amount outside the permitted limits.') }
  for (const precision of [-1, 4, 1.5, NaN, Infinity, '2', null]) {
    assert.throws(() => toMinorUnits('1', precision), limitsError, String(precision))
    assert.throws(() => formatLedgerMoney(1, 'BRL', 'en_US', precision), limitsError, String(precision))
  }
})


test('platform locale changes only presentation, not currency or minor units', () => {
  const amount = toMinorUnits('1234.56')
  assert.equal(amount, 123456)
  assert.equal(ledgerLocale('pt_BR'), 'pt-BR')
  assert.equal(ledgerLocale('en_US'), 'en-US')
  assert.equal(ledgerLocale('invalid_locale_!'), 'pt-BR')
  assert.equal(formatLedgerMoney(amount, 'BRL', 'pt_BR'), 'R$\u00a01.234,56')
  assert.equal(formatLedgerMoney(amount, 'BRL', 'en_US'), 'R$1,234.56')
  assert.equal(formatLedgerMoney(-1, 'BRL', 'en_US'), '-R$0.01')
  assert.equal(toMinorUnits('1234.56'), amount)
})

test('display precision is fixed by the argument independently of currency and locale', () => {
  assert.equal(formatLedgerMoney(1234, 'JPY', 'en_US', 0), '¥1,234')
  assert.equal(formatLedgerMoney(1234, 'JPY', 'en_US'), '¥12.34')
  assert.equal(formatLedgerMoney(1234, 'BRL', 'en_US', 1), 'R$123.4')
  assert.equal(formatLedgerMoney(-1234567, 'KWD', 'en_US', 3), '-KWD\u00a01,234.567')
  assert.equal(formatLedgerMoney(-1234567, 'KWD', 'pt_BR', 3), '-KWD\u00a01.234,567')
  assert.equal(formatLedgerMoney(1000, 'KWD', 'en_US', 3), 'KWD\u00a01.000')
  assert.equal(formatLedgerMoney(0, 'KWD', 'en_US', 3), 'KWD\u00a00.000')
})

test('displays signed amounts near the ledger limit at the chosen precision', () => {
  assert.equal(formatLedgerMoney(-9000000000000, 'JPY', 'en_US', 0), '-¥9,000,000,000,000')
  assert.equal(formatLedgerMoney('8999999999999', 'BRL', 'en_US'), 'R$89,999,999,999.99')
  assert.equal(formatLedgerMoney(-8999999999999, 'KWD', 'en_US', 3), '-KWD\u00a08,999,999,999.999')
})

test('workspace currency metadata controls exact parsing and signed display', async () => {
  const { resolveMoneyContext, parseContextMoney, formatContextMoney, formatContextInput } = await import('../../src/money.js')
  const jpy = { currency: 'JPY', currencyPrecision: 0, currencyMetadataVersion: 1 }
  const kwd = { currency: 'KWD', currencyPrecision: 3, currencyMetadataVersion: 1 }
  const brl = { currency: 'BRL', currencyPrecision: 2, currencyMetadataVersion: 1 }
  assert.deepEqual(resolveMoneyContext(jpy), { currency: 'JPY', precision: 0 })
  assert.deepEqual(resolveMoneyContext(kwd), { currency: 'KWD', precision: 3 })
  assert.equal(parseContextMoney('1000', jpy), 1000)
  assert.equal(parseContextMoney('1,001', kwd), 1001)
  assert.equal(parseContextMoney('12,34', brl), 1234)
  assert.equal(parseContextMoney('12,34', { currency: 'BRL' }), 1234)
  assert.equal(formatContextMoney(-1234, jpy, undefined, 'en_US'), '-¥1,234')
  assert.equal(formatContextMoney(-1234, kwd, undefined, 'en_US'), '-KWD\u00a01.234')
  assert.equal(formatContextMoney(1234, brl, undefined, 'pt_BR'), 'R$\u00a012,34')
  assert.equal(formatContextInput(1234, jpy, undefined, 'pt_BR'), '1234')
  assert.equal(formatContextInput(1234, kwd, undefined, 'pt_BR'), '1,234')
  assert.equal(formatContextInput(1234, kwd, undefined, 'en_US'), '1.234')
  assert.equal(formatContextInput(0, brl, undefined, 'pt_BR'), '0,00')
  assert.equal(parseContextMoney('1.001', kwd, [{ currency: 'KWD' }]), 1001)
  assert.equal(parseContextMoney('0,000', kwd, [], { allowZero: true }), 0)
  assert.equal(parseContextMoney('0', jpy, [], { allowZero: true }), 0)
  assert.equal(parseContextMoney('0', brl, [], { allowZero: true }), 0)
  assert.equal(parseContextMoney('0,00', brl, [], { allowZero: true }), 0)
  assert.equal(parseContextMoney('100', brl, [], { allowZero: true }), 10000)
  assert.throws(() => parseContextMoney('-1', brl, [], { allowZero: true }), Error)
  assert.throws(() => parseContextMoney('abc', brl, [], { allowZero: true }), Error)
  assert.throws(() => parseContextMoney('0', brl), Error)
  assert.throws(() => parseContextMoney('0', jpy), Error)
  assert.throws(() => parseContextMoney('1.2', jpy), Error)
  assert.throws(() => parseContextMoney('9000000000.001', kwd), Error)
  assert.throws(() => parseContextMoney('1', kwd, [jpy]), Error)
  assert.throws(() => parseContextMoney('1', kwd, [{ ...kwd, currencyPrecision: 2 }]), Error)
  assert.equal(formatContextMoney(1234, kwd, jpy, 'en_US'), '¥1,234')
})

test('missing or contradictory non-BRL metadata never guesses scale or permits a submission', async () => {
  const { resolveMoneyContext, parseContextMoney, formatContextMoney, formatContextInput } = await import('../../src/money.js')
  for (const workspace of [
    null, {}, { currency: 'JPY' }, { currency: 'KWD', currencyPrecision: 3 },
    { currency: 'XXX', currencyPrecision: null, currencyMetadataVersion: 1 },
    { currency: 'JPY', currencyPrecision: 0, currencyMetadataVersion: 0 },
    { currency: 'BRL', currencyPrecision: null, currencyMetadataVersion: 1 },
    { currency: 'BRL', currencyPrecision: 3, currencyMetadataVersion: 1 },
    { currency: 'JPY', currencyPrecision: '0', currencyMetadataVersion: 1 },
  ]) {
    assert.equal(resolveMoneyContext(workspace), null, JSON.stringify(workspace))
    assert.throws(() => parseContextMoney('1', workspace), Error)
    assert.throws(() => parseContextMoney('0', workspace, [], { allowZero: true }), Error)
    assert.equal(formatContextInput(1234, workspace), '')
    assert.equal(formatContextMoney(1234, workspace), t('librefinance', 'Unavailable'))
  }
  const brl = { currency: 'BRL' }
  assert.equal(resolveMoneyContext(brl, { currency: 'JPY' }), null)
  assert.throws(() => parseContextMoney('12.34', brl, [{ currency: 'JPY' }]), Error)
  assert.equal(resolveMoneyContext(brl, { currency: 'BRL', currencyPrecision: null, currencyMetadataVersion: 1 }), null)
})

test('aggregate money displays every safe-integer minor unit without floating-point rounding', async () => {
  const { formatContextMoney } = await import('../../src/money.js')
  const brl = { currency: 'BRL', currencyPrecision: 2, currencyMetadataVersion: 1 }
  const kwd = { currency: 'KWD', currencyPrecision: 3, currencyMetadataVersion: 1 }
  const jpy = { currency: 'JPY', currencyPrecision: 0, currencyMetadataVersion: 1 }
  const n = Number.MAX_SAFE_INTEGER
  assert.equal(formatContextMoney(n, brl, undefined, 'en_US'), 'R$90,071,992,547,409.91')
  assert.equal(formatContextMoney(-n, brl, undefined, 'pt_BR'), '-R$\u00a090.071.992.547.409,91')
  assert.equal(formatContextMoney(n, kwd, undefined, 'en_US'), 'KWD\u00a09,007,199,254,740.991')
  assert.equal(formatContextMoney(-n, jpy, undefined, 'en_US'), '-¥9,007,199,254,740,991')
  assert.equal(formatContextMoney(-1, kwd, undefined, 'en_US'), '-KWD\u00a00.001')
  assert.equal(formatContextMoney(n + 1, brl), t('librefinance', 'Unavailable'))
  assert.equal(formatContextMoney('9007199254740992', brl), t('librefinance', 'Unavailable'))
})

test('unsupported metadata versions cannot authorize a guessed precision', async () => {
  const { resolveMoneyContext, parseContextMoney, formatContextMoney } = await import('../../src/money.js')
  const current = { currency: 'JPY', currencyPrecision: 0, currencyMetadataVersion: 1 }
  const unknown = { ...current, currencyMetadataVersion: 2 }
  assert.deepEqual(resolveMoneyContext(current), { currency: 'JPY', precision: 0 })
  assert.equal(resolveMoneyContext(unknown), null)
  assert.throws(() => parseContextMoney('123', unknown), Error)
  assert.throws(() => parseContextMoney('123', current, [unknown]), Error)
  assert.equal(formatContextMoney(123, current, unknown), t('librefinance', 'Unavailable'))
})

test('settlement and stale records keep the active workspace scale or are refused', async () => {
  const { parseContextMoney, formatContextMoney, formatContextInput } = await import('../../src/money.js')
  const brl = { currency: 'BRL', currencyPrecision: 2, currencyMetadataVersion: 1 }
  const kwd = { currency: 'KWD', currencyPrecision: 3, currencyMetadataVersion: 1 }
  const jpy = { currency: 'JPY', currencyPrecision: 0, currencyMetadataVersion: 1 }
  // BRL entry stays exact whether decimal text uses a comma or a point.
  assert.equal(parseContextMoney('12,34', brl, [{ ...brl }, null]), 1234)
  assert.equal(parseContextMoney('12.34', brl, [{ currency: 'BRL' }]), 1234)
  // A record carrying a stale currency or scale never settles in another workspace.
  assert.throws(() => parseContextMoney('12,34', brl, [jpy]), Error)
  assert.throws(() => parseContextMoney('1', jpy, [brl]), Error)
  assert.throws(() => parseContextMoney('1', kwd, [{ currency: 'JPY' }]), Error)
  assert.throws(() => parseContextMoney('1', jpy, [{ currency: 'BRL' }]), Error)
  // Records without their own metadata inherit only the same currency's scale.
  assert.equal(parseContextMoney('1,234', kwd, [{ currency: 'KWD' }, {}]), 1234)
  // Editable text round-trips through parsing at each scale.
  for (const [workspace, minor] of [[brl, 1234], [kwd, 1234], [jpy, 1234]]) {
    assert.equal(parseContextMoney(formatContextInput(minor, workspace, undefined, 'pt_BR'), workspace), minor)
    assert.equal(parseContextMoney(formatContextInput(minor, workspace, undefined, 'en_US'), workspace), minor)
  }
  assert.equal(formatContextMoney(-1234, jpy, { currency: 'JPY' }, 'en_US'), '-¥1,234')
  assert.equal(formatContextMoney(-1234, jpy, { currency: 'KWD' }, 'en_US'), t('librefinance', 'Unavailable'))
})

test('journal display uses all balanced functional legs regardless of order', () => {
  const legs = amounts => amounts.map(amountMinor => ({ amountMinor }))
  assert.equal(journalDebitTotal(legs([10000, 2000, -12000])), 12000)
  assert.equal(journalDebitTotal(legs([-12000, 2000, 10000])), 12000)
  assert.equal(journalDebitTotal(legs([-1234, 1234])), 1234)
  assert.equal(journalDebitTotal(legs([500, -300, -200])), 500)
  assert.equal(journalDebitTotal(legs([9000000000000, 9000000000000, -9000000000000, -9000000000000])), 18000000000000)
  for (const sample of [null, [], legs([1, -2]), legs([0, 0]), legs([1.5, -1.5]),
    legs([Number.MAX_SAFE_INTEGER, 1, -Number.MAX_SAFE_INTEGER, -1])]) {
    assert.equal(journalDebitTotal(sample), null)
  }
})

test('line discounts parse as exact non-negative minor units', async () => {
  const { parseMinorUnits } = await import('../../src/money.js')
  assert.equal(parseMinorUnits('', 2), 0)
  assert.equal(parseMinorUnits('  ', 2), 0)
  assert.equal(parseMinorUnits('0', 2), 0)
  assert.equal(parseMinorUnits('0,00', 2), 0)
  assert.equal(parseMinorUnits('10,00', 2), 1000)
  assert.equal(parseMinorUnits('0,01', 2), 1)
  assert.equal(parseMinorUnits('1234', 0), 1234)
  assert.equal(parseMinorUnits('0,001', 3), 1)
  for (const [sample, precision] of [['-1', 2], ['-0,01', 2], ['1,999', 2], ['0,001', 2], ['1e3', 2],
    ['abc', 2], ['1,5', 0], ['90000000000,01', 2]]) {
    assert.throws(() => parseMinorUnits(sample, precision), Error, sample)
  }
  assert.throws(() => parseMinorUnits('1', 4), Error)
})

test('stored minor units format back to exact editable text', async () => {
  const { formatMinorUnits, parseMinorUnits } = await import('../../src/money.js')
  assert.equal(formatMinorUnits(1000, 2, 'en_US'), '10.00')
  assert.equal(formatMinorUnits(1000, 2, 'pt_BR'), '10,00')
  assert.equal(formatMinorUnits(0, 2, 'pt_BR'), '0,00')
  assert.equal(formatMinorUnits(1, 3, 'en_US'), '0.001')
  assert.equal(formatMinorUnits(1234, 0, 'en_US'), '1234')
  assert.equal(formatMinorUnits(9000000000000, 2, 'pt_BR'), '90000000000,00')
  for (const bad of [-1, 1.5, 9000000000001, '1.5', null, undefined, Number.MAX_SAFE_INTEGER + 2]) {
    assert.equal(formatMinorUnits(bad, 2, 'pt_BR'), '')
  }
  for (const minor of [0, 1, 99, 100, 12345, 9000000000000]) {
    assert.equal(parseMinorUnits(formatMinorUnits(minor, 2, 'pt_BR'), 2), minor)
  }
})

test('invoice line payload and normalize helpers keep legacy and component shapes exact', async () => {
  const { register } = await import('node:module')
  const stubs = {
    '@nextcloud/axios': 'export default () => Promise.reject(new Error("unused"))',
    '@nextcloud/router': 'export const generateUrl = path => path',
    '@nextcloud/l10n': 'export const t = (_, message) => message; export const getLocale = () => "en_US"',
  }
  register('data:text/javascript,' + encodeURIComponent(`
    const stubs = ${JSON.stringify(stubs)}
    export function resolve(specifier, context, nextResolve) {
      if (Object.hasOwn(stubs, specifier)) {
        return { url: 'data:text/javascript,' + encodeURIComponent(stubs[specifier]), shortCircuit: true }
      }
      return nextResolve(specifier, context)
    }
  `))
  const { buildInvoiceLinePayload, normalizeInvoiceLine } = await import('../../src/services/api.js')
  const options = { parsePrice: value => Number(value) * 100, parseDiscount: value => Number(value || 0) * 100 }
  const legacy = { description: ' Service ', quantity: '2', price: '50', taxRuleId: '7',
    components: false, discount: '', taxRuleIds: [], persisted: null }
  assert.deepEqual(buildInvoiceLinePayload(legacy, options),
    { description: 'Service', quantity: 2, unitPriceMinor: 5000, taxRuleId: 7 })
  assert.deepEqual(buildInvoiceLinePayload({ ...legacy, taxRuleId: 0 }, options),
    { description: 'Service', quantity: 2, unitPriceMinor: 5000, taxRuleId: null })
  const component = { ...legacy, taxRuleId: 0, components: true, discount: '10', taxRuleIds: ['3', 4] }
  assert.deepEqual(buildInvoiceLinePayload(component, options),
    { description: 'Service', quantity: 2, unitPriceMinor: 5000, discountMinor: 1000, taxRuleIds: [3, 4] })
  assert.equal('taxRuleId' in buildInvoiceLinePayload(component, options), false)
  assert.deepEqual(buildInvoiceLinePayload({ ...component, discount: '', taxRuleIds: [] }, options).taxRuleIds, [])
  // The stored per-line customer (native column) is sent back unchanged, never cleared by a save.
  assert.equal(buildInvoiceLinePayload({ ...legacy, attributedContactId: '15' }, options).attributedContactId, 15)
  assert.equal('attributedContactId' in buildInvoiceLinePayload({ ...legacy, attributedContactId: 0 }, options), false)
  // A line names the stored line it edits and carries its item field values.
  assert.deepEqual(buildInvoiceLinePayload({ ...legacy, id: 31, customFields: { 5: 12 } }, options),
    { description: 'Service', quantity: 2, unitPriceMinor: 5000, taxRuleId: 7, id: 31, customFields: { 5: 12 } })
  assert.equal('customFields' in buildInvoiceLinePayload({ ...legacy, customFields: {} }, options), false)

  const helpers = { amountInput: minor => String(minor), discountInput: minor => 'd' + minor }
  const stored = normalizeInvoiceLine({ description: 'A', quantity: 1, unit_price_minor: 10000,
    tax_rule_id: 9, tax_snapshot: { id: 9, code: 'VAT' }, base_minor: 10000 }, helpers)
  assert.equal(stored.components, false)
  assert.equal(stored.taxRuleId, 9)
  assert.equal(stored.persisted, null)
  assert.equal(stored.attributedContactId, 0)
  assert.equal(stored.id, 0)
  assert.deepEqual(stored.customFields, {})
  assert.deepEqual(normalizeInvoiceLine({ id: 4, description: 'A', quantity: 1, unit_price_minor: 1, custom_fields: { 5: 12 } },
    helpers).customFields, { 5: 12 })
  assert.equal(normalizeInvoiceLine({ description: 'A', quantity: 1, unit_price_minor: 1, attributed_contact_id: 15 },
    helpers).attributedContactId, 15)
  const snapshot = { grossMinor: 10000, discountMinor: 1000, rules: [{ id: 3 }, { id: 4 }],
    components: [{ ruleId: 3, amountMinor: 1800 }, { ruleId: 4, amountMinor: 450 }] }
  const rich = normalizeInvoiceLine({ description: 'B', quantity: 1, unit_price_minor: 10000,
    tax_rule_id: null, tax_snapshot: snapshot, base_minor: 9000 }, helpers)
  assert.equal(rich.components, true)
  assert.deepEqual(rich.taxRuleIds, [3, 4])
  assert.equal(rich.discount, 'd1000')
  assert.equal(rich.taxRuleId, 0)
  assert.equal(rich.persisted.baseMinor, 9000)
  assert.equal(rich.persisted.components.length, 2)
  const empty = normalizeInvoiceLine({ description: 'C', quantity: 1, unit_price_minor: 1,
    tax_snapshot: { grossMinor: 1, discountMinor: 0, rules: [], components: [] }, base_minor: 1 }, helpers)
  assert.equal(empty.components, true)
  assert.deepEqual(empty.taxRuleIds, [])
  const recorded = [{ source_id: 'source-1', tax_id: 'tax-historical', label: 'Historical tax', rate_bps: 500, amount_minor: 50 }]
  const historical = normalizeInvoiceLine({ description: 'Recorded', quantity: 1, unit_price_minor: 1000,
    tax_rule_id: null, base_minor: 900, tax_snapshot: { contractVersion: 'librefinance.historical-withholding.v1',
      grossMinor: 1000, discountMinor: 100, recordedWithholdings: recorded } }, helpers)
  assert.equal(historical.components, false)
  assert.deepEqual(historical.taxRuleIds, [])
  assert.deepEqual(historical.persisted, { grossMinor: 1000, discountMinor: 100, baseMinor: 900,
    components: [], recordedWithholdings: recorded })
})
