<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\PublicAPI\Events;

/** A payable or receivable with an open amount passed its due date, in the time zone of the workspace. */
final class ItemOverdueEvent extends FinancialEvent {
    public static function type(): string {
        return 'item.overdue';
    }
}
