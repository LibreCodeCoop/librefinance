<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Flow;

use OCA\LibreFinance\PublicAPI\Events\FinancialEvent;

/** The workspace of the event, by its number (`spaceId` in the address of the screen). */
final class WorkspaceCheck extends FinancialCheck {
    protected function field(FinancialEvent $event): string {
        return (string)$event->workspaceId;
    }

    protected function accepts(string $value): bool {
        return ctype_digit($value);
    }
}
