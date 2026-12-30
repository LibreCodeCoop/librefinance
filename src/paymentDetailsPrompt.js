// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * The payment details wizard of the portal: what the workspace asks (settings) and the steps a member goes
 * through for each granted contact. The server decides who is asked and why; these only order the steps.
 */

/** Workspace setting: never, only when nothing can pay the member, or also confirm what is registered. */
export const PROMPT_MODES = Object.freeze(['off', 'missing', 'missing_and_confirm'])

/** Re-confirmation intervals offered in the settings screen, in months (0 = once). */
export const PROMPT_INTERVALS = Object.freeze([0, 3, 6, 12, 24])

/** Stable key of a prompt: one per granted contact. */
export function promptKey(prompt) {
  return Number(prompt?.spaceId) + ':' + Number(prompt?.contactId)
}

/**
 * Steps of one prompt: an introduction, then either the confirmation of the details payments use (reason
 * confirm; the member may still go on to send other details) or the form to send details (reason missing),
 * and a last step that thanks the member.
 */
export function promptSteps(prompt) {
  if (!prompt) return []
  return prompt.reason === 'confirm' ? ['intro', 'confirm', 'details', 'done'] : ['intro', 'details', 'done']
}

/**
 * The step after `step` for `prompt`. From the confirmation, "it is correct" skips the form (`confirmed`
 * true); anything after the last step stays on it.
 */
export function nextStep(prompt, step, { confirmed = false } = {}) {
  const steps = promptSteps(prompt)
  if (step === 'confirm' && confirmed) return 'done'
  const index = steps.indexOf(step)
  return index < 0 ? steps[0] : steps[Math.min(index + 1, steps.length - 1)]
}

/** The first prompt not handled yet in this visit, or null. */
export function nextPrompt(prompts, handled) {
  const done = new Set(handled || [])
  return (Array.isArray(prompts) ? prompts : []).find(prompt => !done.has(promptKey(prompt))) || null
}

/** The destination the member is asked to confirm, from the contact's masked list. */
export function destinationToConfirm(prompt, destinations) {
  if (!prompt || prompt.reason !== 'confirm') return null
  return (Array.isArray(destinations) ? destinations : []).find(d => Number(d.id) === Number(prompt.destinationId)) || null
}

/** A setting as the server takes it: an unknown mode is off, the interval only matters when confirming. */
export function promptSettingsPayload(mode, intervalMonths) {
  const safeMode = PROMPT_MODES.includes(mode) ? mode : 'off'
  const months = Math.trunc(Number(intervalMonths))
  return {
    mode: safeMode,
    intervalMonths: safeMode === 'missing_and_confirm' && Number.isFinite(months) && months > 0 ? Math.min(months, 60) : 0,
  }
}
