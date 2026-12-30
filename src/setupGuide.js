// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

/** The checklist is shown while it has steps for this person, unless they hid it. */
export function setupState(guide) {
  const steps = guide?.steps || []
  const open = steps.filter(step => !step.done && !step.skipped)
  return {
    available: steps.length > 0,
    shown: steps.length > 0 && !guide.hidden,
    handled: steps.length - open.length,
    total: steps.length,
    finished: steps.length > 0 && open.length === 0,
  }
}

/** Skipped steps after marking or unmarking one of them. */
export function withSkipped(guide, id, skipped) {
  const ids = guide.steps.filter(step => step.skipped && step.id !== id).map(step => step.id)
  return skipped ? [...ids, id] : ids
}
