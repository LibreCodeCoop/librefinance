// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

const checkDigit = (digits, weights) => {
  const rest = weights.reduce((sum, weight, index) => sum + weight * Number(digits[index]), 0) % 11
  return rest < 2 ? 0 : 11 - rest
}
const checked = (digits, first, second) => !/^(\d)\1+$/.test(digits)
  && checkDigit(digits, first) === Number(digits.at(-2)) && checkDigit(digits, second) === Number(digits.at(-1))

/**
 * A Brazilian CPF or CNPJ stored as digits, with its usual punctuation. Anything
 * else (a foreign identifier, a number whose check digits differ) is shown as stored.
 */
export function formatTaxId(value) {
  const text = String(value ?? '').trim()
  if (/^\d{11}$/.test(text) && checked(text, [10, 9, 8, 7, 6, 5, 4, 3, 2], [11, 10, 9, 8, 7, 6, 5, 4, 3, 2])) {
    return text.replace(/^(\d{3})(\d{3})(\d{3})(\d{2})$/, '$1.$2.$3-$4')
  }
  if (/^\d{14}$/.test(text)
    && checked(text, [5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2], [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2])) {
    return text.replace(/^(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})$/, '$1.$2.$3/$4-$5')
  }
  return text
}
