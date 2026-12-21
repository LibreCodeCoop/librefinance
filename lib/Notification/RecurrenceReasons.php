<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Notification;

use OCP\IL10N;

/** Human labels for the machine reasons stored on blocked recurrence occurrences. */
final class RecurrenceReasons {
    public static function label(IL10N $l, string $reason): string {
        return match ($reason) {
            'actor_unavailable', 'approver_unavailable' => $l->t('the person who approved it no longer has an active account'),
            'permission_denied', 'module_disabled' => $l->t('the approver no longer has permission or the module is disabled'),
            'amount_changed' => $l->t('the amount changed since approval (taxes or lines)'),
            'currency_mismatch', 'obligation_currency_mismatch' => $l->t('the workspace currency changed'),
            'contact_not_found', 'contact_inactive' => $l->t('the contact is inactive or was removed'),
            'invoice_number_conflict' => $l->t('the document number is already in use'),
            'period_closed', 'fiscal_period_closed' => $l->t('the period is closed'),
            'generation_failed' => $l->t('repeated technical failures'),
            'draft_changed' => $l->t('the draft was edited after it was generated; review and issue it yourself'),
            'recurrence_day_unavailable' => $l->t('a date of the rule does not exist in that month'),
            'issue_failed' => $l->t('the document could not be issued'),
            '' => $l->t('unknown'),
            default => $reason,
        };
    }
}
