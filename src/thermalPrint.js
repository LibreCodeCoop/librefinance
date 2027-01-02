/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/*
 * One narrow document for a thermal printer, from plain blocks. It knows nothing about payments, so
 * another printed document (docs/RECEIPTS.md) only has to describe its own blocks:
 *   { type: 'image', src }          centred picture
 *   { type: 'title', text }         centred, bold
 *   { type: 'text', text }          centred
 *   { type: 'notice', text }        centred, inverted: must not be missed
 *   { type: 'row', label, value }   label and value, wrapping when they do not fit
 *   { type: 'total', label, value } the same, larger
 *   { type: 'line' }                separator
 */

// What common printers really print on each paper; the rest is an unprintable margin.
export const printableMm = { 58: 48, 80: 72 }

const styles = paperMm => `
  html, body { margin: 0; padding: 0; background: #fff; color: #000; }
  main { box-sizing: border-box; width: ${printableMm[paperMm]}mm; margin: 0 auto; padding: 2mm 0 4mm;
    font: ${paperMm === 58 ? 9 : 10}pt/1.3 ui-sans-serif, Arial, sans-serif; overflow-wrap: anywhere; }
  p { margin: 0 0 1mm; text-align: center; }
  .title { font-weight: 700; font-size: 1.15em; }
  .notice { font-weight: 700; border: .4mm solid #000; padding: 1mm; }
  .row { display: flex; flex-wrap: wrap; justify-content: space-between; column-gap: 2mm; margin-bottom: .6mm; }
  .row span:last-child { margin-inline-start: auto; text-align: end; font-variant-numeric: tabular-nums; }
  .total { font-weight: 700; font-size: 1.25em; margin-block: 1mm; }
  hr { border: 0; border-top: .3mm dashed #000; margin: 1.5mm 0; }
  img { display: block; max-width: 60%; max-height: 20mm; margin: 0 auto 1.5mm; filter: grayscale(1) contrast(1.6); }
`

/** Fill a document (of a frame) with the blocks. Text is only ever set as text, never as HTML. */
export function renderThermal(target, { paperMm, blocks, title = '' }) {
  const node = (tag, className, text) => {
    const element = target.createElement(tag)
    if (className) element.className = className
    if (text !== undefined) element.textContent = text
    return element
  }
  target.title = title
  target.head.replaceChildren(node('style', '', styles(paperMm)))
  const main = node('main')
  for (const block of blocks) {
    if (block.type === 'line') main.append(node('hr'))
    else if (block.type === 'image') {
      const image = node('img')
      image.alt = ''
      image.src = block.src
      // A picture that does not load must not leave a broken mark on the paper.
      image.addEventListener('error', () => image.remove())
      main.append(image)
    } else if (block.type === 'row' || block.type === 'total') {
      const row = node('div', block.type === 'total' ? 'row total' : 'row')
      row.append(node('span', '', block.label), node('span', '', block.value))
      main.append(row)
    } else main.append(node('p', block.type === 'text' ? '' : block.type, block.text))
  }
  target.body.replaceChildren(main)
  return main
}

const loaded = image => image.complete ? null : new Promise(resolve => {
  image.addEventListener('load', resolve, { once: true })
  image.addEventListener('error', resolve, { once: true })
})

/** Print a rendered frame on a page as long as its content, so a roll is not fed in vain. */
export async function printThermal(frame, paperMm) {
  const target = frame.contentDocument
  await Promise.all([...target.images].map(loaded))
  const heightMm = Math.ceil(target.querySelector('main').getBoundingClientRect().height * 25.4 / 96) + 2
  const page = target.createElement('style')
  // A page wider than long would be turned by some drivers.
  page.textContent = `@page { size: ${paperMm}mm ${Math.max(heightMm, paperMm + 1)}mm; margin: 0; }`
  target.head.append(page)
  frame.contentWindow.focus()
  frame.contentWindow.print()
  page.remove()
}
