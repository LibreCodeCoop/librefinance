<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Invoicing;

/** Whether a sale fits the credit limit of its customer. Pure. */
final class CreditPolicy {
    public const MODES = ['warn', 'approval'];

    /** What the customer would owe with the sale. Owing exactly the limit is allowed. */
    public static function exceeded(int $exposure, int $limit): bool {
        return $exposure > $limit;
    }

    /**
     * Whether the sale may be issued. An approval covers only the amount its approver saw: when the customer owes more now,
     * someone has to decide again.
     *
     * @param list<int> $approvedExposures
     */
    public static function allows(int $exposure, int $limit, string $mode, array $approvedExposures): bool {
        return !self::exceeded($exposure, $limit) || $mode === 'warn' || ($approvedExposures !== [] && max($approvedExposures) >= $exposure);
    }
}
