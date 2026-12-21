<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinance\Domain\Banking;

use DateTimeZone;
use OCA\LibreFinance\Domain\Banking\Providers\BankProviderInterface;
use OCA\LibreFinance\Domain\Banking\Providers\BankProviderRegistry;
use OCA\LibreFinance\Domain\Banking\Providers\BankTimeZoneInterface;
use OCA\LibreFinance\Service\BusinessClock;

/**
 * The calendar of a bank connection: the provider's own time zone when it
 * declares one (BankTimeZoneInterface), otherwise the space's (docs/DATES.md).
 */
class BankCalendar {
    public function __construct(private BusinessClock $clock, private BankProviderRegistry $providers) {
    }

    public function zone(int $spaceId, ?string $providerId): DateTimeZone {
        $provider = $providerId === null || $providerId === '' ? null : $this->providers->provider($providerId);
        return self::providerZone($provider) ?? $this->clock->timeZone($spaceId);
    }

    public function today(int $spaceId, ?string $providerId): string {
        return BusinessClock::dateIn($this->clock->timestamp(), $this->zone($spaceId, $providerId));
    }

    public function dateOf(int $timestamp, int $spaceId, ?string $providerId): string {
        return BusinessClock::dateIn($timestamp, $this->zone($spaceId, $providerId));
    }

    public static function providerZone(?BankProviderInterface $provider): ?DateTimeZone {
        return $provider instanceof BankTimeZoneInterface ? BusinessClock::zone($provider->bankTimeZone()) : null;
    }
}
