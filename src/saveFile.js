/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { XLSX_TYPE, xlsxFile } from './xlsx.js'

function saveFile(name, content, type) {
  const url = URL.createObjectURL(new Blob([content], { type }))
  try {
    const anchor = document.createElement('a')
    anchor.href = url
    anchor.download = name
    document.body.appendChild(anchor)
    anchor.click()
    anchor.remove()
  } finally { URL.revokeObjectURL(url) }
}

export const saveCsv = (name, text) => saveFile(name + '.csv', text, 'text/csv;charset=utf-8')
export const saveXlsx = (name, sheet) => saveFile(name + '.xlsx', xlsxFile(sheet), XLSX_TYPE)
