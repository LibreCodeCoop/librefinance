<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;

/**
 * Whether a portal member is asked for the payment details of their contact, as the workspace set it:
 * - `off` (default): never;
 * - `missing`: when the contact has no preferred (usable) destination and nothing waits for confirmation;
 * - `missing_and_confirm`: also when the destination payments use was never confirmed by the member, or the
 *   confirmation is older than the interval (0 months: once is enough). Nothing is asked while details the
 *   member asked to be paid with wait for the finance team.
 * Pure: the caller reads the rows and the clock.
 */
final class PayeePrompt {
    public const MODE_OFF = 'off';
    public const MODE_MISSING = 'missing';
    public const MODE_MISSING_AND_CONFIRM = 'missing_and_confirm';
    public const MODES = [self::MODE_OFF, self::MODE_MISSING, self::MODE_MISSING_AND_CONFIRM];
    public const REASON_NONE = 'none';
    public const REASON_MISSING = 'missing';
    public const REASON_CONFIRM = 'confirm';
    public const MAX_INTERVAL_MONTHS = 60;

    private function __construct() {}

    /** invalid_payee_prompt when the mode is unknown or the interval out of 0..MAX_INTERVAL_MONTHS. */
    public static function validate(string $mode, int $intervalMonths): void {
        if (!in_array($mode, self::MODES, true) || $intervalMonths < 0 || $intervalMonths > self::MAX_INTERVAL_MONTHS) {
            throw new DomainException('invalid_payee_prompt');
        }
    }

    /**
     * @param list<array<string,mixed>> $rows stored destinations of the contact (archived ones are ignored)
     * @return array{reason:string,destinationId:?int,confirmedAt:?int} destinationId: the destination to confirm;
     *     confirmedAt: the member's previous (expired) confirmation of it
     */
    public static function decide(string $mode, int $intervalMonths, array $rows, int $now): array {
        $none = ['reason' => self::REASON_NONE, 'destinationId' => null, 'confirmedAt' => null];
        if (!in_array($mode, [self::MODE_MISSING, self::MODE_MISSING_AND_CONFIRM], true)) {
            return $none;
        }
        $active = array_values(array_filter($rows, static fn (array $row): bool => ($row['archived_at'] ?? null) === null));
        $preferred = null;
        $pending = [];
        foreach ($active as $row) {
            if ((bool)($row['is_preferred'] ?? false) && PayeeDestinations::isUsable($row)) {
                $preferred = $row;
            } elseif (PayeeDestinations::status($row) === PayeeDestinations::STATUS_PENDING) {
                $pending[] = $row;
            }
        }
        if ($preferred === null) {
            return $pending === [] ? ['reason' => self::REASON_MISSING, 'destinationId' => null, 'confirmedAt' => null] : $none;
        }
        if ($mode !== self::MODE_MISSING_AND_CONFIRM) {
            return $none;
        }
        foreach ($pending as $row) {
            if (($row['preference_requested_at'] ?? null) !== null) {
                return $none;
            }
        }
        return self::confirmationValid($preferred, $intervalMonths, $now) ? $none
            : ['reason' => self::REASON_CONFIRM, 'destinationId' => (int)$preferred['id'],
                'confirmedAt' => ($preferred['user_confirmed_at'] ?? null) === null ? null : (int)$preferred['user_confirmed_at']];
    }

    /**
     * Whether the member's confirmation of a stored row still holds: given, and (with an interval) younger
     * than that many calendar months.
     *
     * @param array<string,mixed> $row
     */
    public static function confirmationValid(array $row, int $intervalMonths, int $now): bool {
        $at = $row['user_confirmed_at'] ?? null;
        if ($at === null) {
            return false;
        }
        if ($intervalMonths <= 0) {
            return true;
        }
        $expires = (new DateTimeImmutable('@' . (int)$at))->modify('+' . $intervalMonths . ' months')->getTimestamp();
        return $now < $expires;
    }

    /** "Agora não": the start of the next day in the member's time zone. */
    public static function postponedUntil(int $now, DateTimeZone $zone): int {
        return (new DateTimeImmutable('@' . $now))->setTimezone($zone)->modify('tomorrow')->getTimestamp();
    }

    /**
     * One value per prompt cycle, so a notification is sent once per cycle: the same prompts give the same
     * value, and a new round (another destination, another reason, an expired confirmation) gives another one.
     *
     * @param list<array{spaceId:int,contactId:int,reason:string,destinationId:?int,confirmedAt:?int}> $prompts
     */
    public static function cycle(array $prompts): string {
        if ($prompts === []) {
            return '';
        }
        $keys = array_map(static fn (array $p): string => $p['spaceId'] . ':' . $p['contactId'] . ':' . $p['reason']
            . ':' . ($p['destinationId'] ?? 0) . ':' . ($p['confirmedAt'] ?? 0), $prompts);
        sort($keys);
        return hash('sha256', implode('|', $keys));
    }
}
