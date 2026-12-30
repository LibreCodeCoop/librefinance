<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\PublicAPI\Events;

/** An import or a bank statement import ended. One event for the whole import, never one per record. */
final class ImportCompletedEvent extends FinancialEvent {
    public static function type(): string {
        return 'import.completed';
    }
}
