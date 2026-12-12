/* SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors */
/* SPDX-License-Identifier: AGPL-3.0-or-later */

function validDate(value) {
  if (typeof value !== 'string' || value.length !== 10 || !/^\d{4}-\d{2}-\d{2}$/.test(value)) return false;
  const [year, month, day] = value.split('-').map(Number);
  if (year < 1 || year > 9999 || month < 1 || month > 12 || day < 1) return false;
  const leap = year % 4 === 0 && (year % 100 !== 0 || year % 400 === 0);
  return day <= [31, leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31][month - 1];
}

/**
 * Neutralize spreadsheet formula injection in a free-text field: a value that a
 * spreadsheet could evaluate (leading = + - @ tab or carriage return, also after
 * whitespace) is prefixed with an apostrophe. Numeric columns never pass through here.
 */
export function neutralizeCsvText(value) {
  const text = value === null || value === undefined ? '' : String(value);
  return /^\s*[=+\-@\t\r]/.test(text) ? "'" + text : text;
}

function csvCell(text) {
  return /[",\r\n]/.test(text) ? '"' + text.replace(/"/g, '""') + '"' : text;
}

const memberEquityHeader = 'year,month,contactId,contactName,classification,origin,postingId,journalId,date,memo,evidenceId,equityMinor,counted';

/**
 * CSV of member capital/reserve drill-down rows in exact minor-unit strings.
 * Every free-text cell is formula-neutralized; amounts must be canonical integers.
 */
export function memberEquityCsv(items) {
  if (!Array.isArray(items)) {
    throw new Error('Items must be an array');
  }
  const rows = [memberEquityHeader];
  for (const item of items) {
    if (!item || typeof item !== 'object') {
      throw new Error('Invalid item object');
    }
    const { year, month, contactId, contactName, classification, origin, postingId, journalId, date, memo,
      evidenceId, equityMinor, counted } = item;
    if (!Number.isSafeInteger(year) || !Number.isSafeInteger(month) || month < 1 || month > 12
      || !Number.isSafeInteger(contactId) || !Number.isSafeInteger(postingId) || !Number.isSafeInteger(journalId)) {
      throw new Error('Invalid member equity identifiers');
    }
    if (!['capital', 'reserve'].includes(classification) || !['production', 'annual'].includes(origin)) {
      throw new Error('Invalid classification or origin');
    }
    if (equityMinor !== null && (typeof equityMinor !== 'string' || !/^-?(0|[1-9]\d*)$/.test(equityMinor))) {
      throw new Error('Invalid exact minor units');
    }
    if (date !== '' && !validDate(date)) {
      throw new Error('Invalid canonical date format');
    }
    rows.push([
      year, month, contactId, csvCell(neutralizeCsvText(contactName)), classification, origin, postingId, journalId,
      date, csvCell(neutralizeCsvText(memo)), csvCell(neutralizeCsvText(evidenceId)),
      // Unavailable amounts stay empty, never zero.
      equityMinor === null ? '' : equityMinor, counted === true ? 'true' : 'false',
    ].join(','));
  }
  return rows.join('\r\n') + '\r\n';
}
function summaryCell(value) {
  let text = value === null || value === undefined ? '' : String(value);
  // Neutralize spreadsheet formulas in free text; plain signed integers stay exact.
  if (/^[=+\-@\t\r]/.test(text) && !/^-?\d+$/.test(text)) text = "'" + text;
  return '"' + text.replace(/"/g, '""') + '"';
}

/**
 * CSV of financial summary drill-down rows. Amounts are the exact decimal
 * strings of the API; an unavailable value stays an empty cell, never zero.
 */
export function financialSummaryCsv(rows, scope) {
  if (!Array.isArray(rows) || !scope || typeof scope !== 'object') {
    throw new Error('Invalid summary export');
  }
  if (!validDate(scope.from) || !validDate(scope.through) || scope.from > scope.through) {
    throw new Error('Invalid canonical date format');
  }
  const header = ['id', 'kind', 'date', 'issue_on', 'currency', 'direction', 'evidence', 'unavailable_reason',
    'amount_minor', 'discount_minor', 'tax_minor', 'withheld_minor', 'total_minor', 'settled_minor',
    'journal_id', 'account_code', 'category_id', 'document_number', 'document_status', 'contact_id',
    'memo'];
  const lines = [header.join(',')];
  for (const row of rows) {
    if (!row || typeof row !== 'object' || !/^[A-Z]{3}$/.test(String(row.currency))) {
      throw new Error('Invalid summary row');
    }
    for (const key of ['amountMinor', 'discountMinor', 'taxMinor', 'withheldMinor', 'totalMinor', 'settledMinor']) {
      const value = row[key];
      if (value !== null && value !== undefined && !/^-?(?:0|[1-9]\d*)$/.test(String(value))) {
        throw new Error('Invalid summary amount');
      }
    }
    lines.push([row.id, row.kind, row.date, row.issueOn, row.currency, row.direction, row.evidence, row.unavailableReason,
      row.amountMinor, row.discountMinor, row.taxMinor, row.withheldMinor, row.totalMinor, row.settledMinor,
      row.journalId, row.accountCode, row.categoryId, row.documentNumber, row.documentStatus, row.contactId,
      row.memo].map(summaryCell).join(','));
  }
  lines.push(summaryCell('# report=' + scope.report + ' basis=' + scope.basis + ' source=' + scope.source
    + ' from=' + scope.from + ' through=' + scope.through + ' equivalence=not_claimed'));
  return lines.join('\r\n') + '\r\n';
}

export function cashFlowCsv(result) {
  if (!result || typeof result !== 'object') {
    throw new Error('Invalid result structure');
  }

  const { currency, bankAccountId, from, through, basis, isForecast, openingMinor, netMinor, closingMinor, months } = result;

  if (typeof currency !== 'string' || currency.length !== 3 || !/^[A-Z]{3}$/.test(currency)) {
    throw new Error('Invalid currency ISO code');
  }

  if (!Number.isSafeInteger(bankAccountId) || bankAccountId < 0) {
    throw new Error('Invalid bank account id');
  }

  if (!validDate(from) || !validDate(through) || from > through) {
    throw new Error('Invalid canonical date format');
  }

  if (basis !== 'realized_bank_postings' || isForecast !== false) {
    throw new Error('Invalid basis or forecast flag');
  }

  if (!Number.isSafeInteger(openingMinor) || !Number.isSafeInteger(netMinor) || !Number.isSafeInteger(closingMinor)) {
    throw new Error('Invalid safe integer minor units');
  }

  const openingBig = BigInt(openingMinor);
  const netBig = BigInt(netMinor);
  const closingBig = BigInt(closingMinor);

  if (openingBig + netBig !== closingBig) {
    throw new Error('Opening plus net must equal closing');
  }

  if (!Array.isArray(months)) {
    throw new Error('Months must be an array');
  }

  let sumMonthlyNet = 0n;
  const monthRegex = /^\d{4}-\d{2}$/;
  let previousMonth = '';

  const processedMonths = months.map(m => {
    if (!m || typeof m !== 'object') {
      throw new Error('Invalid month object');
    }
    const { month, netMinor: mNet } = m;
    if (typeof month !== 'string' || month.length !== 7 || !monthRegex.test(month) || !validDate(month + '-01') || month < from.slice(0, 7) || month > through.slice(0, 7)) {
      throw new Error('Invalid month format');
    }
    if (month <= previousMonth) {
      throw new Error('Months must be unique and strictly ascending');
    }
    previousMonth = month;

    if (!Number.isSafeInteger(mNet)) {
      throw new Error('Invalid month net minor safe integer');
    }
    sumMonthlyNet += BigInt(mNet);
    return { month, netMinor: mNet };
  });

  if (sumMonthlyNet !== netBig) {
    throw new Error('Sum of monthly net must equal total net');
  }

  const rows = [
    'currency,bankAccountId,from,through,metric,month,amountMinor'
  ];

  const baseMeta = `${currency},${bankAccountId},${from},${through}`;

  rows.push(`${baseMeta},opening,,${openingMinor}`);
  rows.push(`${baseMeta},net,,${netMinor}`);
  rows.push(`${baseMeta},closing,,${closingMinor}`);

  for (const m of processedMonths) {
    rows.push(`${baseMeta},monthly_net,${m.month},${m.netMinor}`);
  }

  return rows.join('\r\n') + '\r\n';
}

function auditCsvCell(value) {
  const text = value === null || value === undefined ? '' : String(value);
  const guarded = /^[=+\-@\t\r]/.test(text) && !/^-?\d+(\.\d+)?$/.test(text) ? "'" + text : text;
  return /[",\r\n]/.test(guarded) ? '"' + guarded.replace(/"/g, '""') + '"' : guarded;
}

/**
 * CSV of the read-only audit report: one row per check (status and reason, so an
 * unsupported or unverified check is never exported as clean) and one row per
 * finding. Amounts stay exact decimal strings; a null amount stays empty.
 */
export function auditInconsistenciesCsv(result) {
  if (!result || typeof result !== 'object' || !Array.isArray(result.checks) || !Array.isArray(result.findings)
    || typeof result.fingerprint !== 'string') {
    throw new Error('Invalid audit result structure');
  }
  const rows = ['kind,check,status,reason,code,severity,entityType,entityId,amounts,relatedRecords,fingerprint'];
  for (const c of result.checks) {
    rows.push(['check', c.check, c.status, c.reason, '', '', '', '', Number.isInteger(c.omitted) ? 'omitted=' + c.omitted : '', '',
      result.fingerprint].map(auditCsvCell).join(','));
  }
  rows.push(['meta', '', result.findingsTruncated === true ? 'truncated' : 'complete', '', 'findings_truncated',
    '', '', '', 'findingsTruncated=' + (result.findingsTruncated === true ? 'true' : 'false'), '',
    result.fingerprint].map(auditCsvCell).join(','));
  for (const f of result.findings) {
    const amounts = Object.keys(f.evidence.amounts).sort()
      .map((name) => name + '=' + (f.evidence.amounts[name] ?? '')).join(';');
    const records = f.evidence.records.map((r) => r.type + ':' + r.id).join(';');
    rows.push(['finding', f.check, '', '', f.code, f.severity, f.entity.type, f.entity.id, amounts, records,
      result.fingerprint].map(auditCsvCell).join(','));
  }
  return rows.join('\r\n') + '\r\n';
}
