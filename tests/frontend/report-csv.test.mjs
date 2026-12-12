/* SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors */
/* SPDX-License-Identifier: AGPL-3.0-or-later */

import test from 'node:test';
import assert from 'node:assert/strict';
import { auditInconsistenciesCsv, cashFlowCsv, financialSummaryCsv, memberEquityCsv, neutralizeCsvText } from '../../src/reportCsv.js';

const summaryScope = { report: 'income', basis: 'accrual', source: 'invoices', from: '2026-01-01', through: '2026-03-31' };
const summaryRow = {
  id: 7, kind: 'invoice', date: '2026-02-10', issueOn: '2026-02-10', currency: 'BRL', direction: 'income', evidence: 'complete',
  unavailableReason: null, amountMinor: '9000', discountMinor: '1000', taxMinor: '900', withheldMinor: '100',
  totalMinor: '9800', settledMinor: null, journalId: null, accountCode: null, categoryId: null,
  documentNumber: 'INV-1', documentStatus: 'issued', contactId: 3, memo: null,
};

test('summary CSV keeps exact amounts, empty cells for unavailable values and a no-equivalence footer', () => {
  const unavailable = { ...summaryRow, id: 8, evidence: 'evidence_unavailable',
    unavailableReason: 'line_evidence_mismatch', amountMinor: null, discountMinor: null, taxMinor: null,
    withheldMinor: null, totalMinor: null };
  const csv = financialSummaryCsv([summaryRow, unavailable], summaryScope);
  const lines = csv.split('\r\n');
  assert.equal(lines[1], '"7","invoice","2026-02-10","2026-02-10","BRL","income","complete","","9000","1000","900","100","9800","","","","","INV-1","issued","3",""');
  assert.equal(lines[2], '"8","invoice","2026-02-10","2026-02-10","BRL","income","evidence_unavailable","line_evidence_mismatch","","","","","","","","","","INV-1","issued","3",""');
  assert.match(lines[3], /equivalence=not_claimed/);
  assert.ok(csv.endsWith('\r\n'));
});

test('summary CSV neutralizes formulas, keeps negative integers and rejects invalid amounts', () => {
  const csv = financialSummaryCsv([{ ...summaryRow, memo: '=1+1', amountMinor: '-500' }], summaryScope);
  assert.match(csv, /"'=1\+1"/);
  assert.match(csv, /"-500"/);
  assert.throws(() => financialSummaryCsv([{ ...summaryRow, amountMinor: '1.5' }], summaryScope), /Invalid summary amount/);
  assert.throws(() => financialSummaryCsv([{ ...summaryRow, currency: 'br' }], summaryScope), /Invalid summary row/);
  assert.throws(() => financialSummaryCsv([], { ...summaryScope, from: '2026-04-01' }), /Invalid canonical date format/);
});

const validBaseResult = {
  currency: 'USD',
  bankAccountId: 101,
  from: '2026-01-01',
  through: '2026-03-31',
  basis: 'realized_bank_postings',
  isForecast: false,
  openingMinor: 1000,
  netMinor: 500,
  closingMinor: 1500,
  months: [
    { month: '2026-01', netMinor: 200 },
    { month: '2026-02', netMinor: 300 },
    { month: '2026-03', netMinor: 0 }
  ]
};

test('hand-computed positive/negative/zero monthly rows and selected account', () => {
  const result = {
    ...validBaseResult,
    openingMinor: -100,
    netMinor: 50,
    closingMinor: -50,
    months: [
      { month: '2026-01', netMinor: -20 },
      { month: '2026-02', netMinor: 70 },
      { month: '2026-03', netMinor: 0 }
    ]
  };

  const csv = cashFlowCsv(result);
  const lines = csv.split('\r\n');
  assert.equal(lines[0], 'currency,bankAccountId,from,through,metric,month,amountMinor');
  assert.equal(lines[1], 'USD,101,2026-01-01,2026-03-31,opening,,-100');
  assert.equal(lines[2], 'USD,101,2026-01-01,2026-03-31,net,,50');
  assert.equal(lines[3], 'USD,101,2026-01-01,2026-03-31,closing,,-50');
  assert.equal(lines[4], 'USD,101,2026-01-01,2026-03-31,monthly_net,2026-01,-20');
  assert.equal(lines[5], 'USD,101,2026-01-01,2026-03-31,monthly_net,2026-02,70');
  assert.equal(lines[6], 'USD,101,2026-01-01,2026-03-31,monthly_net,2026-03,0');
  assert.equal(lines[7], '');
});

test('empty months net zero', () => {
  const result = {
    ...validBaseResult,
    openingMinor: 500,
    netMinor: 0,
    closingMinor: 500,
    months: []
  };
  const csv = cashFlowCsv(result);
  assert.ok(csv.endsWith('\r\n'));
});

test('malformed currency', () => {
  const result = { ...validBaseResult, currency: 'US' };
  assert.throws(() => cashFlowCsv(result), /Invalid currency ISO code/);
});

test('malformed date', () => {
  const result = { ...validBaseResult, from: '2026/01/01' };
  assert.throws(() => cashFlowCsv(result), /Invalid canonical date format/);
});

test('malformed month', () => {
  const result = {
    ...validBaseResult,
    months: [{ month: '2026/01', netMinor: 0 }]
  };
  assert.throws(() => cashFlowCsv(result), /Invalid month format/);
});

test('duplicate or unordered months', () => {
  const result1 = {
    ...validBaseResult,
    months: [
      { month: '2026-02', netMinor: 100 },
      { month: '2026-01', netMinor: 400 }
    ]
  };
  assert.throws(() => cashFlowCsv(result1), /Months must be unique and strictly ascending/);

  const result2 = {
    ...validBaseResult,
    months: [
      { month: '2026-01', netMinor: 100 },
      { month: '2026-01', netMinor: 400 }
    ]
  };
  assert.throws(() => cashFlowCsv(result2), /Months must be unique and strictly ascending/);
});

test('noninteger and mismatched totals', () => {
  const resultBadOpening = { ...validBaseResult, openingMinor: 100.5 };
  assert.throws(() => cashFlowCsv(resultBadOpening), /Invalid safe integer minor units/);

  const resultMismatch = { ...validBaseResult, openingMinor: 1000, netMinor: 500, closingMinor: 2000 };
  assert.throws(() => cashFlowCsv(resultMismatch), /Opening plus net must equal closing/);

  const resultNetMismatch = {
    ...validBaseResult,
    netMinor: 500,
    months: [
      { month: '2026-01', netMinor: 100 },
      { month: '2026-02', netMinor: 100 }
    ]
  };
  assert.throws(() => cashFlowCsv(resultNetMismatch), /Sum of monthly net must equal total net/);
});

const memberRow = {
  year: 2026, month: 3, contactId: 7, contactName: 'Ana Silva', classification: 'reserve', origin: 'production',
  postingId: 11, journalId: 5, date: '2026-03-31', memo: 'Retention', evidenceId: 'ev0001', equityMinor: '12345', counted: true,
};

test('member equity CSV keeps exact signed minor units and unavailable amounts empty', () => {
  const csv = memberEquityCsv([
    memberRow,
    { ...memberRow, postingId: 12, classification: 'capital', equityMinor: '-500', counted: false },
    { ...memberRow, postingId: 13, equityMinor: null, counted: false },
    { ...memberRow, postingId: 14, equityMinor: '9007199254740993' },
  ]);
  const lines = csv.split('\r\n');
  assert.equal(lines[0], 'year,month,contactId,contactName,classification,origin,postingId,journalId,date,memo,evidenceId,equityMinor,counted');
  assert.equal(lines[1], '2026,3,7,Ana Silva,reserve,production,11,5,2026-03-31,Retention,ev0001,12345,true');
  assert.equal(lines[2], '2026,3,7,Ana Silva,capital,production,12,5,2026-03-31,Retention,ev0001,-500,false');
  assert.equal(lines[3], '2026,3,7,Ana Silva,reserve,production,13,5,2026-03-31,Retention,ev0001,,false');
  assert.ok(lines[4].endsWith(',9007199254740993,true'));
  assert.equal(lines[5], '');
});

test('member equity CSV neutralizes formula injection and quotes delimiters', () => {
  for (const hostile of ['=1+1', '+SUM(A1)', '-2+3', '@cmd', '\t=1', ' =1']) {
    assert.ok(neutralizeCsvText(hostile).startsWith("'"), hostile);
  }
  assert.equal(neutralizeCsvText('Normal'), 'Normal');
  const csv = memberEquityCsv([{ ...memberRow, contactName: '=HYPERLINK("x")', memo: 'a,b\n"c"' }]);
  assert.ok(csv.includes('"\'=HYPERLINK(""x"")"'));
  assert.ok(csv.includes('"a,b\n""c"""'));
});

test('member equity CSV rejects malformed rows', () => {
  assert.throws(() => memberEquityCsv({}), /Items must be an array/);
  assert.throws(() => memberEquityCsv([{ ...memberRow, month: 13 }]), /Invalid member equity identifiers/);
  assert.throws(() => memberEquityCsv([{ ...memberRow, classification: 'other' }]), /Invalid classification or origin/);
  assert.throws(() => memberEquityCsv([{ ...memberRow, equityMinor: '1.5' }]), /Invalid exact minor units/);
  assert.throws(() => memberEquityCsv([{ ...memberRow, equityMinor: 5 }]), /Invalid exact minor units/);
  assert.throws(() => memberEquityCsv([{ ...memberRow, date: '2026-02-30' }]), /Invalid canonical date format/);
});

test('reject impossible and reversed reporting dates and out-of-period months', () => {
  for (const from of ['0000-01-01', '2026-02-30', '2026-01-01\n', '2026-04-01']) {
    assert.throws(() => cashFlowCsv({ ...validBaseResult, from }));
  }
  for (const month of ['2026-00', '2026-13', '2025-12', '2026-04']) {
    assert.throws(() => cashFlowCsv({ ...validBaseResult, months: [{ month, netMinor: 500 }] }));
  }
  assert.throws(() => cashFlowCsv({ ...validBaseResult, bankAccountId: Number.MAX_SAFE_INTEGER + 1 }));
  assert.throws(() => cashFlowCsv({ ...validBaseResult, currency: 'USD\n' }));
});

const auditResult = {
  fingerprint: 'a'.repeat(64),
  checks: [
    { check: 'categories', status: 'checked', reason: null },
    { check: 'member_capital', status: 'unsupported', reason: 'no_member_capital_source' },
    { check: 'bank_lines', status: 'unverified', reason: 'permission_restricted' },
  ],
  findings: [{
    code: 'invoice_over_settled', check: 'settlements', severity: 'error',
    entity: { type: 'invoice', id: 7 },
    evidence: { amounts: { total: '10.00', paid: '12.50', other: null }, records: [{ type: 'journal', id: 3 }] },
    drilldown: { type: 'invoice', id: 7, capability: 'invoice.read' },
  }],
};

test('audit CSV keeps unsupported and unverified checks visible and amounts exact', () => {
  const lines = auditInconsistenciesCsv(auditResult).split('\r\n');
  assert.equal(lines[0], 'kind,check,status,reason,code,severity,entityType,entityId,amounts,relatedRecords,fingerprint');
  assert.equal(lines[1], 'check,categories,checked,,,,,,,,' + 'a'.repeat(64));
  assert.equal(lines[2], 'check,member_capital,unsupported,no_member_capital_source,,,,,,,' + 'a'.repeat(64));
  assert.equal(lines[3], 'check,bank_lines,unverified,permission_restricted,,,,,,,' + 'a'.repeat(64));
  assert.equal(lines[4], 'meta,,complete,,findings_truncated,,,,findingsTruncated=false,,' + 'a'.repeat(64));
  assert.equal(lines[5], 'finding,settlements,,,invoice_over_settled,error,invoice,7,other=;paid=12.50;total=10.00,journal:3,' + 'a'.repeat(64));
  assert.equal(lines[6], '');
});

test('audit CSV carries the findings truncation flag', () => {
  const lines = auditInconsistenciesCsv({ ...auditResult, findingsTruncated: true }).split('\r\n');
  assert.equal(lines[4], 'meta,,truncated,,findings_truncated,,,,findingsTruncated=true,,' + 'a'.repeat(64));
  const complete = auditInconsistenciesCsv({ ...auditResult, findingsTruncated: false }).split('\r\n');
  assert.ok(complete[4].includes('complete'));
  assert.ok(!complete.some((l) => l.includes('findingsTruncated=true') || l.startsWith('meta,,truncated')));
});

test('audit CSV neutralizes formulas, quotes separators and rejects malformed input', () => {
  const hostile = structuredClone(auditResult);
  hostile.findings[0].code = '=cmd|"x",y';
  const line = auditInconsistenciesCsv(hostile).split('\r\n')[5];
  assert.ok(line.startsWith('finding,settlements,,,"\'=cmd|""x"",y",error'));
  assert.throws(() => auditInconsistenciesCsv(null), /Invalid audit result structure/);
  assert.throws(() => auditInconsistenciesCsv({ ...auditResult, findings: 'x' }), /Invalid audit result structure/);
});

test('audit CSV exports the per-check omitted count', () => {
  const csv = auditInconsistenciesCsv({
    ...auditResult, checks: [{ check: 'documents', status: 'checked', reason: null, omitted: 1 }],
  }).split('\r\n');
  assert.equal(csv[1], 'check,documents,checked,,,,,,omitted=1,,' + 'a'.repeat(64));
});

test('audit CSV of a clean report lists every check and no findings', () => {
  const csv = auditInconsistenciesCsv({ ...auditResult, findings: [] });
  assert.equal(csv.split('\r\n').length, 6);
});
