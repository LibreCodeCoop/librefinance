/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

// The documented REST API of Deck, version 1.0, called as the person who is signed in:
// Deck decides which boards and cards that person sees.
const api = path => generateUrl('/apps/deck/api/v1.0' + path)
const numbers = (...values) => values.map(value => encodeURIComponent(Number(value)))

export const cardPage = card => generateUrl('/apps/deck/board/{boardId}/card/{cardId}', { boardId: Number(card.boardId), cardId: Number(card.cardId) })

/** Boards where the person can create cards. */
export async function boards() {
  const { data } = await axios.get(api('/boards'))
  return data.filter(board => !board.archived && !board.deletedAt && board.permissions?.PERMISSION_EDIT)
    .map(board => ({ id: Number(board.id), title: String(board.title) }))
}

/** Lists of a board, with their cards. */
export async function stacks(boardId) {
  const [board] = numbers(boardId)
  const { data } = await axios.get(api(`/boards/${board}/stacks`))
  return data.map(stack => ({ id: Number(stack.id), title: String(stack.title), cards: (stack.cards || []).filter(card => !card.deletedAt) }))
}

/** The card for the person, or null when it was deleted or is in a board that the person cannot open. */
export async function readCard(link) {
  const [board, stack, card] = numbers(link.boardId, link.stackId, link.cardId)
  try {
    const { data } = await axios.get(api(`/boards/${board}/stacks/${stack}/cards/${card}`))
    return data?.deletedAt ? null : { title: String(data.title), done: Boolean(data.done), archived: Boolean(data.archived) }
  } catch (error) {
    if ([400, 403, 404].includes(error?.response?.status)) return null
    throw error
  }
}

/** Whether the description of a card has the link of this record, and not of one whose number only starts the same. */
export const hasRecordUrl = (card, url) => {
  const text = String(card?.description || '')
  for (let at = text.indexOf(url); at !== -1; at = text.indexOf(url, at + 1)) {
    if (!/[0-9]/.test(text[at + url.length] || '')) return true
  }
  return false
}

/**
 * Creates a card with the link of the record. A card with that link that is on the board and is not
 * linked yet comes from a try whose answer was lost: it is used instead of making another one.
 */
export async function createCard({ boardId, stackId, title, dueOn, assignTo, url, linkedCardIds }) {
  for (const stack of await stacks(boardId)) {
    const lost = stack.cards.find(card => !linkedCardIds.includes(Number(card.id)) && hasRecordUrl(card, url))
    if (lost) return { boardId, stackId: stack.id, cardId: Number(lost.id), found: true }
  }
  const [board, stack] = numbers(boardId, stackId)
  const { data } = await axios.post(api(`/boards/${board}/stacks/${stack}/cards`),
    { title, type: 'plain', order: 999, description: url, duedate: dueOn ? new Date(dueOn + 'T12:00:00').toISOString() : null })
  const cardId = Number(data.id)
  let assigned = true
  if (assignTo) {
    // The card exists already: an assignee that Deck refuses must not make the whole try fail.
    await axios.put(api(`/boards/${board}/stacks/${stack}/cards/${cardId}/assignUser`), { userId: assignTo })
      .catch(() => { assigned = false })
  }
  return { boardId, stackId, cardId, found: false, assigned }
}

/** Board and card numbers of the address of a card in Deck, or null. */
export function cardFromUrl(url) {
  const match = /\/apps\/deck\/(?:#\/)?board\/([1-9]\d{0,9})\/card\/([1-9]\d{0,9})(?:[/?#]|$)/.exec(String(url))
  return match ? { boardId: Number(match[1]), cardId: Number(match[2]) } : null
}
