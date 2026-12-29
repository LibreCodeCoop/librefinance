/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { strToU8, zipSync } from 'fflate'

export const XLSX_TYPE = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
// Spreadsheets keep numbers as binary floating point, exact up to 15 significant digits.
const EXACT_DIGITS = 15
const STYLE = { text: 0, bold: 1, amount: 2, boldAmount: 3, date: 4 }
const XML = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>\n'
const MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main'
const OFFICE = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships'
const PACKAGE = 'http://schemas.openxmlformats.org/package/2006'

const escape = value => String(value ?? '')
  // Characters that XML 1.0 does not accept, even escaped.
  // eslint-disable-next-line no-control-regex
  .replace(/[\u0000-\u0008\u000b\u000c\u000e-\u001f\ufffe\uffff]/g, '').toWellFormed()
  .replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;').replaceAll('"', '&quot;')

/** Decimal text of exact minor units, without floating point. */
export function decimalText(minor, precision) {
  if (typeof minor === 'number' ? !Number.isSafeInteger(minor) : !/^-?\d+$/.test(minor)) throw new Error('Invalid exact minor units')
  const value = BigInt(minor)
  const digits = (value < 0n ? -value : value).toString().padStart(precision + 1, '0')
  const whole = digits.slice(0, digits.length - precision)
  return (value < 0n ? '-' : '') + whole + (precision ? '.' + digits.slice(-precision) : '')
}

function column(index) {
  let name = ''
  for (let left = index + 1; left > 0; left = Math.floor((left - 1) / 26)) name = String.fromCharCode(65 + (left - 1) % 26) + name
  return name
}

/** A cell is a text or { text, bold } | { minor, bold } | { date: 'YYYY-MM-DD' }. A text is never read as a formula. */
function cellXml(cell, reference, precision) {
  const item = cell !== null && typeof cell === 'object' ? cell : { text: cell }
  if (item.date) {
    const days = (Date.parse(item.date + 'T00:00:00Z') - Date.UTC(1899, 11, 30)) / 86400000
    return `<c r="${reference}" s="${STYLE.date}"><v>${days}</v></c>`
  }
  if (item.minor !== undefined) {
    const text = decimalText(item.minor, precision)
    const style = item.bold ? STYLE.boldAmount : STYLE.amount
    // A longer number stays exact as text instead of losing its last digits.
    return text.replace(/[-.]/g, '').replace(/^0+/, '').length > EXACT_DIGITS
      ? `<c r="${reference}" s="${style}" t="inlineStr"><is><t>${text}</t></is></c>`
      : `<c r="${reference}" s="${style}"><v>${text}</v></c>`
  }
  if (item.text === '' || item.text === null || item.text === undefined) return ''
  return `<c r="${reference}" s="${item.bold ? STYLE.bold : STYLE.text}" t="inlineStr"><is><t xml:space="preserve">${escape(item.text)}</t></is></c>`
}

/** A workbook with one sheet. `widths` are column widths in characters. */
export function xlsxFile({ name, widths, rows, precision }) {
  const sheetName = escape(name.replace(/[[\]:*?/\\]/g, ' ').slice(0, 31))
  const amount = '#,##0' + (precision ? '.' + '0'.repeat(precision) : '')
  const sheet = `<worksheet xmlns="${MAIN}"><cols>${widths.map((width, index) =>
    `<col min="${index + 1}" max="${index + 1}" width="${width}" customWidth="1"/>`).join('')}</cols><sheetData>${rows.map((row, line) =>
    `<row r="${line + 1}">${row.map((cell, index) => cellXml(cell, column(index) + (line + 1), precision)).join('')}</row>`).join('')}</sheetData></worksheet>`
  const styles = `<styleSheet xmlns="${MAIN}"><numFmts count="1"><numFmt numFmtId="164" formatCode="${amount}"/></numFmts>`
    + '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
    + '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
    + '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
    + '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="5">'
    + [[0, 0], [0, 1], [164, 0], [164, 1], [14, 0]].map(([format, font]) =>
      `<xf numFmtId="${format}" fontId="${font}" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyFont="1"/>`).join('')
    + '</cellXfs></styleSheet>'
  const files = {
    '[Content_Types].xml': `<Types xmlns="${PACKAGE}/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>`
      + `<Override PartName="/xl/workbook.xml" ContentType="${XLSX_TYPE}.main+xml"/>`
      + '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
      + '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
    '_rels/.rels': `<Relationships xmlns="${PACKAGE}/relationships"><Relationship Id="rId1" Type="${OFFICE}/officeDocument" Target="xl/workbook.xml"/></Relationships>`,
    'xl/workbook.xml': `<workbook xmlns="${MAIN}" xmlns:r="${OFFICE}"><sheets><sheet name="${sheetName}" sheetId="1" r:id="rId1"/></sheets></workbook>`,
    'xl/_rels/workbook.xml.rels': `<Relationships xmlns="${PACKAGE}/relationships"><Relationship Id="rId1" Type="${OFFICE}/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="${OFFICE}/styles" Target="styles.xml"/></Relationships>`,
    'xl/worksheets/sheet1.xml': sheet,
    'xl/styles.xml': styles,
  }
  return zipSync(Object.fromEntries(Object.entries(files).map(([path, text]) => [path, strToU8(XML + text)])))
}
