/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { t } from '@nextcloud/l10n'

/** Largest "every N" per frequency, as the server accepts it. */
export const maxInterval = { daily: 366, weekly: 52, monthly: 12, yearly: 10 }

export function frequencyOptions() {
  return [
    { value: 'daily', label: t('librefinance', 'Daily') },
    { value: 'weekly', label: t('librefinance', 'Weekly') },
    { value: 'monthly', label: t('librefinance', 'Monthly') },
    { value: 'yearly', label: t('librefinance', 'Yearly') },
  ]
}

export function endOptions() {
  return [
    { value: 'count', label: t('librefinance', 'After a number of times') },
    { value: 'until', label: t('librefinance', 'On a date') },
    { value: 'never', label: t('librefinance', 'Never') },
  ]
}

/** A new rule form: monthly, three times, no lead days. */
export function blankRule(overrides = {}) {
  return { frequency: 'monthly', interval: 1, limitBy: 'count', count: 3, untilOn: '', leadDays: 0, endOfMonth: 'clamp', ...overrides }
}

/** Error message for an invalid rule form, or '' when it can be sent. */
export function ruleProblem(rule) {
  const interval = Number(rule.interval)
  if (!maxInterval[rule.frequency] || !Number.isInteger(interval) || interval < 1 || interval > maxInterval[rule.frequency]) {
    return t('librefinance', 'Choose how often it repeats.')
  }
  if (rule.limitBy === 'count') {
    const count = Number(rule.count)
    if (!Number.isInteger(count) || count < 1 || count > 999) return t('librefinance', 'Choose between 1 and 999 times.')
  } else if (rule.limitBy === 'until') {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(String(rule.untilOn))) return t('librefinance', 'Choose the end date.')
  } else if (rule.limitBy !== 'never') {
    return t('librefinance', 'Choose when it ends.')
  }
  const lead = Number(rule.leadDays)
  if (!Number.isInteger(lead) || lead < 0 || lead > 365) return t('librefinance', 'Create it between 0 and 365 days before.')
  return ''
}

/**
 * Request fields of a rule. stepMonths keeps older servers and the legacy
 * monthly form working; the server prefers the explicit rule when present.
 */
export function ruleParams(rule) {
  const interval = Number(rule.interval)
  const params = {
    frequency: rule.frequency,
    interval,
    limitBy: rule.limitBy,
    endOfMonth: rule.endOfMonth || 'clamp',
    leadDays: Number(rule.leadDays) || 0,
    stepMonths: rule.frequency === 'monthly' ? interval : 1,
  }
  if (rule.limitBy === 'count') params.count = Number(rule.count)
  if (rule.limitBy === 'until') params.untilOn = rule.untilOn
  return params
}

/** Short human description of a stored rule, such as "Every 2 weeks, never ends". */
export function describeRule(rule) {
  if (!rule) return ''
  const one = Number(rule.interval) === 1
  const count = Number(rule.interval)
  const every = {
    daily: one ? t('librefinance', 'Every day') : t('librefinance', 'Every {count} days', { count }),
    weekly: one ? t('librefinance', 'Every week') : t('librefinance', 'Every {count} weeks', { count }),
    monthly: one ? t('librefinance', 'Every month') : t('librefinance', 'Every {count} months', { count }),
    yearly: one ? t('librefinance', 'Every year') : t('librefinance', 'Every {count} years', { count }),
  }[rule.frequency] ?? ''
  let end = ''
  if (rule.limitBy === 'count') {
    end = Number(rule.count) === 1 ? t('librefinance', 'once') : t('librefinance', '{count} times', { count: Number(rule.count) })
  } else if (rule.limitBy === 'until') end = t('librefinance', 'until {date}', { date: rule.untilOn })
  else end = t('librefinance', 'never ends')
  const lead = Number(rule.leadDays) === 1 ? t('librefinance', 'created 1 day before')
    : rule.leadDays > 1 ? t('librefinance', 'created {count} days before', { count: Number(rule.leadDays) }) : ''
  return [every, end, lead].filter(Boolean).join(', ')
}
